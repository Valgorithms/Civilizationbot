# Shard group worlds (shard_group)

A Civ13 shard group runs several worlds ("regions") from one config, each in its
own worktree with its own port, `serverdata.txt`, IPC files and webhooks (see
Civ13's `scripts/shard-group/README.md`). The bot treats each region as a normal
game server entry and drives it with `scripts/shard-group/shard_group.py`.

civ13.com's TDM is the first such group: shard group `tdm` with the always-on
**Barracks** (region `barracks`, port 1714, server key `tdm`) and the **battle**
world (region `battle`, port 1715, server key `tdmbattle`). `bot.php` switches
to it by itself once `/home/civ13/tdm.json` exists; until then the single
`civ13-tdm.service` server stays in use.

## Host controls

```php
'shard_group' => [
    'enabled' => true,
    'python' => '/usr/bin/python3',
    'script' => '/home/civ13/civ13-tdm-src/scripts/shard-group/shard_group.py',
    'config' => '/home/civ13/tdm.json',
    'region' => 'battle',
    'kill' => 'stop', // or 'kill': forced stop without saving
],
```

For civ13.com, `bot.php` takes the script from the group config's
`repository` (`<repository>/scripts/shard-group/shard_group.py`), so it always
matches the checkout the group runs from. All three paths must be absolute and exist; the script and config must not be
links. The bot passes only a fixed action, the config and `--region=<id>`. The
group config names every path and command. Enable either `gaia_host` or
`shard_group`, not both. A configured but unusable `shard_group` makes host
controls refuse with the reason; the bot never falls back to launching
DreamDaemon itself.

| Discord | shard_group.py |
| --- | --- |
| `<key>host`, panel Host | `start --region=<id>` |
| `<key>kill`, panel Kill | `stop --region=<id>` (or `kill`, see above), announced in OOC first |
| `<key>restart`, panel Restart, `/restart_server` | `restart --region=<id>`, announced in OOC first |
| `<key>update` | `update --region=<id>` |
| `<key>deploy` (TDM: `tdmdeploy`) | `group_deploy.py start` after a one-use confirmation; see below |
| `<key>hoststatus` | `status --region=<id>`: region name, port, world ready, players, last action, map |
| `<key>activity` (Ambassador, Admin) | none: reads `<group root>/player-activity-weekly.json` from the server's `region_group` |
| `<key>karma <ckey>` (Ambassador, Admin) | none: reads `<group root>/shared-records/karma/<ckey>.json` from the server's `region_group` |

`<key>activity` shows the group's weekly player activity totals (active players,
new players, sessions, deaths, trips, hours per region). The Civ13 host writes the
file beside its activity database; it holds no player names, research or recipe ids.

`<key>karma <ckey>` (or a verified Discord ID) shows a player's hidden karma for
staff: admin standing, playtime, kindly and poorly counts (raw and weighted), and
the heaviest givers with their own standing, hours, admin-notes flag and warning
flags. Karma is never shown to players, so the bot answers only in the `staff_bot`
channel or a DM and refuses anywhere else. The Civ13 coordinator writes one file
per ckey whenever that ckey's karma changes; the bot never opens its database.

start, stop, restart and update are accepted within seconds and finish in the
script's detached worker; `hoststatus` shows progress. The bot runs as the same
user as the group (`civ13`), so no sudo is involved. Roles are the same as for
[gaia_host](gaia-host.md).

## Bot restarts never take a world down (`systemd_scope`)

`nohup`, `disown` and new sessions do not leave a systemd cgroup. When the bot
runs as `civilizationbot.service` (`KillMode=control-group`), anything it starts
stays in its cgroup, so a crash or `systemctl restart civilizationbot` would end
a `shard_group.py` action worker halfway (a restart that stopped the world but
never started it) and any world that worker had started. With

```php
'systemd_scope' => 'auto', // or 'system' (bot runs as root), 'user', '' (off)
```

in a `shard_group` or `deploy` block, the bot runs the script through
`systemd-run --scope`, so the script, its workers and the worlds they start live
in a scope of their own. `auto` uses the system manager as root, else the bot
user's own manager when it runs (`/run/user/<uid>/systemd`), else no scope with
a warning in the log. civ13.com's TDM sets `auto`; the bot runs there as `civ13`,
so the user manager must keep running without a login: `sudo loginctl
enable-linger civ13` once. Lingering does nothing while `user@<uid>.service` is
masked: civ13.com had it masked from 2026-11-08 to at least 2026-12-20, so every
TDM, TDM Battle and Fortress action ran in the bot's cgroup and a bot restart
could stop a world. The warning in the log says which of these is missing. To
check and fix, as root:

