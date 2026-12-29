---
name: server-compatibility
description: Verify CivilizationBot native BYOND server controls, Topic/file relay contracts, and opt-in Rigmesh RM01 IPC bridge using isolated adapters.
---

## Native BYOND server controls

Read `src/Civ13/GameServer.php`, `Server/Ipc.php`, `Server/FileRelay.php`, `Local/AsyncProcess.php` and the host adapter in use (`Local/GaiaHostControl.php`, `Local/ShardRegionControl.php`, `Local/SystemdUnitControl.php` or `NativeLifecycle.php`). BYOND is the only engine; any other `engine` value is rejected. A configured but unavailable host adapter must not fall back to the legacy scripts. Process status and Topic readiness are separate observations.

Runtime SQL is `<basedir>/SQL`; server metadata is `<basedir>/serverdata.txt`. Map names must be in the game's map definitions, never arbitrary user paths or shell text. Coordinate Python/DM contract changes with the Civ13 owner before editing shared contracts. When reading or sending BYOND JSON or file payloads, follow `byond-conventions`: DM `TRUE`/`FALSE` encode as `1`/`0`, so check truthiness instead of comparing strictly to `true`/`false`.

## Hosted BYOND game Discord onboarding

Every BYOND game hosted through the BYOND server manager (`byond-server-manager` / `D:/Civ13Regions/*.json`) must have all three wired together:

1. **Public HTTPS BYOND join page**: a script-free static redirect page in `Civ13/civ13.github.io` (`<slug>/index.html`, live at `https://civ13.github.io/<slug>/`, or an operator-verified `https://civ13.com/<slug>/` shortlink) with `<meta http-equiv="refresh" content="0; url=byond://<public_host>:<front_door_port>">` targeting the game's front-door/gateway port (never a linked region, fortress slot, or standby port), validated by `tools/test_persistence_join.py`.
2. **Discord status channel and category**: its own player-count/status channel under `❗ Important ❗` (`#<slug>-0`, tracked in `options.status_channels` or `servers.<key>.playercount`) AND its own Discord category (`<Game Name>` containing `#<slug>`, `#ooc-<slug>`, `#lobby-<slug>`, `#asay-<slug>`, `#ic-<slug>`).
3. **Play button on the status card**: set `"play": {"url": "https://..."}` on the game's `status_channels` / `servers` entry (see `docs/server-play-button.md`) so `StatusChannelWatcher` / `GameServer` renders the Components V2 **Play** link button (`ServerPlayLink::fromConfig()`). Non-BYOND `card_server` targets (such as MTG) omit `byond://` play links.

## PS13 Fortress Mode & AgentBridge contract

- `Valgorithms/PS13-Bot` is deprecated and archived; all Pocket Stronghold 13 (PS13) Discord features belong in `Civilizationbot`.
- `src/Civ13/World/AgentBridge.php`:
  - `AgentBridge::fortresses()` / `fortressRegions()` discover awake `PS13_LOBBY` and `PS13_FORT` entries (`PS13_KINDS`) in `launcher-host-status.json` (`WorldStatus::FILE`), while `AgentBridge::awake()` stays Civ13-only.
  - `AgentBridge::call()` automatically sets `swift=1` for `PS13_ACTIONS` (`fortress_summary`, `fortress_orders_list`, `fortress_orders_post`, `fortress_orders_cancel`) and encodes empty `$args` as JSON object `{}` instead of `[]`.
  - `AgentBridge::decode()` stops at the first `\x00` byte so `swift=1` replies padded to 4200 bytes decode cleanly.
