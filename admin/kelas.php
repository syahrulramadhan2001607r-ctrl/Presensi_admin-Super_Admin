<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login(['admin', 'superadmin']);

/** Hanya pembuat kelas (atau superadmin) yang boleh mengubah/menghapus. Kelas lama tanpa pemilik dapat dikelola semua admin. */
function boleh_kelola_kelas(array $k): bool
{
    if (is_superadmin() || $k['dibuat_oleh'] === null || $k['dibuat_oleh'] === '') {
        return true;
    }
    return (int)$k['dibuat_oleh'] === (int)(current_user()['id'] ?? 0);
}

$errors = [];
$edit   = ['id' => 0, 'nama' => '', 'prodi_id' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $aksi = (string)($_POST['aksi'] ?? '');
    $id   = (int)($_POST['id'] ?? 0);

    if ($aksi === 'hapus') {
        $k = q('SELECT * FROM kelas WHERE id = ?', [$id])->fetch();
        if (!$k) {
            flash('danger', 'Kelas tidak ditemukan.');
        } elseif (!boleh_kelola_kelas($k)) {
            flash('danger', 'Kelas ' . $k['nama'] . ' hanya dapat dihapus oleh admin yang membuatnya.');
        } else {
            $pakai = (int)q('SELECT COUNT(*) FROM mahasiswa WHERE kelas = ?', [$k['nama']])->fetchColumn()
                   + (int)q('SELECT COUNT(*) FROM sesi_presensi WHERE kelas = ?', [$k['nama']])->fetchColumn();
            if ($pakai > 0) {
                flash('danger', 'Kelas ' . $k['nama'] . ' masih dipakai mahasiswa atau sesi. Pindahkan mahasiswanya atau hapus sesinya dulu.');
            } else {
                q('DELETE FROM matakuliah_kelas WHERE kelas = ?', [$k['nama']]);
                q('DELETE FROM kelas WHERE id = ?', [$id]);
                audit('kelas_hapus', $k['nama']);
                flash('success', 'Kelas ' . $k['nama'] . ' dihapus.');
            }
        }
        redirect('admin/kelas.php');
    }

    if ($aksi === 'simpan') {
        $edit = ['id' => $id, 'nama' => trim((string)($_POST['nama'] ?? '')), 'prodi_id' => (string)($_POST['prodi_id'] ?? '')];
        $lama = $id > 0 ? q('SELECT * FROM kelas WHERE id = ?', [$id])->fetch() : null;
        if ($id > 0 && !$lama) {
            $errors[] = 'Kelas tidak ditemukan.';
        } elseif ($lama && !boleh_kelola_kelas($lama)) {
            $errors[] = 'Kelas ' . $lama['nama'] . ' hanya dapat diubah oleh admin yang membuatnya.';
        }
        if ($edit['nama'] === '' || mb_strlen($edit['nama']) > 50) {
            $errors[] = 'Nama kelas wajib diisi (maksimal 50 karakter).';
        }
        if (q('SELECT 1 FROM kelas WHERE nama = ? AND id <> ?', [$edit['nama'], $id])->fetch()) {
            $errors[] = 'Nama kelas sudah ada.';
        }
        $prodiId = $edit['prodi_id'] !== '' ? (int)$edit['prodi_id'] : null;
        if ($prodiId && !q('SELECT 1 FROM prodi WHERE id = ?', [$prodiId])->fetch()) {
            $errors[] = 'Prodi tidak valid.';
        }
        if (!$errors) {
            if ($lama) {
                $db = db();
                $db->beginTransaction();
                try {
                    q('UPDATE kelas SET nama = ?, prodi_id = ? WHERE id = ?', [$edit['nama'], $prodiId, $id]);
                    if ($lama['nama'] !== $edit['nama']) {
                        // nama kelas dipakai sebagai teks di tabel lain, ikut diperbarui
                        q('UPDATE mahasiswa SET kelas = ? WHERE kelas = ?', [$edit['nama'], $lama['nama']]);
                        q('UPDATE sesi_presensi SET kelas = ? WHERE kelas = ?', [$edit['nama'], $lama['nama']]);
                        q('UPDATE matakuliah_kelas SET kelas = ? WHERE kelas = ?', [$edit['nama'], $lama['nama']]);
                    }
                    $db->commit();
                } catch (Throwable $ex) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $ex;
                }
                audit('kelas_ubah', $lama['nama'] . ' -> ' . $edit['nama']);
                flash('success', 'Kelas diperbarui.');
            } else {
                q('INSERT INTO kelas (nama, prodi_id, dibuat_oleh) VALUES (?,?,?)', [$edit['nama'], $prodiId, (int)(current_user()['id'] ?? 0) ?: null]);
                audit('kelas_tambah', $edit['nama']);
                flash('success', 'Kelas ' . $edit['nama'] . ' ditambahkan.');
            }
            redirect('admin/kelas.php');
        }
    }
} elseif (isset($_GET['ubah'])) {
    $r = q('SELECT * FROM kelas WHERE id = ?', [(int)$_GET['ubah']])->fetch();
    if ($r && !boleh_kelola_kelas($r)) {
        flash('danger', 'Kelas ' . $r['nama'] . ' hanya dapat diubah oleh admin yang membuatnya.');
        redirect('admin/kelas.php');
    }
    if ($r) {
        $edit = $r;
    }
}

