<?php
/**
 * GET /api/mhs/rekap_detail.php?matakuliah_id=N — rincian per pertemuan untuk PDF di aplikasi.
 * Hanya bila pertemuan yang sudah berakhir >= min_unduh (bawaan 14), selain itu 403 belum_bisa_unduh.
 */
define('API_MODE', true);
require_once __DIR__ . '/../../includes/api_bootstrap.php';
require_once __DIR__ . '/../../includes/mhs_api.php';

api_wajib_metode('GET');
try {
    $m = api_mahasiswa();
    proses_alpa();
    $mkId = (int)($_GET['matakuliah_id'] ?? 0);
    $mk = q('SELECT mk.* FROM matakuliah mk JOIN matakuliah_kelas k ON k.matakuliah_id = mk.id WHERE mk.id = ? AND k.kelas = ?', [$mkId, $m['kelas']])->fetch();
    if (!$mk) {
        api_out(404, ['status' => 'matakuliah_tidak_ditemukan', 'pesan' => 'Mata kuliah tidak ditemukan untuk kelas Anda.']);
    }
    $sesi = q("SELECT * FROM sesi_presensi WHERE matakuliah_id = ? AND (kelas = ? OR kelas = '') AND alpa_diproses = 1 AND status_aktif = 1
               ORDER BY tanggal, jam_mulai", [$mkId, $m['kelas']])->fetchAll();
    $terlaksana = count($sesi);
    $minUnduh = max(1, (int)get_config('min_unduh', '14'));
    if ($terlaksana < $minUnduh) {
        api_out(403, ['status' => 'belum_bisa_unduh',
            'pesan' => "Rekap absensi dapat diunduh setelah pertemuan ke-$minUnduh (saat ini baru $terlaksana pertemuan)."]);
    }
    $pr = [];
    foreach (q('SELECT * FROM presensi WHERE mahasiswa_id = ? AND sesi_id IS NOT NULL', [$m['id']])->fetchAll() as $r) {
        $pr[(int)$r['sesi_id']] = $r;
    }
    $hadir = $terlambat = $alpa = 0;
    $baris = [];
    foreach ($sesi as $i => $s) {
        $p = $pr[(int)$s['id']] ?? null;
        $status = $p['status'] ?? 'tidak_ada';
        if (in_array($status, STATUS_HADIR, true)) {
            $hadir++;
            if ($status === 'terlambat') {
                $terlambat++;
            }
        } elseif ($status === 'alpa') {
            $alpa++;
        }
        $baris[] = [
            'pertemuan_ke' => $s['pertemuan_ke'] === null ? $i + 1 : (int)$s['pertemuan_ke'],
            'tanggal' => substr((string)$s['tanggal'], 0, 10),
            'jam_mulai' => jam_hm($s['jam_mulai']),
            'jam_selesai' => jam_hm($s['jam_selesai']),
            'status' => $status,
            'waktu' => ($status === 'alpa' || $p === null) ? null : date('Y-m-d H:i:s', strtotime($p['waktu'])),
            'lokasi' => $p === null ? null : lokasi_dari_row($p),
        ];
    }
    api_out(200, [
        'status' => 'ok',
        'mahasiswa' => ['nim' => $m['nim'], 'nama' => $m['nama'], 'kelas' => $m['kelas']],
        'matakuliah' => ['id' => (int)$mk['id'], 'kode' => $mk['kode'], 'nama' => $mk['nama'], 'dosen' => (string)$mk['dosen']],
        'pertemuan_terlaksana' => $terlaksana,
        'hadir' => $hadir,
        'terlambat' => $terlambat,
        'alpa' => $alpa,
        'minimal' => (int)($mk['minimal_hadir'] ?: get_config('minimal_hadir', '16')),
        'dibuat' => date('Y-m-d H:i:s'),
        'baris' => $baris,
    ]);
} catch (Throwable $e) {
    error_log('API mhs/rekap_detail: ' . $e->getMessage());
    api_out(500, ['status' => 'server_error']);
}
