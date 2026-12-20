# Collectibles / profile data formats

Reference for the profile page redesign. Taken from the live files on 2026-12-20.
In the examples, ckeys and names are replaced with placeholders (`playerone`, `playertwo`, `Jon Doe`).
This file contains no IPs, CIDs, Discord ids or tokens.

## Privacy rule

A public profile may show character, accolade, karma, award, sticker, house and match-stat data.
It must never show `ban` or `connection` records, IPs, CIDs, Discord ids, admin notes or warnings.
`playerlogs.txt`, `whitelist.txt` and the ban files hold private data. Use them only to derive things like
"first seen" or "linked Discord", and never print the raw fields.

## 1. TDM worlds on civ13.com: `~/tdm/<world>/SQL/`

The worlds are `barracks`, `battle`, `gateway` and `front-door`. `barracks` and `battle` hold the full stat set,
and their stat files are identical copies (the same sizes and dates).
`gateway` holds only `bans.txt`, `charprefs.txt`, `playerlogs.txt` and `whitelist.txt`.
Every file is plain text with one record per line. `;` is the field separator unless a section says otherwise.

The app currently reads the older `~/civ13-tdm/SQL/` and `~/civ13-rp/SQL/`, which stopped updating on 2026-11-08.
It should read `~/tdm/barracks/SQL/` (and merge `battle` if the two ever diverge).

| File | Lines (barracks) | Last written |
|---|---|---|
| awards.txt | 8 | 2026-06-13 |
| awards_br.txt | 0 | 2024-07-02 |
| collectibles.txt | 4 | 2026-09-08 |
| houses.txt | 52 | 2026-09-15 |
| wizard_boy_stats.txt | 13 | 2026-07-31 |
| gladiator_stats.txt | 264 | 2026-06-21 |
| captured_equipment.txt | 0 | 2024-04-22 |
| sports_teams.txt | 4 | 2020-09-11 |
| charprefs.txt | 1712 | 2026-12-05 |
| factionlist.txt | 29 | 2026-11-19 |
| gamedata.txt | 2 | live |
| playerlogs.txt | 19792 | live |
| whitelist.txt | 520 | live |

Every stat file also has a `*_backup.txt` twin, which the game writes before each save.

### awards.txt / awards_br.txt
Written by `code/game/objects/map_metadata/save_awards.dm`.
Fields: `ckey;character name;award;faction;map;date (YYYY/MM/DD)`
```
playerone;Jon Doe;assault badge;ARAB;Arab Town II;2023/10/26
playertwo;Spc. Jane Roe;assault badge;AMERICAN;Syrian Civil War;2023/11/02
playerthree;John Smith;assault badge;AMERICAN;Syrian Civil War;2023/11/02
```

### collectibles.txt
Fields: `ckey;sticker id;sticker id;...`, a variable-length list of owned sticker ids.
The ids match `/datum/sticker/*` `id` in `civ13-wip/code/modules/collectibles/stickers.dm`.
```
playerone;sails;leather_hide;flight;bolt_action_rifle;machu_picchu;petrol_engine;...
playertwo;tobacco;leather_hide;electricity;mausoleum;copper_ore;coal;corn;...
playerthree;potato;pottery;assault_rifle;machine_gun;everest;iron_ore;cow;...
```

### houses.txt (wizard school houses)
Written by `wizard_boy.dm`.
Fields: `ckey;house name;level;wand data`. The wand data field is often empty, which leaves a trailing `;`.
House names seen: Mustardweasel, Mintysnek, …
```
playerone;Mustardweasel;3;
playertwo;Mustardweasel;2;
playerthree;Mintysnek;1;
```

### wizard_boy_stats.txt
Written by `wizard_boy.dm` `save_stats()`.
Fields: `ckey;wins;losses;enemy,kills;enemy,kills;...`. The kill list is variable length,
and an enemy can be a monster type or another player's ckey.
```
playerone;0;0;Moldy Man,4
playertwo;0;0;Moldy Man,3;Gloom,3
playerthree;2;0;Moldy Lieutenant,1;Gloom,1;playerfour,2;Moldy Man,7;phosphor beetle,14;Shrieking Shrub,1
```

