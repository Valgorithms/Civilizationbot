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

use Discord\Builders\Components\StringSelect;

/**
 * A form's select that may be left empty. Discord refuses the whole form when
 * `min_values` is 0 without `required: false`, which the library cannot send:
 * it writes `required: true` whenever the field is set.
 */
final class OptionalSelect extends StringSelect
{
    public function jsonSerialize(): array
    {
        return ['min_values' => 0, 'required' => false] + parent::jsonSerialize();
    }
}
