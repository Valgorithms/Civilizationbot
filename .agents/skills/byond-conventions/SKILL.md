---
name: byond-conventions
description: Read and send BYOND/DM data safely from CivilizationBot - JSON booleans, world/Topic framing, agent bridge replies, DM-written files, ckeys, numbers and text.
---

Use this skill whenever the bot reads or sends data for a BYOND game: the
`discord_bridge` agent actions (`AgentBridge`), `world/Topic` packets, DM-written
JSON files (for example Pocket Stronghold 13's `fortress.json` and
`hosting.json`), status packets, or request arguments sent to DM procs.

## First: identify the producer

BYOND and Python do not encode booleans the same way:

- **BYOND/DM** has no JSON boolean type. `TRUE` is `1`, `FALSE` is `0`, and
  `json_encode()` writes them as JSON numbers (`1`/`0`), not `true`/`false`.
  Example live reply: `{"ok":1,"action":"ai_slots","result":{"slots":[...],"jobs":1,"starts":0}}`.
- **Python/launcher** services (for example `scripts/shard-group/shard_group.py`,
  `scripts/player_help_bridge.py`, `tools/transfer_storage/karma.py`) write real
  JSON booleans `true`/`false`.
- **Discord/PHP internals** are neither; their arrays and stored preferences are
  local bot data and may legitimately use strict checks.

Read the DM proc that builds the payload, or the Python writer for a file,
before choosing a check. Mixed producers exist: `ServerDirectory/Directory.php`
accepts `[1, true]` for the game's `gateway` flag, and
`HttpServiceManager::staffWebhookNeedsPing()` accepts `true`, `1` and `'1'`.

## Boolean rule

For any value that may come from BYOND, check truthiness, never identity
against `true`/`false`:

```php
// Good: accepts JSON true/false and BYOND 1/0.
if (! ($decoded['ok'] ?? false)) { ... }
$active = (bool) ($row['active'] ?? false);
$cold = (bool) ($instance['cold'] ?? false);

// Bad: 1 !== true and 0 !== false, so every live BYOND reply is read wrong.
if (($decoded['ok'] ?? false) !== true) { ... }
$active = ($row['active'] ?? false) === true;
$public = ($row['public'] ?? true) !== false; // 0 !== false is true!
if (! is_bool($hosting['allow_private'])) { ... } // DM writes 1/0
```

Rules of thumb:

- `if ($value)`, `! ($value ?? false)`, `(bool) ($value ?? false)` and
  `! empty($value)` are the intended checks. Both `true`/`1` are true and
  `false`/`0` are false. Use the same check for missing keys with an explicit
  default (`?? false` or `?? true` when absent means enabled).
- Do not use `=== true`, `!== true`, `=== false`, `!== false` or `is_bool()` on
  a BYOND-sourced field. PHP's `0 !== false` is true, so a private fortress
  written as `0` reads as public.
- Check for the fields the action contract actually promises; do not quietly
  treat a missing required field as true unless the default is intentional.
- No helper is needed for ordinary checks. Keep the code plain so the
  convention is visible at the read site.

Files currently read from BYOND JSON and using this rule:

- `src/Civ13/World/AgentBridge.php`: `ok` in `call()` and `wake()`, `cold` in
  `hostState()`.
- `src/Civ13/World/AiJobs.php`: `jobs`, `starts`, `active`, `done`.
- `src/Civ13/World/WorkBoards.php`: `board`, `officer` (`urgent` already uses
  `! empty`).
- `src/Civ13/World/Mail.php`: `board`.
- `src/Civ13/FortressDirectory.php`: `public`, `allow_private` (DM
  `fortress.json`/`hosting.json`).

Files written by Python services (leave their schema alone unless that writer
changes): `World/WorldStatus.php` (`launcher-host-status.json`), `PlayerHelp.php`
(`health.json`, where `design_planner` is intentionally the integer `1`), and
`KarmaSnapshot.php` (`shared-records/karma/<ckey>.json`).

## world/Topic and AgentBridge protocol

`AgentBridge` talks to one region's loopback BYOND world port
(`127.0.0.1:<port>`); never connect anywhere else from bot code.

- Request query:
  `agent_control=1&agent=discordbot&token=<token>&action=<action>&args=<url-encoded JSON object>`.
  The token comes from `<group root>/discordbot-token.txt` (trimmed, 32-128
  URL-safe characters). Keep it out of logs and error text.
