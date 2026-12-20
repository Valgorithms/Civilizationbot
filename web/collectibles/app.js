const express = require("express");
const fs = require("fs");
const path = require("path");

const { previewHead, escapeHtml } = require("./previews");

const app = express();
const PORT = 13131;

const COLLECT_FILE = path.resolve(
	"/home/civ13/civ13-tdm",
	"SQL",
	"collectibles.txt",
);
const AWARDS_FILE = path.resolve("/home/civ13/civ13-tdm", "SQL", "awards.txt");
const AWARDS_BR_FILE = path.resolve(
	"/home/civ13/civ13-tdm",
	"SQL",
	"awards_br.txt",
);
const WHITELIST_FILE = path.resolve(
	"/home/civ13/civ13-tdm",
	"SQL",
	"whitelist.txt",
);
const PLAYERLOGS_TDM = path.resolve(
	"/home/civ13/civ13-tdm",
	"SQL",
	"playerlogs.txt",
);
const PLAYERLOGS_RP = path.resolve(
	"/home/civ13/civ13-rp",
	"SQL",
	"playerlogs.txt",
);
const HOUSES_TDM = path.resolve("/home/civ13/civ13-tdm", "SQL", "houses.txt");
const HOUSES_RP = path.resolve("/home/civ13/civ13-rp", "SQL", "houses.txt");
const DM_FILE = path.resolve(
	"/home/civ13/civ13-wip",
	"code",
	"modules",
	"collectibles",
	"stickers.dm",
);
const IMAGES_DIR = path.resolve(__dirname, "images");
const MEDALS_JSON = path.resolve(__dirname, "medals.json");

app.use("/profile/images", express.static(IMAGES_DIR));

const MONTHS = {
	Jan: 1,
	Feb: 2,
	Mar: 3,
	Apr: 4,
	May: 5,
	Jun: 6,
	Jul: 7,
	Aug: 8,
	Sep: 9,
	Oct: 10,
	Nov: 11,
	Dec: 12,
};

function readFileLines(filepath) {
	if (!fs.existsSync(filepath)) return [];
	return fs
		.readFileSync(filepath, "utf-8")
		.split("\n")
		.filter((l) => l.trim());
}

function parseLogDate(dateStr) {
	const m = dateStr.match(
		/^(\d{4})\/(\w{3})\/(\d{2})-(\d{2}):(\d{2}):(\d{2})$/,
	);
	if (!m) return null;
	const month = MONTHS[m[2]];
	if (!month) return null;
	return `${m[1]}-${String(month).padStart(2, "0")}-${m[3]} ${m[4]}:${m[5]}:${m[6]}`;
}

function formatDate(dateStr) {
	const m = dateStr.match(
		/^(\d{4})\/(\w{3})\/(\d{2})-(\d{2}):(\d{2}):(\d{2})$/,
	);
	if (!m) return dateStr;
	const month = MONTHS[m[2]];
	if (!month) return dateStr;
	return `${m[1]}-${String(month).padStart(2, "0")}-${m[3]}`;
}

function readPlayerLogs() {
	const db = {};
	for (const filepath of [PLAYERLOGS_TDM, PLAYERLOGS_RP]) {
		for (const line of readFileLines(filepath)) {
			const cleaned = line.trim().replace(/\|$/, "");
			const parts = cleaned.split(";");
			if (parts.length < 5) continue;
			const ckey = parts[0];
			const dateStr = parts[4];
			const sortable = parseLogDate(dateStr);
			if (!sortable) continue;
			if (!db[ckey] || sortable < db[ckey].sortable) {
				db[ckey] = { sortable, display: formatDate(dateStr), raw: dateStr };
			}
		}
	}
	return db;
}

function readHouses() {
	const db = {};
	for (const filepath of [HOUSES_TDM, HOUSES_RP]) {
		for (const line of readFileLines(filepath)) {
			const parts = line.trim().split(";");
			if (parts.length < 3) continue;
			const ckey = parts[0];
			db[ckey] = {
				character: parts[1] || "",
				level: parseInt(parts[2]) || 0,
				materials: parts.length > 3 ? parts[3] : "",
			};
		}
	}
	return db;
}

