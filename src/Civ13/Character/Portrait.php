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
 * Decodes the game's character portraits and draws them as PNGs.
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

    /** PNG bytes of one facing, scaled up with hard pixel edges, or null without GD. */
    public static function png(array $facing, int $scale = 4): ?string
    {
        return self::draw([$facing], $scale);
    }

    /**
     * PNG bytes of several facings side by side, or null.
     *
     * @param list<array{0: string, 1: string}> $facings
     */
    public static function draw(array $facings, int $scale = 4): ?string
    {
        if (! function_exists('imagecreatetruecolor') || ! $facings) {
            return null;
        }
        $edge = self::SIZE * $scale;
        $image = imagecreatetruecolor($edge * count($facings), $edge);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        foreach (array_values($facings) as $n => [$palette, $packed]) {
            $plain = self::unpack($packed, self::SIZE * self::SIZE);
            if ($plain === null) {
                continue;
            }
            $colours = [];
            foreach (explode(',', $palette) as $i => $hex) {
                $colours[$i + 1] = imagecolorallocate($image, hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)));
            }
            for ($p = 0; $p < self::SIZE * self::SIZE; $p++) {
                $index = strpos(self::ALPHABET, $plain[$p]);
                if (! $index || ! isset($colours[$index])) {
                    continue;
                }
                $x = $n * $edge + ($p % self::SIZE) * $scale;
                $y = intdiv($p, self::SIZE) * $scale;
                imagefilledrectangle($image, $x, $y, $x + $scale - 1, $y + $scale - 1, $colours[$index]);
            }
        }
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);

        return is_string($png) && $png !== '' ? $png : null;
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
