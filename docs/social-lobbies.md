# Lobby chat through the Discord Social SDK

`src/Civ13/SocialLobbies.php` sends game OOC and join-screen chat into Discord Social
SDK lobbies, with the bot's channel relay as the automatic fallback. The game always
shows its own chat; this only changes how Discord gets it.

## Turning it on

1. Developer Portal: Social SDK enabled for the bot's application. Webhooks page:
   Endpoint URL `https://<bot web address>/discord/events`, subscribe to
   `LOBBY_MESSAGE_CREATE`. The route answers PING and checks every signature with the
   application's verify key.
2. Set `social_lobbies` in the bot options, one entry per chat channel:

   ```php
   'social_lobbies' => [
       'tdm:ooc' => ['linked' => false],
       'tdm:lobby' => ['linked' => false],
   ],
   ```

   `linked: true` means the lobby is linked to the server's Discord channel (done from a
   staff member's Social SDK session), so the lobby itself posts there and the bot relay
   only runs in fallback. With `linked: false` every line also goes through the relay, as
   today.
3. Restart the bot through the launcher.

Without `social_lobbies` nothing changes.

## How a line travels

- One lobby per channel, made on first use (`metadata.civ13_chat`, 7-day idle timeout).
- The speaker's provisional account (`byond:<ckey>`, bot token endpoint) is added to the
  lobby; new speakers are batched into one member update.
- The line is sent with that account's token, marked `metadata.civ13_origin = game` so
  its webhook echo is ignored.
- Lines from launcher clients or the linked channel arrive as `LOBBY_MESSAGE_CREATE` and
  go into the game (OOC or join-screen), and to the Discord channel when not linked.

## Cap fallback

Discord's development limits are 100 calls per two hours per application for lobby
creation, member updates and messages. Team OOC (`docs/launcher-voice.md`) takes 40 of
those, so the bot gives SocialLobbies 60 of each kind, and each kind has a local budget
that stops 10 calls short of that. A refused or failed call, a send that takes over 5 seconds (DiscordPHP queues a
rate-limited call rather than failing it), or an empty budget puts that channel in
fallback until the window resets. In fallback every line goes through the relay. Lines
from the fallback period are not replayed into the lobby. A player whose provisional
account was merged into a Discord account (error 530010) always uses the relay.

Test: `php tests/local/social-lobbies.php vendor/autoload.php`.
