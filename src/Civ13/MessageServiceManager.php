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

use Civ13\Exceptions\VerifierException;
use Civ13\MessageCommand\Commands;
use Civ13\Moderation\BadwordMatcher;
use Civ13\Relay\MessageContext;
use Discord\Discord;
use Discord\Parts\Channel\Message;
use Monolog\Logger;
use React\Promise\PromiseInterface;

class MessageServiceManager
{
    private const array RANDOM_EMPTY_RESPONSES = [
        'You can see a full list of commands by using the `help` command.',
        'I\'m sorry, I can\'t do that, Dave.',
        '404 Error: Humor not found.',
        'Hmm, looks like someone called me to just enjoy my company.',
        'Seems like I\'ve been summoned!',
        'Ah, the sweet sound of my name being called!',
        'I\'m here, reporting for duty!',
        'Greetings, human! It appears you\'ve summoned me to bask in my digital presence.',
        'You rang? Or was that just a pocket dial in the digital realm?',
        'Ah, the classic call and no command combo!',
        'I\'m here, at your service!',
        'You\'ve beckoned, and here I am!',
    ];

    public Civ13 $civ13;
    public Discord $discord;
    public Logger $logger;
    public MessageHandler $messageHandler;

    /** @var array<string, GameServer> */
    private array $oocChannelMap = [];

    /** @var array<string, GameServer> */
    private array $lobbyChannelMap = [];

    private ?string $channelMapSignature = null;

    private ?Message $lastMessage = null;
    private string $lastMessageContent = '';
    private ?MessageContext $lastMessageContext = null;

    /** @var array<int|string, mixed>|null */
    private ?array $lastOocBadwords = null;
    private ?BadwordMatcher $oocBadwordMatcher = null;

    /**
     * @param Civ13 $civ13 The bot instance (by reference); its discord/logger are
     *                     captured and a {@see MessageHandler} is built and populated.
     */
    public function __construct(Civ13 &$civ13)
    {
        $this->civ13 = &$civ13;
        $this->discord = &$civ13->discord;
        $this->logger = &$civ13->logger;
        $this->messageHandler = new MessageHandler($this->civ13);
        $this->__afterConstruct();
    }

    public function __afterConstruct(): void
    {
        $this->__generateGlobalMessageCommands();
        $this->logger->debug('[CHAT COMMAND LIST] ' . PHP_EOL . $this->messageHandler->generateHelp());
    }

    /**
     * Entry point for an incoming message: parses the message once into {@see MessageContext},
     * delegates to {@see MessageHandler}, and falls back to generic/dev handling.
     */
    public function handle(Message $message, ?MessageContext $context = null): ?PromiseInterface
    {
        $context ??= $this->resolveMessageContext($message);
        if (! $context->called) {
            return null;
        }
        if ($return = $this->messageHandler->handle($message, $context)) {
            return $return;
        }
        if ($context->contentLower === '') {
            $responses = self::RANDOM_EMPTY_RESPONSES;
            $responses[] = 'I see you\'ve summoned the almighty ' . ($this->discord->username ?? '') . ', ready to dazzle you with... absolutely nothing!';

            return $this->civ13->reply($message, $responses[array_rand($responses)]);
        }
        if ($context->contentLower === 'dev') {
            if (isset($this->civ13->technician_id, $this->civ13->role_ids['Chief Technical Officer'])) {
                if ($message->user_id === $this->civ13->technician_id) {
                    if (! $this->civ13->canWriteDiscordRoles()) {
                        return $this->civ13->reply($message, Civ13::DISCORD_ROLE_AUTHORITY_MESSAGE);
                    }

                    return $this->civ13->addDiscordRole($message->member, $this->civ13->role_ids['Chief Technical Officer']);
                }
            }
        }

        return null;
    }

    private function resolveMessageContext(Message $message): MessageContext
    {
        $content = (string) ($message->content ?? '');
        if ($this->lastMessage === $message && $this->lastMessageContext !== null && $this->lastMessageContent === $content) {
            return $this->lastMessageContext;
        }
        $context = MessageContext::fromMessage($message, $this->civ13);
        $this->lastMessage = $message;
        $this->lastMessageContent = $content;
        $this->lastMessageContext = $context;

        return $context;
    }

