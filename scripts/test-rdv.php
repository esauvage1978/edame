<?php
declare(strict_types=1);

/**
 * Tests locaux de la logique RDV (sans serveur HTTP).
 * Usage : php scripts/test-rdv.php
 */

$root = dirname(__DIR__);
require $root . '/public/api/rdv-common.php';

$failures = 0;

function assert_true(bool $cond, string $msg): void
{
    global $failures;
    if (!$cond) {
        echo "FAIL: {$msg}\n";
        $failures++;
    } else {
        echo "OK: {$msg}\n";
    }
}

// Premier samedi du mois
$firstSat = new DateTimeImmutable('2026-01-03', rdv_tz()); // 3 jan 2026 = samedi, premier du mois
assert_true(rdv_is_first_saturday_of_month($firstSat), '3 jan 2026 est le premier samedi');
$secondSat = new DateTimeImmutable('2026-01-10', rdv_tz());
assert_true(!rdv_is_first_saturday_of_month($secondSat), '10 jan 2026 n’est pas le premier samedi');

$templates = rdv_slot_templates_for_date($firstSat);
assert_true(count($templates) === 1 && $templates[0]['id'] === '2026-01-03_sam1', 'créneau samedi sam1');

$monday = new DateTimeImmutable('2026-01-05', rdv_tz());
$monSlots = rdv_slot_templates_for_date($monday);
assert_true($monSlots[0]['start'] === '09:00' && $monSlots[0]['end'] === '10:30', 'lundi 9h-10h30');

$tuesday = new DateTimeImmutable('2026-01-06', rdv_tz());
assert_true(rdv_slot_templates_for_date($tuesday)[0]['start'] === '18:00', 'mardi 18h');

// Délai J+7 : les créneaux générés commencent au moins à minDate
$slots = rdv_generate_available_slots();
$cfg = rdv_config();
$minDate = rdv_now()->modify('+' . $cfg['min_days_ahead'] . ' days')->setTime(0, 0, 0);
foreach ($slots as $s) {
    $d = new DateTimeImmutable($s['date'], rdv_tz());
    assert_true($d >= $minDate, 'créneau ' . $s['id'] . ' >= J+7');
}

if (count($slots) > 0) {
    $testSlot = $slots[0];
    $bookPath = rdv_bookings_path();
    @unlink($bookPath);
    @unlink(rdv_rate_limit_path());

    $result1 = rdv_with_bookings_lock(function (array $data) use ($testSlot) {
        $data['bookings'][] = [
            'id' => 'test1',
            'slot_id' => $testSlot['id'],
            'slot' => $testSlot,
            'created_at' => rdv_now()->format(DateTimeInterface::ATOM),
        ];
        return ['ok' => true, 'data' => $data];
    });
    assert_true($result1['ok'] ?? false, 'première réservation simulée');

    $result2 = rdv_with_bookings_lock(function (array $data) use ($testSlot) {
        foreach ($data['bookings'] as $b) {
            if (($b['slot_id'] ?? '') === $testSlot['id']) {
                return ['ok' => false, 'error' => 'slot_taken'];
            }
        }
        return ['ok' => false, 'error' => 'should_not_happen'];
    });
    assert_true(($result2['error'] ?? '') === 'slot_taken', 'double réservation refusée');

    $available = rdv_generate_available_slots();
    $ids = array_column($available, 'id');
    assert_true(!in_array($testSlot['id'], $ids, true), 'créneau réservé absent de la liste');

    @unlink($bookPath);
}

$tok = rdv_cancel_token_create('testid', '2026-01-05_lun');
$verified = rdv_cancel_token_verify($tok);
assert_true($verified !== null && $verified['booking_id'] === 'testid', 'token annulation HMAC');
assert_true(rdv_cancel_token_verify('invalid') === null, 'token invalide refusé');

$ics = rdv_build_ics(
    ['id' => 'x', 'parent_prenom' => 'A', 'parent_nom' => 'B', 'enfant_prenom' => 'C', 'enfant_age' => '8', 'adresse_domicile' => 'Lille'],
    ['start_iso' => '2026-01-05T09:00:00+01:00', 'end_iso' => '2026-01-05T10:30:00+01:00']
);
assert_true(str_contains($ics, 'BEGIN:VCALENDAR'), 'génération ICS');

echo $failures === 0 ? "\nTous les tests RDV sont passés.\n" : "\n{$failures} échec(s).\n";
exit($failures === 0 ? 0 : 1);