- `src/Civ13/World/FortressPlay.php` encapsulates PS13 target resolution, live `fortress_summary` (falling back to `FortressDirectory` when parked/offline), `fortress_orders_list` / `fortress_orders_post` / `fortress_orders_cancel`, and serialized chunked `discord_view` (`swift=1`, rendered via `ViewPictures::part()` / `service()` / `png()` against `launcher-render.json`). Check BYOND `1`/`0` booleans by truthiness (`(bool)`, `!empty`).
- `src/Civ13/World/Notices.php` adds PS13 notice kinds `siege`, `megabeast`, and `caravan` to `Notices::KINDS`.
- HTTP webhooks under `/webhook/<server-key>/...` (e.g. `/webhook/fortress/...`) in `src/Civ13/HttpServiceManager.php`:
  - `X-Webhook-Key` JSON `POST`: `discord_verify`, `discord_link`, `discord_entry`, and `player_notice` (`handlePlayerNoticeWebhook()` accepts both `POST` JSON with `X-Webhook-Key` and legacy `GET ?key=&data=`). `voice_roster` also uses `X-Webhook-Key`.
  - `fortress_event`, `respawn_notice`, and `ticket` retain legacy `?key=&data=` compatibility.
- Offline verification: run `php tests/local/ps13-fortress-play.php <autoload>` alongside `php tests/local/fortress-mode.php <autoload>` (both also run in `.github/workflows/local-profile.yml`).

## Opt-in Rigmesh RM01 IPC bridge (`src/Civ13/Mesh/`)

The `Civ13\Mesh` bridge is strictly opt-in with **zero auto-wiring into `bot.php`**. Callers instantiate it explicitly via constructors or `fromStateDir()`. When `<stateDir>` or `ipc.json` is absent, `RigmeshIpcClient::fromStateDir()` returns `null`, and `MeshLifecycleBridge::fromStateDir()` / `MeshFileSyncAdapter::fromStateDir()` return inert instances reporting `mesh_unconfigured` fallback signals.

- `src/Civ13/Mesh/RigmeshIpcClient.php` (`Civ13\Mesh\RigmeshIpcClient`):
  - Enforces exact loopback `127.0.0.1` (`LOOPBACK`), port `1..65535`, and a 64-character lowercase hex token; default `React\Socket\Connector` sets `'tcp' => true, 'tls' => false, 'unix' => false, 'dns' => false`.
  - Speaks binary RM01 framing (`MAGIC = 'RM01'`, `PREFIX_BYTES = 12`: magic + uint32BE header length + uint32BE payload length + UTF-8 JSON header + raw payload) via `encodeFrame()` / `decodeFrames()` with `DEFAULT_MAX_HEADER_BYTES = 262144` (256 KiB) and `DEFAULT_MAX_PAYLOAD_BYTES = 16777216` (16 MiB).
  - Reads `ipc.json` (`INFO_FILE`, max `MAX_INFO_BYTES = 16384`, schema `SCHEMA = 'rigmesh.ipc.v1'`) and its referenced token file (`TOKEN_FILE = 'ipc-token'`, max `MAX_TOKEN_BYTES = 256`) via `readInfo()` / `fromStateDir()`.
  - Rejects symlinks on `stateDir`, ancestor directories (`assertNoSymlinkAncestors()`), `ipc.json`, and the token file, and checks regular-file `lstat`/`fstat` plus `realpath` confinement.
  - Exposes `host()`, `port()`, `timeoutSeconds()`, `request($op, $params = [], $payload = '')`, and `run($workloadId, $payload = '')` with error codes `ERROR_OFFLINE` (1), `ERROR_REMOTE` (2), and `ERROR_PROTOCOL` (3). Rejects overriding reserved `op`/`token` header keys and redacts the token as `[REDACTED]` in `__debugInfo()` and error messages.
- `src/Civ13/Mesh/MeshLifecycleBridge.php` (`Civ13\Mesh\MeshLifecycleBridge`):
  - Routes snapshots and lifecycle actions through `WORKLOAD_SNAPSHOT = 'bsm.panel.snapshot'` (`SNAPSHOT_SCHEMA = 'bsm.panel.snapshot.v1'`) and `WORKLOAD_ACTION = 'bsm.panel.action'` (`ACTION_SCHEMA = 'bsm.panel.action.v1'`).
  - Methods: `fromStateDir()`, `isConfigured()`, `panelSnapshot()`, `status()`, `start()`, `stop()`, `restart()`, `wake()`, `action()`, and `assertValidRegionId()`.
  - Enforces verb allowlist `ACTIONS = ['status', 'start', 'stop', 'restart', 'wake']` and strict `region_id` (`[a-z0-9_-]{1,32}`), executes no shell commands, checks reply `ok`/`accepted`/`ready` by truthiness (accepting JSON booleans and BYOND `1`/`0`), and preserves `accepted` vs `ready` without fabricating readiness.
  - Emits explicit offline fallback signals (`ok: false, available: false, fallback: true, reason: 'mesh_unconfigured' | 'mesh_offline'`) rather than silently invoking legacy host scripts; remote refusals return `ok: false, available: true, fallback: false, reason: 'remote_refused'`.
