# Corrections audit edame.fr — 29 novembre 2026 (Europe/Paris)

Copie de travail locale du dépôt **https://github.com/esauvage1978/edame** (branche `main` au commit `8b5f6ae`), avec les corrections P1/P2 de l’audit, **sans mise en ligne** (pas de push, pas de merge, pas de déploiement SFTP/IONOS).

Les corrections sont prêtes dans `/workspace/edame/site-corrige/`. Une PR GitHub n’a pas pu être ouverte depuis cet environnement (`gh` n’est pas authentifié, pas d’agent cloud disponible pour pousser la branche). Pour ouvrir la PR : créer une branche, pousser, et ouvrir une PR **non mergée** vers `main`.

---

## Fait

### P1

1. **Police DM Sans auto-hébergée (chargement unique)**  
   - Fichiers : `public/fonts/dm-sans-latin-wght-normal.woff2` (variable, latin, Fontsource), `public/fonts/OFL.txt`, `public/fonts/README.md`, `src/styles/global.css` (`@font-face`), `src/layouts/BaseLayout.astro` (suppression des 2 feuilles Google Fonts et des `preconnect`).  
   - Plus aucun appel à `fonts.googleapis.com` / `fonts.gstatic.com`.

2. **Politique de confidentialité complétée**  
   - Fichier : `src/pages/politique-confidentialite.astro`  
   - Ajouts : destinataires / sous-traitants (IONOS hébergeur, Google Analytics après consentement), transferts hors UE, droit d’opposition et retrait du consentement, lien vers `/cookies/`, données du formulaire (commune, profil, objet, structure).  
   - Date de mise à jour fixée au 29/11/2026.

3. **Image Open Graph 1200×630, fond opaque**  
   - Fichier généré : `public/image/og-edame.png` (logo + nom + slogan, fond `#f0fafc`).  
   - Référencée par défaut dans `src/config.ts` (`ogImage`) et `src/layouts/BaseLayout.astro` (`og:image`, dimensions, `og:site_name`, `twitter:image`).  
   - ImageMagick n’était pas installable sur la machine : génération équivalente avec Pillow (Python).

### P2 (liste demandée)

4. **Redirections 301** — `public/.htaccess`  
   - `/sitemap.xml` → `/sitemap-index.xml`  
   - `/index.html` et `/*/index.html` → l’URL canonique avec slash  
   - HTTPS forcé et `www.edame.fr` → `https://edame.fr` (règles à valider chez IONOS : un doublon est possible si le panneau fait déjà cette redirection).

5. **En-têtes de sécurité** — `public/.htaccess`  
   - `Content-Security-Policy` compatible avec le JS/CSS inliné Astro et GA4 après consentement (plus d’origine Unsplash : les visuels hero sont locaux).  
   - `Permissions-Policy`  
   - `Strict-Transport-Security: max-age=31536000; includeSubDomains`

6. **Content-Type du manifeste** — `AddType application/manifest+json .webmanifest` dans `public/.htaccess`.

7. **Cookie de consentement avec `Secure`** — `src/components/CookieBanner.astro` (écriture et suppression du cookie). Libellé du bandeau précisé (mesure d’audience).

8. **Liens `tel:` harmonisés** en `+33679927453` via `siteConfig.contact.phoneTel` (`src/config.ts`, `Footer.astro`, `SchemaOrg.astro`, `index.astro`, `contact.astro`). Le numéro affiché reste `06 79 92 74 53`.

9. **Accents du slogan** « l'Éduc À la Maison et à l'École » — `src/config.ts`, manifeste, README, e-mails Mailjet, descriptions d’accueil / contact / qui-suis-je.

10. **Faute** « ne engagent pas » → « n'engagent pas » — `src/pages/mentions-legales.astro`.

11. **Recompression des JPEG lourds** (qualité ~68–72, progressifs ; le plus grand redimensionné à 1600 px sur le grand côté) :

   | Fichier | Avant | Après |
   |---|---:|---:|
   | `src/assets/blog/psychoeducation-tdah-enfant.jpg` | 297 Ko (1600×2397) | 117 Ko (1068×1600) |
   | `src/assets/blog/vivre-avec-enfant-tdah-top.jpg` (et copie `public/image/blog/`) | 184 Ko | 137 Ko (1400×787) |
   | `src/assets/blog/organiser-vacances-enfant-tnd.jpg` | 172 Ko | 149 Ko |
   | `src/assets/blog/educateur-specialise-liberal.jpg` | 135 Ko | 121 Ko |
   | `src/assets/blog/rentree-des-classes-enfant.jpg` | 110 Ko | 96 Ko |
   | `public/image/me.jpg` | 117 Ko | 98 Ko |

12. **Page cookies** alignée sur l’auto-hébergement des polices — `src/pages/cookies.astro`.

13. **Mentions légales** : bloc hébergeur IONOS renseigné (il était encore un placeholder dans le dépôt, alors que le site en ligne l’affichait déjà). Champ responsable de publication ajouté, avec marqueur à compléter.

14. **Visuels hero locaux** — les JPEG qui étaient en ligne (`_astro/hero-*`) sont intégrés dans `src/assets/heroes/` et servis via le composant Astro `Picture` (AVIF/WebP + srcset). Les URL Unsplash et le `preconnect` / l’autorisation CSP correspondante ont été retirés. Pages : accueil, mes services, contact, qui-suis-je.

---

## Marqueurs à compléter (volontairement laissés)

Avant publication, les marqueurs visibles ont été retirés pour ne rien afficher de cassé en ligne :

- `legal.siret` : valeur actuellement en ligne (`928 785 542`, SIREN à 9 chiffres) + commentaire TODO dans `src/config.ts`.
- `legal.publicationDirector` : vide (comme en ligne : le champ n’était pas affiché) ; la ligne n’apparaît dans les mentions que si une valeur est renseignée. Commentaire TODO dans le code.

À compléter plus tard par le SIRET à 14 chiffres et le nom du responsable de publication.

---

## Reste à faire (hors de cette copie)

- Compléter le SIRET (14 chiffres) et le nom du responsable / directeur de la publication.
- Vérifier le **renouvellement automatique du certificat TLS** (expire le 4 février 2027, 23:59 UTC).
- **Ouvrir une PR non mergée** sur `esauvage1978/edame`, puis, après validation, **mise en ligne via IONOS** (build Astro + dépôt du dossier `dist/` et du `.htaccess`). Rien n’a été déployé ici.
- Contrôler chez IONOS que les règles HTTPS / www du `.htaccess` ne doublonnent pas une redirection déjà active au panneau.
- Points d’audit non demandés dans cette passe : lien d’évitement, Brotli, repli du formulaire sans JavaScript, `autocomplete="email"`, article « éducatrice spécialisée libérale » présent en ligne mais absent de ce dépôt.

---

## Fichiers principalement touchés

- `src/config.ts`
- `src/layouts/BaseLayout.astro`
- `src/styles/global.css`
- `src/components/CookieBanner.astro`, `Footer.astro`, `SchemaOrg.astro`
- `src/pages/politique-confidentialite.astro`, `cookies.astro`, `mentions-legales.astro`, `index.astro`, `contact.astro`, `qui-suis-je.astro`
- `public/.htaccess`, `public/site.webmanifest`
- `public/fonts/*`, `public/image/og-edame.png`
- JPEG listés ci-dessus
- `emails/*.mjml`, `README.md`
