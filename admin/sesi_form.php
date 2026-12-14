<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login(['admin', 'superadmin']);

$id   = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$data = ['matakuliah_id' => (int)($_GET['matakuliah_id'] ?? 0), 'pertemuan_ke' => '', 'nama' => '', 'tanggal' => date('Y-m-d'),
         'jam_mulai' => '08:00', 'jam_selesai' => '10:00', 'kelas' => '', 'wilayah_id' => 0, 'toleransi_menit' => '', 'status_aktif' => 1];

if ($id > 0) {
    $row = q('SELECT * FROM sesi_presensi WHERE id = ?', [$id])->fetch();
    if (!$row) {
        flash('danger', 'Sesi tidak ditemukan.');
        redirect('admin/sesi.php');
    }
    $data = $row;
    $data['jam_mulai']   = jam_hm($data['jam_mulai']);
    $data['jam_selesai'] = jam_hm($data['jam_selesai']);
}

$mkList = q('SELECT id, kode, nama FROM matakuliah ORDER BY kode')->fetchAll();
$kelasList = q('SELECT nama FROM kelas ORDER BY nama')->fetchAll(PDO::FETCH_COLUMN);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $data['matakuliah_id']   = (int)($_POST['matakuliah_id'] ?? 0);
    $data['pertemuan_ke']    = trim((string)($_POST['pertemuan_ke'] ?? ''));
    $data['nama']            = trim((string)($_POST['nama'] ?? ''));
    $data['tanggal']         = trim((string)($_POST['tanggal'] ?? ''));
    $data['jam_mulai']       = trim((string)($_POST['jam_mulai'] ?? ''));
    $data['jam_selesai']     = trim((string)($_POST['jam_selesai'] ?? ''));
    $data['kelas']           = trim((string)($_POST['kelas'] ?? ''));
    $data['wilayah_id']      = (int)($_POST['wilayah_id'] ?? 0);
    $data['toleransi_menit'] = trim((string)($_POST['toleransi_menit'] ?? ''));
    $data['status_aktif']    = isset($_POST['status_aktif']) ? 1 : 0;

    $mk = $data['matakuliah_id'] > 0 ? q('SELECT * FROM matakuliah WHERE id = ?', [$data['matakuliah_id']])->fetch() : null;
    if ($data['matakuliah_id'] > 0 && !$mk) {
        $errors[] = 'Mata kuliah tidak ditemukan.';
    }
    $pert = null;
    if ($data['pertemuan_ke'] !== '') {
        if (!ctype_digit($data['pertemuan_ke']) || (int)$data['pertemuan_ke'] < 1 || (int)$data['pertemuan_ke'] > 60) {
            $errors[] = 'Pertemuan ke- harus angka 1-60.';
        } else {
            $pert = (int)$data['pertemuan_ke'];
        }
    }
    if ($mk && $pert === null) {
        $pert = pertemuan_berikutnya((int)$mk['id'], $data['kelas']);
        $data['pertemuan_ke'] = (string)$pert;
    }
    $tol = null;
    if ($data['toleransi_menit'] !== '') {
        if (!ctype_digit($data['toleransi_menit']) || (int)$data['toleransi_menit'] > 240) {
            $errors[] = 'Toleransi terlambat harus 0-240 menit (kosongkan untuk memakai pengaturan umum).';
        } else {
            $tol = (int)$data['toleransi_menit'];
        }
    }
    $dt = DateTime::createFromFormat('Y-m-d', $data['tanggal']);
    if (!$dt || $dt->format('Y-m-d') !== $data['tanggal']) {
        $errors[] = 'Tanggal tidak valid.';
    }
    $jamOk = fn(string $j) => (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $j);
    if (!$jamOk($data['jam_mulai']) || !$jamOk($data['jam_selesai'])) {
        $errors[] = 'Jam mulai dan jam selesai harus berformat HH:MM.';
    } elseif ($data['jam_selesai'] <= $data['jam_mulai']) {
        $errors[] = 'Jam selesai harus setelah jam mulai.';
    }
    if ($data['kelas'] !== '' && !in_array($data['kelas'], $kelasList, true)) {
        $errors[] = 'Kelas tidak dikenal. Pilih dari daftar atau "Semua kelas peserta".';
    }
    if ($data['wilayah_id'] > 0 && !wilayah_by_id($data['wilayah_id'])) {
        $errors[] = 'Wilayah absen tidak ditemukan.';
    }
    $nama = $data['nama'];
    if ($mk && $nama === '') {
        $nama = nama_sesi_otomatis($mk['nama'], $pert, $data['kelas']);
    }
    if ($nama === '' || mb_strlen($nama) > 50) {
        $errors[] = 'Pilih mata kuliah, atau isi nama sesi (maksimal 50 karakter).';
    }
    if (!$errors && $mk && $pert !== null && ($g = galat_urutan_sesi((int)$mk['id'], $data['kelas'], $pert, $data['tanggal'], $data['jam_mulai'], $data['jam_selesai'], $id))) {
        $errors[] = $g;
    }
    if (!$errors && $mk && $pert !== null && q('SELECT 1 FROM sesi_presensi WHERE matakuliah_id = ? AND kelas = ? AND pertemuan_ke = ? AND id <> ?',
            [$mk['id'], $data['kelas'], $pert, $id])->fetch()) {
        $errors[] = 'Pertemuan ' . $pert . ' untuk mata kuliah dan kelas ini sudah ada.';
    }
    if (!$errors && q('SELECT 1 FROM sesi_presensi WHERE tanggal = ? AND nama = ? AND id <> ?', [$data['tanggal'], $nama, $id])->fetch()) {
        $errors[] = 'Sudah ada sesi bernama sama pada tanggal itu. Ubah nama atau pertemuannya.';
    }

    if (!$errors) {
        $mulai = $data['jam_mulai'] . ':00';
        $selesai = $data['jam_selesai'] . ':00';
        $mkId = $mk ? (int)$mk['id'] : null;
        $db = db();
        $db->beginTransaction();
        try {
            if ($id > 0) {
                $lama = q('SELECT * FROM sesi_presensi WHERE id = ?', [$id])->fetch();
                // sesi yang jam selesainya dimajukan/diundur: proses alpa dihitung ulang bila belum ada alpa tercatat
                q('UPDATE sesi_presensi SET matakuliah_id=?, pertemuan_ke=?, nama=?, tanggal=?, jam_mulai=?, jam_selesai=?, kelas=?, wilayah_id=?, toleransi_menit=?, status_aktif=? WHERE id=?',
                    [$mkId, $pert, $nama, $data['tanggal'], $mulai, $selesai, $data['kelas'], $data['wilayah_id'] ?: null, $tol, $data['status_aktif'], $id]);
                // salinan nama/tanggal pada tabel presensi harus ikut berubah
                q('UPDATE presensi SET sesi = ?, tanggal = ? WHERE sesi_id = ?', [$nama, $data['tanggal'], $id]);
                if (substr((string)$lama['tanggal'], 0, 10) !== $data['tanggal'] || jam_detik($lama['jam_selesai']) !== $selesai) {
                    // jadwal berubah: hapus alpa otomatis lama dan biarkan dihitung ulang setelah sesi berakhir
                    q("DELETE FROM presensi WHERE sesi_id = ? AND status = 'alpa' AND transaction_id LIKE 'alpa-%'", [$id]);
                    q('UPDATE sesi_presensi SET alpa_diproses = 0 WHERE id = ?', [$id]);
                }
                audit('sesi_ubah', $nama . ' ' . $data['tanggal']);
                flash('success', 'Sesi diperbarui.');
            } else {
                q('INSERT INTO sesi_presensi (matakuliah_id, pertemuan_ke, nama, tanggal, jam_mulai, jam_selesai, kelas, wilayah_id, toleransi_menit, status_aktif) VALUES (?,?,?,?,?,?,?,?,?,?)',
                    [$mkId, $pert, $nama, $data['tanggal'], $mulai, $selesai, $data['kelas'], $data['wilayah_id'] ?: null, $tol, $data['status_aktif']]);
                audit('sesi_tambah', $nama . ' ' . $data['tanggal']);
                flash('success', 'Sesi dibuat: ' . $nama . '.');
            }
            $db->commit();
        } catch (Throwable $ex) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $ex;
        }
        redirect('admin/sesi.php');
    }
}