    private function __generateGlobalMessageCommands(): void
    {
        $this->messageHandler
            ->offsetSets(['help', 'commands'], new Commands\Help($this->civ13, $this->messageHandler))
            ->offsetSet('ping', new Commands\Ping())
            ->offsetSets(['botstats', 'stats'], new Commands\BotStats($this->civ13), ['Owner', 'Chief Technical Officer'])
            ->offsetSet('updatedeps', new Commands\UpdateDependencies($this->civ13), ['Owner', 'Chief Technical Officer'])
            ->offsetSet('stop', new Commands\Stop($this->civ13), ['Owner', 'Chief Technical Officer'])
            ->offsetSet('ip_data', new Commands\IPData($this->civ13), ['Owner', 'Chief Technical Officer'])
            ->offsetSet(
                'botlog',
                fn (Message $message, string $command, array $message_filtered): PromiseInterface => $message->reply(Civ13::createBuilder()->addFile('botlog.txt')),
                ['Owner', 'Chief Technical Officer']
            )
            ->offsetSet(
                'output',
                fn (Message $message, string $command, array $message_filtered): PromiseInterface => $message->reply(Civ13::createBuilder()->addFile('output.log')),
                ['Owner', 'Chief Technical Officer']
            )
            ->offsetSet('httphelp', new Commands\HTTPHelp($this->civ13), ['Chief Technical Officer'])
            ->offsetSet('dumpsessions', new Commands\DumpOAuthIPSessions($this->civ13), ['Chief Technical Officer'])
            ->offsetSet('cleanupgamelogs', new Commands\Civ13CleanupGameLogs($this->civ13), ['Chief Technical Officer'])
            ->offsetSet('playerlist', new Commands\Civ13PlayerList($this->civ13), ['Chief Technical Officer'])
            ->offsetSet('civ13register', new Commands\Civ13Register($this->civ13), ['Chief Technical Officer'])
            ->offsetSet('civ13unverify', new Commands\Civ13UnVerify($this->civ13), ['Chief Technical Officer'])
            ->offsetSet('dumpappcommands', new Commands\DumpAppCommands($this->civ13), ['Chief Technical Officer'])
            ->offsetSet('ages', new Commands\Ages($this->civ13), ['Chief Technical Officer'])
            ->offsetSet('tests', new Commands\Tests($this->civ13), ['Ambassador'])
            ->offsetSet('fullbancheck', new Commands\BanCheckFull($this->civ13), ['Ambassador'])
            ->offsetSet('updatebans', new Commands\BansUpdate($this->civ13), ['Ambassador'])
            ->offsetSet('fixroles', new Commands\FixRoles($this->civ13), ['Ambassador'])
            ->offsetSet('panic_bunker', new Commands\PanicBunkerToggle($this->civ13), ['Ambassador'])
            ->offsetSet('serverstatus', new Commands\ServerStatus($this->civ13), ['Ambassador'])
            ->offsetSet('newmembers', new Commands\NewMembers($this->civ13), ['Ambassador'])
            ->offsetSet('fullaltcheck', new Commands\FullAltCheck($this->civ13), ['Ambassador'])
            ->offsetSet('togglerelaymethod', new Commands\RelayMethodToggle($this->civ13), ['Ambassador'])
            ->offsetSet('listrounds', new Commands\ListRounds($this->civ13), ['Ambassador'])
            ->offsetSet('updateadmins', new Commands\AdminListUpdate($this->civ13), ['Ambassador'])
            ->offsetSet('reloadconfig', new Commands\ReloadConfig($this->civ13), ['Ambassador'])
            ->offsetSet('pullrepo', new Commands\PullCivRepository($this->civ13), ['Ambassador'])
            ->offsetSet('byondage', new Commands\ByondAge($this->civ13), ['Ambassador'])
            ->offsetSet('listverified', new Commands\ListVerified($this->civ13), ['Admin'])
            ->offsetSet('cpu', new Commands\CPU($this->civ13), ['Admin'])
            ->offsetSet('ckeyinfo', new Commands\CkeyInfo($this->civ13), ['Admin'])
            ->offsetSet('ckey2discord', new Commands\CkeyToDiscord($this->civ13), ['Admin'])
            ->offsetSet('discord2ckey', new Commands\DiscordToCkey($this->civ13), ['Admin'])
            ->offsetSets(['dm', 'pm'], new Commands\DM($this->civ13), ['Admin'])
            ->offsetSet('globalooc', new Commands\GlobalOOC($this->civ13), ['Admin'])
            ->offsetSet('globalasay', new Commands\GlobalASay($this->civ13), ['Admin'])
            ->offsetSet('permit', new Commands\Permit($this->civ13), ['Admin'])
            ->offsetSets(['unpermit', 'revoke'], new Commands\UnPermit($this->civ13), ['Admin'])
            ->offsetSet('permitted', new Commands\PermitList($this->civ13), ['Admin'], 'exact')
            ->offsetSet('listbans', new Commands\ListBans($this->civ13), ['Admin'])
            ->offsetSet('softban', new Commands\SoftBan($this->civ13), ['Admin'])
            ->offsetSet('unsoftban', new Commands\UnSoftBan($this->civ13), ['Admin'])
            ->offsetSet('ban', new Commands\Ban($this->civ13), ['Admin'])
            ->offsetSet('unban', new Commands\UnBan($this->civ13), ['Admin'])
            ->offsetSet('maplist', new Commands\MapList($this->civ13), ['Admin'])
            ->offsetSet('listadmins', new Commands\ListAdmins($this->civ13), ['Admin'])
            ->offsetSet('factionlist', new Commands\FactionList($this->civ13), ['Admin'])
            ->offsetSet('getrounds', new Commands\GetRounds($this->civ13), ['Admin'])
            ->offsetSet('poll', new Commands\Poll($this->civ13), ['Admin'])
            ->offsetSet('civ13logs', new Commands\Civ13Logs($this->civ13), ['Admin'])
            ->offsetSet('civ13playerlogs', new Commands\Civ13PlayerLogs($this->civ13), ['Admin'])
            ->offsetSet('campaignveterans', new Commands\CampaignVeterans($this->civ13), ['Admin'])
            ->offsetSet('checkip', new Commands\CheckIP($this->civ13), ['Verified', 'SS14 Verified'])
            ->offsetSet('ckey', new Commands\Ckey($this->civ13), ['Verified'])
            ->offsetSet('ooc', new Commands\OOC($this->civ13), ['Verified'])
            ->offsetSet('asay', new Commands\ASay($this->civ13), ['Verified'])
            ->offsetSet('bancheck_centcom', new Commands\BanCheckCentcom($this->civ13), ['Verified'])
            ->offsetSet('bancheck', new Commands\BanCheck($this->civ13), ['Verified'])
            ->offsetSet('getround', new Commands\GetRound($this->civ13), ['Verified']);
        if (isset($this->civ13->role_ids['Paroled'], $this->civ13->channel_ids['parole_logs'])) {
            $this->messageHandler
                ->offsetSet('parole', $this->paroleCommand(true), ['Admin'])
                ->offsetSet('release', $this->paroleCommand(false), ['Admin']);
        }
        if ($this->civ13->ss14verifier !== null) {
            $this->messageHandler->offsetSet('civ14register', new Commands\Civ14Register($this->civ13), ['Chief Technical Officer']);
            $this->messageHandler->offsetSet('civ14unverify', new Commands\Civ14UnVerify($this->civ13), ['Chief Technical Officer']);
        }
        if (isset($this->civ13->ss14verifier, $this->civ13->role_ids['SS14 Verified'])) {
            $this->messageHandler->offsetSet('verifyme', new Commands\Civ14Verify($this->civ13));
        }
        if (isset($this->civ13->role_ids['Verified'])) {
            $this->messageHandler
                ->offsetSets(['approveme', 'aproveme', 'approvme'], new Commands\ApproveMe($this->civ13))
                ->offsetSet('joinroles', new Commands\JoinRoles($this->civ13), ['Chief Technical Officer']);
        }
        if (file_exists(Civ13::insults_path)) {
            $this->messageHandler->offsetSet('insult', new Commands\Insult($this->civ13), ['Verified', 'SS14 Verified']);
        }
        if (isset($this->civ13->folders['typespess_path'], $this->civ13->files['typespess_launch_server_path'])) {
            $this->messageHandler->offsetSet('ts', new Commands\TypeSpess($this->civ13), ['Owner', 'Chief Technical Officer']);
        }
        if (isset($this->civ13->folders['ss14_basedir'])) {
            $this->messageHandler->offsetSet('ss14', new Commands\Civ14Host($this->civ13), ['Owner', 'Chief Technical Officer']);
        }

        $this->__generateServerMessageCommands();
    }

