# civ13.com player records

The site behind `civ13.com/profile`: player records, sticker albums and
sticker cards. One Express app, no build step, no outside requests.

## Routes

| Route | Shows |
|---|---|
| `/`, `/profile` | Search, top lists, every player with a public record, football clubs. `?q=` opens an exact match or filters the list. |
| `/profile/<ckey>` | A player's record. `404` with a search box when nobody of that name has played. |
| `/collection/<ckey>` | The sticker album alone, with the stickers still to find. |
| `/card/<id or number>` | One sticker. `?from=<ckey>` adds a link back to that album. |
| `/profile/images/*`, `/profile/assets/*` | Sticker and medal art; stylesheet, script and font. |

## Files

- `app.js` - settings and routes.
- `lib/data.js` - reads the game's stat files, cached until a file changes.
- `lib/bot.js` - asks the bot for characters ([docs/profile-api.md](docs/profile-api.md)).
- `lib/render.js` - the HTML. `assets/` - CSS, JS and the Alegreya font (OFL).
- `previews.js` - link-preview tags.
- `docs/data-formats.md` - every data file and record shape.

## Settings (environment)

Lists are separated by commas.

| Variable | Default | Use |
|---|---|---|
| `PORT` | `13131` | Port to listen on. |
| `HOST` | all interfaces | Address to listen on. |
| `TDM_SQL_DIR` | `/home/civ13/tdm/barracks/SQL` | Folder with `awards.txt`, `awards_br.txt`, `collectibles.txt`, `houses.txt`, `wizard_boy_stats.txt`, `gladiator_stats.txt`, `sports_teams.txt`, `charprefs.txt`, `factionlist.txt`, `gamedata.txt`. |
| `STICKERS_DM` | `/home/civ13/civ13-wip/code/modules/collectibles/stickers.dm` | The game's sticker list. |
| `PLAYERLOGS` | `playerlogs.txt` of `TDM_SQL_DIR`, `tdm/battle`, `tdm/gateway`, and the old `civ13-tdm` and `civ13-rp` | Only the earliest date per player is read, for "First seen". |
| `WHITELISTS` | `whitelist.txt` of `TDM_SQL_DIR` and `tdm/gateway` | Only the names are read, for the two stamps. |
| `MEDALS_JSON` | `medals.json` here | Hand-kept medal lists. |
| `PROFILE_BOT_URL` | `http://127.0.0.1:16260` | Bot base URL or URLs. Empty turns characters off. |
| `PROFILE_BOT_TIMEOUT_MS` | `2000` | How long to wait for the bot. |
| `SITE_ORIGIN` | `https://civ13.com` | Used in link previews. |

Missing files are fine: that part of the page is left out.

## Run it locally

```
npm ci
npm run dev:fixtures     # http://127.0.0.1:13132/profile
npm test
```

`dev:fixtures` uses only `fixtures/`: made-up stat files, a short sticker
list and a mock bot that draws placeholder portraits. Players: `playerone`
(everything), `playertwo` (text that tries to be markup, no portrait),
`playerthree`, `playerfour`, `newrecruit` (nothing yet).

## Privacy

Ban and connection data, IPs, CIDs and Discord ids never reach a page.
`lib/data.js` drops them while reading, `lib/bot.js` copies named fields
only, and `npm test` checks the pages for them.
