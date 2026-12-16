<?php
declare(strict_types=1);

/**
 * Logique partagée — créneaux, stockage, blocages.
 */

require_once __DIR__ . '/rdv-holidays.php';

function rdv_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require __DIR__ . '/rdv-config.php';
    }
    return $cfg;
}

function rdv_data_dir(): string
{
    $dir = __DIR__ . '/data';
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $htaccess = $dir . '/.htaccess';
    if (!is_file($htaccess)) {
        file_put_contents($htaccess, "Require all denied\n");
    }
    return $dir;
}

function rdv_bookings_path(): string
{
    return rdv_data_dir() . '/bookings.json';
}

function rdv_blocked_path(): string
{
    return rdv_data_dir() . '/blocked.json';
}

function rdv_rate_limit_path(): string
{
    return rdv_data_dir() . '/rate-limit.json';
}

function rdv_json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function rdv_tz(): DateTimeZone
{
    return new DateTimeZone(rdv_config()['timezone']);
}

function rdv_now(): DateTimeImmutable
{
    return new DateTimeImmutable('now', rdv_tz());
}

/** Premier samedi du mois contenant $date (Paris). */
function rdv_is_first_saturday_of_month(DateTimeImmutable $date): bool
{
    if ((int) $date->format('N') !== 6) {
        return false;
    }
    return (int) $date->format('j') <= 7;
}

/**
 * @return array<int, array{key: string, label: string, start: string, end: string, start_iso: string, end_iso: string}>
 */
function rdv_slot_templates_for_date(DateTimeImmutable $date): array
{
    $dow = (int) $date->format('N');
    $ymd = $date->format('Y-m-d');
    $rules = rdv_config()['schedule'] ?? [];
    if (!is_array($rules)) {
        return [];
    }
    $slots = [];
    foreach ($rules as $rule) {
        if (!is_array($rule)) {
            continue;
        }
        if ((int) ($rule['dow'] ?? 0) !== $dow) {
            continue;
        }
        if (!empty($rule['first_saturday_of_month']) && !rdv_is_first_saturday_of_month($date)) {
            continue;
        }
        $start = (string) ($rule['start'] ?? '');
        $end = (string) ($rule['end'] ?? '');
        $suffix = (string) ($rule['suffix'] ?? 'slot');
        $label = (string) ($rule['label'] ?? ($start . ' – ' . $end));
        if ($start === '' || $end === '') {
            continue;
        }
        $slots[] = rdv_make_slot($ymd, $suffix, $start, $end, $label);
    }
    return $slots;
}

function rdv_make_slot(string $ymd, string $suffix, string $startTime, string $endTime, string $label): array
{
    $tz = rdv_tz();
    $start = new DateTimeImmutable($ymd . ' ' . $startTime, $tz);
    $end = new DateTimeImmutable($ymd . ' ' . $endTime, $tz);
    $id = $ymd . '_' . $suffix;

    return [
        'id' => $id,
        'key' => $suffix,
        'label' => $label,
        'date' => $ymd,
        'start' => $startTime,
        'end' => $endTime,
        'start_iso' => $start->format(DateTimeInterface::ATOM),
        'end_iso' => $end->format(DateTimeInterface::ATOM),
        'duration_minutes' => (int) (($end->getTimestamp() - $start->getTimestamp()) / 60),
    ];
}

