<?php
/**
 * GET /api/mhs/matakuliah.php
 * Mata kuliah kelas mahasiswa + rekap kehadiran pribadi (hadir, terlambat, alpa, minimal pertemuan, bisa diunduh).
 */
define('API_MODE', true);
require_once __DIR__ . '/../../includes/api_bootstrap.php';
require_once __DIR__ . '/../../includes/mhs_api.php';

api_wajib_metode('GET');
try {
    $m = api_mahasiswa();
    proses_alpa();

    $hadirSql = "p.status IN ('hadir','terlambat','manual')";
    $rekap = [];
    foreach (q("SELECT s.matakuliah_id,
                       SUM(CASE WHEN $hadirSql THEN 1 ELSE 0 END) AS hadir,
                       SUM(CASE WHEN p.status = 'terlambat' THEN 1 ELSE 0 END) AS terlambat,
                       SUM(CASE WHEN p.status = 'alpa' THEN 1 ELSE 0 END) AS alpa,
                       MAX(CASE WHEN $hadirSql THEN p.waktu END) AS terakhir
                FROM presensi p JOIN sesi_presensi s ON s.id = p.sesi_id
                WHERE p.mahasiswa_id = ? AND s.matakuliah_id IS NOT NULL GROUP BY s.matakuliah_id", [$m['id']])->fetchAll() as $r) {
        $rekap[(int)$r['matakuliah_id']] = $r;
    }
    $terlaksana = [];
    foreach (q("SELECT matakuliah_id, COUNT(*) AS n FROM sesi_presensi
                WHERE (kelas = ? OR kelas = '') AND alpa_diproses = 1 AND status_aktif = 1 AND matakuliah_id IS NOT NULL
                GROUP BY matakuliah_id", [$m['kelas']])->fetchAll() as $r) {
        $terlaksana[(int)$r['matakuliah_id']] = (int)$r['n'];
    }
    $hariIni = [];
    foreach (q("SELECT DISTINCT s.matakuliah_id FROM presensi p JOIN sesi_presensi s ON s.id = p.sesi_id
                WHERE p.mahasiswa_id = ? AND s.tanggal = ? AND $hadirSql", [$m['id'], date('Y-m-d')])->fetchAll() as $r) {
        $hariIni[(int)$r['matakuliah_id']] = true;
    }

    $minUnduh = max(1, (int)get_config('min_unduh', '14'));
    $out = [];
    foreach (matakuliah_kelas_ini($m['kelas']) as $mk) {
        $id = (int)$mk['id'];
        $r  = $rekap[$id] ?? null;
        $n  = $terlaksana[$id] ?? 0;
        $out[] = [
            'id' => $id,
            'kode' => $mk['kode'],
            'nama' => $mk['nama'],
            'dosen' => (string)$mk['dosen'],
            'sks' => (int)$mk['sks'],
            'hadir' => (int)($r['hadir'] ?? 0),
            'terlambat' => (int)($r['terlambat'] ?? 0),
            'alpa' => (int)($r['alpa'] ?? 0),
            'minimal' => (int)($mk['minimal_hadir'] ?: get_config('minimal_hadir', '16')),
            'pertemuan_terlaksana' => $n,
            'min_unduh' => $minUnduh,
            'bisa_unduh' => $n >= $minUnduh,
            'sudah_absen_hari_ini' => isset($hariIni[$id]),
            'terakhir_absen' => isset($r['terakhir']) ? date('c', strtotime($r['terakhir'])) : null,
        ];
    }
    api_out(200, ['status' => 'ok', 'matakuliah' => $out]);
} catch (Throwable $e) {
    error_log('API mhs/matakuliah: ' . $e->getMessage());
    api_out(500, ['status' => 'server_error']);
}
