// HTML for every page. All text that comes from a player, a game file or the
// bot goes through e() before it reaches the page.
const { previewHead, escapeHtml: e } = require("../previews");
const { CATEGORY_ORDER } = require("./data");
const { FACINGS } = require("./bot");

const MONTH_NAMES = [
	"Jan",
	"Feb",
	"Mar",
	"Apr",
	"May",
	"Jun",
	"Jul",
	"Aug",
	"Sep",
	"Oct",
	"Nov",
	"Dec",
];

// Award name in the game file -> badge art in images/medals.
const AWARD_ART = {
	"combat medical badge": "combat_medical_badge",
	"tank destroyer silver badge": "tank_destroyer_silver",
	"tank destroyer gold badge": "tank_destroyer_gold",
	"assault badge": "assault_badge",
	"wounded badge": "wounded_badge",
	"wounded silver badge": "wounded_silver",
	"wounded gold badge": "wounded_gold",
	"iron cross 1st class": "iron_cross_1st",
	"iron cross 2nd class": "iron_cross_2nd",
};

const ACADEMY_LEVELS = {
	0: ["I.D.I.O.T.", "Inept & Deficient Individual's Ordinary Test", "wizard_idiot"],
	1: ["U.N.G.A.", "Underperforming Numpty General Assessment", "wizard_unga"],
	2: ["C.O.A.L.", "Community Ordinary Amateur License", "wizard_coal"],
	3: ["G.E.M.", "Gravity & Elemental Manipulation", "wizard_gem"],
	4: ["B.A.S.E.D.", "Boarwart Advanced Sorcery & Experimental Deeds", "wizard_based"],
	5: ["C.H.A.D.", "Classified High-level Arcane Destruction", "wizard_chad"],
	R: ["L.O.S.E.R.", "Llanboarwart Outcast & Sub-standard Educational Reject", "wizard_loser"],
	T: ["Professor", "Professor of Magical Arts", "wizard_professor"],
};
const HOUSE_CLASS = {
	rubywyrm: "ruby",
	mintysnek: "mint",
	slatepie: "slate",
	mustardweasel: "mustard",
};

let assetVersion = "0";
function setAssetVersion(v) {
	assetVersion = v;
}

// ---------------------------------------------------------------- helpers

function niceDate(iso) {
	const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || "");
	if (!m) return "";
	return `${parseInt(m[3], 10)} ${MONTH_NAMES[parseInt(m[2], 10) - 1]} ${m[1]}`;
}

function titleCase(text) {
	return String(text).replace(
		/(^|[\s_-])([a-z])/g,
		(all, gap, ch) => (gap === "_" ? " " : gap) + ch.toUpperCase(),
	);
}

function plural(n, one, many) {
	return `${n} ${n === 1 ? one : many || one + "s"}`;
}

function profileUrl(ckey) {
	return `/profile/${encodeURIComponent(ckey)}`;
}

function medalImg(id, alt, cls) {
	return `<img class="${cls || "pix"}" src="/profile/images/medals/${e(id)}.png" alt="${e(alt || "")}" width="64" height="64">`;
}

const RIBBON_SVG =
	'<svg class="ribbon-art" viewBox="0 0 32 32" aria-hidden="true"><path d="M10 2h12v11l-6 4-6-4z" fill="#8c2f1b"/><path d="M14 2h4v13l-2 1.4-2-1.4z" fill="#e9dcb8"/><circle cx="16" cy="22" r="7" fill="#c9a227" stroke="#7a5d10" stroke-width="1.5"/><path d="M16 17.5l1.4 2.9 3.1.4-2.3 2.2.6 3.1-2.8-1.5-2.8 1.5.6-3.1-2.3-2.2 3.1-.4z" fill="#7a5d10"/></svg>';

function shield(letter) {
	return `<svg class="shield" viewBox="0 0 120 132" role="img" aria-label="${e(letter)}"><path d="M8 8h104v62c0 30-24 46-52 56C32 116 8 100 8 70z" fill="#33442a" stroke="#c9a227" stroke-width="4"/><path d="M18 18h84v52c0 23-19 36-42 45-23-9-42-22-42-45z" fill="none" stroke="#c9a227" stroke-opacity=".45" stroke-width="1.5"/><text x="60" y="78" text-anchor="middle" font-size="58" font-weight="700" fill="#f1e4c3" font-family="Alegreya, Georgia, serif">${e(letter)}</text></svg>`;
}

