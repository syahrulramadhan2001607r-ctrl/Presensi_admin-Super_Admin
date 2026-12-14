<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login(['admin', 'superadmin']);

$errors = [];
$edit   = ['id' => 0, 'kode' => '', 'nama' => '', 'dosen' => '', 'sks' => 3, 'prodi_id' => '', 'minimal_hadir' => (int)get_config('minimal_hadir', '16')];
$editKelas = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $aksi = (string)($_POST['aksi'] ?? '');
    $id   = (int)($_POST['id'] ?? 0);

    if ($aksi === 'hapus') {
        $m = q('SELECT * FROM matakuliah WHERE id = ?', [$id])->fetch();
        if (!$m) {
            flash('danger', 'Mata kuliah tidak ditemukan.');
        } else {
            $jmlSesi = (int)q('SELECT COUNT(*) FROM sesi_presensi WHERE matakuliah_id = ?', [$id])->fetchColumn();
            if ($jmlSesi > 0 && ($_POST['hapus_sesi'] ?? '') !== '1') {
                flash('danger', 'Mata kuliah ini punya ' . $jmlSesi . ' sesi. Centang "hapus juga sesi dan absensinya" bila ingin tetap menghapus.');
            } else {
                foreach (q('SELECT * FROM sesi_presensi WHERE matakuliah_id = ?', [$id])->fetchAll() as $s) {
                    hapus_sesi_beserta_absensi($s);
                }
                q('DELETE FROM matakuliah_kelas WHERE matakuliah_id = ?', [$id]);
                q('DELETE FROM matakuliah WHERE id = ?', [$id]);
                audit('matakuliah_hapus', $m['kode'] . ' ' . $m['nama'] . ' (sesi dihapus: ' . $jmlSesi . ')');
                flash('success', 'Mata kuliah ' . $m['nama'] . ' dihapus.');
            }
        }
        redirect('admin/matakuliah.php');
    }

    if ($aksi === 'simpan') {
        $edit = [
            'id' => $id, 'kode' => strtoupper(trim((string)($_POST['kode'] ?? ''))), 'nama' => trim((string)($_POST['nama'] ?? '')),
            'dosen' => trim((string)($_POST['dosen'] ?? '')), 'sks' => (int)($_POST['sks'] ?? 0),
            'prodi_id' => (string)($_POST['prodi_id'] ?? ''), 'minimal_hadir' => (int)($_POST['minimal_hadir'] ?? 16),
        ];
        $editKelas = array_values(array_unique(array_map('strval', (array)($_POST['kelas'] ?? []))));
        if (!preg_match('/^[A-Z0-9._-]{1,20}$/', $edit['kode'])) {
            $errors[] = 'Kode wajib diisi (maksimal 20 karakter: huruf, angka, titik, minus).';
        }
        if ($edit['nama'] === '' || mb_strlen($edit['nama']) > 120) {
            $errors[] = 'Nama mata kuliah wajib diisi (maksimal 120 karakter).';
        }
        if (mb_strlen($edit['dosen']) > 100) {
            $errors[] = 'Nama dosen maksimal 100 karakter.';
        }
        if ($edit['sks'] < 0 || $edit['sks'] > 20) {
            $errors[] = 'SKS harus 0-20.';
        }
        if ($edit['minimal_hadir'] < 1 || $edit['minimal_hadir'] > 60) {
            $errors[] = 'Minimal hadir harus 1-60 pertemuan.';
        }
        $valid = q('SELECT nama FROM kelas')->fetchAll(PDO::FETCH_COLUMN);
        $editKelas = array_values(array_intersect($editKelas, $valid));
        if (!$editKelas) {
            $errors[] = 'Pilih minimal satu kelas peserta.';
        }
        // Kode yang sama boleh dipakai untuk kelas yang berbeda, tetapi satu kelas tidak boleh punya dua mata kuliah dengan kode yang sama.
        foreach ($editKelas as $k) {
            $bentrok = q('SELECT m.nama FROM matakuliah m JOIN matakuliah_kelas mk ON mk.matakuliah_id = m.id WHERE m.kode = ? AND mk.kelas = ? AND m.id <> ?',
                [$edit['kode'], $k, $id])->fetchColumn();
            if ($bentrok !== false) {
                $errors[] = 'Kelas ' . $k . ' sudah memiliki mata kuliah berkode ' . $edit['kode'] . ' (' . $bentrok . ').';
            }
        }
        $prodiId = $edit['prodi_id'] !== '' ? (int)$edit['prodi_id'] : null;
        if (!$errors) {
            $db = db();
            $db->beginTransaction();
            try {
                if ($id > 0) {
                    q('UPDATE matakuliah SET kode=?, nama=?, dosen=?, sks=?, prodi_id=?, minimal_hadir=? WHERE id=?',
                        [$edit['kode'], $edit['nama'], $edit['dosen'] ?: null, $edit['sks'], $prodiId, $edit['minimal_hadir'], $id]);
                } else {
                    q('INSERT INTO matakuliah (kode, nama, dosen, sks, prodi_id, minimal_hadir) VALUES (?,?,?,?,?,?)',
                        [$edit['kode'], $edit['nama'], $edit['dosen'] ?: null, $edit['sks'], $prodiId, $edit['minimal_hadir']]);
                    $id = (int)$db->lastInsertId();
                }
                q('DELETE FROM matakuliah_kelas WHERE matakuliah_id = ?', [$id]);
                foreach ($editKelas as $k) {
                    q('INSERT INTO matakuliah_kelas (matakuliah_id, kelas) VALUES (?,?)', [$id, $k]);
                }
                $db->commit();
            } catch (Throwable $ex) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                throw $ex;
            }
            audit(($_POST['id'] ?? 0) ? 'matakuliah_ubah' : 'matakuliah_tambah', $edit['kode'] . ' ' . $edit['nama']);
            flash('success', 'Mata kuliah ' . $edit['nama'] . ' disimpan.');
            redirect('admin/matakuliah.php');
        }
    }
} elseif (isset($_GET['ubah'])) {
    $r = q('SELECT * FROM matakuliah WHERE id = ?', [(int)$_GET['ubah']])->fetch();
    if ($r) {
        $edit = $r;
        $editKelas = q('SELECT kelas FROM matakuliah_kelas WHERE matakuliah_id = ?', [$r['id']])->fetchAll(PDO::FETCH_COLUMN);
    }
}

