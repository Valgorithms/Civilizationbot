# Designs from Discord

`/civ design <request> [designer]` (and `!civ design <request>`, and the hub's
General page) turns plain words such as "a small stone smithy with a bedroom
upstairs" or "a diesel truck for 100 crates" into a design. The answer is a card
(private from the slash command and the hub, public in the channel from
`!civ design`) with its pictures, facts and parts, what the request asked for
that is not in it, and the design code (`C13HOUSE`, `C13CAR` and so on), which a
player imports on a design sheet in game to build it. A code of more than 1,800
characters goes along as a text file.

`designer` picks one of the 16 designers (`Design::DESIGNERS`). Left out, the
words decide. `!civ design` has no such option: every word is the request.

- **Another layout** (a house) or **Another design** keeps the wishes and shows
  the next one. No model runs. The button is left off when there is only one.
- **Change it** opens the form; the words are added to the request ("a stone
  smithy. Change: make it bigger") and the whole request is read again, with the
  chosen designer unless another is picked.
- **Share in this channel** posts the card without its buttons.

Each one comes as a new card under the last one, which stays as it was with its
own buttons. A failed one leaves only a note.

Only the person who asked can use the buttons. Designs are kept in memory for six
hours, at most 100, and are gone after a bot restart.

## Where the designs come from

The bot designs nothing itself. It sends `design_plan` to the same Help worker and
spool as `/civ ask` ([ask-for-help.md](ask-for-help.md); Civ13
`docs/player-help.md`, "Designs for Discord"). The worker's model only fills in a
form. A house is laid out by a generator and checked by the building rules;
anything else is the closest of a set of designs the game's own sheets passed. The
worker writes the pictures beside its response, and the bot reads only files
named for its own slot. A worker says `"design_planner": 1` in `health.json` when
it can do this; without it the command says the designer is not running and
`/civ ask` works as before. Update the worker before the bot.

The worker's allowance for designs is apart from the one for questions. The
request carries the same salted hash of the Discord ID, the words and nothing
else about the person. Requests are not logged.

Offline test: `php tests/local/design.php vendor/autoload.php`.
