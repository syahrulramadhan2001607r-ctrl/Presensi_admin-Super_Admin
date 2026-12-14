<?php
/**
 * Backup database ke berkas .sql (struktur + data), dapat diimpor ulang lewat phpMyAdmin / mysql.
 * Mendukung MySQL/MariaDB (produksi) dan SQLite (pengujian).
 */

function backup_daftar_tabel(): array
{
    if (db_driver() === 'sqlite') {
        return q("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    }
    return q('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
}

function backup_nilai($v): string
{
    if ($v === null) {
        return 'NULL';
    }
    return db()->quote((string)$v);
}

/** Tulis dump ke $out (resource). $kecuali = tabel yang dilewati (data sementara). */
function backup_tulis($out, array $kecuali = []): array
{
    $mysql = db_driver() === 'mysql';
    $ringkas = [];
    fwrite($out, "-- Backup " . APP_NAME . "\n-- Dibuat: " . date('Y-m-d H:i:s') . ' ' . date_default_timezone_get() . "\n-- Impor lewat phpMyAdmin (tab Impor) atau: mysql -u USER -p NAMA_DB < berkas.sql\n\n");
    fwrite($out, "SET NAMES utf8mb4;\n" . ($mysql ? "SET FOREIGN_KEY_CHECKS=0;\n" : '') . "\n");
    foreach (backup_daftar_tabel() as $t) {
        if (in_array($t, $kecuali, true)) {
            continue;
        }
        $id = '`' . str_replace('`', '', $t) . '`';
        if ($mysql) {
            $ddl = q('SHOW CREATE TABLE ' . $id)->fetch(PDO::FETCH_NUM)[1];
        } else {
            $ddl = q("SELECT sql FROM sqlite_master WHERE type='table' AND name = ?", [$t])->fetchColumn();
        }
        fwrite($out, "DROP TABLE IF EXISTS $id;\n$ddl;\n\n");
        $stmt = db()->query('SELECT * FROM ' . $id);
        $n = 0;
        $batch = [];
        $kolom = null;
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($kolom === null) {
                $kolom = '(`' . implode('`,`', array_keys($r)) . '`)';
            }
            $batch[] = '(' . implode(',', array_map('backup_nilai', array_values($r))) . ')';
            $n++;
            if (count($batch) >= 200) {
                fwrite($out, "INSERT INTO $id $kolom VALUES\n" . implode(",\n", $batch) . ";\n");
                $batch = [];
            }
        }
        if ($batch) {
            fwrite($out, "INSERT INTO $id $kolom VALUES\n" . implode(",\n", $batch) . ";\n");
        }
        fwrite($out, "\n");
        $ringkas[$t] = $n;
    }
    if ($mysql) {
        fwrite($out, "SET FOREIGN_KEY_CHECKS=1;\n");
    }
    return $ringkas;
}
