<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_login(['admin', 'superadmin']);

/**
 * Wilayah absen: titik pusat (GPS) + radius. Sesi yang memilih wilayah hanya bisa diabsen
 * oleh mahasiswa yang berada di dalam radius itu (diperiksa server, bukan aplikasi).
 */
$errors = [];
$edit   = ['id' => 0, 'nama' => '', 'lat' => '', 'lng' => '', 'radius_m' => '100', 'alamat' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $aksi = (string)($_POST['aksi'] ?? '');
    $id   = (int)($_POST['id'] ?? 0);

    if ($aksi === 'hapus') {
        $w = q('SELECT * FROM wilayah WHERE id = ?', [$id])->fetch();
        if (!$w) {
            flash('danger', 'Wilayah tidak ditemukan.');
        } else {
            $pakai = (int)q('SELECT COUNT(*) FROM sesi_presensi WHERE wilayah_id = ?', [$id])->fetchColumn();
            if ($pakai > 0) {
                flash('danger', 'Wilayah ' . $w['nama'] . ' masih dipakai oleh ' . $pakai . ' sesi. Ganti wilayah pada sesi itu dulu.');
            } else {
                q('DELETE FROM wilayah WHERE id = ?', [$id]);
                audit('wilayah_hapus', $w['nama']);
                flash('success', 'Wilayah ' . $w['nama'] . ' dihapus.');
            }
        }
        redirect('admin/wilayah.php');
    }

    if ($aksi === 'simpan') {
        $edit = ['id' => $id, 'nama' => trim((string)($_POST['nama'] ?? '')),
                 'lat' => trim(str_replace(',', '.', (string)($_POST['lat'] ?? ''))),
                 'lng' => trim(str_replace(',', '.', (string)($_POST['lng'] ?? ''))),
                 'radius_m' => trim((string)($_POST['radius_m'] ?? '')),
                 'alamat' => trim((string)($_POST['alamat'] ?? ''))];
        if ($edit['nama'] === '' || mb_strlen($edit['nama']) > 100) {
            $errors[] = 'Nama wilayah wajib diisi (maksimal 100 karakter), misalnya "Gedung A" atau "Lab Komputer".';
        }
        if (!is_numeric($edit['lat']) || abs((float)$edit['lat']) > 90 || !is_numeric($edit['lng']) || abs((float)$edit['lng']) > 180
            || ((float)$edit['lat'] == 0.0 && (float)$edit['lng'] == 0.0)) {
            $errors[] = 'Koordinat tidak valid. Isi latitude (-90 sampai 90) dan longitude (-180 sampai 180), atau tekan "Pakai lokasi saya".';
        }
        if (!ctype_digit($edit['radius_m']) || (int)$edit['radius_m'] < 10 || (int)$edit['radius_m'] > 5000) {
            $errors[] = 'Radius harus 10 sampai 5000 meter.';
        }
        if (mb_strlen($edit['alamat']) > 255) {
            $errors[] = 'Alamat maksimal 255 karakter.';
        }
        if (q('SELECT 1 FROM wilayah WHERE nama = ? AND id <> ?', [$edit['nama'], $id])->fetch()) {
            $errors[] = 'Nama wilayah sudah dipakai.';
        }
        if (!$errors) {
            $lat = round((float)$edit['lat'], 7);
            $lng = round((float)$edit['lng'], 7);
            if ($id > 0) {
                q('UPDATE wilayah SET nama = ?, lat = ?, lng = ?, radius_m = ?, alamat = ? WHERE id = ?',
                    [$edit['nama'], $lat, $lng, (int)$edit['radius_m'], $edit['alamat'] ?: null, $id]);
                audit('wilayah_ubah', $edit['nama'] . " $lat,$lng r=" . $edit['radius_m']);
                flash('success', 'Wilayah diperbarui. Berlaku langsung untuk semua sesi yang memakainya.');
            } else {
                q('INSERT INTO wilayah (nama, lat, lng, radius_m, alamat, dibuat_oleh) VALUES (?,?,?,?,?,?)',
                    [$edit['nama'], $lat, $lng, (int)$edit['radius_m'], $edit['alamat'] ?: null, current_user()['username'] ?? null]);
                audit('wilayah_tambah', $edit['nama'] . " $lat,$lng r=" . $edit['radius_m']);
                flash('success', 'Wilayah ' . $edit['nama'] . ' ditambahkan. Pilih wilayah ini saat membuat sesi.');
            }
            redirect('admin/wilayah.php');
        }
    }
} elseif (isset($_GET['ubah'])) {
    $r = q('SELECT * FROM wilayah WHERE id = ?', [(int)$_GET['ubah']])->fetch();
    if ($r) {
        $edit = $r;
        $edit['alamat'] = (string)($r['alamat'] ?? '');
    }
}

