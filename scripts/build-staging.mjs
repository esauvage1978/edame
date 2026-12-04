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
// .htaccess préproduction : reprend les réglages faits par l'hébergeur sur edame.manuso.fr
// (redirection HTTPS vers l'hôte courant, pas de règle www → apex, en-tête X-Robots-Tag noindex).
const htaccessPath = join(dist, '.htaccess');
if (existsSync(htaccessPath)) {
  let ht = readFileSync(htaccessPath, 'utf8');
  ht = ht.replace(
    /RewriteRule \^ https:\/\/edame\.fr%\{REQUEST_URI\} \[R=301,L\]/,
    'RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]'
  );
  ht = ht.replace(/\n  # www → apex\n  RewriteCond %\{HTTP_HOST\} \^www\\\.edame\\\.fr \[NC\]\n  RewriteRule \^ https:\/\/edame\.fr%\{REQUEST_URI\} \[R=301,L\]\n/, '\n');
  ht = ht.replace(
    '<IfModule mod_headers.c>\n',
    '<IfModule mod_headers.c>\n  # Préproduction : ne pas indexer\n  Header always set X-Robots-Tag "noindex, nofollow"\n'
  );
  writeFileSync(htaccessPath, ht, 'utf8');
}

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
    '5. .htaccess préproduction inclus : HTTPS vers %{HTTP_HOST}, pas de règle www, X-Robots-Tag noindex (réglages de l’hébergeur repris).',
    '',
    `Build : SITE_URL=${siteUrl}`,
  ].join('\n'),
  'utf8'
);

const artifactDir = process.env.ARTIFACT_DIR ?? '/opt/cursor/artifacts';
mkdirSync(artifactDir, { recursive: true });
const archive = join(artifactDir, 'edame-manuso-staging.tar.gz');
execSync(`tar -czf "${archive}" -C "${stage}" dist README-DEPLOY.txt`, { cwd: root });
console.log('Archive :', archive);