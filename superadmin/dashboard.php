<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/ai_client.php';
require_login(['superadmin']);

$n = fn(string $t) => (int)q("SELECT COUNT(*) FROM $t")->fetchColumn();
$ver = db_driver() === 'mysql' ? (string)q('SELECT VERSION()')->fetchColumn() : 'SQLite ' . (string)q('SELECT sqlite_version()')->fetchColumn();
$audit = q('SELECT * FROM audit_log ORDER BY id DESC LIMIT 10')->fetchAll();
$terakhir = get_config('backup_terakhir', '');
$ai = ai_health();
$wajahTerdaftar = (int)q('SELECT COUNT(*) FROM mahasiswa_wajah')->fetchColumn();

$pageTitle  = 'Ringkasan sistem';
$activeMenu = 's_dashboard';
require __DIR__ . '/../includes/header.php';
?>
<div class="grid grid-4">
    <div class="stat netral"><div class="lbl">Akun admin</div><div class="num"><?= (int)q("SELECT COUNT(*) FROM users WHERE status_aktif = 1")->fetchColumn() ?></div></div>
    <div class="stat netral"><div class="lbl">Mahasiswa</div><div class="num"><?= $n('mahasiswa') ?></div></div>
    <div class="stat netral"><div class="lbl">Sesi</div><div class="num"><?= $n('sesi_presensi') ?></div></div>
    <div class="stat netral"><div class="lbl">Catatan absensi</div><div class="num"><?= $n('presensi') ?></div></div>
</div>
<div class="grid grid-main">
    <div class="card flush">
        <div class="card-head"><h2>Aktivitas terbaru</h2><a class="btn btn-sm" href="<?= e(url('superadmin/audit.php')) ?>">Audit log</a></div>
        <div class="table-wrap"><table class="table"><thead><tr><th>Waktu</th><th>Pengguna</th><th>Aksi</th><th>Target</th></tr></thead><tbody>
        <?php foreach ($audit as $a): ?>
            <tr><td><?= e(waktu_id($a['waktu'])) ?></td><td><?= e($a['actor_username'] ?: '-') ?></td><td><?= e($a['aksi']) ?></td><td><?= e(mb_strimwidth((string)$a['target'], 0, 70, '…')) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$audit): ?><tr><td colspan="4" class="empty">Belum ada aktivitas.</td></tr><?php endif; ?>
        </tbody></table></div>
    </div>
    <div class="card">
        <h2>Sistem</h2>
        <p class="muted">Database: <b><?= e($ver) ?></b><br>PHP: <b><?= e(PHP_VERSION) ?></b><br>Zona waktu: <b><?= e(date_default_timezone_get()) ?></b><br>
            Backup terakhir: <b><?= $terakhir ? e(waktu_id($terakhir)) : 'belum pernah' ?></b><br>
            Layanan AI wajah: <span class="badge badge-<?= ($ai['ok'] && $ai['kunci_valid']) ? 'green' : 'red' ?>"><?= ($ai['ok'] && $ai['kunci_valid']) ? 'Aktif' : ($ai['ok'] ? 'Kunci ditolak' : 'Tidak aktif') ?></span>
            <?= wajah_wajib() ? '' : '<span class="badge badge-slate">Verifikasi dimatikan</span>' ?><br>
            Wajah terdaftar: <b><?= $wajahTerdaftar ?></b> dari <?= $n('mahasiswa') ?> mahasiswa</p>
        <p><a class="btn btn-primary" href="<?= e(url('superadmin/backup.php')) ?>"><?= ikon('backup') ?>Backup data</a></p>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
