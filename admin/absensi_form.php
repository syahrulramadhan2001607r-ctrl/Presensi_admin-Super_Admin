<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login(['admin', 'superadmin']);

$id  = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$row = null;
if ($id > 0) {
    $row = q('SELECT p.*, m.nim, m.nama AS mhs_nama FROM presensi p JOIN mahasiswa m ON m.id = p.mahasiswa_id WHERE p.id = ?', [$id])->fetch();
    if (!$row) {
        flash('danger', 'Catatan absensi tidak ditemukan.');
        redirect('admin/absensi.php');
    }
}
$sesiId = $row ? (int)($row['sesi_id'] ?? 0) : (int)($_GET['sesi_id'] ?? $_POST['sesi_id'] ?? 0);
$sesi   = $sesiId > 0 ? q('SELECT s.*, k.nama AS mk_nama FROM sesi_presensi s LEFT JOIN matakuliah k ON k.id = s.matakuliah_id WHERE s.id = ?', [$sesiId])->fetch() : null;

$data = [
    'mahasiswa_id' => (int)($row['mahasiswa_id'] ?? 0), 'status' => $row['status'] ?? 'manual',
    'waktu' => $row ? date('Y-m-d\TH:i', strtotime($row['waktu'])) : date('Y-m-d\TH:i'),
    'keterangan' => $row['keterangan'] ?? '', 'alamat' => $row['alamat'] ?? '',
];
if (!$row && $sesi) {
    // waktu bawaan: jam mulai sesi bila belum berlangsung, selain itu sekarang
    $data['waktu'] = date('Y-m-d\TH:i');
}
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $data['mahasiswa_id'] = $row ? (int)$row['mahasiswa_id'] : (int)($_POST['mahasiswa_id'] ?? 0);
    $data['status']       = (string)($_POST['status'] ?? '');
    $data['waktu']        = trim((string)($_POST['waktu'] ?? ''));
    $data['keterangan']   = trim((string)($_POST['keterangan'] ?? ''));
    $data['alamat']       = trim((string)($_POST['alamat'] ?? ''));

    if (!isset(STATUS_LABEL[$data['status']])) {
        $errors[] = 'Status tidak valid.';
    }
    $dt = DateTime::createFromFormat('Y-m-d\TH:i', $data['waktu']);
    if (!$dt) {
        $errors[] = 'Waktu absen tidak valid.';
    }
    if (mb_strlen($data['keterangan']) > 200 || mb_strlen($data['alamat']) > 250) {
        $errors[] = 'Keterangan maksimal 200 karakter dan lokasi 250 karakter.';
    }
    $mhs = q('SELECT * FROM mahasiswa WHERE id = ?', [$data['mahasiswa_id']])->fetch();
    if (!$mhs) {
        $errors[] = 'Pilih mahasiswa.';
    }
    if (!$row && !$sesi) {
        $errors[] = 'Pilih sesi terlebih dahulu.';
    }
    if (!$row && $mhs && $sesi && q('SELECT 1 FROM presensi WHERE sesi_id = ? AND mahasiswa_id = ?', [$sesi['id'], $mhs['id']])->fetch()) {
        $errors[] = 'Mahasiswa ini sudah punya catatan absensi di sesi tersebut. Ubah catatan yang ada.';
    }
    if (!$errors && !$row && $sesi && ($g = galat_urutan_absensi($sesi))) {
        $errors[] = $g;
    }
    if (!$errors) {
        $waktu = $dt->format('Y-m-d H:i:s');
        if ($row) {
            q('UPDATE presensi SET status = ?, waktu = ?, keterangan = ?, alamat = ? WHERE id = ?',
                [$data['status'], $waktu, $data['keterangan'] ?: null, $data['alamat'] ?: null, $id]);
            audit('absensi_ubah', $row['nim'] . ' ' . $row['sesi'] . ' -> ' . $data['status']);
            flash('success', 'Absensi ' . $row['mhs_nama'] . ' diperbarui.');
        } else {
            q('INSERT INTO presensi (mahasiswa_id, tanggal, sesi, sesi_id, waktu, status, transaction_id, keterangan, alamat) VALUES (?,?,?,?,?,?,?,?,?)',
                [$mhs['id'], substr((string)$sesi['tanggal'], 0, 10), $sesi['nama'], $sesi['id'], $waktu, $data['status'], uuid4(),
                 $data['keterangan'] ?: 'Diinput admin', $data['alamat'] ?: null]);
            audit('absensi_tambah', $mhs['nim'] . ' ' . $sesi['nama'] . ' ' . $data['status']);
            flash('success', 'Absensi ' . $mhs['nama'] . ' ditambahkan.');
        }
        redirect('admin/absensi.php' . ($sesiId ? '?sesi_id=' . $sesiId : ''));
    }
}

