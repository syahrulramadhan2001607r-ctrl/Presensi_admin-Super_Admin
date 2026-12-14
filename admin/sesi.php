<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login(['admin', 'superadmin']);
proses_alpa();

// ---------- Aksi POST ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $aksi = (string)($_POST['aksi'] ?? '');
    $id   = (int)($_POST['id'] ?? 0);

    if ($aksi === 'hapus_semua') {
        $mk = (int)($_POST['matakuliah_id'] ?? 0);
        if (trim((string)($_POST['konfirmasi'] ?? '')) !== 'HAPUS') {
            flash('danger', 'Penghapusan dibatalkan: ketik HAPUS (huruf besar) pada kolom konfirmasi.');
        } else {
            $sesi = $mk > 0
                ? q('SELECT * FROM sesi_presensi WHERE matakuliah_id = ?', [$mk])->fetchAll()
                : q('SELECT * FROM sesi_presensi')->fetchAll();
            $absen = 0;
            foreach ($sesi as $s) {
                $absen += (int)q('SELECT COUNT(*) FROM presensi WHERE sesi_id = ?', [$s['id']])->fetchColumn();
                hapus_sesi_beserta_absensi($s);
            }
            if ($mk === 0) {
                // catatan absensi yatim (tanpa sesi) ikut dibersihkan agar riwayat benar-benar kosong
                $absen += (int)q('SELECT COUNT(*) FROM presensi')->fetchColumn();
                q('DELETE FROM presensi');
            }
            audit('sesi_hapus_semua', ($mk ? 'matakuliah_id=' . $mk : 'semua') . ': ' . count($sesi) . ' sesi, ' . $absen . ' absensi');
            flash('success', count($sesi) . ' sesi beserta ' . $absen . ' catatan absensinya dihapus.');
        }
        redirect('admin/sesi.php');
    }

    $s = q('SELECT * FROM sesi_presensi WHERE id = ?', [$id])->fetch();
    if (!$s) {
        flash('danger', 'Sesi tidak ditemukan.');
    } elseif ($aksi === 'toggle') {
        $baru = $s['status_aktif'] ? 0 : 1;
        q('UPDATE sesi_presensi SET status_aktif = ? WHERE id = ?', [$baru, $id]);
        audit($baru ? 'sesi_aktifkan' : 'sesi_nonaktifkan', $s['nama']);
        flash('success', 'Sesi ' . $s['nama'] . ($baru ? ' diaktifkan.' : ' dinonaktifkan.'));
    } elseif ($aksi === 'tutup') {
        $menit = null;
        if (($_POST['mode'] ?? '') === 'menit') {
            $menit = (int)($_POST['menit'] ?? 0);
        }
        if ($menit !== null && ($menit < 1 || $menit > 240)) {
            flash('danger', 'Isi menit antara 1 dan 240.');
        } elseif (!$s['status_aktif']) {
            flash('danger', 'Sesi nonaktif tidak dapat dipercepat penutupannya.');
        } elseif (($galat = tutup_sesi_lebih_awal($s, $menit, (string)(current_user()['nama'] ?? '-'))) !== null) {
            flash('danger', $galat);
        } else {
            proses_alpa();
            audit('sesi_tutup_awal', $s['nama'] . ' ' . $s['tanggal'] . ($menit === null ? ' (sekarang)' : ' (dalam ' . $menit . ' menit)') . ', jadwal semula ' . jam_hm($s['jam_selesai']));
            flash('success', $menit === null ? 'Sesi ' . $s['nama'] . ' ditutup. Yang belum absen dicatat alpa.' : 'Sesi ' . $s['nama'] . ' akan ditutup ' . $menit . ' menit lagi.');
        }
        if (($_POST['kembali'] ?? '') === 'dashboard') {
            redirect('admin/dashboard.php');
        }
    } elseif ($aksi === 'hapus') {
        $nanti = $s['matakuliah_id'] && $s['pertemuan_ke'] !== null
            ? (int)q('SELECT COUNT(*) FROM sesi_presensi WHERE matakuliah_id = ? AND kelas = ? AND pertemuan_ke > ?', [$s['matakuliah_id'], $s['kelas'], $s['pertemuan_ke']])->fetchColumn() : 0;
        if ($nanti > 0) {
            flash('danger', 'Pertemuan harus berurutan: hapus pertemuan yang lebih akhir dulu, atau gunakan "Hapus riwayat sesi".');
            redirect('admin/sesi.php');
        }
        $n = (int)q('SELECT COUNT(*) FROM presensi WHERE sesi_id = ?', [$id])->fetchColumn();
        hapus_sesi_beserta_absensi($s);
        audit('sesi_hapus', $s['nama'] . ' ' . $s['tanggal'] . ' (' . $n . ' absensi)');
        flash('success', 'Sesi ' . $s['nama'] . ' dan ' . $n . ' catatan absensinya dihapus.');
    }
    redirect('admin/sesi.php?' . http_build_query(array_filter(['tampil' => $_POST['tampil'] ?? '', 'matakuliah_id' => $_POST['f_mk'] ?? '', 'page' => $_POST['page'] ?? ''])));
}

