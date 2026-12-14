<?php
/**
 * Konfigurasi aplikasi.
 * Sesuaikan nilai di bawah ini dengan lingkungan XAMPP Anda.
 */

// --- Database (default XAMPP: user root tanpa password) ---
define('DB_HOST', 'localhost');
define('DB_NAME', 'presensi_wajah');
define('DB_USER', 'root');
define('DB_PASS', '');

// Hanya untuk pengujian otomatis (SQLite). Biarkan kosong pada pemakaian normal.
define('DB_DSN_OVERRIDE', getenv('PRESENSI_DSN') ?: '');   // isi password MySQL Anda

// --- Aplikasi ---
define('APP_NAME', 'Presensi ITH');

// Alamat dasar aplikasi. Dideteksi OTOMATIS dari lokasi folder proyek terhadap htdocs:
//   C:\xampp\htdocs\presensi_admin  ->  '/presensi_admin'
//   C:\xampp\htdocs  (langsung di root) ->  ''
// Isi manual HANYA jika deteksi otomatis salah, misalnya '/presensi_admin'. Kosongkan ('') untuk otomatis.
const BASE_URL_MANUAL = '';

(function () {
    if (BASE_URL_MANUAL !== '') {
        define('BASE_URL', '/' . trim(BASE_URL_MANUAL, '/'));
        return;
    }
    $norm = function (string $p): string {
        return rtrim(str_replace('\\', '/', $p), '/');
    };
    $proyek = $norm((string)realpath(dirname(__DIR__)));
    $doc    = $norm((string)realpath($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $base   = '';
    if ($doc !== '' && stripos($proyek, $doc) === 0) {
        $base = substr($proyek, strlen($doc));
    }
    define('BASE_URL', $base === '' ? '' : '/' . trim($base, '/'));
})();

// Zona waktu institusi (WIB) dan offset yang sama untuk MySQL. Dapat diubah Super Admin di menu Konfigurasi.
define('APP_TIMEZONE', 'Asia/Jakarta');
define('APP_TZ_OFFSET', '+07:00');

// Sesi login berakhir bila tidak aktif selama 30 menit
define('SESSION_TIMEOUT', 1800);

// Pembatasan login gagal: maksimal percobaan dalam jendela waktu (menit)
define('LOGIN_MAX_ATTEMPTS', 5);
define('LOGIN_WINDOW_MINUTES', 15);

// Tampilkan error PHP saat pengembangan (ubah ke false pada produksi)
define('APP_DEBUG', true);
if (APP_DEBUG) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
}
