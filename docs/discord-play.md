# Playing from Discord without a BYOND key

People can play Civ13 from the page inside Discord (Civ13 `tools/discord_activity`). Someone
with a linked BYOND key plays their own characters there. Someone without one can make a
single character, saved under their Discord account (`d:<Discord ID>`), once this bot says
their account may play. Bot side: `src/Civ13/DiscordEntry.php`; game side: Civ13
`code/modules/agent_control/agent_discord_entry.dm`.

It is **off** until staff turn it on.

## Who gets in

| Discord account | Answer |
| --- | --- |
| Not in the Civ13 server, has the Banished or Permabanished role, or refused by staff | No |
| Let in by staff | Yes |
| At least 90 days old and 7 days in the server | Yes, unless another account already plays from the same device |
| Anyone else | Staff decide |

Discord hides players' addresses and there is no computer ID, so the page keeps a random
device ID in the browser. Game bans are checked in the game on the Discord account, the
linked key and that device. The player is never told that a shared device sent them to staff.

A player sent to staff can press "Ask staff to let me in", at most once a day. The bot then
posts a card with **Let them in** and **Refuse** in `channel_ids.staff_bot`, or in a private
thread of `channel_ids.tickets` when there is no such channel.

## Staff

`/civstaff discord-play` (Admin and up):

- without options: whether it is on, and who is waiting; with `user`, that person's state
- `do: Turn on` / `Turn off`: for every land this bot serves
- `do: Let in` / `Refuse` with `user`: the same as the card's buttons

The game keeps a "yes" for ten minutes, so turning it off or refusing someone ends their play
within ten minutes. If the bot can't be reached, someone already let in can go on for an hour
and nobody new gets in.

Ban commands take a Discord ID or mention of someone with no linked key; the ban goes on
their `d:<Discord ID>` account.

State is kept in `discord_entry.json` in the bot's file cache folder. If that file can't be read, playing without a
key stays off and nothing is written over it: repair or remove the file, then restart the bot.

## The game's request

`POST /webhook/<server>/discord_entry` with the webhook key in `X-Webhook-Key` and
`{"discord": "<ID>", "ask": 0 or 1, "same_device": ["<ckey or d:ID>", ...]}`. The answer is
`{"state": "yes"|"review"|"asked"|"no", "message": "<text for the player>"}`, or 503 when
Discord can't be asked.

A desktop bot with a read-only verifier forwards this check (and the vouched check inside
`discord_link`) to the primary bot's `POST /verified/discord_entry` endpoint beside its hosted
verified list (`verification_source.url` + `/discord_entry`), sealed both ways with
`INGAME_VERIFY_TOKEN` (`InGameVerification::seal()`), so `/civstaff discord-play` and automatic
admissions stay managed in one place on the primary bot (running `/civstaff discord-play` on a
read-only desktop bot refuses local edits and directs staff to the primary bot).

Test: `php tests/local/discord-entry.php vendor/autoload.php`.
