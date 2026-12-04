<?php
declare(strict_types=1);

/**
 * Administration de la prise de rendez-vous (Delphine).
 * URL : /admin/ (réécriture .htaccess) ou /api/rdv-admin.php
 *
 * - mot de passe : hash password_hash dans rdv-config.php ('admin_password_hash')
 *   ou, à défaut, dans data/admin-auth.php (fichier protégé, jamais écrasé par un déploiement du site) ;
 * - session PHP : cookie httponly, secure (HTTPS), SameSite=Strict ; jeton CSRF sur tous les POST ;
 * - 5 échecs de connexion / 15 min / adresse IP.
 */

require __DIR__ . '/rdv-common.php';

const ADM_IDLE_SECONDS = 7200;       // déconnexion après 2 h d'inactivité
const ADM_ABSOLUTE_SECONDS = 43200;  // et au plus 12 h de session
const ADM_MAX_FAILS_PER_IP = 5;
const ADM_FAIL_WINDOW = 900;         // 15 minutes
const ADM_MAX_FAILS_GLOBAL = 200;    // par heure, toutes adresses
const ADM_PLANNING_WEEKS = 12;

/* ------------------------------------------------------------------ utilitaires */

function adm_h(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function adm_is_https(): bool
{
    $https = $_SERVER['HTTPS'] ?? '';
    if ($https !== '' && strtolower((string) $https) !== 'off') {
        return true;
    }
    return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

function adm_self_url(): string
{
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/admin/'), PHP_URL_PATH);
    $path = preg_replace('/[^A-Za-z0-9_\-\.\/]/', '', $path) ?? '';
    return $path !== '' ? $path : '/admin/';
}

function adm_redirect(string $anchor = ''): never
{
    header('Location: ' . adm_self_url() . ($anchor !== '' ? '#' . $anchor : ''), true, 303);
    exit;
}

const ADM_DAYS = ['', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];
const ADM_MONTHS = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

function adm_date_fr(string $ymd, bool $withYear = true): string
{
    try {
        $d = new DateTimeImmutable($ymd, rdv_tz());
    } catch (Throwable) {
        return $ymd;
    }
    return ADM_DAYS[(int) $d->format('N')] . ' ' . (int) $d->format('j') . ' ' . ADM_MONTHS[(int) $d->format('n')]
        . ($withYear ? ' ' . $d->format('Y') : '');
}

function adm_valid_ymd(string $s): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
        return false;
    }
    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

function adm_today(): string
{
    return rdv_now()->format('Y-m-d');
}

function adm_range_id(array $r): string
{
    return (string) ($r['id'] ?? substr(sha1($r['from'] . '|' . $r['to']), 0, 10));
}

/* ------------------------------------------------------------------ mot de passe */

function adm_password_hash(): string
{
    $hash = (string) (rdv_config()['admin_password_hash'] ?? '');
    if ($hash !== '') {
        return $hash;
    }
    $file = rdv_data_dir() . '/admin-auth.php';
    if (is_file($file)) {
        $auth = (static function (string $f) {
            return include $f;
        })($file);
        if (is_array($auth) && !empty($auth['admin_password_hash']) && is_string($auth['admin_password_hash'])) {
            return $auth['admin_password_hash'];
        }
    }
    return '';
}

/* ------------------------------------------------------------------ tentatives de connexion */

function adm_attempts_path(): string
{
    return rdv_data_dir() . '/admin-attempts.json';
}

/** Exécute $cb(array &$store) sous verrou ; $store = ['ips' => [ip => [ts…]], 'all' => [ts…]]. */
function adm_with_attempts(callable $cb)
{
    $fp = fopen(adm_attempts_path(), 'c+');
    if ($fp === false) {
        $empty = ['ips' => [], 'all' => []];
        return $cb($empty);
    }
    flock($fp, LOCK_EX);
    $raw = stream_get_contents($fp);
    $store = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : [];
    if (!is_array($store)) {
        $store = [];
    }
    $store['ips'] = is_array($store['ips'] ?? null) ? $store['ips'] : [];
    $store['all'] = is_array($store['all'] ?? null) ? $store['all'] : [];
    $now = time();
    foreach ($store['ips'] as $ip => $hits) {
        $store['ips'][$ip] = array_values(array_filter((array) $hits, static fn ($t) => is_int($t) && $t > $now - ADM_FAIL_WINDOW));
        if ($store['ips'][$ip] === []) {
            unset($store['ips'][$ip]);
        }
    }
    $store['all'] = array_values(array_filter($store['all'], static fn ($t) => is_int($t) && $t > $now - 3600));
    $result = $cb($store);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($store, JSON_PRETTY_PRINT));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $result;
}

/** Secondes à attendre avant une nouvelle tentative (0 = autorisé). */
function adm_lockout_seconds(string $ip): int
{
    return (int) adm_with_attempts(static function (array &$store) use ($ip): int {
        $now = time();
        $hits = $store['ips'][$ip] ?? [];
        $wait = 0;
        if (count($hits) >= ADM_MAX_FAILS_PER_IP) {
            $wait = max($wait, min($hits) + ADM_FAIL_WINDOW - $now);
        }
        if (count($store['all']) >= ADM_MAX_FAILS_GLOBAL) {
            $wait = max($wait, min($store['all']) + 3600 - $now);
        }
        return max(0, $wait);
    });
}

function adm_record_failure(string $ip): void
{
    adm_with_attempts(static function (array &$store) use ($ip): null {
        $store['ips'][$ip][] = time();
        $store['all'][] = time();
        return null;
    });
}

function adm_clear_failures(string $ip): void
{
    adm_with_attempts(static function (array &$store) use ($ip): null {
        unset($store['ips'][$ip]);
        return null;
    });
}

/* ------------------------------------------------------------------ session / CSRF */

function adm_send_headers(): void
{
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    header('Pragma: no-cache');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; font-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
}

