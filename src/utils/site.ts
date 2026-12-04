/** URL canonique du site (alignée sur `site` dans astro.config / variable SITE_URL au build). */
export function getSiteUrl(): string {
  const site = import.meta.env.SITE;
  if (typeof site === 'string' && site.length > 0) {
    return site.replace(/\/$/, '');
  }
  return 'https://edame.fr';
}

/** Build de préproduction (ex. edame.manuso.fr) : meta noindex sur tout le site. */
export function isSiteNoIndex(): boolean {
  return import.meta.env.PUBLIC_SITE_NOINDEX === 'true';
}