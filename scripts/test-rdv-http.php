<?php
declare(strict_types=1);

/**
 * Tests HTTP via php -S (lancer le serveur avant : php -S 127.0.0.1:8765 -t public)
 */

$base = 'http://127.0.0.1:8765';

function http_get(string $url): array
{
    $ctx = stream_context_create(['http' => ['ignore_errors' => true]]);
    $body = file_get_contents($url, false, $ctx);
    $code = 0;
    if (isset($http_response_header[0]) && preg_match('/\d{3}/', $http_response_header[0], $m)) {
        $code = (int) $m[0];
    }
    return [$code, $body];
}

function http_post(string $url, array $fields): array
{
    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query($fields),
            'ignore_errors' => true,
        ],
    ]);
    $body = file_get_contents($url, false, $ctx);
    $code = 0;
    if (isset($http_response_header[0]) && preg_match('/\d{3}/', $http_response_header[0], $m)) {
        $code = (int) $m[0];
    }
    return [$code, json_decode($body ?: '{}', true) ?? []];
}

$failures = 0;
function ok(bool $c, string $m): void
{
    global $failures;
    echo ($c ? 'OK' : 'FAIL') . ": $m\n";
    if (!$c) {
        $failures++;
    }
}

[$c, $slotsBody] = http_get("$base/api/rdv-slots.php");
$slots = json_decode($slotsBody ?: '', true);
ok($c === 200 && ($slots['ok'] ?? false), 'GET slots');
$slotId = $slots['slots'][0]['id'] ?? '';
ok($slotId !== '', 'au moins un créneau');

$bookUrl = "$base/api/rdv-book.php";

[$c2, $r2] = http_post($bookUrl, [
    'slot_id' => $slotId,
    'form_started_at' => time() - 10,
    'parent_nom' => 'Test',
    'parent_prenom' => 'Jean',
    'enfant_prenom' => 'Léa',
    'enfant_age' => '8 ans',
    'telephone' => '0600000000',
    'email' => 'test@example.com',
    'adresse_domicile' => '1 rue Test, 59000 Lille',
    'motif' => 'Premier contact',
    'rgpd_consent' => '1',
]);
ok($c2 === 400 && ($r2['error'] ?? '') === 'not_new_beneficiary', 'refus sans nouveau bénéficiaire');

$payload = [
    'slot_id' => $slotId,
    'form_started_at' => time() - 10,
    'parent_nom' => 'Test',
    'parent_prenom' => 'Jean',
    'enfant_prenom' => 'Léa',
    'enfant_age' => '8 ans',
    'telephone' => '0600000000',
    'email' => 'test@example.com',
    'adresse_domicile' => '1 rue Test, 59000 Lille',
    'motif' => 'Premier contact',
    'nouveau_beneficiaire' => '1',
    'rgpd_consent' => '1',
];

[$c3, $r3] = http_post($bookUrl, $payload);
ok($c3 === 200 && ($r3['ok'] ?? false), 'première réservation');

[$c4, $r4] = http_post($bookUrl, $payload);
ok($c4 === 409 && in_array($r4['error'] ?? '', ['slot_taken', 'slot_unavailable'], true), 'refus double réservation');

exit($failures === 0 ? 0 : 1);