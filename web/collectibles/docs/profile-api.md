# Profile API: what the website asks the bot for

The profile page gets a player's characters from the bot over localhost HTTP.
This file is the contract. The website side is `lib/bot.js`; a working
stand-in is `fixtures/mock-bot.js` with `fixtures/bot/profiles.json`.

## Request

```
GET {PROFILE_BOT_URL}/profiles/<ckey>
Accept: application/json
```

- `<ckey>` is the lowercased BYOND ckey, URL-encoded.
- `PROFILE_BOT_URL` defaults to `http://127.0.0.1:16260`. It may hold several
  base URLs separated by commas (for example the local bot and the VZG bot).
  All are asked at once and the answers are merged: characters are joined
  (duplicates by land + slot + name dropped), accolades are joined by name,
  and the first `karma` wins.
- The website waits 2 seconds (`PROFILE_BOT_TIMEOUT_MS`), does not follow
  redirects, and keeps each answer for 30 seconds.

## Responses

| Answer | Meaning |
|---|---|
| `200` with the JSON below | The player has something to show. |
| `404` (any body) | No profile, or the player has not opted in. |
| anything else, a timeout, bad JSON | Treated exactly like `404`. |

The page never shows an error for a failed call. It leaves the Characters and
Accolades sections out.

**Opt-in is the bot's job.** The website shows whatever it gets. Send a
character only when its player has chosen to show it on the website.

## Body

```json
{
  "ckey": "playerone",
  "updated": 1797700000,
  "characters": [
    {
      "slot": 1,
      "name": "Jon Doe",
      "age": 25,
      "faction": "Example Fields",
      "land": "Nomads (Gaia)",
      "sign": "the Ox",
      "sign_text": "Born under the Ox, in early spring: ...",
      "flavor": "A broad man with a sunburnt neck.",
      "saved_at": 1797650000,
      "skills": [{ "name": "strength", "level": 157.5 }],
      "equipment": [{ "slot": "belt", "name": "steel katana" }],
      "portraits": { "south": "<base64 PNG>", "north": "...", "east": "...", "west": "..." },
      "accolades": [{ "name": "Settled", "description": "Sleep in a bed that is assigned to you.", "earned_at": 1790000000 }]
    }
  ],
  "accolades": [{ "name": "First Steps", "description": "Finish the tutorial.", "earned_at": 1789000000 }],
  "karma": { "score": 12, "ratings": 15 }
}
```

### Top level

| Field | Type | Notes |
|---|---|---|
| `ckey` | string | Not read; the website uses the ckey it asked for. |
| `updated` | date | Optional. |
| `characters` | array | Optional. At most 12 are shown, in the order sent. Put the active character first: its south portrait becomes the picture at the top of the page. |
| `accolades` | array | Optional. Every accolade of the account, at most 80. |
| `karma` | object | Optional. `score` (number) and `ratings` (count, must be above 0). Totals only. See "Karma" below. |

### Character

| Field | Type | Limit | Notes |
|---|---|---|---|
| `name` | string | 80 | Required. A character without a name is dropped. |
| `slot` | number | | Optional. Used only to tell characters apart when merging. |
| `age` | number | 1-999 | Optional. |
| `faction` | string or null | 80 | Optional. |
| `land` | string | 80 | The land's name as players know it, for example "Nomads (Gaia)". Shown as is. |
| `sign` | string | 60 | Birth sign, for example "the Ox". |
| `sign_text` | string | 400 | The birth-sign description. |
| `flavor` | string | 1500 | Flavour text. Line breaks are kept. |
| `saved_at` | date | | Shown as "Last played". Leave it out to hide that line. |
| `skills` | array of `{name, level}` | 24 | Shown in the order sent. 100 is the baseline; the bar scale runs to 200, or to the highest level if one is above 200. |
| `equipment` | array of `{slot, name}` | 24 | Visible items only. Send the item name, never the examine text (it can name other characters). |
| `portraits` | object | | Keys `south`, `north`, `east`, `west`. Each value is a base64 PNG (no `data:` prefix needed), at most 90,000 base64 characters. 32x32 is expected; it is drawn at 5x with hard pixels. Missing facings are skipped; with none, a plain silhouette is drawn. |
| `accolades` | array | 60 | Accolades earned with this character. |

### Accolade

`{ "name": string (80, required), "description": string (240), "earned_at": date }`

### Dates

A date is unix seconds (a number or a string of digits) or an ISO 8601
string. Only the day is shown, in UTC.

## What the website does with it

- Text is plain text. It is HTML-escaped; markup is shown as typed.
- Longer strings and longer lists are cut at the limits above.
- Fields not listed here are ignored, so they can never reach the page.

## Never send

Ban, note, warning, watch or connection records; IPs or CIDs; Discord ids;
who gave a karma rating (`giver`, `author`, `rank`) or the faction it was
given in; item examine text.

## Karma

The game describes karma as private ("Only staff ever see it"). The page
can show the total as "Standing", but only if the bot sends `karma`. Leave
`karma` out until the maintainer decides it should be public.

## What the bot sends today

`src/Civ13/Character/WebProfiles.php` builds the body. Players choose each
character with the **Show on website** button on their own `/civ character view`
card; nothing is shown until they do. The bot beside the character records (the
desktop bot) rebuilds the copies every 30 minutes and sends them, sealed with
`INGAME_VERIFY_TOKEN`, to the main bot's `/verified/profiles`. Every bot answers
`GET /profiles/<ckey>` from its own copies, only to programs on the same machine
(requests carrying `X-Forwarded-For` are refused).

It sends `ckey`, `updated` and `characters` (slot, name, age, faction, land,
sign, sign_text, flavor, saved_at, skills, equipment names, portraits). It does
not send `accolades` or `karma` yet: accolade names live in the game, and karma
is staff-only in game.