function initial(ckey) {
	const m = /[a-z0-9]/i.exec(ckey);
	return m ? m[0].toUpperCase() : "?";
}

function page({ title, head, body, bodyClass }) {
	return `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>${e(title)}</title>
${head || ""}
<link rel="preload" href="/profile/assets/fonts/alegreya-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="/profile/assets/site.css?v=${assetVersion}">
<script src="/profile/assets/site.js?v=${assetVersion}" defer></script>
</head>
<body class="${bodyClass || ""}">
<header class="masthead">
<div class="masthead-in">
<a class="brand" href="/profile"><span class="brand-mark">Civ13</span><span class="brand-sub">Player Records</span></a>
<form class="quickfind" action="/profile" method="get" role="search">
<input type="search" name="q" placeholder="Find a player" aria-label="Find a player" maxlength="64" autocomplete="off" spellcheck="false">
<button type="submit">Search</button>
</form>
</div>
</header>
${body}
<footer class="colophon"><a href="/profile">All players</a><span>Civ13 - a game of history, built by its players</span></footer>
</body>
</html>`;
}

function sheet(id, title, note, inner, extraClass) {
	return `<section class="sheet${extraClass ? " " + extraClass : ""}" id="${id}">
<header class="sheet-head"><h2>${e(title)}</h2>${note ? `<span class="sheet-note">${note}</span>` : ""}</header>
${inner}
</section>`;
}

function meter(pct, cls) {
	const width = Math.max(0, Math.min(100, pct));
	return `<span class="meter${cls ? " " + cls : ""}"><span style="width:${width.toFixed(1)}%"></span></span>`;
}

function skillBars(skills) {
	if (!skills.length) return "";
	const top = Math.max(200, ...skills.map((s) => s.level));
	const rows = skills
		.map((s) => {
			const pct = Math.max(2, Math.min(100, (s.level / top) * 100));
			const tone = s.level > 100.5 ? " up" : s.level < 99.5 ? " down" : "";
			return `<li><span class="skill-name">${e(titleCase(s.name))}</span><span class="skill-bar${tone}"><span style="width:${pct.toFixed(1)}%"></span><i style="left:${((100 / top) * 100).toFixed(1)}%"></i></span><span class="skill-num">${Math.round(s.level)}</span></li>`;
		})
		.join("");
	return `<ul class="skills">${rows}</ul>`;
}

// ------------------------------------------------------------- stickers

