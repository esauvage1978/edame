<?php
declare(strict_types=1);

/**
 * Logique partagée — créneaux, stockage, blocages.
 */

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
    $dow = (int) $date->format('N'); // 1=lun … 7=dim
    $ymd = $date->format('Y-m-d');

    if ($dow === 1) {
        return [rdv_make_slot($ymd, 'lun', '09:00', '10:30', 'Lundi 9h00 – 10h30')];
    }
    if ($dow === 2) {
        return [rdv_make_slot($ymd, 'mar', '18:00', '19:30', 'Mardi 18h00 – 19h30')];
    }
    if ($dow === 5) {
        return [rdv_make_slot($ymd, 'ven', '09:00', '10:30', 'Vendredi 9h00 – 10h30')];
    }
    if ($dow === 6 && rdv_is_first_saturday_of_month($date)) {
        return [rdv_make_slot($ymd, 'sam1', '09:00', '10:30', 'Samedi (1er du mois) 9h00 – 10h30')];
    }
    return [];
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

/** @return list<string> Dates Y-m-d bloquées (congés). */
function rdv_load_blocked_dates(): array
{
    $path = rdv_blocked_path();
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
    $dates = $data['dates'] ?? $data;
    if (!is_array($dates)) {
        return [];
    }
    $out = [];
    foreach ($dates as $d) {
        if (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
            $out[] = $d;
        }
    }
    return array_values(array_unique($out));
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
        if (is_array($b) && !empty($b['slot_id']) && is_string($b['slot_id'])) {
            $map[$b['slot_id']] = true;
        }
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

    $blocked = array_flip(rdv_load_blocked_dates());
    $booked = rdv_load_booked_slot_ids();

    $slots = [];
    for ($cursor = $minDate; $cursor <= $maxDate; $cursor = $cursor->modify('+1 day')) {
        $ymd = $cursor->format('Y-m-d');
        if (isset($blocked[$ymd])) {
            continue;
        }
        foreach (rdv_slot_templates_for_date($cursor) as $slot) {
            if (isset($booked[$slot['id']])) {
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
    if (isset(array_flip(rdv_load_blocked_dates())[$slot['date']])) {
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