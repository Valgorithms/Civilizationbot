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
use Civ13\Command\Gate;
use Civ13\Command\Invocation;
use Civ13\Command\Param;
use Civ13\Command\Registry;
use Civ13\Command\Reply;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/** Lists the commands the caller can use and the three ways to run them. */
final class Help extends BaseAction
{
    public function __construct(private readonly Registry $registry, private readonly Gate $gate, private readonly string $prefix = '!')
    {
    }

    public function path(): array
    {
        return ['help'];
    }

    public function category(): string
    {
        return 'General';
    }

    public function label(): string
    {
        return 'Help';
    }

    public function description(): string
    {
        return 'List the commands you can use';
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        $playerRoot = $this->registry->playerRoot;
        $lines = ["Run any of these as a slash command, as a `{$this->prefix}` command, or from `/{$playerRoot} menu`.", ''];
        $older = 0;
        foreach ($this->registry->categories() as $slug => $name) {
            $entries = [];
            foreach ($this->registry->inCategory($slug) as $action) {
                if (! $this->gate->allows($action, $invocation->member)) {
                    continue;
                }
                if ($action instanceof \Civ13\Command\HubOnly) {
                    $older++;
                    continue;
                }
                $args = implode(' ', array_map(fn (Param $p) => $p->required ? "<{$p->name}>" : "[{$p->name}]", $action->params()));
                $usage = $this->registry->rootFor($action).' '.implode(' ', $action->path()).($args ? " $args" : '');
                $entries[] = "`/$usage` or `{$this->prefix}$usage` - ".$action->description();
            }
            if ($entries) {
                $lines[] = "**$name**";
                array_push($lines, ...$entries);
            }
        }

        if ($older) {
            $lines[] = '';
            $lines[] = "Plus $older older `{$this->prefix}` commands; open `/{$playerRoot} menu` to browse and run them.";
        }

        return resolve(Reply::text(implode(PHP_EOL, $lines), 'Commands'));
    }
}
