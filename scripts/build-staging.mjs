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

// Fichier d'authentification de l'administration (hash uniquement, jamais le mot de passe en clair) :
// livré à côté de dist/ pour ne pas écraser api/data du serveur ; à copier dans api/data/admin-auth.php.
const adminAuthSrc = process.env.ADMIN_AUTH_FILE ?? '/home/box/secrets/edame-admin-staging-auth.php';
const archiveFiles = ['dist', 'README-DEPLOY.txt'];
if (existsSync(adminAuthSrc)) {
  cpSync(adminAuthSrc, join(stage, 'admin-auth.php'));
  archiveFiles.push('admin-auth.php');
} else {
  console.warn('ADMIN_AUTH_FILE introuvable : archive sans admin-auth.php (voir scripts/make-admin-auth.php)');
}

writeFileSync(
  join(stage, 'README-DEPLOY.txt'),
  [
    'Déploiement test EDAME (manuso.fr) — avec administration des rendez-vous',
    '',
    '1. Envoyer le CONTENU de dist/ à la racine du site (fichiers du site, api/*.php, .htaccess).',
    '   GARDER sur le serveur, sans les écraser : api/data/ (bookings.json, blocked.json, rate-limit.json…, droits 755/644)',
    '   et le rdv-config.php d’origine du serveur (secret cancel_hmac_secret, public_site_url).',
    '   Ne pas extraire dist/api/data/blocked.json par-dessus celui du serveur.',
    '2. ADMINISTRATION : copier admin-auth.php (à côté de ce README, dans l’archive) vers api/data/admin-auth.php',
    '   (droits 644). Il ne contient que le hash du mot de passe. Aucune modification de rdv-config.php n’est nécessaire :',
    '   la clé facultative \'admin_password_hash\' de rdv-config.php, si elle existe, est prioritaire sur ce fichier.',
    '   Le mot de passe en clair n’est PAS dans l’archive (transmis séparément par Emmanuel).',
    '3. L’administration est accessible à https://edame.manuso.fr/admin/ (réécriture dans le .htaccess livré) ;',
    '   adresse de secours : /api/rdv-admin.php. Si le .htaccess du serveur n’est pas remplacé, y ajouter',
    '   dans le bloc RewriteEngine, avant les autres règles de slash : RewriteRule ^admin/?$ /api/rdv-admin.php [L]',
    '4. Vérifier droits écriture sur api/data/ (le sous-dossier api/data/sessions/ est créé automatiquement, droits 700).',
    '5. .htaccess préproduction inclus : HTTPS vers %{HTTP_HOST}, pas de règle www, X-Robots-Tag noindex (réglages de l’hébergeur repris).',
    '6. Nouveautés : blocage de créneaux/journées/périodes pris en compte par api/rdv-slots.php et api/rdv-book.php ;',
    '   correctif : un créneau annulé redevient réservable ; lien « Rendez-vous » retiré du menu principal (le bouton « Prendre rendez-vous » reste).',
    '',
    `Build : SITE_URL=${siteUrl}`,
  ].join('\n'),
  'utf8'
);

const artifactDir = process.env.ARTIFACT_DIR ?? '/opt/cursor/artifacts';
mkdirSync(artifactDir, { recursive: true });
const archive = join(artifactDir, 'edame-manuso-staging.tar.gz');
execSync(`tar -czf "${archive}" -C "${stage}" ${archiveFiles.join(' ')}`, { cwd: root });
console.log('Archive :', archive);