$sesiOpsi = ['0' => '- pilih sesi -'];
foreach (q("SELECT s.id, s.nama, s.tanggal, s.kelas FROM sesi_presensi s ORDER BY s.tanggal DESC, s.jam_mulai LIMIT 300")->fetchAll() as $s) {
    $sesiOpsi[$s['id']] = tgl_id($s['tanggal']) . ' · ' . $s['nama'];
}
$mhsOpsi = ['0' => '- pilih mahasiswa -'];
if ($sesi && !$row) {
    $sudah = q('SELECT mahasiswa_id FROM presensi WHERE sesi_id = ?', [$sesi['id']])->fetchAll(PDO::FETCH_COLUMN);
    foreach (sesi_peserta($sesi) as $m) {
        if (!in_array($m['id'], $sudah)) {
            $mhsOpsi[$m['id']] = $m['nim'] . ' - ' . $m['nama'];
        }
    }
}
$pageTitle  = $row ? 'Ubah absensi' : 'Absen manual';
$pageDesc   = $row ? $row['mhs_nama'] . ' (' . $row['nim'] . ') · ' . $row['sesi'] : 'Catat kehadiran untuk mahasiswa yang tidak bisa absen lewat aplikasi.';
$activeMenu = 'absensi';
require __DIR__ . '/../includes/header.php';
?>
<div class="card" style="max-width:640px">
    <?php foreach ($errors as $err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endforeach; ?>
    <?php if (!$row && !$sesi): ?>
        <form method="get">
            <label class="form-label" for="sesi">Sesi pertemuan</label>
            <select class="input" id="sesi" name="sesi_id" onchange="this.form.submit()"><?= opsi_html($sesiOpsi, '0') ?></select>
            <div class="form-help">Pilih sesi dulu, lalu daftar mahasiswa peserta akan muncul.</div>
        </form>
    <?php else: ?>
    <form method="post" novalidate>
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="sesi_id" value="<?= (int)$sesiId ?>">
        <?php if (!$row): ?>
            <p class="muted">Sesi: <b><?= e($sesi['nama']) ?></b> (<?= e(tgl_id($sesi['tanggal'])) ?>, <?= e(jam_hm($sesi['jam_mulai'])) ?>-<?= e(jam_hm($sesi['jam_selesai'])) ?>)</p>
            <label class="form-label" for="mhs">Mahasiswa</label>
            <select class="input" id="mhs" name="mahasiswa_id"><?= opsi_html($mhsOpsi, (string)$data['mahasiswa_id']) ?></select>
        <?php endif; ?>
        <div class="form-row">
            <div><label class="form-label" for="status">Status</label><select class="input" id="status" name="status"><?= opsi_html(STATUS_LABEL, $data['status']) ?></select></div>
            <div><label class="form-label" for="waktu">Waktu absen</label><input class="input" type="datetime-local" id="waktu" name="waktu" value="<?= e($data['waktu']) ?>"></div>
        </div>
        <label class="form-label" for="alamat">Lokasi (opsional)</label>
        <input class="input" id="alamat" name="alamat" maxlength="250" value="<?= e($data['alamat']) ?>">
        <label class="form-label" for="ket">Keterangan (opsional)</label>
        <input class="input" id="ket" name="keterangan" maxlength="200" value="<?= e($data['keterangan']) ?>">
        <div class="form-actions">
            <button class="btn btn-primary" type="submit">Simpan</button>
            <a class="btn" href="<?= e(url('admin/absensi.php' . ($sesiId ? '?sesi_id=' . $sesiId : ''))) ?>">Batal</a>
        </div>
    </form>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
