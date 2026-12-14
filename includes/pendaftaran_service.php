<?php
/**
 * Logika persetujuan / penolakan pendaftaran mahasiswa (dipakai pendaftaran/proses.php).
 * Dimuat setelah includes/bootstrap.php.
 */
require_once __DIR__ . '/validator.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/pendaftaran_foto.php';

const PENDAFTARAN_STATUS = ['menunggu' => 'Menunggu', 'disetujui' => 'Disetujui', 'ditolak' => 'Ditolak'];

function pendaftaran_menunggu_jumlah(): int
{
    return tabel_ada('pendaftaran_mhs') ? (int)q("SELECT COUNT(*) FROM pendaftaran_mhs WHERE status = 'menunggu'")->fetchColumn() : 0;
}

/** Kirim surat hasil lalu catat hasil kirimnya di baris pendaftaran. Mengembalikan [ok, galat]. */
function pendaftaran_kirim_surat(int $id): array
{
    $p = q('SELECT * FROM pendaftaran_mhs WHERE id = ?', [$id])->fetch();
    if (!$p || !in_array($p['status'], ['disetujui', 'ditolak'], true)) {
        return [false, 'Pendaftaran belum diproses.'];
    }
    [$subjek, $teks, $html] = $p['status'] === 'disetujui' ? email_surat_diterima($p) : email_surat_ditolak($p);
    [$ok, $err] = kirim_email($p['email'], $p['nama'], $subjek, $teks, $html);
    q('UPDATE pendaftaran_mhs SET email_status = ?, email_error = ?, email_waktu = ? WHERE id = ?',
        [$ok ? 'terkirim' : 'gagal', $ok ? null : mb_substr($err, 0, 250), date('Y-m-d H:i:s'), $id]);
    return [$ok, $err];
}

/**
 * Setujui pendaftaran: buat mahasiswa + akun, tandai disetujui, kirim surat.
 * $kelas = kelas final (admin boleh mengubahnya dari pilihan pendaftar). Mengembalikan [ok, pesan, tipeFlash].
 */
