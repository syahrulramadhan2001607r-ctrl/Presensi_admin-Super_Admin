<?php
// Hanya untuk pengujian otomatis (SQLite) lewat variabel lingkungan PRESENSI_DSN; kosong pada pemakaian normal.
if (!defined('DB_DSN_OVERRIDE')) {
    define('DB_DSN_OVERRIDE', getenv('PRESENSI_DSN') ?: '');
}

/**
 * Koneksi database (PDO, prepared statement). MySQL/MariaDB (XAMPP); SQLite hanya untuk pengujian otomatis.
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        try {
            $dsn = DB_DSN_OVERRIDE !== '' ? DB_DSN_OVERRIDE : 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
            $pdo = new PDO(
                $dsn,
                DB_DSN_OVERRIDE !== '' ? null : DB_USER,
                DB_DSN_OVERRIDE !== '' ? null : DB_PASS,
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]
            );
            if (db_driver($pdo) === 'mysql') {
                $pdo->exec("SET time_zone = '" . APP_TZ_OFFSET . "'");
            } else {
                $pdo->exec('PRAGMA foreign_keys = ON');
            }
        } catch (PDOException $e) {
            http_response_code(500);
            if (defined('API_MODE')) {
                header('Content-Type: application/json; charset=utf-8');
                exit(json_encode(['status' => 'server_error']));
            }
            $detail = APP_DEBUG ? '<br><small>' . htmlspecialchars($e->getMessage()) . '</small>' : '';
            exit('<h3>Koneksi database gagal</h3><p>Pastikan MySQL di XAMPP sudah Start dan file '
                . '<code>database.sql</code> sudah diimpor lewat phpMyAdmin.' . $detail . '</p>');
        }
    }
    return $pdo;
}

function db_driver(?PDO $pdo = null): string
{
    return ($pdo ?? db())->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'sqlite' : 'mysql';
}

/** Eksekusi query ber-parameter dan kembalikan statement. */
function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}