function readCollections() {
	const db = {};
	for (const line of readFileLines(COLLECT_FILE)) {
		const parts = line.trim().split(";");
		if (parts.length < 2) continue;
		db[parts[0]] = parts.slice(1);
	}
	return db;
}

function readAwards() {
	const db = {};
	for (const filepath of [AWARDS_FILE, AWARDS_BR_FILE]) {
		for (const line of readFileLines(filepath)) {
			const parts = line.trim().split(";");
			if (parts.length < 3) continue;
			const ckey = parts[0];
			if (!db[ckey]) db[ckey] = [];
			db[ckey].push({
				character: parts[1] || "",
				award: parts[2] || "",
				faction: parts[3] || "",
				map: parts[4] || "",
				date: parts[5] || "",
			});
		}
	}
	return db;
}

function readWhitelist() {
	const db = {};
	for (const line of readFileLines(WHITELIST_FILE)) {
		const match = line.trim().match(/^(\S+)\s*=\s*(\S+)/);
		if (match) db[match[1]] = match[2];
	}
	return db;
}

function readManualMedals() {
	if (!fs.existsSync(MEDALS_JSON)) return { mapmaker: [], contributor: [], campaign_veteran: [] };
	return JSON.parse(fs.readFileSync(MEDALS_JSON, "utf-8"));
}

function computeMedals(username, firstSeen) {
	const medals = [];
	const manual = readManualMedals();
	const now = new Date();

	if (firstSeen && firstSeen.sortable) {
		const joined = new Date(firstSeen.sortable);
		const oldGuardCutoff = new Date("2019-08-01");
		if (joined < oldGuardCutoff) {
			medals.push({
				id: "old_guard",
				name: "Old Guard",
				desc: "First seen before August 2019 — a veteran of the early days.",
				color: "#cd6500",
			});
		}

		const fiveYearsAgo = new Date(now);
		fiveYearsAgo.setFullYear(fiveYearsAgo.getFullYear() - 5);
		if (joined < fiveYearsAgo) {
			medals.push({
				id: "five_year",
				name: "5 Year Service",
				desc: "Playing for at least five years.",
				color: "#ffd700",
			});
		}
	}

	if ((manual.mapmaker || []).includes(username)) {
		medals.push({
			id: "mapmaker",
			name: "Mapmaker",
			desc: "Awarded for creating maps for the community.",
			color: "#4f7529",
		});
	}

	if ((manual.contributor || []).includes(username)) {
		medals.push({
			id: "contributor",
			name: "Contributor",
			desc: "Awarded for significant contributions to the project.",
			color: "#507aac",
		});
	}

	if ((manual.campaign_veteran || []).includes(username)) {
		medals.push({
			id: "conspicuous_gallantry_medal",
			name: "Campaign Veteran",
			desc: "Awarded for dedicated service in the campaign.",
			color: "#c0c0c0",
		});
	}

	return medals;
}

function getStickerData() {
	const stickers = [];
	if (!fs.existsSync(DM_FILE)) return stickers;
	const content = fs.readFileSync(DM_FILE, "utf-8");

	const catNames = {
		STICKER_CAT_WONDERS: "Wonders",
		STICKER_CAT_NATURAL: "Natural Wonders",
		STICKER_CAT_TECH: "Technology",
		STICKER_CAT_WEAPONS: "Weapons",
		STICKER_CAT_ANIMALS: "Animals",
		STICKER_CAT_CROPS: "Crops",
		STICKER_CAT_MINERALS: "Minerals",
	};
	const ageNames = {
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
	const rarityNames = {
		STICKER_COMMON: { label: "Common", color: "#583d07" },
		STICKER_UNCOMMON: { label: "Uncommon", color: "#CE8946" },
		STICKER_RARE: { label: "Rare", color: "#C0C0C0" },
		STICKER_LEGENDARY: { label: "Legendary", color: "#D4AF37" },
	};

	const blocks = content
		.split(/(?=^\/datum\/sticker\/\w+$)/m)
		.filter((b) => b.startsWith("/datum/sticker/"));
	for (const block of blocks) {
		const idMatch = block.match(/id = "([^"]+)"/);
		const nameMatch = block.match(/\tname = "([^"]+)"/);
		const rarityMatch = block.match(/rarity = (STICKER_\w+)/);
		const catMatch = block.match(/category = (STICKER_CAT_\w+)/);
		const ageMatch = block.match(/age = (STICKER_AGE_\w+)/);
		const descMatch = block.match(/desc = "([^"]+)"/);
		if (!idMatch || !nameMatch) continue;
		stickers.push({
			id: idMatch[1],
			name: nameMatch[1],
			desc: descMatch ? descMatch[1] : "",
			rarity: rarityNames[rarityMatch ? rarityMatch[1] : ""] || {
				label: "Unknown",
				color: "#888",
			},
			category: catNames[catMatch[1]] || "Unknown",
			age: ageMatch ? ageNames[ageMatch[1]] || ageMatch[1] : "Unknown",
		});
	}
	return stickers;
}

