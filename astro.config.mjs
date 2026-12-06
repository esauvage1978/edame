// @ts-check
import { defineConfig } from 'astro/config';
import { writeFileSync } from 'node:fs';
import { join } from 'node:path';

import tailwindcss from '@tailwindcss/vite';

import sitemap from '@astrojs/sitemap';

/** @param {string} url */
function normalizeSiteUrl(url) {
  return url.replace(/\/$/, '');
}

const siteUrl = normalizeSiteUrl(process.env.SITE_URL ?? 'https://edame.fr');
const siteNoIndex =
  process.env.SITE_NOINDEX === '1' ||
  process.env.SITE_NOINDEX === 'true' ||
  siteUrl.includes('manuso.fr');

/** Pages avec meta noindex : ne pas les annoncer dans le sitemap */
const SITEMAP_EXCLUDE_PATHS = new Set([
  '/cgu/',
  '/cgv/',
  '/cookies/',
  '/mentions-legales/',
  '/politique-confidentialite/',
  '/rendez-vous/confirmation/',
]);

// https://astro.build/config
export default defineConfig({
  site: siteUrl,
  build: {
    // Inline tout le CSS pour éliminer les requêtes bloquantes (FCP/LCP)
    inlineStylesheets: 'always',
  },
  vite: {
    plugins: [tailwindcss()],
    define: {
      'import.meta.env.PUBLIC_SITE_NOINDEX': JSON.stringify(siteNoIndex ? 'true' : 'false'),
    },
  },

  integrations: [
    sitemap({
      filter: (page) => {
        if (siteNoIndex) return false;
        try {
          const { pathname } = new URL(page);
          return !SITEMAP_EXCLUDE_PATHS.has(pathname);
        } catch {
          return true;
        }
      },
      // Article publié hors dépôt (SFTP) : à garder dans le sitemap
      customPages: [`${siteUrl}/blog/educatrice-specialisee-liberale/`],
      changefreq: 'weekly',
      priority: 0.7,
      serialize(item) {
        const home = `${siteUrl}/`;
        if (item.url === home || item.url === siteUrl) {
          return { ...item, changefreq: 'weekly', priority: 1.0 };
        }
        return item;
      },
    }),
  ],

  hooks: {
    'astro:build:done': ({ dir }) => {
      if (!siteNoIndex) return;
      const out = new URL('.', dir).pathname;
      writeFileSync(
        join(out, 'robots.txt'),
        ['# Préproduction — ne pas indexer', 'User-agent: *', 'Disallow: /', ''].join('\n'),
        'utf8'
      );
    },
  },
});