function adm_start_session(): void
{
    $dir = rdv_data_dir() . '/sessions';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    if (is_dir($dir) && is_writable($dir)) {
        session_save_path($dir);
    }
    session_name('edame_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => adm_is_https(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.gc_maxlifetime', (string) ADM_ABSOLUTE_SECONDS);
    session_start();
    if (!isset($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

function adm_purge_old_sessions(): void
{
    $dir = rdv_data_dir() . '/sessions';
    foreach (glob($dir . '/sess_*') ?: [] as $f) {
        if (is_file($f) && filemtime($f) < time() - ADM_ABSOLUTE_SECONDS) {
            @unlink($f);
        }
    }
}

function adm_logged_in(): bool
{
    if (empty($_SESSION['auth'])) {
        return false;
    }
    $now = time();
    if ($now - (int) ($_SESSION['last'] ?? 0) > ADM_IDLE_SECONDS || $now - (int) ($_SESSION['login_at'] ?? 0) > ADM_ABSOLUTE_SECONDS) {
        unset($_SESSION['auth'], $_SESSION['last'], $_SESSION['login_at']);
        return false;
    }
    $_SESSION['last'] = $now;
    return true;
}

function adm_csrf_ok(): bool
{
    $sent = (string) ($_POST['csrf'] ?? '');
    return $sent !== '' && isset($_SESSION['csrf']) && hash_equals((string) $_SESSION['csrf'], $sent);
}

function adm_csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . adm_h((string) $_SESSION['csrf']) . '">';
}

function adm_flash(string $type, string $msg): void
{
    $_SESSION['flash'] = [$type, $msg];
}

/* ------------------------------------------------------------------ données */

/** @return list<array<string, mixed>> */
function adm_read_bookings(): array
{
    $r = rdv_with_bookings_lock(static fn (array $data): array => ['ok' => true, 'list' => $data['bookings']]);
    $list = is_array($r['list'] ?? null) ? $r['list'] : [];
    return array_values(array_filter($list, 'is_array'));
}

function adm_booking_date(array $b): string
{
    return (string) ($b['slot']['date'] ?? substr((string) ($b['slot_id'] ?? ''), 0, 10));
}

function adm_booking_label(array $b): string
{
    return (string) ($b['slot']['label'] ?? (rdv_slot_by_id((string) ($b['slot_id'] ?? ''))['label'] ?? ''));
}

function adm_booking_start(array $b): string
{
    return (string) ($b['slot']['start'] ?? '');
}

/**
 * Statut de chaque créneau des prochaines semaines.
 *
 * @return list<array<string, mixed>>
 */
function adm_planning(array $activeBySlot, array $blocked, int $weeks): array
{
    $now = rdv_now();
    $minPublic = $now->modify('+' . (int) (rdv_config()['min_days_ahead'] ?? 7) . ' days')->format('Y-m-d');
    $out = [];
    $end = $now->modify('+' . ($weeks * 7) . ' days');
    for ($c = $now->setTime(0, 0, 0); $c <= $end; $c = $c->modify('+1 day')) {
        $ymd = $c->format('Y-m-d');
        foreach (rdv_slot_templates_for_date($c) as $slot) {
            if (new DateTimeImmutable($slot['start_iso']) <= $now) {
                continue;
            }
            $status = 'free';
            $booking = $activeBySlot[$slot['id']] ?? null;
            if ($booking !== null) {
                $status = 'booked';
            } elseif (rdv_is_french_public_holiday($ymd)) {
                $status = 'holiday';
            } elseif (($why = rdv_date_block_reason($ymd, $blocked)) !== null) {
                $status = $why === 'range' ? 'range' : 'day';
            } elseif (rdv_slot_is_blocked($slot['id'], $blocked)) {
                $status = 'slot';
            }
            $out[] = $slot + [
                'status' => $status,
                'booking' => $booking,
                'public' => $ymd >= $minPublic,
                'week' => $c->modify('monday this week')->format('Y-m-d'),
            ];
        }
    }
    return $out;
}

/* ------------------------------------------------------------------ actions (POST) */

function adm_action_login(): void
{
    $ip = rdv_client_ip();
    $wait = adm_lockout_seconds($ip);
    if ($wait > 0) {
        adm_flash('err', 'Trop de tentatives. Réessayez dans ' . max(1, (int) ceil($wait / 60)) . ' minute(s).');
        adm_redirect();
    }
    $hash = adm_password_hash();
    $pw = (string) ($_POST['password'] ?? '');
    if ($hash !== '' && $pw !== '' && strlen($pw) <= 200 && password_verify($pw, $hash)) {
        adm_clear_failures($ip);
        adm_purge_old_sessions();
        session_regenerate_id(true);
        $_SESSION = ['auth' => true, 'login_at' => time(), 'last' => time(), 'csrf' => bin2hex(random_bytes(32))];
        adm_redirect();
    }
    adm_record_failure($ip);
    usleep(600000);
    adm_flash('err', 'Mot de passe incorrect.');
    adm_redirect();
}

function adm_action_logout(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Strict']);
    }
    session_destroy();
    header('Location: ' . adm_self_url(), true, 303);
    exit;
}

function adm_action_cancel(): void
{
    $id = preg_replace('/[^a-f0-9]/', '', (string) ($_POST['booking_id'] ?? '')) ?? '';
    $notify = ($_POST['notify_family'] ?? '') === '1';
    $result = rdv_with_bookings_lock(static function (array $data) use ($id): array {
        foreach ($data['bookings'] as &$b) {
            if (is_array($b) && ($b['id'] ?? '') === $id && $id !== '') {
                if (($b['status'] ?? 'active') === 'cancelled') {
                    return ['ok' => false, 'error' => 'already'];
                }
                $b['status'] = 'cancelled';
                $b['cancelled_at'] = rdv_now()->format(DateTimeInterface::ATOM);
                $b['cancelled_by'] = 'admin';
                $booking = $b;
                unset($b);
                return ['ok' => true, 'data' => $data, 'booking' => $booking];
            }
        }
        return ['ok' => false, 'error' => 'not_found'];
    });
    if (empty($result['ok'])) {
        adm_flash('err', ($result['error'] ?? '') === 'already' ? 'Ce rendez-vous était déjà annulé.' : 'Rendez-vous introuvable.');
        adm_redirect('rdv');
    }
    $mail = rdv_notify_cancellation($result['booking'], 'admin', $notify);
    $msg = 'Rendez-vous annulé : le créneau est de nouveau libre.';
    if ($mail['famille'] === true) {
        $msg .= ' La famille a été prévenue par e-mail.';
    } elseif ($mail['famille'] === false) {
        $msg .= ' Attention : l’e-mail à la famille n’a pas pu être envoyé, pensez à la prévenir.';
    } elseif ($notify) {
        $msg .= ' Pas d’adresse e-mail pour cette famille : pensez à la prévenir par téléphone.';
    }
    adm_flash($mail['famille'] === false ? 'err' : 'ok', $msg);
    adm_redirect('rdv');
}

function adm_slot_is_booked(string $slotId): bool
{
    foreach (adm_read_bookings() as $b) {
        if (($b['slot_id'] ?? '') === $slotId && ($b['status'] ?? 'active') !== 'cancelled') {
            return true;
        }
    }
    return false;
}

function adm_action_block_slot(): void
{
    $slotId = (string) ($_POST['slot_id'] ?? '');
    $slot = rdv_slot_by_id($slotId);
    if ($slot === null || $slot['date'] < adm_today()) {
        adm_flash('err', 'Créneau invalide.');
        adm_redirect('planning');
    }
    if (adm_slot_is_booked($slotId)) {
        adm_flash('err', 'Ce créneau est déjà réservé : annulez d’abord le rendez-vous.');
        adm_redirect('planning');
    }
    $ok = rdv_with_blocked_lock(static function (array $st) use ($slotId): ?array {
        if (rdv_slot_is_blocked($slotId, $st)) {
            return null;
        }
        $st['slots'][] = ['slot_id' => $slotId, 'created_at' => rdv_now()->format(DateTimeInterface::ATOM)];
        return $st;
    });
    adm_flash($ok ? 'ok' : 'err', $ok ? 'Créneau bloqué : ' . adm_date_fr($slot['date']) . ', ' . $slot['label'] . '.' : 'Enregistrement impossible.');
    adm_redirect('planning');
}

function adm_action_unblock_slot(): void
{
    $slotId = (string) ($_POST['slot_id'] ?? '');
    $ok = rdv_with_blocked_lock(static function (array $st) use ($slotId): ?array {
        $st['slots'] = array_values(array_filter($st['slots'], static fn ($e) => ($e['slot_id'] ?? '') !== $slotId));
        return $st;
    });
    adm_flash($ok ? 'ok' : 'err', $ok ? 'Créneau débloqué : il est de nouveau proposé.' : 'Enregistrement impossible.');
    adm_redirect('blocages');
}

function adm_action_block_day(): void
{
    $date = (string) ($_POST['date'] ?? '');
    if (!adm_valid_ymd($date) || $date < adm_today()) {
        adm_flash('err', 'Choisissez une date valide (aujourd’hui ou plus tard).');
        adm_redirect('journee');
    }
    $count = 0;
    foreach (adm_read_bookings() as $b) {
        if (adm_booking_date($b) === $date && ($b['status'] ?? 'active') !== 'cancelled') {
            $count++;
        }
    }
    $ok = rdv_with_blocked_lock(static function (array $st) use ($date): ?array {
        if (in_array($date, $st['dates'], true)) {
            return null;
        }
        $st['dates'][] = $date;
        sort($st['dates']);
        return $st;
    });
    $msg = 'Journée bloquée : ' . adm_date_fr($date) . '.';
    if ($count > 0) {
        $msg .= ' Attention : ' . $count . ' rendez-vous déjà pris ce jour-là reste(nt) valable(s) ; annulez-le(s) si besoin.';
    }
    adm_flash($ok ? 'ok' : 'err', $ok ? $msg : 'Enregistrement impossible.');
    adm_redirect('blocages');
}

function adm_action_unblock_day(): void
{
    $date = (string) ($_POST['date'] ?? '');
    $ok = rdv_with_blocked_lock(static function (array $st) use ($date): ?array {
        $st['dates'] = array_values(array_filter($st['dates'], static fn ($d) => $d !== $date));
        return $st;
    });
    adm_flash($ok ? 'ok' : 'err', $ok ? 'Journée débloquée.' : 'Enregistrement impossible.');
    adm_redirect('blocages');
}

function adm_action_block_range(): void
{
    $from = (string) ($_POST['from'] ?? '');
    $to = (string) ($_POST['to'] ?? '');
    $note = rdv_sanitize_string((string) ($_POST['note'] ?? ''), 80);
    if (!adm_valid_ymd($from) || !adm_valid_ymd($to) || $to < $from || $to < adm_today()) {
        adm_flash('err', 'Période invalide : la date de fin doit être après la date de début, et pas dans le passé.');
        adm_redirect('periode');
    }
    if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 400) {
        adm_flash('err', 'Période trop longue (400 jours maximum).');
        adm_redirect('periode');
    }
    $ok = rdv_with_blocked_lock(static function (array $st) use ($from, $to, $note): ?array {
        $r = ['from' => $from, 'to' => $to, 'note' => $note, 'created_at' => rdv_now()->format(DateTimeInterface::ATOM)];
        $r['id'] = adm_range_id($r);
        foreach ($st['ranges'] as $e) {
            if (adm_range_id($e) === $r['id']) {
                return null;
            }
        }
        $st['ranges'][] = $r;
        return $st;
    });
    adm_flash($ok ? 'ok' : 'err', $ok ? 'Période bloquée du ' . adm_date_fr($from) . ' au ' . adm_date_fr($to) . '.' : 'Enregistrement impossible.');
    adm_redirect('blocages');
}

