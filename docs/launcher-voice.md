# Launcher voice lobbies

Bot side of Civ13 launcher voice (Civ13 issue #5122, Phase 3). The game side
is Civ13 `code/modules/voice/voice_chat.dm`, and the design is in Civ13
`docs/launcher-voice-plan.md`. The code is `src/Civ13/VoiceLobbies.php`.

- `POST /webhook/<server>/voice_roster` (whitelisted; `X-Webhook-Key`): the
  game's `{v: 1, members: [{ckey, key, team, age}], matrix?: [{s, l, g, m?, c?}]}`.
  The answer is `{ids: {ckey: Discord user ID}}` for every ckey that has an
  account so far.
- World-silence lease: `VoiceLobbies::ROSTER_LEASE` (45 seconds). Call
  `tick()` every 5 seconds so silent worlds expire their launcher keys and
  empty their Discord lobbies even if no further roster POST arrives. Stale
  generation replays do not extend the lease, and `revoke()` drops a player
  immediately with zero grace.
- Optional Rigmesh voice bridge (`src/Civ13/Mesh/RigmeshVoiceBridge.php`): when
  configured over RM01 IPC, rosters, hearing matrices, grants and revocations
  are forwarded to Rigmesh's `ProximityVoiceRouter` for server-enforced
  confidentiality on the wire (zero Discord lobby-write churn for proximity or
  radio updates). Sealed `/voice/token` answers then include `transport`
  (`rigmesh` or `hybrid`), `rigmesh_url`, `rigmesh_token` and `rigmesh_user`.
  When Rigmesh is absent or offline, voice falls back cleanly to Discord
  lobbies (`transport: "discord"`).
- Age gate: Discord offers its social features only to users who meet the
  minimum age (13, or higher where their country requires it). The launcher
  asks the player to confirm it and the game sends `"age": 1` for that
  member. A member without it is treated as not in the roster: no account is
  minted, its launcher key gets no token, it joins no lobby and gets no ID.
  Any other `age` value makes the roster malformed (400); one unconfirmed
  member does not reject the rest. A world that does not report `age` gets no
  voice for anyone (needs the Civ13 game change and launcher 2.18.0).
  A host that runs several worlds behind one server (Pocket Stronghold's lobby
  and fortress slots all post to `fortress`) adds `world` (lowercase letters,
  digits, `_` and `-`, up to 40), and each world gets its own lobbies under
  `<server>/<world>`.
- Each ckey gets a Discord provisional account through
  `partner-sdk/token/bot`, with external user ID `byond:<ckey>`. Players need
  no Discord login. Tokens live only in memory.
- One lobby per world (`civ13_kind: region`) and one per team
  (`civ13_kind: team`, `civ13_team`), created with the bot token. Members
  follow the roster. A player who drops out of it is removed after 30
  seconds; their launcher key stops working at once.
- `POST /voice/token` (public, 30 per minute per address):
  `{id: sha256("civ13-voice-token:" + key)}`. The answer is 202 until the
  token exists, then `{v: 1, sealed}`. `sealed` is base64(nonce | ciphertext |
  tag) under AES-256-GCM, with key `HKDF-SHA256(key, info "civ13-voice-seal")`
  and the token ID as AAD. It opens to `{application_id, server, user_id,
  access_token, expires_in}`.

Needs the Social SDK enabled on the bot's own application in the Discord
Developer Portal (the launcher uses the `application_id` it is given).
Offline contracts: `php tests/local/voice-lobbies.php vendor/autoload.php`.

## Team OOC in the team lobbies

Civ13's Team OOC (`code/modules/client/team_ooc.dm`) sends each line to
`/webhook/<server>/teammessage` (`ckey, key, team, message, region`). The game has
already shown it to the team; `src/Civ13/TeamChat.php` also posts it into that team's
lobby with the speaker's provisional account, but only while the latest roster has the
speaker on that team, Discord has confirmed them as a member, and every member of the
lobby is on that team now. A player who left the team stays in the lobby through the
30-second voice grace period and until Discord confirms the removal; until then team
lines stay in game, so they never reach someone who left. A line a launcher
player writes in a team lobby (`LOBBY_MESSAGE_CREATE`) is written to the world's
`SQL/discord2team.txt` as `ckey:::team:::message`; the game shows it only while that
player is still a living member of that team. Team lines never go to a Discord
channel. TeamChat spends at most 40 lobby messages per two hours from the app's
development limit, and the bot gives SocialLobbies the other 60; past that, lines stay
in game. Lines launcher players post into a team lobby count against the same 40,
because Discord counts them against the application too. When a game line is held
back for the budget, TeamChat writes one notice per server and team (at most every
15 minutes) to `SQL/discord2team.txt` as `ckey:::team:::message:::notice`
("Team chat to the launcher is paused for a few minutes (Discord message limit). Team
OOC still works in game."). The game reads only three-field records today, so it skips
this line until `team_ooc_from_discord()` learns the notice record. A launcher line Discord delivers twice reaches the game once. Team OOC needs a
whole server's roster: worlds behind one bot server (`<server>/<world>`) have none.

Test: `php tests/local/team-chat.php vendor/autoload.php`.