app.get("/", (req, res) => {
	res.send(`<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>Civ13 Player Profiles</title>
<link href="https://fonts.googleapis.com/css2?family=Alegreya:ital,wght@0,400..900;1,400..900&display=swap" rel="stylesheet">
<style>
body{padding:0;margin:0;background:#2b1e0e;color:#f0e0c0;font-family:'Alegreya', serif;font-size:16px;line-height:170%;text-align:center}
h1{color:#ffd700;margin:0 0 6px 0;font-size:22px;padding:0}
.sub{color:#f0e0c0;margin-bottom:30px}
a,.link{color:#ffd700;text-decoration:none;background:#5a3a1a;border:1px solid #5a3a1a;padding:2px 8px;cursor:pointer}
a:hover{background:#8a6a3a}
form{margin-top:20px}
input[type=text]{padding:10px 16px;font-size:16px;border:1px solid #5a3a1a;background:#000;color:#f0e0c0;width:250px;font-family:'Alegreya', serif}
button{padding:10px 20px;font-size:16px;background:#5a3a1a;color:#ffd700;border:1px solid #5a3a1a;cursor:pointer;margin-left:8px;font-family:'Alegreya', serif}
button:hover{background:#8a6a3a}
</style></head><body>
<h1>Civ13 Player Profiles</h1>
<div class="sub">Sticker collections, awards, houses, and whitelist status</div>
<form onsubmit="window.location='/profile/'+document.getElementById('u').value;return false;">
<input type="text" id="u" placeholder="Enter username..." autofocus>
<button type="submit">View</button>
</form>
</body></html>`);
});

app.get("/profile", (req, res) => {
	res.send(`<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>Civ13 Player Profiles</title>
${previewHead("directory")}
<link href="https://fonts.googleapis.com/css2?family=Alegreya:ital,wght@0,400..900;1,400..900&display=swap" rel="stylesheet">
<style>
body{padding:0;margin:0;background:#2b1e0e;color:#f0e0c0;font-family:'Alegreya', serif;font-size:16px;line-height:170%;text-align:center;padding:40px}
h1{color:#ffd700;margin:0 0 6px 0;font-size:22px;padding:0}
.sub{color:#f0e0c0;margin-bottom:30px}
a,.link{color:#ffd700;text-decoration:none;background:#5a3a1a;border:1px solid #5a3a1a;padding:2px 8px;cursor:pointer}
a:hover{background:#8a6a3a}
form{margin-top:20px}
input[type=text]{padding:10px 16px;font-size:16px;border:1px solid #5a3a1a;background:#000;color:#f0e0c0;width:250px;font-family:'Alegreya', serif}
button{padding:10px 20px;font-size:16px;background:#5a3a1a;color:#ffd700;border:1px solid #5a3a1a;cursor:pointer;margin-left:8px;font-family:'Alegreya', serif}
button:hover{background:#8a6a3a}
</style></head><body>
<h1>Civ13 Player Profiles</h1>
<div class="sub">Sticker collections, awards, houses, and whitelist status</div>
<form onsubmit="window.location='/profile/'+document.getElementById('u').value;return false;">
<input type="text" id="u" placeholder="Enter username..." autofocus>
<button type="submit">View</button>
</form>
</body></html>`);
});

