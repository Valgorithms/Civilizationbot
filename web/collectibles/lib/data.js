// Loads the game's flat stat files. Every file is parsed once and kept until
// its mtime or size changes. Private fields (IPs, CIDs, Discord ids) are
// dropped while parsing, so nothing downstream can print them.
const fs = require("fs");
const path = require("path");

const MONTHS = {
	Jan: "01",
	Feb: "02",
	Mar: "03",
	Apr: "04",
	May: "05",
	Jun: "06",
	Jul: "07",
	Aug: "08",
	Sep: "09",
	Oct: "10",
	Nov: "11",
	Dec: "12",
};

// The order the game writes a gladiator's stats in (gladiator_control.dm).
const GLADIATOR_STATS = [
	"Strength",
	"Crafting",
	"Rifle",
	"Dexterity",
	"Swords",
	"Pistol",
	"Bows",
	"Medical",
	"Philosophy",
	"Machine gun",
	"Stamina",
];

const RARITIES = {
	STICKER_COMMON: { key: "common", label: "Common", rank: 1 },
	STICKER_UNCOMMON: { key: "uncommon", label: "Uncommon", rank: 2 },
	STICKER_RARE: { key: "rare", label: "Rare", rank: 3 },
	STICKER_LEGENDARY: { key: "legendary", label: "Legendary", rank: 4 },
};
const CATEGORY_NAMES = {
	STICKER_CAT_WONDERS: "Wonders",
	STICKER_CAT_NATURAL: "Natural Wonders",
	STICKER_CAT_TECH: "Technology",
	STICKER_CAT_WEAPONS: "Weapons",
	STICKER_CAT_ANIMALS: "Animals",
	STICKER_CAT_CROPS: "Crops",
	STICKER_CAT_MINERALS: "Minerals",
};
const AGE_NAMES = {
	STICKER_AGE_STONE: "Stone Age",
	STICKER_AGE_CLASSICAL: "Classical Age",
	STICKER_AGE_MEDIEVAL: "Medieval Age",
	STICKER_AGE_IMPERIAL: "Imperial Age",
	STICKER_AGE_INDUSTRIAL: "Industrial Age",
	STICKER_AGE_WW1: "WW1",
	STICKER_AGE_WW2: "WW2",
	STICKER_AGE_COLDWAR: "Cold War",
	STICKER_AGE_MODERN: "Modern Age",
};
const CATEGORY_ORDER = [
	"Crops",
	"Animals",
	"Minerals",
	"Technology",
	"Weapons",
	"Natural Wonders",
	"Wonders",
];

function ckeyOf(value) {
	return String(value || "")
		.trim()
		.toLowerCase();
}

function lines(text) {
	return text.split(/\r?\n/).filter((l) => l.trim());
}

// ---------------------------------------------------------------- parsers

