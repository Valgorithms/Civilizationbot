// Website-only, display-only Discord previews. The only player data allowed
// here is the name and a short summary of public counts (see app.js summary()).
const ORIGIN = (process.env.SITE_ORIGIN || "https://civ13.com").replace(/\/+$/, "");
const IMAGE = "https://civ13.github.io/public/img/banner.png";

function escapeHtml(value) {
  return String(value).replace(/[&<>"']/g, c => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  })[c]);
}

function bounded(value, limit) {
  return Array.from(String(value).replace(/[\u0000-\u001f\u007f]/g, ' ')).slice(0, limit).join('');
}

function markdown(value) {
  return value.replace(/([\\`*_{}\[\]()#+.!|>~\-])/g, '\\$1').replace(/@/g, '＠');
}

function previewHead(kind, value, summary) {
  let title, description, pathname;
  if (kind === 'directory') {
    title = 'Civ13 Player Records';
    description = 'Characters, medals, battle awards and sticker albums of the people who play Civ13.';
    pathname = '/profile';
  } else if (kind === 'profile' || kind === 'collection') {
    const username = bounded(value, 80);
    title = `${username} - Civ13 ${kind === 'collection' ? 'sticker album' : 'player record'}`;
    description = bounded(summary || '', 200) || (kind === 'collection' ? 'A Civ13 sticker album.' : 'A Civ13 player record.');
    pathname = `/${kind}/${encodeURIComponent(String(value))}`;
  } else if (kind === 'card') {
    // Only public sticker catalog fields; no ownership or player information.
    title = `${bounded(value.name, 120)} - Civ13 sticker`;
    description = bounded([value.rarity && value.rarity.label, value.category, value.age].filter(Boolean).join(', ') + (value.desc ? ' - ' + value.desc : ''), 240) || 'A Civ13 collectible sticker.';
    pathname = `/card/${encodeURIComponent(String(value.id))}`;
  } else {
    throw new TypeError('Unknown preview kind');
  }
  const url = ORIGIN + pathname;
  const meta = (key, content, name = false) => `<meta ${name ? 'name' : 'property'}="${key}" content="${escapeHtml(content)}">`;
  const fallback = [
    `<link rel="canonical" href="${escapeHtml(url)}">`,
    meta('og:title', title), meta('og:description', description),
    meta('og:url', url), meta('og:type', 'website'), meta('og:site_name', 'Civ13'),
    meta('og:image', IMAGE), meta('og:image:width', '450'), meta('og:image:height', '232'),
    meta('og:image:alt', 'Civ13 community banner'),
    meta('twitter:card', 'summary_large_image', true), meta('twitter:title', title, true),
    meta('twitter:description', description, true), meta('twitter:image', IMAGE, true),
    meta('twitter:image:alt', 'Civ13 community banner', true)
  ].join('\n');
  // Fixed layout: five components, one gallery item, no interactions.
  const payload = { component: { type: 17, accent_color: 0xD4AF37, components: [
    { type: 10, content: `## ${markdown(title)}\n${markdown(description)}` },
    { type: 12, items: [{ media: { url: IMAGE }, description: 'Civ13 community banner' }] },
    { type: 1, components: [{ type: 2, style: 5, label: 'View on Civ13', url }] }
  ] } };
  const json = JSON.stringify(payload).replace(/</g, '\\u003c');
  // Button URLs have a stricter limit than gallery media. Keep fallback if too large.
  if (url.length > 512 || Buffer.byteLength(json, 'utf8') > 3000) return fallback;
  JSON.parse(json);
  return `${fallback}\n<script id="discord:component-embed" type="application/json">${json}</script>`;
}

module.exports = { previewHead, escapeHtml };
