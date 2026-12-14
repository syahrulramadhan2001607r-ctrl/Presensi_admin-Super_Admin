<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login(['admin', 'superadmin']);

$errors = [];
$edit   = ['id' => 0, 'kode' => '', 'nama' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $aksi = (string)($_POST['aksi'] ?? '');
    $id   = (int)($_POST['id'] ?? 0);

    if ($aksi === 'hapus') {
        $p = q('SELECT * FROM jurusan WHERE id = ?', [$id])->fetch();
        if (!$p) {
            flash('danger', 'Jurusan tidak ditemukan.');
        } else {
            $pakai = (int)q('SELECT COUNT(*) FROM prodi WHERE jurusan_id = ?', [$id])->fetchColumn();
            if ($pakai > 0) {
                flash('danger', 'Jurusan ' . $p['kode'] . ' masih dipakai oleh ' . $pakai . ' prodi. Pindahkan atau hapus prodinya dulu.');
            } else {
                q('DELETE FROM jurusan WHERE id = ?', [$id]);
                audit('jurusan_hapus', $p['kode'] . ' ' . $p['nama']);
                flash('success', 'Jurusan ' . $p['nama'] . ' dihapus.');
            }
        }
        redirect('admin/jurusan.php');
    }

    if ($aksi === 'simpan') {
        $edit = ['id' => $id, 'kode' => strtoupper(trim((string)($_POST['kode'] ?? ''))), 'nama' => trim((string)($_POST['nama'] ?? ''))];
        if (!preg_match('/^[A-Z0-9._-]{1,20}$/', $edit['kode'])) {
            $errors[] = 'Kode wajib diisi (maksimal 20 karakter: huruf, angka, titik, minus).';
        }
        if ($edit['nama'] === '' || mb_strlen($edit['nama']) > 120) {
            $errors[] = 'Nama jurusan wajib diisi (maksimal 120 karakter).';
        }
        if (q('SELECT 1 FROM jurusan WHERE kode = ? AND id <> ?', [$edit['kode'], $id])->fetch()) {
            $errors[] = 'Kode jurusan sudah dipakai.';
        }
        if (!$errors) {
            if ($id > 0) {
                q('UPDATE jurusan SET kode = ?, nama = ? WHERE id = ?', [$edit['kode'], $edit['nama'], $id]);
                audit('jurusan_ubah', $edit['kode']);
                flash('success', 'Jurusan diperbarui.');
            } else {
                q('INSERT INTO jurusan (kode, nama) VALUES (?,?)', [$edit['kode'], $edit['nama']]);
                audit('jurusan_tambah', $edit['kode']);
                flash('success', 'Jurusan ' . $edit['nama'] . ' ditambahkan.');
            }
            redirect('admin/jurusan.php');
        }
    }
} elseif (isset($_GET['ubah'])) {
    $r = q('SELECT * FROM jurusan WHERE id = ?', [(int)$_GET['ubah']])->fetch();
    if ($r) {
        $edit = $r;
    }
}

$rows = q('SELECT j.*, (SELECT COUNT(*) FROM prodi p WHERE p.jurusan_id = j.id) AS jml_prodi
           FROM jurusan j ORDER BY j.kode')->fetchAll();

$pageTitle  = 'Jurusan';
$pageDesc   = 'Jurusan menaungi satu atau beberapa program studi (prodi).';
$activeMenu = 'jurusan';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endforeach; ?>
<div class="split split-kanan">
    <div class="card flush">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Kode</th><th>Nama jurusan</th><th class="n">Prodi</th><th></th></tr></thead>
                <tbody>
                <?php if (!$rows): ?><tr><td colspan="4" class="empty">Belum ada jurusan. Tambahkan lewat formulir di samping.</td></tr><?php endif; ?>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><b><?= e($r['kode']) ?></b></td>
                        <td><?= e($r['nama']) ?></td>
                        <td class="n"><a href="<?= e(url('admin/prodi.php?jurusan_id=' . (int)$r['id'])) ?>"><?= (int)$r['jml_prodi'] ?></a></td>
                        <td class="actions">
                            <a class="btn btn-sm" href="?ubah=<?= (int)$r['id'] ?>">Ubah</a>
                            <form method="post" class="inline" data-confirm="Hapus jurusan <?= e($r['nama']) ?>?">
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
        <h2><?= $edit['id'] ? 'Ubah jurusan' : 'Tambah jurusan' ?></h2>
        <form method="post">
            <?= csrf_field() ?><input type="hidden" name="aksi" value="simpan"><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
            <label class="form-label" for="kode">Kode</label>
            <input class="input" id="kode" name="kode" value="<?= e($edit['kode']) ?>" maxlength="20" required>
            <label class="form-label" for="nama">Nama jurusan</label>
            <input class="input" id="nama" name="nama" value="<?= e($edit['nama']) ?>" maxlength="120" required>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Simpan</button>
                <?php if ($edit['id']): ?><a class="btn" href="<?= e(url('admin/jurusan.php')) ?>">Batal</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
