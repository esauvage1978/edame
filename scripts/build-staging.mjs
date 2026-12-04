#!/usr/bin/env node
/**
 * Build préproduction edame.manuso.fr + archive dist + api.
 * Usage : node scripts/build-staging.mjs
 */
import { execSync } from 'node:child_process';
import { cpSync, mkdirSync, existsSync, writeFileSync, readFileSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const siteUrl = process.env.SITE_URL ?? 'https://edame.manuso.fr';

process.env.SITE_URL = siteUrl;
process.env.SITE_NOINDEX = 'true';

execSync('npm run build', { cwd: root, stdio: 'inherit', env: process.env });
execSync('node scripts/prepare-dist-php.mjs', { cwd: root, stdio: 'inherit' });

const dist = join(root, 'dist');
const rdvConfigPath = join(dist, 'api', 'rdv-config.php');
if (existsSync(rdvConfigPath)) {
  let rdvPhp = readFileSync(rdvConfigPath, 'utf8');
  rdvPhp = rdvPhp.replace(
    /'public_site_url'\s*=>\s*[^,]+,/,
    `'public_site_url' => '${siteUrl.replace(/'/g, "\\'")}',`
  );
  writeFileSync(rdvConfigPath, rdvPhp, 'utf8');
}
writeFileSync(
  join(dist, 'robots.txt'),
  ['# Préproduction — ne pas indexer', 'User-agent: *', 'Disallow: /', ''].join('\n'),
  'utf8'
);
const stage = join(root, 'staging-deploy');
const apiSrc = join(root, 'public', 'api');

if (existsSync(stage)) {
  execSync(`rm -rf "${stage}"`, { cwd: root });
}
mkdirSync(stage, { recursive: true });
cpSync(dist, join(stage, 'dist'), { recursive: true });

writeFileSync(
  join(stage, 'README-DEPLOY.txt'),
  [
    'Déploiement test EDAME (manuso.fr)',
    '1. Envoyer le CONTENU de dist/ à la racine du site.',
    '2. Le dossier dist/ inclut déjà api/ (pour PHP et créneaux RDV).',
    '3. Vérifier droits écriture sur api/data/',
    '4. Adapter rdv-config.php (cancel_hmac_secret) — public_site_url déjà réglé pour manuso.',
    '',
    `Build : SITE_URL=${siteUrl}`,
  ].join('\n'),
  'utf8'
);

const artifactDir = '/opt/cursor/artifacts';
mkdirSync(artifactDir, { recursive: true });
const archive = join(artifactDir, 'edame-manuso-staging.tar.gz');
execSync(`tar -czf "${archive}" -C "${stage}" dist README-DEPLOY.txt`, { cwd: root });
console.log('Archive :', archive);