<?php

declare(strict_types=1);

// No Composer, Discord, game or bot bootstrap: the Towns field of the status embed only.
require __DIR__.'/../../src/Civ13/TownListing.php';

use Civ13\TownListing;

function check(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

$record = fn (string $towns): string => '<b>Server Status</b>: Online;<b>Players</b>: 2;realtime=123;ckey_list=alice&bob;allow_vote_restart=1;<b>World activity</b>: busy;<b>Joining</b>: open;'.$towns;

// The field Civ13 writes last: url-encoded titles (spaces as +) joined by &.
$towns = TownListing::fromServerdata($record('towns=City+of+Hillfolk+in+the+Hills&Town+of+Rivermen+in+the+Lowlands;'));
check($towns === ['City of Hillfolk in the Hills', 'Town of Rivermen in the Lowlands'], 'Towns were not decoded in order: '.json_encode($towns));

// A world with no towns, an older world without the field, and no data at all list nothing.
check(TownListing::fromServerdata($record('towns=;')) === [], 'An empty towns field listed something');
check(TownListing::fromServerdata($record('')) === [], 'A record without the field listed something');
check(TownListing::fromServerdata(null) === [], 'A down world listed towns');
// Two fields is malformed: trust neither.
check(TownListing::fromServerdata($record('towns=A;towns=B;')) === [], 'A duplicated field was trusted');

// Encoded separators stay inside a title; control characters and overlong titles are dropped.
$towns = TownListing::fromServerdata($record('towns=Town+of+A%3BB%26C&Village+of%0AX&'.str_repeat('x', 101).';'));
check($towns === ['Town of A;B&C', 'Village of X'], 'Titles were not cleaned: '.json_encode($towns));

// At most five a region.
$many = TownListing::fromServerdata($record('towns='.implode('&', array_map(fn ($i) => "Village+$i", range(1, 8))).';'));
check(count($many) === TownListing::PER_REGION && $many[4] === 'Village 5', 'The per-region cap changed');

// Field text: grouped by region, regions without towns left out, markdown and mentions stripped.
check(TownListing::field(['Gaia' => [], 'Europe' => []], true) === null, 'A group with no towns got a field');
$field = TownListing::field(['Gaia' => ['City of **Rome** in the Plains', 'Town of @everyone'], 'Europe' => [], 'Asia' => ['Village of Edo in the East']], true);
check($field === ['Towns (3)', "**Gaia**: City of Rome in the Plains, Town of everyone\n**Asia**: Village of Edo in the East"], 'Grouped field text changed: '.json_encode($field));
$field = TownListing::field(['Persistence' => ['Town of Rivermen in the Lowlands']], false);
check($field === ['Towns (1)', 'Town of Rivermen in the Lowlands'], 'Single world field changed: '.json_encode($field));
$long = TownListing::field(['Gaia' => array_fill(0, 5, str_repeat('y', 100)), 'Asia' => array_fill(0, 5, str_repeat('z', 100)), 'Europe' => array_fill(0, 5, str_repeat('w', 100))], true);
check(strlen($long[1]) === TownListing::FIELD_LIMIT && str_ends_with($long[1], '...'), 'An overlong field was not cut to fit');

echo "town listing OK\n";
