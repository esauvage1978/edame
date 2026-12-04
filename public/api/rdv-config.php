<?php
/**
 * Configuration prise de rendez-vous.
 * Horaires, indisponibilités et secrets : modifier ce fichier sur le serveur.
 */
return [
    'site_name' => 'EDAME',
    /** URL publique du site (liens d’annulation dans les e-mails) */
    'public_site_url' => getenv('SITE_URL') ?: 'https://edame.fr',
    'contact_email' => 'contact@edame.fr',
    'mail_from' => 'noreply@edame.fr',
    'mail_from_name' => 'EDAME — prise de rendez-vous',
    'timezone' => 'Europe/Paris',
    'min_days_ahead' => 7,
    'weeks_ahead' => 8,
    'first_appointment_price_eur' => 38,
    'min_form_seconds' => 5,
    'max_bookings_per_ip_per_day' => 3,
    /**
     * Secret HMAC pour les liens d’annulation (à remplacer en production).
     * Ex. : bin2hex(random_bytes(32))
     */
    'cancel_hmac_secret' => 'CHANGEZ_MOI_en_production_32_caracteres_min',
    /**
     * Administration (/admin/) : hash du mot de passe, généré par password_hash().
     * Laisser vide pour lire le hash dans data/admin-auth.php (voir README.md) :
     * ce fichier n'est jamais écrasé par un déploiement du site.
     * Ne jamais écrire le mot de passe en clair ici.
     */
    'admin_password_hash' => '',
    /**
     * Créneaux récurrents (un par demi-journée).
     * dow : 1=lundi … 7=dimanche ; first_saturday_of_month : true pour le 1er samedi uniquement.
     */
    'schedule' => [
        [
            'dow' => 1,
            'start' => '09:00',
            'end' => '10:30',
            'suffix' => 'lun',
            'label' => 'Lundi 9h00 – 10h30',
        ],
        [
            'dow' => 2,
            'start' => '18:00',
            'end' => '19:30',
            'suffix' => 'mar',
            'label' => 'Mardi 18h00 – 19h30',
        ],
        [
            'dow' => 5,
            'start' => '09:00',
            'end' => '10:30',
            'suffix' => 'ven',
            'label' => 'Vendredi 9h00 – 10h30',
        ],
        [
            'dow' => 6,
            'start' => '09:00',
            'end' => '10:30',
            'suffix' => 'sam1',
            'label' => 'Samedi (1er du mois) 9h00 – 10h30',
            'first_saturday_of_month' => true,
        ],
    ],
    /** Fichier JSON des dates bloquées (relatif à public/api/data/) */
    'blocked_dates_file' => 'blocked.json',
];