/** @return array{dates: list<string>, slots: list<array<string, mixed>>, ranges: list<array<string, mixed>>} */
function rdv_blocked_state(): array
{
    $state = ['dates' => [], 'slots' => [], 'ranges' => []];
    $path = rdv_blocked_path();
    if (!is_file($path)) {
        return $state;
    }
    $raw = file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return $state;
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return $state;
    }
    // Compatibilité : ancien format = simple liste de dates.
    $dates = array_is_list($data) ? $data : ($data['dates'] ?? []);
    if (is_array($dates)) {
        foreach ($dates as $d) {
            if (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $state['dates'][] = $d;
            }
        }
    }
    $state['dates'] = array_values(array_unique($state['dates']));
    $slots = $data['blocked_slots'] ?? [];
    if (is_array($slots)) {
        foreach ($slots as $entry) {
            if (is_string($entry)) {
                $entry = ['slot_id' => $entry];
            }
            if (is_array($entry) && isset($entry['slot_id']) && is_string($entry['slot_id'])
                && preg_match('/^\d{4}-\d{2}-\d{2}_[a-z0-9]+$/', $entry['slot_id'])) {
                $state['slots'][] = $entry;
            }
        }
    }
    $ranges = $data['ranges'] ?? [];
    if (is_array($ranges)) {
        foreach ($ranges as $r) {
            if (is_array($r) && isset($r['from'], $r['to']) && is_string($r['from']) && is_string($r['to'])
                && preg_match('/^\d{4}-\d{2}-\d{2}$/', $r['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $r['to'])) {
                $state['ranges'][] = $r;
            }
        }
    }
    return $state;
}

/** @return list<string> Dates Y-m-d bloquées une à une (blocage de journée entière). */
function rdv_load_blocked_dates(): array
{
    return rdv_blocked_state()['dates'];
}

/** Raison du blocage d'une journée entière ('date', 'range') ou null. */
function rdv_date_block_reason(string $ymd, ?array $state = null): ?string
{
    $state ??= rdv_blocked_state();
    if (in_array($ymd, $state['dates'], true)) {
        return 'date';
    }
    foreach ($state['ranges'] as $r) {
        if ($ymd >= $r['from'] && $ymd <= $r['to']) {
            return 'range';
        }
    }
    return null;
}

function rdv_slot_is_blocked(string $slotId, ?array $state = null): bool
{
    $state ??= rdv_blocked_state();
    foreach ($state['slots'] as $entry) {
        if (($entry['slot_id'] ?? '') === $slotId) {
            return true;
        }
    }
    return false;
}

/**
 * Lit-modifie-écrit blocked.json sous verrou exclusif (fichier blocked.lock),
 * écriture atomique (fichier temporaire puis rename). Les lecteurs ne verrouillent pas :
 * ils voient toujours l'ancien ou le nouveau fichier complet.
 *
 * @param callable(array): ?array $mutator reçoit l'état, renvoie le nouvel état ou null (rien à écrire)
 */
function rdv_with_blocked_lock(callable $mutator): bool
{
    $lock = fopen(rdv_data_dir() . '/blocked.lock', 'c');
    if ($lock === false) {
        return false;
    }
    if (!flock($lock, LOCK_EX)) {
        fclose($lock);
        return false;
    }
    $ok = true;
    $new = $mutator(rdv_blocked_state());
    if ($new !== null) {
        $payload = [
            'dates' => array_values($new['dates']),
            'blocked_slots' => array_values($new['slots']),
            'ranges' => array_values($new['ranges']),
        ];
        $ok = rdv_atomic_write_json(rdv_blocked_path(), $payload);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    return $ok;
}

/** Écriture atomique d'un JSON (temporaire + rename, droits 0644). */
function rdv_atomic_write_json(string $path, array $payload): bool
{
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json === false || file_put_contents($tmp, $json, LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, 0644);
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/** @return array<string, true> slot_id => true */
function rdv_load_booked_slot_ids(): array
{
    $path = rdv_bookings_path();
    if (!is_file($path)) {
        return [];
    }
    $raw = file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return [];
    }
    $bookings = $data['bookings'] ?? $data;
    if (!is_array($bookings)) {
        return [];
    }
    $map = [];
    foreach ($bookings as $b) {
        if (!is_array($b) || empty($b['slot_id']) || !is_string($b['slot_id'])) {
            continue;
        }
        if (($b['status'] ?? 'active') === 'cancelled') {
            continue;
        }
        $map[$b['slot_id']] = true;
    }
    return $map;
}

/**
 * @return list<array<string, mixed>>
 */
function rdv_generate_available_slots(): array
{
    $cfg = rdv_config();
    $now = rdv_now();
    $minDate = $now->modify('+' . (int) $cfg['min_days_ahead'] . ' days')->setTime(0, 0, 0);
    $maxDate = $minDate->modify('+' . ((int) $cfg['weeks_ahead'] * 7) . ' days');

    $blocked = rdv_blocked_state();
    $booked = rdv_load_booked_slot_ids();

    $slots = [];
    for ($cursor = $minDate; $cursor <= $maxDate; $cursor = $cursor->modify('+1 day')) {
        $ymd = $cursor->format('Y-m-d');
        if (rdv_date_block_reason($ymd, $blocked) !== null || rdv_is_french_public_holiday($ymd)) {
            continue;
        }
        foreach (rdv_slot_templates_for_date($cursor) as $slot) {
            if (isset($booked[$slot['id']]) || rdv_slot_is_blocked($slot['id'], $blocked)) {
                continue;
            }
            $slots[] = $slot;
        }
    }
    return $slots;
}

function rdv_slot_by_id(string $slotId): ?array
{
    if (!preg_match('/^(\d{4}-\d{2}-\d{2})_([a-z0-9]+)$/', $slotId, $m)) {
        return null;
    }
    $date = new DateTimeImmutable($m[1], rdv_tz());
    foreach (rdv_slot_templates_for_date($date) as $slot) {
        if ($slot['id'] === $slotId) {
            return $slot;
        }
    }
    return null;
}

function rdv_is_slot_bookable(string $slotId): bool
{
    $slot = rdv_slot_by_id($slotId);
    if ($slot === null) {
        return false;
    }
    $cfg = rdv_config();
    $now = rdv_now();
    $minDate = $now->modify('+' . (int) $cfg['min_days_ahead'] . ' days')->setTime(0, 0, 0);
    $maxDate = $minDate->modify('+' . ((int) $cfg['weeks_ahead'] * 7) . ' days');
    $slotDate = new DateTimeImmutable($slot['date'], rdv_tz());
    if ($slotDate < $minDate || $slotDate > $maxDate) {
        return false;
    }
    $blockedState = rdv_blocked_state();
    if (rdv_date_block_reason($slot['date'], $blockedState) !== null || rdv_slot_is_blocked($slotId, $blockedState)) {
        return false;
    }
    if (rdv_is_french_public_holiday($slot['date'])) {
        return false;
    }
    if (isset(rdv_load_booked_slot_ids()[$slotId])) {
        return false;
    }
    return true;
}

/**
 * @param callable(): array{ok: bool, error?: string, booking?: array} $callback
 */
function rdv_with_bookings_lock(callable $callback): array
{
    $path = rdv_bookings_path();
    $fp = fopen($path, 'c+');
    if ($fp === false) {
        return ['ok' => false, 'error' => 'storage_error'];
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return ['ok' => false, 'error' => 'lock_error'];
    }

    $raw = stream_get_contents($fp);
    $data = ['bookings' => []];
    if ($raw !== false && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $data = $decoded;
            if (!isset($data['bookings']) || !is_array($data['bookings'])) {
                $data['bookings'] = is_array($decoded) && array_is_list($decoded) ? $decoded : [];
            }
        }
    }

    $result = $callback($data);

    if (!empty($result['ok']) && !empty($result['data'])) {
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($result['data'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        fflush($fp);
    }

    flock($fp, LOCK_UN);
    fclose($fp);
    unset($result['data']);
    return $result;
}

function rdv_client_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    if (!is_string($ip) || $ip === '') {
        return '0.0.0.0';
    }
    return $ip;
}

function rdv_rate_limit_count(string $ip): int
{
    $path = rdv_rate_limit_path();
    if (!is_file($path)) {
        return 0;
    }
    $raw = file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return 0;
    }
    $store = json_decode($raw, true);
    if (!is_array($store)) {
        return 0;
    }
    $dayAgo = time() - 86400;
    $hits = $store[$ip] ?? [];
    if (!is_array($hits)) {
        return 0;
    }
    $hits = array_values(array_filter($hits, static fn ($ts) => is_int($ts) && $ts > $dayAgo));
    return count($hits);
}

function rdv_rate_limit_allows(string $ip): bool
{
    $cfg = rdv_config();
    $max = (int) $cfg['max_bookings_per_ip_per_day'];
    return rdv_rate_limit_count($ip) < $max;
}

function rdv_rate_limit_record(string $ip): void
{
    $path = rdv_rate_limit_path();
    $now = time();
    $dayAgo = $now - 86400;

    $fp = fopen($path, 'c+');
    if ($fp === false) {
        return;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return;
    }

    $raw = stream_get_contents($fp);
    $store = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : [];
    if (!is_array($store)) {
        $store = [];
    }

    $hits = $store[$ip] ?? [];
    if (!is_array($hits)) {
        $hits = [];
    }
    $hits = array_values(array_filter($hits, static fn ($ts) => is_int($ts) && $ts > $dayAgo));
    $hits[] = $now;
    $store[$ip] = $hits;

    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($store, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
}

function rdv_mail_utf8(string $to, string $subject, string $body, string $replyTo): bool
{
    $cfg = rdv_config();
    $from = $cfg['mail_from'];
    $fromName = $cfg['mail_from_name'];

    $fromHeader = function_exists('mb_encode_mimeheader')
        ? mb_encode_mimeheader($fromName, 'UTF-8')
        : $fromName;

    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
        'From: ' . $fromHeader . " <{$from}>",
        'Reply-To: ' . $replyTo,
        'X-Mailer: EDAME-RDV',
    ];

    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    return @mail($to, $encodedSubject, $body, implode("\r\n", $headers));
}

function rdv_sanitize_string(string $s, int $maxLen): string
{
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        if (mb_strlen($s) > $maxLen) {
            $s = mb_substr($s, 0, $maxLen);
        }
    } elseif (strlen($s) > $maxLen) {
        $s = substr($s, 0, $maxLen);
    }
    return $s;
}

