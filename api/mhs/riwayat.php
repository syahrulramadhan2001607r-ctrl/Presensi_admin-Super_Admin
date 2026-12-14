<?php
/** GET /api/mhs/riwayat.php?bulan=2026-11 — riwayat presensi milik mahasiswa yang login (waktu, mata kuliah, pertemuan, lokasi). */
define('API_MODE', true);
require_once __DIR__ . '/../../includes/api_bootstrap.php';
require_once __DIR__ . '/../../includes/mhs_api.php';

api_wajib_metode('GET');
try {
    $m = api_mahasiswa();
    proses_alpa();
    $bulan = (string)($_GET['bulan'] ?? date('Y-m'));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan)) {
        api_out(422, ['status' => 'data_tidak_valid', 'pesan' => 'Format bulan harus YYYY-MM.']);
    }
    $awal  = $bulan . '-01';
    $akhir = date('Y-m-d', strtotime($awal . ' +1 month'));

    $rows = q('SELECT p.*, s.pertemuan_ke, mk.nama AS mk_nama
               FROM presensi p
               LEFT JOIN sesi_presensi s ON s.id = p.sesi_id
               LEFT JOIN matakuliah mk ON mk.id = s.matakuliah_id
               WHERE p.mahasiswa_id = ? AND p.tanggal >= ? AND p.tanggal < ?
               ORDER BY p.waktu DESC', [$m['id'], $awal, $akhir])->fetchAll();

    $ring = ['hadir' => 0, 'terlambat' => 0, 'manual' => 0, 'alpa' => 0];
    $data = [];
    foreach ($rows as $r) {
        if (isset($ring[$r['status']])) {
            $ring[$r['status']]++;
        }
        $data[] = [
            'tanggal'      => substr((string)$r['tanggal'], 0, 10),
            'matakuliah'   => (string)($r['mk_nama'] ?? ''),
            'pertemuan_ke' => $r['pertemuan_ke'] === null ? null : (int)$r['pertemuan_ke'],
            'sesi'         => (string)$r['sesi'],
            'waktu'        => date('Y-m-d H:i:s', strtotime($r['waktu'])),
            'status'       => (string)$r['status'],
            'confidence'   => $r['confidence'] !== null ? (float)$r['confidence'] : null,
            'keterangan'   => $r['keterangan'],
            'lokasi'       => lokasi_dari_row($r),
        ];
    }
    api_out(200, ['status' => 'ok', 'bulan' => $bulan, 'ringkasan' => $ring, 'data' => $data]);
} catch (Throwable $e) {
    error_log('API mhs/riwayat: ' . $e->getMessage());
    api_out(500, ['status' => 'server_error']);
}
