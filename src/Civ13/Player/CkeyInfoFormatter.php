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

namespace Civ13\Player;

use Civ13\Exceptions\VerifierException;
use Civ13\Verifier;
use Discord\Parts\Embed\Embed;

/**
 * Formats ckeyinfo investigation embeds.
 */
final class CkeyInfoFormatter
{
    /**
     * @param array<string, mixed>  $ckeyinfo
     * @param array<string, string> $ages
     * @param array<string, mixed>  $permitted
     * @param callable(string): array $getIpDataFn
     */
    public static function populateEmbed(
        Embed $embed,
        string $ckey,
        array $ckeyinfo,
        ?Verifier $verifier,
        array $ages,
        array $permitted,
        callable $getIpDataFn,
    ): Embed {
        $embed->setTitle($ckey);
        try {
            if ($verifier !== null && $user = $verifier->getVerifiedUser($ckey)) {
                $embed->setAuthor("{$user->username} ({$user->id})", $user->avatar);
            }
        } catch (VerifierException) {
        }
        if (! empty($ckeyinfo['ckeys'])) {
            $embed->addFieldValues('Ckeys', implode(', ', array_map(static fn ($c) => isset($ages[$c]) ? "$c ({$ages[$c]})" : $c, $ckeyinfo['ckeys'])));
        }
        if (! empty($ckeyinfo['discords'])) {
            $embed->addfieldValues('Discord', implode(', ', array_map(static fn ($id) => $id ? "<@{$id}>" : $id, $ckeyinfo['discords'])), true);
        }
        if (! empty($ckeyinfo['ips'])) {
            $embed->addFieldValues('IPs', implode(', ', $ckeyinfo['ips']), true);
        }
        if (! empty($ckeyinfo['cids'])) {
            $embed->addFieldValues('CIDs', implode(', ', $ckeyinfo['cids']), true);
        }
        if (! empty($ckeyinfo['ips'])) {
            $embed->addFieldValues('Regions', implode(', ', array_unique(array_map(static fn ($ip) => $getIpDataFn($ip)['countryCode'] ?? 'unknown', $ckeyinfo['ips']))), true);
        }
        $embed->addfieldValues('Verified', ($ckeyinfo['verification_unavailable'] ?? false) ? 'Unknown (hosted verification unavailable)' : ($ckeyinfo['verified'] ? 'Yes' : 'No'));
        $embed->addfieldValues('Currently Banned', $ckeyinfo['banned'] ? 'Yes' : 'No', true);
        $embed->addfieldValues('Alt Banned', $ckeyinfo['altbanned'] ? 'Yes' : 'No', true);
        $embed->addfieldValues('Ignoring banned alts or new account age', isset($permitted[$ckey]) ? 'Yes' : 'No', true);

        return $embed;
    }
}
