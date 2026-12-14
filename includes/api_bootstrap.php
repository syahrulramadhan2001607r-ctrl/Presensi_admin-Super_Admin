<?php
/**
 * Bootstrap khusus endpoint API (tanpa session & tanpa tampilan HTML).
 * Autentikasi memakai token perangkat: header "Authorization: Bearer <token>"
 * atau "X-Device-Token: <token>".
 */
require_once __DIR__ . '/../config/config.php';

date_default_timezone_set(APP_TIMEZONE);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/migrasi.php';
require_once __DIR__ . '/absensi_service.php';

migrasi_otomatis();
apply_timezone();

/** Kirim respons JSON lalu hentikan eksekusi. */
function api_out(int $code, array $data): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
