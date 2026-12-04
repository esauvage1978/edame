<?php
declare(strict_types=1);

require __DIR__ . '/rdv-common.php';

header('Content-Type: text/html; charset=UTF-8');

$token = trim((string) ($_GET['token'] ?? ''));
$title = 'Annulation de rendez-vous — EDAME';
$message = '';
$ok = false;

if ($token === '') {
    $message = 'Lien d’annulation invalide.';
} else {
    $parsed = rdv_cancel_token_verify($token);
    if ($parsed === null) {
        $message = 'Ce lien d’annulation n’est pas valide ou a expiré.';
    } else {
        $result = rdv_with_bookings_lock(function (array $data) use ($parsed) {
            $bookings = $data['bookings'];
            $found = false;
            foreach ($bookings as &$b) {
                if (!is_array($b)) {
                    continue;
                }
                if (($b['id'] ?? '') === $parsed['booking_id'] && ($b['slot_id'] ?? '') === $parsed['slot_id']) {
                    if (($b['status'] ?? 'active') === 'cancelled') {
                        return ['ok' => true, 'data' => $data, 'already' => true, 'booking' => $b];
                    }
                    $b['status'] = 'cancelled';
                    $b['cancelled_at'] = rdv_now()->format(DateTimeInterface::ATOM);
                    $found = true;
                    $booking = $b;
                    break;
                }
            }
            unset($b);
            if (!$found) {
                return ['ok' => false, 'error' => 'not_found'];
            }
            $data['bookings'] = $bookings;
            return ['ok' => true, 'data' => $data, 'booking' => $booking];
        });

        if (!empty($result['ok'])) {
            $ok = true;
            $message = !empty($result['already'])
                ? 'Ce rendez-vous était déjà annulé. Le créneau est disponible pour une nouvelle réservation.'
                : 'Votre rendez-vous a bien été annulé. Le créneau est à nouveau disponible.';
            if (empty($result['already']) && !empty($result['booking'])) {
                $b = $result['booking'];
                $cfg = rdv_config();
                $adminBody = implode("\n", [
                    'Annulation en ligne d’un rendez-vous',
                    '',
                    'Réf. : ' . ($b['id'] ?? ''),
                    'Créneau : ' . ($b['slot_id'] ?? ''),
                    'Famille : ' . ($b['parent_prenom'] ?? '') . ' ' . ($b['parent_nom'] ?? ''),
                    'E-mail : ' . ($b['email'] ?? ''),
                ]);
                rdv_mail_utf8($cfg['contact_email'], '[EDAME] Annulation RDV — ' . ($b['slot_id'] ?? ''), $adminBody, (string) ($b['email'] ?? $cfg['contact_email']));
            }
        } else {
            $message = 'Rendez-vous introuvable.';
        }
    }
}

?><!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></title>
  <style>
    body { font-family: system-ui, sans-serif; background: #f0f9f8; color: #146575; margin: 0; padding: 2rem 1rem; }
    main { max-width: 32rem; margin: 0 auto; background: #fff; border-radius: 1.5rem; padding: 2rem; box-shadow: 0 8px 32px rgba(20,101,117,.12); }
    h1 { font-size: 1.35rem; margin: 0 0 1rem; }
    p { line-height: 1.55; }
    a { color: #168323; font-weight: 600; }
  </style>
</head>
<body>
  <main>
    <h1><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></h1>
    <p><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
    <p><a href="/">Retour au site EDAME</a></p>
  </main>
</body>
</html>