$tampil = (string)($_GET['tampil'] ?? 'semua');
if (!in_array($tampil, ['hari_ini', 'mendatang', 'semua'], true)) {
    $tampil = 'semua';
}
$fMk    = (int)($_GET['matakuliah_id'] ?? 0);
$fWil   = (int)($_GET['wilayah_id'] ?? 0);
$where  = ['1=1'];
$params = [];
if ($tampil === 'hari_ini') {
    $where[] = 's.tanggal = ?'; $params[] = date('Y-m-d');
} elseif ($tampil === 'mendatang') {
    $where[] = 's.tanggal >= ?'; $params[] = date('Y-m-d');
}
if ($fMk > 0) {
    $where[] = 's.matakuliah_id = ?'; $params[] = $fMk;
}
if ($fWil > 0) {
    $where[] = 's.wilayah_id = ?'; $params[] = $fWil;
}
$w = implode(' AND ', $where);
$total = (int)q("SELECT COUNT(*) FROM sesi_presensi s WHERE $w", $params)->fetchColumn();
$pg    = paginate($total, 20);
$rows  = q("SELECT s.*, m.nama AS mk_nama, m.kode AS mk_kode, w.nama AS wil_nama,
                   (SELECT COUNT(*) FROM presensi p WHERE p.sesi_id = s.id AND p.status <> 'alpa') AS jml_hadir,
                   (SELECT COUNT(*) FROM presensi p WHERE p.sesi_id = s.id AND p.status = 'terlambat') AS jml_telat,
                   (SELECT COUNT(*) FROM presensi p WHERE p.sesi_id = s.id AND p.status = 'alpa') AS jml_alpa
            FROM sesi_presensi s LEFT JOIN matakuliah m ON m.id = s.matakuliah_id LEFT JOIN wilayah w ON w.id = s.wilayah_id
            WHERE $w ORDER BY s.tanggal DESC, s.jam_mulai ASC
            LIMIT {$pg['limit']} OFFSET {$pg['offset']}", $params)->fetchAll();

$mkList = q('SELECT id, kode, nama FROM matakuliah ORDER BY kode')->fetchAll();
$opsiMk = ['0' => 'Semua mata kuliah'];
foreach ($mkList as $m) {
    $opsiMk[$m['id']] = matkul_label($m);
}
$totalSemua = (int)q('SELECT COUNT(*) FROM sesi_presensi')->fetchColumn();

$peta = ['akan_datang' => ['Akan datang', 'blue'], 'belum_mulai' => ['Belum mulai', 'amber'],
         'berlangsung' => ['Berlangsung', 'green'], 'selesai' => ['Selesai', 'slate']];

$pageTitle  = 'Sesi pertemuan';
$pageDesc   = 'Satu sesi = satu pertemuan untuk satu kelas. Mahasiswa absen lewat aplikasi selama sesi berlangsung.';
$pageActions = '<a class="btn" href="' . e(url('admin/ekspor.php?jenis=sesi&format=xlsx')) . '">' . ikon('unduh') . 'Excel (.xlsx)</a>'
             . '<a class="btn" href="' . e(url('admin/sesi_massal.php')) . '">' . ikon('sesi') . 'Buat banyak pertemuan</a>'
             . '<a class="btn btn-primary" href="' . e(url('admin/sesi_form.php')) . '">' . ikon('tambah') . 'Buat sesi</a>';
$activeMenu = 'sesi';
require __DIR__ . '/../includes/header.php';
?>
<div class="card flush">
    <form method="get" class="filters">
        <div class="f"><label>Tampilkan</label>
            <select class="input" name="tampil"><?= opsi_html(['semua' => 'Semua', 'mendatang' => 'Hari ini & mendatang', 'hari_ini' => 'Hari ini saja'], $tampil) ?></select></div>
        <div class="f"><label>Mata kuliah</label>
            <select class="input" name="matakuliah_id"><?= opsi_html($opsiMk, (string)$fMk) ?></select></div>
        <button class="btn btn-primary" type="submit">Terapkan</button>
        <a class="btn" href="<?= e(url('admin/sesi.php')) ?>">Reset</a>
    </form>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Tanggal</th><th>Pert.</th><th>Mata kuliah</th><th>Kelas</th><th>Jam</th><th>Status</th><th class="n">Hadir</th><th class="n">Telat</th><th class="n">Alpa</th><th></th></tr></thead>
            <tbody>
            <?php if (!$rows): ?><tr><td colspan="10" class="empty">Belum ada sesi. Klik "Buat sesi" atau "Buat banyak pertemuan".</td></tr><?php endif; ?>
            <?php foreach ($rows as $r):
                $st = sesi_status($r); [$txt, $warna] = $peta[$st]; ?>
                <tr>
                    <td><?= e(tgl_hari($r['tanggal'])) ?></td>
                    <td class="n"><?= $r['pertemuan_ke'] ? (int)$r['pertemuan_ke'] : '-' ?></td>
                    <td><?= $r['mk_nama'] ? e($r['mk_nama']) : e($r['nama']) ?><?php if ($r['mk_kode']): ?><span class="sub"><?= e($r['mk_kode']) ?></span><?php endif; ?></td>
                    <td><?= $r['kelas'] === '' ? '<span class="sub">Semua kelas</span>' : e($r['kelas']) ?><?php if (!empty($r['wil_nama'])): ?><span class="sub">Wilayah: <?= e($r['wil_nama']) ?></span><?php endif; ?></td>
                    <td><?= e(jam_hm($r['jam_mulai'])) ?>-<?= e(jam_hm($r['jam_selesai'])) ?><span class="sub">toleransi <?= toleransi_menit($r) ?> mnt</span></td>
                    <td><?php if (!$r['status_aktif']): ?><span class="badge badge-slate">Nonaktif</span><?php else: ?><span class="badge badge-<?= $warna ?>"><?= e($txt) ?></span>
                        <?php if (($sisa = sisa_detik_sesi($r)) !== null): ?><span class="sub"><?= timer_html($sisa) ?></span>
                        <?php elseif (($md = mulai_dalam_detik($r)) !== null): ?><span class="sub"><?= timer_html($md, 'mulai') ?></span><?php endif; ?>
                        <?php if (!empty($r['ditutup_oleh'])): ?><span class="sub">Ditutup lebih awal oleh <?= e($r['ditutup_oleh']) ?> (jadwal <?= e(jam_hm($r['jam_selesai_awal'])) ?>)</span><?php endif; ?>
                        <?php endif; ?></td>
                    <td class="n"><?= (int)$r['jml_hadir'] ?></td>
                    <td class="n"><?= (int)$r['jml_telat'] ?></td>
                    <td class="n"><?= (int)$r['jml_alpa'] ?></td>
                    <td class="actions">
                        <?php if ($r['status_aktif'] && $st === 'berlangsung'): ?><?= tutup_form_html($r) ?><br><?php endif; ?>
                        <a class="btn btn-sm" href="<?= e(url('admin/absensi.php?sesi_id=' . $r['id'])) ?>">Absensi</a>
                        <a class="btn btn-sm" href="<?= e(url('admin/sesi_form.php?id=' . $r['id'])) ?>">Ubah</a>
                        <form method="post" class="inline">
                            <?= csrf_field() ?><input type="hidden" name="aksi" value="toggle"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <input type="hidden" name="tampil" value="<?= e($tampil) ?>"><input type="hidden" name="f_mk" value="<?= $fMk ?>"><input type="hidden" name="page" value="<?= (int)$pg['page'] ?>">
                            <button class="btn btn-sm" type="submit"><?= $r['status_aktif'] ? 'Nonaktifkan' : 'Aktifkan' ?></button>
                        </form>
                        <form method="post" class="inline" data-confirm="Hapus sesi <?= e($r['nama']) ?>? Seluruh catatan absensinya ikut terhapus.">
                            <?= csrf_field() ?><input type="hidden" name="aksi" value="hapus"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <input type="hidden" name="tampil" value="<?= e($tampil) ?>"><input type="hidden" name="f_mk" value="<?= $fMk ?>">
                            <button class="btn btn-sm btn-danger" type="submit">Hapus</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= pagination_html($pg) ?>
</div>

<?php if ($totalSemua > 0): ?>
<div class="danger-zone">
    <h2>Hapus riwayat sesi</h2>
    <p class="muted">Menghapus sesi beserta seluruh catatan absensinya. Tindakan ini tidak dapat dibatalkan. Sebaiknya unduh backup atau ekspor Excel dulu.</p>
    <form method="post" data-confirm="Yakin menghapus riwayat sesi dan absensi yang dipilih? Tidak dapat dikembalikan.">
        <?= csrf_field() ?><input type="hidden" name="aksi" value="hapus_semua">
        <div class="f"><label class="form-label">Cakupan</label>
            <select class="input" name="matakuliah_id" style="width:auto"><?= opsi_html($opsiMk, '0') ?></select></div>
        <div class="f"><label class="form-label">Ketik HAPUS untuk konfirmasi</label>
            <input class="input" name="konfirmasi" autocomplete="off" placeholder="HAPUS"></div>
        <button class="btn btn-solid-danger" type="submit">Hapus riwayat sesi</button>
    </form>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
