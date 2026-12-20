const express = require("express");
const fs = require("fs");
const path = require("path");

const { createStore, ckeyOf } = require("./lib/data");
const { createBotClient } = require("./lib/bot");
const view = require("./lib/render");

// ----------------------------------------------------------------- config
// Every path can be set from the environment; see README.md.
// Lists are separated by commas.

function listEnv(name, fallback) {
	const raw = process.env[name];
	if (raw === undefined) return fallback;
	return raw
		.split(/[,\n]/)
		.map((s) => s.trim())
		.filter(Boolean);
}

const PORT = parseInt(process.env.PORT, 10) || 13131;
const HOST = process.env.HOST || undefined;
const TDM_SQL_DIR = path.resolve(process.env.TDM_SQL_DIR || "/home/civ13/tdm/barracks/SQL");
const STICKERS_DM = path.resolve(
	process.env.STICKERS_DM ||
		"/home/civ13/civ13-wip/code/modules/collectibles/stickers.dm",
);
// Only the earliest date per player is read from these (for "First seen").
const PLAYERLOGS = listEnv("PLAYERLOGS", [
	path.join(TDM_SQL_DIR, "playerlogs.txt"),
	"/home/civ13/tdm/battle/SQL/playerlogs.txt",
	"/home/civ13/tdm/gateway/SQL/playerlogs.txt",
	"/home/civ13/civ13-tdm/SQL/playerlogs.txt",
	"/home/civ13/civ13-rp/SQL/playerlogs.txt",
]).map((f) => path.resolve(f));
const WHITELISTS = listEnv("WHITELISTS", [
	path.join(TDM_SQL_DIR, "whitelist.txt"),
	"/home/civ13/tdm/gateway/SQL/whitelist.txt",
]).map((f) => path.resolve(f));
const MEDALS_JSON = path.resolve(process.env.MEDALS_JSON || path.join(__dirname, "medals.json"));
const PROFILE_BOT_URLS = listEnv("PROFILE_BOT_URL", ["http://127.0.0.1:55555"]);
const PROFILE_BOT_TIMEOUT_MS = parseInt(process.env.PROFILE_BOT_TIMEOUT_MS, 10) || 2000;

const IMAGES_DIR = path.resolve(__dirname, "images");
const ASSETS_DIR = path.resolve(__dirname, "assets");

const store = createStore({
	sqlDir: TDM_SQL_DIR,
	stickersDm: STICKERS_DM,
	playerLogs: [...new Set(PLAYERLOGS)],
	whitelistFiles: [...new Set(WHITELISTS)],
	medalsJson: MEDALS_JSON,
});
const bot = createBotClient({
	urls: PROFILE_BOT_URLS,
	timeoutMs: PROFILE_BOT_TIMEOUT_MS,
});

view.setAssetVersion(
	["site.css", "site.js"]
		.map((f) => {
			try {
				return Math.floor(fs.statSync(path.join(ASSETS_DIR, f)).mtimeMs).toString(36);
			} catch (e) {
				return "0";
			}
		})
		.join(""),
);

// ---------------------------------------------------------------- helpers

function computeMedals(ckey, firstSeen, now) {
	const medals = [];
	const lists = store.medalLists();
	if (firstSeen) {
		if (firstSeen < "2019-08-01") {
			medals.push({
				art: "old_guard",
				name: "Old Guard",
				desc: "First seen before August 2019, in the early days.",
			});
		}
		if (yearsSince(firstSeen, now) >= 5) {
			medals.push({
				art: "five_year",
				name: "5 Year Service",
				desc: "Has played for five years or more.",
			});
		}
	}
	if (lists.mapmaker.has(ckey)) {
		medals.push({
			art: "mapmaker",
			name: "Mapmaker",
			desc: "Made maps that the community plays on.",
		});
	}
	if (lists.contributor.has(ckey)) {
		medals.push({
			art: "contributor",
			name: "Contributor",
			desc: "Gave significant work to the project.",
		});
	}
	if (lists.campaign_veteran.has(ckey)) {
		medals.push({
			art: "conspicuous_gallantry_medal",
			name: "Campaign Veteran",
			desc: "Served through the campaign.",
		});
	}
	return medals;
}

function yearsSince(iso, now) {
	const then = new Date(iso + "T00:00:00Z");
	let years = now.getUTCFullYear() - then.getUTCFullYear();
	const before =
		now.getUTCMonth() < then.getUTCMonth() ||
		(now.getUTCMonth() === then.getUTCMonth() && now.getUTCDate() < then.getUTCDate());
	if (before) years--;
	return Math.max(0, years);
}

// One line of public counts for link previews. Counts only, no names.
function summary(model) {
	const parts = [];
	const chars = model.bot ? model.bot.characters.length : 0;
	if (chars) parts.push(view.plural(chars, "character"));
	if (model.medals.length) parts.push(view.plural(model.medals.length, "medal"));
	if (model.awards.length) parts.push(view.plural(model.awards.length, "battle award"));
	const have = model.stickers.filter((s) => model.owned && model.owned.has(s.id)).length;
	if (have) parts.push(`${have} of ${model.stickers.length} stickers`);
	return parts.join(", ");
}

