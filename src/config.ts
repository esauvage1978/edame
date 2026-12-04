import { getSiteUrl } from './utils/site';

/**
 * Configuration EDAME — l'Éduc À la Maison et à l'École
 * Livret d'accueil + URL du site (SITE_URL au build, défaut edame.fr)
 */
export const siteConfig = {
  name: 'EDAME',
  tagline: "l'Éduc À la Maison et à l'École",
  title: 'Accompagnement éducatif, prévention et aide à la scolarité',
  founderName: 'Leduc Delphine',
  /** Création du projet EDAME */
  projectSince: 2024,
  siteUrl: getSiteUrl(),
  linkedinUrl: 'https://www.linkedin.com/company/edame/',
  /** Image Open Graph (1200×630, fond opaque) */
  ogImage: '/image/og-edame.png',

  contact: {
    phone: '06 79 92 74 53',
    /** Lien tel: au format E.164, à utiliser dans tous les href */
    phoneTel: '+33679927453',
    email: 'contact@edame.fr',
    /** Secteur d'intervention */
    zone: 'Lille, Dunkerque, Armentières et environs',
    addressLine: '266 rue nationale',
    codePostal: '59000',
    ville: 'Lille',
  },

  /**
   * Formulaire contact → Webhooky (Mailjet / automatisation).
   * Le navigateur envoie vers submitPath (PHP même origine) : le script relaye en JSON vers Webhooky et évite CORS.
   * L’URL Webhooky est définie dans public/contact-webhook.php.
   */
  /** Google Analytics 4 (gtag) — chargé uniquement si le visiteur accepte les cookies (voir CookieBanner) */
  googleAnalyticsId: 'G-KE1PD9VG3Y',

  formWebhook: {
    submitPath: '/contact-webhook.php',
    source: 'edame-fr',
  },

  /** Prise de rendez-vous en ligne (PHP sur IONOS) */
  rendezVous: {
    slotsPath: '/api/rdv-slots.php',
    bookPath: '/api/rdv-book.php',
    /** Premier rendez-vous à domicile — règlement sur place */
    firstAppointmentPriceEur: 38,
    minDaysAhead: 7,
    weeksAhead: 8,
  },

  legal: {
    status: 'Micro-entreprise',
    // TODO: remplacer par le SIRET à 14 chiffres dès qu’il est connu (valeur actuelle = SIREN à 9 chiffres, comme en ligne).
    siret: '928 785 542',
    // TODO: renseigner le nom du responsable / directeur de la publication (LCEN). Laissé vide pour n’afficher aucun marqueur en ligne.
    publicationDirector: '',
    adresse: '266 rue nationale',
    codePostal: '59000',
    ville: 'Lille',
    rcs: '',
    capitalSocial: '',
    tvaIntracommunautaire: '',
    hebergeur: {
      nom: 'IONOS SARL',
      adresse: '7, place de la Gare, BP 70109, 57200 Sarreguemines Cedex, France',
      telephone: '09 70 80 89 11',
      site: 'https://www.ionos.fr',
      exploitant: 'IONOS SE (IONOS Cloud), Elgendorfer Str. 57, 56410 Montabaur, Allemagne',
    },
  },
};
