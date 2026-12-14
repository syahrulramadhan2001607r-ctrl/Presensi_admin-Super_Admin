<?php
/** Periksa satu pendaftaran: data diri dan foto wajah yang dikirim dari aplikasi, lalu setujui atau tolak. */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/pendaftaran_service.php';
require_login(['admin', 'superadmin']);

$id = (int)($_GET['id'] ?? 0);
$p = q('SELECT * FROM pendaftaran_mhs WHERE id = ?', [$id])->fetch();
if (!$p) {
    flash('danger', 'Data pendaftaran tidak ditemukan.');
    redirect('pendaftaran/index.php');
}
$menunggu = $p['status'] === 'menunggu';
$foto = $menunggu ? pendaftaran_foto_daftar($id) : [];
$kelasList = q('SELECT nama FROM kelas ORDER BY nama')->fetchAll(PDO::FETCH_COLUMN);
$nimAda = (bool)q('SELECT 1 FROM mahasiswa WHERE nim = ?', [$p['nim']])->fetchColumn();
$emailAda = (bool)q('SELECT 1 FROM mahasiswa WHERE LOWER(email) = ?', [email_normal($p['email'])])->fetchColumn();

$pageTitle  = 'Periksa pendaftaran';
$pageDesc   = $p['nama'] . ' (' . $p['nim'] . ')';
$activeMenu = 'pendaftaran';
$pageActions = '<a class="btn" href="' . e(url('pendaftaran/index.php')) . '">Kembali ke daftar</a>';
require __DIR__ . '/../includes/header.php';
$aksiUrl = e(url('pendaftaran/proses.php'));
?>
<div class="split split-kanan">
    <div class="card">
        <h2>Data pendaftar</h2>
        <table class="table">
            <tr><th style="width:9rem">NIM</th><td><?= e($p['nim']) ?></td></tr>
            <tr><th>Nama</th><td><?= e($p['nama']) ?></td></tr>
            <tr><th>Kelas dipilih</th><td><?= e($p['kelas']) ?></td></tr>
            <tr><th>Email</th><td><?= e($p['email']) ?></td></tr>
            <tr><th>Masuk</th><td><?= e(waktu_id($p['created_at'])) ?></td></tr>
            <tr><th>Status</th><td><?= e(PENDAFTARAN_STATUS[$p['status']] ?? $p['status']) ?><?= $p['alasan_tolak'] ? ': ' . e($p['alasan_tolak']) : '' ?></td></tr>
        </table>
        <?php if ($menunggu && $nimAda): ?><div class="alert alert-danger" style="margin-top:1rem">NIM ini sudah ada di data mahasiswa. Tolak pendaftaran ini, atau hapus data mahasiswa yang lama dulu.</div><?php endif; ?>
        <?php if ($menunggu && $emailAda): ?><div class="alert alert-danger" style="margin-top:1rem">Email ini sudah dipakai mahasiswa lain. Tolak pendaftaran ini dengan alasan yang sesuai.</div><?php endif; ?>

        <h2 style="margin-top:1.4rem">Foto wajah (<?= count($foto) ?>)</h2>
        <?php if ($foto): ?>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(130px,1fr));gap:.6rem">
                <?php foreach ($foto as $f): $u = e(url('pendaftaran/foto.php?id=' . $id . '&f=' . rawurlencode($f['nama']))); ?>
                    <a href="<?= $u ?>" target="_blank" rel="noopener"><img src="<?= $u ?>" alt="Foto wajah <?= e($f['nama']) ?>" loading="lazy"
                        style="width:100%;aspect-ratio:3/4;object-fit:cover;border-radius:8px;border:1px solid var(--line)"></a>
                <?php endforeach; ?>
            </div>
            <div class="form-help">Foto sudah lolos pemeriksaan layanan AI (wajah terdeteksi dan asli). Saat disetujui, wajah didaftarkan otomatis dan foto dihapus dari server.</div>
        <?php else: ?>
            <p class="form-help"><?= $menunggu ? 'Tidak ada foto pada pendaftaran ini. Mahasiswa mendaftarkan wajah dari aplikasi setelah masuk.' : 'Foto dihapus dari server setelah pendaftaran diproses.' ?></p>
        <?php endif; ?>
    </div>

    <div class="card">
        <?php if ($menunggu): ?>
            <h2>Setujui</h2>
            <form method="post" action="<?= $aksiUrl ?>">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="aksi" value="setujui"><input type="hidden" name="ke" value="detail">
                <label class="form-label" for="kelas">Kelas</label>
                <select class="input" id="kelas" name="kelas"><?= opsi_html(array_combine($kelasList, $kelasList) ?: [], $p['kelas']) ?></select>
                <div class="form-help">Akun dibuat dan surat dikirim ke <b><?= e($p['email']) ?></b>.</div>
                <button class="btn btn-primary btn-block" type="submit" style="margin-top:.6rem" <?= ($nimAda || $emailAda) ? 'disabled' : '' ?>>Setujui pendaftaran</button>
            </form>
            <h2 style="margin-top:1.4rem">Tolak</h2>
            <form method="post" action="<?= $aksiUrl ?>" data-confirm="Tolak pendaftaran ini? Surat berisi alasan dikirim ke <?= e($p['email']) ?>.">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="aksi" value="tolak">
                <label class="form-label" for="alasan">Alasan penolakan</label>
                <textarea class="input" id="alasan" name="alasan" rows="4" required minlength="5" maxlength="200" placeholder="Mis. NIM tidak ditemukan di data akademik."></textarea>
                <div class="form-help">Alasan ini dibaca mahasiswa di surat email dan di aplikasi.</div>
                <button class="btn btn-danger btn-block" type="submit" style="margin-top:.6rem">Tolak pendaftaran</button>
            </form>
        <?php else: ?>
            <h2>Surat email</h2>
            <p>Status: <b><?= e($p['email_status']) ?></b><?= $p['email_error'] ? ' (' . e($p['email_error']) . ')' : '' ?></p>
            <form method="post" action="<?= $aksiUrl ?>">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="aksi" value="kirim_ulang">
                <button class="btn btn-block" type="submit">Kirim ulang email</button>
            </form>
        <?php endif; ?>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