function parseAwards(text, mode) {
	const out = [];
	for (const line of lines(text)) {
		const p = line.trim().split(";");
		if (p.length < 3 || !p[0]) continue;
		out.push({
			ckey: ckeyOf(p[0]),
			character: (p[1] || "").trim(),
			award: (p[2] || "").trim().toLowerCase(),
			faction: (p[3] || "").trim(),
			map: (p[4] || "").trim(),
			date: /^\d{4}\/\d{2}\/\d{2}$/.test((p[5] || "").trim())
				? p[5].trim().replace(/\//g, "-")
				: "",
			mode,
		});
	}
	return out;
}

function parseCollectibles(text) {
	const db = new Map();
	for (const line of lines(text)) {
		const p = line.trim().split(";");
		if (p.length < 2 || !p[0]) continue;
		const ids = p
			.slice(1)
			.map((s) => s.trim())
			.filter(Boolean);
		db.set(ckeyOf(p[0]), new Set(ids));
	}
	return db;
}

function parseHouses(text) {
	const db = new Map();
	for (const line of lines(text)) {
		const p = line.trim().split(";");
		if (p.length < 3 || !p[0]) continue;
		const raw = (p[2] || "").trim();
		db.set(ckeyOf(p[0]), {
			house: (p[1] || "").trim(),
			level: /^\d+$/.test(raw) ? String(parseInt(raw, 10)) : raw.toUpperCase(),
		});
	}
	return db;
}

function parseWizardStats(text) {
	const db = new Map();
	for (const line of lines(text)) {
		const p = line.trim().split(";");
		if (p.length < 3 || !p[0]) continue;
		const kills = [];
		for (const entry of p.slice(3)) {
			const at = entry.lastIndexOf(",");
			if (at < 1) continue;
			const count = parseInt(entry.slice(at + 1), 10);
			const enemy = entry.slice(0, at).trim();
			if (enemy && count > 0) kills.push({ enemy, count });
		}
		kills.sort((a, b) => b.count - a.count || a.enemy.localeCompare(b.enemy));
		db.set(ckeyOf(p[0]), {
			wins: parseInt(p[1], 10) || 0,
			losses: parseInt(p[2], 10) || 0,
			kills,
		});
	}
	return db;
}

function parseGladiators(text) {
	const db = new Map();
	for (const line of lines(text)) {
		const p = line.trim().split(";");
		if (p.length < 6 || !p[0]) continue;
		const ckey = ckeyOf(p[0]);
		const stats = p[2].split(",").map((n) => parseFloat(n));
		const entry = {
			name: (p[1] || "").trim(),
			stats: GLADIATOR_STATS.map((name, i) => ({
				name,
				level: Number.isFinite(stats[i]) ? stats[i] : 100,
			})),
			dead: p[3].trim() === "1",
			victories: parseInt(p[4], 10) || 0,
			matches: parseInt(p[5], 10) || 0,
		};
		if (!db.has(ckey)) db.set(ckey, []);
		db.get(ckey).push(entry);
	}
	for (const list of db.values()) {
		list.sort(
			(a, b) =>
				Number(a.dead) - Number(b.dead) ||
				b.victories - a.victories ||
				b.matches - a.matches,
		);
	}
	return db;
}

function parseColor(value) {
	let v = value;
	try {
		v = decodeURIComponent(value);
	} catch (e) {
		return null;
	}
	return /^#[0-9a-fA-F]{6}$/.test(v) ? v.toLowerCase() : null;
}

function parseSportsTeams(text) {
	const teams = [];
	for (const line of lines(text)) {
		const [name, kitText] = line.split("|||");
		if (!name || !name.trim() || !kitText) continue;
		const kits = [];
		for (const raw of kitText.split("===")) {
			const kit = {};
			for (const pair of raw.trim().split("&")) {
				const eq = pair.indexOf("=");
				if (eq < 1) continue;
				kit[pair.slice(0, eq)] = parseColor(pair.slice(eq + 1));
			}
			if (kit.shirt_color) kits.push(kit);
		}
		teams.push({ name: name.trim(), kits: kits.slice(0, 3) });
	}
	return teams;
}

function parseCharprefs(text) {
	const db = new Map();
	for (const line of lines(text)) {
		const semi = line.indexOf(";");
		if (semi < 1) continue;
		const m = line.slice(semi + 1).match(/(?:^|&)real_name=([^&|]*)/);
		const name = m ? m[1].trim() : "";
		if (name) db.set(ckeyOf(line.slice(0, semi)), name);
	}
	return db;
}

function parseFactionList(text) {
	const db = new Map();
	for (const line of lines(text)) {
		const p = line.trim().split(";");
		if (p.length < 2 || !p[0] || !p[1].trim()) continue;
		db.set(ckeyOf(p[0]), p[1].trim());
	}
	return db;
}

function parseGameData(text) {
	const out = {};
	for (const line of lines(text)) {
		const at = line.indexOf(":");
		if (at < 1) continue;
		out[line.slice(0, at).trim()] = line.slice(at + 1).trim();
	}
	return out;
}

// Keeps the ckeys only. The Discord id on each line is never stored.
function parseWhitelist(text) {
	const set = new Set();
	for (const line of lines(text)) {
		const m = line.trim().match(/^(\S+)\s*=\s*\S+/);
		if (m) set.add(ckeyOf(m[1]));
	}
	return set;
}

// Keeps the earliest date per ckey only. IP and CID fields are never stored.
function parsePlayerLogs(text) {
	const db = new Map();
	for (const line of lines(text)) {
		const p = line.trim().replace(/\|$/, "").split(";");
		if (p.length < 5 || !p[0]) continue;
		const m = p[4].match(/^(\d{4})\/(\w{3})\/(\d{2})-\d{2}:\d{2}:\d{2}$/);
		if (!m || !MONTHS[m[2]]) continue;
		const date = `${m[1]}-${MONTHS[m[2]]}-${m[3]}`;
		const ckey = ckeyOf(p[0]);
		const known = db.get(ckey);
		if (!known || date < known) db.set(ckey, date);
	}
	return db;
}

function parseStickers(text) {
	// The game file defines its own labels; they win over the built-in tables.
	const defines = {};
	for (const m of text.matchAll(/^#define\s+(STICKER_\w+)\s+"([^"]*)"/gm)) {
		defines[m[1]] = m[2];
	}
	const stickers = [];
	const blocks = text
		.split(/(?=^\/datum\/sticker\/\w+\s*$)/m)
		.filter((b) => /^\/datum\/sticker\/\w+\s*$/m.test(b.split("\n")[0]));
	for (const block of blocks) {
		const id = block.match(/^\s+id = "([^"]+)"/m);
		const name = block.match(/^\s+name = "([^"]+)"/m);
		if (!id || !name) continue;
		const desc = block.match(/^\s+desc = "((?:[^"\\]|\\.)*)"/m);
		const rarity = block.match(/^\s+rarity = (STICKER_\w+)/m);
		const cat = block.match(/^\s+category = (STICKER_CAT_\w+)/m);
		const age = block.match(/^\s+age = (STICKER_AGE_\w+)/m);
		const catKey = cat ? cat[1] : "STICKER_CAT_TECH";
		const ageKey = age ? age[1] : "STICKER_AGE_STONE";
		stickers.push({
			id: id[1],
			name: name[1],
			desc: desc ? desc[1].replace(/\\(.)/g, "$1") : "",
			rarity: RARITIES[rarity ? rarity[1] : ""] || RARITIES.STICKER_COMMON,
			category: defines[catKey] || CATEGORY_NAMES[catKey] || "Other",
			age: defines[ageKey] || AGE_NAMES[ageKey] || "",
			number: stickers.length + 1,
		});
	}
	return stickers;
}

