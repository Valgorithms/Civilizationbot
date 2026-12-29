# Ask for Help from Discord

`/civ ask <question>` (and `!civ ask <question>`, and the hub's General page)
asks the same Ask for Help that players use in game. The answer is a private
Components V2 card with two buttons:

- **Ask a follow-up** opens a form; the new question continues the same
  conversation (the last three questions and answers go with it, as in game).
  Only the person who asked can follow up. Conversations are kept in memory
  for six hours and start afresh after a bot restart.
- **Share in this channel** posts the private card in the channel as it is,
  without asking again. Buttons and `-# ` notes are left out of the copy.
  The public post ends with "Shared by @name" for whoever pressed the button
  (the mention shows the name but doesn't ping). Every Share button in the bot
  does this, through the command router.

## Where the answers come from

The bot never talks to the model itself. Civ13's shared Player Help worker,
which the host service runs for every shard group with `player_help`, also
serves a spool for the bot at `<group root>/player-help/discord` (Civ13
`docs/player-help.md`, "Asking from Discord"). The worker's config says where
the model is hosted (on Val's PC the LAN Ollama, on civ13.com the tunnelled
one), so the same bot works on either host with no settings of its own.

The bot reads the group files its servers name (`region_group` and
`shard_group.config`), takes the first group with `player_help`, and uses its
spool while the worker's `health.json` is enabled and fresh. Set
`PLAYER_HELP_SPOOL` to a spool folder to choose one directly.

Each question also carries `discord_context`: the launcher's live host status
for the group (`launcher-host-status.json`, the same public view as
`/civ world`: lands and oceans with state, players, epoch, season, stage and
local time), the bot's servers with player counts and play links, and the
public `/civ` commands (never staff ones). Help answers "what is running" from
it and names a Discord command before the in-game way. It is cut to fit the
worker's 16 KiB request limit, and a missing status never stops a question.

Requests carry a salted hash of the Discord ID (a new salt each run), the
question and the `markdown-basic-v1` render contract, never a character snapshot.
The worker's per-account limits apply per Discord user, and the bot allows one
question at a time per person. Questions are not logged.

Offline test: `php tests/local/player-help.php vendor/autoload.php`.

## Searching and `/civstaff code`

On a host whose Civ13 Help service has Discord tools (Civ13 PR for
`search_guides`, `search_recipes` and `search_source`), the model may run up
to three read-only searches of the wiki guides and the Crafting Atlas before
it answers, so answers can take a few seconds longer.

`/civstaff code question:` (Admin and up) asks the same Help with
`"staff": true` in the request. The Help service then also offers
`search_source`, which reads the deployed master checkout's `code/` and
`wiki/src` and may explain hidden systems. Staff cards have both "Ask a follow-up" and "Share in this channel" (which
posts the answer publicly with "Shared by @name" when pressed by the staff
member who asked). The flag only works on the bot's Discord spool; the game
never sends it.

## Long answers

Discord answers can run up to 8,000 characters. The card splits an answer of
more than 3,000 characters at paragraph breaks into several messages ("Part 1
of 3"), so each message stays inside Discord's 4,000-character text limit. The
buttons go on the last part. "Share in this channel" reposts every part of the
conversation's last answer from the bot's memory, without asking again. After
a bot restart it asks you to ask again.