function adm_action_unblock_range(): void
{
    $id = (string) ($_POST['range_id'] ?? '');
    $ok = rdv_with_blocked_lock(static function (array $st) use ($id): ?array {
        $st['ranges'] = array_values(array_filter($st['ranges'], static fn ($r) => adm_range_id($r) !== $id));
        return $st;
    });
    adm_flash($ok ? 'ok' : 'err', $ok ? 'Période débloquée.' : 'Enregistrement impossible.');
    adm_redirect('blocages');
}

function adm_action_manual_booking(): void
{
    $slotId = (string) ($_POST['slot_id'] ?? '');
    $nom = rdv_sanitize_string((string) ($_POST['nom'] ?? ''), 120);
    $prenom = rdv_sanitize_string((string) ($_POST['prenom'] ?? ''), 120);
    $tel = rdv_sanitize_string((string) ($_POST['telephone'] ?? ''), 40);
    $email = rdv_sanitize_string((string) ($_POST['email'] ?? ''), 200);
    $adresse = rdv_sanitize_string((string) ($_POST['adresse'] ?? ''), 500);
    $note = rdv_sanitize_string((string) ($_POST['note'] ?? ''), 500);
    $slot = rdv_slot_by_id($slotId);
    if ($slot === null || $slot['date'] < adm_today() || $nom === '') {
        adm_flash('err', 'Choisissez un créneau et indiquez au moins le nom.');
        adm_redirect('ajouter');
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        adm_flash('err', 'L’adresse e-mail n’est pas valide.');
        adm_redirect('ajouter');
    }
    $result = rdv_with_bookings_lock(static function (array $data) use ($slotId, $slot, $nom, $prenom, $tel, $email, $adresse, $note): array {
        foreach ($data['bookings'] as $b) {
            if (is_array($b) && ($b['slot_id'] ?? '') === $slotId && ($b['status'] ?? 'active') !== 'cancelled') {
                return ['ok' => false, 'error' => 'taken'];
            }
        }
        $blocked = rdv_blocked_state();
        if (rdv_is_french_public_holiday($slot['date']) || rdv_date_block_reason($slot['date'], $blocked) !== null || rdv_slot_is_blocked($slotId, $blocked)) {
            return ['ok' => false, 'error' => 'unavailable'];
        }
        $data['bookings'][] = [
            'id' => bin2hex(random_bytes(8)),
            'slot_id' => $slotId,
            'slot' => $slot,
            'parent_nom' => $nom,
            'parent_prenom' => $prenom,
            'enfant_prenom' => '',
            'enfant_age' => '',
            'telephone' => $tel,
            'email' => $email,
            'adresse_domicile' => $adresse,
            'motif' => $note,
            'source' => 'admin',
            'status' => 'active',
            'created_at' => rdv_now()->format(DateTimeInterface::ATOM),
        ];
        return ['ok' => true, 'data' => $data];
    });
    if (empty($result['ok'])) {
        adm_flash('err', 'Ce créneau n’est plus disponible (déjà réservé ou bloqué).');
    } else {
        adm_flash('ok', 'Rendez-vous ajouté : ' . adm_date_fr($slot['date']) . ', ' . $slot['label'] . '. Le créneau n’est plus proposé en ligne.');
    }
    adm_redirect($result['ok'] ?? false ? 'rdv' : 'ajouter');
}

