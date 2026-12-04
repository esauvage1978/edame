#!/usr/bin/env node
import { chromium } from 'playwright';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawn } from 'node:child_process';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const out = '/opt/cursor/artifacts';
const port = 4173;
const base = `http://127.0.0.1:${port}`;

const server = spawn('npx', ['--yes', 'serve', 'dist', '-l', String(port)], {
  cwd: root,
  stdio: 'ignore',
});
await new Promise((r) => setTimeout(r, 2500));

const browser = await chromium.launch();
try {
  for (const [name, path, width, height] of [
    ['accueil-mobile', '/', 390, 844],
    ['accueil-desktop', '/', 1280, 800],
    ['rdv-mobile', '/rendez-vous/', 390, 844],
    ['rdv-desktop', '/rendez-vous/', 1280, 900],
  ]) {
    const page = await browser.newPage({ viewport: { width, height } });
    await page.goto(base + path, { waitUntil: 'networkidle' });
    await page.screenshot({ path: join(out, `${name}.png`), fullPage: name.includes('mobile') });
    await page.close();
  }
} finally {
  await browser.close();
  server.kill();
}
console.log('Screenshots saved to', out);