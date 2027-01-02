<?php

declare(strict_types=1);

/*
 * This file is a part of the Civilizationbot project.
 *
 * Copyright (c) 2021-present Valithor Obsidion <valithor@civ13.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace Civ13;

use Byond\Byond;
use Civ13\Exceptions\VerifierException;
use Civ13\Player\HostedVerifierHelper;
use Civ13\Player\VerifierDiscordListeners;
use Civ13\Player\VerifierIndex;
use Civ13\Player\VerifierRegistrationService;
use Civ13\Player\VerifierTransport;
use Civ13\Player\VerifierWorkflowService;
use Discord\Discord;
use Discord\Helpers\Collection;
use Discord\Helpers\CollectionInterface;
use Discord\Parts\User\Member;
use Discord\Parts\User\User;
use Monolog\Logger;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use Traversable;

use function React\Async\async;
use function React\Promise\reject;
use function React\Promise\resolve;

class Verifier
{
    public const HOSTED_REFRESH_SECONDS = 900;
    public const HOSTED_RETRY_SECONDS = [30, 60, 120, 300];
    public const DISPLAY_CACHE_FILE = 'hosted_verified_cache.json';
    public const PAGE_CHECK_WAIT = 5;
    private const READ_ONLY_MESSAGE = 'Verification changes are handled by the primary Civ13 bot. Please run this command with the primary bot instead.';

    public Civ13 $civ13;
    public Discord $discord;
    public Logger $logger;
    public ?LoopInterface $loop = null;
    public ?Browser $browser = null;
    public readonly string $verify_url;
    public readonly bool $readOnly;

    private ?HostedVerificationSnapshot $hosted = null;
    private ?HostedVerifierHelper $hostedHelper = null;
    private ?CollectionInterface $displayCache = null;
    private ?VerifierIndex $index = null;
    private ?VerifierWorkflowService $workflow = null;
    private ?VerifierRegistrationService $registrar = null;
    /** @var array<string, int> */
    private array $pageChecks = [];

    public CollectionInterface $verified;
    public CollectionInterface $pending;
    public CollectionInterface $provisional;
    public bool $ready = false;
    public InGameVerification $inGame;
    /** @var TimerInterface[] */
    public array $timers = [];

    /** @param Civ13 $civ13 The bot instance. @param array<string,mixed> $options */
    public function __construct(Civ13 $civ13, array $options = [])
    {
        $this->civ13 = $civ13;
        if (isset($civ13->discord)) {
            $this->discord = $civ13->discord;
        }
        $this->logger = $civ13->logger;
        $this->loop = $civ13->loop ?? null;
        $this->browser = $civ13->browser ?? null;
        $this->resolveOptions($options);
        $this->verify_url = $options['verify_url'];
        $this->readOnly = ($options['verification_read_only'] ?? false) === true;
        if ($this->readOnly && ! PortableProfile::hostedVerificationUrl($this->verify_url)) {
            throw new \InvalidArgumentException('Unexpected read-only verification source');
        }
        $this->pending = new Collection([], 'discord');
        $this->inGame = new InGameVerification();
        $this->index = new VerifierIndex();
        if ($this->readOnly) {
            $this->hosted = new HostedVerificationSnapshot();
            $this->hostedHelper = new HostedVerifierHelper($this->hosted, $this->verify_url, $this->logger);
            $this->provisional = new Collection([], 'ss13');
            $this->verified = new Collection([], 'discord');
            $this->hostedHelper->loadDisplayCache($this->civ13);
            $this->displayCache = $this->hostedHelper->getDisplayCache();
            $this->afterConstruct();

            return;
        }
        if (! $provisional = $this->civ13->VarLoad('provisional.json')) {
            $provisional = [];
            $this->civ13->VarSave('provisional.json', $provisional);
        }
        $this->provisional = new Collection($provisional, 'ss13');
        $this->afterConstruct();
    }

    public function resolveOptions(array &$options): void { $options['verify_url'] ??= 'http://valzargaming.com:8080/verified/'; }

    public function afterConstruct(): void
    {
        if ($this->readOnly) {
            $init = function (): void {
                $this->refreshHosted();
                if ($this->civ13->passive_guild_events) {
                    $this->verifierStatusTimer();
                }
                $this->setup();
            };
            $this->civ13->ready ? $init() : $this->discord->once('init', $init);

            return;
        }
        if (! $this->civ13->passive_guild_events) {
            $this->civ13->ready ? $this->setup() : $this->discord->once('init', fn () => $this->setup());

            return;
        }
        VerifierDiscordListeners::attach($this, $this->civ13, $this->discord);
        $fn = async(function (): void {
            $this->getVerifiedAsync()->then(function (): void {
                $this->logger->info('[Provisional Array]', $this->provisional->toArray());
                foreach ($this->provisional as $item) {
                    $this->provisionalRegistrationAsync($item['ss13'], $item['discord'])->then(null, $this->civ13->onRejectedDefault ?? static function (): void {});
                }
                if ($guild = $this->civ13->discord->guilds->get('id', $this->civ13->civ13_guild_id)) {
                    foreach ($guild->members as $member) {
                        if (! $member->user->bot && ! $member->roles->has($this->civ13->role_ids['Verified'])) {
                            $this->joinRoles($member, false);
                        }
                    }
                }
                $this->verifierStatusTimer();
                $this->setup();
            })->then(null, $this->civ13->onRejectedDefault ?? static function (): void {});
        });
        $this->civ13->ready ? $fn() : $this->discord->once('init', $fn);
    }

    public function setup(): void
    {
        if ($this->ready) {
            return;
        }
        $this->civ13->verifier = $this;
        $this->logger->info('Added Verifier');
        $this->ready = true;
    }

    public function verifierStatusChannelUpdate(bool $status): ?PromiseInterface { return VerifierDiscordListeners::verifierStatusChannelUpdate($this->civ13); }

    public function joinRoles(Member $member, bool $send_welcome_message = true): ?PromiseInterface
    {
        return (isset($this->readOnly) && $this->readOnly) ? null : VerifierDiscordListeners::joinRoles($this, $this->civ13, $member, $send_welcome_message);
    }

    public function generateToken(string $ckey, string $discord_id, string $charset = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789', int $length = 50): string
    {
        if (isset($this->readOnly) && $this->readOnly) {
            throw new \LogicException(self::READ_ONLY_MESSAGE);
        }
        if (($item = $this->pending->get('discord', $discord_id)) && $item['ss13'] === $ckey) {
            return $item['token'];
        }
        $token = implode('', array_map(static fn () => $charset[random_int(0, strlen($charset) - 1)], range(1, $length)));
        $this->pending->pushItem(['discord' => $discord_id, 'ss13' => $ckey, 'token' => $token]);

        return $token;
    }

    public function checkToken(string $discord_id): bool
    {
        if (isset($this->readOnly) && $this->readOnly) {
            return false;
        }
        if (! $item = $this->pending->get('discord', $discord_id)) {
            return false;
        }

        return isset($item['token']) && $item['token'] === Byond::getDesc($item['ss13']);
    }

    public function process(string $ckey, string $discord_id, ?Member $m = null): string
    {
        if (isset($this->readOnly) && $this->readOnly) {
            return self::READ_ONLY_MESSAGE;
        }
        if (! $ckey = Civ13::sanitizeInput($ckey)) {
            return 'Invalid ckey!';
        }
        if (($blocked = $this->eligibility($ckey, $discord_id, $m)) !== null) {
            return $blocked;
        }
        if (! $this->pending->get('discord', $discord_id)) {
            if (! $this->seen($ckey)) {
                return "Byond account `$ckey` has never been seen on the server before! You'll need to join one of our servers at least once before verifying.";
            }
            if (($blocked = $this->ageCheck($ckey, $discord_id)) !== null) {
                return $blocked;
            }

            return $this->ensureWorkflow()->profileInstruction($ckey, $this->generateToken($ckey, $discord_id));
        }

        return $this->new($discord_id)['error'];
    }

    /** @return array{success: bool, error: string} */
    public function processInGame(string $ckey, string $discord_id): array
    {
        if (isset($this->readOnly) && $this->readOnly) {
            return ['success' => false, 'error' => self::READ_ONLY_MESSAGE];
        }
        if (! $ckey = Civ13::sanitizeInput($ckey)) {
            return ['success' => false, 'error' => 'Invalid ckey!'];
        }
        $m = ($this->civ13->discord ?? ($this->discord ?? null))?->guilds?->get('id', $this->civ13->civ13_guild_id ?? '')?->members?->get('id', $discord_id);
        if (! $m) {
            return ['success' => false, 'error' => 'That Discord account is not in the Civ13 Discord server. Join it, then run /civ verify again for a new code.'];
        }
        foreach ([$this->eligibility($ckey, $discord_id, $m), $this->ageCheck($ckey, $discord_id), $this->reviewCheck($ckey)] as $blocked) {
            if ($blocked !== null) {
                return ['success' => false, 'error' => $blocked];
            }
        }
        $this->pending->offsetUnset($discord_id);

        return $this->verify($ckey, $discord_id);
    }

    /** @return array{ok: bool, message: string} */
    public function redeemInGame(string $ckey, mixed $code): array
    {
        if (isset($this->readOnly) && $this->readOnly) {
            return ['ok' => false, 'message' => 'This server relays verification to the main Civ13 bot, which could not be reached. Try again later.'];
        }

        return $this->ensureWorkflow()->redeemInGame(
            $ckey,
            $code,
            $this->inGame,
            fn (string $c, string $d): array => $this->processInGame($c, $d),
            fn (string $d): string => $this->discordName($d),
        );
    }

    /** @return array{ok: bool, message: string, token?: string} */
    public function linkFromPage(string $ckey, string $discord_id, bool $check, bool $vouched = false): array
    {
        if (isset($this->readOnly) && $this->readOnly) {
            return ['ok' => false, 'message' => 'The main Civ13 bot could not be reached. Try again later.'];
        }

        $this->pageChecks ??= [];

        return $this->ensureWorkflow()->linkFromPage(
            $ckey, $discord_id, $check, $vouched, $this->pending, $this->provisional, $this->verified,
            fn (string $d, mixed $k): mixed => $this->get($d, $k),
            fn (string $c): bool => $this->seen($c),
            fn (string $c, string $d): string => $this->generateToken($c, $d),
            fn (string $d): bool => $this->checkToken($d),
            fn (string $c, string $d): array => $this->processInGame($c, $d),
            fn (string $d): bool => $this->isMember($d),
            $this->pageChecks,
        );
    }

    public function seen(string $ckey): bool { return $this->civ13->hasSeenCkey($ckey); }
    protected function isMember(string $discord_id): bool { return (bool) ($this->civ13->discord ?? ($this->discord ?? null))?->guilds?->get('id', $this->civ13->civ13_guild_id ?? '')?->members?->get('id', $discord_id); }
    protected function discordName(string $discord_id): string { return VerifierIndex::discordName($this->discord ?? ($this->civ13->discord ?? null), $discord_id); }
    public static function plainMessage(string $message): string { return VerifierIndex::plainMessage($message); }

    private function eligibility(string $ckey, string $discord_id, ?Member $m = null): ?string
    {
        return $this->ensureWorkflow()->eligibility($ckey, $discord_id, $m, $this->civ13, fn (string $d, mixed $k): mixed => $this->get($d, $k));
    }

    private function ageCheck(string $ckey, string $discord_id): ?string { return $this->ensureWorkflow()->ageCheck($ckey, $discord_id, $this->civ13); }
    private function reviewCheck(string $ckey): ?string { return $this->ensureWorkflow()->reviewCheck($ckey, $this->civ13); }

    public function new(string $discord_id): array
    {
        if (isset($this->readOnly) && $this->readOnly) {
            return ['success' => false, 'error' => self::READ_ONLY_MESSAGE];
        }
        if (! $item = $this->pending->get('discord', $discord_id)) {
            return ['success' => false, 'error' => "This error should never happen. If this error persists, contact <@{$this->civ13->technician_id}>."];
        }
        if (! $this->checkToken($discord_id)) {
            return ['success' => false, 'error' => "You have not set your description yet! It needs to be set to `{$item['token']}`"];
        }
        foreach ([$this->ageCheck($item['ss13'], $discord_id), $this->reviewCheck($item['ss13'])] as $blocked) {
            if ($blocked !== null) {
                return ['success' => false, 'error' => $blocked];
            }
        }

        return $this->verify($item['ss13'], $discord_id);
    }

    public function register(string $ckey, string $discord_id): array
    {
        if (isset($this->readOnly) && $this->readOnly) {
            return ['success' => false, 'error' => self::READ_ONLY_MESSAGE];
        }
        $this->civ13->permitCkey($ckey, true);

        return $this->verify($ckey, $discord_id);
    }

    public function verify(string $ckey, string $discord_id, bool $provisional = false): array
    {
        if (isset($this->readOnly) && $this->readOnly) {
            return ['success' => false, 'error' => self::READ_ONLY_MESSAGE];
        }
        if ((! isset($this->verify_url) || ! $this->verify_url) && ! $provisional) {
            $this->saveProvisional($ckey, $discord_id);

            return ['success' => false, 'error' => $this->provisionalRegistration($ckey, $discord_id) ? "Provisionally registered `$ckey` with Discord ID <@$discord_id>." : ''];
        }
        ['response' => $response, 'http_status' => $httpStatus] = $this->__verify($ckey, $discord_id);

        return $this->ensureRegistrar()->handleVerifyResponse(
            $ckey, $discord_id, $provisional, (int) $httpStatus, (string) $response, $this->civ13, $this->pending, $this->provisional, $this->ensureIndex(),
            fn (bool $init = true): CollectionInterface => $this->getVerified($init),
            fn (string $c, string $d): bool => $this->provisionalRegistration($c, $d),
            fn (bool $online): ?PromiseInterface => $this->verifierStatusChannelUpdate($online),
            fn (mixed $input): ?Member => $this->getVerifiedMember($input),
        );
    }

    /** @return PromiseInterface<array{success: bool, error: string}> */
    public function verifyAsync(string $ckey, string $discord_id, bool $provisional = false): PromiseInterface
    {
        if (isset($this->readOnly) && $this->readOnly) {
            return resolve(['success' => false, 'error' => self::READ_ONLY_MESSAGE]);
        }
        if ((! isset($this->verify_url) || ! $this->verify_url) && ! $provisional) {
            $this->saveProvisional($ckey, $discord_id);

            return $this->provisionalRegistrationAsync($ckey, $discord_id)->then(
                static fn (bool $provisioned): array => ['success' => false, 'error' => $provisioned ? "Provisionally registered `$ckey` with Discord ID <@$discord_id>." : '']
            );
        }

        return $this->verifyRequestAsync(['ckey' => $ckey, 'discord' => $discord_id])->then(fn (array $res): PromiseInterface => $this->ensureRegistrar()->handleVerifyResponseAsync(
            $ckey, $discord_id, $provisional, (int) ($res['http_status'] ?? 0), (string) ($res['response'] ?? ''), $this->civ13, $this->pending, $this->provisional, $this->ensureIndex(),
            fn (bool $init = true): PromiseInterface => $this->getVerifiedAsync($init),
            fn (string $c, string $d): PromiseInterface => $this->provisionalRegistrationAsync($c, $d),
            fn (bool $online): ?PromiseInterface => $this->verifierStatusChannelUpdate($online),
            fn (mixed $input): ?Member => $this->getVerifiedMember($input),
        ));
    }

    public function unverify(string $id): array
    {
        if (isset($this->readOnly) && $this->readOnly) {
            return ['success' => false, 'message' => self::READ_ONLY_MESSAGE];
        }

        return $this->ensureRegistrar()->unverify($id, $this->civ13, $this->verified, $this->ensureIndex(), fn (string $target): array => $this->__unverify($target), fn (bool $init = true): CollectionInterface => $this->getVerified($init), fn (bool $online): ?PromiseInterface => $this->verifierStatusChannelUpdate($online));
    }

    /** @return PromiseInterface<array{success: bool, message: string}> */
    public function unverifyAsync(string $id): PromiseInterface
    {
        if (isset($this->readOnly) && $this->readOnly) {
            return resolve(['success' => false, 'message' => self::READ_ONLY_MESSAGE]);
        }

        return $this->ensureRegistrar()->unverifyAsync($id, $this->civ13, $this->verified, $this->ensureIndex(), fn (string $target): PromiseInterface => $this->verifyRequestAsync(['method' => 'DELETE', 'ckey' => $target, 'discord' => $target]), fn (bool $init = true): PromiseInterface => $this->getVerifiedAsync($init), fn (bool $online): ?PromiseInterface => $this->verifierStatusChannelUpdate($online));
    }

    private function __verify(string $ckey, string $discord_id): array { return $this->__verifyRequest(['ckey' => $ckey, 'discord' => $discord_id]); }
    private function __unverify(string $id): array { return $this->__verifyRequest(['method' => 'DELETE', 'ckey' => $id, 'discord' => $id]); }

    private function __verifyRequest(array $postfields): array
    {
        if (isset($this->readOnly) && $this->readOnly) {
            return ['response' => self::READ_ONLY_MESSAGE, 'http_status' => 503];
        }
        $postfields['token'] = $this->civ13->civ_token;

        return VerifierTransport::awaitOrSyncPost($this->verify_url ?? '', $postfields, $this->civ13->verifier_server ?? null, $this->browser ?? ($this->civ13->browser ?? null), $this->loop ?? ($this->civ13->loop ?? null));
    }

    public function verifyRequestAsync(array $postfields): PromiseInterface
    {
        if (isset($this->readOnly) && $this->readOnly) {
            return resolve(['response' => self::READ_ONLY_MESSAGE, 'http_status' => 503]);
        }
        $postfields['token'] = $this->civ13->civ_token;

        return VerifierTransport::verifyRequestAsync($this->verify_url ?? '', $postfields, $this->civ13->verifier_server ?? null, $this->browser ?? ($this->civ13->browser ?? null), $this->loop ?? ($this->civ13->loop ?? null));
    }

    public function provisionalRegistration(string $ckey, string $discord_id): bool
    {
        return ! (isset($this->readOnly) && $this->readOnly) && $this->ensureRegistrar()->provisionalRegistration($ckey, $discord_id, $this->civ13, $this->verified, $this->provisional, $this->ensureIndex(), fn (string $c, string $d, bool $p = false): array => $this->verify($c, $d, $p));
    }

    /** @return PromiseInterface<bool> */
    public function provisionalRegistrationAsync(string $ckey, string $discord_id): PromiseInterface
    {
        return (isset($this->readOnly) && $this->readOnly)
            ? resolve(false)
            : $this->ensureRegistrar()->provisionalRegistrationAsync($ckey, $discord_id, $this->civ13, $this->verified, $this->provisional, $this->ensureIndex(), fn (string $c, string $d, bool $p = false): PromiseInterface => $this->verifyAsync($c, $d, $p));
    }

    private function saveProvisional(string $ckey, string $discord_id): void
    {
        if (! $this->provisional->get('ss13', $ckey)) {
            $this->provisional->pushitem(['ss13' => $ckey, 'discord' => $discord_id]);
            $this->index?->invalidate();
            $this->civ13->VarSave('provisional.json', $this->provisional->toArray());
        }
    }

    public function provision(?string $ckey = '', ?string $discord_id = ''): PromiseInterface
    {
        return (isset($this->readOnly) && $this->readOnly)
            ? reject(new \LogicException(self::READ_ONLY_MESSAGE))
            : $this->ensureRegistrar()->provision($ckey, $discord_id, $this->civ13, $this->provisional, $this->ensureIndex(), fn (...$inputs): bool => $this->isVerified(...$inputs));
    }

    public function isVerified(...$inputs): bool { return array_reduce($inputs, fn ($carry, $input) => $carry || $this->get('ss13', $input) || (is_numeric($input) && $this->get('discord', $input)), false); }

    public function getVerified(bool $initialize = true): CollectionInterface
    {
        if ($this->readOnly) {
            if (! $this->hostedStatus()['available']) {
                throw new VerifierException('Hosted verification unavailable; last valid list retained as stale');
            }

            return $this->verified;
        }
        $this->logger->debug('Refreshing verified list...');

        return $this->applyVerifiedPayload($this->fetchVerifiedData(), $initialize);
    }

    /** @return PromiseInterface<CollectionInterface> */
    public function getVerifiedAsync(bool $initialize = true): PromiseInterface
    {
        if ($this->readOnly) {
            if (! $this->hostedStatus()['available']) {
                return reject(new VerifierException('Hosted verification unavailable; last valid list retained as stale'));
            }

            return resolve($this->verified);
        }
        $this->logger->debug('Refreshing verified list...');

        return $this->fetchVerifiedDataAsync()->then(fn (array $payload): CollectionInterface => $this->applyVerifiedPayload($payload, $initialize));
    }

    public function fetchVerifiedData(): array
    {
        if (isset($this->readOnly) && $this->readOnly) {
            return $this->hostedStatus()['available']
                ? ['json' => json_encode($this->hosted->records(), JSON_THROW_ON_ERROR), 'http_status' => 200]
                : ['json' => '', 'http_status' => 0];
        }

        return VerifierTransport::awaitOrSyncFetch($this->verify_url ?? '', $this->civ13->verifier_server ?? null, $this->browser ?? ($this->civ13->browser ?? null), $this->loop ?? ($this->civ13->loop ?? null));
    }

    /** @return PromiseInterface<array{json: string, http_status: int}> */
    public function fetchVerifiedDataAsync(): PromiseInterface
    {
        if (isset($this->readOnly) && $this->readOnly) {
            return resolve($this->hostedStatus()['available'] ? ['json' => json_encode($this->hosted->records(), JSON_THROW_ON_ERROR), 'http_status' => 200] : ['json' => '', 'http_status' => 0]);
        }

        return VerifierTransport::fetchVerifiedDataAsync($this->verify_url ?? '', $this->civ13->verifier_server ?? null, $this->browser ?? ($this->civ13->browser ?? null), $this->loop ?? ($this->civ13->loop ?? null));
    }

    public function getVerifiedItem(Member|User|array|string $input): ?array { return VerifierIndex::getVerifiedItem($input, fn (string $d, mixed $k): mixed => $this->get($d, $k)); }

    public function getVerifiedMemberItems(): CollectionInterface
    {
        if (isset($this->readOnly) && $this->readOnly && ! $this->hostedStatus()['available']) {
            throw new VerifierException('Hosted verification unavailable');
        }
        $guild = ($this->civ13->discord ?? ($this->discord ?? null))?->guilds?->get('id', $this->civ13->civ13_guild_id ?? '');

        return $guild ? $this->verified->filter(static fn ($v) => $guild->members->has($v['discord'])) : $this->verified;
    }

    public function getVerifiedMember(Member|User|array|string|null $input): ?Member
    {
        if (! $input || ! $guild = ($this->civ13->discord ?? ($this->discord ?? null))?->guilds?->get('id', $this->civ13->civ13_guild_id ?? '')) {
            return null;
        }
        $id = VerifierIndex::resolveDiscordId($input, fn (string $d, mixed $k): mixed => $this->get($d, $k));

        return ($id && $this->isVerified($id)) ? $guild->members->get('id', $id) : null;
    }

    public function ckeyOf(Member|User|array|string|null $input): ?string { return is_string($ckey = $input ? ($this->getVerifiedItem($input)['ss13'] ?? null) : null) && $ckey !== '' ? $ckey : null; }

    public function getVerifiedUser(Member|User|array|string|null $input): ?User
    {
        $discord = $this->discord ?? ($this->civ13->discord ?? null);
        if (! $input || ! ($this->civ13->discord ?? $discord)?->guilds?->get('id', $this->civ13->civ13_guild_id ?? '')) {
            return null;
        }
        $id = VerifierIndex::resolveDiscordId($input, fn (string $d, mixed $k): mixed => $this->get($d, $k));
        if (! $id || ! $this->isVerified($id)) {
            return null;
        }
        if ($user = $discord?->users?->get('id', $id)) {
            return $user;
        }
        $this->logger->debug("Unable to find user with ID `$id` in the cache.");

        return null;
    }

    public function verifierStatusTimer(): TimerInterface
    {
        if (! isset($this->timers['verifier_status_timer'])) {
            $this->timers['verifier_status_timer'] = $this->discord->getLoop()->addPeriodicTimer(
                $this->readOnly ? self::HOSTED_REFRESH_SECONDS : 1800,
                async(function (): void {
                    if ($this->readOnly) {
                        $this->refreshHosted();

                        return;
                    }
                    if (! $status = $this->civ13->verifier_online) {
                        $this->getVerifiedAsync(false)->then(function () use ($status): void {
                            if ($status !== $this->civ13->verifier_online) {
                                foreach ($this->provisional as $item) {
                                    $this->provisionalRegistrationAsync($item['ss13'], $item['discord'])->then(null, $this->civ13->onRejectedDefault ?? static function (): void {});
                                }
                            }
                        })->then(null, $this->civ13->onRejectedDefault ?? static function (): void {});
                    }
                })
            );
        }

        return $this->timers['verifier_status_timer'];
    }

    public function get(string $discrim, $key): mixed
    {
        if (isset($this->readOnly) && $this->readOnly && ! $this->hostedStatus()['available']) {
            throw new VerifierException('Hosted verification unavailable');
        }

        return $this->ensureIndex()->get($discrim, $key, $this->verified ?? [], $this->provisional ?? []);
    }

    public function getIterator(): Traversable
    {
        if (isset($this->readOnly) && $this->readOnly && ! $this->hostedStatus()['available']) {
            throw new VerifierException('Hosted verification unavailable');
        }

        return $this->verified->getIterator();
    }

    public function hostedStatus(): array
    {
        if (! $this->hosted) {
            throw new \LogicException('Hosted read-only verification is not configured');
        }
        $status = $this->hosted->status();
        $this->civ13->verifier_online = $status['available'];

        return $status;
    }

    public function hostedAccessAuthority(array $records): bool { return $this->readOnly && $this->hosted !== null && $this->hosted->accessAuthority($records, $this->verify_url); }
    public function hostedRecords(): array { return $this->hosted?->records() ?? []; }
    public function hasDisplayCache(): bool { return $this->displayCache !== null; }

    public function refreshHosted(): PromiseInterface
    {
        $helper = $this->ensureHostedHelper();
        if (! $this->hosted || ! $helper) {
            throw new \LogicException('Hosted read-only verification is not configured');
        }

        return $helper->refreshAndApply($this, $this->civ13, $this->verified, $this->displayCache, $this->index, $this->timers, fn () => $this->refreshHosted(), $this->logger ?? null);
    }

    private function loadDisplayCache(): void
    {
        if (($helper = $this->ensureHostedHelper()) === null) {
            return;
        }
        $helper->loadDisplayCache($this->civ13);
        $this->displayCache = $helper->getDisplayCache();
    }

    private function ensureHostedHelper(): ?HostedVerifierHelper
    {
        if ($this->hosted === null) {
            return null;
        }
        if ($this->hostedHelper === null) {
            $this->hostedHelper = new HostedVerifierHelper($this->hosted, $this->verify_url ?? '', $this->logger ?? ($this->civ13->logger ?? new Logger('verifier')));
        } else {
            $this->hostedHelper->setSnapshot($this->hosted);
        }

        return $this->hostedHelper;
    }

    public function getDisplayItem(string $discrim, $key): ?array
    {
        try {
            return $this->get($discrim, $key);
        } catch (VerifierException $e) {
            if ($this->displayCache === null) {
                throw $e;
            }

            return $this->cachedDisplayItem($discrim, $key);
        }
    }

    public function cachedDisplayItem(string $discrim, $key): ?array { return is_array($item = $this->displayCache?->get($discrim, $key)) ? $item : null; }

    public function __destruct()
    {
        $this->hostedHelper?->clearTransport();
        foreach ($this->timers as $timer) {
            $this->civ13->loop->cancelTimer($timer);
        }
    }

    private function applyVerifiedPayload(array $payload, bool $initialize): CollectionInterface
    {
        $json = $payload['json'] ?? '';
        $this->civ13->verifier_online = (($payload['http_status'] ?? 0) === 200);
        $this->logger->debug('Verifier status: ' . ($this->civ13->verifier_online ? 'Online' : 'Offline'));
        $this->verifierStatusChannelUpdate($this->civ13->verifier_online);
        if ($verifiedArray = $json ? (json_decode($json, true) ?? []) : []) {
            $this->logger->debug('Overwriting cached verified list from Webserver API...');
            $this->civ13->VarSave('verified.json', $verifiedArray);
            $this->index?->invalidate();

            return $this->verified = new Collection($verifiedArray, 'discord');
        }
        if ($initialize) {
            $this->logger->debug('Loading cached verified list...');
            if (! $verifiedArray = $this->civ13->VarLoad('verified.json') ?? []) {
                $this->civ13->VarSave('verified.json', $verifiedArray);
            }
            $this->index?->invalidate();

            return $this->verified = new Collection($verifiedArray, 'discord');
        }

        return $this->verified ?? $this->verified = new Collection([], 'discord');
    }

    private function ensureIndex(): VerifierIndex { return $this->index ??= new VerifierIndex(); }
    private function ensureWorkflow(): VerifierWorkflowService { return $this->workflow ??= new VerifierWorkflowService($this->discord ?? ($this->civ13->discord ?? null), $this->civ13->civ13_guild_id ?? '', $this->civ13->technician_id ?? '', $this->civ13->channel_ids ?? [], $this->civ13->role_ids ?? []); }
    private function ensureRegistrar(): VerifierRegistrationService { return $this->registrar ??= new VerifierRegistrationService($this->discord ?? ($this->civ13->discord ?? null), $this->logger ?? ($this->civ13->logger ?? null), $this->verify_url ?? ''); }
}
