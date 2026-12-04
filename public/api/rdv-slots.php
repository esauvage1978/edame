<?php
declare(strict_types=1);

require __DIR__ . '/rdv-common.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    rdv_json_response(['ok' => false, 'error' => 'method_not_allowed'], 405);
}

try {
    $cfg = rdv_config();
    $slots = rdv_generate_available_slots();
    rdv_json_response([
        'ok' => true,
        'timezone' => $cfg['timezone'],
        'min_days_ahead' => (int) $cfg['min_days_ahead'],
        'weeks_ahead' => (int) $cfg['weeks_ahead'],
        'price_eur' => (int) $cfg['first_appointment_price_eur'],
        'generated_at' => rdv_now()->format(DateTimeInterface::ATOM),
        'slots' => $slots,
    ]);
} catch (Throwable $e) {
    rdv_json_response(['ok' => false, 'error' => 'server_error'], 500);
}