    private function paroleCommand(bool $parole): \Closure
    {
        return function (Message $message, string $command, array $message_filtered) use ($parole): PromiseInterface {
            if (! $item = $this->civ13->verifier->getVerifiedItem($id = Civ13::sanitizeInput(substr($message_filtered['message_content_lower'], strlen($command))))) {
                return $this->civ13->reply($message, "`$id` is not currently verified with a byond username or it does not exist in the cache yet");
            }
            $this->civ13->paroleCkey($ckey = $item['ss13'], $message->user_id, $parole);
            $admin = $this->civ13->verifier->ckeyOf($message->author) ?? $message->author->username;
            $role = $this->civ13->role_ids['Paroled'];
            if (($member = $this->civ13->verifier->getVerifiedMember($item)) && $member->roles->has($role) !== $parole) {
                $parole
                    ? $this->civ13->addDiscordRole($member, $role, "`$admin` ({$message->member->displayname}) paroled `$ckey`")
                    : $this->civ13->removeDiscordRole($member, $role, "`$admin` ({$message->member->displayname}) released `$ckey`");
            }
            if ($channel = $this->discord->getChannel($this->civ13->channel_ids['parole_logs'])) {
                $this->civ13->sendMessage($channel, "`$ckey` (<@{$item['discord']}>) has been " . ($parole ? 'placed on parole' : 'released from parole') . " by `$admin` (<@{$message->user_id}>).");
            }

            return $message->react('👍');
        };
    }

