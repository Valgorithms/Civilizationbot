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

namespace Civ13\Command\Actions;

use Civ13\Command\BaseAction;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Param;
use Civ13\Command\Registry;
use Civ13\Command\Reply;
use Civ13\Command\Tier;
use Civ13\MessageCommand\Commands\ListAdmins;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\File;
use Discord\Builders\Components\SelectMenuOption;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\StringSelect;
use Discord\Builders\Components\TextDisplay;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civstaff logs`: interactive Components V2 server log explorer with
 * traversal-safe folder browsing, tail previews, and full file downloads.
 */
final class StaffLogs extends BaseAction
{
    public const KEY = 'logs';
    public const ACCENT = 0x5865f2;
    public const TAIL_CHARS = 2500;
    private const ITEMS_PER_PAGE = Registry::MAX_OPTIONS;

    /** @var \Closure(): list<array{key: string, name: string}> */
    private \Closure $servers;
    /** @var \Closure(string, list<string>): array{dirs: list<string>, files: list<string>} */
    private \Closure $list;
    /** @var \Closure(string, list<string>): ?array{name: string, bytes: string} */
    private \Closure $readFile;

    /**
     * Fallback cursor cache used only when a deeply nested path's compact
     * numeric token would exceed {@see CustomId::validValue()} (24 chars).
     *
     * @var array<string, array{kind: string, srv: int, dirs: list<int>, page?: int, file?: int}>
     */
    private array $cursors = [];

    /**
     * @param array{
     *   servers: callable(): list<array{key: string, name: string}>,
     *   list: callable(string, list<string>): array{dirs: list<string>, files: list<string>},
     *   read_file: callable(string, list<string>): ?array{name: string, bytes: string},
     * } $ops
     */
    public function __construct(array $ops)
    {
        $this->servers = \Closure::fromCallable($ops['servers']);
        $this->list = \Closure::fromCallable($ops['list']);
        $this->readFile = \Closure::fromCallable($ops['read_file']);
    }

    public function path(): array
    {
        return ['logs'];
    }

    public function category(): string
    {
        return 'Staff';
    }

    public function label(): string
    {
        return 'Log explorer';
    }

    public function description(): string
    {
        return 'Browse server log folders, preview tails, and download log files';
    }

    public function tier(): Tier
    {
        return Tier::Admin;
    }

    public function params(): array
    {
        return [
            Param::string('path', 'Optional server;folder;file path', false, 160),
        ];
    }

    /** Whether a single path segment is safe (no traversal, slashes, or null bytes). */
    public static function validSegment(string $segment): bool
    {
        return $segment !== ''
            && $segment !== '.'
            && $segment !== '..'
            && ! str_contains($segment, '/')
            && ! str_contains($segment, '\\')
            && ! str_contains($segment, "\0");
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if (! in_array($invocation->source, [Invocation::SOURCE_SLASH, Invocation::SOURCE_HUB], true)) {
            return resolve(Reply::error('The log explorer is private. Use `/civstaff logs`.'));
        }

        $servers = ($this->servers)();
        if ($servers === []) {
            return resolve(Reply::error('No game servers are configured on this bot.'));
        }

        $value = (string) ($invocation->arg('value') ?? '');

        if ($value === 'root') {
            return resolve($this->serverPicker($servers));
        }

        // Fallback short cursor token for deep nesting: t_<hex>
        if (preg_match('/^t_([0-9a-f]{8})$/D', $value, $m)) {
            $cursor = $this->cursors[$m[1]] ?? null;
            if ($cursor === null) {
                return resolve($this->serverPicker($servers));
            }
            if ($cursor['kind'] === 'file') {
                return resolve($this->renderFileByIndex($servers, $cursor['srv'], $cursor['dirs'], (int) ($cursor['file'] ?? 0)));
            }

            return resolve($this->renderDirByIndex($servers, $cursor['srv'], $cursor['dirs'], (int) ($cursor['page'] ?? 0)));
        }

        // Server root folder: s_<srvIdx>_<page>
        if (preg_match('/^s_(\d+)_(\d+)$/D', $value, $m)) {
            return resolve($this->renderDirByIndex($servers, (int) $m[1], [], (int) $m[2]));
        }

        // Nested directory: d_<srvIdx>_<d0-d1-...>_<page>
        if (preg_match('/^d_(\d+)_(\d+(?:-\d+)*)_(\d+)$/D', $value, $m)) {
            $dirIndices = array_map('intval', explode('-', $m[2]));

            return resolve($this->renderDirByIndex($servers, (int) $m[1], $dirIndices, (int) $m[3]));
        }

        // File in server root: f_<srvIdx>_r_<fileIdx>
        if (preg_match('/^f_(\d+)_r_(\d+)$/D', $value, $m)) {
            return resolve($this->renderFileByIndex($servers, (int) $m[1], [], (int) $m[2]));
        }

        // File in nested directory: f_<srvIdx>_<d0-d1-...>_<fileIdx>
        if (preg_match('/^f_(\d+)_(\d+(?:-\d+)*)_(\d+)$/D', $value, $m)) {
            $dirIndices = array_map('intval', explode('-', $m[2]));

            return resolve($this->renderFileByIndex($servers, (int) $m[1], $dirIndices, (int) $m[3]));
        }

        // Direct slash/form path: server;folder;file
        $rawPath = trim((string) ($invocation->arg('path') ?? ''));
        if ($rawPath !== '') {
            return resolve($this->navigatePath($servers, $rawPath));
        }

        return resolve($this->serverPicker($servers));
    }

    /** @param list<array{key: string, name: string}> $servers */
    private function navigatePath(array $servers, string $rawPath): Reply
    {
        $parts = array_map('trim', explode(';', $rawPath));
        // Drop trailing empty segment (e.g. "gaia;2026;") while rejecting internal empties.
        while (count($parts) > 1 && end($parts) === '') {
            array_pop($parts);
        }

        $serverToken = (string) array_shift($parts);
        if (! self::validSegment($serverToken)) {
            return Reply::error('Invalid server name in log path.');
        }

        foreach ($parts as $seg) {
            if (! self::validSegment($seg)) {
                return Reply::error("Invalid log path segment `{$seg}`. Path traversal is not allowed.");
            }
        }

        $srvIdx = null;
        foreach ($servers as $i => $srv) {
            if (strcasecmp($srv['key'], $serverToken) === 0 || strcasecmp($srv['name'], $serverToken) === 0) {
                $srvIdx = $i;
                break;
            }
        }
        if ($srvIdx === null) {
            $keys = implode('`, `', array_map(static fn (array $s): string => $s['key'], $servers));

            return Reply::error("Unknown server `{$serverToken}`. Available servers: `{$keys}`.");
        }

        $srvKey = $servers[$srvIdx]['key'];
        $dirIndices = [];
        $resolvedSegments = [];

        foreach ($parts as $idx => $segment) {
            $listing = $this->safeList($srvKey, $resolvedSegments);
            $dirMatch = array_search($segment, $listing['dirs'], true);
            if ($dirMatch !== false) {
                $dirIndices[] = (int) $dirMatch;
                $resolvedSegments[] = $segment;
                continue;
            }
            $fileMatch = array_search($segment, $listing['files'], true);
            if ($fileMatch !== false && $idx === count($parts) - 1) {
                return $this->renderFile($servers[$srvIdx], $srvIdx, $dirIndices, $resolvedSegments, $segment);
            }

            return Reply::error("Path segment `{$segment}` was not found under `{$servers[$srvIdx]['name']}`.");
        }

        return $this->renderDirByIndex($servers, $srvIdx, $dirIndices, 0);
    }

    /** @param list<array{key: string, name: string}> $servers */
    private function serverPicker(array $servers): Reply
    {
        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new("## 📁 Server Logs\nChoose a game server below to browse its log directories, preview file tails, and download logs."));

        $select = StringSelect::new(CustomId::pick(self::KEY, 'srv'))->setPlaceholder('Choose a server…');
        foreach (array_slice($servers, 0, Registry::MAX_OPTIONS) as $i => $srv) {
            $select->addOption(
                SelectMenuOption::new(Reply::clip($srv['name'], 90), "s_{$i}_0")
                    ->setDescription(Reply::clip("Server key: {$srv['key']}", 90))
            );
        }

        return Reply::v2([$container, ActionRow::new()->addComponent($select)]);
    }

    /**
     * @param list<array{key: string, name: string}> $servers
     * @param list<int>                              $dirIndices
     */
    private function renderDirByIndex(array $servers, int $srvIdx, array $dirIndices, int $page): Reply
    {
        $srv = $servers[$srvIdx] ?? null;
        if ($srv === null) {
            return Reply::error('That game server is no longer available.');
        }

        $segments = $this->resolveSegments($srv['key'], $dirIndices);
        if ($segments === null) {
            return Reply::error('That log folder no longer exists.');
        }

        $listing = $this->safeList($srv['key'], $segments);
        $items = [];
        foreach ($listing['dirs'] as $dIdx => $name) {
            $items[] = ['kind' => 'dir', 'idx' => $dIdx, 'name' => $name];
        }
        foreach ($listing['files'] as $fIdx => $name) {
            $items[] = ['kind' => 'file', 'idx' => $fIdx, 'name' => $name];
        }

        $breadcrumb = $this->breadcrumb($srv['name'], $segments);
        $pages = max(1, (int) ceil(count($items) / self::ITEMS_PER_PAGE));
        $page = max(0, min($page, $pages - 1));
        $slice = array_slice($items, $page * self::ITEMS_PER_PAGE, self::ITEMS_PER_PAGE);

        $dirCount = count($listing['dirs']);
        $fileCount = count($listing['files']);
        $meta = "{$dirCount} ".($dirCount === 1 ? 'folder' : 'folders')." · {$fileCount} ".($fileCount === 1 ? 'file' : 'files')
            .($pages > 1 ? ' · Page '.($page + 1)." of {$pages}" : '');

        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new("## 📁 Logs · {$breadcrumb}\n{$meta}"));

        if ($items === []) {
            $container->addComponent(Separator::new())
                ->addComponent(TextDisplay::new('This folder is empty.'));
        }

        $components = [$container];

        if ($slice !== []) {
            $select = StringSelect::new(CustomId::pick(self::KEY, 'nav'))->setPlaceholder('Open a folder or log file…');
            foreach ($slice as $item) {
                if ($item['kind'] === 'dir') {
                    $token = $this->encodeDirToken($srvIdx, [...$dirIndices, $item['idx']], 0, forPick: true);
                    $select->addOption(
                        SelectMenuOption::new(Reply::clip('📁 '.$item['name'], 90), $token)
                            ->setDescription('Open folder')
                    );
                } else {
                    $token = $this->encodeFileToken($srvIdx, $dirIndices, $item['idx'], forPick: true);
                    $select->addOption(
                        SelectMenuOption::new(Reply::clip('📄 '.$item['name'], 90), $token)
                            ->setDescription('Preview tail & download')
                    );
                }
            }
            $components[] = ActionRow::new()->addComponent($select);
        }

        $nav = ActionRow::new();
        if ($dirIndices !== []) {
            $parentDirs = array_slice($dirIndices, 0, -1);
            $parentToken = $this->encodeDirToken($srvIdx, $parentDirs, 0, forPick: false);
            $nav->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, $parentToken))->setLabel('Up'));
        }
        $nav->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, 'root'))->setLabel('Servers'));
        if ($pages > 1) {
            $prevToken = $this->encodeDirToken($srvIdx, $dirIndices, max(0, $page - 1), forPick: false);
            $nextToken = $this->encodeDirToken($srvIdx, $dirIndices, min($pages - 1, $page + 1), forPick: false);
            $nav->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, $prevToken))->setLabel('Previous')->setDisabled($page === 0));
            $nav->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, $nextToken))->setLabel('Next')->setDisabled($page >= $pages - 1));
        }
        $components[] = $nav;

        return Reply::v2($components);
    }

    /**
     * @param list<array{key: string, name: string}> $servers
     * @param list<int>                              $dirIndices
     */
    private function renderFileByIndex(array $servers, int $srvIdx, array $dirIndices, int $fileIdx): Reply
    {
        $srv = $servers[$srvIdx] ?? null;
        if ($srv === null) {
            return Reply::error('That game server is no longer available.');
        }

        $segments = $this->resolveSegments($srv['key'], $dirIndices);
        if ($segments === null) {
            return Reply::error('That log folder no longer exists.');
        }

        $listing = $this->safeList($srv['key'], $segments);
        $filename = $listing['files'][$fileIdx] ?? null;
        if ($filename === null || ! self::validSegment($filename)) {
            return Reply::error('That log file is no longer available.');
        }

        return $this->renderFile($srv, $srvIdx, $dirIndices, $segments, $filename);
    }

    /**
     * @param array{key: string, name: string} $srv
     * @param list<int>                        $dirIndices
     * @param list<string>                     $dirSegments
     */
    private function renderFile(array $srv, int $srvIdx, array $dirIndices, array $dirSegments, string $filename): Reply
    {
        $file = ($this->readFile)($srv['key'], [...$dirSegments, $filename]);
        if ($file === null || ! isset($file['bytes'])) {
            return Reply::error("Unable to read log file `{$filename}`.");
        }

        $bytes = (string) $file['bytes'];
        $rawName = is_string($file['name'] ?? null) && $file['name'] !== '' ? $file['name'] : $filename;
        $safeName = self::safeLogFilename($rawName);

        $breadcrumb = $this->breadcrumb($srv['name'], [...$dirSegments, $filename]);
        $byteLen = strlen($bytes);
        $tail = $this->tailPreview($bytes);

        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new("## 📄 Logs · {$breadcrumb}\nSize: **".number_format($byteLen).' bytes** · Attached below as `'.$safeName.'`'))
            ->addComponent(Separator::new())
            ->addComponent(TextDisplay::new($tail))
            ->addComponent(File::new($safeName));

        $backToken = $this->encodeDirToken($srvIdx, $dirIndices, 0, forPick: false);
        $nav = ActionRow::new()
            ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, $backToken))->setLabel('Back to folder'))
            ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, 'root'))->setLabel('Servers'));

        return Reply::v2([$container, $nav])->withFile($safeName, $bytes);
    }

    /** @param list<int> $dirIndices @return list<string>|null */
    private function resolveSegments(string $serverKey, array $dirIndices): ?array
    {
        $segments = [];
        foreach ($dirIndices as $dIdx) {
            $listing = $this->safeList($serverKey, $segments);
            $next = $listing['dirs'][$dIdx] ?? null;
            if ($next === null || ! self::validSegment($next)) {
                return null;
            }
            $segments[] = $next;
        }

        return $segments;
    }

    /**
     * @param  list<string>                                $segments
     * @return array{dirs: list<string>, files: list<string>}
     */
    private function safeList(string $serverKey, array $segments): array
    {
        $raw = ($this->list)($serverKey, $segments);
        $dirs = array_values(array_filter(
            array_map('strval', (array) ($raw['dirs'] ?? [])),
            static fn (string $s): bool => self::validSegment($s)
        ));
        $files = array_values(array_filter(
            array_map('strval', (array) ($raw['files'] ?? [])),
            static fn (string $s): bool => self::validSegment($s)
        ));

        return ['dirs' => $dirs, 'files' => $files];
    }

    /** @param list<string> $segments */
    private function breadcrumb(string $serverName, array $segments): string
    {
        $parts = [$serverName, ...$segments];

        return Reply::clip(implode(' / ', $parts), 200);
    }

    private function tailPreview(string $bytes): string
    {
        $trimmed = trim($bytes);
        if ($trimmed === '') {
            return '*File is empty.*';
        }
        $prefix = '';
        if (mb_strlen($trimmed) > self::TAIL_CHARS) {
            $trimmed = mb_substr($trimmed, -self::TAIL_CHARS);
            $prefix = '-# Showing the last '.self::TAIL_CHARS." characters\n";
        }
        $safe = str_replace('```', "`\u{200B}``", $trimmed);

        return $prefix."```text\n{$safe}\n```";
    }

    private static function safeLogFilename(string $raw): string
    {
        $ext = pathinfo($raw, PATHINFO_EXTENSION);
        $stem = pathinfo($raw, PATHINFO_FILENAME);
        $safeExt = preg_replace('/[^a-zA-Z0-9]+/', '', $ext) ?? '';
        $suffix = $safeExt !== '' ? '.'.substr($safeExt, 0, 10) : '.txt';

        return ListAdmins::safeFilename($stem !== '' ? $stem : 'log', $suffix);
    }

    /** @param list<int> $dirs */
    private function encodeDirToken(int $srvIdx, array $dirs, int $page, bool $forPick): string
    {
        $token = $dirs === []
            ? "s_{$srvIdx}_{$page}"
            : "d_{$srvIdx}_".implode('-', $dirs)."_{$page}";
        if ($forPick ? CustomId::validPick($token) : CustomId::validValue($token)) {
            return $token;
        }

        return $this->storeCursor(['kind' => 'dir', 'srv' => $srvIdx, 'dirs' => $dirs, 'page' => $page]);
    }

    /** @param list<int> $dirs */
    private function encodeFileToken(int $srvIdx, array $dirs, int $fileIdx, bool $forPick): string
    {
        $token = $dirs === []
            ? "f_{$srvIdx}_r_{$fileIdx}"
            : "f_{$srvIdx}_".implode('-', $dirs)."_{$fileIdx}";
        if ($forPick ? CustomId::validPick($token) : CustomId::validValue($token)) {
            return $token;
        }

        return $this->storeCursor(['kind' => 'file', 'srv' => $srvIdx, 'dirs' => $dirs, 'file' => $fileIdx]);
    }

    /** @param array{kind: string, srv: int, dirs: list<int>, page?: int, file?: int} $entry */
    private function storeCursor(array $entry): string
    {
        if (count($this->cursors) >= 200) {
            array_shift($this->cursors);
        }
        $hash = substr(hash('sha256', json_encode($entry) ?: ''), 0, 8);
        $this->cursors[$hash] = $entry;

        return "t_{$hash}";
    }
}