app.get("/card/:id", (req, res) => {
	const allStickers = getStickerData();
	const idParam = req.params.id;
	let card = allStickers.find((s) => s.id === idParam);
	let cardIndex = allStickers.indexOf(card) + 1;

	if (!card && /^\d+$/.test(idParam)) {
		const idx = parseInt(idParam) - 1;
		if (idx >= 0 && idx < allStickers.length) {
			card = allStickers[idx];
			cardIndex = idx + 1;
		}
	}

	if (!card)
		return res
			.status(404)
			.send(`<!DOCTYPE html><html><head><meta charset="utf-8"><title>Card Not Found</title>
<style>body{background:#2b1e0e;color:#f0e0c0;font-family:'Segoe UI',monospace;text-align:center;padding:60px}h1{color:#ffd700}</style></head><body><h1>Card Not Found</h1><p>No sticker with ID or index "${escapeHtml(idParam)}" exists.</p><a href="/">Back</a></body></html>`);

	const foilColor = card.rarity.color;
	res.send(`<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>${escapeHtml(card.name)} — Civ13</title>
${previewHead("card", card)}
<link href="https://fonts.googleapis.com/css2?family=Alegreya:ital,wght@0,400..900;1,400..900&display=swap" rel="stylesheet">
<style>
* { box-sizing: border-box; }
body{background:#1a1008;color:#f0e0c0;font-family:'Alegreya', serif;margin:0;padding:10px;display:flex;justify-content:center;align-items:center;min-height:100vh;overflow:hidden}
.card-wrap{padding:6px;background:linear-gradient(135deg,${foilColor}44,${foilColor},${foilColor}44);border-radius:12px;box-shadow:0 0 30px ${foilColor}66}
.card{background:#2b1e0e;border-radius:8px;padding:16px;width:280px;text-align:center}
.card h1{color:#ffd700;font-size:22px;margin:0 0 16px 0;padding-bottom:10px;border-bottom:2px solid ${foilColor}44}
.card-img{width:200px;height:200px;object-fit:cover;border:2px solid ${foilColor};margin-bottom:16px;background:#000;image-rendering:pixelated}
.card-meta{display:flex;justify-content:space-between;font-size:13px;color:#c0a878;margin-bottom:14px;padding:0 4px}
.card-meta span{background:#3d2b14;border:1px solid #5a3a1a;padding:2px 10px}
.card-desc{font-style:italic;color:#c0a878;font-size:13px;line-height:160%;margin-bottom:16px;padding:0 8px}
.card-rarity{text-align:center;font-size:14px;font-weight:bold;color:${foilColor}}
.card-id{color:#a4804a;font-size:11px;margin-top:12px}
.back{display:inline-block;margin-top:16px;color:#ffd700;text-decoration:none;background:#5a3a1a;border:1px solid #5a3a1a;padding:4px 14px;font-size:13px}
.back:hover{background:#8a6a3a}
</style></head><body>
<div class="card-wrap"><div class="card">
<h1>${card.name}</h1>
<img class="card-img" src="/profile/images/${card.id}.jpg" alt="${card.name}" onerror="this.style.display='none'">
<div class="card-meta"><span>${card.category}</span><span>${card.age}</span></div>
<div class="card-desc">${card.desc}</div>
<div class="card-rarity">${card.rarity.label}</div>
<div class="card-id">#${cardIndex}</div>
</div></div>
</body></html>`);
});

app.get("/profile/:username", (req, res) => {
	const username = req.params.username.toLowerCase();
	const collections = readCollections();
	const awards = readAwards();
	const whitelist = readWhitelist();
	const playerLogs = readPlayerLogs();
	const houses = readHouses();
	const allStickers = getStickerData();

	const owned = collections[username] || null;
	const ownedSet = owned ? new Set(owned) : null;
	const playerAwards = awards[username] || [];
	const isWhitelisted = !!whitelist[username];
	const discordId = whitelist[username] || null;
	const firstSeen = playerLogs[username] || null;
	const house = houses[username] || null;
	const medals = computeMedals(username, firstSeen);

	res.send(
		renderPage(
			username,
			ownedSet,
			allStickers,
			playerAwards,
			isWhitelisted,
			discordId,
			firstSeen,
			house,
			medals,
		),
	);
});

app.get("/collection/:username", (req, res) => {
	const username = req.params.username.toLowerCase();
	const collections = readCollections();
	const allStickers = getStickerData();

	const owned = collections[username] || null;
	const ownedSet = owned ? new Set(owned) : null;

	res.send(renderCollectionOnly(username, ownedSet, allStickers));
});