$prodi = q('SELECT id, kode, nama FROM prodi ORDER BY kode')->fetchAll();
$opsiProdi = ['' => '- tanpa prodi -'];
foreach ($prodi as $p) {
    $opsiProdi[$p['id']] = $p['kode'] . ' - ' . $p['nama'];
}
$rows = q('SELECT k.*, p.kode AS prodi_kode, u.nama_lengkap AS pembuat,
                  (SELECT COUNT(*) FROM mahasiswa m WHERE m.kelas = k.nama) AS jml_mhs
           FROM kelas k LEFT JOIN prodi p ON p.id = k.prodi_id LEFT JOIN users u ON u.id = k.dibuat_oleh ORDER BY k.nama')->fetchAll();

$pageTitle  = 'Kelas';
$pageDesc   = 'Kelas hanya dapat diubah atau dihapus oleh admin yang membuatnya (dan super admin). Mengganti nama otomatis memperbarui mahasiswa, sesi, dan mata kuliah.';
$activeMenu = 'kelas';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endforeach; ?>
<div class="split split-kanan">
    <div class="card flush">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Kelas</th><th>Prodi</th><th>Dibuat oleh</th><th class="n">Mahasiswa</th><th></th></tr></thead>
                <tbody>
                <?php if (!$rows): ?><tr><td colspan="5" class="empty">Belum ada kelas. Tambahkan lewat formulir di samping.</td></tr><?php endif; ?>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><b><?= e($r['nama']) ?></b></td>
                        <td><?= e($r['prodi_kode'] ?? '-') ?></td>
                        <td><?= $r['pembuat'] ? e($r['pembuat']) : '<span class="sub">-</span>' ?></td>
                        <td class="n"><?= (int)$r['jml_mhs'] ?></td>
                        <td class="actions">
                            <a class="btn btn-sm" href="<?= e(url('admin/mahasiswa.php?kelas=' . urlencode($r['nama']))) ?>">Mahasiswa</a>
                            <?php if (boleh_kelola_kelas($r)): ?>
                            <a class="btn btn-sm" href="?ubah=<?= (int)$r['id'] ?>">Ubah</a>
                            <form method="post" class="inline" data-confirm="Hapus kelas <?= e($r['nama']) ?>?">
                                <?= csrf_field() ?><input type="hidden" name="aksi" value="hapus"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                <button class="btn btn-sm btn-danger" type="submit">Hapus</button>
                            </form>
                            <?php else: ?><span class="sub" title="Hanya pembuat kelas yang dapat mengubah atau menghapus">Terkunci</span><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <h2><?= $edit['id'] ? 'Ubah kelas' : 'Tambah kelas' ?></h2>
        <form method="post">
            <?= csrf_field() ?><input type="hidden" name="aksi" value="simpan"><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
            <label class="form-label" for="nama">Nama kelas</label>
            <input class="input" id="nama" name="nama" value="<?= e($edit['nama']) ?>" maxlength="50" required>
            <label class="form-label" for="prodi_id">Prodi</label>
            <select class="input" id="prodi_id" name="prodi_id"><?= opsi_html($opsiProdi, (string)($edit['prodi_id'] ?? '')) ?></select>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Simpan</button>
                <?php if ($edit['id']): ?><a class="btn" href="<?= e(url('admin/kelas.php')) ?>">Batal</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
