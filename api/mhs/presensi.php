<?php
/**
 * POST /api/mhs/presensi.php   (multipart/form-data)
 *   sesi_id, matakuliah_id (opsional, dicocokkan), transaction_id (opsional, UUID; kirim ulang tidak membuat catatan ganda)
 *   lat, lng, akurasi, alamat, lokasi_palsu   lokasi saat absen
 *   foto[] 1-5 foto selfie              wajib bila "wajah_wajib" aktif; dicocokkan dengan wajah terdaftar oleh layanan AI
 *
 * Respons "status": hadir | terlambat | sudah_presensi, atau penolakan:
 *   sesi_tidak_ditemukan | sesi_belum_mulai | sesi_selesai | urutan_belum_terpenuhi | lokasi_tidak_ada | lokasi_palsu | lokasi_di_luar_area
 *   wajah_belum_terdaftar | foto_wajah_tidak_ada | tidak_ada_wajah | spoof_terdeteksi | wajah_tidak_cocok | layanan_pengenalan_tidak_tersedia
 * Waktu dicatat dari jam SERVER. Absen setelah (jam mulai + toleransi) dicatat 'terlambat' beserta menit keterlambatan.
 */
define('API_MODE', true);
require_once __DIR__ . '/../../includes/api_bootstrap.php';
require_once __DIR__ . '/../../includes/mhs_api.php';
require_once __DIR__ . '/../../includes/ai_client.php';

api_wajib_metode('POST');

