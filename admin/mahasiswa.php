<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/ai_client.php';
require_login(['admin', 'superadmin']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $aksi = (string)($_POST['aksi'] ?? '');
    $id   = (int)($_POST['id'] ?? 0);
    $mhs  = q('SELECT * FROM mahasiswa WHERE id = ?', [$id])->fetch();

    if (!$mhs) {
        flash('danger', 'Data mahasiswa tidak ditemukan.');
    } elseif ($aksi === 'toggle') {
        $baru = $mhs['status_aktif'] ? 0 : 1;
        q('UPDATE mahasiswa SET status_aktif = ? WHERE id = ?', [$baru, $id]);
        audit($baru ? 'mahasiswa_aktifkan' : 'mahasiswa_nonaktifkan', $mhs['nim']);
        flash('success', $mhs['nama'] . ($baru ? ' diaktifkan.' : ' dinonaktifkan.'));
    } elseif ($aksi === 'reset_password') {
        $hash = password_hash($mhs['nim'], PASSWORD_DEFAULT);
        if (q('SELECT 1 FROM mahasiswa_akun WHERE mahasiswa_id = ?', [$id])->fetch()) {
            q('UPDATE mahasiswa_akun SET password_hash = ? WHERE mahasiswa_id = ?', [$hash, $id]);
        } else {
            q('INSERT INTO mahasiswa_akun (mahasiswa_id, password_hash) VALUES (?,?)', [$id, $hash]);
        }
        q('DELETE FROM mahasiswa_token WHERE mahasiswa_id = ?', [$id]);
        audit('mahasiswa_reset_password', $mhs['nim']);
        flash('success', 'Password ' . $mhs['nama'] . ' dikembalikan ke NIM.');
    } elseif ($aksi === 'reset_wajah') {
        $aiOk = ai_hapus((string)$mhs['nim']);
        q('DELETE FROM mahasiswa_wajah WHERE mahasiswa_id = ?', [$id]);
        audit('mahasiswa_reset_wajah', $mhs['nim'] . ($aiOk ? '' : ' (layanan AI tidak terjangkau)'));
        flash($aiOk ? 'success' : 'warning', 'Data wajah ' . $mhs['nama'] . ' direset. Mahasiswa dapat mendaftarkan wajah lagi dari aplikasi.'
            . ($aiOk ? '' : ' Layanan AI tidak terjangkau, jadi data lama di sana belum terhapus; pendaftaran ulang akan menimpanya.'));
    } elseif ($aksi === 'hapus') {
        ai_hapus((string)$mhs['nim']);
        q('DELETE FROM mahasiswa_wajah WHERE mahasiswa_id = ?', [$id]);
        q('DELETE FROM presensi WHERE mahasiswa_id = ?', [$id]);
        q('DELETE FROM mahasiswa_token WHERE mahasiswa_id = ?', [$id]);
        q('DELETE FROM mahasiswa_akun WHERE mahasiswa_id = ?', [$id]);
        q('DELETE FROM mahasiswa WHERE id = ?', [$id]);
        audit('mahasiswa_hapus', $mhs['nim'] . ' ' . $mhs['nama']);
        flash('success', 'Mahasiswa ' . $mhs['nama'] . ' beserta riwayat absensinya dihapus.');
    }
    redirect('admin/mahasiswa.php?' . http_build_query(array_filter(['cari' => $_POST['cari'] ?? '', 'kelas' => $_POST['kelas'] ?? '', 'page' => $_POST['page'] ?? ''])));
}