function albumSection(model, { showMissing, linkFrom }) {
	const { stickers, owned } = model;
	const total = stickers.length;
	const have = stickers.filter((s) => owned && owned.has(s.id));
	if (!total) {
		return sheet("stickers", "Sticker Album", "", `<p class="empty">The sticker list is not available right now.</p>`);
	}
	if (!have.length && !showMissing) {
		return sheet(
			"stickers",
			"Sticker Album",
			`0 of ${total}`,
			`<p class="empty">No stickers yet. Sticker packs are found in the game, and each one opened is added here.</p>`,
		);
	}
	const pct = Math.round((have.length / total) * 100);
	const rarities = ["common", "uncommon", "rare", "legendary"]
		.map((key) => {
			const all = stickers.filter((s) => s.rarity.key === key);
			if (!all.length) return "";
			const got = all.filter((s) => owned && owned.has(s.id)).length;
			return `<li class="r-${key}"><span class="rarity-name">${all[0].rarity.label}</span>${meter((got / all.length) * 100)}<span class="rarity-num">${got}/${all.length}</span></li>`;
		})
		.join("");

	const byCat = new Map();
	for (const s of stickers) {
		if (!byCat.has(s.category)) byCat.set(s.category, []);
		byCat.get(s.category).push(s);
	}
	const cats = [...byCat.keys()].sort((a, b) => {
		const ia = CATEGORY_ORDER.indexOf(a);
		const ib = CATEGORY_ORDER.indexOf(b);
		return (ia < 0 ? 99 : ia) - (ib < 0 ? 99 : ib) || a.localeCompare(b);
	});
	const from = linkFrom ? `?from=${encodeURIComponent(linkFrom)}` : "";
	let groups = "";
	for (const cat of cats) {
		const items = byCat
			.get(cat)
			.slice()
			.sort((a, b) => a.rarity.rank - b.rarity.rank || a.number - b.number);
		const got = items.filter((s) => owned && owned.has(s.id)).length;
		const tiles = items
			.map((s) => {
				if (owned && owned.has(s.id)) {
					return `<a class="sticker r-${s.rarity.key}" href="/card/${encodeURIComponent(s.id)}${from}" title="${e(s.desc)}"><img src="/profile/images/${encodeURIComponent(s.id)}.jpg" alt="" width="128" height="128" loading="lazy"><span class="s-name">${e(s.name)}</span><span class="s-meta">${e(s.rarity.label)}${s.age ? " · " + e(s.age) : ""}</span></a>`;
				}
				return `<div class="sticker missing"><span class="s-blank" aria-hidden="true">?</span><span class="s-name">${e(s.name)}</span><span class="s-meta">Not found yet</span></div>`;
			})
			.join("");
		groups += `<div class="album-group${got ? "" : " none"}"><h3>${e(cat)} <span>${got} of ${items.length}</span></h3><div class="stickers">${tiles}</div></div>`;
	}

	return sheet(
		"stickers",
		"Sticker Album",
		`${have.length} of ${total}`,
		`<div class="album${showMissing ? " show-missing" : ""}">
<div class="album-top">
<div class="album-progress"><div class="album-pct">${pct}%</div><div class="album-bar">${meter(pct, "big")}<span>${have.length} of ${total} stickers collected</span></div></div>
<ul class="rarities">${rarities}</ul>
</div>
<label class="switch"><input type="checkbox" class="js-missing"${showMissing ? " checked" : ""}> Show the stickers still to find</label>
${groups}
</div>`,
	);
}

// ------------------------------------------------------------ characters

function portrait(c, size) {
	const facings = FACINGS.filter((f) => c.portraits[f]);
	if (!facings.length) {
		return `<div class="portrait empty" style="--size:${size}px"><svg viewBox="0 0 32 32" aria-hidden="true"><circle cx="16" cy="11" r="5" fill="#5d7050"/><path d="M7 30c0-8 4-12 9-12s9 4 9 12z" fill="#5d7050"/></svg></div>`;
	}
	const imgs = facings
		.map(
			(f, i) =>
				`<img src="data:image/png;base64,${c.portraits[f]}" data-facing="${f}" alt="${i === 0 ? e(c.name) : ""}" width="32" height="32"${i === 0 ? "" : " hidden"}>`,
		)
		.join("");
	if (facings.length < 2) {
		return `<div class="portrait" style="--size:${size}px">${imgs}</div>`;
	}
	return `<button type="button" class="portrait js-turn" style="--size:${size}px" title="Click to turn" aria-label="Turn ${e(c.name)} around">${imgs}<span class="turn-hint" aria-hidden="true">&#8635;</span></button>`;
}

function accoladeList(list) {
	return `<ul class="accolades">${list
		.map(
			(a) =>
				`<li><span class="acc-star" aria-hidden="true">&#9733;</span><span class="acc-body"><b>${e(a.name)}</b>${a.description ? `<span>${e(a.description)}</span>` : ""}</span>${a.earned ? `<time datetime="${a.earned}">${niceDate(a.earned)}</time>` : ""}</li>`,
		)
		.join("")}</ul>`;
}

function characterCard(c) {
	const facts = [];
	if (c.age !== null) facts.push(["Age", String(c.age)]);
	if (c.land) facts.push(["Land", c.land]);
	if (c.faction) facts.push(["Faction", c.faction]);
	if (c.sign) facts.push(["Born under", titleCase(c.sign)]);
	const factsHtml = facts.length
		? `<dl class="facts">${facts.map(([k, v]) => `<div><dt>${k}</dt><dd>${e(v)}</dd></div>`).join("")}</dl>`
		: "";
	const kit = c.equipment.length
		? `<div class="char-block"><h4>Carrying</h4><ul class="kit">${c.equipment
				.map((it) => `<li>${it.slot ? `<span>${e(titleCase(it.slot))}</span>` : ""}${e(it.name)}</li>`)
				.join("")}</ul></div>`
		: "";
	const skills = c.skills.length
		? `<div class="char-block"><h4>Skills</h4>${skillBars(c.skills)}</div>`
		: "";
	const accolades = c.accolades.length
		? `<div class="char-block wide"><h4>Accolades earned as ${e(c.name)}</h4>${accoladeList(c.accolades)}</div>`
		: "";
	return `<article class="character">