- `src/Civ13/Mesh/MeshFileSyncAdapter.php` (`Civ13\Mesh\MeshFileSyncAdapter`):
  - Pushes allowlisted targets over `WORKLOAD_SYNC = 'bsm.storage.sync'` (`SYNC_SCHEMA = 'bsm.storage.sync.v1'`): `TARGET_ADMINS = 'front_door/SQL/admins.txt'`, `TARGET_VERIFIED_ACCESS = 'front_door/SQL/verified-access.json'`, and `RECORDS_PREFIX = 'records/'` (up to 4 segments matching `[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}`).
  - Methods: `fromStateDir()`, `isConfigured()`, `syncAdmins()`, `syncVerifiedAccess()`, `syncRecord()`, `syncFile()`, `syncBytes()`, and `assertValidTarget()`.
  - `syncFile()` requires an explicit absolute, symlink-free `allowedRoot` directory and validates `assertNoSymlinkAncestors()`, `lstat` regular file, `realpath` containment, and `fstat` device/inode identity.
  - Caps payloads at `DEFAULT_MAX_BYTES = 4194304` (4 MiB) by default and `MAX_ALLOWED_BYTES = 12000000` (12,000,000 bytes / ~11.44 MiB) maximum so the base64 JSON envelope stays under the 16 MiB RM01 limit.
  - Rejects NUL bytes in `admins.txt`, requires valid JSON array/object for `verified-access.json`, supports an optional `$canCommit` guard (returns `state: 'superseded'`), verifies echoed reply `sha256` with `hash_equals()`, emits explicit `state: 'offline'` fallbacks (`mesh_unconfigured` / `mesh_offline`) or `state: 'blocked'` on refusal, and never leaks raw file contents in results or errors.

## PHP version boundary

- Keep `composer.json` (`require.php`: `^8.3.0`, `config.platform.php`: `8.3.0`) at `8.3.0`.
- Most CI workflow matrices pin PHP `8.3`–`8.5` (`docs.yml` / `docs-verify.yml` use `8.4`, `windows-exe.yml` uses `8.3`–`8.4`, `economy.yml` uses `8.2`/`8.4`), and `phpacker.json` pins `"php": "8.4"`.
- Keep all code warning-free across PHP `8.3`–`8.6` (for example, explicit nullable parameter types); syntax-check edited PHP files with `php8.6 -d error_reporting=E_ALL -l <file>` as well as `php8.3`/`php8.4` when installed.

## Offline verification

- Never bootstrap `bot.php`, load `.env`, launch game servers, or contact live Discord for offline checks.
- Run `tests/local/run.php` across installed PHP versions (`php8.3 tests/local/run.php`, `php8.4 tests/local/run.php`, `php8.6 tests/local/run.php`); it bypasses `tests/bootstrap.php` and runs without `vendor/autoload.php`.
- When `vendor/autoload.php` is available, run `tests/local/server-compatibility.php <autoload>`, `tests/local/controls.php <autoload>`, and the matching adapter test in `tests/local/`. These use temporary files and injected effects or bounded synthetic PHP children, not game servers.
- Run `tests/Mesh/` (`RigmeshIpcClientTest.php`, `MeshLifecycleBridgeTest.php`, `MeshFileSyncAdapterTest.php`) via PHPUnit when dev dependencies are installed; they use fake `ConnectorInterface` / `ConnectionInterface` implementations and `StreamSelectLoop`.
- Check record framing, denied writes, empty revocation, partial relay lines, failed delivery, lifecycle concurrency, symlink refusal, digest mismatches, and token/content redaction. Queueing an IPC record does not prove its application by the game. Actual server probes require separately authorized ports and ownership.