function rdv_public_base_url(): string
{
    $cfg = rdv_config();
    $url = rtrim((string) ($cfg['public_site_url'] ?? 'https://edame.fr'), '/');
    return $url;
}

function rdv_cancel_token_create(string $bookingId, string $slotId): string
{
    $secret = (string) rdv_config()['cancel_hmac_secret'];
    $payload = $bookingId . '|' . $slotId;
    $sig = hash_hmac('sha256', $payload, $secret);
    return rtrim(strtr(base64_encode($payload . '|' . $sig), '+/', '-_'), '=');
}

/** @return array{booking_id: string, slot_id: string}|null */
function rdv_cancel_token_verify(string $token): ?array
{
    $secret = (string) rdv_config()['cancel_hmac_secret'];
    $pad = strlen($token) % 4;
    if ($pad > 0) {
        $token .= str_repeat('=', 4 - $pad);
    }
    $raw = base64_decode(strtr($token, '-_', '+/'), true);
    if ($raw === false || !str_contains($raw, '|')) {
        return null;
    }
    $parts = explode('|', $raw);
    if (count($parts) !== 3) {
        return null;
    }
    [$bookingId, $slotId, $sig] = $parts;
    $expected = hash_hmac('sha256', $bookingId . '|' . $slotId, $secret);
    if (!hash_equals($expected, $sig)) {
        return null;
    }
    return ['booking_id' => $bookingId, 'slot_id' => $slotId];
}