<div class="char-side">
${portrait(c, 160)}
${c.saved ? `<p class="char-saved">Last played ${niceDate(c.saved)}</p>` : ""}
</div>
<div class="char-main">
<h3>${e(c.name)}</h3>
${factsHtml}
${c.flavor ? `<blockquote class="flavor">${e(c.flavor)}</blockquote>` : ""}
${c.signText ? `<p class="sign-text">${e(c.signText)}</p>` : ""}
<div class="char-blocks">${skills}${kit}${accolades}</div>
</div>
</article>`;
}

// --------------------------------------------------------------- profile

function awardsSection(awards) {
	if (!awards.length) {
		return sheet(
			"awards",
			"Battle Awards",
			"",
			`<p class="empty">No battle awards yet. They are earned in battle rounds, for deeds such as long service, wounds taken and enemies beaten.</p>`,
		);
	}
	const groups = new Map();
	for (const a of awards) {
		if (!groups.has(a.award)) groups.set(a.award, { count: 0, factions: new Set(), last: "" });
		const g = groups.get(a.award);
		g.count++;
		if (a.faction) g.factions.add(a.faction);
		if (a.date > g.last) g.last = a.date;
	}
	const ribbons = [...groups.entries()]
		.sort((a, b) => b[1].count - a[1].count || a[0].localeCompare(b[0]))
		.map(([name, g]) => {
			const art = AWARD_ART[name];
			return `<li>${art ? medalImg(art, "", "pix") : RIBBON_SVG}<span class="rib-name">${e(titleCase(name))}</span><span class="rib-count">${g.count > 1 ? `Earned ${g.count} times` : g.last ? niceDate(g.last) : "Earned once"}</span></li>`;
		})
		.join("");

	const options = (values, label) =>
		`<label><span>${label}</span><select data-filter="${label.toLowerCase()}"><option value="">All</option>${[...values]
			.sort((a, b) => a.localeCompare(b))
			.map((v) => `<option value="${e(v)}">${e(v)}</option>`)
			.join("")}</select></label>`;
	const awardNames = new Set(awards.map((a) => titleCase(a.award)));
	const factions = new Set(awards.map((a) => a.faction).filter(Boolean));
	const maps = new Set(awards.map((a) => a.map).filter(Boolean));
	const filters =
		awards.length > 4
			? `<form class="filters js-filters" hidden>${options(awardNames, "Award")}${options(factions, "Faction")}${options(maps, "Map")}<span class="filter-count" aria-live="polite"></span></form>`
			: "";

	const rows = awards
		.map(
			(a) =>
				`<tr data-award="${e(titleCase(a.award))}" data-faction="${e(a.faction)}" data-map="${e(a.map)}"><td class="c-side" data-th="Date">${a.date ? `<time datetime="${a.date}">${niceDate(a.date)}</time>` : "-"}</td><td class="c-main" data-th="Award"><b>${e(titleCase(a.award))}</b>${a.mode === "br" ? ' <span class="tag">Battle Royale</span>' : ""}</td><td data-th="As">${e(a.character) || "-"}</td><td data-th="Faction">${a.faction ? `<span class="tag">${e(a.faction)}</span>` : "-"}</td><td data-th="Map">${e(a.map) || "-"}</td></tr>`,
		)
		.join("");

	return sheet(
		"awards",
		"Battle Awards",
		String(awards.length),
		`<ul class="ribbons">${ribbons}</ul>
${filters}
<div class="table-wrap"><table class="records js-awards">
<thead><tr><th>Date</th><th>Award</th><th>As</th><th>Faction</th><th>Map</th></tr></thead>
<tbody>${rows}</tbody>
</table></div>
<p class="empty js-none" hidden>No awards match those choices.</p>`,
	);
}

function academySection(house, wizard, isPlayer) {
	if (!house && !wizard) return "";
	let crest = "";
	if (house) {
		const level = ACADEMY_LEVELS[house.level];
		const cls = HOUSE_CLASS[house.house.toLowerCase()] || "plain";
		crest = `<div class="house house-${cls}">
