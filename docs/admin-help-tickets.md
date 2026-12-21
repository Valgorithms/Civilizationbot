# Admin help tickets

Each in-game admin help or mentor help becomes one private Discord thread. Game side:
Civ13 `code/modules/admin/verbs/ahelp_tickets.dm`. Bot side: `src/Civ13/Tickets.php`,
wired in `HttpServiceManager::tickets()`.

## Setup

1. Make a text channel, for example `#tickets` (a forum will not work: forum posts are
   public threads).
2. Players may see it but not send messages. Staff roles get View Channel, Send Messages
   in Threads and Manage Threads. The bot needs View Channel, Create Private Threads,
   Send Messages in Threads and Manage Threads.
3. Set `channel_ids.tickets` to its ID. Optionally set `channel_ids.mentor_tickets` for
   mentor helps. In portable mode, set them in the profile's `options.channel_ids` too.
4. Restart the bot through the launcher.

Without `channel_ids.tickets` the `/webhook/<server>/ticket` route accepts and ignores
events, and the existing ahelp relay to the staff channel is unchanged. That relay stays
on either way, so nothing is lost if thread creation fails.

## Flow

- `open`, `reopen`, `message`: the game sends each line with the ticket id. The first
  event opens a private, non-invitable thread named `#<id> <key> (<region>)` with a
  Components V2 card (Claim, Resolved, Close, Reject). A player whose ckey is verified is
  added to their own thread.
- A staff message in the thread reaches the player in game as an admin PM. The linked
  player's own message reaches online staff in game. Other people cannot write there.
- A button close goes to the game through `SQL/discord2ticket.txt`
  (`closer:::ckey:::how:::id`), which tells the player and admins. The game closes only the ticket with that ID, so a stale button never closes a newer ticket. Closing from the game
  (`resolved`, `closed`, `rejected`, or `expired` after an hour idle) archives and locks
  the thread; a reopen unlocks it.

## Reply notices

When staff answer a ticket (in the thread or in game) or close it with a button or from
the game, a linked player also gets a short DM from the bot: who acted, the ticket number
and a link to the thread, never the reply text. Replies send at most one DM per ticket
every five minutes (`Tickets::NOTICE_EVERY`); closing always sends one, an idle expiry
none. Players who do not accept DMs from server members simply miss it. The Civ13
launcher (2.10.0, Friends) shows DMs from the bot's account as ticket-reply notices.

State is kept in memory. After a bot restart the next line of an open ticket opens a new
thread that says earlier lines are in the staff channel.

Test: `php tests/local/tickets.php vendor/autoload.php`.