```sh
systemctl status user@1000.service     # "masked" or "inactive" means no scope
systemctl unmask user@1000.service
systemctl start user@1000.service      # /run/user/1000/systemd appears
```

Starting the manager does not move anything already running in the bot's
cgroup. Before restarting the bot (it picks the scope when it starts), let any
running `shard_group.py` action or deploy finish and check that no world sits in
`civilizationbot.service` (`grep civilizationbot /proc/<pid>/cgroup` for each
DreamDaemon); stop and save any that do, and start them again after the restart
so they get scopes. Then look for the warning in `output.log`; with the manager
running there is none. Set the group's own
`systemd_scope` in `tdm.json` too, so every world gets a scope of its own.

## One-step deploy (`tdmdeploy`)

`tdmdeploy` (Ambassador, verified BYOND account) does the manual TDM update in
one go through Civ13's `scripts/shard-group/group_deploy.py`:

1. refuse when the checkout (`repository` in `tdm.json`) has local changes;
2. `git pull --ff-only` (refused when it has diverged);
3. restart `civ13-tdm-host.service` only when `scripts/` changed;
4. `restart` every region except `GATEWAY` ones with the freshly pulled script;
5. wait for each restart to report `done` or `failed`.

The first `tdmdeploy` explains this and gives a code; `tdmdeploy confirm <code>`
from the same person within 60 seconds starts it. The bot posts each step in the
channel. The deploy runs in its own scope, so a bot restart only stops the
posts: `tdmdeploy status` reads `<root>/.deploy/status.json` any time. One
deploy runs at a time; `tdmdeploy cancel` drops a pending confirmation.

When the bot does not run as root, the host service restart needs exactly this
sudoers rule for the bot's user (`visudo -f /etc/sudoers.d/civ13-tdm-deploy`):

```sudoers
civ13 ALL=(root) NOPASSWD: /usr/bin/systemctl restart civ13-tdm-host.service
```

`tdmdeploy` refuses until the TDM checkout has `group_deploy.py` (Civ13 PR
that adds it, pulled once by hand).

## Following the front door (`follow_front_door`)

The host can move the group's front door (the region on the public port, the
group file's `gate` behind a routing relay, else its `mainland`) to another
region with Civ13's `shard_group.py set-gate` or the launcher's "Front door and
ports" dialog. A portable profile server that sets

```json
"region_group": "D:/Civ13Regions/earth.json",
"follow_front_door": true
```