<div class="house-banner"><span class="house-over">House</span><span class="house-name">${e(house.house) || "Unsorted"}</span></div>
<div class="house-rank">${level ? medalImg(level[2], "", "pix") : ""}<div><b>${level ? e(level[0]) : `Level ${e(house.level)}`}</b>${level ? `<span>${e(level[1])}</span>` : ""}${/^\d+$/.test(house.level) ? `<span class="house-level">Level ${e(house.level)} of 5</span>` : ""}</div></div>
</div>`;
	}
	let duels = "";
	if (wizard) {
		const kills = wizard.kills.length
			? `<h4>Defeated</h4><ul class="foes">${wizard.kills
					.map(
						(k) =>
							`<li>${isPlayer(k.enemy.toLowerCase()) ? `<a href="${profileUrl(k.enemy.toLowerCase())}">${e(k.enemy)}</a>` : e(titleCase(k.enemy))} <b>&times;${k.count}</b></li>`,
					)
					.join("")}</ul>`
			: "";
		const total = wizard.kills.reduce((n, k) => n + k.count, 0);
		duels = `<div class="duels">
<dl class="tally"><div><dt>Tournament wins</dt><dd>${wizard.wins}</dd></div><div><dt>Losses</dt><dd>${wizard.losses}</dd></div><div><dt>Foes defeated</dt><dd>${total}</dd></div></dl>
${kills}
</div>`;
	}
	return sheet(
		"academy",
		"Llanboarwart Academy",
		"of Magical Education",
		`<div class="academy">${crest}${duels}</div>`,
	);
}

function arenaSection(gladiators) {
	if (!gladiators.length) return "";
	const wins = gladiators.reduce((n, g) => n + g.victories, 0);
	const matches = gladiators.reduce((n, g) => n + g.matches, 0);
	const alive = gladiators.filter((g) => !g.dead).length;
	const rows = gladiators
		.map((g) => {
			const notable = g.stats
				.filter((s) => Math.abs(s.level - 100) >= 3)
				.sort((a, b) => Math.abs(b.level - 100) - Math.abs(a.level - 100))
				.slice(0, 4)
				.map(
					(s) =>
						`<span class="stat ${s.level > 100 ? "up" : "down"}">${e(s.name)} ${Math.round(s.level)}</span>`,
				)
				.join("");
			return `<tr class="${g.dead ? "fallen" : ""}"><td class="c-main" data-th="Gladiator"><b>${e(g.name)}</b></td><td class="c-side" data-th="Fate">${g.dead ? '<span class="tag dead">Fallen</span>' : '<span class="tag alive">Alive</span>'}</td><td data-th="Record">${g.victories} of ${g.matches} won</td><td class="c-wide" data-th="Known for">${notable || "-"}</td></tr>`;
		})
		.join("");
	return sheet(
		"arena",
		"The Arena",
		plural(gladiators.length, "gladiator"),
		`<dl class="tally"><div><dt>Victories</dt><dd>${wins}</dd></div><div><dt>Matches</dt><dd>${matches}</dd></div><div><dt>Still standing</dt><dd>${alive}</dd></div></dl>
