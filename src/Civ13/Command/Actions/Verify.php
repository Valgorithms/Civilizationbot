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
use Civ13\Command\Reply;
use Civ13\Command\Tier;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use Discord\Parts\User\Member;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ verify [ckey]`: unified Components V2 verification card for Civ13
 * (BYOND in-game code or profile token) and Civ14 (SS14 OAuth + medal check).
 */
final class Verify extends BaseAction
{
    public const KEY = 'verify';
    public const ACCENT_OK = 0x2ecc71;
    public const ACCENT_PENDING = 0x5865f2;
    public const ACCENT_ERROR = 0xd83c3e;

    /** @var \Closure(string, ?Member): array */
    private \Closure $status;
    /** @var \Closure(string): string */
    private \Closure $issueCode;
    /** @var \Closure(?Member, string): PromiseInterface */
    private \Closure $restoreCiv13Role;
    /** @var \Closure(string, string, ?Member): string */
    private \Closure $processByond;
    /** @var \Closure(?Member): PromiseInterface */
    private \Closure $processSs14;

    /**
     * @param array{
     *   status: callable(string, ?Member): array,
     *   issue_code: callable(string): string,
     *   restore_civ13_role: callable(?Member, string): PromiseInterface,
     *   process_byond: callable(string, string, ?Member): string,
     *   process_ss14: callable(?Member): PromiseInterface,
     * } $ops
     */
    public function __construct(array $ops)
    {
        $this->status = \Closure::fromCallable($ops['status']);
        $this->issueCode = \Closure::fromCallable($ops['issue_code']);
        $this->restoreCiv13Role = \Closure::fromCallable($ops['restore_civ13_role']);
        $this->processByond = \Closure::fromCallable($ops['process_byond']);
        $this->processSs14 = \Closure::fromCallable($ops['process_ss14']);
    }

    public function path(): array
    {
        return ['verify'];
    }

    public function tier(): Tier
    {
        return Tier::Everyone;
    }

    public function category(): string
    {
        return 'Account';
    }

    public function label(): string
    {
        return 'Verify account';
    }

    public function description(): string
    {
        return 'Link your BYOND (Civ13) or SS14 (Civ14) account';
    }

    public function ephemeral(): bool
    {
        return true;
    }

    public function params(): array
    {
        return [
            Param::string('ckey', 'Optional BYOND username for profile verification', false, 64),
        ];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if (! in_array($invocation->source, [Invocation::SOURCE_SLASH, Invocation::SOURCE_HUB], true)) {
            return resolve(Reply::error('Account verification is private so codes and tokens stay secret. Use `/civ verify` or `/civ menu`.'));
        }

        $status = $this->readStatus($invocation->userId, $invocation->member);
        if ($status['softbanned']) {
            return resolve($this->card($status, '⚠️ This account is currently under investigation.', self::ACCENT_ERROR));
        }

        $ckey = trim((string) ($invocation->arg('ckey') ?? ''));
        $value = (string) ($invocation->arg('value') ?? '');

        if ($ckey !== '') {
            if ($status['read_only']) {
                return resolve(Reply::error('This bot uses a read-only verification list. Run `/civ verify` on the main CivilizationBot to link your BYOND account.'));
            }
            if ($status['civ13_ckey'] !== null) {
                if (! $status['civ13_role']) {
                    return $this->doRestore($invocation, $status['civ13_ckey']);
                }

                return resolve($this->card(
                    $status,
                    '✅ You are already verified as `'.self::safeCode($status['civ13_ckey']).'` with the **Verified** role.',
                    self::ACCENT_OK
                ));
            }

            $result = (string) ($this->processByond)($ckey, $invocation->userId, $invocation->member);
            $fresh = $this->readStatus($invocation->userId, $invocation->member);
            $accent = $fresh['civ13_ckey'] !== null
                ? self::ACCENT_OK
                : (self::looksLikeError($result) ? self::ACCENT_ERROR : self::ACCENT_PENDING);

            return resolve($this->card($fresh, $result, $accent));
        }

        if ($value === 'profile') {
            if ($status['read_only']) {
                return resolve(Reply::error('This bot uses a read-only verification list. Run `/civ verify` on the main CivilizationBot to link your BYOND account.'));
            }

            return resolve($this->card($status, 'Enter your BYOND username (ckey) to link via your BYOND profile.', self::ACCENT_ERROR));
        }

        if ($value === 'code') {
            if ($status['read_only']) {
                return resolve(Reply::error('This bot uses a read-only verification list. Run `/civ verify` on the main CivilizationBot for an in-game verification code.'));
            }
            if ($status['civ13_ckey'] !== null) {
                if (! $status['civ13_role']) {
                    return $this->doRestore($invocation, $status['civ13_ckey']);
                }

                return resolve($this->card(
                    $status,
                    '✅ You are already verified as `'.self::safeCode($status['civ13_ckey']).'`.',
                    self::ACCENT_OK
                ));
            }

            $codeMessage = (string) ($this->issueCode)($invocation->userId);

            return resolve($this->card($status, $codeMessage, self::ACCENT_PENDING));
        }

        if ($value === 'restore') {
            if ($status['read_only']) {
                return resolve(Reply::error('Role restoration is unavailable on a read-only bot. Run `/civ verify` on the main CivilizationBot.'));
            }
            if ($status['civ13_ckey'] === null) {
                return resolve($this->card($status, 'Your Discord account is not linked to a BYOND key yet.', self::ACCENT_ERROR));
            }
            if ($status['civ13_role']) {
                return resolve($this->card($status, '✅ You already have the **Verified** role.', self::ACCENT_OK));
            }

            return $this->doRestore($invocation, $status['civ13_ckey']);
        }

        if ($value === 'ss14') {
            if (! $status['ss14_available']) {
                return resolve($this->card($status, 'SS14 verification is not available right now.', self::ACCENT_ERROR));
            }
            if ($status['ss14_linked']) {
                return resolve($this->card($status, '✅ You already have the **SS14 Verified** role.', self::ACCENT_OK));
            }
            $steps = $status['ss14_steps'];
            if (! ($steps['discord'] && $steps['ss14'] && $steps['medal'])) {
                return resolve($this->card($status, 'Complete all three SS14 verification steps first, then click **Check status**.', self::ACCENT_PENDING));
            }

            $prefix = CustomId::activePrefix();

            return resolve(null)->then(fn () => ($this->processSs14)($invocation->member))->then(
                function (mixed $result) use ($invocation, $prefix): Reply {
                    $message = is_string($result) && trim($result) !== ''
                        ? trim($result)
                        : 'SS14 verification completed.';
                    $fresh = $this->readStatus($invocation->userId, $invocation->member);
                    $accent = self::looksLikeError($message)
                        ? self::ACCENT_ERROR
                        : (($fresh['ss14_linked'] || ($fresh['civ13_ckey'] !== null && $fresh['civ13_role'])) ? self::ACCENT_OK : self::ACCENT_PENDING);

                    return CustomId::withPrefix($prefix, fn () => $this->card($fresh, $message, $accent));
                },
                fn (\Throwable $e): Reply => CustomId::withPrefix($prefix, fn () => $this->card(
                    $status,
                    '⚠️ SS14 verification failed: '.Reply::clip($e->getMessage(), 300),
                    self::ACCENT_ERROR
                ))
            );
        }

        return resolve($this->card($status));
    }

    private function doRestore(Invocation $invocation, string $ckey): PromiseInterface
    {
        $prefix = CustomId::activePrefix();

        return resolve(null)->then(fn () => ($this->restoreCiv13Role)($invocation->member, $ckey))->then(
            function () use ($invocation, $ckey, $prefix): Reply {
                $fresh = $this->readStatus($invocation->userId, $invocation->member);
                $fresh['civ13_role'] = true;

                return CustomId::withPrefix($prefix, fn () => $this->card(
                    $fresh,
                    '✅ Restored the **Verified** role for `'.self::safeCode($ckey).'`.',
                    self::ACCENT_OK
                ));
            },
            fn (\Throwable $e): Reply => CustomId::withPrefix($prefix, fn () => $this->card(
                $this->readStatus($invocation->userId, $invocation->member),
                '⚠️ Could not restore your **Verified** role right now. Please try again or contact staff.',
                self::ACCENT_ERROR
            ))
        );
    }

    /**
     * @return array{
     *   civ13_ckey: ?string,
     *   civ13_role: bool,
     *   ss14_linked: bool,
     *   ss14_available: bool,
     *   read_only: bool,
     *   softbanned: bool,
     *   dwa_url: string,
     *   ss14_url: string,
     *   ss14_steps: array{discord: bool, ss14: bool, medal: bool},
     * }
     */
    private function readStatus(string $userId, ?Member $member): array
    {
        $raw = ($this->status)($userId, $member);
        $ckey = is_string($raw['civ13_ckey'] ?? null) && trim($raw['civ13_ckey']) !== '' ? trim($raw['civ13_ckey']) : null;
        $steps = is_array($raw['ss14_steps'] ?? null) ? $raw['ss14_steps'] : [];

        return [
            'civ13_ckey' => $ckey,
            'civ13_role' => (bool) ($raw['civ13_role'] ?? false),
            'ss14_linked' => (bool) ($raw['ss14_linked'] ?? false),
            'ss14_available' => (bool) ($raw['ss14_available'] ?? false),
            'read_only' => (bool) ($raw['read_only'] ?? false),
            'softbanned' => (bool) ($raw['softbanned'] ?? false),
            'dwa_url' => is_string($raw['dwa_url'] ?? null) ? trim($raw['dwa_url']) : '',
            'ss14_url' => is_string($raw['ss14_url'] ?? null) ? trim($raw['ss14_url']) : '',
            'ss14_steps' => [
                'discord' => (bool) ($steps['discord'] ?? false),
                'ss14' => (bool) ($steps['ss14'] ?? false),
                'medal' => (bool) ($steps['medal'] ?? false),
            ],
        ];
    }

    /**
     * @param array{
     *   civ13_ckey: ?string,
     *   civ13_role: bool,
     *   ss14_linked: bool,
     *   ss14_available: bool,
     *   read_only: bool,
     *   softbanned: bool,
     *   dwa_url: string,
     *   ss14_url: string,
     *   ss14_steps: array{discord: bool, ss14: bool, medal: bool},
     * } $status
     */
    private function card(array $status, ?string $notice = null, ?int $accentOverride = null): Reply
    {
        $civ13Verified = $status['civ13_ckey'] !== null && $status['civ13_role'];
        $accent = $accentOverride ?? match (true) {
            $status['softbanned'] => self::ACCENT_ERROR,
            $civ13Verified => self::ACCENT_OK,
            default => self::ACCENT_PENDING,
        };

        $lines = ['## Account Verification'];
        if ($status['softbanned']) {
            $lines[] = '⛔ **Civ13 (BYOND):** Under investigation';
        } elseif ($civ13Verified) {
            $lines[] = '✅ **Civ13 (BYOND):** Verified as `'.self::safeCode((string) $status['civ13_ckey']).'`';
        } elseif ($status['civ13_ckey'] !== null) {
            $lines[] = '⚠️ **Civ13 (BYOND):** Linked as `'.self::safeCode($status['civ13_ckey']).'` (missing Verified role)';
        } else {
            $lines[] = '⏳ **Civ13 (BYOND):** Not linked';
        }

        if ($status['ss14_linked']) {
            $lines[] = '✅ **Civ14 (SS14):** Verified';
        } elseif ($status['ss14_available']) {
            $lines[] = '⏳ **Civ14 (SS14):** Not yet verified';
        }

        $container = Container::new()->setAccentColor($accent)
            ->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new(implode("\n", $lines)))
                    ->setAccessory(
                        Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, 'refresh'))
                            ->setLabel('Check status')
                    )
            );

        if ($notice !== null && trim($notice) !== '') {
            $container->addComponent(Separator::new())
                ->addComponent(TextDisplay::new(Reply::clip(trim($notice), 2000)));
        }

        if (! $status['softbanned']) {
            if ($status['civ13_ckey'] === null) {
                $container->addComponent(Separator::new());
                if (! $status['read_only']) {
                    $container->addComponent(
                        Section::new()
                            ->addComponent(TextDisplay::new(
                                "**Civ13 In-Game Verification (Recommended)**\n"
                                .'Get a private single-use code, join any Civ13 server, open the **OOC** tab, and click **Verify Discord**.'
                            ))
                            ->setAccessory(
                                Button::new(Button::STYLE_PRIMARY, CustomId::act(self::KEY, 'code'))
                                    ->setLabel('Get in-game code')
                            )
                    );
                } else {
                    $container->addComponent(TextDisplay::new(
                        "**Civ13 Verification**\n"
                        .'This bot uses a read-only verification list. Run `/civ verify` on the main CivilizationBot to link your BYOND account.'
                    ));
                }
            } elseif (! $status['civ13_role'] && ! $status['read_only']) {
                $container->addComponent(Separator::new())
                    ->addComponent(
                        Section::new()
                            ->addComponent(TextDisplay::new(
                                "**Restore Verified Role**\n"
                                .'Your BYOND account `'.self::safeCode($status['civ13_ckey']).'` is linked, but your **Verified** role is missing.'
                            ))
                            ->setAccessory(
                                Button::new(Button::STYLE_SUCCESS, CustomId::act(self::KEY, 'restore'))
                                    ->setLabel('Restore role')
                            )
                    );
            }

            if ($status['ss14_available'] && ! $status['ss14_linked']) {
                $steps = $status['ss14_steps'];
                $container->addComponent(Separator::new())
                    ->addComponent(TextDisplay::new('### Civ14 (SS14) Verification'));

                if ($steps['discord']) {
                    $container->addComponent(TextDisplay::new('✅ 1. Your Discord account is linked.'));
                } elseif ($status['dwa_url'] !== '') {
                    $container->addComponent(
                        Section::new()
                            ->addComponent(TextDisplay::new('❌ 1. Link your Discord account.'))
                            ->setAccessory(
                                Button::link($status['dwa_url'])
                                    ->setLabel('Link Discord')
                            )
                    );
                } else {
                    $container->addComponent(TextDisplay::new('❌ 1. Link your Discord account.'));
                }

                if ($steps['ss14']) {
                    $container->addComponent(TextDisplay::new('✅ 2. Your SS14 account is linked.'));
                } elseif ($status['ss14_url'] !== '') {
                    $container->addComponent(
                        Section::new()
                            ->addComponent(TextDisplay::new('❌ 2. Link your SS14 account.'))
                            ->setAccessory(
                                Button::link($status['ss14_url'])
                                    ->setLabel('Link SS14')
                            )
                    );
                } else {
                    $container->addComponent(TextDisplay::new('❌ 2. Link your SS14 account.'));
                }

                if ($steps['discord'] && $steps['ss14'] && $steps['medal']) {
                    $container->addComponent(
                        Section::new()
                            ->addComponent(TextDisplay::new('✅ 3. You have earned at least one SS14 medal.'))
                            ->setAccessory(
                                Button::new(Button::STYLE_SUCCESS, CustomId::act(self::KEY, 'ss14'))
                                    ->setLabel('Complete SS14')
                            )
                    );
                } else {
                    $container->addComponent(TextDisplay::new(
                        $steps['medal']
                            ? '✅ 3. You have earned at least one SS14 medal.'
                            : '❌ 3. Earn at least one medal by playing Civ14.'
                    ));
                }
            }
        }

        $bottom = ActionRow::new();
        if (! $status['softbanned'] && $status['civ13_ckey'] === null && ! $status['read_only']) {
            $bottom->addComponent(
                Button::new(Button::STYLE_SECONDARY, CustomId::open(self::KEY, 'profile'))
                    ->setLabel('Link by BYOND profile')
            );
        }
        $bottom->addComponent(
            Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, 'status'))
                ->setLabel('Check status')
        );

        return Reply::v2([$container, $bottom]);
    }

    private static function safeCode(string $value): string
    {
        return str_replace(['`', "\r", "\n"], '', trim($value));
    }

    private static function looksLikeError(string $message): bool
    {
        $lower = strtolower($message);
        foreach (['invalid', 'under investigation', 'banned', 'never been seen', 'not available', 'failed', 'error', 'unable', 'read-only', 'must be at least'] as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }
}