takes its region paths from the group file each time the bot starts
(`PortableProfile::followFrontDoor`): `basedir` becomes `<root>/<front door>`,
`admin_file` the group's shared `<root>/front-door/SQL/admins.txt` when the
group keeps one (else, where the profile names an `admin_file`, the front
door's own `SQL/admins.txt`), and an enabled `gaia_host`'s `config` that
region's `data/shard-host/host.json`. The profile is never rewritten, so after a
move only a bot restart is needed. The values written in the profile remain the
fallback when the group file cannot be read or the front door is not set up,
so keep them valid.

## Secondary regions (`shard_of`)

A region that belongs to another entry's group sets `'shard_of' => '<parent key>'`
(the battle world sets `'shard_of' => 'tdm'`). Such a world:

- keeps its own webhooks (`/webhook/<key>`), rounds, bans, admin and verification
  files, chat relays and round embed;
- never renames the player-count channel: the parent lists the region's
  directory in `shards` (or the whole group file in `region_group`, see
  [passive-server-status.md](passive-server-status.md)) and counts its players
  there, by region, each player once;
- never receives Discord OOC. A message in the shared OOC channel goes to the
  parent world only, which shares it in game with the other regions (Civ13
  `region_ooc.dm`, which needs the group's transfer agents).

Game OOC from each world reaches Discord once: a world with its own webhook
posts its own lines, and the parent only reposts lines from regions without one.

## One game at a time (`alternate_group`)

civ13.com runs TDM or Fortress Mode (Pocket Stronghold 13), never both: Civ13's
`shard_group.py --config fortress.json switch-game --from tdm.json` sets
`keep_down: true` on every region of the game it stops and starts the other.
A stopped world leaves its last `serverdata.txt` behind, frozen.

The bot reads `keep_down` from the group file that names a server's region
(`region_group`, else `shard_group.config` with `shard_group.region`):

- A kept-down world reads **Off** ("Not running"), not "Stale heartbeat",
  and counts nobody. Kept-down shard regions count nobody either;
  awake ones beside it still count. A group with nothing awake reads offline.
- A group file caught mid-write keeps the last good selection.
- `alternate_group` names the other game's group file and display name:

  ```php
  'alternate_group' => ['config' => '/home/civ13/fortress.json', 'name' => 'Fortress Mode'],
  ```

  While every region of a `region_group` server's own group is kept down and the
  alternate group has a world awake, that server's status and round embed show
  the alternate group instead: its front door (the `PS13_LOBBY` region, else a
  `GATEWAY`, else the mainland) is watched as the server's own world and its
  other regions as shards, under the field name `<name>: <alternate name>`.
  The round embed then shows that live status, never the server's stored round.
  The other game's players are display only: they never enter this server's
  player list, so TDM moderation, bans and staff presence ignore them.
  Pocket Stronghold worlds write a Civ13-format `serverdata.txt` for this
  (Pocket-Stronghold-13 `dwarfs/code/modules/hosting/serverdata.dm`).

- The `region_group` server's status and round embed list **every server on
  the host**, one field each: its own group's worlds and the alternate group's,
  each with its own observation (`Running, 3 players`, `Off`, `Stale heartbeat
  (5m)`, `No heartbeat file`, `Waiting for a heartbeat`). The `Observation`
  field sums them up (`2 of 4 servers running; 2 off`). An awake world of the
  game not shown is observed the same way but never counted. Past 10 servers
  the list folds into `Servers (N)` fields, one line per server.
- A `shard_of` server whose world is kept down posts no round embed of its own
  and takes down its last one, since the parent's status already lists it.

`bot.php` sets it on `tdm`, and `tdmbattle` inherits it. Both group files are
re-read when they change, so a switch needs no bot restart.

## Fortress Mode server (`fortress`)

When `/home/civ13/fortress.json` exists, `bot.php` adds a `fortress` server for
Pocket Stronghold 13's Fortress Mode: `game => 'ps13'`, `shard_of => 'tdm'`
(hidden from the hub, shares the TDM channels), its `basedir` the group's
lobby (front door), host controls on the lobby (`fortresshost`,
`fortressrestart`, `fortresshoststatus`), and:

- **Webhooks.** The lobby and every fortress slot post to `/webhook/fortress`
  (Pocket-Stronghold-13 `code/modules/webhooks/webhook.dm`): OOC, emotes,
  asay, tickets and PMs, logins and logouts, altar notices and
  `fortress_event`. A `fortress_event` is a fortress founded, woken or put
  to sleep (posted at once) or a line of a running fortress's chronicle
  (gathered for 60 seconds, then posted as one message of up to 15 lines).
  They go to the server's `fortress_chronicle` channel, else its
  `discussion` channel, without pings. Altar notices (`respawn_notice`) are
  posted for Pocket Stronghold servers only, once per 5 minutes.
- **Discord into the game.** Pocket Stronghold reads the same
  `SQL/discord2*.txt` files as Civ13 (`dwarfs/code/modules/hosting/bot_bridge.dm`).
  `ipc_group => fortress.json` sends this server's chat to every awake world
  of the group and its bans and unbans to every world, awake or not.
  While TDM shows Fortress Mode (`alternate_group`), TDM's Discord chat goes
  to the awake fortress worlds instead of the kept-down Barracks; TDM's own
  shutdown, restart and map notices stay with TDM. TDM's bans and unbans
  always reach every fortress world too, so a player banned on one game is
  banned on both. A message sent to every server reaches each world once.
- **`fortresses`** (anyone) lists the lobby's fortresses from
  `data/fortresses/<id>/fortress.json`: running, starting, waiting in line
  (first come first served) and asleep, with leader, member count and
  private. Whitelists, join requests and bans are never shown.

The host gives every Pocket Stronghold world the bot link (Civ13
`shard_group.py` writes the front door's `config.local.txt` bot lines into
each PS13 region's `cfg/config.txt`):

```
WEBHOOK_ADDRESS http://127.0.0.1:<bot http port>/webhook/fortress
WEBHOOK_KEY <the bot's WEBAPI_TOKEN>
```

`php tests/local/fortress-mode.php vendor/autoload.php` covers the routing,
the events, the altar limit and the list.

## Game side (each region's overlay `config.local.txt`)

Use the same webhook key for both worlds and a different path for each:

```
WEBHOOK_ADDRESS http://127.0.0.1:<bot http port>/webhook/tdm        # Barracks
WEBHOOK_ADDRESS http://127.0.0.1:<bot http port>/webhook/tdmbattle  # battle
```

## Checks

`php tests/local/shard-region.php vendor/autoload.php` runs the adapter through
the real worker against a stand-in script, and the GameServer routing for Kill,
Restart, Update and an unusable config. `tests/local/ooc-auto-relay.php` and
`tests/local/heartbeat-integration.php` cover the `shard_of` OOC and
player-count rules.