function rdv_cancel_url(string $bookingId, string $slotId): string
{
    $token = rdv_cancel_token_create($bookingId, $slotId);
    return rdv_public_base_url() . '/api/rdv-cancel.php?token=' . rawurlencode($token);
}

function rdv_build_ics(array $booking, array $slot): string
{
    $uid = 'edame-rdv-' . $booking['id'] . '@edame.fr';
    $dtstamp = gmdate('Ymd\THis\Z');
    $start = new DateTimeImmutable($slot['start_iso']);
    $end = new DateTimeImmutable($slot['end_iso']);
    $dtstart = $start->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    $dtend = $end->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    $summary = 'EDAME — premier rendez-vous';
    $location = $booking['adresse_domicile'] ?? 'Domicile';
    $desc = 'Parent : ' . ($booking['parent_prenom'] ?? '') . ' ' . ($booking['parent_nom'] ?? '') . "\\n";
    $desc .= 'Enfant : ' . ($booking['enfant_prenom'] ?? '') . ' (' . ($booking['enfant_age'] ?? '') . ')';

    return implode("\r\n", [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//EDAME//RDV//FR',
        'CALSCALE:GREGORIAN',
        'METHOD:PUBLISH',
        'BEGIN:VEVENT',
        'UID:' . $uid,
        'DTSTAMP:' . $dtstamp,
        'DTSTART:' . $dtstart,
        'DTEND:' . $dtend,
        'SUMMARY:' . rdv_ics_escape($summary),
        'LOCATION:' . rdv_ics_escape($location),
        'DESCRIPTION:' . rdv_ics_escape($desc),
        'END:VEVENT',
        'END:VCALENDAR',
        '',
    ]);
}

