<?php
/**
 * Configuration prise de rendez-vous (miroir de src/config.ts — contact.email).
 * À mettre à jour si l’adresse de contact change côté site.
 */
return [
    'site_name' => 'EDAME',
    'contact_email' => 'contact@edame.fr',
    /** Expéditeur des e-mails automatiques (domaine edame.fr, IONOS) */
    'mail_from' => 'noreply@edame.fr',
    'mail_from_name' => 'EDAME — prise de rendez-vous',
    'timezone' => 'Europe/Paris',
    /** Délai minimum avant le premier créneau réservable (jours) */
    'min_days_ahead' => 7,
    /** Fenêtre d’affichage des créneaux (semaines) */
    'weeks_ahead' => 8,
    /** Tarif premier rendez-vous (affiché et rappelé dans les e-mails) */
    'first_appointment_price_eur' => 38,
    /** Anti-spam : délai minimal de remplissage du formulaire (secondes) */
    'min_form_seconds' => 5,
    /** Anti-spam : réservations max par IP sur 24 h */
    'max_bookings_per_ip_per_day' => 3,
];