    private function __generateServerMessageCommands(): void
    {
        if (isset($this->civ13->enabled_gameservers['tdm'], $this->civ13->enabled_gameservers['tdm']->basedir)) {
            if (file_exists($this->civ13->enabled_gameservers['tdm']->basedir . Civ13::awards)) {
                $this->messageHandler
                    ->offsetSet('civ13medals', new Commands\Civ13GameServerMedals($this->civ13, $this->civ13->enabled_gameservers['tdm']), ['Verified'])
                    ->offsetSet('civ13listmedals', new Commands\Civ13GameServerListMedals($this->civ13, $this->civ13->enabled_gameservers['tdm']), ['Ambassador']);
            }
            if (file_exists($this->civ13->enabled_gameservers['tdm']->basedir . Civ13::awards_br)) {
                $this->messageHandler->offsetSet('civ13brmedals', new Commands\Civ13GameServerBRMedals($this->civ13, $this->civ13->enabled_gameservers['tdm']), ['Verified']);
            }
        }

        foreach ($this->civ13->enabled_gameservers as &$gameserver) {
            $this->messageHandler
                ->offsetSet("{$gameserver->key}host", new Commands\Civ13GameServerHost($this->civ13, $gameserver), ['Ambassador'])
                ->offsetSet("{$gameserver->key}kill", new Commands\Civ13GameServerKill($this->civ13, $gameserver), ['Ambassador'])
                ->offsetSet("{$gameserver->key}restart", new Commands\Civ13GameServerRestart($this->civ13, $gameserver), ['Ambassador'])
                ->offsetSet("{$gameserver->key}update", new Commands\Civ13GameServerUpdate($this->civ13, $gameserver), ['Ambassador'])
                ->offsetSet("{$gameserver->key}deploy", new Commands\Civ13GameServerDeploy($this->civ13, $gameserver), ['Ambassador'])
                ->offsetSet("{$gameserver->key}manage", new Commands\Civ13GameServerManage($this->civ13, $gameserver), ['Ambassador'])
                ->offsetSet("{$gameserver->key}hoststatus", new Commands\Civ13GameServerHostStatus($this->civ13, $gameserver), ['Ambassador'])
                ->offsetSet("{$gameserver->key}activity", new Commands\Civ13GameServerActivity($this->civ13, $gameserver), ['Ambassador', 'Admin'])
                ->offsetSet("{$gameserver->key}karma", new Commands\Civ13GameServerKarma($this->civ13, $gameserver), ['Ambassador', 'Admin'])
                ->offsetSet("{$gameserver->key}mapswap", new Commands\Civ13GameServerMapSwap($this->civ13, $gameserver), ['Ambassador'])
                ->offsetSet("{$gameserver->key}panic", new Commands\Civ13GameServerPanic($this->civ13, $gameserver), ['Ambassador'])
                ->offsetSet("{$gameserver->key}ban", new Commands\Civ13GameServerBan($this->civ13, $gameserver), ['Admin'])
                ->offsetSet("{$gameserver->key}unban", new Commands\Civ13GameServerUnBan($this->civ13, $gameserver), ['Admin'])
                ->offsetSet("{$gameserver->key}ranking", new Commands\Civ13GameServerRanking($this->civ13, $gameserver), ['Verified'])
                ->offsetSet("{$gameserver->key}rank", new Commands\Civ13GameServerRank($this->civ13, $gameserver), ['Verified']);
            if ($gameserver->game() === 'ps13') {
                $this->messageHandler->offsetSet('fortresses', new Commands\FortressList($this->civ13, $gameserver), [], 'exact', 'Lists the Fortress Mode fortresses.');
            }
        }
        foreach ($this->civ13->civ14_enabled_gameservers as &$gameserver) {
            $this->messageHandler
                ->offsetSet("{$gameserver->key}medals", new Commands\Civ14Medals($this->civ13, $gameserver), ['Verified', 'SS14 Verified']);
        }
        $this->__declareListener();
    }

