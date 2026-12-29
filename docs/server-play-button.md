# Server-status Play button (opt-in)

Each BYOND server can attach a **Play** HTTPS URL button to its round-status
message, including unknown/stale heartbeat and missing restored round metadata.
Aggregate status includes labeled buttons, up to Discord's 25-button limit.
The Log button remains. URL buttons need no restart-sensitive interaction listener.

Configure an operator-verified public join page in that server's options:

```php
'play' => ['url' => 'https://civ13.com/tdm/'],
```

For Persistence, use `https://civ13.com/persistence/`, the short link beside
`https://civ13.com/nomads/` and `https://civ13.com/tdm/` on the civ13.com web
server. `https://civ13.github.io/persistence/` still works as a fallback.
Discord link buttons accept only `http(s)` URLs, so a `byond://` address cannot
be the button itself; each short link opens BYOND on its target. The expected
BYOND target is
`byond://play.valzargaming.com:1714`, the Gaia gateway, not Rail Yard on 1715.
Do not map a linked region's Play button to its internal/direct endpoint.
The launcher gate-down fix ([Civ13 #3869](https://github.com/Civ13/Civ13/pull/3869))
explains why a reachable region is not a substitute for an unavailable gate.
The production `bot.php` sets TDM, Nomads, and Persistence. `tdmbattle` keeps the inherited
TDM link, so the Battle round embed in the TDM channel also has a Play button that
enters through the front door; the aggregate status skips shards (`shard_of`), so it
still shows one TDM button. A portable profile adds
`play` to its `servers` entries and to every BYOND `status_channels` entry the same way.
Every BYOND game hosted through the BYOND server manager must have:

1. A dedicated static HTTPS BYOND join redirect page in `Civ13/civ13.github.io`
   (`<slug>/index.html`, published at `https://civ13.github.io/<slug>/`, or an
   operator-verified `https://civ13.com/<slug>/` shortlink) targeting that game's
   front-door/gateway `byond://` address (never an internal/linked region or standby port).
2. Its own Discord status channel under `❗ Important ❗` (`#<slug>-0`, wired into
   `options.status_channels` or `servers.<key>.playercount`) and its own Discord
   category (`<Game Name>` with `#<slug>`, `#ooc-<slug>`, `#lobby-<slug>`,
   `#asay-<slug>`, `#ic-<slug>`).
3. `'play' => ['url' => 'https://...']` on its `status_channels` / `servers` entry
   so Centurion's Components V2 status card renders a **Play** link button.

If a region has no supported public entry page, omit its Play configuration.

Absent config disables the button; invalid config logs a warning and disables it.
Only BYOND is supported. URLs require HTTPS on port 443, no credentials, query,
fragment, whitespace or private IP literal. Hostname checks are syntactic:
operators must verify public DNS, destination ownership and the page's final
join target. No game/control address is used to construct a link.

This patch adds no HTTP routes, proxy, website, doorman queries, automatic game
launch or lifecycle control. It cannot wake stopped/frozen worlds or provide the
launcher's verified wake-and-join workflow. Existing status text is unchanged;
a Play button is a shortcut, not evidence the server is online. A browser may
require a further click/permission to open BYOND, which must be installed on a
supported desktop. Mobile cannot play BYOND through the link.

## Validation and rollout

```sh
php tests/local/play-link.php
php tests/local/heartbeat.php
php tests/local/heartbeat-integration.php
php tests/local/heartbeat-playercount.php
```

Tests serialize real DiscordPHP components without credentials or network.
The heartbeat CI covers Linux/Windows and PHP 8.3/8.4/8.5. Actual Discord browser
handoff to BYOND remains an operator acceptance check. Configure only after the
public page is verified, then roll out the bot under separate authorization.
