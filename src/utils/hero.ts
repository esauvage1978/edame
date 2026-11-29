import { getImage } from 'astro:assets';
import type { ImageMetadata } from 'astro';

/** Largeurs alignées sur le build qui était en ligne (hero locaux). */
export const HERO_WIDTHS = [480, 640, 828, 1080, 1280, 1600, 1920] as const;

/** Préchargement LCP du variant AVIF (imagesrcset), comme en production. */
export async function getHeroAvifPreload(src: ImageMetadata) {
  const img = await getImage({
    src,
    format: 'avif',
    widths: [...HERO_WIDTHS],
  });
  return {
    srcset: img.srcSet.attribute,
    sizes: '100vw',
    type: 'image/avif' as const,
  };
}
