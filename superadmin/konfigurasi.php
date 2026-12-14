<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/ai_client.php';
require_once __DIR__ . '/../includes/validator.php';
require_once __DIR__ . '/../includes/mailer.php';
require_login(['superadmin']);

$errors = [];
$kunci = ['zona_waktu' => APP_TIMEZONE, 'toleransi_terlambat' => '15', 'minimal_hadir' => '16', 'min_unduh' => '14', 'daftar_terbuka' => '1',
          'lokasi_wajib' => '1', 'wajah_wajib' => '1', 'ai_url' => '', 'ai_api_key' => '', 'kampus_lat' => '', 'kampus_lng' => '', 'kampus_radius_m' => '300',
          'daftar_perlu_acc' => '1', 'daftar_foto_wajib' => '1', 'email_domain_diizinkan' => '', 'email_cek_mx' => '0', 'smtp_host' => '', 'smtp_port' => '587',
          'smtp_enkripsi' => 'tls', 'smtp_user' => '', 'email_pengirim' => '', 'email_nama_pengirim' => ''];
$cfg = [];
foreach ($kunci as $k => $d) {
    $cfg[$k] = get_config($k, $d);
}
$zonaPilihan = ['Asia/Jakarta' => 'WIB (Asia/Jakarta)', 'Asia/Makassar' => 'WITA (Asia/Makassar)', 'Asia/Jayapura' => 'WIT (Asia/Jayapura)'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi'] ?? '') === 'uji_email') {
    csrf_check();
    $ke = email_normal((string)($_POST['ke'] ?? ''));
    if (($err = validasi_email_format($ke)) !== null) {
        flash('danger', $err);
    } else {
        [$ok, $gagal] = kirim_email($ke, '', 'Uji email ' . APP_NAME, "Email uji dari panel " . APP_NAME . ". Pengaturan email berfungsi.\n",
            email_bungkus('Uji email', '<p>Pengaturan email <b>' . e(APP_NAME) . '</b> berfungsi.</p>'));
        audit('email_uji', $ke, $ok ? 'berhasil' : 'gagal');
        flash($ok ? 'success' : 'danger', $ok ? "Email uji dikirim ke $ke. Periksa kotak masuk (dan folder spam)." : 'Email uji gagal: ' . $gagal);
    }
    redirect('superadmin/konfigurasi.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $baru = [
        'zona_waktu'          => (string)($_POST['zona_waktu'] ?? ''),
        'toleransi_terlambat' => trim((string)($_POST['toleransi_terlambat'] ?? '')),
        'minimal_hadir'       => trim((string)($_POST['minimal_hadir'] ?? '')),
        'min_unduh'           => trim((string)($_POST['min_unduh'] ?? '')),
        'daftar_terbuka'      => isset($_POST['daftar_terbuka']) ? '1' : '0',
        'lokasi_wajib'        => isset($_POST['lokasi_wajib']) ? '1' : '0',
        'wajah_wajib'         => isset($_POST['wajah_wajib']) ? '1' : '0',
        'ai_url'              => rtrim(trim((string)($_POST['ai_url'] ?? '')), '/'),
        'ai_api_key'          => trim((string)($_POST['ai_api_key'] ?? '')),
        'kampus_lat'          => str_replace(',', '.', trim((string)($_POST['kampus_lat'] ?? ''))),
        'kampus_lng'          => str_replace(',', '.', trim((string)($_POST['kampus_lng'] ?? ''))),
        'kampus_radius_m'     => trim((string)($_POST['kampus_radius_m'] ?? '')),
        'daftar_perlu_acc'    => isset($_POST['daftar_perlu_acc']) ? '1' : '0',
        'daftar_foto_wajib'   => isset($_POST['daftar_foto_wajib']) ? '1' : '0',
        'email_domain_diizinkan' => mb_strtolower(trim((string)preg_replace('/\s+/', '', (string)($_POST['email_domain_diizinkan'] ?? ''))), 'UTF-8'),
        'email_cek_mx'        => isset($_POST['email_cek_mx']) ? '1' : '0',
        'smtp_host'           => trim((string)($_POST['smtp_host'] ?? '')),
        'smtp_port'           => trim((string)($_POST['smtp_port'] ?? '587')),
        'smtp_enkripsi'       => (string)($_POST['smtp_enkripsi'] ?? 'tls'),
        'smtp_user'           => trim((string)($_POST['smtp_user'] ?? '')),
        'email_pengirim'      => email_normal((string)($_POST['email_pengirim'] ?? '')),
        'email_nama_pengirim' => trim((string)preg_replace('/[\r\n]+/', ' ', (string)($_POST['email_nama_pengirim'] ?? ''))),
    ];
    $smtpPassBaru = (string)($_POST['smtp_pass'] ?? '');   // kosong = pertahankan yang lama
    if ($baru['smtp_host'] !== '' && !preg_match('/^[A-Za-z0-9]([A-Za-z0-9.\-]*[A-Za-z0-9])?$/', $baru['smtp_host'])) {
        $errors[] = 'Server SMTP hanya berisi nama host, contoh smtp.gmail.com (tanpa http:// atau port).';
    }
    if (!ctype_digit($baru['smtp_port']) || (int)$baru['smtp_port'] < 1 || (int)$baru['smtp_port'] > 65535) {
        $errors[] = 'Port SMTP harus angka 1-65535 (umumnya 587 atau 465).';
    }
    if (!in_array($baru['smtp_enkripsi'], ['tls', 'ssl', 'none'], true)) {
        $errors[] = 'Enkripsi SMTP tidak valid.';
    }
    if ($baru['email_pengirim'] !== '' && ($err = validasi_email_format($baru['email_pengirim'])) !== null) {
        $errors[] = 'Email pengirim: ' . $err;
    }
    if (strlen($smtpPassBaru) > 200) {
        $errors[] = 'Password SMTP terlalu panjang.';
    }
    foreach (array_filter(explode(',', $baru['email_domain_diizinkan'])) as $dom) {
        if (!preg_match('/^@?(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $dom)) {
            $errors[] = "Domain email yang diizinkan tidak valid: $dom (contoh: ithb.ac.id, student.ithb.ac.id).";
        }
    }
    if (!isset($zonaPilihan[$baru['zona_waktu']])) {
        $errors[] = 'Zona waktu tidak valid.';
    }
    foreach (['toleransi_terlambat' => [0, 240, 'Toleransi terlambat'], 'minimal_hadir' => [1, 60, 'Minimal hadir'], 'min_unduh' => [1, 60, 'Pertemuan minimal untuk unduh rekap'], 'kampus_radius_m' => [10, 50000, 'Radius kampus']] as $k => [$lo, $hi, $lbl]) {
        if (!ctype_digit($baru[$k]) || (int)$baru[$k] < $lo || (int)$baru[$k] > $hi) {
            $errors[] = "$lbl harus angka $lo-$hi.";
        }
    }
    if ($baru['ai_url'] !== '' && !preg_match('#^https?://[^\s/]+(/[^\s]*)?$#i', $baru['ai_url'])) {
        $errors[] = 'Alamat layanan AI harus diawali http:// atau https://, contoh http://127.0.0.1:8000.';
    }
    if ($baru['kampus_lat'] !== '' || $baru['kampus_lng'] !== '') {
        if (!is_numeric($baru['kampus_lat']) || abs((float)$baru['kampus_lat']) > 90 || !is_numeric($baru['kampus_lng']) || abs((float)$baru['kampus_lng']) > 180) {
            $errors[] = 'Koordinat kampus tidak valid (latitude -90..90, longitude -180..180), atau kosongkan keduanya.';
        }
    }
    if (!$errors) {
        $perubahan = [];
        foreach ($baru as $k => $v) {
            if ($v !== $cfg[$k]) {
                $perubahan[] = $k === 'ai_api_key' ? 'ai_api_key diubah' : "$k: {$cfg[$k]} -> $v";
                set_config($k, $v);
            }
        }
        if ($smtpPassBaru !== '') {
            set_config('smtp_pass', $smtpPassBaru);
            $perubahan[] = 'smtp_pass diubah';
        }
        if ($perubahan) {
            audit('konfigurasi_ubah', implode('; ', $perubahan));
            flash('success', 'Konfigurasi disimpan.');
        } else {
            flash('info', 'Tidak ada perubahan.');
        }
        redirect('superadmin/konfigurasi.php');
    }
    $cfg = array_merge($cfg, $baru);
}

$aiSehat = ai_health();
if ($aiSehat['otomatis']) {
    $cfg['ai_api_key'] = ai_key(); // tampilkan kunci hasil pairing, bukan nilai lama, supaya Simpan tidak menimpanya
}
$pageTitle  = 'Konfigurasi';
$pageDesc   = 'Aturan absensi yang berlaku untuk seluruh mata kuliah. Perubahan dicatat di audit log.';
$activeMenu = 's_config';
require __DIR__ . '/../includes/header.php';
?>
<div class="card" style="max-width:760px">
    <?php foreach ($errors as $err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endforeach; ?>
    <form method="post" novalidate>
        <?= csrf_field() ?>
        <h2>Waktu &amp; kehadiran</h2>
        <div class="form-row">
            <div><label class="form-label" for="zw">Zona waktu</label>
                <select class="input" id="zw" name="zona_waktu"><?= opsi_html($zonaPilihan, $cfg['zona_waktu']) ?></select></div>
            <div><label class="form-label" for="tt">Toleransi terlambat (menit)</label>
                <input class="input" type="number" id="tt" name="toleransi_terlambat" min="0" max="240" value="<?= e($cfg['toleransi_terlambat']) ?>">
                <div class="form-help">Absen setelah jam mulai + toleransi tercatat "Terlambat". Dapat diganti per sesi.</div></div>
        </div>
        <div class="form-row">
            <div><label class="form-label" for="mh">Minimal hadir (bawaan mata kuliah baru)</label>
                <input class="input" type="number" id="mh" name="minimal_hadir" min="1" max="60" value="<?= e($cfg['minimal_hadir']) ?>"></div>
            <div><label class="form-label" for="mu">Unduh rekap di aplikasi mulai pertemuan ke-</label>
                <input class="input" type="number" id="mu" name="min_unduh" min="1" max="60" value="<?= e($cfg['min_unduh']) ?>"></div>
        </div>
        <label class="checkbox" style="margin-top:.8rem"><input type="checkbox" name="daftar_terbuka" value="1" <?= $cfg['daftar_terbuka'] === '1' ? 'checked' : '' ?>>Pendaftaran akun mahasiswa dari aplikasi dibuka</label>
        <label class="checkbox"><input type="checkbox" name="daftar_perlu_acc" value="1" <?= $cfg['daftar_perlu_acc'] === '1' ? 'checked' : '' ?>>Pendaftaran harus disetujui Admin / Super Admin (menu Pendaftaran)</label>
        <label class="checkbox"><input type="checkbox" name="daftar_foto_wajib" value="1" <?= $cfg['daftar_foto_wajib'] === '1' ? 'checked' : '' ?>>Pendaftar wajib melampirkan foto wajah dari kamera aplikasi</label>
        <div class="form-help">Berlaku bila "Wajib verifikasi wajah" aktif. Foto diperiksa layanan AI saat mendaftar, dilihat admin sebelum menyetujui, dan wajah didaftarkan otomatis saat disetujui.</div>
        <div class="form-help">Bila dimatikan, pendaftar langsung aktif dan masuk tanpa antrean.</div>

        <h2 style="margin-top:1.6rem">Email &amp; validasi pendaftar</h2>
        <div class="form-row">
            <div><label class="form-label" for="edi">Domain email yang diizinkan</label>
                <input class="input" id="edi" name="email_domain_diizinkan" value="<?= e($cfg['email_domain_diizinkan']) ?>" placeholder="kosong = semua domain" autocomplete="off">
                <div class="form-help">Pisahkan dengan koma, mis. <code>ithb.ac.id,student.ithb.ac.id</code>. Subdomain ikut diterima.</div></div>
            <div><label class="checkbox" style="margin-top:1.7rem"><input type="checkbox" name="email_cek_mx" value="1" <?= $cfg['email_cek_mx'] === '1' ? 'checked' : '' ?>>Cek domain email lewat DNS</label>
                <div class="form-help">Menolak domain yang tidak ada. Butuh internet di server.</div></div>
        </div>
        <div class="form-row">
            <div><label class="form-label" for="sh">Server SMTP</label><input class="input" id="sh" name="smtp_host" value="<?= e($cfg['smtp_host']) ?>" placeholder="smtp.gmail.com" autocomplete="off"></div>
            <div><label class="form-label" for="sp">Port</label><input class="input" type="number" id="sp" name="smtp_port" min="1" max="65535" value="<?= e($cfg['smtp_port']) ?>"></div>
        </div>
        <div class="form-row">
            <div><label class="form-label" for="se">Enkripsi</label>
                <select class="input" id="se" name="smtp_enkripsi"><?= opsi_html(['tls' => 'STARTTLS (587)', 'ssl' => 'SSL/TLS (465)', 'none' => 'Tanpa enkripsi (tidak disarankan)'], $cfg['smtp_enkripsi']) ?></select></div>
            <div><label class="form-label" for="su">Username SMTP</label><input class="input" id="su" name="smtp_user" value="<?= e($cfg['smtp_user']) ?>" autocomplete="off"></div>
        </div>
        <div class="form-row">
            <div><label class="form-label" for="spw">Password SMTP</label>
                <input class="input" type="password" id="spw" name="smtp_pass" autocomplete="new-password" placeholder="<?= get_config('smtp_pass', '') !== '' ? 'tersimpan, kosongkan bila tidak diubah' : 'belum diisi' ?>">
                <div class="form-help">Gmail: pakai <i>App Password</i>, bukan password akun.</div></div>
            <div><label class="form-label" for="ep">Email pengirim</label><input class="input" id="ep" name="email_pengirim" value="<?= e($cfg['email_pengirim']) ?>" placeholder="akademik@kampus.ac.id" autocomplete="off"></div>
        </div>
        <label class="form-label" for="en">Nama pengirim</label>
        <input class="input" id="en" name="email_nama_pengirim" value="<?= e($cfg['email_nama_pengirim']) ?>" placeholder="<?= e(APP_NAME) ?>" maxlength="80">

        <h2 style="margin-top:1.6rem">Pengenalan wajah</h2>
        <label class="checkbox"><input type="checkbox" name="wajah_wajib" value="1" <?= $cfg['wajah_wajib'] === '1' ? 'checked' : '' ?>>Wajib verifikasi wajah saat absen dari aplikasi</label>
        <div class="form-help">Bila aktif, mahasiswa harus mendaftarkan wajah di aplikasi dulu, dan absen ditolak jika layanan AI mati. Matikan untuk absen tanpa wajah.</div>
        <div class="form-row" style="margin-top:.6rem">
            <div><label class="form-label" for="au">Alamat layanan AI</label>
                <input class="input" id="au" name="ai_url" value="<?= e($cfg['ai_url']) ?>" placeholder="<?= e(AI_URL_BAWAAN) ?>" inputmode="url">
                <div class="form-help">Kosong berarti <?= e(AI_URL_BAWAAN) ?> (layanan AI di komputer yang sama).</div></div>
            <div><label class="form-label" for="ak">API key layanan AI</label>
                <input class="input" id="ak" name="ai_api_key" value="<?= e($cfg['ai_api_key']) ?>" placeholder="otomatis" autocomplete="off">
                <div class="form-help">Biarkan kosong: panel mengambil kunci sendiri dari layanan AI di komputer ini. Isi manual hanya bila layanan dijalankan dengan variabel <code>API_KEY</code>.</div></div>
        </div>
        <?php $aiAktif = $aiSehat['ok'] && $aiSehat['kunci_valid']; ?>
        <div class="alert alert-<?= $aiAktif ? 'success' : 'warning' ?>" style="margin-top:.6rem">
            <?php if ($aiAktif): ?>Layanan AI aktif di <?= e(ai_url()) ?><?= $aiSehat['otomatis'] ? ' dan tersambung otomatis (kunci diambil dari layanan)' : '' ?>. Wajah terdaftar di sana: <?= (int)($aiSehat['info']['pengguna_terdaftar'] ?? 0) ?>.
            <?php elseif ($aiSehat['ok']): ?>Layanan AI hidup di <?= e(ai_url()) ?> tetapi menolak API key ini. Kosongkan isian API key lalu simpan, dan jalankan layanan AI <b>tanpa</b> variabel <code>API_KEY</code> (pakai <code>jalankan_ai.bat</code>) agar tersambung otomatis. Atau isi kunci yang sama dengan <code>API_KEY</code> layanan.
            <?php else: ?>Layanan AI tidak terjangkau di <?= e(ai_url()) ?> (<?= e($aiSehat['error']) ?>). Pastikan jendela layanan AI (<code>jalankan_ai.bat</code>) terbuka dan sudah menampilkan "Uvicorn running", lalu muat ulang halaman ini.<?php endif; ?>
        </div>

        <h2 style="margin-top:1.6rem">Lokasi absen</h2>
        <label class="checkbox"><input type="checkbox" name="lokasi_wajib" value="1" <?= $cfg['lokasi_wajib'] === '1' ? 'checked' : '' ?>>Wajib menyertakan lokasi GPS saat absen</label>
        <div class="form-row three">
            <div><label class="form-label" for="la">Latitude kampus</label><input class="input" id="la" name="kampus_lat" value="<?= e($cfg['kampus_lat']) ?>" inputmode="decimal" placeholder="-6.2"></div>
            <div><label class="form-label" for="lo">Longitude kampus</label><input class="input" id="lo" name="kampus_lng" value="<?= e($cfg['kampus_lng']) ?>" inputmode="decimal" placeholder="106.8"></div>
            <div><label class="form-label" for="ra">Radius (meter)</label><input class="input" type="number" id="ra" name="kampus_radius_m" min="10" max="50000" value="<?= e($cfg['kampus_radius_m']) ?>"></div>
        </div>
        <div class="form-help">Area bawaan untuk sesi yang tidak memilih wilayah. Isi koordinat untuk membatasi absen di sekitar kampus, kosongkan bila boleh dari mana saja (lokasi tetap dicatat). Untuk membatasi per gedung/ruang, buat di menu Wilayah absen lalu pilih pada sesi.</div>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Simpan konfigurasi</button></div>
    </form>
    <form method="post" style="margin-top:1.4rem;border-top:1px solid var(--line,#e3eaf0);padding-top:1rem">
        <?= csrf_field() ?><input type="hidden" name="aksi" value="uji_email">
        <label class="form-label" for="uk">Kirim email uji (simpan konfigurasi dulu)</label>
        <div style="display:flex;gap:.5rem;flex-wrap:wrap"><input class="input" style="flex:1;min-width:220px" id="uk" name="ke" type="email" placeholder="email-anda@contoh.com" required>
            <button class="btn" type="submit">Kirim uji</button></div>
    </form>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
