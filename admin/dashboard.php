<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login(['admin', 'superadmin']);
proses_alpa();

$hariIni = date('Y-m-d');
$jmlMhs  = (int)q('SELECT COUNT(*) FROM mahasiswa WHERE status_aktif = 1')->fetchColumn();
$jmlMk   = (int)q('SELECT COUNT(*) FROM matakuliah')->fetchColumn();
$cnt = ['hadir' => 0, 'terlambat' => 0, 'manual' => 0, 'alpa' => 0];
foreach (q('SELECT status, COUNT(*) AS n FROM presensi WHERE tanggal = ? GROUP BY status', [$hariIni])->fetchAll() as $r) {
    $cnt[$r['status']] = (int)$r['n'];
}
$sesiHariIni = q('SELECT s.*, k.nama AS mk_nama,
                         (SELECT COUNT(*) FROM presensi p WHERE p.sesi_id = s.id AND p.status <> \'alpa\') AS jml_hadir,
                         (SELECT COUNT(*) FROM presensi p WHERE p.sesi_id = s.id AND p.status = \'terlambat\') AS jml_telat
                  FROM sesi_presensi s LEFT JOIN matakuliah k ON k.id = s.matakuliah_id
                  WHERE s.tanggal = ? ORDER BY s.jam_mulai', [$hariIni])->fetchAll();
$berlangsung = array_values(array_filter($sesiHariIni, fn($x) => $x['status_aktif'] && sesi_status($x) === 'berlangsung'));
$terbaru = absensi_ambil(absensi_filter([]), 8);
$progres = q('SELECT k.id, k.kode, k.nama, k.minimal_hadir,
                     (SELECT COUNT(*) FROM sesi_presensi s WHERE s.matakuliah_id = k.id) AS jml_sesi
              FROM matakuliah k ORDER BY k.kode, k.id')->fetchAll();
foreach ($progres as &$pm) {
    $pm['kelas_txt'] = implode(', ', q('SELECT kelas FROM matakuliah_kelas WHERE matakuliah_id = ? ORDER BY kelas', [$pm['id']])->fetchAll(PDO::FETCH_COLUMN));
}
unset($pm);

$peta = ['akan_datang' => ['Akan datang', 'blue'], 'belum_mulai' => ['Belum mulai', 'amber'], 'berlangsung' => ['Berlangsung', 'green'], 'selesai' => ['Selesai', 'slate']];
$pageTitle  = 'Dashboard';
$pageDesc   = tgl_hari($hariIni) . ' · ' . date('H:i') . ' ' . APP_TIMEZONE;
$activeMenu = 'dashboard';
require __DIR__ . '/../includes/header.php';
?>
<div class="grid grid-4">
    <div class="stat netral"><div class="lbl">Mahasiswa aktif</div><div class="num"><?= $jmlMhs ?></div></div>
    <div class="stat hadir"><div class="lbl">Hadir hari ini</div><div class="num"><?= $cnt['hadir'] + $cnt['manual'] ?></div></div>
    <div class="stat telat"><div class="lbl">Terlambat hari ini</div><div class="num"><?= $cnt['terlambat'] ?></div></div>
    <div class="stat alpa"><div class="lbl">Alpa hari ini</div><div class="num"><?= $cnt['alpa'] ?></div></div>
</div>

<?php if ($berlangsung): ?>
<div class="card">
    <h2>Sedang berlangsung</h2>
    <div class="berlangsung-list">
    <?php foreach ($berlangsung as $s): ?>
        <div class="berlangsung-item">
            <div><b><?= e($s['mk_nama'] ?: $s['nama']) ?></b><?php if ($s['pertemuan_ke']): ?> · Pertemuan <?= (int)$s['pertemuan_ke'] ?><?php endif; ?>
                <span class="sub"><?= e($s['kelas'] ?: 'Semua kelas') ?> · <?= e(jam_hm($s['jam_mulai'])) ?>-<?= e(jam_hm($s['jam_selesai'])) ?> · <?= (int)$s['jml_hadir'] ?> sudah absen</span></div>
            <div class="stat-timer"><?= timer_html((int)sisa_detik_sesi($s)) ?></div>
            <div><?= tutup_form_html($s, 'dashboard') ?></div>
        </div>
    <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<div class="grid grid-main">
    <div class="card flush">
        <div class="card-head"><h2>Sesi hari ini</h2><a class="btn btn-sm" href="<?= e(url('admin/sesi.php?tampil=hari_ini')) ?>">Kelola sesi</a></div>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Jam</th><th>Mata kuliah</th><th>Kelas</th><th>Status</th><th class="n">Hadir</th><th class="n">Telat</th></tr></thead>
            <tbody>
            <?php if (!$sesiHariIni): ?><tr><td colspan="6" class="empty">Tidak ada sesi hari ini. <a href="<?= e(url('admin/sesi_form.php')) ?>">Buat sesi</a></td></tr><?php endif; ?>
            <?php foreach ($sesiHariIni as $s): $st = sesi_status($s); [$t, $w] = $peta[$st]; ?>
                <tr>
                    <td><?= e(jam_hm($s['jam_mulai'])) ?>-<?= e(jam_hm($s['jam_selesai'])) ?></td>
                    <td><?= e($s['mk_nama'] ?: $s['nama']) ?><?php if ($s['pertemuan_ke']): ?><span class="sub">Pertemuan <?= (int)$s['pertemuan_ke'] ?></span><?php endif; ?></td>
                    <td><?= e($s['kelas'] ?: 'Semua') ?></td>
                    <td><?= $s['status_aktif'] ? '<span class="badge badge-' . $w . '">' . e($t) . '</span>' : '<span class="badge badge-slate">Nonaktif</span>' ?></td>
                    <td class="n"><?= (int)$s['jml_hadir'] ?></td><td class="n"><?= (int)$s['jml_telat'] ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table></div>
    </div>

    <div class="card">
        <h2>Mata kuliah</h2>
        <?php if (!$progres): ?><p class="empty">Belum ada mata kuliah.</p><?php endif; ?>
        <?php foreach ($progres as $m): $pct = min(100, (int)round($m['jml_sesi'] * 100 / max(1, $m['minimal_hadir']))); ?>
            <div style="margin-bottom:.9rem">
                <div style="display:flex;justify-content:space-between;gap:.5rem"><a href="<?= e(url('admin/rekap.php?matakuliah_id=' . $m['id'])) ?>"><b><?= e($m['kode']) ?></b> <?= e($m['nama']) ?><?php if (!empty($m['kelas_txt'])): ?> <span class="muted">(<?= e($m['kelas_txt']) ?>)</span><?php endif; ?></a>
                    <span class="muted"><?= (int)$m['jml_sesi'] ?>/<?= (int)$m['minimal_hadir'] ?></span></div>
                <div class="meter<?= $pct >= 100 ? ' ok' : '' ?>"><b style="width:<?= $pct ?>%"></b></div>
            </div>
        <?php endforeach; ?>
        <p class="form-help">Jumlah sesi yang sudah dijadwalkan dibanding minimal pertemuan.</p>
    </div>
</div>

<div class="card flush">
    <div class="card-head"><h2>Absensi terbaru</h2>
        <div class="page-actions"><a class="btn btn-sm" href="<?= e(url('admin/absensi.php')) ?>">Semua data</a>
        <a class="btn btn-sm btn-primary" href="<?= e(url('admin/ekspor.php?jenis=absensi&format=xlsx')) ?>"><?= ikon('unduh') ?>Excel</a></div></div>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Waktu absen</th><th>Mahasiswa</th><th>Mata kuliah</th><th class="n">Pert.</th><th>Status</th><th>Lokasi</th></tr></thead>
        <tbody>
        <?php if (!$terbaru): ?><tr><td colspan="6" class="empty">Belum ada absensi.</td></tr><?php endif; ?>
        <?php foreach ($terbaru as $r): ?>
            <tr class="<?= e(baris_status($r['status'])) ?>">
                <td><?= $r['status'] === 'alpa' ? '<span class="sub">' . e(tgl_hari($r['tanggal'])) . '</span>tidak absen' : e(date('H:i:s', strtotime($r['waktu']))) . '<span class="sub">' . e(tgl_hari($r['tanggal'])) . '</span>' ?></td>
                <td><?= e($r['mhs_nama']) ?><span class="sub"><?= e($r['nim']) ?></span></td>
                <td><?= e($r['mk_nama'] ?? $r['sesi']) ?></td>
                <td class="n"><?= $r['pertemuan_ke'] !== null ? (int)$r['pertemuan_ke'] : '-' ?></td>
                <td><?= badge_status($r['status']) ?></td>
                <td><?= e($r['alamat'] ?: ($r['lat'] !== null ? number_format((float)$r['lat'], 5, '.', '') . ', ' . number_format((float)$r['lng'], 5, '.', '') : '-')) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
