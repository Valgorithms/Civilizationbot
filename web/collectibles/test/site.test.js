// Runs the site against fixtures/ and checks every route and the privacy rules.
const test = require("node:test");
const assert = require("node:assert");
const path = require("path");

const fixtures = path.join(__dirname, "..", "fixtures");
const { createMockBot } = require(path.join(fixtures, "mock-bot"));

let base;
let site;
let mock;

test.before(async () => {
	mock = createMockBot();
	await new Promise((r) => mock.listen(0, "127.0.0.1", r));
	Object.assign(process.env, {
		TDM_SQL_DIR: path.join(fixtures, "SQL"),
		STICKERS_DM: path.join(fixtures, "stickers.dm"),
		PLAYERLOGS: path.join(fixtures, "SQL", "playerlogs.txt"),
		WHITELISTS: path.join(fixtures, "SQL", "whitelist.txt"),
		MEDALS_JSON: path.join(fixtures, "medals.json"),
		// The second address has nothing listening: a dead bot must not matter.
		PROFILE_BOT_URL: `http://127.0.0.1:${mock.address().port},http://127.0.0.1:9`,
		PROFILE_BOT_TIMEOUT_MS: "500",
	});
	const { app } = require("../app");
	site = await new Promise((r) => {
		const s = app.listen(0, "127.0.0.1", () => r(s));
	});
	base = `http://127.0.0.1:${site.address().port}`;
});

test.after(() => {
	site.close();
	mock.close();
});

async function get(url) {
	const res = await fetch(base + url, { redirect: "manual" });
	return { status: res.status, body: await res.text(), headers: res.headers };
}

test("every route answers", async () => {
	for (const url of [
		"/",
		"/profile",
		"/profile/playerone",
		"/profile/PlayerOne",
		"/profile/playertwo",
		"/profile/playerthree",
		"/profile/newrecruit",
		"/collection/playerone",
		"/collection/newrecruit",
		"/card/great_wall",
		"/card/1",
		"/profile?q=play",
		"/profile?q=zzzz",
		"/profile/assets/site.css",
		"/profile/assets/site.js",
		"/profile/images/spear.jpg",
	]) {
		assert.strictEqual((await get(url)).status, 200, url);
	}
});

test("unknown names get a friendly 404", async () => {
	for (const url of ["/profile/nobodyhere", "/card/nope", "/card/9999", "/nope"]) {
		const res = await get(url);
		assert.strictEqual(res.status, 404, url);
		assert.match(res.body, /Open record/);
	}
});

test("an exact search opens the record", async () => {
	const res = await get("/profile?q=Player%20One");
	assert.strictEqual(res.status, 302);
	assert.strictEqual(res.headers.get("location"), "/profile/playerone");
});

test("the full record shows every section", async () => {
	const { body } = await get("/profile/playerone");
	for (const id of ["characters", "accolades", "medals", "awards", "stickers", "academy", "arena"]) {
		assert.ok(body.includes(`id="${id}"`), id);
	}
	for (const text of [
		"Jon Doe",
		"Ivo Marsh",
		"Nomads (Gaia)",
		"steel katana",
		"Old Guard",
		"5 Year Service",
		"Mapmaker",
		"Iron Cross 1st Class",
		"Battle Royale",
		"21 of 28",
		"Mustardweasel",
		"Jon the Unbroken",
		"Faction Organizer",
		"Whitelisted",
		"9 Mar 2019",
		"data:image/png;base64,iVBORw0KGgo",
	]) {
		assert.ok(body.includes(text), text);
	}
	assert.strictEqual((body.match(/data-facing="/g) || []).length, 8);
});

test("a new player gets plain empty states and no character section", async () => {
	const { body } = await get("/profile/newrecruit");
	assert.ok(!body.includes('id="characters"'));
	assert.ok(!body.includes('id="academy"'));
	assert.match(body, /No medals yet/);
	assert.match(body, /No battle awards yet/);
	assert.match(body, /No stickers yet/);
});

test("private data never reaches a page", async () => {
	const pages = [];
	for (const url of [
		"/profile",
		"/profile/playerone",
		"/profile/playertwo",
		"/profile/playerthree",
		"/profile/playerfour",
		"/profile/newrecruit",
		"/collection/playerone",
		"/card/great_wall?from=playerone",
	]) {
		pages.push((await get(url)).body);
	}
	const all = pages.join("\n");
	for (const secret of [
		"192.0.2.", // fixture IPs
		"40000000", // fixture CIDs
		"90000000000000000", // fixture Discord ids
		"secretgiver", // karma givers
		"Somebody Else", // item examine text
	]) {
		assert.ok(!all.includes(secret), `leaked: ${secret}`);
	}
	assert.ok(!/persisten/i.test(all), "the word must not appear in page text");
	assert.ok(!all.includes("\u2014"), "no em dashes");
});

test("player text is escaped", async () => {
	const { body, headers } = await get("/profile/playertwo");
	assert.ok(!body.includes("<script>alert"));
	assert.ok(!body.includes("<img src=x"));
	assert.ok(!body.includes("<b>Roe</b>"));
	assert.ok(body.includes("Jane &lt;b&gt;Roe&lt;/b&gt;"));
	assert.ok(body.includes("&lt;script&gt;alert(&#39;flavour&#39;)"));
	assert.match(headers.get("content-security-policy"), /script-src 'self'/);

	const search = await get("/profile?q=%3Cscript%3Ealert(1)%3C%2Fscript%3E");
	assert.ok(!search.body.includes("<script>alert(1)"));
	const missing = await get("/profile/%3Cimg%20src%3Dx%3E");
	assert.strictEqual(missing.status, 404);
	assert.ok(!missing.body.includes("<img src=x>"));
});

test("the bot being away only hides the characters", async () => {
	const { createBotClient, sanitize } = require("../lib/bot");
	const dead = createBotClient({ urls: ["http://127.0.0.1:9"], timeoutMs: 300 });
	assert.strictEqual(await dead.profile("playerone"), null);
	assert.strictEqual(sanitize({ characters: [{ name: "" }] }), null);
	const kept = sanitize({
		characters: [{ name: "A", portraits: { south: "not a png", north: "<svg>" } }],
		karma: { score: 3, ratings: 2, givers: ["x"] },
	});
	assert.deepStrictEqual(kept.characters[0].portraits, {});
	assert.deepStrictEqual(kept.karma, { score: 3, ratings: 2 });
});

test("stat files are re-read only when they change", () => {
	const fs = require("fs");
	const os = require("os");
	const { createStore } = require("../lib/data");
	const dir = fs.mkdtempSync(path.join(os.tmpdir(), "civ13-site-"));
	const file = path.join(dir, "collectibles.txt");
	fs.writeFileSync(file, "playerone;spear\n");
	const store = createStore({
		sqlDir: dir,
		stickersDm: path.join(fixtures, "stickers.dm"),
		playerLogs: [],
		whitelistFiles: [],
		medalsJson: path.join(dir, "none.json"),
		recheckMs: 0,
	});
	const first = store.collections();
	assert.strictEqual(store.collections(), first, "same object while unchanged");
	fs.writeFileSync(file, "playerone;spear;sword\n");
	fs.utimesSync(file, new Date(), new Date(Date.now() + 5000));
	assert.strictEqual(store.collections().get("playerone").size, 2);
	fs.rmSync(dir, { recursive: true });
});
