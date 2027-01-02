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

namespace Civ13\Lifecycle;

use Civ13\Civ13;
use Civ13\Exceptions\FileNotFoundException;
use Civ13\Exceptions\MissingSystemPermissionException;
use Civ13\Exceptions\VerifierException;
use Civ13\Player\BanIndex;
use Civ13\Player\LogIndex;
use Civ13\Server\Ipc;
use Civ13\Verifier;
use Discord\Discord;
use Discord\Parts\User\Member;
use Psr\Log\LoggerInterface;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;

use function React\Promise\all;
use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Handles ban/permaban checks via {@see BanIndex}, O(P + B) ban log backfills via {@see LogIndex},
 * ban/unban IPC emission, log cleanup, panic-bunker checks, and medal ranking reads/writes.
 */
final class BanService
{
    private const string BAN_ACCOUNT = '/^(?:[a-z0-9]{1,64}|d:[0-9]{17,20})$/D';

    public function __construct(
        private readonly string $name,
        private readonly string $basedir,
        private readonly \Closure $discord2banFn,
        private readonly \Closure $discord2unbanFn,
        private readonly string $rankingPath,
        private readonly string $serverdataPath,
        private readonly string $guildId,
        private readonly string $discordFormatted,
        private readonly \Closure $discordFn,
        private readonly LoggerInterface $logger,
        private readonly \Closure $loopFn,
        private readonly BanIndex $banIndex,
        private readonly LogIndex $logIndex,
        private readonly \Closure $extraBanDirectoriesFn,
        private readonly \Closure $appendToWorldsFn,
        private readonly \Closure $banAccountFn,
        private readonly \Closure $canWriteRolesFn,
        private readonly \Closure $addRoleFn,
        private readonly \Closure $removeRoleFn,
        private readonly \Closure $replaceRolesFn,
        private readonly \Closure $sendMessageFn,
        private readonly \Closure $allServersBackfillFn,
        private readonly \Closure $sportsteamBasedirFn,
    ) {
    }

    public function legacyBancheck(string $ckey, bool $useCache = false): bool
    {
        return $this->banIndex->isBanned($this->basedir . Civ13::bans, $ckey, $useCache);
    }

    public function legacyPermabancheck(string $ckey): bool
    {
        return $this->banIndex->isPermabanned($this->basedir . Civ13::bans, $ckey, false);
    }

    public function updateBanCache(string &$bancheckCache): ?string
    {
        $path = $this->basedir . Civ13::bans;
        if (! @file_exists($path)) {
            $this->logger->debug("Unable to open `$path`");

            return null;
        }
        if (($fileContents = @file_get_contents($path)) === false) {
            $this->logger->debug("Unable to read `$path`");

            return null;
        }
        $this->banIndex->invalidate($path);

        return $bancheckCache = $fileContents;
    }

    public function cleanupLogs(): bool
    {
        $bansPath = $this->basedir . Civ13::bans;
        $playerlogsPath = $this->basedir . Civ13::playerlogs;

        return $this->cleanupLogFile($bansPath) && $this->cleanupLogFile($playerlogsPath);
    }

    public function cleanupLogFile(string $path): bool
    {
        if (! @file_exists($path)) {
            $this->logger->warning("Unable to open `$path`");

            return false;
        }
        if (($original = @file_get_contents($path)) === false) {
            $this->logger->warning("Unable to read `$path`");

            return false;
        }
        $original = str_replace('||||||', '|||', $original);
        $rewritten = implode(PHP_EOL, array_unique(explode(PHP_EOL, $original)));
        if ($original === $rewritten) {
            return true;
        }
        if (file_put_contents($path, $rewritten) === false) {
            $this->logger->warning("Unable to write to `$path`");

            return false;
        }
        $this->banIndex->invalidate($path);
        $this->logIndex->invalidate($path);

        return true;
    }

