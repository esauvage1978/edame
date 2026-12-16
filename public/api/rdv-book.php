<?php
declare(strict_types=1);

require __DIR__ . '/rdv-common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    rdv_json_response(['ok' => false, 'error' => 'method_not_allowed'], 405);
}

// Honeypot
$honeypot = trim((string) ($_POST['website'] ?? ''));
if ($honeypot !== '') {
    rdv_json_response(['ok' => true, 'message' => 'confirmed']);
}

$formStarted = (int) ($_POST['form_started_at'] ?? 0);
$cfg = rdv_config();
if ($formStarted <= 0 || (time() - $formStarted) < (int) $cfg['min_form_seconds']) {
    rdv_json_response(['ok' => false, 'error' => 'too_fast'], 400);
}

$ip = rdv_client_ip();

$nouveau = ($_POST['nouveau_beneficiaire'] ?? '') === '1' || ($_POST['nouveau_beneficiaire'] ?? '') === 'on';
if (!$nouveau) {
    rdv_json_response(['ok' => false, 'error' => 'not_new_beneficiary'], 400);
}

$rgpd = ($_POST['rgpd_consent'] ?? '') === '1' || ($_POST['rgpd_consent'] ?? '') === 'on';
if (!$rgpd) {
    rdv_json_response(['ok' => false, 'error' => 'rgpd_required'], 400);
}

$slotId = rdv_sanitize_string((string) ($_POST['slot_id'] ?? ''), 32);
if ($slotId === '' || rdv_slot_by_id($slotId) === null) {
    rdv_json_response(['ok' => false, 'error' => 'invalid_slot'], 400);
}

$parentNom = rdv_sanitize_string((string) ($_POST['parent_nom'] ?? ''), 120);
$parentPrenom = rdv_sanitize_string((string) ($_POST['parent_prenom'] ?? ''), 120);
$enfantPrenom = rdv_sanitize_string((string) ($_POST['enfant_prenom'] ?? ''), 120);
$enfantAge = rdv_sanitize_string((string) ($_POST['enfant_age'] ?? ''), 20);
$telephone = rdv_sanitize_string((string) ($_POST['telephone'] ?? ''), 40);
$email = rdv_sanitize_string((string) ($_POST['email'] ?? ''), 200);
$adresse = rdv_sanitize_string((string) ($_POST['adresse_domicile'] ?? ''), 500);
$motif = rdv_sanitize_string((string) ($_POST['motif'] ?? ''), 500);

$required = [
    'parent_nom' => $parentNom,
    'parent_prenom' => $parentPrenom,
    'enfant_prenom' => $enfantPrenom,
    'enfant_age' => $enfantAge,
    'telephone' => $telephone,
    'email' => $email,
    'adresse_domicile' => $adresse,
    'motif' => $motif,
];
foreach ($required as $key => $val) {
    if ($val === '') {
        rdv_json_response(['ok' => false, 'error' => 'missing_field', 'field' => $key], 400);
    }
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    rdv_json_response(['ok' => false, 'error' => 'invalid_email'], 400);
}

if (!rdv_rate_limit_allows($ip)) {
    rdv_json_response(['ok' => false, 'error' => 'rate_limit'], 429);
}

$result = rdv_with_bookings_lock(function (array $data) use ($slotId, $cfg, $ip, $parentNom, $parentPrenom, $enfantPrenom, $enfantAge, $telephone, $email, $adresse, $motif) {
    $bookings = $data['bookings'];
    foreach ($bookings as $b) {
        if (is_array($b) && ($b['slot_id'] ?? '') === $slotId && ($b['status'] ?? 'active') !== 'cancelled') {
            return ['ok' => false, 'error' => 'slot_taken'];
        }
    }

    if (!rdv_is_slot_bookable($slotId)) {
        return ['ok' => false, 'error' => 'slot_unavailable'];
    }

    $slot = rdv_slot_by_id($slotId);
    if ($slot === null) {
        return ['ok' => false, 'error' => 'invalid_slot'];
    }

    $booking = [
        'id' => bin2hex(random_bytes(8)),
        'slot_id' => $slotId,
        'slot' => $slot,
        'parent_nom' => $parentNom,
        'parent_prenom' => $parentPrenom,
        'enfant_prenom' => $enfantPrenom,
        'enfant_age' => $enfantAge,
        'telephone' => $telephone,
        'email' => $email,
        'adresse_domicile' => $adresse,
        'motif' => $motif,
        'ip' => $ip,
        'status' => 'active',
        'created_at' => rdv_now()->format(DateTimeInterface::ATOM),
    ];

    $bookings[] = $booking;
    $data['bookings'] = $bookings;

    return ['ok' => true, 'data' => $data, 'booking' => $booking];
});

