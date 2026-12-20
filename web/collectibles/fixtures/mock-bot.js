// A stand-in for the bot's profile endpoint (docs/profile-api.md), for local
// runs and tests. It serves bot/profiles.json and draws placeholder portraits
// from each character's "_look" colours.
const http = require("http");
const zlib = require("zlib");
const path = require("path");

const profiles = require(path.join(__dirname, "bot", "profiles.json"));

function rgb(hex) {
	return [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16));
}

function shade(hex, by) {
	return rgb(hex).map((c) => Math.max(0, Math.min(255, Math.round(c * by))));
}

function png(pixels, size) {
	const raw = Buffer.alloc(size * (size * 4 + 1));
	for (let y = 0; y < size; y++) {
		for (let x = 0; x < size; x++) {
			const p = pixels[y * size + x];
			if (p) raw.set(p, y * (size * 4 + 1) + 1 + x * 4);
		}
	}
	const chunk = (type, data) => {
		const body = Buffer.concat([Buffer.from(type), data]);
		const out = Buffer.alloc(body.length + 8);
		out.writeUInt32BE(data.length, 0);
		body.copy(out, 4);
		out.writeUInt32BE(zlib.crc32(body) >>> 0, body.length + 4);
		return out;
	};
	const head = Buffer.alloc(13);
	head.writeUInt32BE(size, 0);
	head.writeUInt32BE(size, 4);
	head.set([8, 6, 0, 0, 0], 8);
	return Buffer.concat([
		Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]),
		chunk("IHDR", head),
		chunk("IDAT", zlib.deflateSync(raw)),
		chunk("IEND", Buffer.alloc(0)),
	]).toString("base64");
}

// A plain 32x32 figure, facing one of four ways.
function figure(look, facing) {
	const px = new Array(32 * 32).fill(null);
	const rect = (x0, y0, x1, y1, hex, by = 1) => {
		const c = [...shade(hex, by), 255];
		for (let y = y0; y <= y1; y++) for (let x = x0; x <= x1; x++) px[y * 32 + x] = c;
	};
	const side = facing === "east" || facing === "west";
	const flip = facing === "west";
	const X = (x) => (flip ? 31 - x : x);
	const r = (x0, y0, x1, y1, hex, by) => rect(Math.min(X(x0), X(x1)), y0, Math.max(X(x0), X(x1)), y1, hex, by);
	if (side) {
		r(14, 22, 18, 28, look.trousers);
		r(14, 29, 19, 30, look.shoes);
		r(13, 12, 18, 21, look.shirt);
		r(15, 13, 17, 20, look.shirt, 0.8);
		r(15, 20, 17, 21, look.skin);
		r(12, 4, 19, 11, look.skin);
		r(12, 3, 18, 5, look.hair);
		r(12, 3, 13, 9, look.hair);
		r(18, 7, 18, 8, "#1a120a");
		if (look.hat) r(10, 2, 21, 4, look.hat);
	} else {
		r(11, 22, 15, 28, look.trousers);
		r(16, 22, 20, 28, look.trousers, 0.88);
		r(11, 29, 15, 30, look.shoes);
		r(16, 29, 20, 30, look.shoes);
		r(10, 12, 21, 21, look.shirt);
		r(8, 12, 9, 19, look.shirt, 0.8);
		r(22, 12, 23, 19, look.shirt, 0.8);
		r(8, 20, 9, 21, look.skin);
		r(22, 20, 23, 21, look.skin);
		r(12, 4, 19, 11, look.skin);
		if (facing === "north") {
			r(12, 3, 19, 9, look.hair);
		} else {
			r(12, 3, 19, 5, look.hair);
			r(14, 7, 14, 8, "#1a120a");
			r(17, 7, 17, 8, "#1a120a");
			r(15, 16, 16, 21, look.shirt, 0.85);
		}
		if (look.hat) r(9, 2, 22, 4, look.hat);
	}
	return png(px, 32);
}

function build(profile) {
	const out = JSON.parse(JSON.stringify(profile));
	for (const c of out.characters || []) {
		if (!c._look) continue;
		c.portraits = {};
		for (const facing of ["south", "north", "east", "west"]) {
			c.portraits[facing] = figure(c._look, facing);
		}
		delete c._look;
	}
	return out;
}

function createMockBot() {
	return http.createServer((req, res) => {
		const m = /^\/profiles\/([^/?]+)$/.exec(req.url);
		let ckey = "";
		try {
			ckey = m ? decodeURIComponent(m[1]) : "";
		} catch (e) {
			ckey = "";
		}
		const profile = Object.hasOwn(profiles, ckey) ? profiles[ckey] : null;
		if (req.method !== "GET" || !profile) {
			res.writeHead(404, { "content-type": "application/json" });
			return res.end('{"error":"not found"}');
		}
		res.writeHead(200, { "content-type": "application/json" });
		res.end(JSON.stringify(build(profile)));
	});
}

if (require.main === module) {
	const port = parseInt(process.env.MOCK_BOT_PORT, 10) || 16261;
	createMockBot().listen(port, "127.0.0.1", () => {
		console.log(`Mock profile bot on http://127.0.0.1:${port}`);
	});
}

module.exports = { createMockBot };