    /**
     * O(P + B) ban log backfill using {@see LogIndex::playerlogMapByCkey()} or a single-pass map.
     */
    public function banlogUpdate(int|string|null $ckey = null, ?string $playerlog = ''): PromiseInterface
    {
        $playerlogsPath = $this->basedir . Civ13::playerlogs;
        $bansPath = $this->basedir . Civ13::bans;
        if (! @touch($playerlogsPath)) {
            $this->logger->warning($err = "Unable to open `$playerlogsPath`");

            return reject(new FileNotFoundException($err));
        }
        if (! @touch($bansPath)) {
            $this->logger->warning($err = "Unable to open `$bansPath`");

            return reject(new FileNotFoundException($err));
        }

        if ($playerlog === null || $playerlog === '') {
            $playerMap = $this->logIndex->playerlogMapByCkey($playerlogsPath);
            if ($playerMap === [] && (! ($raw = @file_get_contents($playerlogsPath)))) {
                $this->logger->warning("Unable to read `$playerlogsPath`");

                return reject(new FileNotFoundException("Unable to read `$playerlogsPath`"));
            }
        } else {
            $playerMap = [];
            foreach (explode('|', $playerlog) as $lsplit) {
                $log = explode(';', trim($lsplit));
                if (isset($log[0], $log[1], $log[2]) && $log[0] !== '') {
                    $playerMap[$log[0]] = ['cid' => $log[2], 'ip' => $log[1]];
                }
            }
        }

        if (! $banlog = @file_get_contents($bansPath)) {
            $this->logger->warning("Unable to read `$bansPath`");

            return reject(new FileNotFoundException("Unable to read `$bansPath`"));
        }

        $this->logger->debug("Updating ban log for {$this->name}. " . ($ckey ? "ckey: $ckey" : 'All bans') . '.');
        $temp = [];
        $oldlist = [];
        foreach (explode('|||', $banlog) as $bsplit) {
            if (trim($bsplit) === '') {
                continue;
            }
            $ban = explode(';', trim($bsplit));
            if (isset($ban[8])) {
                if ($ckey && $ckey != $ban[8]) {
                    continue;
                }
                if (isset($ban[9], $ban[10]) && $ban[9] != '0' && $ban[10] != '0') {
                    $oldlist[] = $bsplit;
                } elseif ($ckey) {
                    $temp[$ban[8]] = $bsplit;
                } else {
                    $temp[] = $bsplit;
                }
            } elseif (! $ckey) {
                $oldlist[] = $bsplit;
            }
        }

        $updated = [];
        foreach ($temp as $bsplit) {
            $a = explode(';', $bsplit);
            if (isset($a[8]) && isset($playerMap[$a[8]])) {
                $a[9] = $playerMap[$a[8]]['cid'];
                $a[10] = $playerMap[$a[8]]['ip'];
                $bsplit = implode(';', $a);
            }
            $updated[] = $bsplit;
        }

        if (! $updated && ($ckey || ! $oldlist)) {
            return resolve('');
        }

        $merged = $updated ? array_merge($oldlist, $updated) : $oldlist;
        $final = trim(preg_replace("/(^[\r\n]*|[\r\n]+)[\s\t]*[\r\n]+/", PHP_EOL, implode('|||' . PHP_EOL, $merged))) . '|||' . PHP_EOL;
        $ckey ? file_put_contents($bansPath, $final, FILE_APPEND) : file_put_contents($bansPath, $final);
        $this->banIndex->invalidate($bansPath);
        $this->logIndex->invalidate($bansPath);

        return resolve($final);
    }

    public function listbans(): string|false
    {
        $fp = $this->basedir . Civ13::bans;
        if (! @touch($fp)) {
            $this->logger->warning("Unable to open `$fp`");

            return false;
        }
        if (! $banlog = @file_get_contents($fp)) {
            $this->logger->warning("Unable to read `$fp`");

            return false;
        }

        return $banlog;
    }

    public function panicCheck(string $ckey, bool $panicBunker, ?Verifier $verifier, array $players, array $roleIds, ?string $staffBotChannelId, callable $banFn): void
    {
        if (! $banReason = $this->evaluatePanicCheck($ckey, $panicBunker, $verifier, $players, $roleIds, $banFn)) {
            return;
        }
        if (! $staffBotChannelId || ! $channel = ($this->discordFn)()?->getChannel($staffBotChannelId)) {
            return;
        }
        ($this->sendMessageFn)($channel, $banReason);
    }

