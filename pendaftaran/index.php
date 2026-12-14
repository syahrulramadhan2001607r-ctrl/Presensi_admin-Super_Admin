<?php
/**
 * Daftar pendaftaran mahasiswa dari aplikasi. Admin & Super Admin menyetujui / menolak di sini;
 * hasilnya dikirim ke email pendaftar (lihat proses.php).
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/pendaftaran_service.php';
require_login(['admin', 'superadmin']);

$status = (string)($_GET['status'] ?? 'menunggu');
if (!isset(PENDAFTARAN_STATUS[$status]) && $status !== 'semua') {
    $status = 'menunggu';
}
$cari = trim((string)($_GET['cari'] ?? ''));

$hitung = ['semua' => 0];
foreach (q('SELECT status, COUNT(*) AS n FROM pendaftaran_mhs GROUP BY status')->fetchAll() as $r) {
    $hitung[$r['status']] = (int)$r['n'];
    $hitung['semua'] += (int)$r['n'];
}

$where = ['1=1'];
$params = [];
if ($status !== 'semua') {
    $where[] = 'status = ?';
    $params[] = $status;
}
if ($cari !== '') {
    $where[] = '(nim LIKE ? OR nama LIKE ? OR email LIKE ?)';
    array_push($params, "%$cari%", "%$cari%", "%$cari%");
}
$w = implode(' AND ', $where);
$total = (int)q("SELECT COUNT(*) FROM pendaftaran_mhs WHERE $w", $params)->fetchColumn();
$pg = paginate($total, 20);
$urut = $status === 'menunggu' ? 'created_at ASC' : 'COALESCE(diproses_pada, created_at) DESC';
$rows = q("SELECT * FROM pendaftaran_mhs WHERE $w ORDER BY $urut LIMIT {$pg['limit']} OFFSET {$pg['offset']}", $params)->fetchAll();
$kelasList = q('SELECT nama FROM kelas ORDER BY nama')->fetchAll(PDO::FETCH_COLUMN);

$pageTitle  = 'Pendaftaran mahasiswa';
$pageDesc   = 'Setujui atau tolak pendaftaran dari aplikasi. Mahasiswa menerima surat lewat email yang ia daftarkan.';
$activeMenu = 'pendaftaran';
require __DIR__ . '/../includes/header.php';

$tab = function (string $kode, string $label) use ($status, $hitung, $cari): string {
    $q = http_build_query(array_filter(['status' => $kode, 'cari' => $cari]));
    return '<a class="btn btn-sm' . ($status === $kode ? ' btn-primary' : '') . '" href="?' . e($q) . '">' . e($label) . ' (' . (int)($hitung[$kode] ?? 0) . ')</a> ';
};
$hidden = function (int $id) use ($status, $cari, $pg): string {
    return csrf_field() . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="status" value="' . e($status) . '">'
        . '<input type="hidden" name="cari" value="' . e($cari) . '"><input type="hidden" name="page" value="' . (int)$pg['page'] . '">';
};
$aksiUrl = e(url('pendaftaran/proses.php'));
?>
<?php if (get_config('daftar_perlu_acc', '1') !== '1'): ?>
    <div class="alert alert-warning">Persetujuan pendaftaran sedang <b>dimatikan</b> (Super Admin &gt; Konfigurasi). Pendaftar baru langsung aktif tanpa antrean ini.</div>
<?php endif; ?>
<?php if (get_config('smtp_host', '') === '' && !getenv('PRESENSI_MAIL_DIR')): ?>
    <div class="alert alert-warning">Server email belum diatur, jadi surat ke mahasiswa memakai <code>mail()</code> PHP yang biasanya gagal di XAMPP.
        <?php if (is_superadmin()): ?><a href="<?= e(url('superadmin/konfigurasi.php')) ?>">Atur di Konfigurasi &gt; Email</a>.<?php else: ?>Minta Super Admin mengisi Konfigurasi &gt; Email.<?php endif; ?></div>
<?php endif; ?>

<div class="card flush">
    <div style="padding:.9rem 1rem 0">
        <?= $tab('menunggu', 'Menunggu') . $tab('disetujui', 'Disetujui') . $tab('ditolak', 'Ditolak') . $tab('semua', 'Semua') ?>
    </div>
    <form method="get" class="filters">
        <input type="hidden" name="status" value="<?= e($status) ?>">
        <div class="f"><label>Cari NIM / nama / email</label><input class="input" name="cari" value="<?= e($cari) ?>" placeholder="Ketik kata kunci"></div>
        <button class="btn btn-primary" type="submit">Cari</button>
        <a class="btn" href="<?= e(url('pendaftaran/index.php?status=' . $status)) ?>">Reset</a>
    </form>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Pendaftar</th><th>Email</th><th>Kelas</th><th class="n">Foto</th><th>Masuk</th><th>Status</th><th>Aksi</th></tr></thead>
            <tbody>
            <?php if (!$rows): ?><tr><td colspan="7" class="empty">Tidak ada pendaftaran pada tampilan ini.</td></tr><?php endif; ?>
            <?php foreach ($rows as $r): $menunggu = $r['status'] === 'menunggu'; ?>
                <tr>
                    <td><b><?= e($r['nama']) ?></b><br><small><?= e($r['nim']) ?></small></td>
                    <td><?= e($r['email']) ?></td>
                    <td><?= e($r['kelas']) ?></td>
                    <td class="n"><?= $menunggu ? (int)$r['jumlah_foto'] : '-' ?></td>
                    <td><?= e(waktu_id($r['created_at'])) ?></td>
                    <td>
                        <span class="badge badge-<?= ['menunggu' => 'amber', 'disetujui' => 'green', 'ditolak' => 'red'][$r['status']] ?? 'slate' ?>"><?= e(PENDAFTARAN_STATUS[$r['status']] ?? $r['status']) ?></span>
                        <?php if (!$menunggu): ?>
                            <br><small>oleh <?= e($r['diproses_oleh'] ?: '-') ?>, <?= e(waktu_id($r['diproses_pada'])) ?></small>
                            <?php if ($r['alasan_tolak']): ?><br><small>Alasan: <?= e($r['alasan_tolak']) ?></small><?php endif; ?>
                            <br><span class="badge badge-<?= $r['email_status'] === 'terkirim' ? 'green' : 'red' ?>">Email <?= e($r['email_status']) ?></span>
                            <?php if ($r['email_status'] === 'gagal' && $r['email_error']): ?><br><small><?= e($r['email_error']) ?></small><?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td class="actions">
                        <?php if ($menunggu): ?>
                            <a class="btn btn-sm" href="<?= e(url('pendaftaran/detail.php?id=' . (int)$r['id'])) ?>">Periksa</a>
                            <form method="post" action="<?= $aksiUrl ?>" class="inline" data-confirm="Setujui <?= e($r['nama']) ?>? Akun dibuat dan surat dikirim ke <?= e($r['email']) ?>.">
                                <?= $hidden((int)$r['id']) ?><input type="hidden" name="aksi" value="setujui">
                                <select class="input" name="kelas" aria-label="Kelas"><?= opsi_html(array_combine($kelasList, $kelasList) ?: [], $r['kelas']) ?></select>
                                <button class="btn btn-sm btn-primary" type="submit">Setujui</button>
                            </form>
                            <form method="post" action="<?= $aksiUrl ?>" class="inline" data-confirm="Tolak pendaftaran <?= e($r['nama']) ?>? Surat berisi alasan dikirim ke <?= e($r['email']) ?>.">
                                <?= $hidden((int)$r['id']) ?><input type="hidden" name="aksi" value="tolak">
                                <input class="input" name="alasan" required minlength="5" maxlength="200" placeholder="Alasan penolakan" aria-label="Alasan penolakan">
                                <button class="btn btn-sm btn-danger" type="submit">Tolak</button>
                            </form>
                        <?php else: ?>
                            <form method="post" action="<?= $aksiUrl ?>" class="inline">
                                <?= $hidden((int)$r['id']) ?><input type="hidden" name="aksi" value="kirim_ulang">
                                <button class="btn btn-sm" type="submit">Kirim ulang email</button>
                            </form>
                            <?php if (is_superadmin()): ?>
                            <form method="post" action="<?= $aksiUrl ?>" class="inline" data-confirm="Hapus riwayat pendaftaran ini? Akun mahasiswa yang sudah dibuat tidak ikut terhapus.">
                                <?= $hidden((int)$r['id']) ?><input type="hidden" name="aksi" value="hapus">
                                <button class="btn btn-sm btn-danger" type="submit">Hapus</button>
                            </form>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= pagination_html($pg) ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
