const fs = require("fs");
const path = require("path");
const axios = require("axios");
const sharp = require("sharp");

const DM_FILE = path.resolve(
	"/home/civ13/civ13-wip/code/modules/collectibles/stickers.dm",
);
const IMAGES_DIR = path.resolve(__dirname, "images");
const TMP_DIR = path.join(IMAGES_DIR, "tmp");
const DELAY_MS = 20000;

const HEADERS = {
	"User-Agent":
		"Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36",
	Accept: "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
	"Accept-Language": "en-US,en;q=0.9",
};

function parseStickers() {
	const content = fs.readFileSync(DM_FILE, "utf-8");
	const stickers = [];
	const blocks = content
		.split(/(?=^\/datum\/sticker\/\w+$)/m)
		.filter((b) => b.startsWith("/datum/sticker/"));

	for (const block of blocks) {
		const idMatch = block.match(/id = "([^"]+)"/);
		const nameMatch = block.match(/\tname = "([^"]+)"/);
		if (!idMatch || !nameMatch) continue;
		stickers.push({ id: idMatch[1], name: nameMatch[1] });
	}
	return stickers;
}

function sleep(ms) {
	return new Promise((resolve) => setTimeout(resolve, ms));
}

function buildSearchQuery(name) {
	const replacements = {
		"DD Rock": "diamond drilling core sample rock",
		DD: "diamond drilling",
	};
	const query = replacements[name] || name;
	return query;
}

async function getVQD(query) {
	const url = `https://duckduckgo.com/?q=${encodeURIComponent(query)}&iax=images&ia=images`;
	const resp = await axios.get(url, { headers: HEADERS, timeout: 15000 });
	const match =
		resp.data.match(/vqd="([^"]+)"/) || resp.data.match(/vqd=([^&"]+)/);
	if (match) return match[1];
	const vqdMatch = resp.data.match(/vqd='([^']+)'/);
	if (vqdMatch) return vqdMatch[1];
	return null;
}

async function searchImages(query) {
	const vqd = await getVQD(query);
	if (!vqd) {
		console.error(`  Could not get VQD token for: ${query}`);
		return [];
	}

	const url = `https://duckduckgo.com/i.js?l=us-en&o=json&q=${encodeURIComponent(query)}&vqd=${vqd}&f=,,,,,&p=1`;
	try {
		const resp = await axios.get(url, { headers: HEADERS, timeout: 15000 });
		if (resp.data && resp.data.results && resp.data.results.length > 0) {
			return resp.data.results;
		}
	} catch (err) {
		console.error(`  Image search failed: ${err.message}`);
	}
	return [];
}

async function downloadImage(url, destPath) {
	const resp = await axios.get(url, {
		responseType: "arraybuffer",
		timeout: 30000,
		headers: { ...HEADERS, Accept: "image/*,*/*" },
	});
	fs.writeFileSync(destPath, Buffer.from(resp.data));
	return destPath;
}

async function processImage(rawPath, outputPath) {
	await sharp(rawPath)
		.resize(128, 128, { fit: "contain" })
		.jpeg({ quality: 85 })
		.toFile(outputPath);
}

function extFromUrl(url) {
	const match = url.match(/\.(\w{3,4})(?:\?|$)/);
	return match ? match[1] : "jpg";
}

async function main() {
	const stickers = parseStickers();
	console.log(`Found ${stickers.length} stickers\n`);

	if (!fs.existsSync(IMAGES_DIR)) fs.mkdirSync(IMAGES_DIR, { recursive: true });
	if (!fs.existsSync(TMP_DIR)) fs.mkdirSync(TMP_DIR, { recursive: true });

	let success = 0;
	let skipped = 0;
	let failed = 0;

	for (let i = 0; i < stickers.length; i++) {
		const { id, name } = stickers[i];
		const outputPath = path.join(IMAGES_DIR, `${id}.jpg`);

		if (fs.existsSync(outputPath)) {
			console.log(
				`[${i + 1}/${stickers.length}] SKIP (exists): ${name} (${id})`,
			);
			skipped++;
			continue;
		}

		const query = buildSearchQuery(name);
		console.log(`[${i + 1}/${stickers.length}] Searching: "${query}"`);

		try {
			const results = await searchImages(query);
			if (results.length === 0) {
				console.log(`  No results found for: ${name}`);
				failed++;
				if (i < stickers.length - 1) {
					console.log(`  Waiting ${DELAY_MS / 1000}s...`);
					await sleep(DELAY_MS);
				}
				continue;
			}

			let downloaded = false;
			const maxAttempts = Math.min(5, results.length);
			for (let a = 0; a < maxAttempts; a++) {
				const imageUrl = results[a].image || results[a].thumb || results[a].url;
				if (!imageUrl) continue;
				console.log(`  Trying image ${a + 1}/${maxAttempts}...`);
				try {
					const ext = extFromUrl(imageUrl);
					const tmpPath = path.join(TMP_DIR, `${id}_raw.${ext}`);
					await downloadImage(imageUrl, tmpPath);
					await processImage(tmpPath, outputPath);
					try {
						fs.unlinkSync(tmpPath);
					} catch (e) {}
					console.log(`  Saved: ${outputPath}`);
					success++;
					downloaded = true;
					break;
				} catch (err) {
					console.log(`  Failed: ${err.message}`);
				}
			}

			if (!downloaded) {
				console.log(`  All ${maxAttempts} attempts failed for: ${name}`);
				failed++;
			}
		} catch (err) {
			console.error(`  ERROR: ${err.message}`);
			failed++;
		}

		if (i < stickers.length - 1) {
			console.log(`  Waiting ${DELAY_MS / 1000}s...\n`);
			await sleep(DELAY_MS);
		}
	}

	console.log(
		`\nDone! Success: ${success}, Skipped: ${skipped}, Failed: ${failed}`,
	);
}

main().catch((err) => {
	console.error("Fatal error:", err);
	process.exit(1);
});