    public function ban(
        bool $legacy,
        array $array,
        ?Verifier $verifier,
        array $roleIds,
        array &$timers,
        ?string $admin = null,
        bool $permanent = false,
    ): string {
        if (! isset($array['ckey'])) {
            return 'You must specify a ckey to ban.';
        }
        if (! is_numeric($array['ckey']) && ! is_string($array['ckey'])) {
            return 'The ckey must be a Byond username or Discord ID.';
        }
        if (! isset($array['duration'])) {
            return 'You must specify a duration to ban for.';
        }
        if ($array['duration'] === '999 years') {
            $permanent = true;
        }
        if (! isset($array['reason'])) {
            return 'You must specify a reason for the ban.';
        }
        $discord = ($this->discordFn)();
        foreach ([$array['duration'], $array['reason'], $admin ?? ($discord->username ?? 'Server')] as $field) {
            if (! is_string($field) || $field === '' || strlen($field) > 8192 || str_contains($field, ':::') || preg_match('/[\r\n\x00]/', $field)) {
                return 'Invalid ban record field.';
            }
        }

        if (is_numeric($array['ckey'] = Civ13::sanitizeInput($array['ckey']))) {
            if (! $account = ($this->banAccountFn)($array['ckey'])) {
                return "Unable to find a ckey for <@{$array['ckey']}>. Please use the ckey instead of the Discord ID.";
            }
            $array['ckey'] = $account;
        }
        if (! preg_match(self::BAN_ACCOUNT, $array['ckey'])) {
            return 'Invalid ban ckey.';
        }
        if (! $legacy) {
            return 'SQL methods are not yet implemented!' . PHP_EOL;
        }

        $result = $this->legacyBan($array, $timers, $admin);
        if (str_starts_with($result, 'Unable to open')) {
            return $result;
        }

        $bansPath = $this->basedir . Civ13::bans;
        $this->banIndex->invalidate($bansPath);
        $this->logIndex->invalidate($bansPath);

        if (($this->canWriteRolesFn)() && $verifier !== null && $member = $verifier->getVerifiedMember($array['ckey'])) {
            if (! $member->roles->has($roleIds['Banished'])) {
                $reasonText = "Banned for {$array['duration']} with the reason {$array['reason']}";
                $permanent
                    ? ($this->replaceRolesFn)($member, [$roleIds['Banished'], $roleIds['Permabanished']], $reasonText)
                    : ($this->addRoleFn)($member, $roleIds['Banished'], $reasonText);
            }
        }

        if (! isset($timers['ban_cleanup_timer'])) {
            $loop = $discord?->getLoop() ?? ($this->loopFn)();
            $timers['ban_cleanup_timer'] = $loop->addTimer(300, function () use (&$timers): void {
                unset($timers['ban_cleanup_timer']);
                $this->cleanupLogs();
            });
        }

        return $result;
    }

    public function unban(
        bool $legacy,
        string $ckey,
        ?Verifier $verifier,
        array $roleIds,
        string &$bancheckCache,
        ?string $admin = null,
    ): PromiseInterface {
        $discord = ($this->discordFn)();
        $admin ??= ($discord->username ?? 'Server');
        if (! preg_match(self::BAN_ACCOUNT, $ckey)) {
            return reject(new \InvalidArgumentException('Invalid unban ckey.'));
        }
        if (! $legacy) {
            return reject(new \LogicException('SQL unban is not implemented.'));
        }

        return $this->legacyUnban($ckey, $admin)->then(function () use ($ckey, $admin, $verifier, $roleIds, $discord, &$bancheckCache): PromiseInterface {
            $roles = [];
            $unlinked = str_starts_with($ckey, 'd:');
            $member = match (true) {
                ! ($this->canWriteRolesFn)() => null,
                $unlinked => $discord?->guilds->get('id', $this->guildId)?->members->get('id', substr($ckey, 2)),
                default => $verifier?->getVerifiedMember($ckey),
            };
            if ($member) {
                if ($member->roles->has($roleIds['Banished'])) {
                    $roles[] = ($this->removeRoleFn)($member, $roleIds['Banished'], "Unbanned by $admin");
                }
                if ($member->roles->has($roleIds['Permabanished'])) {
                    $roles[] = ($this->removeRoleFn)($member, $roleIds['Permabanished'], "Unbanned by $admin")->then(
                        fn () => $unlinked ? $member : ($this->addRoleFn)($member, $roleIds['Verified'], "Unbanned by $admin")
                    );
                }
            }
            foreach (explode(PHP_EOL, $bancheckCache) as $line) {
                if ((count($linesplit = explode(';', trim(str_replace('|||', '', $line)))) >= 9) && ($linesplit[8] === $ckey)) {
                    $bancheckCache = str_replace($line, '', $bancheckCache);
                }
            }
            $bansPath = $this->basedir . Civ13::bans;
            $this->banIndex->removeCkey($bansPath, $ckey);
            $this->logIndex->invalidate($bansPath);

            return all($roles);
        });
    }

