<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login(['admin', 'superadmin']);

$errors = [];
$f = ['matakuliah_id' => (int)($_GET['matakuliah_id'] ?? 0), 'kelas' => '', 'wilayah_id' => 0, 'mulai_tanggal' => date('Y-m-d'), 'jumlah' => 16, 'jarak_hari' => 7,
      'jam_mulai' => '08:00', 'jam_selesai' => '10:00', 'toleransi_menit' => '', 'dari_pertemuan' => 1];

$mkList = q('SELECT id, kode, nama FROM matakuliah ORDER BY kode')->fetchAll();
$kelasList = q('SELECT nama FROM kelas ORDER BY nama')->fetchAll(PDO::FETCH_COLUMN);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach (['mulai_tanggal', 'jam_mulai', 'jam_selesai', 'kelas', 'toleransi_menit'] as $k) {
        $f[$k] = trim((string)($_POST[$k] ?? ''));
    }
    foreach (['matakuliah_id', 'jumlah', 'jarak_hari', 'dari_pertemuan', 'wilayah_id'] as $k) {
        $f[$k] = (int)($_POST[$k] ?? 0);
    }
    $mk = q('SELECT * FROM matakuliah WHERE id = ?', [$f['matakuliah_id']])->fetch();
    if (!$mk) {
        $errors[] = 'Pilih mata kuliah.';
    }
    if ($f['kelas'] === '' || !in_array($f['kelas'], $kelasList, true)) {
        $errors[] = 'Pilih satu kelas.';
    }
    if ($f['wilayah_id'] > 0 && !wilayah_by_id($f['wilayah_id'])) {
        $errors[] = 'Wilayah absen tidak ditemukan.';
    }
    if ($f['jumlah'] < 1 || $f['jumlah'] > 30) {
        $errors[] = 'Jumlah pertemuan 1-30.';
    }
    if ($f['jarak_hari'] < 1 || $f['jarak_hari'] > 31) {
        $errors[] = 'Jarak antar pertemuan 1-31 hari.';
    }
    if ($f['dari_pertemuan'] < 1 || $f['dari_pertemuan'] + $f['jumlah'] - 1 > 60) {
        $errors[] = 'Nomor pertemuan melebihi 60.';
    }
    $dt = DateTime::createFromFormat('Y-m-d', $f['mulai_tanggal']);
    if (!$dt || $dt->format('Y-m-d') !== $f['mulai_tanggal']) {
        $errors[] = 'Tanggal mulai tidak valid.';
    }
    $jamOk = fn(string $j) => (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $j);
    if (!$jamOk($f['jam_mulai']) || !$jamOk($f['jam_selesai']) || $f['jam_selesai'] <= $f['jam_mulai']) {
        $errors[] = 'Jam mulai/selesai tidak valid (selesai harus setelah mulai).';
    }
    $tol = null;
    if ($f['toleransi_menit'] !== '') {
        if (!ctype_digit($f['toleransi_menit']) || (int)$f['toleransi_menit'] > 240) {
            $errors[] = 'Toleransi 0-240 menit.';
        } else {
            $tol = (int)$f['toleransi_menit'];
        }
    }
    if (!$errors) {
        $maksAda = (int)q('SELECT MAX(pertemuan_ke) FROM sesi_presensi WHERE matakuliah_id = ? AND kelas = ?', [$mk['id'], $f['kelas']])->fetchColumn();
        if ($f['dari_pertemuan'] > $maksAda + 1) {
            $errors[] = 'Pertemuan harus berurutan: mulai dari pertemuan ' . ($maksAda + 1) . ' (atau lebih kecil).';
        }
    }
    if (!$errors) {
        $dibuat = 0;
        $lewat  = 0;
        $db = db();
        $db->beginTransaction();
        try {
            for ($i = 0; $i < $f['jumlah']; $i++) {
                $pert = $f['dari_pertemuan'] + $i;
                $tgl  = (clone $dt)->modify('+' . ($i * $f['jarak_hari']) . ' days')->format('Y-m-d');
                $nama = nama_sesi_otomatis($mk['nama'], $pert, $f['kelas']);
                $ada = q('SELECT 1 FROM sesi_presensi WHERE matakuliah_id = ? AND kelas = ? AND pertemuan_ke = ?', [$mk['id'], $f['kelas'], $pert])->fetch()
                    || q('SELECT 1 FROM sesi_presensi WHERE tanggal = ? AND nama = ?', [$tgl, $nama])->fetch();
                if ($ada) {
                    $lewat++;
                    continue;
                }
                q('INSERT INTO sesi_presensi (matakuliah_id, pertemuan_ke, nama, tanggal, jam_mulai, jam_selesai, kelas, wilayah_id, toleransi_menit, status_aktif) VALUES (?,?,?,?,?,?,?,?,?,1)',
                    [$mk['id'], $pert, $nama, $tgl, $f['jam_mulai'] . ':00', $f['jam_selesai'] . ':00', $f['kelas'], $f['wilayah_id'] ?: null, $tol]);
                $dibuat++;
            }
            $db->commit();
        } catch (Throwable $ex) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $ex;
        }
        audit('sesi_massal', $mk['kode'] . ' ' . $f['kelas'] . ': ' . $dibuat . ' sesi');
        flash('success', $dibuat . ' sesi dibuat' . ($lewat ? ', ' . $lewat . ' dilewati karena pertemuannya sudah ada' : '') . '.');
        redirect('admin/sesi.php?matakuliah_id=' . $mk['id']);
    }
}

