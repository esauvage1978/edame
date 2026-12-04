#!/usr/bin/env node
/**
 * Parcourt les href internes de dist/ et vérifie que le fichier cible existe.
 * Usage : node scripts/check-internal-links.mjs [dist]
 */
import { readdirSync, readFileSync, statSync, existsSync } from 'node:fs';
import { join, dirname, extname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const dist = process.argv[2] ? join(process.cwd(), process.argv[2]) : join(root, 'dist');

function walkHtml(dir, acc = []) {
  for (const name of readdirSync(dir)) {
    const p = join(dir, name);
    const st = statSync(p);
    if (st.isDirectory()) walkHtml(p, acc);
    else if (name.endsWith('.html')) acc.push(p);
  }
  return acc;
}

function resolveTarget(href, fromFile) {
  const raw = href.trim();
  if (!raw || raw.startsWith('#') || raw.startsWith('mailto:') || raw.startsWith('tel:') || raw.startsWith('javascript:')) {
    return { skip: true };
  }
  if (/^[a-z][a-z0-9+.-]*:/i.test(raw)) {
    return { skip: true }; // http(s), etc.
  }
  const [pathPart] = raw.split('#', 1)[0].split('?', 1);
  if (!pathPart || pathPart === '') return { skip: true };

  const urlPath = pathPart.startsWith('/')
    ? pathPart
    : join('/', dirname(fromFile.slice(dist.length)), pathPart).replace(/\\/g, '/');

  const candidates = [];
  const trimmed = urlPath.replace(/\/+$/, '') || '/';
  if (urlPath.endsWith('/')) {
    candidates.push(join(dist, trimmed, 'index.html'));
    candidates.push(join(dist, `${trimmed}.html`));
  } else if (extname(urlPath)) {
    candidates.push(join(dist, urlPath));
  } else {
    candidates.push(join(dist, urlPath));
    candidates.push(join(dist, urlPath, 'index.html'));
    candidates.push(join(dist, `${urlPath}.html`));
  }
  return { urlPath, candidates, skip: false };
}

const pages = walkHtml(dist);
const missing = [];
let checked = 0;
const seen = new Set();

for (const file of pages) {
  const html = readFileSync(file, 'utf8');
  const hrefs = [...html.matchAll(/\b(?:href|src)=["']([^"']+)["']/gi)].map((m) => m[1]);
  const rel = file.slice(dist.length);
  for (const href of hrefs) {
    const res = resolveTarget(href, file);
    if (res.skip) continue;
    checked += 1;
    const key = `${rel} -> ${res.urlPath}`;
    if (seen.has(key)) continue;
    const ok = res.candidates.some((c) => existsSync(c));
    if (!ok) {
      seen.add(key);
      missing.push({ from: rel, href, urlPath: res.urlPath });
    }
  }
}

if (missing.length) {
  console.error(`Liens internes cassés : ${missing.length} (sur ${checked} vérifiés, ${pages.length} pages)`);
  for (const m of missing) {
    console.error(`  ${m.from}  href="${m.href}"  →  ${m.urlPath}`);
  }
  process.exit(1);
}

console.log(`Liens internes OK : ${checked} vérifiés sur ${pages.length} pages, aucun fichier manquant.`);
