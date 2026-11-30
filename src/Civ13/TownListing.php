<?php

declare(strict_types=1);

namespace Civ13;

/**
 * Towns for the status embed. Each Civ13 world's heartbeat (serverdata.txt) ends with
 * `towns=<titles>;`: its settlements of Village rank or higher, best first, each url-encoded
 * (spaces as `+`) and joined by `&`, e.g. `towns=City+of+Rome+in+the+Lowlands;`. Older worlds
 * write no such field and list no towns. Public facts only: the game shows the same titles to
 * every new character choosing where to start.
 */
final class TownListing
{
    public const FIELD_LIMIT = 1024;
    public const PER_REGION = 5;
    public const TITLE_LIMIT = 100;

    /** @return list<string> Town titles from one heartbeat record, at most PER_REGION. */
    public static function fromServerdata(?string $data): array
    {
        if ($data === null || preg_match_all('/(?:^|;)towns=([^;]*)(?=;)/', $data, $matches) !== 1) {
            return [];
        }
        $towns = [];
        foreach (explode('&', $matches[1][0]) as $encoded) {
            $title = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', urldecode($encoded)) ?? '');
            if ($title === '' || strlen($title) > self::TITLE_LIMIT) {
                continue;
            }
            $towns[] = $title;
            if (count($towns) >= self::PER_REGION) {
                break;
            }
        }

        return $towns;
    }

    /**
     * The embed field, or null with no towns anywhere.
     *
     * @param  array<string, list<string>> $regions Region name => town titles, in world order.
     * @return array{0:string, 1:string}|null       Field name and value.
     */
    public static function field(array $regions, bool $grouped): ?array
    {
        $lines = [];
        $count = 0;
        foreach ($regions as $region => $towns) {
            if (! $towns) {
                continue;
            }
            $count += count($towns);
            $names = implode(', ', array_map([self::class, 'escape'], $towns));
            $lines[] = $grouped ? '**'.self::escape((string) $region).'**: '.$names : $names;
        }
        if (! $lines) {
            return null;
        }
        $value = implode("\n", $lines);
        if (strlen($value) > self::FIELD_LIMIT) {
            $value = substr($value, 0, self::FIELD_LIMIT - 3).'...';
        }

        return ['Towns ('.$count.')', $value];
    }

    private static function escape(string $text): string
    {
        return str_replace(['\\', '*', '_', '~', '`', '|', '>', '@', '#', '<'], '', $text);
    }
}