### gladiator_stats.txt
Written by `gladiators.dm`.
Fields: `ckey;gladiator name;stats;dead (0 alive / 1 dead);victories;matches`.
`stats` is 11 comma-separated numbers in the game's stat order, with 100 as the baseline.
```
playerone;Jon the Edge;107,105,102,104,95,95,103,125,100,100,100;1;2;2
playertwo;John the Hideous;109,98,105,100,97,97,97,123,100,100,100;1;1;2
playerthree;Jane the Loser;84,108,96,85,100,95,102,128,100,100,100;1;1;2
```

### captured_equipment.txt
Empty since 2024. Its format is not observable from data.

### sports_teams.txt
Fields: `team name|||kit1===kit2===kit3`. Each kit is a URL-encoded query string:
`shorts_color`, `shirt_color`, `shorts_sides_color`, `shirt_sleeves_color`, `shirt_sides_color`,
`shirt_vstripes_color` and `shirt_hstripes_color`, each `%23rrggbb` or `0` for none. There is no ckey; the file is per team.
```
Example Utd.|||shorts_color=%23262626&shirt_color=%23AE001A&shorts_sides_color=0&shirt_sleeves_color=%23BB9634&...===...===...
Example Town F.C.|||shorts_color=%23EBEBEA&shirt_color=%2384A2CE&...===...===...
Example Monkeys|||shorts_color=%23008000&shirt_color=%23ffcc00&...===...===...
```

### charprefs.txt
Fields: `ckey;prefs|||`. `prefs` is a `&`-joined `key=value` list, and `{A|B}` holds a set.
Keys seen: `preferences_disabled`, `hud_layout`, `tutorial_state`, `tutorial_done`, `real_name` (the TDM character name),
`traits` and `action_keybindings`. Only `real_name` (and perhaps `traits`) is profile-worthy.
```
playerone;preferences_disabled={CHAT_ATTACKLOGS|CHAT_TTS|SOUND_LOBBY|SQUARE_VIEW}&hud_layout={}&tutorial_state=3&tutorial_done={}&real_name=Jon Doe&traits={}&action_keybindings={}|||
playertwo;preferences_disabled={CHAT_TTS}&real_name=Jane Roe&traits={}|||
playerthree;preferences_disabled={CHAT_TTS|SOUND_LOBBY|SOUND_MIDI}&real_name=John Smith&traits={}|||
```

### factionlist.txt
Fields: `ckey;faction or role`.
```
playerone;Faction Organizer
playertwo;Blue Faction
playerthree;Blue Faction
```

### gamedata.txt
`key:value` lines describing the world's current round.
```
map:Broadside
players:2
```

### playerlogs.txt (private: derive only)
Fields: `ckey;IP;CID;number;YYYY/Mon/DD-HH:MM:SS|`, one line per connection.
The app uses only the earliest date per ckey, for "First seen". Never display the other fields. No examples are given here.

### whitelist.txt (private: derive only)
Fields: `ckey = discord id`. The app uses it only for the "Whitelisted" and "Discord" badges. Never display the id.

### Others (private or admin, not for profiles)
`admins.txt`, `tdm_admins.txt`, `bans*.txt`, `tdm_bans.txt`, `bans.migrated`, `tdm_factionlist.txt` and `player-help/`.

## 2. Earth persistence host (Val's PC): `D:\Civ13Regions\earth\shared-records\`

There are 1,057 player files in `players/<first char of ckey>/<ckey>.json`.
The directory also holds `index.json`, `bans.json`, `connections.json` and `karma/`.
The bot prototype that reads these is `src/Civ13/Character/CharacterRecords.php` and `Portrait.php`,
on branch `claude/character-card-1796523805`.

### index.json (keys only)
```
{
  "accounts":  { "d:<discord id>": "<ckey>" },   // 23 linked accounts; private mapping, used to resolve a Discord user to a ckey
  "generated": "<unix seconds, string>",
  "players":   { "<ckey>": { "bans": [{"id","scope","until"}], "hours": int, "kinds": {"<kind>": count},
                             "notes": int, "warnings": int, "watch": bool } },   // admin summary: never public except hours/kinds counts
  "pulled":    { "<region>": "<unix seconds, string>" },
  "seq":       int,
  "version":   int
}
```

### Player file
```
{ "ckey": str, "hours": int, "version": int, "records": [ <record>, ... ] }
```
Every record has the same envelope:
```
{ "at": "<unix s, str>", "author": str (ckey or ""), "body": {...}, "ckey": str, "id": "<32 hex>",
  "kind": str, "rank": str, "received": "<unix s, str>", "region": "<region>", "seq": int }
```
Records are append-only. For per-slot state, the newest record of each kind for that slot (highest `seq`) wins.

