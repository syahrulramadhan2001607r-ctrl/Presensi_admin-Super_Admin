<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/ai_client.php';
require_once __DIR__ . '/../includes/validator.php';
require_login(['admin', 'superadmin']);

$id   = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$data = ['nim' => '', 'nama' => '', 'kelas' => '', 'email' => '', 'status_aktif' => 1];
if ($id > 0) {
    $row = q('SELECT * FROM mahasiswa WHERE id = ?', [$id])->fetch();
    if (!$row) {
        flash('danger', 'Data mahasiswa tidak ditemukan.');
        redirect('admin/mahasiswa.php');
    }
    $data = $row;
}
$kelasList = q('SELECT nama FROM kelas ORDER BY nama')->fetchAll(PDO::FETCH_COLUMN);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $data['nim']          = trim((string)($_POST['nim'] ?? ''));
    $data['nama']         = trim((string)($_POST['nama'] ?? ''));
    $data['kelas']        = trim((string)($_POST['kelas'] ?? ''));
    $data['email']        = email_normal((string)($_POST['email'] ?? ''));
    $data['status_aktif'] = isset($_POST['status_aktif']) ? 1 : 0;
    $pw = (string)($_POST['password_akun'] ?? '');

    if (!preg_match('/^[A-Za-z0-9._-]{3,30}$/', $data['nim'])) {
        $errors[] = 'NIM wajib diisi (3-30 karakter: huruf, angka, titik, minus, garis bawah).';
    }
    if ($data['nama'] === '' || mb_strlen($data['nama']) > 120) {
        $errors[] = 'Nama wajib diisi (maksimal 120 karakter).';
    }
    if ($data['kelas'] !== '' && !in_array($data['kelas'], $kelasList, true)) {
        $errors[] = 'Pilih kelas dari daftar. Tambahkan dulu di menu Kelas bila belum ada.';
    }
    if ($data['email'] !== '') {
        if (($err = validasi_email($data['email'])) !== null) {
            $errors[] = $err;
        } elseif (q('SELECT 1 FROM mahasiswa WHERE LOWER(email) = ? AND id <> ?', [$data['email'], $id])->fetch()) {
            $errors[] = 'Email sudah dipakai mahasiswa lain.';
        }
    }
    if ($pw !== '' && ($err = password_error($pw))) {
        $errors[] = 'Password aplikasi: ' . $err;
    }
    if (q('SELECT 1 FROM mahasiswa WHERE nim = ? AND id <> ?', [$data['nim'], $id])->fetch()) {
        $errors[] = 'NIM sudah terdaftar.';
    }
    if (!$errors) {
        if ($id > 0) {
            // Data wajah di layanan AI dikunci per NIM: bila NIM berubah, wajah harus didaftarkan ulang.
            $lama = q('SELECT nim FROM mahasiswa WHERE id = ?', [$id])->fetchColumn();
            $resetWajah = $lama !== false && $lama !== $data['nim'] && wajah_terdaftar_row($id) !== null;
            if ($resetWajah) {
                ai_hapus((string)$lama);
                q('DELETE FROM mahasiswa_wajah WHERE mahasiswa_id = ?', [$id]);
            }
            q('UPDATE mahasiswa SET nim=?, nama=?, kelas=?, email=?, status_aktif=? WHERE id=?', [$data['nim'], $data['nama'], $data['kelas'], $data['email'] !== '' ? $data['email'] : null, $data['status_aktif'], $id]);
            audit('mahasiswa_ubah', $data['nim'] . ' ' . $data['nama']);
            flash('success', 'Data mahasiswa diperbarui.' . ($resetWajah ? ' NIM berubah, jadi data wajah direset dan perlu didaftarkan ulang di aplikasi.' : ''));
        } else {
            q('INSERT INTO mahasiswa (nim, nama, kelas, email, status_aktif) VALUES (?,?,?,?,?)', [$data['nim'], $data['nama'], $data['kelas'], $data['email'] !== '' ? $data['email'] : null, $data['status_aktif']]);
            $id = (int)db()->lastInsertId();
            audit('mahasiswa_tambah', $data['nim'] . ' ' . $data['nama']);
            flash('success', 'Mahasiswa ditambahkan. Password awal akun aplikasi = NIM.');
            if ($pw === '') {
                $pw = $data['nim'];
            }
        }
        if ($pw !== '') {
            $hash = password_hash($pw, PASSWORD_DEFAULT);
            if (q('SELECT 1 FROM mahasiswa_akun WHERE mahasiswa_id = ?', [$id])->fetch()) {
                q('UPDATE mahasiswa_akun SET password_hash = ? WHERE mahasiswa_id = ?', [$hash, $id]);
                q('DELETE FROM mahasiswa_token WHERE mahasiswa_id = ?', [$id]);
            } else {
                q('INSERT INTO mahasiswa_akun (mahasiswa_id, password_hash) VALUES (?,?)', [$id, $hash]);
            }
            audit('mahasiswa_akun_password', $data['nim']);
        }
        redirect('admin/mahasiswa.php');
    }
}
$opsiKelas = ['' => '- belum ada kelas -'];
foreach ($kelasList as $k) {
    $opsiKelas[$k] = $k;
}
$pageTitle  = $id > 0 ? 'Ubah mahasiswa' : 'Tambah mahasiswa';
$activeMenu = 'mahasiswa';
require __DIR__ . '/../includes/header.php';
?>
<div class="card" style="max-width:640px">
    <?php foreach ($errors as $err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endforeach; ?>
    <form method="post" novalidate>
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>">
        <div class="form-row">
            <div><label class="form-label" for="nim">NIM</label><input class="input" id="nim" name="nim" value="<?= e($data['nim']) ?>" maxlength="30" required></div>
            <div><label class="form-label" for="kelas">Kelas</label><select class="input" id="kelas" name="kelas"><?= opsi_html($opsiKelas, (string)$data['kelas']) ?></select></div>
        </div>
        <label class="form-label" for="nama">Nama lengkap</label>
        <input class="input" id="nama" name="nama" value="<?= e($data['nama']) ?>" maxlength="120" required>
        <label class="form-label" for="email">Email (opsional)</label>
        <input class="input" type="email" id="email" name="email" value="<?= e($data['email']) ?>" maxlength="120" autocomplete="off">
        <label class="form-label" for="pw">Password aplikasi</label>
        <input class="input" type="password" id="pw" name="password_akun" autocomplete="new-password" placeholder="<?= $id ? 'kosongkan bila tidak diubah' : 'kosongkan = NIM' ?>">
        <div class="form-help">Minimal 8 karakter, huruf dan angka. Mengubah password mengeluarkan mahasiswa dari semua perangkat.</div>
        <label class="checkbox" style="margin-top:.8rem"><input type="checkbox" name="status_aktif" value="1" <?= $data['status_aktif'] ? 'checked' : '' ?>>Mahasiswa aktif</label>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit">Simpan</button>
            <a class="btn" href="<?= e(url('admin/mahasiswa.php')) ?>">Batal</a>
        </div>
    </form>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