$rows = q('SELECT w.*, (SELECT COUNT(*) FROM sesi_presensi s WHERE s.wilayah_id = w.id) AS jml_sesi
           FROM wilayah w ORDER BY w.nama')->fetchAll();

$adaTitik = is_numeric($edit['lat']) && is_numeric($edit['lng']);
$pageTitle  = 'Wilayah absen';
$pageDesc   = 'Batasi lokasi absensi: mahasiswa hanya bisa absen bila berada di dalam radius wilayah yang dipilih pada sesi.';
$activeMenu = 'wilayah';
require __DIR__ . '/../includes/header.php';
?>
<?php foreach ($errors as $err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endforeach; ?>
<div class="split split-kanan">
    <div class="card flush">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Wilayah</th><th>Titik pusat</th><th class="n">Radius</th><th class="n">Sesi</th><th></th></tr></thead>
                <tbody>
                <?php if (!$rows): ?><tr><td colspan="5" class="empty">Belum ada wilayah. Sesi tanpa wilayah memakai area bawaan di Konfigurasi.</td></tr><?php endif; ?>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><b><?= e($r['nama']) ?></b><?php if (!empty($r['alamat'])): ?><span class="sub"><?= e($r['alamat']) ?></span><?php endif; ?>
                            <?php if (!empty($r['dibuat_oleh'])): ?><span class="sub">dibuat oleh <?= e($r['dibuat_oleh']) ?></span><?php endif; ?></td>
                        <td><a href="https://www.google.com/maps?q=<?= e(rawurlencode(number_format((float)$r['lat'], 6, '.', '') . ',' . number_format((float)$r['lng'], 6, '.', ''))) ?>" target="_blank" rel="noopener">
                            <?= e(number_format((float)$r['lat'], 6, '.', '')) ?>, <?= e(number_format((float)$r['lng'], 6, '.', '')) ?></a></td>
                        <td class="n"><?= (int)$r['radius_m'] ?> m</td>
                        <td class="n"><a href="<?= e(url('admin/sesi.php?wilayah_id=' . (int)$r['id'])) ?>"><?= (int)$r['jml_sesi'] ?></a></td>
                        <td class="actions">
                            <a class="btn btn-sm" href="?ubah=<?= (int)$r['id'] ?>">Ubah</a>
                            <form method="post" class="inline" data-confirm="Hapus wilayah <?= e($r['nama']) ?>?">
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
        <h2><?= $edit['id'] ? 'Ubah wilayah' : 'Tambah wilayah' ?></h2>
        <form method="post" id="form-wilayah">
            <?= csrf_field() ?><input type="hidden" name="aksi" value="simpan"><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
            <label class="form-label" for="nama">Nama wilayah</label>
            <input class="input" id="nama" name="nama" value="<?= e($edit['nama']) ?>" maxlength="100" required>
            <div class="form-row">
                <div><label class="form-label" for="lat">Latitude</label>
                    <input class="input" id="lat" name="lat" value="<?= e((string)$edit['lat']) ?>" inputmode="decimal" required></div>
                <div><label class="form-label" for="lng">Longitude</label>
                    <input class="input" id="lng" name="lng" value="<?= e((string)$edit['lng']) ?>" inputmode="decimal" required></div>
            </div>
            <button class="btn btn-sm" type="button" id="btn-lokasi" style="margin-top:.4rem">Pakai lokasi saya</button>
            <span class="form-help" id="info-lokasi"></span>
            <div class="form-help">Cara lain: buka lokasinya di Google Maps, klik kanan pada titik, lalu salin angka koordinatnya ke sini.</div>
            <label class="form-label" for="radius">Radius (meter)</label>
            <input class="input" id="radius" name="radius_m" type="number" min="10" max="5000" value="<?= e((string)$edit['radius_m']) ?>" required>
            <div class="form-help">Jarak maksimum dari titik pusat. GPS HP biasanya meleset 5-30 m, jadi jangan terlalu kecil (saran minimal 50 m untuk satu gedung).</div>
            <label class="form-label" for="alamat">Keterangan lokasi (opsional)</label>
            <input class="input" id="alamat" name="alamat" value="<?= e($edit['alamat']) ?>" maxlength="255">
            <?php if ($adaTitik): ?>
                <?php $la = (float)$edit['lat']; $lo = (float)$edit['lng']; $d = 0.004; ?>
                <iframe title="Pratinjau peta" style="width:100%;height:200px;border:1px solid var(--line);border-radius:8px;margin-top:.8rem" loading="lazy"
                        src="https://www.openstreetmap.org/export/embed.html?bbox=<?= e(rawurlencode(($lo - $d) . ',' . ($la - $d) . ',' . ($lo + $d) . ',' . ($la + $d))) ?>&amp;layer=mapnik&amp;marker=<?= e(rawurlencode($la . ',' . $lo)) ?>"></iframe>
            <?php endif; ?>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Simpan</button>
                <?php if ($edit['id']): ?><a class="btn" href="<?= e(url('admin/wilayah.php')) ?>">Batal</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>
<script>
(function () {
    var b = document.getElementById('btn-lokasi'), info = document.getElementById('info-lokasi');
    if (!b) return;
    b.addEventListener('click', function () {
        if (!navigator.geolocation) { info.textContent = 'Browser ini tidak mendukung lokasi.'; return; }
        info.textContent = 'Membaca lokasi...';
        navigator.geolocation.getCurrentPosition(function (p) {
            document.getElementById('lat').value = p.coords.latitude.toFixed(7);
            document.getElementById('lng').value = p.coords.longitude.toFixed(7);
            info.textContent = 'Terisi (akurasi sekitar ' + Math.round(p.coords.accuracy) + ' m). Pastikan Anda berada di lokasi yang dimaksud.';
        }, function () {
            info.textContent = 'Lokasi tidak bisa dibaca. Izinkan lokasi di browser, atau isi koordinat manual. (Butuh https atau localhost.)';
        }, { enableHighAccuracy: true, timeout: 15000 });
    });
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