<div class="table-wrap"><table class="records">
<thead><tr><th>Gladiator</th><th>Fate</th><th>Record</th><th>Known for</th></tr></thead>
<tbody>${rows}</tbody>
</table></div>`,
	);
}

function medalsSection(medals) {
	if (!medals.length) {
		return sheet(
			"medals",
			"Medals",
			"",
			`<p class="empty">No medals yet. Medals mark long service and help given to the community.</p>`,
		);
	}
	return sheet(
		"medals",
		"Medals",
		String(medals.length),
		`<ul class="case">${medals
			.map(
				(m) =>
					`<li>${medalImg(m.art, "", "pix")}<b>${e(m.name)}</b><span>${e(m.desc)}</span></li>`,
			)
			.join("")}</ul>`,
	);
}

function renderProfile(model) {
	const { ckey, bot } = model;
	const characters = bot ? bot.characters : [];
	const stickerCount = model.stickers.filter((s) => model.owned && model.owned.has(s.id)).length;
	const arenaWins = model.gladiators.reduce((n, g) => n + g.victories, 0);

	const sections = [];
	if (characters.length) {
		sections.push([
			"characters",
			"Characters",
			sheet(
				"characters",
				"Characters",
				String(characters.length),
				characters.map(characterCard).join(""),
			),
		]);
	}
	if (bot && (bot.accolades.length || bot.karma)) {
		const karma = bot.karma
			? `<div class="standing"><span class="standing-num">${bot.karma.score > 0 ? "+" : ""}${bot.karma.score}</span><span class="standing-text"><b>Standing</b>How other players remember them, from ${plural(bot.karma.ratings, "rating")}.</span></div>`
			: "";
		sections.push([
			"accolades",
			"Accolades",
			sheet(
				"accolades",
				"Accolades",
				bot.accolades.length ? String(bot.accolades.length) : "",
				`${karma}${bot.accolades.length ? accoladeList(bot.accolades) : ""}`,
			),
		]);
	}
	sections.push(["medals", "Medals", medalsSection(model.medals)]);
	sections.push(["awards", "Awards", awardsSection(model.awards)]);
	sections.push([
		"stickers",
		"Stickers",
		albumSection(model, { showMissing: false, linkFrom: ckey }),
	]);
	const academy = academySection(model.house, model.wizard, model.isPlayer);
	if (academy) sections.push(["academy", "Academy", academy]);
	const arena = arenaSection(model.gladiators);
	if (arena) sections.push(["arena", "Arena", arena]);

	const stamps = [];
	if (model.whitelisted) stamps.push('<span class="stamp green">Whitelisted</span>');
	if (model.whitelisted) stamps.push('<span class="stamp blue">Discord linked</span>');
	if (model.role) stamps.push(`<span class="stamp red">${e(model.role)}</span>`);

	const facts = [];
	if (model.tdmName) facts.push(["Fights as", e(model.tdmName)]);
	if (model.firstSeen) {
		facts.push([
			"First seen",
			`<time datetime="${model.firstSeen}">${niceDate(model.firstSeen)}</time>`,
		]);
		if (model.years >= 1) facts.push(["Service", plural(model.years, "year")]);
	}

	const tiles = [];
	if (characters.length) tiles.push(["#characters", characters.length, characters.length === 1 ? "Character" : "Characters"]);
	if (bot && bot.accolades.length) tiles.push(["#accolades", bot.accolades.length, bot.accolades.length === 1 ? "Accolade" : "Accolades"]);
	tiles.push(["#medals", model.medals.length, model.medals.length === 1 ? "Medal" : "Medals"]);
	tiles.push(["#awards", model.awards.length, model.awards.length === 1 ? "Battle award" : "Battle awards"]);
	tiles.push([
		"#stickers",
		`${stickerCount}<small>/${model.stickers.length}</small>`,
		"Stickers",
	]);
	if (model.gladiators.length) tiles.push(["#arena", arenaWins, arenaWins === 1 ? "Arena win" : "Arena wins"]);

	const lead = characters.find((c) => c.portraits.south);
	const avatar = lead
		? `<div class="avatar"><img src="data:image/png;base64,${lead.portraits.south}" alt="" width="32" height="32"></div>`
		: `<div class="avatar plain">${shield(initial(ckey))}</div>`;

	const body = `<main class="wrap">
<section class="dossier">
${avatar}
<div class="dossier-main">
<p class="overline">Service record</p>
<h1>${e(ckey)}</h1>
${facts.length ? `<dl class="facts">${facts.map(([k, v]) => `<div><dt>${k}</dt><dd>${v}</dd></div>`).join("")}</dl>` : ""}
${stamps.length ? `<div class="stamps">${stamps.join("")}</div>` : ""}
</div>
<button type="button" class="share js-share" data-done="Link copied" hidden>Copy link</button>
<ul class="tiles">${tiles.map(([href, n, label]) => `<li><a href="${href}"><b>${n}</b><span>${label}</span></a></li>`).join("")}</ul>
</section>
<nav class="tabs js-tabs" aria-label="Sections">${sections.map(([id, label]) => `<a href="#${id}">${label}</a>`).join("")}</nav>
${sections.map((s) => s[2]).join("\n")}
</main>`;

	return page({
		title: `${ckey} - Civ13 player record`,
		head: previewHead("profile", ckey, model.summary),
		body,
		bodyClass: "page-profile",
	});
}

function renderCollection(model) {
	const { ckey } = model;
	const body = `<main class="wrap">
