#!/usr/bin/env node
/** Copie api/ et images/refonte dans dist/ pour php -S et déploiement racine unique. */
import { cpSync, existsSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const dist = join(root, 'dist');

if (!existsSync(dist)) {
  console.error('dist/ manquant — lancez npm run build');
  process.exit(1);
}
cpSync(join(root, 'public', 'api'), join(dist, 'api'), { recursive: true });
cpSync(join(root, 'public', 'images'), join(dist, 'images'), { recursive: true });
console.log('dist/api et dist/images prêts pour PHP.');