$opsiMk = ['0' => '- tanpa mata kuliah -'];
foreach ($mkList as $m) {
    $opsiMk[$m['id']] = matkul_label($m);
}
$opsiWilayah = opsi_wilayah('Area bawaan (Konfigurasi)');
$opsiKelas = ['' => 'Semua kelas peserta mata kuliah'];
foreach ($kelasList as $k) {
    $opsiKelas[$k] = $k;
}

$pageTitle  = $id > 0 ? 'Ubah sesi' : 'Buat sesi';
$activeMenu = 'sesi';
require __DIR__ . '/../includes/header.php';
?>
<div class="card" style="max-width:760px">
    <?php foreach ($errors as $err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endforeach; ?>
    <form method="post" novalidate>
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>">
        <div class="form-row">
            <div><label class="form-label" for="mk">Mata kuliah</label>
                <select class="input" id="mk" name="matakuliah_id"><?= opsi_html($opsiMk, (string)(int)$data['matakuliah_id']) ?></select></div>
            <div><label class="form-label" for="pk">Pertemuan ke-</label>
                <input class="input" type="number" id="pk" name="pertemuan_ke" min="1" max="60" value="<?= e((string)($data['pertemuan_ke'] ?? '')) ?>" placeholder="otomatis">
                <div class="form-help">Kosongkan untuk nomor berikutnya.</div></div>
        </div>
        <label class="form-label" for="kelas">Kelas</label>
        <select class="input" id="kelas" name="kelas"><?= opsi_html($opsiKelas, (string)$data['kelas']) ?></select>
        <label class="form-label" for="wil">Wilayah absen</label>
        <select class="input" id="wil" name="wilayah_id"><?= opsi_html($opsiWilayah, (string)(int)($data['wilayah_id'] ?? 0)) ?></select>
        <div class="form-help">Mahasiswa hanya bisa absen bila berada di dalam radius wilayah ini. Kelola di menu <a href="<?= e(url('admin/wilayah.php')) ?>">Wilayah absen</a>.</div>
        <div class="form-row three">
            <div><label class="form-label" for="tanggal">Tanggal</label>
                <input class="input" type="date" id="tanggal" name="tanggal" value="<?= e($data['tanggal']) ?>" required></div>
            <div><label class="form-label" for="jm">Jam mulai</label>
                <input class="input" type="time" id="jm" name="jam_mulai" value="<?= e($data['jam_mulai']) ?>" required></div>
            <div><label class="form-label" for="js">Jam selesai</label>
                <input class="input" type="time" id="js" name="jam_selesai" value="<?= e($data['jam_selesai']) ?>" required></div>
        </div>
        <div class="form-row">
            <div><label class="form-label" for="tol">Toleransi terlambat (menit)</label>
                <input class="input" type="number" id="tol" name="toleransi_menit" min="0" max="240" value="<?= e((string)($data['toleransi_menit'] ?? '')) ?>" placeholder="umum: <?= (int)get_config('toleransi_terlambat', '15') ?>">
                <div class="form-help">Absen setelah jam mulai + toleransi dicatat "Terlambat".</div></div>
            <div><label class="form-label" for="nama">Nama sesi (opsional)</label>
                <input class="input" id="nama" name="nama" maxlength="50" value="<?= e($data['nama']) ?>" placeholder="otomatis dari mata kuliah">
                <div class="form-help">Wajib bila tanpa mata kuliah.</div></div>
        </div>
        <label class="checkbox" style="margin-top:.8rem"><input type="checkbox" name="status_aktif" value="1" <?= $data['status_aktif'] ? 'checked' : '' ?>>Sesi aktif (dapat dipakai absen)</label>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit">Simpan sesi</button>
            <a class="btn" href="<?= e(url('admin/sesi.php')) ?>">Batal</a>
        </div>
    </form>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
