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

namespace Civ13\MessageCommand\Commands;

use Civ13\Civ13;
use Civ13\MessageCommand\Civ13MessageCommand;
use Discord\Parts\Channel\Message;
use React\Promise\PromiseInterface;

/**
 * Handles the "ipdata" command.
 */
class IPData extends Civ13MessageCommand
{
    /**
     * @inheritDoc
     */
    public function __invoke(Message $message, string $command, array $message_filtered): PromiseInterface
    {
        $input = trim(substr($message_filtered['message_content'], strlen($command)));
        if ($input === '') {
            return $this->civ13->reply($message, 'Invalid format or no data found. Please use the format: ip_data `ip address`');
        }

        $formatReply = fn (array $data): PromiseInterface => $this->civ13->reply(
            $message,
            $data !== []
                ? json_encode($data, JSON_PRETTY_PRINT)
                : 'Invalid format or no data found. Please use the format: ip_data `ip address`'
        );

        if (
            isset($this->civ13->browser)
            || (new \ReflectionMethod($this->civ13, 'getIpDataAsync'))->getDeclaringClass()->getName() !== Civ13::class
        ) {
            return $this->civ13->getIpDataAsync($input)->then(
                static fn (mixed $data): PromiseInterface => $formatReply(is_array($data) ? $data : []),
                static fn (): PromiseInterface => $formatReply([])
            );
        }

        return $formatReply($this->civ13->getIpData($input));
    }
}