if (empty($result['ok'])) {
    $err = $result['error'] ?? 'booking_failed';
    $status = $err === 'slot_taken' || $err === 'slot_unavailable' ? 409 : 400;
    rdv_json_response(['ok' => false, 'error' => $err], $status);
}

rdv_rate_limit_record($ip);

/** @var array $booking */
$booking = $result['booking'];
$slot = $booking['slot'];
$price = (int) $cfg['first_appointment_price_eur'];
$contactEmail = $cfg['contact_email'];

$slotLabel = $slot['label'] . ' — ' . $slot['date'];
$familyName = $parentPrenom . ' ' . $parentNom;

$adminBody = implode("\n", [
    'Nouvelle réservation — premier rendez-vous (nouveau bénéficiaire)',
    '',
    'Créneau : ' . $slotLabel,
    'Début : ' . $slot['start_iso'],
    'Lieu : domicile du bénéficiaire',
    'Adresse : ' . $adresse,
    '',
    'Parent / demandeur : ' . $familyName,
    'Téléphone : ' . $telephone,
    'E-mail : ' . $email,
    '',
    'Enfant : ' . $enfantPrenom . ' (' . $enfantAge . ')',
    'Motif : ' . $motif,
    '',
    'Tarif : ' . $price . ' €, réglé sur place (pas de paiement en ligne).',
    'Réf. : ' . $booking['id'],
]);

$familyBody = implode("\n", [
    'Bonjour ' . $parentPrenom . ',',
    '',
    'Votre demande de premier rendez-vous avec EDAME est bien enregistrée.',
    '',
    'Créneau : ' . $slotLabel,
    'Adresse du rendez-vous : ' . $adresse . ' (à domicile)',
    '',
    'Enfant : ' . $enfantPrenom . ' (' . $enfantAge . ')',
    'Motif indiqué : ' . $motif,
    '',
    'Tarif du premier rendez-vous : ' . $price . ' €, à régler sur place le jour du rendez-vous (aucun paiement en ligne).',
    '',
    'Pour annuler en ligne (libère le créneau) :',
    rdv_cancel_url($booking['id'], $slot['id']),
    '',
    'Référence : ' . $booking['id'],
]);

$ics = rdv_build_ics($booking, $slot);
$mailDelphine = rdv_mail_utf8_with_ics(
    $contactEmail,
    '[EDAME] Nouveau rendez-vous — ' . $slot['date'],
    $adminBody . "\n\nFichier joint : export agenda (.ics).",
    $email,
    $ics,
    'edame-rdv-' . $booking['id'] . '.ics'
);
rdv_log_mail_result((string) $booking['id'], 'reservation', 'delphine', $mailDelphine);
$mailFamille = rdv_mail_utf8($email, 'Confirmation de votre rendez-vous EDAME', $familyBody, $contactEmail);
rdv_log_mail_result((string) $booking['id'], 'reservation', 'famille', $mailFamille);

rdv_json_response([
    'ok' => true,
    'booking_id' => $booking['id'],
    'slot' => [
        'id' => $slot['id'],
        'label' => $slot['label'],
        'date' => $slot['date'],
        'start' => $slot['start'],
        'end' => $slot['end'],
    ],
    'message' => 'Votre rendez-vous est confirmé. Un e-mail de confirmation vous a été envoyé.',
]);