    public function getRank(string $ckey): string { return RankingService::getRank($this->rankingPath, $ckey, $this->logger); }
    public function getRanking(): PromiseInterface { return RankingService::getRanking($this->basedir); }
    public function recalculateRanking(): PromiseInterface { return RankingService::recalculateRanking($this->basedir); }
    public function sportsteam(): PromiseInterface { return RankingService::sportsteam(($this->sportsteamBasedirFn)(), $this->logger); }

    private function legacyBan(array $array, array &$timers, ?string $admin = null): string
    {
        $discord = ($this->discordFn)();
        $admin ??= ($discord->username ?? 'Server');
        if (str_starts_with(strtolower($array['duration']), 'perm')) {
            $array['duration'] = '999 years';
        }
        $discord2ban = ($this->discord2banFn)();
        if (! Ipc::append($discord2ban, [$admin, $array['ckey'], $array['duration'], $array['reason']])) {
            $this->logger->warning("Unable to open `{$discord2ban}`");

            return "Unable to open `{$discord2ban}`" . PHP_EOL;
        }
        ($this->appendToWorldsFn)(($this->extraBanDirectoriesFn)(), Civ13::discord2ban, [$admin, $array['ckey'], $array['duration'], $array['reason']]);
        $timer = "banlog_update_{$array['ckey']}";
        if (! isset($timers[$timer])) {
            $loop = $discord?->getLoop() ?? ($this->loopFn)();
            $timers[$timer] = $loop->addTimer(360, function () use ($array, $timer, &$timers): void {
                unset($timers[$timer]);
                if (($playerlog = @file_get_contents($this->basedir . Civ13::playerlogs)) === false) {
                    return;
                }
                ($this->allServersBackfillFn)($array['ckey'], $playerlog);
            });
        }

        return "`$admin` `Server` banned `{$array['ckey']}` from `{$this->name}` for `{$array['duration']}` with the reason `{$array['reason']}`" . PHP_EOL;
    }

    public function legacyUnban(string $ckey, ?string $admin = null): PromiseInterface
    {
        $admin ??= (($this->discordFn)()?->username ?? 'Server');
        $discord2unban = ($this->discord2unbanFn)();
        if (! Ipc::append($discord2unban, [$admin, $ckey])) {
            $this->logger->warning($err = "Unable to open `$discord2unban`");

            return reject(new MissingSystemPermissionException($err));
        }
        ($this->appendToWorldsFn)(($this->extraBanDirectoriesFn)(), Civ13::discord2unban, [$admin, $ckey]);

        return resolve(null);
    }

    public function evaluatePanicCheck(string $ckey, bool $panicBunker, ?Verifier $verifier, array $players, array $roleIds, callable $banFn): string|false
    {
        if (! $panicBunker || $verifier === null) {
            return false;
        }
        try {
            if ($verifier->getVerifiedItem($ckey)) {
                return false;
            }
        } catch (VerifierException $e) {
            $this->logger->warning("Skipped panic bunker check for `$ckey`: {$e->getMessage()}");

            return false;
        }
        if (! @file_exists($this->serverdataPath) || ! $data = @file_get_contents($this->serverdataPath)) {
            $this->logger->warning("Unable to open `{$this->serverdataPath}`");

            return false;
        }
        if (ServerStatusService::explodeServerdata($data)[12] ?? true) {
            return false;
        }
        if (! $guild = ($this->discordFn)()?->guilds->get('id', $this->guildId)) {
            return false;
        }
        if (! $admins = $guild->members->filter(static fn (Member $member): bool => $member->roles->has($roleIds['Admin']))) {
            return false;
        }
        if (! $admins->reduce(static function (bool $carry, Member $member) use ($verifier, $players): bool {
            if ($carry) {
                return true;
            }
            if (! $item = $verifier->get('discord', $member->id)) {
                return false;
            }

            return in_array($item['ss13'], $players, true);
        }, false)) {
            return false;
        }

        return $banFn(['ckey' => $ckey, 'duration' => '999 years', 'reason' => "Byond account `$ckey` must register and be approved to play. Verify at {$this->discordFormatted}"]);
    }
}