<section class="dossier slim">
<div class="dossier-main">
<p class="overline">Sticker album</p>
<h1>${e(ckey)}</h1>
</div>
<a class="share" href="${profileUrl(ckey)}">Full record</a>
</section>
${albumSection(model, { showMissing: true, linkFrom: ckey })}
</main>`;
	return page({
		title: `${ckey} - Civ13 sticker album`,
		head: previewHead("collection", ckey, model.summary),
		body,
		bodyClass: "page-collection",
	});
}

function renderCard({ card, total, owners, from }) {
	const back = from
		? `<a class="share" href="${profileUrl(from)}#stickers">Back to ${e(from)}'s album</a>`
		: `<a class="share" href="/profile">Find a player</a>`;
	const body = `<main class="wrap card-page">
<article class="bigcard r-${card.rarity.key}">
<div class="bigcard-in">
<header><span class="bigcard-no">No. ${card.number}</span><span class="bigcard-rarity">${e(card.rarity.label)}</span></header>
<img src="/profile/images/${encodeURIComponent(card.id)}.jpg" alt="${e(card.name)}" width="128" height="128">
<h1>${e(card.name)}</h1>
<p class="bigcard-tags"><span>${e(card.category)}</span>${card.age ? `<span>${e(card.age)}</span>` : ""}</p>
${card.desc ? `<p class="bigcard-desc">${e(card.desc)}</p>` : ""}
<footer>${owners > 0 ? `In ${plural(owners, "album")}` : "In no album yet"} · ${card.number} of ${total}</footer>
</div>
</article>
<p class="card-back">${back}</p>
</main>`;
	return page({
		title: `${card.name} - Civ13 sticker`,
		head: previewHead("card", card),
		body,
		bodyClass: "page-card",
	});
}

function kitSvg(kit) {
	const c = (key, fallback) => kit[key] || fallback;
	const shirt = c("shirt_color", "#cccccc");
	const sleeves = c("shirt_sleeves_color", shirt);
	const sides = kit.shirt_sides_color;
	const v = kit.shirt_vstripes_color;
	const h = kit.shirt_hstripes_color;
	const shorts = c("shorts_color", "#333333");
	const shortSides = kit.shorts_sides_color;
	return `<svg class="kit-art" viewBox="0 0 40 46" aria-hidden="true">
<path d="M4 8l8-5h16l8 5-4 8-4-2v-4H12v4l-4 2z" fill="${sleeves}"/>
<path d="M12 3h16v25H12z" fill="${shirt}"/>
${v ? `<path d="M15 3h2.5v25H15zM22.5 3H25v25h-2.5z" fill="${v}"/>` : ""}
${h ? `<path d="M12 10h16v3H12zM12 18h16v3H12z" fill="${h}"/>` : ""}
${sides ? `<path d="M12 12h2v16h-2zM26 12h2v16h-2z" fill="${sides}"/>` : ""}
<path d="M16 3a4 2.5 0 008 0z" fill="#00000033"/>
<path d="M12 30h16l1 13h-7l-2-7-2 7h-7z" fill="${shorts}"/>
${shortSides ? `<path d="M12 30h2l-1 13h-2zM26 30h2l1 13h-2z" fill="${shortSides}"/>` : ""}
<path d="M4 8l8-5h16l8 5-4 8-4-2v14H12V14l-4 2zM12 30h16l1 13h-7l-2-7-2 7h-7z" fill="none" stroke="#2a1c0e" stroke-opacity=".55" stroke-width=".8"/>
</svg>`;
}

function board(title, rows, unit) {
	if (!rows.length) return "";
	return `<div class="board"><h3>${title}</h3><ol>${rows
		.map(
			(r) =>
				`<li><a href="${profileUrl(r.ckey)}">${e(r.ckey)}</a><span>${r.value} ${unit(r.value)}</span></li>`,
		)
		.join("")}</ol></div>`;
}

