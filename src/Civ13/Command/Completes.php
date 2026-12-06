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

namespace Civ13\Command;

use React\Promise\PromiseInterface;

/**
 * A command whose slash fields offer Discord autocomplete suggestions, such as
 * the caller's own characters for a slot field. Mark the field with
 * {@see Param::withAutocomplete()}.
 */
interface Completes extends Action
{
    /** Discord shows at most 25 suggestions. */
    public const MAX = 25;

    /**
     * Suggestions for one field.
     *
     * @return array|PromiseInterface list of `['name' => label, 'value' => string|int]`
     */
    public function complete(string $param, string $typed, string $userId): array|PromiseInterface;

}
