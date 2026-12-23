---
name: server-compatibility
description: Verify CivilizationBot native BYOND server controls, Topic and file relay contracts using isolated adapters.
---

Read `src/Civ13/GameServer.php`, `Server/Ipc.php`, `Server/FileRelay.php`, `Local/AsyncProcess.php` and the host adapter in use (`Local/GaiaHostControl.php`, `Local/ShardRegionControl.php`, `Local/SystemdUnitControl.php` or `NativeLifecycle.php`). BYOND is the only engine; any other `engine` value is rejected. A configured but unavailable host adapter must not fall back to the legacy scripts. Process status and Topic readiness are separate observations.

Runtime SQL is `<basedir>/SQL`; server metadata is `<basedir>/serverdata.txt`. Map names must be in the game's map definitions, never arbitrary user paths or shell text. Coordinate Python/DM contract changes with the Civ13 owner before editing shared contracts. When reading or sending BYOND JSON or file payloads, follow `byond-conventions`: DM `TRUE`/`FALSE` encode as `1`/`0`, so check truthiness instead of comparing strictly to `true`/`false`.

Run `tests/local/server-compatibility.php <autoload>`, `tests/local/controls.php <autoload>` and the matching adapter test in `tests/local/` as applicable. These use temporary files and injected effects or bounded synthetic PHP children, not game servers. Check record framing, denied writes, empty revocation, partial relay lines, failed delivery and lifecycle concurrency. Queueing an IPC record does not prove its application by the game. Actual server probes require separately authorized ports and ownership.
