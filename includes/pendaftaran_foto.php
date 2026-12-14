<?php
/**
 * Foto wajah pendaftar disimpan sementara di storage/pendaftaran/<id>-<kode>/ sampai admin menyetujui atau menolak,
 * lalu dihapus. Folder dilindungi .htaccess, dan namanya memuat kode acak dari rahasia server supaya tidak bisa
 * ditebak dari nomor pendaftaran walaupun .htaccess tidak aktif di server tertentu.
 */
require_once __DIR__ . '/ai_client.php';

function pendaftaran_foto_root(): string
{
    $storage = dirname(__DIR__) . '/storage';
    $d = $storage . '/pendaftaran';
    if (!is_dir($d)) {
        @mkdir($d, 0775, true);
    }
    $ht = $storage . '/.htaccess';
    if (is_dir($storage) && !is_file($ht)) {
        @file_put_contents($ht, "# Foto pendaftaran tidak boleh dibuka lewat browser\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    }
    return $d;
}

function pendaftaran_foto_dir(int $id): string
{
    $rahasia = (string)get_config('storage_rahasia', '');
    if ($rahasia === '') {
        $rahasia = bin2hex(random_bytes(24));
        set_config('storage_rahasia', $rahasia);
    }
    return pendaftaran_foto_root() . '/' . $id . '-' . substr(hash_hmac('sha256', (string)$id, $rahasia), 0, 24);
}

/** Simpan foto unggahan (hasil ai_ambil_foto). @return int jumlah foto tersimpan */
function pendaftaran_foto_simpan(int $id, array $foto): int
{
    $dir = pendaftaran_foto_dir($id);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        throw new RuntimeException('Folder foto tidak dapat dibuat: ' . $dir);
    }
    $n = 0;
    foreach ($foto as $f) {
        $ext = ($f['mime'] ?? '') === 'image/png' ? 'png' : 'jpg';
        $tujuan = $dir . '/' . ($n + 1) . '.' . $ext;
        if (@move_uploaded_file($f['path'], $tujuan) || @copy($f['path'], $tujuan)) {
            $n++;
        }
    }
    return $n;
}

/** Foto tersimpan dalam format yang dipakai ai_daftar(): path, nama, mime (urut 1,2,3...). */
function pendaftaran_foto_daftar(int $id): array
{
    $out = [];
    foreach (glob(pendaftaran_foto_dir($id) . '/*.{jpg,png}', GLOB_BRACE) ?: [] as $p) {
        $out[] = ['path' => $p, 'nama' => basename($p), 'mime' => str_ends_with($p, '.png') ? 'image/png' : 'image/jpeg'];
    }
    usort($out, static fn($a, $b) => strnatcmp($a['nama'], $b['nama']));
    return $out;
}

function pendaftaran_foto_hapus(int $id): void
{
    $dir = pendaftaran_foto_dir($id);
    foreach (glob($dir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($dir);
}