try {
    $m = api_mahasiswa();
    proses_alpa();

    $sesiId = (int)($_POST['sesi_id'] ?? 0);
    $mkId   = (int)($_POST['matakuliah_id'] ?? 0);
    if ($sesiId <= 0) {
        api_out(400, ['status' => 'permintaan_tidak_valid', 'pesan' => 'sesi_id wajib diisi.']);
    }
    $trx = trim((string)($_POST['transaction_id'] ?? ''));
    if ($trx !== '' && !preg_match('/^[A-Za-z0-9-]{8,36}$/', $trx)) {
        api_out(400, ['status' => 'permintaan_tidak_valid', 'pesan' => 'transaction_id 8-36 karakter (huruf, angka, minus).']);
    }

    $s = q('SELECT s.*, mk.nama AS mk_nama FROM sesi_presensi s LEFT JOIN matakuliah mk ON mk.id = s.matakuliah_id WHERE s.id = ?', [$sesiId])->fetch();
    if (!$s || !mhs_boleh_sesi($s, $m) || ($mkId > 0 && (int)$s['matakuliah_id'] !== $mkId)) {
        api_out(404, ['status' => 'sesi_tidak_ditemukan', 'pesan' => 'Sesi presensi tidak ditemukan untuk kelas Anda.']);
    }

    $jawab = function (array $p, string $status) use ($s) {
        $ts = strtotime($p['waktu']);
        api_out(200, [
            'status' => $status,
            'waktu' => date('Y-m-d H:i:s', $ts),
            'sesi' => $s['nama'],
            'matakuliah' => (string)($s['mk_nama'] ?? ''),
            'pertemuan_ke' => $s['pertemuan_ke'] === null ? null : (int)$s['pertemuan_ke'],
            'terlambat_menit' => $p['status'] === 'terlambat' ? menit_terlambat($s, $ts) : 0,
            'keterangan' => $p['keterangan'],
            'confidence' => $p['confidence'] === null ? null : round((float)$p['confidence'], 4),
            'lokasi' => lokasi_dari_row($p),
        ]);
    };

    $ada = q('SELECT * FROM presensi WHERE mahasiswa_id = ? AND (sesi_id = ? OR (sesi_id IS NULL AND tanggal = ? AND sesi = ?))',
        [$m['id'], $sesiId, substr((string)$s['tanggal'], 0, 10), $s['nama']])->fetch();
    if ($ada) {
        if (in_array($ada['status'], STATUS_HADIR, true)) {
            $jawab($ada, 'sudah_presensi');
        }
        api_out(409, ['status' => 'sesi_selesai', 'pesan' => 'Sesi sudah ditutup dan Anda tercatat alpa.']);
    }

    $st = sesi_status($s);
    if ($st === 'selesai') {
        api_out(409, ['status' => 'sesi_selesai', 'pesan' => 'Waktu presensi untuk sesi ini telah berakhir.']);
    }
    if ($st !== 'berlangsung') {
        api_out(409, ['status' => 'sesi_belum_mulai', 'pesan' => 'Sesi baru dibuka pukul ' . jam_hm($s['jam_mulai']) . ' (' . substr((string)$s['tanggal'], 0, 10) . ').']);
    }

    $urutan = galat_urutan_absensi($s);
    if ($urutan !== null) {
        api_out(409, ['status' => 'urutan_belum_terpenuhi', 'pesan' => $urutan]);
    }

    // ---- lokasi ----
    // Sesi dengan wilayah absen: lokasi wajib dan harus di dalam radius wilayah itu.
    // Sesi tanpa wilayah: memakai area bawaan di Konfigurasi (bila diisi).
    $wil = wilayah_by_id(isset($s['wilayah_id']) ? (int)$s['wilayah_id'] : null);
    $lat = isset($_POST['lat']) && is_numeric($_POST['lat']) ? (float)$_POST['lat'] : null;
    $lng = isset($_POST['lng']) && is_numeric($_POST['lng']) ? (float)$_POST['lng'] : null;
    $adaLokasi = $lat !== null && $lng !== null && abs($lat) <= 90 && abs($lng) <= 180 && !($lat == 0.0 && $lng == 0.0);
    if (!$adaLokasi) {
        $lat = $lng = null;
        if ($wil !== null || get_config('lokasi_wajib', '1') === '1') {
            api_out(422, ['status' => 'lokasi_tidak_ada', 'pesan' => 'Lokasi tidak diterima. Aktifkan GPS dan izinkan lokasi untuk aplikasi.']);
        }
    }
    if ($adaLokasi && ($_POST['lokasi_palsu'] ?? '0') === '1') {
        api_out(403, ['status' => 'lokasi_palsu', 'pesan' => 'Lokasi palsu (mock location) terdeteksi. Presensi ditolak.']);
    }
    if ($adaLokasi && $wil !== null) {
        $j = jarak_meter($lat, $lng, (float)$wil['lat'], (float)$wil['lng']);
        $maks = (float)$wil['radius_m'];
        if ($j > $maks) {
            audit_mhs($m['nim'], 'presensi_ditolak', $s['nama'] . ' | di luar wilayah ' . $wil['nama'] . ' | ' . round($j) . ' m');
            api_out(403, ['status' => 'lokasi_di_luar_area', 'jarak_m' => (int)round($j), 'radius_m' => (int)$maks,
                          'pesan' => 'Anda berada di luar wilayah absen "' . $wil['nama'] . '" (' . round($j) . ' m dari titik pusat, batas ' . round($maks) . ' m). Datanglah ke lokasi kelas lalu coba lagi.']);
        }
    } elseif ($adaLokasi) {
        $kLat = get_config('kampus_lat', '');
        $kLng = get_config('kampus_lng', '');
        if (is_numeric($kLat) && is_numeric($kLng)) {
            $j = jarak_meter($lat, $lng, (float)$kLat, (float)$kLng);
            $maks = (float)get_config('kampus_radius_m', '300');
            if ($j > $maks) {
                api_out(403, ['status' => 'lokasi_di_luar_area', 'jarak_m' => (int)round($j), 'radius_m' => (int)$maks,
                              'pesan' => 'Anda berada di luar area presensi (' . round($j) . ' m dari lokasi kampus, batas ' . round($maks) . ' m).']);
            }
        }
    }
    $akurasi = isset($_POST['akurasi']) && is_numeric($_POST['akurasi']) ? (float)$_POST['akurasi'] : null;
    $alamat  = mb_substr(trim((string)($_POST['alamat'] ?? '')), 0, 255);

    // ---- wajah (layanan AI) ----
    $skorWajah = null;
    if (wajah_wajib()) {
        if (!wajah_terdaftar_row((int)$m['id'])) {
            api_out(409, ['status' => 'wajah_belum_terdaftar', 'pesan' => 'Wajah Anda belum didaftarkan. Daftarkan wajah dari menu Profil di aplikasi.']);
        }
        $a = ai_ambil_foto('foto', 5);
        if ($a['galat'] !== null) {
            api_out(422, ['status' => 'foto_wajah_tidak_ada', 'pesan' => $a['galat']]);
        }
        if (!$a['foto']) {
            api_out(422, ['status' => 'foto_wajah_tidak_ada', 'pesan' => 'Foto wajah tidak diterima. Ambil foto selfie lalu kirim ulang.']);
        }
        $v = ai_verifikasi((string)$m['nim'], $a['foto']);
        if (!$v['ok']) {
            error_log('AI verifikasi gagal: ' . $v['error']);
            api_out(503, ['status' => 'layanan_pengenalan_tidak_tersedia', 'pesan' => 'Layanan pengenalan wajah sedang tidak aktif. Coba lagi sebentar atau hubungi admin.']);
        }
        $vs = (string)($v['data']['status'] ?? '');
        $skorWajah = isset($v['data']['skor']) ? (float)$v['data']['skor'] : null;
        if ($vs === 'belum_terdaftar') {
            q('DELETE FROM mahasiswa_wajah WHERE mahasiswa_id = ?', [$m['id']]);
            api_out(409, ['status' => 'wajah_belum_terdaftar', 'pesan' => 'Data wajah Anda tidak ditemukan di layanan pengenalan. Daftarkan ulang dari menu Profil.']);
        }
        if ($vs === 'tidak_ada_wajah') {
            api_out(422, ['status' => 'tidak_ada_wajah', 'pesan' => 'Wajah tidak terdeteksi. Hadapkan wajah ke kamera di tempat yang terang.']);
        }
        if ($vs === 'spoof') {
            audit_mhs($m['nim'], 'presensi_ditolak', $s['nama'] . ' | spoof');
            api_out(403, ['status' => 'spoof_terdeteksi', 'pesan' => 'Foto terindikasi bukan wajah asli. Gunakan kamera langsung, bukan foto atau layar.']);
        }
        if ($vs !== 'cocok') {
            audit_mhs($m['nim'], 'presensi_ditolak', $s['nama'] . ' | wajah tidak cocok | skor ' . ($skorWajah ?? '-'));
            api_out(403, ['status' => 'wajah_tidak_cocok', 'pesan' => 'Wajah tidak cocok dengan data yang terdaftar atas NIM Anda.', 'confidence' => $skorWajah]);
        }
    }

    // ---- catat ----
    $ts     = time();
    $status = status_dari_waktu($s, $ts);
    $mnt    = $status === 'terlambat' ? menit_terlambat($s, $ts) : 0;
    $ket    = $status === 'terlambat' ? 'Terlambat ' . $mnt . ' menit' : null;
    try {
        q('INSERT INTO presensi (mahasiswa_id, tanggal, sesi, sesi_id, waktu, status, device_id, transaction_id, keterangan, lat, lng, akurasi_m, alamat, lokasi_palsu, confidence)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,0,?)', [
            $m['id'], substr((string)$s['tanggal'], 0, 10), $s['nama'], $s['id'], date('Y-m-d H:i:s', $ts), $status, 'app-mahasiswa',
            $trx !== '' ? $trx : uuid4(), $ket, $lat, $lng, $akurasi, $alamat !== '' ? $alamat : null, $skorWajah,
        ]);
    } catch (PDOException $e) {
        $lama = q('SELECT * FROM presensi WHERE mahasiswa_id = ? AND (sesi_id = ? OR (tanggal = ? AND sesi = ?))',
            [$m['id'], $sesiId, substr((string)$s['tanggal'], 0, 10), $s['nama']])->fetch();
        if ($lama && in_array($lama['status'], STATUS_HADIR, true)) {
            $jawab($lama, 'sudah_presensi');
        }
        if ($lama) {
            api_out(409, ['status' => 'sesi_selesai', 'pesan' => 'Sesi sudah ditutup dan Anda tercatat alpa.']);
        }
        throw $e;
    }
    audit_mhs($m['nim'], 'presensi_app', $s['nama'] . ' | ' . $status . ($lat !== null ? ' | ' . $lat . ',' . $lng : '') . ($skorWajah !== null ? ' | wajah ' . $skorWajah : ''));
    $baru = q('SELECT * FROM presensi WHERE mahasiswa_id = ? AND sesi_id = ?', [$m['id'], $sesiId])->fetch();
    $jawab($baru, $status);
} catch (Throwable $e) {
    error_log('API mhs/presensi: ' . $e->getMessage());
    api_out(500, ['status' => 'server_error']);
}
