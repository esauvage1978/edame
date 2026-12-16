<?php
declare(strict_types=1);

/**
 * Relais formulaire contact → Webhooky (JSON).
 * Évite le blocage CORS du navigateur (origine https://… → webhooky.builders).
 */
// URL Webhooky : variable d'environnement CONTACT_WEBHOOK_URL, sinon contact-webhook-config.php
// (non versionné, voir contact-webhook-config.example.php). Aucun secret dans le dépôt.
$webhookConfig = __DIR__ . '/contact-webhook-config.php';
$webhookUrl = getenv('CONTACT_WEBHOOK_URL') ?: (is_file($webhookConfig) ? (string) ((require $webhookConfig)['webhook_url'] ?? '') : '');

/* --- Stockage local AVANT tout transfert (16/12/2026) ---
 * Chaque soumission est écrite en JSON Lines AVANT l'anti-robot et AVANT le transfert vers Webhooky.
 * Dossier hors racine web (/edame-store, à côté de site_static) si possible, sinon dossier protégé par .htaccess.
 * Ligne « recue » : id, horodatage, tous les champs reçus, IP, user agent, statut de transfert « en_attente ».
 * Ligne « resultat » (même id) : statut final (transmis, echec_transfert, spam_bloque, non_transmis) + détail.
 * Les soumissions bloquées par l'anti-robot sont conservées, marquées spam=true avec la raison.
 * Un échec de stockage n'empêche jamais le transfert (tout est encapsulé dans try/catch).
 */
$edameStoreId = bin2hex(random_bytes(8));

function edame_store_dir(): ?string
{
  static $dir = false;
  if ($dir !== false) {
    return $dir;
  }
  $dir = null;
  $outside = dirname(__DIR__) . '/edame-store';
  $inside = __DIR__ . '/_edame-store';
  try {
    if (!is_dir($outside)) {
      @mkdir($outside, 0750, true);
    }
    if (is_dir($outside) && is_writable($outside)) {
      $dir = $outside;
      return $dir;
    }
    if (!is_dir($inside)) {
      @mkdir($inside, 0750, true);
    }
    if (is_dir($inside) && is_writable($inside)) {
      if (!is_file($inside . '/.htaccess')) {
        @file_put_contents($inside . '/.htaccess', "Require all denied\nDeny from all\n");
      }
      $dir = $inside;
    }
  } catch (\Throwable $e) {
    $dir = null;
  }
  return $dir;
}

function edame_store_append(array $entry): bool
{
  try {
    $dir = edame_store_dir();
    if ($dir === null) {
      error_log('[contact-store] dossier de stockage indisponible');
      return false;
    }
    $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($line === false) {
      return false;
    }
    $ok = @file_put_contents($dir . '/contact-' . date('Y-m') . '.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
    if ($ok === false) {
      error_log('[contact-store] écriture impossible');
      return false;
    }
    return true;
  } catch (\Throwable $e) {
    error_log('[contact-store] ' . $e->getMessage());
    return false;
  }
}

function edame_store_result(string $status, array $extra = []): void
{
  global $edameStoreId;
  edame_store_append(array_merge([
    'id' => $edameStoreId,
    'etape' => 'resultat',
    'ts' => (new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))->format(DateTimeInterface::ATOM),
    'forward_status' => $status,
  ], $extra));
}

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(['ok' => false, 'error' => 'method_not_allowed']);
  exit;
}

$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > 65536) {
  http_response_code(413);
  echo json_encode(['ok' => false, 'error' => 'payload_too_large']);
  exit;
}

$data = json_decode($raw, true);
if (!is_array($data)) {
  edame_store_append([
    'id' => $edameStoreId,
    'etape' => 'recue',
    'ts' => (new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))->format(DateTimeInterface::ATOM),
    'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
    'user_agent' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
    'content_type' => (string) ($_SERVER['CONTENT_TYPE'] ?? ''),
    'fields' => [],
    'raw_body' => mb_strcut((string) $raw, 0, 20000, 'UTF-8'),
    'spam' => false,
    'forward_status' => 'non_transmis',
    'detail' => 'invalid_json',
  ]);
  http_response_code(400);
  echo json_encode(['ok' => false, 'error' => 'invalid_json']);
  exit;
}

edame_store_append([
  'id' => $edameStoreId,
  'etape' => 'recue',
  'ts' => (new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))->format(DateTimeInterface::ATOM),
  'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
  'user_agent' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
  'origin' => (string) ($_SERVER['HTTP_ORIGIN'] ?? ''),
  'fields' => $data,
  'spam' => false,
  'forward_status' => 'en_attente',
]);

