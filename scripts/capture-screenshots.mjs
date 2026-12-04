#!/usr/bin/env node
import { chromium } from 'playwright';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawn } from 'node:child_process';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const out = '/opt/cursor/artifacts';
// Éviter 4173 (souvent pris par astro preview / serveur statique qui ne exécute pas PHP).
const port = 4188;
const base = `http://127.0.0.1:${port}`;

import { execSync } from 'node:child_process';
execSync('node scripts/prepare-dist-php.mjs', { cwd: root });

const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', 'dist'], {
  cwd: root,
  stdio: 'ignore',
});
await new Promise((r) => setTimeout(r, 800));

// Vérifie que les créneaux RDV répondent
try {
  const res = await fetch(`${base}/api/rdv-slots.php`);
  if (!res.ok) console.warn('rdv-slots HTTP', res.status);
} catch (e) {
  console.warn('rdv-slots check failed', e);
}

const browser = await chromium.launch();
try {
  for (const [name, path, width, height] of [
    ['accueil-mobile', '/', 390, 844],
    ['accueil-desktop', '/', 1440, 900],
    ['rdv-mobile', '/rendez-vous/', 390, 844],
    ['rdv-desktop', '/rendez-vous/', 1440, 900],
    ['qui-suis-je-desktop', '/qui-suis-je/', 1440, 900],
  ]) {
    const page = await browser.newPage({ viewport: { width, height } });
    await page.goto(base + path, { waitUntil: 'networkidle' });
    if (path.includes('rendez-vous')) {
      await page.waitForSelector('#rdv-app:not(.hidden)', { timeout: 20000 }).catch(() => {});
      await page.waitForSelector('.rdv-slot-btn, #rdv-slots-empty:not(.hidden)', { timeout: 20000 }).catch(() => {});
    }
    await page.screenshot({ path: join(out, `${name}.png`), fullPage: name.includes('mobile') });
    await page.close();
  }
} finally {
  await browser.close();
  server.kill();
}
console.log('Screenshots saved to', out);