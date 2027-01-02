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

namespace Civ13\Core;

use Civ13\Moderation\BadwordMatcher;
use Civ13\Player\BanIndex;
use Civ13\Player\CkeyGraphResolver;
use Civ13\Player\IpLookupService;
use Civ13\Player\LogIndex;
use Discord\Discord;
use Psr\Log\LoggerInterface;
use React\EventLoop\LoopInterface;
use React\Http\Browser;

/**
 * Explicit dependency-injection container for core bot services without circular back-references.
 */
final class BotContainer
{
    public readonly JsonStateStore $stateStore;
    public readonly LogIndex $logIndex;
    public readonly BanIndex $banIndex;
    public readonly CkeyGraphResolver $ckeyGraph;
    public readonly IpLookupService $ipLookup;
    public readonly BadwordMatcher $badwordMatcher;
    public readonly ?StatusPresenceService $presence;

    public function __construct(
        public readonly LoopInterface $loop,
        public readonly LoggerInterface $logger,
        public readonly Browser $browser,
        string $filecachePath,
        ?Discord $discord = null,
        string $statusFile = 'status.txt',
        ?JsonStateStore $stateStore = null,
        ?LogIndex $logIndex = null,
        ?BanIndex $banIndex = null,
    ) {
        $this->stateStore = $stateStore ?? new JsonStateStore($filecachePath, $this->loop, $this->logger);
        $this->logIndex = $logIndex ?? new LogIndex($this->logger);
        $this->banIndex = $banIndex ?? new BanIndex($this->logger);
        $this->ckeyGraph = new CkeyGraphResolver($this->logIndex);
        $this->ipLookup = new IpLookupService($this->browser, $this->stateStore);
        $this->badwordMatcher = new BadwordMatcher();
        $this->presence = $discord !== null
            ? new StatusPresenceService($discord, $this->logger, $this->loop, $statusFile)
            : null;
    }
}
