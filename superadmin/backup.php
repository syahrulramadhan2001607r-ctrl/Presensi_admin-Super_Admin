<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/backup.php';
require_login(['superadmin']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $kecuali = isset($_POST['dengan_sesi']) ? [] : ['mahasiswa_token', 'login_attempts'];
    session_write_close();
    $nama = 'backup_' . date('Ymd_His') . '.sql';
    header('Content-Type: application/sql; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $nama . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    $ringkas = backup_tulis($out, $kecuali);
    fclose($out);
    // audit tidak memerlukan sesi yang sudah ditutup (data pengguna tetap terbaca)
    audit('backup_unduh', $nama . ' (' . array_sum($ringkas) . ' baris, ' . count($ringkas) . ' tabel)');
    set_config('backup_terakhir', date('Y-m-d H:i:s'));
    exit;
}

$tabel = [];
foreach (backup_daftar_tabel() as $t) {
    $tabel[$t] = (int)q('SELECT COUNT(*) FROM `' . str_replace('`', '', $t) . '`')->fetchColumn();
}
$terakhir = get_config('backup_terakhir', '');
$pageTitle  = 'Backup data';
$pageDesc   = 'Unduh salinan seluruh database. Simpan di tempat aman, berkas berisi data mahasiswa dan hash password.';
$activeMenu = 's_backup';
require __DIR__ . '/../includes/header.php';
?>
<div class="split">
    <div class="card">
        <h2>Backup database (.sql)</h2>
        <p class="muted">Terakhir diunduh: <b><?= $terakhir ? e(waktu_id($terakhir)) : 'belum pernah' ?></b></p>
        <form method="post">
            <?= csrf_field() ?>
            <label class="checkbox"><input type="checkbox" name="dengan_sesi" value="1">Sertakan token login mahasiswa dan percobaan login</label>
            <div class="form-actions"><button class="btn btn-primary" type="submit"><?= ikon('unduh') ?>Unduh backup SQL</button></div>
        </form>
        <h3 style="margin-top:1.4rem">Memulihkan</h3>
        <p class="muted">Buka phpMyAdmin, pilih database, tab <b>Impor</b>, pilih berkas backup ini. Tabel lama akan diganti isinya.</p>
        <h3 style="margin-top:1rem">Salinan untuk dibaca di Excel</h3>
        <p><a class="btn" href="<?= e(url('admin/ekspor.php?jenis=absensi&format=xlsx')) ?>"><?= ikon('unduh') ?>Seluruh absensi (.xlsx)</a></p>
    </div>
    <div class="card flush">
        <div class="card-head"><h2>Isi database</h2></div>
        <div class="table-wrap"><table class="table"><thead><tr><th>Tabel</th><th class="n">Baris</th></tr></thead><tbody>
        <?php foreach ($tabel as $t => $n): ?><tr><td><?= e($t) ?></td><td class="n"><?= $n ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