function parseMedals(text) {
	const raw = JSON.parse(text);
	const out = {};
	for (const key of ["mapmaker", "contributor", "campaign_veteran"]) {
		out[key] = new Set((Array.isArray(raw[key]) ? raw[key] : []).map(ckeyOf));
	}
	return out;
}

// ------------------------------------------------------------------ store

function createStore(config) {
	const cache = new Map();
	const recheckMs = config.recheckMs ?? 2000;

	// Returns parse(text) for a file, re-reading only when the file changed.
	function load(file, parse, fallback) {
		const key = file + "\0" + parse.name;
		const now = Date.now();
		let entry = cache.get(key);
		if (entry && now - entry.checked < recheckMs) return entry.value;
		let stat = null;
		try {
			stat = fs.statSync(file);
		} catch (e) {
			stat = null;
		}
		if (!stat) {
			entry = { checked: now, mtime: -1, size: -1, value: fallback() };
			cache.set(key, entry);
			return entry.value;
		}
		if (entry && entry.mtime === stat.mtimeMs && entry.size === stat.size) {
			entry.checked = now;
			return entry.value;
		}
		let value;
		try {
			value = parse(fs.readFileSync(file, "utf-8"));
		} catch (e) {
			console.error(`Could not read ${file}: ${e.message}`);
			value = entry ? entry.value : fallback();
		}
		cache.set(key, {
			checked: now,
			mtime: stat.mtimeMs,
			size: stat.size,
			value,
		});
		return value;
	}

	const sql = (name) => path.join(config.sqlDir, name);
	const emptyMap = () => new Map();

	const api = {
		stickers: () => load(config.stickersDm, parseStickers, () => []),
		collections: () => load(sql("collectibles.txt"), parseCollectibles, emptyMap),
		awards() {
			const tdm = load(
				sql("awards.txt"),
				function awardsTdm(t) {
					return parseAwards(t, "tdm");
				},
				() => [],
			);
			const br = load(
				sql("awards_br.txt"),
				function awardsBr(t) {
					return parseAwards(t, "br");
				},
				() => [],
			);
			return tdm.concat(br);
		},
		houses: () => load(sql("houses.txt"), parseHouses, emptyMap),
		wizardStats: () => load(sql("wizard_boy_stats.txt"), parseWizardStats, emptyMap),
		gladiators: () => load(sql("gladiator_stats.txt"), parseGladiators, emptyMap),
		sportsTeams: () => load(sql("sports_teams.txt"), parseSportsTeams, () => []),
		charNames: () => load(sql("charprefs.txt"), parseCharprefs, emptyMap),
		factionRoles: () => load(sql("factionlist.txt"), parseFactionList, emptyMap),
		gameData: () => load(sql("gamedata.txt"), parseGameData, () => ({})),
		medalLists: () =>
			load(config.medalsJson, parseMedals, () => ({
				mapmaker: new Set(),
				contributor: new Set(),
				campaign_veteran: new Set(),
			})),
		isWhitelisted(ckey) {
			return config.whitelistFiles.some((f) =>
				load(f, parseWhitelist, () => new Set()).has(ckey),
			);
		},
		firstSeen(ckey) {
			let first = null;
			for (const f of config.playerLogs) {
				const date = load(f, parsePlayerLogs, emptyMap).get(ckey);
				if (date && (!first || date < first)) first = date;
			}
			return first;
		},
	};

	api.awardsFor = (ckey) =>
		api
			.awards()
			.filter((a) => a.ckey === ckey)
			.sort((a, b) => b.date.localeCompare(a.date));

	// How many players hold each sticker.
	api.stickerOwners = () => {
		const counts = new Map();
		for (const set of api.collections().values()) {
			for (const id of set) counts.set(id, (counts.get(id) || 0) + 1);
		}
		return counts;
	};

	// Every player who has something public to show, with headline counts.
	api.directory = () => {
		const valid = new Set(api.stickers().map((s) => s.id));
		const players = new Map();
		const get = (ckey) => {
			if (!players.has(ckey)) {
				players.set(ckey, {
					ckey,
					awards: 0,
					stickers: 0,
					victories: 0,
					house: "",
				});
			}
			return players.get(ckey);
		};
		for (const a of api.awards()) get(a.ckey).awards++;
		for (const [ckey, set] of api.collections()) {
			let n = 0;
			for (const id of set) if (valid.has(id)) n++;
			get(ckey).stickers = n;
		}
		for (const [ckey, h] of api.houses()) get(ckey).house = h.house;
		for (const ckey of api.wizardStats().keys()) get(ckey);
		for (const [ckey, list] of api.gladiators()) {
			get(ckey).victories = list.reduce((n, g) => n + g.victories, 0);
		}
		const medalLists = api.medalLists();
		for (const set of Object.values(medalLists)) {
			for (const ckey of set) if (ckey) get(ckey);
		}
		return [...players.values()].sort((a, b) => a.ckey.localeCompare(b.ckey));
	};

	return api;
}

module.exports = {
	createStore,
	ckeyOf,
	CATEGORY_ORDER,
	GLADIATOR_STATS,
	// Exported for tests.
	parsePlayerLogs,
	parseWhitelist,
	parseStickers,
};