function renderDirectory(model) {
	const { players, query, shown, stickerTotal, teams, game } = model;
	const top = (key) =>
		players
			.filter((p) => p[key] > 0)
			.sort((a, b) => b[key] - a[key] || a.ckey.localeCompare(b.ckey))
			.slice(0, 5)
			.map((p) => ({ ckey: p.ckey, value: p[key] }));
	const boards = [
		board("Sticker collectors", top("stickers"), () => `of ${stickerTotal}`),
		board("Most decorated", top("awards"), (n) => (n === 1 ? "award" : "awards")),
		board("Arena champions", top("victories"), (n) => (n === 1 ? "win" : "wins")),
	].join("");

	const rows = shown
		.map((p) => {
			const bits = [];
			if (p.awards) bits.push(plural(p.awards, "award"));
			if (p.stickers) bits.push(plural(p.stickers, "sticker"));
			if (p.victories) bits.push(plural(p.victories, "arena win"));
			if (p.house) bits.push(e(p.house));
			return `<li data-name="${e(p.ckey)}"><a href="${profileUrl(p.ckey)}"><b>${e(p.ckey)}</b><span>${bits.join(" · ")}</span></a></li>`;
		})
		.join("");

	let listNote = "";
	if (query && !shown.length) {
		listNote = `<p class="empty">No player called "${e(query)}" has a record here. Names are BYOND account names, without spaces.</p>`;
	} else if (!players.length) {
		listNote = `<p class="empty">No player records to show yet.</p>`;
	}

	const clubs = teams.length
		? sheet(
				"clubs",
				"Football Clubs",
				String(teams.length),
				`<ul class="clubs">${teams
					.map(
						(t) =>
							`<li><div class="club-kits">${t.kits.map(kitSvg).join("")}</div><b>${e(t.name)}</b></li>`,
					)
					.join("")}</ul>`,
			)
		: "";

	const now =
		game && game.map
			? `<p class="now-playing"><span class="dot" aria-hidden="true"></span>Now playing: <b>${e(game.map)}</b>${/^\d+$/.test(game.players || "") ? ` - ${plural(parseInt(game.players, 10), "player")} online` : ""}</p>`
			: "";

	const body = `<main class="wrap">
<section class="hero">
<p class="overline">Civ13</p>
<h1>Player Records</h1>
<p class="hero-sub">Characters, medals, battle awards and sticker albums of the people who play Civ13.</p>
<form class="finder" action="/profile" method="get" role="search">
<input type="search" name="q" value="${e(query)}" placeholder="Player name" aria-label="Player name" maxlength="64" autocomplete="off" spellcheck="false" class="js-find"${query ? "" : " autofocus"}>
<button type="submit">Open record</button>
</form>
${now}
</section>
${boards ? `<section class="boards">${boards}</section>` : ""}
${sheet(
	"players",
	query ? `Players matching "${query}"` : "All Players",
	`<span class="js-find-count">${shown.length}</span>`,
	`${listNote}<ul class="roster js-roster">${rows}</ul><p class="empty js-find-none" hidden>No player on this list matches. Press Enter to look the name up anyway.</p>${query ? `<p class="roster-all"><a href="/profile">Show all players</a></p>` : ""}`,
)}
${clubs}
</main>`;
	return page({
		title: "Civ13 Player Records",
		head: previewHead("directory"),
		body,
		bodyClass: "page-directory",
	});
}

function renderNotFound({ title, message }) {
	const body = `<main class="wrap">
<section class="hero">
<p class="overline">Civ13 Player Records</p>
<h1>${e(title)}</h1>
<p class="hero-sub">${e(message)}</p>
<form class="finder" action="/profile" method="get" role="search">
<input type="search" name="q" placeholder="Player name" aria-label="Player name" maxlength="64" autocomplete="off" spellcheck="false" autofocus>
<button type="submit">Open record</button>
</form>
<p class="roster-all"><a href="/profile">Browse all players</a></p>
</section>
</main>`;
	return page({
		title: `${title} - Civ13`,
		head: '<meta name="robots" content="noindex">',
		body,
		bodyClass: "page-missing",
	});
}

module.exports = {
	renderProfile,
	renderCollection,
	renderCard,
	renderDirectory,
	renderNotFound,
	setAssetVersion,
	plural,
};