    private function __declareListener(): void
    {
        if (! $this->messageHandler->first()) {
            $this->logger->debug('No message handlers found!');

            return;
        }

        $this->civ13->discord->on('message', function (Message $message): void {
            if ($message->author->bot || $message->webhook_id) {
                return;
            }
            $context = $this->resolveMessageContext($message);
            if (! $this->handle($message, $context)) {
                if (! $this->civ13->passive_guild_events) {
                    return;
                }
                $this->relayOocMessage($message, $context);
                if (! empty($this->civ13->functions['message'])) {
                    $message_filtered = $context->toFilteredArray();
                    foreach ($this->civ13->functions['message'] as $func) {
                        $func($this->civ13, $message, $message_filtered);
                    }
                }
            }
        });
    }

    /**
     * Relays a plain (non-command) message posted in a server's #ooc or lobby channel in O(1) channel lookup.
     */
    public function relayOocMessage(Message $message, ?MessageContext $context = null): ?PromiseInterface
    {
        $this->refreshChannelMaps();
        $channelId = (string) ($message->channel_id ?? '');
        $lobby = false;
        $gameserver = $this->oocChannelMap[$channelId] ?? null;
        if ($gameserver === null) {
            $gameserver = $this->lobbyChannelMap[$channelId] ?? null;
            if ($gameserver === null) {
                return null;
            }
            $lobby = true;
        }

        $context ??= $this->resolveMessageContext($message);
        $own_guild = $context->ownGuild;
        $is_bot = $context->isBotOrWebhook;
        $is_command = $context->called;

        $ckey = null;
        $banished = false;
        if ($own_guild && ! $is_bot && ! $is_command && isset($this->civ13->verifier)) {
            try {
                $ckey = $this->civ13->verifier->getVerifiedItem($message->author)['ss13'] ?? null;
            } catch (VerifierException) {
                $ckey = $this->civ13->verifier->hasDisplayCache()
                    ? ($this->civ13->verifier->cachedDisplayItem('discord', (string) ($message->author->id ?? ''))['ss13'] ?? null)
                    : null;
            }
            $banished = isset($this->civ13->role_ids['Banished']) && $message->member && $message->member->roles->has($this->civ13->role_ids['Banished']);
            if ($ckey && ! $banished) {
                $banished = $this->civ13->bancheck($ckey, true, true);
            }
        }
        if (! OocAutoRelay::eligible($own_guild, $is_bot, $is_command, $ckey, $banished)) {
            return null;
        }

        $users = [];
        foreach ($message->mentions ?? [] as $user) {
            $users[$user->id] = $message->guild->members->get('id', $user->id)?->nick ?? $user->global_name ?? $user->username;
        }
        $roles = [];
        foreach ($message->mention_roles ?? [] as $role) {
            if ($role) {
                $roles[$role->id] = $role->name;
            }
        }
        $channels = [];
        if (str_contains($message->content, '<#') && preg_match_all('/<#(\d+)>/', $message->content, $matches)) {
            foreach ($matches[1] as $id) {
                if ($channel = $message->guild->channels->get('id', $id)) {
                    $channels[$id] = $channel->name;
                }
            }
        }
        $attachments = count($message->attachments ?? []) + count($message->sticker_items ?? []);
        if (($text = OocAutoRelay::format($message->content, $users, $roles, $channels, $attachments)) === null) {
            return null;
        }
        if ($this->isOocBadwordBlocked($text)) {
            return null;
        }
        if ($lobby ? $gameserver->LobbyMessage($text, $ckey) : $gameserver->OOCMessage($text, $ckey)) {
            return null;
        }

        return $message->react('🔥');
    }

