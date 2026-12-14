<?php
/**
 * Aksi persetujuan pendaftaran mahasiswa (hanya POST). Boleh Admin dan Super Admin.
 *   aksi=setujui     id, kelas             -> buat akun mahasiswa + kirim surat "disetujui"
 *   aksi=tolak       id, alasan            -> tandai ditolak + kirim surat "ditolak" berisi alasan
 *   aksi=kirim_ulang id                    -> kirim ulang surat bila sebelumnya gagal
 *   aksi=hapus       id   (khusus Super Admin; hanya pendaftaran yang sudah diproses)
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/pendaftaran_service.php';
require_login(['admin', 'superadmin']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('pendaftaran/index.php');
}
csrf_check();

$aksi = (string)($_POST['aksi'] ?? '');
$id   = (int)($_POST['id'] ?? 0);
$oleh = (string)(current_user()['username'] ?? '');

if ($aksi === 'setujui') {
    [, $pesan, $tipe] = pendaftaran_setujui($id, (string)($_POST['kelas'] ?? ''), $oleh);
    flash($tipe, $pesan);
} elseif ($aksi === 'tolak') {
    [, $pesan, $tipe] = pendaftaran_tolak($id, (string)($_POST['alasan'] ?? ''), $oleh);
    flash($tipe, $pesan);
} elseif ($aksi === 'kirim_ulang') {
    $p = q('SELECT nama, email, status FROM pendaftaran_mhs WHERE id = ?', [$id])->fetch();
    if (!$p || $p['status'] === 'menunggu') {
        flash('danger', 'Pendaftaran belum diproses atau tidak ditemukan.');
    } else {
        [$ok, $err] = pendaftaran_kirim_surat($id);
        audit('pendaftaran_kirim_ulang', $p['email'], $ok ? 'berhasil' : 'gagal');
        flash($ok ? 'success' : 'warning', $ok ? 'Surat dikirim ulang ke ' . $p['email'] . '.' : 'Email masih gagal: ' . $err);
    }
} elseif ($aksi === 'hapus') {
    if (!is_superadmin()) {
        flash('danger', 'Hanya Super Admin yang boleh menghapus riwayat pendaftaran.');
    } else {
        $n = q("DELETE FROM pendaftaran_mhs WHERE id = ? AND status <> 'menunggu'", [$id])->rowCount();
        if ($n) {
            pendaftaran_foto_hapus($id);
            audit('pendaftaran_hapus', 'id ' . $id);
        }
        flash($n ? 'success' : 'warning', $n ? 'Riwayat pendaftaran dihapus.' : 'Hanya pendaftaran yang sudah diproses yang dapat dihapus.');
    }
}

if ((string)($_POST['ke'] ?? '') === 'detail' && $aksi === 'setujui' && !empty($pesan) && ($tipe ?? '') === 'danger') {
    redirect('pendaftaran/detail.php?id=' . $id);
}
$balik = array_filter(['status' => $_POST['status'] ?? '', 'cari' => $_POST['cari'] ?? '', 'page' => $_POST['page'] ?? '']);
redirect('pendaftaran/index.php' . ($balik ? '?' . http_build_query($balik) : ''));