$opsiMk = ['0' => '- pilih mata kuliah -'];
foreach ($mkList as $m) {
    $opsiMk[$m['id']] = matkul_label($m);
}
$opsiWilayah = opsi_wilayah('Area bawaan (Konfigurasi)');
$opsiKelas = ['' => '- pilih kelas -'];
foreach ($kelasList as $k) {
    $opsiKelas[$k] = $k;
}
$pageTitle  = 'Buat banyak pertemuan';
$pageDesc   = 'Membuat jadwal pertemuan berkala sekaligus, misalnya 16 pertemuan setiap minggu.';
$activeMenu = 'sesi';
require __DIR__ . '/../includes/header.php';
?>
<div class="card" style="max-width:760px">
    <?php foreach ($errors as $err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endforeach; ?>
    <form method="post" novalidate>
        <?= csrf_field() ?>
        <div class="form-row">
            <div><label class="form-label" for="mk">Mata kuliah</label><select class="input" id="mk" name="matakuliah_id"><?= opsi_html($opsiMk, (string)$f['matakuliah_id']) ?></select></div>
            <div><label class="form-label" for="kelas">Kelas</label><select class="input" id="kelas" name="kelas"><?= opsi_html($opsiKelas, $f['kelas']) ?></select></div>
        </div>
        <label class="form-label" for="wil">Wilayah absen</label>
        <select class="input" id="wil" name="wilayah_id"><?= opsi_html($opsiWilayah, (string)(int)$f['wilayah_id']) ?></select>
        <div class="form-help">Berlaku untuk semua pertemuan yang dibuat. Mahasiswa harus berada di dalam radius wilayah untuk absen.</div>
        <div class="form-row three">
            <div><label class="form-label" for="jml">Jumlah pertemuan</label><input class="input" type="number" id="jml" name="jumlah" min="1" max="30" value="<?= (int)$f['jumlah'] ?>"></div>
            <div><label class="form-label" for="dp">Mulai dari pertemuan</label><input class="input" type="number" id="dp" name="dari_pertemuan" min="1" max="60" value="<?= (int)$f['dari_pertemuan'] ?>"></div>
            <div><label class="form-label" for="jh">Jarak (hari)</label><input class="input" type="number" id="jh" name="jarak_hari" min="1" max="31" value="<?= (int)$f['jarak_hari'] ?>"></div>
        </div>
        <div class="form-row three">
            <div><label class="form-label" for="tg">Tanggal pertemuan pertama</label><input class="input" type="date" id="tg" name="mulai_tanggal" value="<?= e($f['mulai_tanggal']) ?>"></div>
            <div><label class="form-label" for="jm">Jam mulai</label><input class="input" type="time" id="jm" name="jam_mulai" value="<?= e($f['jam_mulai']) ?>"></div>
            <div><label class="form-label" for="js">Jam selesai</label><input class="input" type="time" id="js" name="jam_selesai" value="<?= e($f['jam_selesai']) ?>"></div>
        </div>
        <label class="form-label" for="tol">Toleransi terlambat (menit)</label>
        <input class="input" style="max-width:200px" type="number" id="tol" name="toleransi_menit" min="0" max="240" value="<?= e($f['toleransi_menit']) ?>" placeholder="umum: <?= (int)get_config('toleransi_terlambat', '15') ?>">
        <div class="form-actions">
            <button class="btn btn-primary" type="submit">Buat sesi</button>
            <a class="btn" href="<?= e(url('admin/sesi.php')) ?>">Batal</a>
        </div>
    </form>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