    private function refreshChannelMaps(): void
    {
        $parts = [];
        foreach ($this->civ13->enabled_gameservers ?? [] as $key => $candidate) {
            $parts[] = $key . ':' . spl_object_id($candidate) . ':' . ($candidate->shardOf ?? '') . ':' . ($candidate->ooc ?? '') . ':' . ($candidate->lobby ?? '');
        }
        $sig = implode('|', $parts);
        if ($sig === $this->channelMapSignature) {
            return;
        }

        $this->oocChannelMap = [];
        $this->lobbyChannelMap = [];
        foreach ($this->civ13->enabled_gameservers ?? [] as $candidate) {
            if (($candidate->shardOf ?? '') !== '') {
                continue;
            }
            if (($candidate->ooc ?? '') !== '' && ! isset($this->oocChannelMap[$candidate->ooc])) {
                $this->oocChannelMap[$candidate->ooc] = $candidate;
            }
            if (($candidate->lobby ?? '') !== '' && ! isset($this->lobbyChannelMap[$candidate->lobby])) {
                $this->lobbyChannelMap[$candidate->lobby] = $candidate;
            }
        }
        $this->channelMapSignature = $sig;
    }

    private function isOocBadwordBlocked(string $text): bool
    {
        $badwords = $this->civ13->ooc_badwords ?? [];
        if ($badwords === []) {
            return false;
        }
        if ($this->oocBadwordMatcher === null || $this->lastOocBadwords !== $badwords) {
            $normalized = [];
            foreach ($badwords as $i => $rule) {
                if (! is_array($rule) || ! isset($rule['word'])) {
                    continue;
                }
                if (! ($rule['category'] ?? null)) {
                    $rule['category'] = 'ooc_' . $i;
                }
                $normalized[] = $rule;
            }
            $this->oocBadwordMatcher = BadwordMatcher::forRules($normalized);
            $this->lastOocBadwords = $badwords;
        }

        return $this->oocBadwordMatcher->matchLower(strtolower($text)) !== [];
    }

    public function __call(string $name, array $arguments)
    {
        if (method_exists($this->messageHandler, $name)) {
            return call_user_func_array([$this->messageHandler, $name], $arguments);
        }
        throw new \BadMethodCallException("Method {$name} does not exist.");
    }
}