function renderStickersSection(ownedSet, allStickers, showMissing = true) {
	const total = allStickers.length;
	const collected = ownedSet ? ownedSet.size : 0;
	const pct = total > 0 ? Math.round((collected / total) * 100) : 0;

	const byCategory = {};
	for (const s of allStickers) {
		if (!byCategory[s.category]) byCategory[s.category] = [];
		byCategory[s.category].push(s);
	}
	const catOrder = [
		"Crops",
		"Animals",
		"Minerals",
		"Technology",
		"Weapons",
		"Natural Wonders",
		"Wonders",
	];

	if (!ownedSet) {
		return `<div class="section"><h2 class="section-title">Sticker Album</h2><div class="empty">No stickers collected yet.</div></div>`;
	}

	let cardsHtml = "";
	for (const cat of catOrder) {
		const items = byCategory[cat];
		if (!items) continue;
		const rarityOrder = { Common: 1, Uncommon: 2, Rare: 3, Legendary: 4 };
		items.sort(
			(a, b) =>
				(rarityOrder[a.rarity.label] || 0) - (rarityOrder[b.rarity.label] || 0),
		);
		const ownedCount = items.filter((s) => ownedSet.has(s.id)).length;

		if (!showMissing && ownedCount === 0) continue;

		cardsHtml += `<div class="cat-section"><h2>${cat} (${ownedCount}/${items.length})</h2><div class="cards">`;
		for (const s of items) {
			const isOwned = ownedSet.has(s.id);
			if (!showMissing && !isOwned) continue;
			const tag = isOwned ? "a" : "div";
			cardsHtml += `<${tag} ${isOwned ? `href="/card/${s.id}" ` : ""}class="card ${isOwned ? "owned" : "missing"}">
        <img class="card-img" src="/profile/images/${s.id}.jpg" alt="${s.name}" onerror="this.style.display='none'" ${isOwned ? "" : 'style="visibility:hidden"'}>
        <div class="card-name">${s.name}</div>
        ${isOwned ? `<div class="card-rarity" style="color:${s.rarity.color}">${s.rarity.label}</div><div class="card-age">${s.age}</div>` : ""}
      </${tag}>`;
		}
		cardsHtml += `</div></div>`;
	}

	return `
    <div class="section">
      <h2 class="section-title">Sticker Album</h2>
      <div class="progress">
        <div class="progress-bar"><div class="progress-fill" style="width:${pct}%"></div></div>
        <div class="progress-text">${collected} / ${total} stickers (${pct}%)</div>
      </div>
      ${cardsHtml}
    </div>`;
}

function renderCollectionOnly(username, ownedSet, allStickers) {
	const stickersHtml = renderStickersSection(ownedSet, allStickers, true);
	return `<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>${escapeHtml(username)} Collection - Civ13</title>
${previewHead("collection", username)}
<link href="https://fonts.googleapis.com/css2?family=Alegreya:ital,wght@0,400..900;1,400..900&display=swap" rel="stylesheet">
<style>
  * { box-sizing: border-box; }
  body { background: #2b1e0e; color: #f0e0c0; font-family: 'Alegreya', serif; font-size: 16px; line-height: 1.5; margin: 0; padding: 5px; overflow-x: hidden; }
  h2 { color: #ffd700; margin: 0; padding: 12px 0 6px 0; font-size: 16px; }
  .section { margin: 0 auto; max-width: 960px; border: 1px solid #5a3a1a; background: #3d2b14; padding: 8px; }
  .section-title { color: #ffd700; border-bottom: 2px solid #5a3a1a; padding-bottom: 8px; font-size: 16px; }
  .progress { text-align: center; margin: 15px 0; }
  .progress-bar { background: #000; border: 1px solid #666; height: 14px; width: 100%; max-width: 280px; margin: 10px auto; overflow: hidden; position: relative; }
  .progress-fill { background: #5a3a1a; height: 100%; }
  .progress-text { color: #f0e0c0; font-size: 14px; }
  .cards { display: flex; flex-wrap: wrap; gap: 8px; justify-content: center; }
  .card { width: 130px; padding: 8px; text-align: center; border: 1px solid #5a3a1a; background: #3d2b14; text-decoration: none; }
  .card.owned { border-color: #5a3a1a; background: #3d2b14; }
  .card.missing { border-color: #3d2b14; background: #2b1e0e; opacity: 0.4; }
  .card-img { width: 90px; height: 90px; object-fit: cover; margin-bottom: 4px; background: #000; border: 1px solid #5a3a1a; image-rendering: pixelated; }
  .card-name { font-weight: bold; font-size: 12px; margin-bottom: 2px; color: #ffd700; }
  .card.missing .card-name { color: #f0e0c0; }
  .card-rarity { font-size: 10px; font-weight: bold; }
  .card-age { font-size: 9px; color: #f0e0c0; }
  .cat-section h2 { font-size: 15px; color: #ffd700; margin: 0 0 8px; padding-bottom: 4px; border-bottom: 1px solid #5a3a1a; }
  .empty { color: #5a3a1a; font-style: italic; padding: 20px 0; text-align: center; }
</style>
</head>
<body>${stickersHtml}</body>
</html>`;
}

