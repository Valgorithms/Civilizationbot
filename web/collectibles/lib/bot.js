// Asks the bot for a player's characters (see docs/profile-api.md).
// Any failure means "no characters": the page never shows an error for it.
// Only the fields listed here are copied, so nothing else the bot might send
// can reach a page.

const PNG_MAGIC = "iVBORw0KGgo";
const FACINGS = ["south", "west", "north", "east"];

function text(value, limit) {
	if (typeof value !== "string" && typeof value !== "number") return "";
	return Array.from(
		String(value)
			.replace(/[\u0000-\u0008\u000b-\u001f\u007f]/g, " ")
			.trim(),
	)
		.slice(0, limit)
		.join("");
}

function number(value) {
	const n = typeof value === "string" && value.trim() !== "" ? Number(value) : value;
	return typeof n === "number" && Number.isFinite(n) ? n : null;
}

// Accepts unix seconds (number or digits) or an ISO date; returns YYYY-MM-DD.
function date(value) {
	if (value === null || value === undefined || value === "") return "";
	let d;
	if (typeof value === "number" || /^\d+$/.test(String(value))) {
		d = new Date(Number(value) * 1000);
	} else {
		d = new Date(String(value));
	}
	if (Number.isNaN(d.getTime()) || d.getUTCFullYear() < 2000) return "";
	return d.toISOString().slice(0, 10);
}

function png(value) {
	if (typeof value !== "string") return "";
	const v = value.replace(/^data:image\/png;base64,/, "");
	if (v.length > 90000 || !v.startsWith(PNG_MAGIC)) return "";
	return /^[A-Za-z0-9+/]+=*$/.test(v) ? v : "";
}

function list(value, limit, map) {
	if (!Array.isArray(value)) return [];
	const out = [];
	for (const item of value) {
		if (out.length >= limit) break;
		if (!item || typeof item !== "object") continue;
		const mapped = map(item);
		if (mapped) out.push(mapped);
	}
	return out;
}

function accolade(a) {
	const name = text(a.name, 80);
	if (!name) return null;
	return {
		name,
		description: text(a.description, 240),
		earned: date(a.earned_at),
	};
}

function character(c) {
	const name = text(c.name, 80);
	if (!name) return null;
	const portraits = {};
	if (c.portraits && typeof c.portraits === "object") {
		for (const facing of FACINGS) {
			const data = png(c.portraits[facing]);
			if (data) portraits[facing] = data;
		}
	}
	const age = number(c.age);
	return {
		slot: number(c.slot),
		name,
		age: age !== null && age > 0 && age < 1000 ? Math.floor(age) : null,
		faction: text(c.faction, 80),
		land: text(c.land, 80),
		sign: text(c.sign, 60),
		signText: text(c.sign_text, 400),
		flavor: text(c.flavor, 1500),
		saved: date(c.saved_at),
		skills: list(c.skills, 24, (s) => {
			const skill = text(s.name, 40);
			const level = number(s.level);
			return skill && level !== null ? { name: skill, level } : null;
		}),
		equipment: list(c.equipment, 24, (e) => {
			const item = text(e.name, 100);
			return item ? { slot: text(e.slot, 30), name: item } : null;
		}),
		portraits,
		accolades: list(c.accolades, 60, accolade),
	};
}

// Turns a bot answer into the shape the pages use, or null when it holds nothing.
function sanitize(raw) {
	if (!raw || typeof raw !== "object") return null;
	const profile = {
		updated: date(raw.updated),
		characters: list(raw.characters, 12, character),
		accolades: list(raw.accolades, 80, accolade),
		karma: null,
	};
	if (raw.karma && typeof raw.karma === "object") {
		// Totals only. Who gave a rating is never read.
		const score = number(raw.karma.score);
		const ratings = number(raw.karma.ratings);
		if (score !== null && ratings !== null && ratings > 0) {
			profile.karma = { score: Math.round(score), ratings: Math.floor(ratings) };
		}
	}
	if (!profile.characters.length && !profile.accolades.length && !profile.karma) {
		return null;
	}
	return profile;
}

function merge(profiles) {
	const found = profiles.filter(Boolean);
	if (found.length < 2) return found[0] || null;
	const out = { updated: "", characters: [], accolades: [], karma: null };
	const seenCharacters = new Set();
	const seenAccolades = new Set();
	for (const p of found) {
		if (p.updated > out.updated) out.updated = p.updated;
		for (const c of p.characters) {
			const key = `${c.land}\0${c.slot}\0${c.name}`;
			if (seenCharacters.has(key)) continue;
			seenCharacters.add(key);
			out.characters.push(c);
		}
		for (const a of p.accolades) {
			if (seenAccolades.has(a.name)) continue;
			seenAccolades.add(a.name);
			out.accolades.push(a);
		}
		if (!out.karma && p.karma) out.karma = p.karma;
	}
	return out;
}

function createBotClient(config) {
	const urls = config.urls.map((u) => u.replace(/\/+$/, "")).filter(Boolean);
	const timeoutMs = config.timeoutMs ?? 2000;
	const cacheMs = config.cacheMs ?? 30000;
	const cache = new Map();

	async function ask(base, ckey) {
		try {
			const res = await fetch(`${base}/profiles/${encodeURIComponent(ckey)}`, {
				headers: { accept: "application/json" },
				redirect: "error",
				signal: AbortSignal.timeout(timeoutMs),
			});
			if (!res.ok) return null;
			return sanitize(await res.json());
		} catch (e) {
			return null;
		}
	}

	return {
		async profile(ckey) {
			if (!urls.length || !ckey || ckey.length > 64) return null;
			const now = Date.now();
			const hit = cache.get(ckey);
			if (hit && now - hit.at < cacheMs) return hit.value;
			const value = merge(await Promise.all(urls.map((u) => ask(u, ckey))));
			if (cache.size > 2000) cache.clear();
			cache.set(ckey, { at: now, value });
			return value;
		},
	};
}

module.exports = { createBotClient, sanitize, FACINGS };
