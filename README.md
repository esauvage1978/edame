# Site vitrine EDAME

Site statique pour **EDAME** — *l'Éduc À la Maison et à l'École* ([edame.fr](https://edame.fr/)).

## Contenu

- **Accueil** — Présentation, objectifs, axes d'intervention
- **Qui suis-je ?** — Portrait (`public/image/me.jpg`) avec effet de fondu sur les bords
- **Mes services** — Publics, objectifs, modalités, devis
- **Contact** — 06 79 92 74 53, contact@edame.fr, 266 rue nationale Lille
- Pages légales (mentions, confidentialité, cookies, CGV, CGU)

## Identité visuelle

- Couleurs : `#2cafc4` (cyan), `#30d431` (vert)
- Logo : `public/image/cropped-logo-web-transparent.png` (source). Variantes web optimisées AVIF/WebP/PNG (`logo-96/192/288.*`) générées via `npm run logo` et servies en `<picture>` dans le header et le footer.
- Favicons générés à partir du logo : `favicon-16x16.png`, `favicon-32x32.png`, `favicon-48x48.png`, `apple-touch-icon.png`, `android-chrome-*.png`, `favicon.svg`, `site.webmanifest`

## Configuration

Éditer `src/config.ts` (SIRET, adresse, hébergeur, URL LinkedIn si besoin).

### URL du site et préproduction

La variable d’environnement **`SITE_URL`** (voir `.env.example`) alimente `site` dans `astro.config.mjs`, les balises canonical / Open Graph, le sitemap et `siteConfig.siteUrl`.

| Cible | Commande |
|-------|----------|
| Production (`edame.fr`) | `npm run build` |
| Préproduction (`edame.manuso.fr`) | `SITE_URL=https://edame.manuso.fr npm run build` |

Sur un hôte dont l’URL contient `manuso.fr`, ou si **`SITE_NOINDEX=true`**, le site est émis avec **`noindex, nofollow`** sur toutes les pages et le sitemap est vide.

## Commandes

| Commande | Action |
|----------|--------|
| `npm run dev` | Développement |
| `npm run build` | Build → `dist/` |
| `npm run preview` | Prévisualisation |

## Régénérer les favicons PNG

```bash
node -e "const s=require('sharp');const src='public/image/cropped-logo-web-transparent.png';const o=[['public/favicon-16x16.png',16],['public/favicon-32x32.png',32],['public/apple-touch-icon.png',180],['public/android-chrome-192x192.png',192],['public/android-chrome-512x512.png',512]];(async()=>{for(const[p,z]of o)await s(src).resize(z,z,{fit:'contain',background:{r:255,g:255,b:255,a:0}}).png().toFile(p);console.log('ok')})();"
```

(Nécessite le module `sharp` installé globalement ou en local.)