function rdv_ics_escape(string $s): string
{
    return str_replace(["\r", "\n", ',', ';'], ['', '\\n', '\\,', '\\;'], $s);
}

function rdv_mail_utf8_with_ics(string $to, string $subject, string $body, string $replyTo, string $icsBody, string $icsFilename): bool
{
    $cfg = rdv_config();
    $from = $cfg['mail_from'];
    $fromName = $cfg['mail_from_name'];
    $fromHeader = function_exists('mb_encode_mimeheader') ? mb_encode_mimeheader($fromName, 'UTF-8') : $fromName;
    $boundary = 'edame_' . bin2hex(random_bytes(8));
    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

    $headers = [
        'MIME-Version: 1.0',
        'From: ' . $fromHeader . " <{$from}>",
        'Reply-To: ' . $replyTo,
        'X-Mailer: EDAME-RDV',
        'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
    ];

    $message = "--{$boundary}\r\n";
    $message .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $message .= "Content-Transfer-Encoding: 8bit\r\n\r\n";
    $message .= $body . "\r\n\r\n";
    $message .= "--{$boundary}\r\n";
    $message .= 'Content-Type: text/calendar; charset=UTF-8; method=PUBLISH; name="' . $icsFilename . "\"\r\n";
    $message .= "Content-Transfer-Encoding: 8bit\r\n";
    $message .= 'Content-Disposition: attachment; filename="' . $icsFilename . "\"\r\n\r\n";
    $message .= $icsBody . "\r\n";
    $message .= "--{$boundary}--\r\n";

    return @mail($to, $encodedSubject, $message, implode("\r\n", $headers));
}

/**
 * Journalise le résultat d'un envoi mail() lié à une réservation :
 * - dans la réservation elle-même (clé mail_log : liste {at, event, to, ok}) ;
 * - dans data/mail-log.jsonl (même dossier protégé), une ligne JSON par envoi.
 * $to : 'famille' ou 'delphine'. Un échec de journalisation n'interrompt rien.
 */
