<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login(['admin', 'superadmin']);
proses_alpa();

$f = absensi_filter($_GET);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $ids = [];
    if (isset($_POST['hapus_satu'])) {
        $ids = [(int)$_POST['hapus_satu']];
    } elseif (($_POST['aksi'] ?? '') === 'hapus_terpilih') {
        $ids = array_map('intval', (array)($_POST['pilih'] ?? []));
    }
    $ids = array_values(array_filter($ids));
    if (!$ids) {
        flash('warning', 'Tidak ada absensi yang dipilih.');
    } else {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $n = q("DELETE FROM presensi WHERE id IN ($in)", $ids)->rowCount();
        audit('absensi_hapus', $n . ' catatan (id ' . implode(',', array_slice($ids, 0, 20)) . (count($ids) > 20 ? ',...' : '') . ')');
        flash('success', $n . ' catatan absensi dihapus.');
    }
    redirect('admin/absensi.php?' . http_build_query(array_filter($f)));
}

$total = absensi_hitung($f);
$pg    = paginate($total, 25);
$rows  = absensi_ambil($f, $pg['limit'], $pg['offset']);

$ringkas = ['hadir' => 0, 'terlambat' => 0, 'manual' => 0, 'alpa' => 0];
[$w, $p] = absensi_where($f);
foreach (q('SELECT p.status, COUNT(*) AS n ' . ABSENSI_FROM . " WHERE $w GROUP BY p.status", $p)->fetchAll() as $r) {
    $ringkas[$r['status']] = (int)$r['n'];
}

$opsiMk = ['0' => 'Semua mata kuliah'];
foreach (q('SELECT id, kode, nama FROM matakuliah ORDER BY kode')->fetchAll() as $m) {
    $opsiMk[$m['id']] = matkul_label($m);
}
$opsiKelas = ['' => 'Semua kelas'];
foreach (q('SELECT nama FROM kelas ORDER BY nama')->fetchAll(PDO::FETCH_COLUMN) as $k) {
    $opsiKelas[$k] = $k;
}
$opsiStatus = ['' => 'Semua status'] + STATUS_LABEL;
$qs = http_build_query(array_filter($f));
$ekspor = fn(string $fmt) => url('admin/ekspor.php?jenis=absensi&format=' . $fmt . ($qs ? '&' . $qs : ''));

$pageTitle  = 'Data absensi';
$pageDesc   = 'Waktu absen, pertemuan, dan lokasi setiap mahasiswa. Filter lalu unduh ke Excel.';
$pageActions = '<a class="btn btn-primary" href="' . e($ekspor('xlsx')) . '">' . ikon('unduh') . 'Excel (.xlsx)</a>'
             . '<a class="btn" href="' . e(url('admin/absensi_form.php' . ($f['sesi_id'] ? '?sesi_id=' . $f['sesi_id'] : ''))) . '">' . ikon('tambah') . 'Absen manual</a>';
$activeMenu = 'absensi';
require __DIR__ . '/../includes/header.php';
?>
<div class="grid grid-4">
    <div class="stat hadir"><div class="lbl">Hadir tepat waktu</div><div class="num"><?= $ringkas['hadir'] ?></div></div>
    <div class="stat telat"><div class="lbl">Terlambat</div><div class="num"><?= $ringkas['terlambat'] ?></div></div>
    <div class="stat alpa"><div class="lbl">Alpa</div><div class="num"><?= $ringkas['alpa'] ?></div></div>
    <div class="stat netral"><div class="lbl">Manual (diinput admin)</div><div class="num"><?= $ringkas['manual'] ?></div></div>
</div>