/* --- Anti-robot (sans captcha ni clé, même logique que hfe-energie.fr / emmanuelsauvage.fr) ---
 * Honeypot, délai minimal de remplissage, POST direct sans horodatage, origine étrangère,
 * nom ou message en charabia, partie locale d'e-mail truffée de points.
 * Réponse = faux succès : le robot ne sait pas qu'il est filtré, rien n'est transmis à Webhooky.
 * Chaque rejet est tracé dans le journal d'erreurs PHP (logs IONOS) avec la raison,
 * pour repérer d'éventuels faux positifs.
 */
function edame_spam_reject(string $why): void
{
  edame_store_result('spam_bloque', ['spam' => true, 'spam_raison' => $why]);
  error_log('[contact-antispam] ' . $why . ' ip=' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
  http_response_code(200);
  echo json_encode(['ok' => true]);
  exit;
}

function edame_looks_gibberish(string $s): bool
{
  $s = trim($s);
  if ($s === '' || preg_match('/\s/u', $s)) {
    return false; // un texte humain contient des espaces
  }
  if (mb_strlen($s) < 12 || !preg_match('/^[A-Za-z]+$/', $s)) {
    return false;
  }
  $caseChanges = preg_match_all('/[a-z][A-Z]|[A-Z][a-z]/', $s);
  return $caseChanges >= (int) (mb_strlen($s) / 4); // ex. rPEZEZMpmNDnWYMRUOjUv
}

// Origine : un navigateur envoie Origin sur un fetch POST ; on refuse un autre site.
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin !== '' && !preg_match('#^https?://(www\.)?edame\.fr(:\d+)?$#i', $origin)
  && !preg_match('#^https?://(localhost|127\.0\.0\.1)(:\d+)?$#', $origin)) {
  edame_spam_reject('foreign origin: ' . $origin);
}

// Honeypot (champ hors écran que seul un robot remplit)
if (!empty($data['website'])) {
  edame_spam_reject('honeypot');
}

// Délai : form_ts posé à l'affichage du formulaire, fill_ms = durée de saisie
$formTs = (int) ($data['form_ts'] ?? 0);
$fillMs = (int) ($data['fill_ms'] ?? 0);
if ($formTs <= 0) {
  edame_spam_reject('no form_ts (POST direct ou ancienne page)');
}
if ($fillMs < 3000) {
  edame_spam_reject('too fast: ' . $fillMs . 'ms');
}

$spamName = is_string($data['name'] ?? null) ? $data['name'] : '';
$spamMessage = is_string($data['message'] ?? null) ? $data['message'] : '';
// Le message commence par « Profil : … / Commune : … » ajouté par la page : on teste le texte saisi (dernier bloc)
$spamMessageBody = preg_replace('/^(?:Profil|Commune) : .*\n/mu', '', $spamMessage) ?? $spamMessage;
if (edame_looks_gibberish($spamName) || edame_looks_gibberish($spamMessageBody)) {
  edame_spam_reject('gibberish name/message');
}
$spamEmail = is_string($data['email'] ?? null) ? $data['email'] : '';
if (preg_match('/^(.+?)@/', $spamEmail, $em) && substr_count($em[1], '.') >= 3) {
  edame_spam_reject('dotted email local part');
}

$allowedKeys = [
  'source',
  'objet',
  'objet_label',
  'profil',
  'commune',
  'name',
  'company',
  'email',
  'phone',
  'message',
  'submitted_at',
  'page',
];

$payload = [];
foreach ($allowedKeys as $k) {
  if (!array_key_exists($k, $data)) {
    continue;
  }
  $v = $data[$k];
  $payload[$k] = is_string($v) ? $v : (is_scalar($v) ? (string) $v : '');
}

$body = json_encode($payload, JSON_UNESCAPED_UNICODE);
if ($body === false) {
  edame_store_result('non_transmis', ['detail' => 'encode_failed']);
  http_response_code(400);
  echo json_encode(['ok' => false, 'error' => 'encode_failed']);
  exit;
}

if (!function_exists('curl_init')) {
  edame_store_result('non_transmis', ['detail' => 'curl_not_available']);
  http_response_code(500);
  echo json_encode(['ok' => false, 'error' => 'curl_not_available']);
  exit;
}

$ch = curl_init($webhookUrl);
curl_setopt_array($ch, [
  CURLOPT_POST => true,
  CURLOPT_POSTFIELDS => $body,
  CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_TIMEOUT => 25,
]);

curl_exec($ch);
$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$errno = curl_errno($ch);
curl_close($ch);

if ($errno !== 0 || $code < 200 || $code >= 300) {
  edame_store_result('echec_transfert', ['http' => $code, 'curl_errno' => $errno]);
  http_response_code(502);
  echo json_encode(['ok' => false, 'error' => 'upstream_error']);
  exit;
}

edame_store_result('transmis', ['http' => $code]);
echo json_encode(['ok' => true]);