function pendaftaran_setujui(int $id, string $kelas, string $oleh): array
{
    $kelas = mb_strtoupper(trim($kelas), 'UTF-8');
    $p = q('SELECT * FROM pendaftaran_mhs WHERE id = ?', [$id])->fetch();
    if (!$p) {
        return [false, 'Data pendaftaran tidak ditemukan.', 'danger'];
    }
    if ($p['status'] !== 'menunggu') {
        return [false, 'Pendaftaran ini sudah diproses sebelumnya.', 'warning'];
    }
    if (!kelas_ada_master($kelas)) {
        return [false, 'Pilih kelas yang terdaftar di menu Kelas.', 'danger'];
    }
    if (q('SELECT 1 FROM mahasiswa WHERE nim = ?', [$p['nim']])->fetchColumn()) {
        return [false, 'NIM ' . $p['nim'] . ' sudah terdaftar sebagai mahasiswa. Tolak pendaftaran ini dengan alasan yang sesuai.', 'danger'];
    }
    if (q('SELECT 1 FROM mahasiswa WHERE LOWER(email) = ?', [email_normal($p['email'])])->fetchColumn()) {
        return [false, 'Email ' . $p['email'] . ' sudah dipakai mahasiswa lain. Tolak pendaftaran ini dengan alasan yang sesuai.', 'danger'];
    }
    // Wajah didaftarkan ke layanan AI lebih dulu. Bila gagal, pendaftaran tetap menunggu (tidak ada akun setengah jadi).
    $jumlahWajah = 0;
    $foto = wajah_wajib() ? pendaftaran_foto_daftar($id) : [];
    if ($foto) {
        $r = ai_daftar((string)$p['nim'], (string)$p['nama'], $foto);
        if (!$r['ok']) {
            return [false, 'Layanan pengenalan wajah sedang tidak aktif, jadi pendaftaran belum bisa disetujui. Nyalakan layanan AI lalu coba lagi.', 'danger'];
        }
        $st = (string)($r['data']['status'] ?? '');
        if ($st !== 'terdaftar') {
            $ket = ['spoof' => 'foto terindikasi bukan wajah asli', 'tidak_ada_wajah' => 'wajah tidak terdeteksi pada foto',
                    'foto_kurang' => 'foto yang terbaca kurang dari ' . AI_FOTO_MIN];
            return [false, 'Wajah tidak dapat didaftarkan: ' . ($ket[$st] ?? 'foto tidak layak') . '. Tolak pendaftaran dengan alasan ini agar mahasiswa memotret ulang.', 'danger'];
        }
        $jumlahWajah = (int)($r['data']['foto_valid'] ?? count($foto));
    }
    $db = db();
    $sekarang = date('Y-m-d H:i:s');
    $db->beginTransaction();
    try {
        // Klaim baris lebih dulu: hanya satu admin yang berhasil bila dua admin menekan bersamaan
        $n = q("UPDATE pendaftaran_mhs SET status = 'disetujui', kelas = ?, diproses_oleh = ?, diproses_pada = ?, alasan_tolak = NULL
                WHERE id = ? AND status = 'menunggu'", [$kelas, $oleh, $sekarang, $id])->rowCount();
        if ($n !== 1) {
            $db->rollBack();
            return [false, 'Pendaftaran ini baru saja diproses admin lain.', 'warning'];
        }
        q('INSERT INTO mahasiswa (nim, nama, kelas, email, status_aktif, created_at) VALUES (?,?,?,?,1,?)',
            [$p['nim'], $p['nama'], $kelas, email_normal($p['email']), $sekarang]);
        $mid = (int)$db->lastInsertId();
        q('INSERT INTO mahasiswa_akun (mahasiswa_id, password_hash) VALUES (?,?)', [$mid, $p['password_hash']]);
        if ($jumlahWajah > 0) {
            q('INSERT INTO mahasiswa_wajah (mahasiswa_id, jumlah_foto, terdaftar_pada) VALUES (?,?,?)', [$mid, $jumlahWajah, $sekarang]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($jumlahWajah > 0) {
            ai_hapus((string)$p['nim']); // batalkan wajah yang sudah telanjur didaftarkan
        }
        error_log('pendaftaran_setujui: ' . $e->getMessage());
        return [false, 'Gagal menyimpan. Pastikan NIM belum dipakai lalu coba lagi.', 'danger'];
    }
    pendaftaran_foto_hapus($id);
    audit('pendaftaran_setujui', $p['nim'] . ' ' . $p['nama'] . ' ' . $kelas . ($jumlahWajah > 0 ? ' +wajah' : ''));
    [$ok, $err] = pendaftaran_kirim_surat($id);
    return $ok
        ? [true, $p['nama'] . ' disetujui. Surat pemberitahuan dikirim ke ' . $p['email'] . '.', 'success']
        : [true, $p['nama'] . ' disetujui, tetapi email GAGAL terkirim (' . $err . '). Gunakan tombol "Kirim ulang email".', 'warning'];
}

/** Tolak pendaftaran dengan alasan; kirim surat. */
function pendaftaran_tolak(int $id, string $alasan, string $oleh): array
{
    $alasan = trim((string)preg_replace('/\s+/u', ' ', $alasan));
    if (($e = validasi_alasan_tolak($alasan)) !== null) {
        return [false, $e, 'danger'];
    }
    $p = q('SELECT * FROM pendaftaran_mhs WHERE id = ?', [$id])->fetch();
    if (!$p) {
        return [false, 'Data pendaftaran tidak ditemukan.', 'danger'];
    }
    $n = q("UPDATE pendaftaran_mhs SET status = 'ditolak', alasan_tolak = ?, diproses_oleh = ?, diproses_pada = ?
            WHERE id = ? AND status = 'menunggu'", [$alasan, $oleh, date('Y-m-d H:i:s'), $id])->rowCount();
    if ($n !== 1) {
        return [false, 'Pendaftaran ini sudah diproses sebelumnya.', 'warning'];
    }
    pendaftaran_foto_hapus($id);
    audit('pendaftaran_tolak', $p['nim'] . ' ' . $p['nama'] . ' | ' . $alasan);
    [$ok, $err] = pendaftaran_kirim_surat($id);
    return $ok
        ? [true, 'Pendaftaran ' . $p['nama'] . ' ditolak. Surat pemberitahuan dikirim ke ' . $p['email'] . '.', 'success']
        : [true, 'Pendaftaran ' . $p['nama'] . ' ditolak, tetapi email GAGAL terkirim (' . $err . '). Gunakan tombol "Kirim ulang email".', 'warning'];
}

function kelas_ada_master(string $kelas): bool
{
    return $kelas !== '' && (bool)q('SELECT 1 FROM kelas WHERE nama = ?', [$kelas])->fetchColumn();
}
