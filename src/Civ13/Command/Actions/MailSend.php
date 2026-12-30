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
use Civ13\Command\Completes;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Param;
use Civ13\Command\Reply;
use Civ13\Command\Tier;
use Civ13\World\AgentBridgeError;
use Civ13\World\Mail;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ mail send`: a letter from one of the caller's characters to a fellow
 * member of the same faction in the same land. The game finds the addressee
 * by name, checks the limits and keeps the letter at the faction's board.
 */
final class MailSend extends BaseAction implements Completes
{
    public const KEY = 'mail.send';

    public function __construct(private Mail $mail)
    {
    }

    public function path(): array
    {
        return ['mail', 'send'];
    }

    public function category(): string
    {
        return 'World';
    }

    public function label(): string
    {
        return 'Write a letter';
    }

    public function description(): string
    {
        return 'Write to a fellow member of your faction';
    }

    public function tier(): Tier
    {
        return Tier::Verified;
    }

    public function params(): array
    {
        return [
            Param::string('to', 'A member of your faction, by character name', true, 80)->withAutocomplete(),
            Param::string('letter', 'What the letter says', true, Mail::TEXT),
            Param::integer('from', 'Which of your characters writes it, if more than one can', false)->withAutocomplete(),
        ];
    }

    public function complete(string $param, string $typed, string $userId): array|PromiseInterface
    {
        if (! in_array($param, ['to', 'from'], true)) {
            return [];
        }

        return $this->mail->load($userId)->then(function (array $found) use ($param, $typed) {
            $typed = mb_strtolower(trim($typed));
            $out = [];
            foreach ($found['writers'] as $writer) {
                if ($param === 'from') {
                    $label = "{$writer['slot']}: {$writer['name']} · {$writer['faction']} · {$writer['land']}";
                    if ($typed === '' || str_contains(mb_strtolower($label), $typed)) {
                        $out[$writer['slot']] = ['name' => mb_substr($label, 0, 100), 'value' => $writer['slot']];
                    }
                    continue;
                }
                foreach ($writer['members'] as $member) {
                    if (! isset($out[mb_strtolower($member)]) && ($typed === '' || str_contains(mb_strtolower($member), $typed))) {
                        $out[mb_strtolower($member)] = ['name' => mb_substr("$member · {$writer['faction']}", 0, 100), 'value' => mb_substr($member, 0, 80)];
                    }
                }
            }

            return array_slice(array_values($out), 0, self::MAX);
        }, fn () => []);
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if ($refusal = MailView::privateOnly($invocation)) {
            return resolve($refusal);
        }
        $to = $invocation->arg('to');
        $text = $invocation->arg('letter');
        $slot = $invocation->arg('from');
        if (! is_string($to) || trim($to) === '' || mb_strlen($to) > 80 || ! is_string($text) || trim($text) === '' || mb_strlen($text) > Mail::TEXT || ($slot !== null && (! is_int($slot) || $slot < 1 || $slot > 4))) {
            return resolve(Reply::error('Name a member of your faction and write up to '.Mail::TEXT.' characters.'));
        }
        $to = trim($to);
        $prefix = CustomId::activePrefix();

        return $this->mail->load($invocation->userId)->then(function (array $found) use ($invocation, $to, $text, $slot, $prefix) {
            if (! $found['writers']) {
                return Reply::error("None of your characters in a land that's awake belongs to a faction with a work board.");
            }
            if ($slot === null && $found['unreachable']) {
                // A writer in a silent land might also know the addressee: never guess.
                return Reply::error(Reply::clip('Couldn\'t read letters from '.implode(', ', array_map([WorkOrders::class, 'escape'], $found['unreachable'])).', so the bot can\'t tell which of your characters should write. Try again in a moment, or choose one in `from`.', 1000));
            }
            [$writer, $why] = Mail::pick($found['writers'], $slot, $to);
            if ($writer === null) {
                return Reply::error($why);
            }

            return $this->mail->bridge()->call($writer['port'], 'mail_send', ['discord' => $invocation->userId, 'slot' => $writer['slot'], 'to' => $to, 'text' => $text])->then(
                fn ($result) => $this->mail->load($invocation->userId)->then(fn (array $fresh) => CustomId::withPrefix($prefix, static fn () => MailView::card($fresh, '✉️ '.WorkOrders::escape($writer['name']).' sent a letter to '.WorkOrders::escape(is_string($result['to'] ?? null) ? $result['to'] : $to)
                    .(is_int($result['minutes'] ?? null) ? '. It arrives in about '.max(1, $result['minutes']).' minute'.(max(1, $result['minutes']) === 1 ? '' : 's').'.' : '.')))),
                fn (\Throwable $e) => match (true) {
                    $e instanceof AgentBridgeError && in_array($e->code_name, WorkOrders::REFUSALS, true) => Reply::error('The board refused: '.$e->getMessage()),
                    $e instanceof AgentBridgeError && in_array($e->code_name, Mail::UNSUPPORTED, true) => Reply::error("That land can't take letters from Discord yet. Nothing was sent."),
                    default => Reply::error('No answer came back from the land, so the letter may or may not have gone. Check `/civ mail view` before writing again.'),
                }
            );
        });
    }
}