<div class="card flush">
    <form method="get" class="filters">
        <input type="hidden" name="sesi_id" value="<?= (int)$f['sesi_id'] ?>"><input type="hidden" name="mahasiswa_id" value="<?= (int)$f['mahasiswa_id'] ?>">
        <div class="f"><label>Dari tanggal</label><input class="input" type="date" name="dari" value="<?= e($f['dari']) ?>"></div>
        <div class="f"><label>Sampai</label><input class="input" type="date" name="sampai" value="<?= e($f['sampai']) ?>"></div>
        <div class="f"><label>Mata kuliah</label><select class="input" name="matakuliah_id"><?= opsi_html($opsiMk, (string)$f['matakuliah_id']) ?></select></div>
        <div class="f"><label>Kelas</label><select class="input" name="kelas"><?= opsi_html($opsiKelas, $f['kelas']) ?></select></div>
        <div class="f"><label>Status</label><select class="input" name="status"><?= opsi_html($opsiStatus, $f['status']) ?></select></div>
        <div class="f"><label>NIM / nama</label><input class="input" name="cari" value="<?= e($f['cari']) ?>"></div>
        <button class="btn btn-primary" type="submit">Terapkan</button>
        <a class="btn" href="<?= e(url('admin/absensi.php')) ?>">Reset</a>
    </form>
    <?php if ($f['sesi_id'] || $f['mahasiswa_id']): ?>
        <p class="muted" style="padding:0 1.2rem .6rem">Dibatasi pada <?= $f['sesi_id'] ? 'satu sesi' : 'satu mahasiswa' ?>. <a href="<?= e(url('admin/absensi.php')) ?>">Tampilkan semua</a></p>
    <?php endif; ?>

    <form method="post" action="?<?= e($qs) ?>">
        <?= csrf_field() ?><input type="hidden" name="aksi" value="hapus_terpilih">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th style="width:28px"><input type="checkbox" aria-label="Pilih semua" onclick="document.querySelectorAll('.pilih').forEach(c=>c.checked=this.checked)"></th>
                    <th>Waktu absen</th><th>Mahasiswa</th><th>Mata kuliah</th><th class="n">Pert.</th><th>Status</th><th>Lokasi</th><th>Keterangan</th><th></th></tr></thead>
                <tbody>
                <?php if (!$rows): ?><tr><td colspan="9" class="empty">Belum ada data absensi untuk filter ini.</td></tr><?php endif; ?>
                <?php foreach ($rows as $r): $peta = lokasi_peta_url($r); ?>
                    <tr class="<?= e(baris_status($r['status'])) ?>">
                        <td><input class="pilih" type="checkbox" name="pilih[]" value="<?= (int)$r['id'] ?>"></td>
                        <td><?php if ($r['status'] === 'alpa'): ?><span class="sub"><?= e(tgl_hari($r['tanggal'])) ?></span>tidak absen
                            <?php else: ?><?= e(date('H:i:s', strtotime($r['waktu']))) ?><span class="sub"><?= e(tgl_hari($r['tanggal'])) ?></span><?php endif; ?></td>
                        <td><?= e($r['mhs_nama']) ?><span class="sub"><?= e($r['nim']) ?> · <?= e($r['mhs_kelas'] ?: '-') ?></span></td>
                        <td><?= e($r['mk_nama'] ?? $r['sesi']) ?><?php if (!empty($r['s_mulai'])): ?><span class="sub">Sesi <?= e(jam_hm($r['s_mulai'])) ?>–<?= e(jam_hm($r['s_selesai'])) ?> · batas tepat waktu <?= e(date('H:i', batas_tepat_waktu(['tanggal' => $r['s_tanggal'], 'jam_mulai' => $r['s_mulai'], 'toleransi_menit' => $r['s_toleransi']]))) ?></span><?php endif; ?></td>
                        <td class="n"><?= $r['pertemuan_ke'] !== null ? (int)$r['pertemuan_ke'] : '-' ?></td>
                        <td><?= badge_status($r['status']) ?><?php if (($m = absensi_menit_telat($r)) > 0): ?><span class="sub">+<?= $m ?> menit</span><?php endif; ?><?php if (($r['confidence'] ?? null) !== null): ?><span class="sub">wajah <?= round((float)$r['confidence'] * 100) ?>%</span><?php endif; ?></td>
                        <td><?php if ($peta): ?><a href="<?= e($peta) ?>" target="_blank" rel="noopener"><?= e($r['alamat'] ?: number_format((float)$r['lat'], 5, '.', '') . ', ' . number_format((float)$r['lng'], 5, '.', '')) ?></a>
                            <?php if ($r['akurasi_m'] !== null): ?><span class="sub">akurasi ±<?= (int)round((float)$r['akurasi_m']) ?> m</span><?php endif; ?>
                            <?php else: ?><span class="sub">-</span><?php endif; ?></td>
                        <td><?= e(absensi_keterangan($r) ?: '-') ?></td>
                        <td class="actions">
                            <a class="btn btn-sm" href="<?= e(url('admin/absensi_form.php?id=' . $r['id'])) ?>">Ubah</a>
                            <button class="btn btn-sm btn-danger" type="submit" name="hapus_satu" value="<?= (int)$r['id'] ?>" onclick="return confirm('Hapus catatan absensi <?= e(addslashes($r['mhs_nama'])) ?>?')">Hapus</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div style="padding:.8rem 1.2rem;display:flex;gap:.8rem;align-items:center;flex-wrap:wrap">
            <button class="btn btn-sm btn-danger" type="submit" onclick="return confirm('Hapus semua catatan yang dicentang?')">Hapus yang dicentang</button>
            <span class="muted"><?= $total ?> catatan</span>
        </div>
    </form>
    <?= pagination_html($pg) ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
