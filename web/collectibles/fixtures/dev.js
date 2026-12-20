// Runs the site against the fixtures in this folder: fake stat files, a short
// sticker list and a mock bot. Nothing outside this folder is read.
//   npm run dev:fixtures      then open http://127.0.0.1:13132/profile
const path = require("path");
const { createMockBot } = require("./mock-bot");

const PORT = parseInt(process.env.PORT, 10) || 13132;
const BOT_PORT = parseInt(process.env.MOCK_BOT_PORT, 10) || 16261;

Object.assign(process.env, {
	TDM_SQL_DIR: path.join(__dirname, "SQL"),
	STICKERS_DM: path.join(__dirname, "stickers.dm"),
	PLAYERLOGS: path.join(__dirname, "SQL", "playerlogs.txt"),
	WHITELISTS: path.join(__dirname, "SQL", "whitelist.txt"),
	MEDALS_JSON: path.join(__dirname, "medals.json"),
	PROFILE_BOT_URL: `http://127.0.0.1:${BOT_PORT}`,
});

createMockBot().listen(BOT_PORT, "127.0.0.1", () => {
	const { app } = require("../app");
	app.listen(PORT, "127.0.0.1", () => {
		console.log(`Fixture site: http://127.0.0.1:${PORT}/profile`);
		console.log("Players: playerone (full), playertwo, playerthree, playerfour, newrecruit (empty)");
	});
});
