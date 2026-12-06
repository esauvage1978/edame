// Génère dist/llms-full.txt : texte des pages principales et des articles, extrait du HTML construit.
// Ignoré pour la préproduction (SITE_NOINDEX).
import { readFileSync, writeFileSync, existsSync, readdirSync } from 'node:fs';
import { join } from 'node:path';

const noindex = ['1', 'true'].includes(process.env.SITE_NOINDEX ?? '') || (process.env.SITE_URL ?? '').includes('manuso.fr');
if (noindex) {
  console.log('[llms-full] préproduction : ignoré');
  process.exit(0);
}
const site = (process.env.SITE_URL ?? 'https://edame.fr').replace(/\/$/, '');
const dist = join(process.cwd(), 'dist');

const entities = { '&nbsp;': ' ', '&amp;': '&', '&lt;': '<', '&gt;': '>', '&quot;': '"', '&#39;': "'", '&#x27;': "'", '&rsquo;': '’', '&laquo;': '«', '&raquo;': '»', '&hellip;': '…', '&euro;': '€' };
const decode = (s) =>
  s
    .replace(/&#(\d+);/g, (_, n) => String.fromCodePoint(Number(n)))
    .replace(/&#x([0-9a-f]+);/gi, (_, n) => String.fromCodePoint(parseInt(n, 16)))
    .replace(/&[a-z]+;|&#\d+;/gi, (e) => entities[e] ?? e);

function mainText(html) {
  const m = html.match(/<main[\s\S]*?<\/main>/i);
  if (!m) return '';
  let t = m[0]
    .replace(/<(script|style|svg|form|noscript|picture|img)[\s\S]*?(<\/\1>|\/?>)/gi, ' ')
    .replace(/<h1[^>]*>/gi, '\n\n# ').replace(/<h2[^>]*>/gi, '\n\n## ').replace(/<h3[^>]*>/gi, '\n\n### ').replace(/<h4[^>]*>/gi, '\n\n#### ')
    .replace(/<li[^>]*>/gi, '\n- ')
    .replace(/<\/(p|div|section|article|ul|ol|h[1-6]|tr|details)>/gi, '\n')
    .replace(/<br\s*\/?>/gi, '\n')
    .replace(/<[^>]+>/g, ' ');
  t = decode(t).replace(/[ \t\u00a0]+/g, ' ').replace(/ *\n */g, '\n').replace(/^-\s*$/gm, '').replace(/\n{3,}/g, '\n\n').trim();
  return t;
}
const titleOf = (html) => decode((html.match(/<title>([\s\S]*?)<\/title>/i)?.[1] ?? '').trim());
const descOf = (html) => decode(html.match(/<meta name="description" content="([^"]*)"/i)?.[1] ?? '');

const pages = ['/', '/qui-suis-je/', '/mes-services/', '/rendez-vous/', '/contact/', '/blog/'];
const blogDir = join(dist, 'blog');
if (existsSync(blogDir)) {
  for (const d of readdirSync(blogDir, { withFileTypes: true })) {
    if (d.isDirectory()) pages.push(`/blog/${d.name}/`);
  }
}

let out = `# EDAME – Delphine Leduc, éducatrice spécialisée libérale (Lille, Dunkerque, Armentières)\n\n> Version détaillée de ${site}/llms.txt : texte des pages principales et des articles du site ${site}. Généré automatiquement à chaque mise en ligne.\n`;
for (const p of pages) {
  const file = join(dist, p, 'index.html');
  if (!existsSync(file)) continue;
  const html = readFileSync(file, 'utf8');
  const body = mainText(html);
  if (!body) continue;
  out += `\n\n---\n\nSource : ${site}${p}\nTitre : ${titleOf(html)}\nRésumé : ${descOf(html)}\n\n${body}\n`;
}
writeFileSync(join(dist, 'llms-full.txt'), out.trimEnd() + '\n', 'utf8');
console.log(`[llms-full] ${pages.length} pages, ${out.length} caractères`);
