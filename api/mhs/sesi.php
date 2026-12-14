<?php
/**
 * GET /api/mhs/sesi.php                      sesi HARI INI untuk mahasiswa
 * GET /api/mhs/sesi.php?matakuliah_id=3      sesi mata kuliah itu (20 terbaru/akan datang)
 */
define('API_MODE', true);
require_once __DIR__ . '/../../includes/api_bootstrap.php';
require_once __DIR__ . '/../../includes/mhs_api.php';

api_wajib_metode('GET');
try {
    $m = api_mahasiswa();
    proses_alpa();
    $mkId = isset($_GET['matakuliah_id']) ? (int)$_GET['matakuliah_id'] : 0;

    $sql = "SELECT s.*, mk.nama AS mk_nama FROM sesi_presensi s LEFT JOIN matakuliah mk ON mk.id = s.matakuliah_id
            WHERE s.status_aktif = 1 AND (s.kelas = ? OR s.kelas = '')";
    $par = [$m['kelas']];
    if ($mkId > 0) {
        $sql .= ' AND s.matakuliah_id = ?';
        $par[] = $mkId;
    } else {
        $sql .= ' AND s.tanggal = ?';
        $par[] = date('Y-m-d');
    }
    $rows = q($sql . ' ORDER BY s.tanggal, s.jam_mulai', $par)->fetchAll();

    $presensi = [];
    foreach (q('SELECT sesi_id, status, waktu FROM presensi WHERE mahasiswa_id = ? AND sesi_id IS NOT NULL', [$m['id']])->fetchAll() as $r) {
        $presensi[(int)$r['sesi_id']] = $r;
    }

    $urut = ['berlangsung' => 0, 'belum_mulai' => 1, 'akan_datang' => 2, 'selesai' => 3];
    $out = [];
    foreach ($rows as $s) {
        if (!mhs_boleh_sesi($s, $m)) {
            continue;
        }
        $out[] = sesi_json($s, $presensi[(int)$s['id']] ?? null, (string)($s['mk_nama'] ?? ''));
    }
    usort($out, function ($a, $b) use ($urut) {
        $c = $urut[$a['status']] <=> $urut[$b['status']];
        if ($c !== 0) {
            return $c;
        }
        $t = strcmp($a['tanggal'] . $a['jam_mulai'], $b['tanggal'] . $b['jam_mulai']);
        return $a['status'] === 'selesai' ? -$t : $t;
    });
    if ($mkId > 0) {
        $out = array_slice($out, 0, 20);
    }
    api_out(200, ['status' => 'ok', 'tanggal' => date('Y-m-d'), 'waktu_server' => date('c'), 'sesi' => $out]);
} catch (Throwable $e) {
    error_log('API mhs/sesi: ' . $e->getMessage());
    api_out(500, ['status' => 'server_error']);
}
