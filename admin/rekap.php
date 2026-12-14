<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/rekap_helper.php';
require_login(['admin', 'superadmin']);
proses_alpa();

$mkList = q('SELECT id, kode, nama FROM matakuliah ORDER BY kode')->fetchAll();
$mkId   = (int)($_GET['matakuliah_id'] ?? ($mkList[0]['id'] ?? 0));
$kelas  = trim((string)($_GET['kelas'] ?? ''));
$rekap  = $mkId ? rekap_data($mkId, $kelas) : null;

$opsiMk = [];
foreach ($mkList as $m) {
    $opsiMk[$m['id']] = matkul_label($m);
}
$opsiKelas = ['' => 'Semua kelas peserta'];
if ($rekap) {
    $kk = q('SELECT kelas FROM matakuliah_kelas WHERE matakuliah_id = ? ORDER BY kelas', [$mkId])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($kk as $k) {
        $opsiKelas[$k] = $k;
    }
}
$qs = http_build_query(['matakuliah_id' => $mkId, 'kelas' => $kelas]);
$pageTitle  = 'Rekap absensi';
$pageDesc   = 'Kehadiran setiap mahasiswa per pertemuan untuk satu mata kuliah.';
$pageActions = $rekap ? '<a class="btn btn-primary" href="' . e(url('admin/ekspor.php?jenis=rekap&format=xlsx&' . $qs)) . '">' . ikon('unduh') . 'Excel (.xlsx)</a>' : '';
$activeMenu = 'rekap';
require __DIR__ . '/../includes/header.php';
?>
<div class="card flush">
    <form method="get" class="filters">
        <div class="f"><label>Mata kuliah</label><select class="input" name="matakuliah_id"><?= opsi_html($opsiMk, (string)$mkId) ?></select></div>
        <div class="f"><label>Kelas</label><select class="input" name="kelas"><?= opsi_html($opsiKelas, $kelas) ?></select></div>
        <button class="btn btn-primary" type="submit">Tampilkan</button>
    </form>
</div>

<?php if (!$rekap): ?>
    <div class="card"><p class="empty">Belum ada mata kuliah. Tambahkan di menu Mata kuliah, lalu buat sesi pertemuannya.</p></div>
<?php else:
    $memenuhi = count(array_filter($rekap['rows'], fn($r) => $r['memenuhi'])); ?>
<div class="grid grid-4">
    <div class="stat netral"><div class="lbl">Mahasiswa</div><div class="num"><?= count($rekap['rows']) ?></div></div>
    <div class="stat netral"><div class="lbl">Pertemuan selesai</div><div class="num"><?= $rekap['selesai'] ?> <small class="muted">/ <?= $rekap['total'] ?></small></div></div>
    <div class="stat hadir"><div class="lbl">Memenuhi minimal <?= $rekap['minimal'] ?> hadir</div><div class="num"><?= $memenuhi ?></div></div>
    <div class="stat alpa"><div class="lbl">Belum memenuhi</div><div class="num"><?= count($rekap['rows']) - $memenuhi ?></div></div>
</div>
<div class="card flush">
    <div class="card-head"><h2><?= e($rekap['mk']['nama']) ?></h2><?= legenda_status() ?></div>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Mahasiswa</th><th>Kehadiran per pertemuan</th><th class="n">Hadir</th><th class="n">Telat</th><th class="n">Alpa</th><th class="n">%</th><th>Minimal</th><th></th></tr></thead>
            <tbody>
            <?php if (!$rekap['rows']): ?><tr><td colspan="8" class="empty">Belum ada mahasiswa pada kelas peserta mata kuliah ini.</td></tr><?php endif; ?>
            <?php foreach ($rekap['rows'] as $r): ?>
                <tr>
                    <td><?= e($r['nama']) ?><span class="sub"><?= e($r['nim']) ?> · <?= e($r['kelas'] ?: '-') ?></span></td>
                    <td><?= strip_pertemuan($r['status'], $rekap['total']) ?></td>
                    <td class="n"><b><?= (int)$r['jml_hadir'] ?></b></td>
                    <td class="n"><?= (int)$r['terlambat'] ?></td>
                    <td class="n"><?= (int)$r['alpa'] ?></td>
                    <td class="n"><?= (int)$r['persen'] ?>%</td>
                    <td><span class="badge badge-<?= $r['memenuhi'] ? 'green' : 'slate' ?>"><?= $r['memenuhi'] ? 'Terpenuhi' : 'Belum (' . (int)$r['jml_hadir'] . '/' . $rekap['minimal'] . ')' ?></span></td>
                    <td class="actions"><a class="btn btn-sm" href="<?= e(url('admin/absensi.php?mahasiswa_id=' . $r['id'] . '&matakuliah_id=' . $mkId)) ?>">Detail</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