function rdv_log_mail_result(string $bookingId, string $event, string $to, ?bool $ok): void
{
    try {
        $entry = [
            'at' => rdv_now()->format(DateTimeInterface::ATOM),
            'event' => $event,
            'to' => $to,
            'ok' => $ok,
        ];
        $line = json_encode(['booking_id' => $bookingId] + $entry, JSON_UNESCAPED_UNICODE);
        if ($line !== false) {
            @file_put_contents(rdv_data_dir() . '/mail-log.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
        }
        if ($bookingId === '') {
            return;
        }
        rdv_with_bookings_lock(static function (array $data) use ($bookingId, $entry): array {
            $changed = false;
            foreach ($data['bookings'] as &$b) {
                if (is_array($b) && (string) ($b['id'] ?? '') === $bookingId) {
                    if (!isset($b['mail_log']) || !is_array($b['mail_log'])) {
                        $b['mail_log'] = [];
                    }
                    $b['mail_log'][] = $entry;
                    $changed = true;
                    break;
                }
            }
            unset($b);
            return $changed ? ['ok' => true, 'data' => $data] : ['ok' => false];
        });
    } catch (\Throwable $e) {
        error_log('[rdv-mail-log] ' . $e->getMessage());
    }
}

/** Libellé lisible du créneau d'une réservation (ex. « Lundi 9h00 – 10h30 — 2026-12-14 »). */
function rdv_booking_slot_text(array $b): string
{
    $slot = is_array($b['slot'] ?? null) ? $b['slot'] : null;
    if ($slot === null && is_string($b['slot_id'] ?? null)) {
        $slot = rdv_slot_by_id($b['slot_id']);
    }
    if ($slot === null) {
        return (string) ($b['slot_id'] ?? '');
    }
    return ($slot['label'] ?? '') . ' — ' . ($slot['date'] ?? '');
}

/**
 * E-mails d'annulation.
 * - $by = 'famille' : la famille a utilisé son lien → e-mail à Delphine (comportement historique de rdv-cancel.php).
 * - $by = 'admin'   : Delphine annule depuis l'administration → e-mail à Delphine (trace) ET à la famille.
 *
 * @return array{delphine: bool, famille: bool|null} null = pas d'e-mail famille tenté (adresse absente)
 */
function rdv_notify_cancellation(array $b, string $by = 'famille', bool $notifyFamily = true): array
{
    $cfg = rdv_config();
    $email = (string) ($b['email'] ?? '');
    $emailOk = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL);

    if ($by === 'admin') {
        $adminBody = implode("\n", [
            'Annulation d’un rendez-vous depuis l’administration',
            '',
            'Réf. : ' . ($b['id'] ?? ''),
            'Créneau : ' . rdv_booking_slot_text($b),
            'Famille : ' . ($b['parent_prenom'] ?? '') . ' ' . ($b['parent_nom'] ?? ''),
            'E-mail : ' . $email,
            $emailOk && $notifyFamily ? 'La famille a été prévenue par e-mail.' : 'La famille n’a pas été prévenue par e-mail.',
        ]);
        $subject = '[EDAME] Annulation RDV — ' . ($b['slot_id'] ?? '');
        $delphine = rdv_mail_utf8($cfg['contact_email'], $subject, $adminBody, $cfg['contact_email']);
        rdv_log_mail_result((string) ($b['id'] ?? ''), 'annulation_admin', 'delphine', $delphine);
    } else {
        $adminBody = implode("\n", [
            'Annulation en ligne d’un rendez-vous',
            '',
            'Réf. : ' . ($b['id'] ?? ''),
            'Créneau : ' . ($b['slot_id'] ?? ''),
            'Famille : ' . ($b['parent_prenom'] ?? '') . ' ' . ($b['parent_nom'] ?? ''),
            'E-mail : ' . ($b['email'] ?? ''),
        ]);
        $delphine = rdv_mail_utf8($cfg['contact_email'], '[EDAME] Annulation RDV — ' . ($b['slot_id'] ?? ''), $adminBody, $email !== '' ? $email : $cfg['contact_email']);
        rdv_log_mail_result((string) ($b['id'] ?? ''), 'annulation_famille', 'delphine', $delphine);
    }

    $famille = null;
    if ($by === 'admin' && $notifyFamily && $emailOk) {
        $body = implode("\n", [
            'Bonjour ' . ($b['parent_prenom'] ?? '') . ',',
            '',
            'Nous vous informons que votre rendez-vous avec EDAME est annulé :',
            rdv_booking_slot_text($b),
            '',
            'Pour reprendre rendez-vous, vous pouvez choisir un autre créneau en ligne :',
            rdv_public_base_url() . '/rendez-vous/',
            '',
            'Nous restons disponibles à l’adresse ' . $cfg['contact_email'] . ' pour toute question.',
            '',
            'Référence : ' . ($b['id'] ?? ''),
        ]);
        $famille = rdv_mail_utf8($email, 'Annulation de votre rendez-vous EDAME', $body, $cfg['contact_email']);
        rdv_log_mail_result((string) ($b['id'] ?? ''), 'annulation_admin', 'famille', $famille);
    }
    return ['delphine' => $delphine, 'famille' => $famille];
}
