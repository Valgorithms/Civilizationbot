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

namespace Civ13\Character;

/**
 * Decodes the game's character portraits and draws them as PNGs, in plain PHP.
 *
 * Four-facing records (Civ13 character_portraits.dm): per facing
 * `[palette, packed]`, palette "#rrggbb,..." with entry 1 first, one
 * character per pixel from ALPHABET ("0" empty), runs written "c~n.".
 * The sheet's older front portrait (painting codec) is `[32, 32, palette, packed]`
 * with hex digits and palette entry 0 as the empty backdrop. Both decode here.
 */
final class Portrait
{
    public const SIZE = 32;
    public const FACINGS = ['south', 'north', 'east', 'west'];
    public const LABELS = ['south' => 'Front', 'north' => 'Back', 'east' => 'Right side', 'west' => 'Left side'];
    public const ALPHABET = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-_';
    private const MAX_PACKED = 4096;

    /** Expands "c~n." runs; null unless it comes out exactly $count characters from ALPHABET. */
    public static function unpack(string $packed, int $count): ?string
    {
        if ($packed === '' || strlen($packed) > self::MAX_PACKED || ! preg_match('/^([0-9a-zA-Z_-]|~\d{1,4}\.)+$/D', $packed)) {
            return null;
        }
        $out = '';
        $last = null;
        $length = strlen($packed);
        for ($i = 0; $i < $length; $i++) {
            $c = $packed[$i];
            if ($c === '~') {
                $end = strpos($packed, '.', $i);
                $run = (int) substr($packed, $i + 1, $end - $i - 1);
                if ($last === null || $run < 1 || strlen($out) + $run - 1 > $count) {
                    return null;
                }
                $out .= str_repeat($last, $run - 1);
                $i = $end;
                continue;
            }
            $out .= $c;
            $last = $c;
            if (strlen($out) > $count) {
                return null;
            }
        }

        return strlen($out) === $count ? $out : null;
    }

    /** A four-facing entry if it is exactly what it claims to be. @return array{0: string, 1: string}|null */
    public static function valid(mixed $facing): ?array
    {
        if (! is_array($facing) || count($facing) !== 2 || ! is_string($facing[0] ?? null) || ! is_string($facing[1] ?? null)) {
            return null;
        }
        [$palette, $packed] = $facing;
        if (! preg_match('/^#[0-9a-f]{6}(,#[0-9a-f]{6}){0,62}$/D', $palette)) {
            return null;
        }
        $plain = self::unpack($packed, self::SIZE * self::SIZE);
        if ($plain === null || self::maxIndex($plain) > count(explode(',', $palette))) {
            return null;
        }

        return [$palette, $packed];
    }

    /** The sheet's 16-colour front portrait if valid, as a facing entry (backdrop dropped). @return array{0: string, 1: string}|null */
    public static function validLegacy(mixed $portrait): ?array
    {
        if (! is_array($portrait) || count($portrait) !== 4 || ($portrait[0] ?? null) !== self::SIZE || ($portrait[1] ?? null) !== self::SIZE
            || ! is_string($portrait[2] ?? null) || ! is_string($portrait[3] ?? null)
            || ! preg_match('/^#[0-9a-f]{6}(,#[0-9a-f]{6}){0,15}$/D', $portrait[2]) || ! preg_match('/^[0-9a-f~.0-9]+$/D', $portrait[3])) {
            return null;
        }
        $colours = explode(',', $portrait[2]);
        array_shift($colours); // entry 0 is the empty backdrop, which is index 0 here too

        return self::valid([$colours ? implode(',', $colours) : '#000000', $portrait[3]]);
    }

    /** PNG bytes of one facing, scaled up with hard pixel edges, or null. */
    public static function png(array $facing, int $scale = 4): ?string
    {
        return self::draw([$facing], $scale);
    }

    /**
     * PNG bytes of several facings side by side, or null. Written here in plain
     * PHP (an indexed-colour PNG with a transparent entry 0), so no image
     * extension is needed; the bytes go to Discord as message attachments.
     *
     * @param list<array{0: string, 1: string}> $facings
     */
    public static function draw(array $facings, int $scale = 4): ?string
    {
        $scale = max(1, min(8, $scale));
        $facings = array_values($facings);
        if (! $facings || count($facings) > 4) {
            return null;
        }
        $palette = "\0\0\0"; // entry 0: transparent
        $rows = array_fill(0, self::SIZE, '');
        foreach ($facings as [$colours, $packed]) {
            $plain = self::unpack((string) $packed, self::SIZE * self::SIZE);
            $hexes = explode(',', (string) $colours);
            if ($plain === null || self::maxIndex($plain) > count($hexes)) {
                return null;
            }
            $base = intdiv(strlen($palette), 3) - 1; // this facing's colour 1 is entry $base + 1
            foreach ($hexes as $hex) {
                $palette .= (string) hex2bin(substr($hex, 1, 6));
            }
            for ($y = 0; $y < self::SIZE; $y++) {
                $row = '';
                for ($x = 0; $x < self::SIZE; $x++) {
                    $index = (int) strpos(self::ALPHABET, $plain[$y * self::SIZE + $x]);
                    $row .= str_repeat(chr($index ? $base + $index : 0), $scale);
                }
                $rows[$y] .= $row;
            }
        }
        $raw = '';
        foreach ($rows as $row) {
            $line = "\0".$row; // filter type 0 (none) per scanline
            $raw .= str_repeat($line, $scale);
        }
        $width = self::SIZE * $scale * count($facings);
        $height = self::SIZE * $scale;
        $entries = intdiv(strlen($palette), 3);

        return "\x89PNG\r\n\x1a\n"
            .self::chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 3, 0, 0, 0))
            .self::chunk('PLTE', $palette)
            .self::chunk('tRNS', "\0".str_repeat("\xff", $entries - 1))
            .self::chunk('IDAT', self::zlib($raw))
            .self::chunk('IEND', '');
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }

    /** A zlib stream: compressed when the zlib extension is there, stored blocks otherwise. */
    private static function zlib(string $data, bool $compress = true): string
    {
        if ($compress && function_exists('gzcompress') && is_string($packed = gzcompress($data, 9))) {
            return $packed;
        }
        $out = "\x78\x01";
        $blocks = str_split($data, 65535);
        foreach ($blocks as $i => $block) {
            $length = strlen($block);
            $out .= chr($i === count($blocks) - 1 ? 1 : 0).pack('vv', $length, $length ^ 0xffff).$block;
        }
        $a = 1;
        $b = 0;
        foreach (str_split($data, 4096) as $piece) {
            foreach (unpack('C*', $piece) as $byte) {
                $a += $byte;
                $b += $a;
            }
            $a %= 65521;
            $b %= 65521;
        }

        return $out.pack('N', ($b << 16) | $a);
    }

    private static function maxIndex(string $plain): int
    {
        $top = 0;
        foreach (count_chars($plain, 3) === '' ? [] : str_split(count_chars($plain, 3)) as $c) {
            $top = max($top, (int) strpos(self::ALPHABET, $c));
        }

        return $top;
    }
}
