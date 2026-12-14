<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login(['admin', 'superadmin']);

$errors = [];
$edit   = ['id' => 0, 'kode' => '', 'nama' => '', 'jurusan_id' => (int)($_GET['jurusan_id'] ?? 0) ?: null];
$jurusanList = q('SELECT id, kode, nama FROM jurusan ORDER BY kode')->fetchAll();
$fJur = (int)($_GET['jurusan_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $aksi = (string)($_POST['aksi'] ?? '');
    $id   = (int)($_POST['id'] ?? 0);

    if ($aksi === 'hapus') {
        $p = q('SELECT * FROM prodi WHERE id = ?', [$id])->fetch();
        if (!$p) {
            flash('danger', 'Prodi tidak ditemukan.');
        } else {
            $pakai = (int)q('SELECT COUNT(*) FROM kelas WHERE prodi_id = ?', [$id])->fetchColumn()
                   + (int)q('SELECT COUNT(*) FROM matakuliah WHERE prodi_id = ?', [$id])->fetchColumn();
            if ($pakai > 0) {
                flash('danger', 'Prodi ' . $p['kode'] . ' masih dipakai oleh kelas atau mata kuliah. Pindahkan atau hapus dulu.');
            } else {
                q('DELETE FROM prodi WHERE id = ?', [$id]);
                audit('prodi_hapus', $p['kode'] . ' ' . $p['nama']);
                flash('success', 'Prodi ' . $p['nama'] . ' dihapus.');
            }
        }
        redirect('admin/prodi.php');
    }

    if ($aksi === 'simpan') {
        $edit = ['id' => $id, 'kode' => strtoupper(trim((string)($_POST['kode'] ?? ''))), 'nama' => trim((string)($_POST['nama'] ?? '')),
                 'jurusan_id' => (int)($_POST['jurusan_id'] ?? 0) ?: null];
        if ($edit['jurusan_id'] !== null && !q('SELECT 1 FROM jurusan WHERE id = ?', [$edit['jurusan_id']])->fetch()) {
            $errors[] = 'Jurusan tidak ditemukan.';
        }
        if (!preg_match('/^[A-Z0-9._-]{1,20}$/', $edit['kode'])) {
            $errors[] = 'Kode wajib diisi (maksimal 20 karakter: huruf, angka, titik, minus).';
        }
        if ($edit['nama'] === '' || mb_strlen($edit['nama']) > 120) {
            $errors[] = 'Nama prodi wajib diisi (maksimal 120 karakter).';
        }
        if (q('SELECT 1 FROM prodi WHERE kode = ? AND id <> ?', [$edit['kode'], $id])->fetch()) {
            $errors[] = 'Kode prodi sudah dipakai.';
        }
        if (!$errors) {
            if ($id > 0) {
                q('UPDATE prodi SET kode = ?, nama = ?, jurusan_id = ? WHERE id = ?', [$edit['kode'], $edit['nama'], $edit['jurusan_id'], $id]);
                audit('prodi_ubah', $edit['kode']);
                flash('success', 'Prodi diperbarui.');
            } else {
                q('INSERT INTO prodi (kode, nama, jurusan_id) VALUES (?,?,?)', [$edit['kode'], $edit['nama'], $edit['jurusan_id']]);
                audit('prodi_tambah', $edit['kode']);
                flash('success', 'Prodi ' . $edit['nama'] . ' ditambahkan.');
            }
            redirect('admin/prodi.php');
        }
    }
} elseif (isset($_GET['ubah'])) {
    $r = q('SELECT * FROM prodi WHERE id = ?', [(int)$_GET['ubah']])->fetch();
    if ($r) {
        $edit = $r;
    }
}

$rows = q('SELECT p.*, j.kode AS jur_kode, j.nama AS jur_nama,
                  (SELECT COUNT(*) FROM kelas k WHERE k.prodi_id = p.id) AS jml_kelas,
                  (SELECT COUNT(*) FROM matakuliah m WHERE m.prodi_id = p.id) AS jml_mk
           FROM prodi p LEFT JOIN jurusan j ON j.id = p.jurusan_id
           ' . ($fJur ? 'WHERE p.jurusan_id = ' . $fJur : '') . ' ORDER BY j.kode, p.kode')->fetchAll();
$opsiJur = ['0' => '- belum dikelompokkan -'];
foreach ($jurusanList as $jr) {
    $opsiJur[$jr['id']] = $jr['kode'] . ' - ' . $jr['nama'];
}

$pageTitle  = 'Prodi';
$pageDesc   = 'Program studi di bawah jurusan, dipakai untuk mengelompokkan kelas dan mata kuliah.';
$activeMenu = 'prodi';
require __DIR__ . '/../includes/header.php';
?>
<?php if ($fJur): ?><div class="alert alert-info">Menampilkan prodi satu jurusan. <a href="<?= e(url('admin/prodi.php')) ?>">Tampilkan semua</a></div><?php endif; ?>
<?php foreach ($errors as $err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endforeach; ?>
<div class="split split-kanan">
    <div class="card flush">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Kode</th><th>Nama prodi</th><th>Jurusan</th><th class="n">Kelas</th><th class="n">Mata kuliah</th><th></th></tr></thead>
                <tbody>
                <?php if (!$rows): ?><tr><td colspan="6" class="empty">Belum ada prodi. Tambahkan lewat formulir di samping.</td></tr><?php endif; ?>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><b><?= e($r['kode']) ?></b></td>
                        <td><?= e($r['nama']) ?></td>
                        <td><?= $r['jur_kode'] ? e($r['jur_kode']) . '<span class="sub">' . e($r['jur_nama']) . '</span>' : '<span class="sub">-</span>' ?></td>
                        <td class="n"><?= (int)$r['jml_kelas'] ?></td>
                        <td class="n"><?= (int)$r['jml_mk'] ?></td>
                        <td class="actions">
                            <a class="btn btn-sm" href="?ubah=<?= (int)$r['id'] ?>">Ubah</a>
                            <form method="post" class="inline" data-confirm="Hapus prodi <?= e($r['nama']) ?>?">
                                <?= csrf_field() ?><input type="hidden" name="aksi" value="hapus"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                <button class="btn btn-sm btn-danger" type="submit">Hapus</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <h2><?= $edit['id'] ? 'Ubah prodi' : 'Tambah prodi' ?></h2>
        <form method="post">
            <?= csrf_field() ?><input type="hidden" name="aksi" value="simpan"><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
            <label class="form-label" for="kode">Kode</label>
            <input class="input" id="kode" name="kode" value="<?= e($edit['kode']) ?>" maxlength="20" required>
            <label class="form-label" for="jur">Jurusan</label>
            <select class="input" id="jur" name="jurusan_id"><?= opsi_html($opsiJur, (string)(int)$edit['jurusan_id']) ?></select>
            <label class="form-label" for="nama">Nama prodi</label>
            <input class="input" id="nama" name="nama" value="<?= e($edit['nama']) ?>" maxlength="120" required>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Simpan</button>
                <?php if ($edit['id']): ?><a class="btn" href="<?= e(url('admin/prodi.php')) ?>">Batal</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