$prodi = q('SELECT id, kode, nama FROM prodi ORDER BY kode')->fetchAll();
$opsiProdi = ['' => '- tanpa prodi -'];
foreach ($prodi as $p) {
    $opsiProdi[$p['id']] = $p['kode'] . ' - ' . $p['nama'];
}
$semuaKelas = q('SELECT nama FROM kelas ORDER BY nama')->fetchAll(PDO::FETCH_COLUMN);
$rows = q('SELECT m.*, p.kode AS prodi_kode,
                  (SELECT COUNT(*) FROM sesi_presensi s WHERE s.matakuliah_id = m.id) AS jml_sesi
           FROM matakuliah m LEFT JOIN prodi p ON p.id = m.prodi_id ORDER BY m.kode, m.id')->fetchAll();
$kelasMk = [];
foreach (q('SELECT matakuliah_id, kelas FROM matakuliah_kelas ORDER BY kelas')->fetchAll() as $r) {
    $kelasMk[$r['matakuliah_id']][] = $r['kelas'];
}

$pageTitle  = 'Mata kuliah';
$pageDesc   = 'Mahasiswa hanya melihat mata kuliah yang dipilih untuk kelasnya.';
$pageActions = '<a class="btn" href="' . e(url('admin/ekspor.php?jenis=matakuliah&format=xlsx')) . '">' . ikon('unduh') . 'Excel (.xlsx)</a>';
$activeMenu = 'matkul';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endforeach; ?>
<div class="split split-kanan">
    <div class="card flush">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Kode</th><th>Mata kuliah</th><th>Kelas</th><th class="n">Sesi</th><th></th></tr></thead>
                <tbody>
                <?php if (!$rows): ?><tr><td colspan="5" class="empty">Belum ada mata kuliah. Tambahkan lewat formulir di samping.</td></tr><?php endif; ?>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><b><?= e($r['kode']) ?></b></td>
                        <td><?= e($r['nama']) ?><span class="sub"><?= e(trim(($r['dosen'] ?: 'Dosen belum diisi') . ($r['sks'] ? ' · ' . (int)$r['sks'] . ' SKS' : ''), ' ·')) ?></span></td>
                        <td><span class="chips"><?php foreach ($kelasMk[$r['id']] ?? [] as $kn): ?><span class="chip"><?= e($kn) ?></span><?php endforeach; ?><?php if (empty($kelasMk[$r['id']])): ?><span class="sub">-</span><?php endif; ?></span></td>
                        <td class="n"><?= (int)$r['jml_sesi'] ?><span class="sub">min. hadir <?= (int)$r['minimal_hadir'] ?></span></td>
                        <td class="actions">
                            <a class="btn btn-sm" href="<?= e(url('admin/rekap.php?matakuliah_id=' . $r['id'])) ?>">Rekap</a>
                            <a class="btn btn-sm" href="?ubah=<?= (int)$r['id'] ?>">Ubah</a>
                            <form method="post" class="inline" data-confirm="Hapus mata kuliah <?= e($r['nama']) ?>?<?= $r['jml_sesi'] ? ' Seluruh sesi dan absensinya ikut terhapus.' : '' ?>">
                                <?= csrf_field() ?><input type="hidden" name="aksi" value="hapus"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                <?php if ($r['jml_sesi']): ?><input type="hidden" name="hapus_sesi" value="1"><?php endif; ?>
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
        <h2><?= $edit['id'] ? 'Ubah mata kuliah' : 'Tambah mata kuliah' ?></h2>
        <form method="post">
            <?= csrf_field() ?><input type="hidden" name="aksi" value="simpan"><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
            <div class="form-row">
                <div><label class="form-label" for="kode">Kode</label>
                    <input class="input" id="kode" name="kode" value="<?= e($edit['kode']) ?>" maxlength="20" required></div>
                <div><label class="form-label" for="sks">SKS</label>
                    <input class="input" type="number" id="sks" name="sks" value="<?= (int)$edit['sks'] ?>" min="0" max="20"></div>
            </div>
            <label class="form-label" for="nama">Nama mata kuliah</label>
            <input class="input" id="nama" name="nama" value="<?= e($edit['nama']) ?>" maxlength="120" required>
            <label class="form-label" for="dosen">Dosen pengampu</label>
            <input class="input" id="dosen" name="dosen" value="<?= e($edit['dosen'] ?? '') ?>" maxlength="100">
            <div class="form-row">
                <div><label class="form-label" for="prodi_id">Prodi</label>
                    <select class="input" id="prodi_id" name="prodi_id"><?= opsi_html($opsiProdi, (string)($edit['prodi_id'] ?? '')) ?></select></div>
                <div><label class="form-label" for="minimal_hadir">Minimal hadir</label>
                    <input class="input" type="number" id="minimal_hadir" name="minimal_hadir" value="<?= (int)$edit['minimal_hadir'] ?>" min="1" max="60"></div>
            </div>
            <label class="form-label">Kelas peserta</label>
            <div class="checks">
                <?php foreach ($semuaKelas as $k): ?>
                    <label class="checkbox"><input type="checkbox" name="kelas[]" value="<?= e($k) ?>" <?= in_array($k, $editKelas, true) ? 'checked' : '' ?>><?= e($k) ?></label>
                <?php endforeach; ?>
                <?php if (!$semuaKelas): ?><span class="form-help">Belum ada kelas. Buat dulu di menu Kelas.</span><?php endif; ?>
            </div>
            <p class="form-help">Kode yang sama boleh dipakai lagi untuk kelas lain, misalnya dengan dosen yang berbeda.</p>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Simpan</button>
                <?php if ($edit['id']): ?><a class="btn" href="<?= e(url('admin/matakuliah.php')) ?>">Batal</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