async function buildProfile(ckey) {
	const now = new Date();
	const firstSeen = store.firstSeen(ckey);
	const players = store.directory();
	const model = {
		ckey,
		stickers: store.stickers(),
		owned: store.collections().get(ckey) || null,
		awards: store.awardsFor(ckey),
		whitelisted: store.isWhitelisted(ckey),
		firstSeen,
		years: firstSeen ? yearsSince(firstSeen, now) : 0,
		house: store.houses().get(ckey) || null,
		wizard: store.wizardStats().get(ckey) || null,
		gladiators: store.gladiators().get(ckey) || [],
		tdmName: store.charNames().get(ckey) || "",
		role: store.factionRoles().get(ckey) || "",
		medals: computeMedals(ckey, firstSeen, now),
		bot: await bot.profile(ckey),
		isPlayer: (name) => players.some((p) => p.ckey === name),
	};
	model.known =
		!!firstSeen ||
		model.whitelisted ||
		!!model.bot ||
		!!model.tdmName ||
		!!model.role ||
		model.isPlayer(ckey);
	model.summary = summary(model);
	return model;
}

function notFound(res, title, message) {
	res.status(404).send(view.renderNotFound({ title, message }));
}

// ----------------------------------------------------------------- routes

const app = express();
app.disable("x-powered-by");

app.use((req, res, next) => {
	res.set({
		"Content-Security-Policy":
			"default-src 'none'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; font-src 'self'; form-action 'self'; base-uri 'none'",
		"X-Content-Type-Options": "nosniff",
		"Referrer-Policy": "strict-origin-when-cross-origin",
	});
	next();
});

const staticOptions = { index: false, redirect: false, maxAge: "7d" };
app.use("/profile/images", express.static(IMAGES_DIR, staticOptions));
app.use("/profile/assets", express.static(ASSETS_DIR, staticOptions));

async function directory(req, res) {
	const raw = typeof req.query.q === "string" ? req.query.q : "";
	const query = ckeyOf(raw).replace(/\s+/g, "").slice(0, 64);
	const players = store.directory();
	let shown = players;
	if (query) {
		const exact = await buildProfile(query);
		if (exact.known) return res.redirect(302, `/profile/${encodeURIComponent(query)}`);
		shown = players.filter((p) => p.ckey.includes(query));
	}
	res.send(
		view.renderDirectory({
			players,
			shown,
			query,
			stickerTotal: store.stickers().length,
			teams: store.sportsTeams(),
			game: store.gameData(),
		}),
	);
}

const wrap = (handler) => (req, res, next) => handler(req, res, next).catch(next);

app.get("/", wrap(directory));
app.get("/profile", wrap(directory));

app.get(
	"/profile/:username",
	wrap(async (req, res) => {
		const ckey = ckeyOf(req.params.username);
		if (!ckey || ckey.length > 64) {
			return notFound(res, "No such player", "That name is not a player name.");
		}
		const model = await buildProfile(ckey);
		if (!model.known) {
			return notFound(
				res,
				"No record found",
				`Nobody called "${ckey}" has played Civ13 yet. Check the spelling, or search below.`,
			);
		}
		res.send(view.renderProfile(model));
	}),
);

app.get(
	"/collection/:username",
	wrap(async (req, res) => {
		const ckey = ckeyOf(req.params.username);
		if (!ckey || ckey.length > 64) {
			return notFound(res, "No such player", "That name is not a player name.");
		}
		const stickers = store.stickers();
		const owned = store.collections().get(ckey) || null;
		const have = stickers.filter((s) => owned && owned.has(s.id)).length;
		res.send(
			view.renderCollection({
				ckey,
				stickers,
				owned,
				summary: `${have} of ${stickers.length} stickers collected.`,
			}),
		);
	}),
);

app.get("/card/:id", (req, res) => {
	const stickers = store.stickers();
	const id = req.params.id;
	let card = stickers.find((s) => s.id === id);
	if (!card && /^\d{1,4}$/.test(id)) card = stickers[parseInt(id, 10) - 1];
	if (!card) {
		return notFound(res, "Sticker not found", "There is no sticker with that name or number.");
	}
	const from = typeof req.query.from === "string" ? ckeyOf(req.query.from).slice(0, 64) : "";
	res.send(
		view.renderCard({
			card,
			total: stickers.length,
			owners: store.stickerOwners().get(card.id) || 0,
			from: from && store.collections().has(from) ? from : "",
		}),
	);
});

app.use((req, res) => {
	notFound(res, "Page not found", "That page does not exist. Search for a player instead.");
});

app.use((err, req, res, next) => {
	console.error(err);
	if (res.headersSent) return next(err);
	res
		.status(500)
		.send(
			view.renderNotFound({
				title: "Something went wrong",
				message: "The record could not be opened. Please try again in a moment.",
			}),
		);
});

if (require.main === module) {
	app.listen(PORT, HOST, () => {
		console.log(`Civ13 Collectibles running on port ${PORT}`);
	});
}

module.exports = { app };