$cari  = trim((string)($_GET['cari'] ?? ''));
$kelas = trim((string)($_GET['kelas'] ?? ''));
$where = ['1=1'];
$params = [];
if ($cari !== '') {
    $where[] = '(m.nim LIKE ? OR m.nama LIKE ?)';
    $params[] = "%$cari%";
    $params[] = "%$cari%";
}
if ($kelas !== '') {
    $where[] = 'm.kelas = ?';
    $params[] = $kelas;
}
$w = implode(' AND ', $where);
$total = (int)q("SELECT COUNT(*) FROM mahasiswa m WHERE $w", $params)->fetchColumn();
$pg = paginate($total, 20);
$rows = q("SELECT m.*, (SELECT COUNT(*) FROM mahasiswa_akun a WHERE a.mahasiswa_id = m.id) AS punya_akun,
                  (SELECT jumlah_foto FROM mahasiswa_wajah w WHERE w.mahasiswa_id = m.id) AS wajah_foto,
                  (SELECT COUNT(*) FROM presensi p WHERE p.mahasiswa_id = m.id AND p.status <> 'alpa') AS jml_hadir,
                  (SELECT COUNT(*) FROM presensi p WHERE p.mahasiswa_id = m.id AND p.status = 'alpa') AS jml_alpa
           FROM mahasiswa m WHERE $w ORDER BY m.kelas, m.nama LIMIT {$pg['limit']} OFFSET {$pg['offset']}", $params)->fetchAll();
$opsiKelas = ['' => 'Semua kelas'];
foreach (q("SELECT nama FROM kelas ORDER BY nama")->fetchAll(PDO::FETCH_COLUMN) as $k) {
    $opsiKelas[$k] = $k;
}

$pageTitle  = 'Mahasiswa';
$pageDesc   = 'Akun aplikasi mahasiswa memakai NIM sebagai username. Password awal sama dengan NIM.';
$pageActions = '<a class="btn" href="' . e(url('admin/ekspor.php?jenis=mahasiswa&format=xlsx')) . '">' . ikon('unduh') . 'Excel (.xlsx)</a>' . '<a class="btn btn-primary" href="' . e(url('admin/mahasiswa_form.php')) . '">' . ikon('tambah') . 'Tambah mahasiswa</a>';
$activeMenu = 'mahasiswa';
require __DIR__ . '/../includes/header.php';
?>
<div class="card flush">
    <form method="get" class="filters">
        <div class="f"><label>Cari NIM / nama</label><input class="input" name="cari" value="<?= e($cari) ?>" placeholder="Ketik kata kunci"></div>
        <div class="f"><label>Kelas</label><select class="input" name="kelas"><?= opsi_html($opsiKelas, $kelas) ?></select></div>
        <button class="btn btn-primary" type="submit">Terapkan</button>
        <a class="btn" href="<?= e(url('admin/mahasiswa.php')) ?>">Reset</a>
    </form>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>NIM</th><th>Nama</th><th>Kelas</th><th>Status</th><th class="n">Hadir</th><th class="n">Alpa</th><th>Akun app</th><th>Wajah</th><th></th></tr></thead>
            <tbody>
            <?php if (!$rows): ?><tr><td colspan="9" class="empty">Tidak ada mahasiswa yang cocok.</td></tr><?php endif; ?>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><?= e($r['nim']) ?></td>
                    <td><?= e($r['nama']) ?></td>
                    <td><?= e($r['kelas'] ?: '-') ?></td>
                    <td><span class="badge badge-<?= $r['status_aktif'] ? 'green' : 'slate' ?>"><?= $r['status_aktif'] ? 'Aktif' : 'Nonaktif' ?></span></td>
                    <td class="n"><?= (int)$r['jml_hadir'] ?></td>
                    <td class="n"><?= (int)$r['jml_alpa'] ?></td>
                    <td><span class="badge badge-<?= $r['punya_akun'] ? 'green' : 'slate' ?>"><?= $r['punya_akun'] ? 'Ada' : 'Belum' ?></span></td>
                    <td><span class="badge badge-<?= $r['wajah_foto'] !== null ? 'green' : 'amber' ?>"><?= $r['wajah_foto'] !== null ? 'Terdaftar' : 'Belum' ?></span></td>
                    <td class="actions">
                        <a class="btn btn-sm" href="<?= e(url('admin/absensi.php?mahasiswa_id=' . $r['id'])) ?>">Absensi</a>
                        <a class="btn btn-sm" href="<?= e(url('admin/mahasiswa_form.php?id=' . $r['id'])) ?>">Ubah</a>
                        <?php foreach ([['toggle', $r['status_aktif'] ? 'Nonaktifkan' : 'Aktifkan', '', ''],
                                        ['reset_password', 'Reset password', 'Kembalikan password ' . $r['nama'] . ' ke NIM?', ''],
                                        ['reset_wajah', 'Reset wajah', 'Hapus data wajah ' . $r['nama'] . '? Mahasiswa harus mendaftarkan wajah lagi dari aplikasi.', ''],
                                        ['hapus', 'Hapus', 'Hapus ' . $r['nama'] . '? Seluruh riwayat absensinya ikut terhapus dan tidak dapat dikembalikan.', 'btn-danger']] as [$a, $lbl, $conf, $cls]): ?>
                        <form method="post" class="inline"<?= $conf ? ' data-confirm="' . e($conf) . '"' : '' ?>>
                            <?= csrf_field() ?><input type="hidden" name="aksi" value="<?= $a ?>"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <input type="hidden" name="cari" value="<?= e($cari) ?>"><input type="hidden" name="kelas" value="<?= e($kelas) ?>"><input type="hidden" name="page" value="<?= (int)$pg['page'] ?>">
                            <button class="btn btn-sm <?= $cls ?>" type="submit"><?= e($lbl) ?></button>
                        </form>
                        <?php endforeach; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= pagination_html($pg) ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