function renderPage(
	username,
	ownedSet,
	allStickers,
	playerAwards,
	isWhitelisted,
	discordId,
	firstSeen,
	house,
	medals,
) {
	const badges = [];
	if (isWhitelisted)
		badges.push('<span class="badge badge-green">Whitelisted</span>');
	else badges.push('<span class="badge badge-red">Not Whitelisted</span>');
	if (discordId) badges.push(`<span class="badge badge-blue">Discord</span>`);
	if (firstSeen)
		badges.push(
			`<span class="badge badge-gray">First seen: ${firstSeen.display}</span>`,
		);

	const stickersSection = renderStickersSection(ownedSet, allStickers, false);

	let badgesSection = "";
	let awardsSection = "";
	if (playerAwards.length > 0) {
		let rows = "";
		for (const a of playerAwards) {
			rows += `<tr>
        <td>${a.award}</td>
        <td>${a.character}</td>
        <td><span class="faction">${a.faction}</span></td>
        <td>${a.map}</td>
        <td>${a.date}</td>
      </tr>`;
		}
		awardsSection = `
      <div class="section">
        <h2 class="section-title">Awards (${playerAwards.length})</h2>
        <table class="awards-table">
          <thead><tr><th>Award</th><th>Character</th><th>Faction</th><th>Map</th><th>Date</th></tr></thead>
          <tbody>${rows}</tbody>
        </table>
      </div>`;
	} else {
		awardsSection = `<div class="section"><h2 class="section-title">Awards</h2><div class="empty">No awards yet.</div></div>`;
	}

	let houseSection = "";
	if (house) {
		const levelMap = {
			0: "I.D.I.O.T. — Inept & Deficient Individual's Ordinary Test (level 0)",
			1: "U.N.G.A. — Underperforming Numpty General Assessment (level 1)",
			2: "C.O.A.L. — Community Ordinary Amateur License (level 2)",
			3: "G.E.M. — Gravity & Elemental Manipulation (level 3)",
			4: "B.A.S.E.D. — Boarwart Advanced Sorcery & Experimental Deeds (level 4)",
			5: "C.H.A.D. — Classified High-level Arcane Destruction (level 5)",
			R: "L.O.S.E.R. — Llanboarwart Outcast & Sub-standard Educational Reject",
			T: "Professor of Magical Arts",
		};
		const wizardRankIcons = {
			0: "wizard_idiot",
			1: "wizard_unga",
			2: "wizard_coal",
			3: "wizard_gem",
			4: "wizard_based",
			5: "wizard_chad",
			R: "wizard_loser",
			T: "wizard_professor",
		};
		const levelText = levelMap[house.level] || house.level;
		houseSection = `
      <div class="section">
        <h2 class="section-title">Llanboarwart Academy of Magical Education</h2>
        <div class="house-info">
          <div class="house-detail"><span class="house-label">House:</span> ${house.character}</div>
          <div class="house-detail"><span class="house-label">Level:</span> ${levelText}</div>
          ${
						wizardRankIcons[house.level]
							? `
            <img class="wizard-rank-icon" src="/profile/images/medals/${wizardRankIcons[house.level]}.png" alt="Wizard Rank Icon" onerror="this.style.display='none'">
          `
							: ""
					}
        </div>
      </div>`;
	} else {
		houseSection = `<div class="section"><h2 class="section-title">Llanboarwart Academy of Magical Education</h2><div class="empty">No house data.</div></div>`;
	}

	let medalsSection = "";
	if (medals.length > 0) {
		let medalsHtml = "";
		for (const m of medals) {
			medalsHtml += `<div class="medal">
        <img class="medal-img" src="/profile/images/medals/${m.id}.png" alt="${m.name}" onerror="this.style.display='none'">
        <div class="medal-name" style="color:${m.color}">${m.name}</div>
        <div class="medal-desc">${m.desc}</div>
      </div>`;
		}
		medalsSection = `
      <div class="section">
        <h2 class="section-title">Medals</h2>
        <div class="medals-grid">${medalsHtml}</div>
      </div>`;
	} else {
		medalsSection = `<div class="section"><h2 class="section-title">Medals</h2><div class="empty">No medals earned.</div></div>`;
	}

	const AWARD_BADGES = {
		"combat medical badge": {
			id: "combat_medical_badge",
			name: "Combat Medical Badge",
		},
		"tank destroyer silver badge": {
			id: "tank_destroyer_silver",
			name: "Tank Destroyer Silver",
		},
		"tank destroyer gold badge": {
			id: "tank_destroyer_gold",
			name: "Tank Destroyer Gold",
		},
		"assault badge": { id: "assault_badge", name: "Assault Badge" },
		"wounded badge": { id: "wounded_badge", name: "Wounded Badge" },
		"wounded silver badge": {
			id: "wounded_silver",
			name: "Wounded Silver Badge",
		},
		"wounded gold badge": { id: "wounded_gold", name: "Wounded Gold Badge" },
		"iron cross 1st class": {
			id: "iron_cross_1st",
			name: "Iron Cross 1st Class",
		},
		"iron cross 2nd class": {
			id: "iron_cross_2nd",
			name: "Iron Cross 2nd Class",
		},
		"long service medal": { id: "long_service", name: "Long Service Medal" },
	};

	if (playerAwards.length > 0) {
		let badgesHtml = "";
		const seen = new Set();
		for (const a of playerAwards) {
			const info = AWARD_BADGES[a.award];
			if (!info) continue;
			const key = info.id + "|" + a.faction;
			if (seen.has(key)) continue;
			seen.add(key);
			const count = playerAwards.filter(
				(x) => x.award === a.award && x.faction === a.faction,
			).length;
			badgesHtml += `<div class="award-badge">
        <img class="award-badge-img" src="/profile/images/medals/${info.id}.png" alt="${info.name}" onerror="this.style.display='none'">
        <div class="award-badge-name">${info.name}</div>
        <div class="award-badge-faction">${a.faction}${count > 1 ? " (" + count + "x)" : ""}</div>
      </div>`;
		}
		if (badgesHtml) {
			badgesSection = `
        <div class="section">
          <h2 class="section-title">Badges</h2>
          <div class="badges-grid">${badgesHtml}</div>
        </div>`;
		}
	}

	return `<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>${escapeHtml(username)} - Civ13</title>
${previewHead("profile", username)}
<link href="https://fonts.googleapis.com/css2?family=Alegreya:ital,wght@0,400..900;1,400..900&display=swap" rel="stylesheet">
<style>
  * { box-sizing: border-box; }
  body { background: #2b1e0e; color: #f0e0c0; font-family: 'Alegreya', serif; font-size: 16px; line-height: 1.5; margin: 0; padding: 10px; overflow-x: hidden; }
  h1, h2, h3 { color: #ffd700; margin: 0; padding: 12px 0 6px 0; }
  h1 { font-size: 18px; }
  h2 { font-size: 16px; }
  .header { text-align: center; padding: 10px 0; }
  .header h1 { font-size: 22px; padding: 0; }
  .badges { margin: 10px 0; }
  .badge { display: inline-block; padding: 3px 10px; font-size: 13px; font-weight: bold; margin: 3px 2px; border: 1px solid #5a3a1a; background: #3d2b14; color: #ffd700; }
  .badge-green { background: #2f943c; color: #fff; border-color: #2f943c; }
  .badge-red { background: #999; color: #fff; border-color: #666; }
  .badge-blue { background: #507aac; color: #fff; border-color: #507aac; }
  .badge-gray { background: #3d2b14; color: #f0e0c0; }
  .badge-orange { background: #cacc00; color: #000; border-color: #cacc00; }
  .section { margin: 15px auto; max-width: 960px; border: 1px solid #5a3a1a; background: #3d2b14; padding: 8px; }
  .section-title { color: #ffd700; border-bottom: 2px solid #5a3a1a; padding-bottom: 8px; font-size: 16px; }
  .progress { text-align: center; margin: 15px 0; }
  .progress-bar { background: #000; border: 1px solid #666; height: 14px; width: 100%; max-width: 280px; margin: 10px auto; overflow: hidden; position: relative; }
  .progress-fill { background: #5a3a1a; height: 100%; }
  .progress-text { color: #f0e0c0; font-size: 14px; }
  .cards { display: flex; flex-wrap: wrap; gap: 8px; }
  .card { width: 130px; padding: 8px; text-align: center; border: 1px solid #5a3a1a; background: #3d2b14; text-decoration: none; }
  .card.owned { border-color: #5a3a1a; background: #3d2b14; }
  .card.missing { border-color: #3d2b14; background: #2b1e0e; opacity: 0.4; }
  .card-img { width: 90px; height: 90px; object-fit: cover; margin-bottom: 4px; background: #000; border: 1px solid #5a3a1a; image-rendering: pixelated; }
  .card-name { font-weight: bold; font-size: 12px; margin-bottom: 2px; color: #ffd700; }
  .card.missing .card-name { color: #f0e0c0; }
  .card-rarity { font-size: 10px; font-weight: bold; }
  .card-age { font-size: 9px; color: #f0e0c0; }
  .cat-section { margin-bottom: 16px; }
  .cat-section h2 { font-size: 15px; color: #ffd700; margin: 0 0 8px; padding-bottom: 4px; border-bottom: 1px solid #5a3a1a; }
  .awards-table { width: 100%; border-collapse: collapse; font-size: 14px; }
  .awards-table th { text-align: left; padding: 8px; border-bottom: 2px solid #5a3a1a; color: #ffd700; font-size: 12px; }
  .awards-table td { padding: 8px; border-bottom: 1px solid #5a3a1a; }
  .awards-table tr:hover { background: #2b1e0e; }
  .faction { background: #2b1e0e; padding: 2px 8px; border: 1px solid #5a3a1a; font-size: 12px; }
  .house-info { padding: 10px 0; }
  .house-detail { margin: 4px 0; font-size: 14px; }
  .house-label { color: #ffd700; font-weight: bold; }
  .wizard-rank-icon {
    width: 64px; /* Adjust size as needed */
    height: 64px; /* Adjust size as needed */
    object-fit: contain; margin-top: 10px;
  }
  .empty { color: #5a3a1a; font-style: italic; padding: 20px 0; text-align: center; }
  .medals-grid { display: flex; flex-wrap: wrap; gap: 12px; }
  .medal { width: 160px; padding: 12px; text-align: center; border: 1px solid #5a3a1a; background: #2b1e0e; }
  .medal-img { width: 64px; height: 64px; object-fit: contain; margin-bottom: 6px; background: #000; border: 1px solid #5a3a1a; image-rendering: pixelated; }
  .medal-name { font-weight: bold; font-size: 13px; margin-bottom: 4px; }
  .medal-desc { font-size: 11px; color: #f0e0c0; }
  .badges-grid { display: flex; flex-wrap: wrap; gap: 10px; }
  .award-badge { width: 100px; padding: 10px; text-align: center; border: 1px solid #5a3a1a; background: #2b1e0e; }
  .award-badge-img { width: 48px; height: 48px; object-fit: contain; margin-bottom: 4px; background: #000; border: 1px solid #5a3a1a; }
  .award-badge-name { font-size: 11px; font-weight: bold; color: #ffd700; }
  .award-badge-faction { font-size: 10px; color: #f0e0c0; }
</style>
</head>
<body>
<div class="header">
  <h1>${escapeHtml(username)}</h1>
  <div class="badges">${badges.join("")}</div>
</div>

${medalsSection}
${badgesSection}
${houseSection}
${awardsSection}
${stickersSection}

</body>
</html>`;
}

app.listen(PORT, () => {
	console.log(`Civ13 Collectibles running on port ${PORT}`);
});