/* ------------------------------------------------------------------ rendu */

function adm_css(): string
{
    return <<<'CSS'
@font-face{font-family:'Inter';font-style:normal;font-weight:100 900;font-display:swap;src:url('/fonts/inter-latin-wght-normal.woff2') format('woff2-variations')}
@font-face{font-family:'Nunito Sans';font-style:normal;font-weight:200 1000;font-display:swap;src:url('/fonts/nunito-sans-latin-wght-normal.woff2') format('woff2-variations')}
*{box-sizing:border-box}
html{scroll-behavior:smooth;scroll-padding-top:4.5rem}
.siteLink{display:inline-block;margin-top:1.5rem}
body{margin:0;background:#f4fbfa;color:#17384a;font:17px/1.55 'Inter',ui-sans-serif,system-ui,sans-serif;-webkit-text-size-adjust:100%}
h1,h2,h3{font-family:'Nunito Sans','Inter',sans-serif;color:#0b4c58;margin:0;line-height:1.2}
h1{font-size:1.5rem;font-weight:900}
h2{font-size:1.5rem;font-weight:900;margin-bottom:.35rem}
h3{font-size:1.1rem;font-weight:800}
a{color:#2f840f;font-weight:600}
.top{background:#fff}
.top-in{max-width:62rem;margin:0 auto;padding:.5rem 1rem;display:flex;align-items:center;gap:.7rem}
.top img{height:52px;width:auto;display:block;flex:none}
.top h1{font-size:1.1rem;white-space:nowrap}
.top .btn{flex:none;padding:.3rem .7rem;min-height:44px;font-size:.92rem}
.top .grow{flex:1;min-width:0}
.top .sub{font-size:.9rem;color:#3e5c68}
.navbar{position:sticky;top:0;z-index:10;background:#fff;border-bottom:1px solid #dbe9e7;box-shadow:0 4px 12px rgba(11,76,88,.06)}
.nav{max-width:62rem;margin:0 auto;padding:.5rem 1rem;display:flex;gap:.5rem;overflow-x:auto}
.nav a{white-space:nowrap;text-decoration:none;font-family:'Nunito Sans',sans-serif;font-weight:800;color:#0b4c58;background:#e8f5f3;border-radius:999px;padding:.5rem 1rem}
main{max-width:62rem;margin:0 auto;padding:1.25rem 1rem 4rem}
section.card,.card{background:#fff;border:1px solid #dbe9e7;border-radius:18px;box-shadow:0 6px 24px rgba(11,76,88,.07);padding:1.25rem;margin-bottom:1.25rem}
.lead{color:#3e5c68;margin:.2rem 0 1rem}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:.5rem;min-height:52px;padding:.6rem 1.3rem;border-radius:12px;border:2px solid #0b4c58;background:#0b4c58;color:#fff;font:800 1.05rem 'Nunito Sans','Inter',sans-serif;cursor:pointer;text-decoration:none;box-shadow:0 4px 14px rgba(11,76,88,.18)}
.btn:hover{background:#0a5c68}
.btn:focus-visible,input:focus-visible,select:focus-visible,textarea:focus-visible,a:focus-visible,summary:focus-visible{outline:3px solid #45ad12;outline-offset:2px}
.btn.alt{background:#fff;color:#0b4c58;box-shadow:none}
.btn.alt:hover{background:#e8f5f3}
.btn.danger{background:#fff;color:#9b2c2c;border-color:#9b2c2c;box-shadow:none}
.btn.danger.solid{background:#9b2c2c;color:#fff}
.btn.small{min-height:46px;padding:.4rem 1rem;font-size:1rem}
.btn.block{width:100%}
label{display:block;font-weight:700;margin:.8rem 0 .3rem;color:#0b4c58}
input[type=text],input[type=password],input[type=email],input[type=tel],input[type=date],select,textarea{width:100%;min-height:52px;padding:.65rem .85rem;border:2px solid #bcd6d3;border-radius:12px;font:inherit;color:#17384a;background:#fff}
textarea{min-height:90px}
.grid2{display:grid;gap:0 1rem;grid-template-columns:1fr}
.alert{border-radius:14px;padding:.9rem 1.1rem;margin-bottom:1.25rem;font-weight:600}
.alert.ok{background:#e8f5f3;border:1px solid #45ad12;color:#0b4c58}
.alert.err{background:#fdf0ef;border:1px solid #9b2c2c;color:#7a1f1f}
.stats{display:grid;grid-template-columns:repeat(3,1fr);gap:.6rem}
.stat{background:#e8f5f3;border-radius:14px;padding:.7rem .8rem;font-size:.88rem;line-height:1.3}
.stat b{display:block;font:900 1.8rem 'Nunito Sans',sans-serif;color:#0b4c58}
@media(min-width:700px){.stat{font-size:1rem;padding:.9rem 1rem}}
.rdv{border:1px solid #dbe9e7;border-left:6px solid #45ad12;border-radius:14px;padding:1rem;margin-top:.9rem;background:#fff}
.rdv.past{border-left-color:#9fb8b5;background:#f9fcfc}
.rdv.cancelled{border-left-color:#9b2c2c;background:#fdf9f9}
.rdv h3 small{display:block;font:600 .95rem 'Inter',sans-serif;color:#3e5c68;margin-top:.15rem}
dl{margin:.7rem 0;display:grid;grid-template-columns:1fr;gap:.35rem}
dt{font-size:.85rem;font-weight:700;color:#3e5c68;text-transform:uppercase;letter-spacing:.03em}
dd{margin:0 0 .3rem;word-break:break-word}
.actions{display:flex;gap:.6rem;flex-wrap:wrap;margin-top:.7rem}
.week{margin-top:.9rem;border:1px solid #dbe9e7;border-radius:14px;overflow:hidden}
.week>summary{cursor:pointer;padding:.85rem 1rem;font:800 1.05rem 'Nunito Sans',sans-serif;color:#0b4c58;background:#f4fbfa}
.slot{display:flex;align-items:center;gap:.7rem;flex-wrap:wrap;justify-content:space-between;padding:.75rem 1rem;border-top:1px solid #dbe9e7}
.slot .what{flex:1;min-width:12rem}
.slot .what b{display:block}
.slot .what span{font-size:.9rem;color:#3e5c68}
.chip{display:inline-block;border-radius:999px;padding:.25rem .75rem;font-weight:800;font-size:.85rem;white-space:nowrap}
.chip.free{background:#e8f5f3;color:#2f840f}
.chip.booked{background:#0b4c58;color:#fff}
.chip.blocked{background:#e9eded;color:#3e5c68}
.row{display:flex;gap:.8rem;align-items:center;justify-content:space-between;flex-wrap:wrap;border:1px solid #dbe9e7;border-radius:14px;padding:.8rem 1rem;margin-top:.7rem}
.row .what{flex:1;min-width:12rem}
.muted{color:#3e5c68;font-size:.95rem}
details.more>summary{cursor:pointer;font:800 1.15rem 'Nunito Sans',sans-serif;color:#0b4c58}
.login{max-width:26rem;margin:3rem auto}
.login img{height:90px;display:block;margin:0 auto 1rem}
hr{border:0;border-top:1px solid #dbe9e7;margin:1.4rem 0}
@media(min-width:700px){.top h1{font-size:1.5rem}.top .btn{font-size:1rem;padding:.4rem 1rem}.grid2{grid-template-columns:1fr 1fr}dl{grid-template-columns:11rem 1fr}dt{padding-top:.1rem}dd{margin:0}}
CSS;
}

function adm_page_start(string $title, bool $nav = false): void
{
    adm_send_headers();
    echo '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow, noarchive">'
        . '<meta name="theme-color" content="#0b4c58">'
        . '<title>' . adm_h($title) . '</title><style>' . adm_css() . '</style></head><body>';
    if ($nav) {
        echo '<header class="top"><div class="top-in">'
            . '<img src="/image/logo-192.png" alt="EDAME" width="66" height="52">'
            . '<div class="grow"><h1>Mes rendez-vous</h1><div class="sub">Espace de Delphine</div></div>'
            . '<form method="post" action="' . adm_h(adm_self_url()) . '">' . adm_csrf_field()
            . '<input type="hidden" name="action" value="logout"><button class="btn alt small" type="submit">Déconnexion</button></form>'
            . '</div></header>'
            . '<div class="navbar"><nav class="nav" aria-label="Sections">'
            . '<a href="#rdv">Rendez-vous</a><a href="#planning">Bloquer un créneau</a><a href="#journee">Journée</a>'
            . '<a href="#periode">Congés</a><a href="#blocages">Blocages</a><a href="#ajouter">Ajouter un RDV</a></nav></div>';
    }
    echo '<main>';
}

function adm_page_end(): void
{
    echo '</main></body></html>';
}

function adm_flash_html(): void
{
    if (!empty($_SESSION['flash'])) {
        [$t, $m] = $_SESSION['flash'];
        unset($_SESSION['flash']);
        echo '<div class="alert ' . ($t === 'ok' ? 'ok' : 'err') . '" role="status">' . adm_h((string) $m) . '</div>';
    }
}

function adm_view_login(?string $unconfigured = null): void
{
    adm_page_start('Connexion — administration EDAME');
    echo '<div class="login card"><img src="/image/logo-192.png" alt="EDAME" width="115" height="90">';
    echo '<h1 style="text-align:center">Administration des rendez-vous</h1>';
    if ($unconfigured !== null) {
        echo '<p class="alert err" style="margin-top:1rem">' . adm_h($unconfigured) . '</p>';
    } else {
        echo '<p class="lead" style="text-align:center">Connectez-vous avec votre mot de passe.</p>';
        adm_flash_html();
        echo '<form method="post" action="' . adm_h(adm_self_url()) . '">' . adm_csrf_field()
            . '<input type="hidden" name="action" value="login">'
            . '<label for="password">Mot de passe</label>'
            . '<input id="password" name="password" type="password" autocomplete="current-password" required autofocus maxlength="200">'
            . '<p><button class="btn block" type="submit">Se connecter</button></p></form>';
    }
    echo '</div>';
    adm_page_end();
}

function adm_booking_card(array $b, string $kind): void
{
    $date = adm_booking_date($b);
    $label = adm_booking_label($b);
    $name = trim(($b['parent_prenom'] ?? '') . ' ' . ($b['parent_nom'] ?? ''));
    $child = trim(($b['enfant_prenom'] ?? '') . (($b['enfant_age'] ?? '') !== '' ? ' (' . $b['enfant_age'] . ')' : ''));
    $isAdmin = ($b['source'] ?? '') === 'admin';
    echo '<article class="rdv ' . adm_h($kind) . '"><h3>' . adm_h(adm_date_fr($date)) . '<small>' . adm_h($label) . '</small></h3><dl>';
    echo '<dt>Famille</dt><dd>' . adm_h($name) . '</dd>';
    if ($child !== '') {
        echo '<dt>Enfant</dt><dd>' . adm_h($child) . '</dd>';
    }
    $tel = (string) ($b['telephone'] ?? '');
    echo '<dt>Téléphone</dt><dd>' . ($tel !== '' ? '<a href="tel:' . adm_h(preg_replace('/[^0-9+]/', '', $tel)) . '">' . adm_h($tel) . '</a>' : '—') . '</dd>';
    $mail = (string) ($b['email'] ?? '');
    echo '<dt>E-mail</dt><dd>' . ($mail !== '' ? '<a href="mailto:' . adm_h($mail) . '">' . adm_h($mail) . '</a>' : '—') . '</dd>';
    echo '<dt>Adresse (à domicile)</dt><dd>' . (($b['adresse_domicile'] ?? '') !== '' ? adm_h((string) $b['adresse_domicile']) : '—') . '</dd>';
    echo '<dt>Nouveau bénéficiaire</dt><dd>' . ($isAdmin ? 'Non précisé' : 'Oui (case cochée)') . '</dd>';
    echo '<dt>Message</dt><dd>' . (($b['motif'] ?? '') !== '' ? adm_h((string) $b['motif']) : '—') . '</dd>';
    echo '<dt>Prise</dt><dd>' . ($isAdmin ? 'Ajouté par vous (téléphone)' : 'En ligne') . (($b['created_at'] ?? '') !== '' ? ', le ' . adm_h(adm_date_fr(substr((string) $b['created_at'], 0, 10))) : '') . '</dd>';
    if ($kind === 'cancelled') {
        echo '<dt>Annulé</dt><dd>' . adm_h(adm_date_fr(substr((string) ($b['cancelled_at'] ?? ''), 0, 10))) . (($b['cancelled_by'] ?? '') === 'admin' ? ' (par vous)' : ' (par la famille)') . '</dd>';
    }
    echo '</dl>';
    if ($kind === 'upcoming') {
        echo '<div class="actions"><a class="btn danger small" href="' . adm_h(adm_self_url()) . '?annuler=' . adm_h((string) $b['id']) . '">Annuler ce rendez-vous</a></div>';
    }
    echo '</article>';
}

function adm_view_cancel_confirm(string $id): void
{
    $found = null;
    foreach (adm_read_bookings() as $b) {
        if (($b['id'] ?? '') === $id && ($b['status'] ?? 'active') !== 'cancelled') {
            $found = $b;
        }
    }
    adm_page_start('Annuler un rendez-vous — administration EDAME', true);
    if ($found === null) {
        echo '<section class="card"><h2>Rendez-vous introuvable</h2><p><a class="btn" href="' . adm_h(adm_self_url()) . '">Retour</a></p></section>';
        adm_page_end();
        return;
    }
    $hasMail = filter_var((string) ($found['email'] ?? ''), FILTER_VALIDATE_EMAIL) !== false;
    echo '<section class="card"><h2>Annuler ce rendez-vous ?</h2>';
    adm_booking_card($found, 'cancelled-preview');
    echo '<form method="post" action="' . adm_h(adm_self_url()) . '">' . adm_csrf_field()
        . '<input type="hidden" name="action" value="cancel"><input type="hidden" name="booking_id" value="' . adm_h((string) $found['id']) . '">';
    if ($hasMail) {
        echo '<label style="display:flex;gap:.7rem;align-items:center;font-weight:600"><input type="checkbox" name="notify_family" value="1" checked style="width:26px;height:26px"> Prévenir la famille par e-mail (' . adm_h((string) $found['email']) . ')</label>';
    } else {
        echo '<p class="muted">Pas d’adresse e-mail pour cette famille : pensez à la prévenir par téléphone.</p>';
    }
    echo '<p class="muted">Le créneau sera de nouveau proposé en ligne. Vous recevrez aussi un e-mail de confirmation d’annulation.</p>'
        . '<div class="actions"><button class="btn danger solid" type="submit">Oui, annuler ce rendez-vous</button>'
        . '<a class="btn alt" href="' . adm_h(adm_self_url()) . '#rdv">Non, le garder</a></div></form></section>';
    adm_page_end();
}

function adm_view_dashboard(): void
{
    $today = adm_today();
    $all = adm_read_bookings();
    $blocked = rdv_blocked_state();

    $upcoming = $recent = $cancelled = [];
    $activeBySlot = [];
    $pastLimit = rdv_now()->modify('-45 days')->format('Y-m-d');
    foreach ($all as $b) {
        $date = adm_booking_date($b);
        if (($b['status'] ?? 'active') === 'cancelled') {
            if ($date >= $pastLimit) {
                $cancelled[] = $b;
            }
            continue;
        }
        $activeBySlot[(string) ($b['slot_id'] ?? '')] = $b;
        if ($date >= $today) {
            $upcoming[] = $b;
        } elseif ($date >= $pastLimit) {
            $recent[] = $b;
        }
    }
    $cmp = static fn (array $a, array $b): int => [adm_booking_date($a), adm_booking_start($a)] <=> [adm_booking_date($b), adm_booking_start($b)];
    usort($upcoming, $cmp);
    usort($recent, static fn ($a, $b) => $cmp($b, $a));
    usort($cancelled, static fn ($a, $b) => $cmp($b, $a));

    $planning = adm_planning($activeBySlot, $blocked, ADM_PLANNING_WEEKS);
    $freeSlots = array_values(array_filter($planning, static fn ($s) => $s['status'] === 'free'));

    adm_page_start('Mes rendez-vous — administration EDAME', true);
    adm_flash_html();

    $next = $upcoming[0] ?? null;
    echo '<section class="card"><div class="stats">'
        . '<div class="stat"><b>' . count($upcoming) . '</b>rendez-vous à venir</div>'
        . '<div class="stat"><b>' . count($freeSlots) . '</b>créneaux libres <small>(12 sem.)</small></div>'
        . '<div class="stat"><b>' . (count($blocked['dates']) + count($blocked['slots']) + count($blocked['ranges'])) . '</b>blocage(s) en cours</div>'
        . '</div>';
    if ($next) {
        echo '<p class="lead" style="margin-bottom:0">Prochain : <strong>' . adm_h(adm_date_fr(adm_booking_date($next))) . ', ' . adm_h(adm_booking_label($next)) . '</strong>'
            . ' — ' . adm_h(trim(($next['parent_prenom'] ?? '') . ' ' . ($next['parent_nom'] ?? ''))) . '</p>';
    }
    echo '</section>';

    // Rendez-vous
    echo '<section class="card" id="rdv"><h2>Rendez-vous à venir</h2>';
    if (!$upcoming) {
        echo '<p class="lead">Aucun rendez-vous à venir pour le moment.</p>';
    }
    foreach ($upcoming as $b) {
        adm_booking_card($b, 'upcoming');
    }
    if ($recent || $cancelled) {
        echo '<hr><details class="more"><summary>Rendez-vous récents passés (' . count($recent) . ') et annulés (' . count($cancelled) . ')</summary>';
        if ($recent) {
            echo '<h3 style="margin-top:1rem">Passés (45 derniers jours)</h3>';
            foreach ($recent as $b) {
                adm_booking_card($b, 'past');
            }
        }
        if ($cancelled) {
            echo '<h3 style="margin-top:1.4rem">Annulés</h3>';
            foreach ($cancelled as $b) {
                adm_booking_card($b, 'cancelled');
            }
        }
        echo '</details>';
    }
    echo '</section>';

    // Planning : bloquer / débloquer un créneau précis
    echo '<section class="card" id="planning"><h2>Bloquer un créneau précis</h2>'
        . '<p class="lead">Touchez « Bloquer » en face du créneau à retirer de la réservation en ligne. Un créneau bloqué ne peut plus être réservé par les familles.</p>';
    $weeks = [];
    foreach ($planning as $s) {
        $weeks[$s['week']][] = $s;
    }
    $i = 0;
    foreach ($weeks as $monday => $slots) {
        echo '<details class="week"' . ($i++ < 2 ? ' open' : '') . '><summary>Semaine du ' . adm_h(adm_date_fr($monday, false)) . '</summary>';
        foreach ($slots as $s) {
            $st = $s['status'];
            echo '<div class="slot"><div class="what"><b>' . adm_h(adm_date_fr($s['date'], false)) . ' — ' . adm_h($s['start'] . ' à ' . $s['end']) . '</b>';
            if ($st === 'booked') {
                $bk = $s['booking'];
                echo '<span>' . adm_h(trim(($bk['parent_prenom'] ?? '') . ' ' . ($bk['parent_nom'] ?? ''))) . '</span>';
            } elseif ($st === 'free' && !$s['public']) {
                echo '<span>Non proposé en ligne (moins de ' . (int) rdv_config()['min_days_ahead'] . ' jours)</span>';
            } elseif ($st === 'holiday') {
                echo '<span>Jour férié : jamais proposé</span>';
            } elseif ($st === 'day' || $st === 'range') {
                echo '<span>' . ($st === 'range' ? 'Période bloquée' : 'Journée bloquée') . ' (voir « Blocages en cours »)</span>';
            }
            echo '</div>';
            switch ($st) {
                case 'free':
                    echo '<span class="chip free">Libre</span><form method="post" action="' . adm_h(adm_self_url()) . '">' . adm_csrf_field()
                        . '<input type="hidden" name="action" value="block_slot"><input type="hidden" name="slot_id" value="' . adm_h($s['id']) . '">'
                        . '<button class="btn alt small" type="submit">Bloquer</button></form>';
                    break;
                case 'booked':
                    echo '<span class="chip booked">Réservé</span>';
                    break;
                case 'slot':
                    echo '<span class="chip blocked">Bloqué</span><form method="post" action="' . adm_h(adm_self_url()) . '">' . adm_csrf_field()
                        . '<input type="hidden" name="action" value="unblock_slot"><input type="hidden" name="slot_id" value="' . adm_h($s['id']) . '">'
                        . '<button class="btn small" type="submit">Débloquer</button></form>';
                    break;
                case 'holiday':
                    echo '<span class="chip blocked">Férié</span>';
                    break;
                default:
                    echo '<span class="chip blocked">Bloqué</span>';
            }
            echo '</div>';
        }
        echo '</details>';
    }
    if (!$weeks) {
        echo '<p class="muted">Aucun créneau dans les prochaines semaines.</p>';
    }
    echo '</section>';

    // Journée
    echo '<section class="card" id="journee"><h2>Bloquer une journée entière</h2>'
        . '<p class="lead">Aucun créneau de ce jour ne sera proposé.</p>'
        . '<form method="post" action="' . adm_h(adm_self_url()) . '">' . adm_csrf_field() . '<input type="hidden" name="action" value="block_day">'
        . '<label for="day">Date</label><input id="day" type="date" name="date" required min="' . adm_h($today) . '">'
        . '<p><button class="btn block" type="submit">Bloquer cette journée</button></p></form></section>';

    // Période
    echo '<section class="card" id="periode"><h2>Bloquer une période (congés)</h2>'
        . '<p class="lead">Tous les créneaux du premier au dernier jour inclus sont retirés.</p>'
        . '<form method="post" action="' . adm_h(adm_self_url()) . '">' . adm_csrf_field() . '<input type="hidden" name="action" value="block_range">'
        . '<div class="grid2"><div><label for="from">Du</label><input id="from" type="date" name="from" required min="' . adm_h($today) . '"></div>'
        . '<div><label for="to">Au (inclus)</label><input id="to" type="date" name="to" required min="' . adm_h($today) . '"></div></div>'
        . '<label for="note">Motif (facultatif, pour vous)</label><input id="note" type="text" name="note" maxlength="80" placeholder="Ex. vacances de Noël">'
        . '<p><button class="btn block" type="submit">Bloquer cette période</button></p></form></section>';

    // Blocages en cours
    echo '<section class="card" id="blocages"><h2>Blocages en cours</h2>';
    $any = false;
    $dates = array_filter($blocked['dates'], static fn ($d) => $d >= $today);
    sort($dates);
    foreach ($blocked['ranges'] as $r) {
        if ($r['to'] < $today) {
            continue;
        }
        $any = true;
        echo '<div class="row"><div class="what"><b>Période : du ' . adm_h(adm_date_fr($r['from'])) . ' au ' . adm_h(adm_date_fr($r['to'])) . '</b>'
            . (($r['note'] ?? '') !== '' ? '<br><span class="muted">' . adm_h((string) $r['note']) . '</span>' : '') . '</div>'
            . '<form method="post" action="' . adm_h(adm_self_url()) . '">' . adm_csrf_field() . '<input type="hidden" name="action" value="unblock_range">'
            . '<input type="hidden" name="range_id" value="' . adm_h(adm_range_id($r)) . '"><button class="btn small" type="submit">Débloquer</button></form></div>';
    }
    foreach ($dates as $d) {
        $any = true;
        echo '<div class="row"><div class="what"><b>Journée : ' . adm_h(adm_date_fr($d)) . '</b></div>'
            . '<form method="post" action="' . adm_h(adm_self_url()) . '">' . adm_csrf_field() . '<input type="hidden" name="action" value="unblock_day">'
            . '<input type="hidden" name="date" value="' . adm_h($d) . '"><button class="btn small" type="submit">Débloquer</button></form></div>';
    }
    $slotsB = array_filter($blocked['slots'], static fn ($e) => substr((string) $e['slot_id'], 0, 10) >= $today);
    usort($slotsB, static fn ($a, $b) => strcmp((string) $a['slot_id'], (string) $b['slot_id']));
    foreach ($slotsB as $e) {
        $any = true;
        $slot = rdv_slot_by_id((string) $e['slot_id']);
        echo '<div class="row"><div class="what"><b>Créneau : ' . adm_h(adm_date_fr(substr((string) $e['slot_id'], 0, 10))) . '</b><br><span class="muted">'
            . adm_h($slot['label'] ?? (string) $e['slot_id']) . '</span></div>'
            . '<form method="post" action="' . adm_h(adm_self_url()) . '">' . adm_csrf_field() . '<input type="hidden" name="action" value="unblock_slot">'
            . '<input type="hidden" name="slot_id" value="' . adm_h((string) $e['slot_id']) . '"><button class="btn small" type="submit">Débloquer</button></form></div>';
    }
    if (!$any) {
        echo '<p class="lead">Aucun blocage en cours : tous les créneaux du planning sont proposés.</p>';
    }
    echo '<p class="muted" style="margin-top:1rem">Les jours fériés sont toujours bloqués automatiquement.</p></section>';

    // Ajout manuel
    echo '<section class="card" id="ajouter"><h2>Ajouter un rendez-vous pris par téléphone</h2>'
        . '<p class="lead">Le créneau choisi est aussitôt retiré de la réservation en ligne. Aucun e-mail n’est envoyé.</p>';
    if (!$freeSlots) {
        echo '<p class="muted">Aucun créneau libre dans les 12 prochaines semaines.</p>';
    } else {
        echo '<form method="post" action="' . adm_h(adm_self_url()) . '">' . adm_csrf_field() . '<input type="hidden" name="action" value="manual_booking">'
            . '<label for="m_slot">Créneau</label><select id="m_slot" name="slot_id" required><option value="">— Choisir —</option>';
        foreach ($freeSlots as $s) {
            echo '<option value="' . adm_h($s['id']) . '">' . adm_h(adm_date_fr($s['date']) . ' — ' . $s['start'] . ' à ' . $s['end']) . '</option>';
        }
        echo '</select><div class="grid2"><div><label for="m_prenom">Prénom</label><input id="m_prenom" name="prenom" type="text" maxlength="120" autocomplete="off"></div>'
            . '<div><label for="m_nom">Nom *</label><input id="m_nom" name="nom" type="text" required maxlength="120" autocomplete="off"></div>'
            . '<div><label for="m_tel">Téléphone</label><input id="m_tel" name="telephone" type="tel" maxlength="40" autocomplete="off"></div>'
            . '<div><label for="m_mail">E-mail</label><input id="m_mail" name="email" type="email" maxlength="200" autocomplete="off"></div></div>'
            . '<label for="m_addr">Adresse du rendez-vous</label><input id="m_addr" name="adresse" type="text" maxlength="500" autocomplete="off">'
            . '<label for="m_note">Note</label><textarea id="m_note" name="note" maxlength="500"></textarea>'
            . '<p><button class="btn block" type="submit">Ajouter ce rendez-vous</button></p></form>';
    }
    echo '</section>';
    echo '<p class="siteLink"><a href="/">← Retour au site EDAME</a></p>';
    adm_page_end();
}

/* ------------------------------------------------------------------ routage */

try {
    adm_start_session();
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if (adm_password_hash() === '') {
        http_response_code(503);
        adm_view_login('L’administration n’est pas encore configurée (mot de passe manquant sur le serveur).');
        exit;
    }

    if ($method === 'POST') {
        if (!adm_csrf_ok()) {
            http_response_code(403);
            adm_page_start('Session expirée — administration EDAME');
            echo '<section class="card"><h2>Session expirée</h2><p>Par sécurité, l’action n’a pas été effectuée. Rechargez la page et recommencez.</p>'
                . '<p><a class="btn" href="' . adm_h(adm_self_url()) . '">Recharger</a></p></section>';
            adm_page_end();
            exit;
        }
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'login') {
            adm_action_login();
        }
        if (!adm_logged_in()) {
            adm_flash('err', 'Votre session a expiré. Reconnectez-vous.');
            adm_redirect();
        }
        match ($action) {
            'logout' => adm_action_logout(),
            'cancel' => adm_action_cancel(),
            'block_slot' => adm_action_block_slot(),
            'unblock_slot' => adm_action_unblock_slot(),
            'block_day' => adm_action_block_day(),
            'unblock_day' => adm_action_unblock_day(),
            'block_range' => adm_action_block_range(),
            'unblock_range' => adm_action_unblock_range(),
            'manual_booking' => adm_action_manual_booking(),
            default => adm_redirect(),
        };
        adm_redirect();
    }

    if ($method !== 'GET' && $method !== 'HEAD') {
        http_response_code(405);
        exit;
    }
    if (!adm_logged_in()) {
        adm_view_login();
        exit;
    }
    if (isset($_GET['annuler'])) {
        adm_view_cancel_confirm(preg_replace('/[^a-f0-9]/', '', (string) $_GET['annuler']) ?? '');
        exit;
    }
    adm_view_dashboard();
} catch (Throwable $e) {
    error_log('rdv-admin: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
        adm_send_headers();
    }
    echo '<p>Une erreur est survenue. Réessayez dans un instant.</p>';
}
