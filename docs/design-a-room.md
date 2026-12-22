# Rooms from Discord

`/civ design <request>` (and `!civ design <request>`, and the hub's General
page) turns plain words such as "a small stone smithy with a bedroom upstairs"
into a furnished room. The answer is a card (private from the slash command and
the hub, public in the channel from `!civ design`) with a picture of each
storey, what the request asked for that a plan cannot hold, and the `C13HOUSE`
design code, which a player imports on a design sheet in game and pegs out to
build. A code of more than 2,600 characters goes along as a text file.

- **Another layout** keeps the room and moves the furniture. No model runs.
- **Change it** opens the form; the words are added to the request ("a stone
  smithy. Change: make it bigger") and the whole request is read again.
- **Share in this channel** posts the card without its buttons.

Each layout or change comes as a new card under the last one, which stays as it
was with its own buttons. A failed one leaves only a note.

Only the person who asked can use the buttons. Rooms are kept in memory for six
hours, at most 100, and are gone after a bot restart.

## Where the rooms come from

The bot plans nothing itself. It sends `room_plan` to the same Help worker and
spool as `/civ ask` ([ask-for-help.md](ask-for-help.md); Civ13
`docs/player-help.md`, "Rooms for Discord"). The worker's model only fills in a
form; a generator lays the room out and the building rules check it. The
worker writes the pictures beside its response, and the bot reads only files
named for its own slot. A worker says `"room_planner": 1` in `health.json` when it can do this (Civ13's
planner and Node 22.2 or newer on the host); without it the command says the
planner is not running and `/civ ask` works as before.

The worker's allowance for rooms is apart from the one for questions. The
request carries the same salted hash of the Discord ID, the words and nothing
else about the person. Requests are not logged.

Offline test: `php tests/local/room-design.php vendor/autoload.php`.