- Request packet:
  `\x00\x83` + 2-byte big-endian length + 5 zero bytes + `?<query>` + `\x00`.
  The length counts the 5 zero bytes, the query and the trailing NUL:
  `strlen('?'.$query) + 6`. The topic string must stay within the 16-bit
  packet limit; reject oversized requests locally.
- Reply packet: `\x00\x83` + length + body. A body starting with `\x06` is a
  string reply terminated by `\x00`; other/empty bodies are empty or numeric
  replies. Buffer partial packets and return "needs more bytes" until the
  complete frame has arrived. A non-Topic body (for example an HTTP error) is a
  bridge error, not JSON.
- Reply JSON: `{"ok": 1, "action": "...", "result": ...}` on success, or
  `{"ok": 0, "error": "<code>", "detail": "..."}` on failure. Decode `ok` with
  truthiness, then return `result` or throw `AgentBridgeError($error, $detail)`.
  On `unauthorized`, drop the cached token so a rotated token file is reread.
  Common error codes: `disabled`, `address_not_allowed`, `locked_out`,
  `unauthorized`, `rate_limited`, `unknown_action`, `forbidden`,
  `invalid_args`, `not_found`, `refused`, `absent`, `unconfigured`,
  `runtime_error`, `response_too_large`.
- Game replies are capped (60,000 bytes for agent control; the bridge also caps
  its own reply buffer). Do not assume an arbitrarily large JSON result arrives
  whole.
- The game's `swift=1` mode pads short replies up to 4200 bytes because BYOND
  holds replies of 4096 bytes or less; `AgentBridge` does not send it. If a
  producer adds it, rely on the NUL terminator, not the packet length, for text
  end.
- Actions and argument contracts are documented in Civ13's
  `docs/agent-control.md` and the DM source in
  `code/modules/agent_control/agent_discord_bridge.dm`. Keep
  `AgentBridge::ACTIONS` in step with that list and send exactly the documented
  field names.
- `args` must be a JSON object for strict consumers. PHP `json_encode([])`
  produces `[]`, which DM's `json_decode` still returns as a list; pass a named
  array (for example `['discord' => $id]`) for every action that takes fields.

## Sending data TO BYOND

- Send Discord IDs as strings of 17-20 digits (the game validates them with
  `is_discord_id`). Do not coerce them to PHP integers.
- Send character slots and quantities as JSON integers (`1` to `4` for slots;
  quantities validated by the bot and rechecked by the game). DM handlers often
  use `text2num("[req[...]]")`, so numeric strings happen to work, but tests
  assert exact integer arguments.
- Send ckeys canonicalized to BYOND form: lowercase ASCII letters and digits
  only (`ckey()`/`ckeyEx()` semantics). A display `key_name` is not proof of
  account identity; never use it as a ckey. The bot validates ckeys as
  `[a-z0-9]` before sending.
- JSON booleans sent from PHP decode as truthy DM values; DM checks typically
  accept both `TRUE`/`1`. Follow the action contract rather than inventing a
  string `"true"`/`"false"`.
- Treat every game-supplied string as untrusted display text: escape Markdown
  and mentions before putting it in Discord, and bound lengths with
  `mb_substr`/`mb_strlen` because DM strings can contain UTF-8.
- Do not change live configs, tokens, agent scopes or wake/stop worlds from this
  work. Tests use temporary files and injected doubles only.

## Tests for BYOND data

Follow the existing offline bridge tests; do not bootstrap `bot.php`, load
`.env`, register commands or contact a live land.

- `tests/local/fixtures/bridge-doubles.php` provides `FakeConnector`, `packet()`,
  `settle()`, `rejected()` and `check()`. The fake captures decoded query
  arguments so you can assert exact outbound values.
- Cover the BYOND shape, not only JSON booleans: reply with `ok => 1`/`0`,
  numeric `active`, `jobs`, `starts`, `done`, `board`, `officer` and DM-written
  files with `1`/`0`. Keep at least one Python/launcher-shaped fixture where
  that producer uses real booleans.
- For bridge protocol changes, assert packet framing, partial reply buffering,
  refusal and timeout paths, token rotation, and that no reply is invented on
  failure.
- Run the affected standalone scripts with the local PHP, for example:
  `C:\php\php.exe tests\local\ai-jobs.php <autoload>` alongside `mail.php`,
  `work-orders.php`, `work-orders-wake.php`, `work-requests.php`,
  `view-pictures.php` and `fortress-mode.php` when their paths change.
- After editing code, audit for new strict boolean comparisons with
  `rg "=== true|!== true|=== false|!== false" src/Civ13` and check each one's
  producer before leaving it strict.