### character_summary
```
"body": {
  "age": int, "faction": str|null, "land": str (e.g. "Nomads (Gaia)"), "name": str, "region": str,
  "sign": str (e.g. "the Ox"), "sign_text": str (birth-sign description with strengths/weaknesses),
  "skills": { "crafting": num, "dexterity": num, "farming": num, "medical": num, "philosophy": num,
              "stamina": num, "strength": num },
  "slot": int,
  "portrait": [32, 32, "<palette>", "<packed>"]     // older front portrait, painting codec (see below)
}
```
Example (redacted, with the portrait shortened):
```
{"age":25,"faction":null,"land":"Nomads (Gaia)","name":"Jon Doe","region":"gaia","sign":"the Ox",
 "sign_text":"Born under the Ox, in early spring: a ploughman, hauler and builder. Strengths: Strength +10, Farming +5, Stamina +5. Weaknesses: Dexterity -10, Philosophy -5, Swimming -5.",
 "skills":{"crafting":148.3,"dexterity":99,"farming":102,"medical":112,"philosophy":93,"stamina":123,"strength":157.5},
 "slot":1,"portrait":[32,32,"#30271e,#393939,...","0~10.80~31...."]}
```

### character_named
`"body": { "name": str, "slot": int }`, for example `{"name":"Jon Doe","slot":1}`.

### character_equipment
```
"body": { "hash": "<32 hex>", "slot": int?, "items": [ { "name": str, "slot": str, "text": str } ] }
```
`items[].slot` is the worn slot (for example back, shoulder, belt, id, clothing, hands).
`text` is the in-game examine text, with `\n` line breaks; it can include quality, condition, loaded ammo, serial number and designer.
Example item: `{"name":"steel katana","slot":"belt","text":"That's a steel katana.\nA sword used by the japanese for centuries. ...\nQuality: Excellent\nSeems to be in very good condition."}`
Some examine text names other characters (for example "designed by <character name>").

### character_portraits
```
"body": { "facings": { "north": [palette, packed], "south": [...], "east": [...], "west": [...] },
          "hash": "<32 hex>", "size": 32, "slot": int }
```
Encoding (from `Portrait.php`):
- **Four-facing format** (`character_portraits.dm`): per facing `[palette, packed]`. `palette` is `"#rrggbb,#rrggbb,..."`
  with entry 1 first. `packed` has one character per pixel, row-major over size×size, from the codec's alphabet
  (`0` = transparent, `1…9a…zA…Z…` index the palette). A run is written `c~n.` (character `c` repeated `n` times).
- **Painting format** (inside `character_summary.portrait`): `[32, 32, palette, packed]`, with hex-digit pixels,
  palette entry 0 as the backdrop, and the same `c~n.` run encoding.
`Portrait.php` already decodes both formats to PNG.

### character_rest
`"body": { "resting": 0|1, "slot": int }`, for example `{"resting":1,"slot":1}`. 1 means the character is resting (logged out or stored).

### character_switch
`"body": { "from": int, "slot": int }`, for example `{"from":1,"slot":2}`. The player switched active character slot.

### character_slot
`"body": { "points": int, "slot": int }`, for example `{"points":100,"slot":2}`. A new character slot was unlocked for `points`.

### accolade
`"body": { "accolade": str, "points": int }`, for example `{"accolade":"settled","points":5}`.

### accolade_met
`"body": { "accolade": str, "land": str }`, for example `{"accolade":"apprentice","land":"gaia"}`.

### accolade_land
`"body": { "land": str }`, for example `{"land":"gaia"}`. The first arrival in a land.

### accolade_taught
`"body": { "reader": "<ckey>" }`, for example `{"reader":"playertwo"}`. This player taught another player.

### karma_rating
```
"body": { "faction": str, "giver": "<ckey>", "rating": str }
```
For example `{"faction":"Example Fields","giver":"playertwo","rating":"kindly"}`, with envelope `author` = giver and `rank` = giver's rank.
Showing the giver publicly is a design decision; aggregated counts per rating are safer.

### Never copy or display
The `ban` and `connection` kinds (their bodies hold IPs, CIDs, reasons and admin authors), `revoke`, and anything in `bans.json` or `connections.json`.
