<?php
/**
 * Rekap absensi per mata kuliah: matriks mahasiswa x pertemuan.
 */

/**
 * @return array{mk:array,kelas:string,total:int,selesai:int,rows:array}
 * rows[]: id, nim, nama, kelas, status[pertemuan=>status], hadir, terlambat, alpa, manual, persen, memenuhi
 */
function rekap_data(int $mkId, string $kelas): ?array
{
    $mk = q('SELECT * FROM matakuliah WHERE id = ?', [$mkId])->fetch();
    if (!$mk) {
        return null;
    }
    $minimal = max(1, (int)$mk['minimal_hadir']);

    $sesiRows = q('SELECT * FROM sesi_presensi WHERE matakuliah_id = ? AND pertemuan_ke IS NOT NULL' . ($kelas !== '' ? ' AND (kelas = ? OR kelas = \'\')' : ''),
        $kelas !== '' ? [$mkId, $kelas] : [$mkId])->fetchAll();
    $total = $minimal;
    $selesai = [];
    foreach ($sesiRows as $s) {
        $total = max($total, (int)$s['pertemuan_ke']);
        if ($s['status_aktif'] && sesi_status($s) === 'selesai') {
            $selesai[(int)$s['pertemuan_ke']] = true;
        }
    }

    // Peserta: kelas terpilih, atau semua kelas peserta mata kuliah
    $kelasPeserta = $kelas !== '' ? [$kelas] : q('SELECT kelas FROM matakuliah_kelas WHERE matakuliah_id = ?', [$mkId])->fetchAll(PDO::FETCH_COLUMN);
    if ($kelasPeserta) {
        $in = implode(',', array_fill(0, count($kelasPeserta), '?'));
        $mhs = q("SELECT id, nim, nama, kelas FROM mahasiswa WHERE status_aktif = 1 AND kelas IN ($in) ORDER BY kelas, nama", $kelasPeserta)->fetchAll();
    } else {
        $mhs = q('SELECT id, nim, nama, kelas FROM mahasiswa WHERE status_aktif = 1 ORDER BY kelas, nama')->fetchAll();
    }

    $cat = [];
    foreach (q('SELECT p.mahasiswa_id, p.status, s.pertemuan_ke FROM presensi p JOIN sesi_presensi s ON s.id = p.sesi_id
                WHERE s.matakuliah_id = ? AND s.pertemuan_ke IS NOT NULL', [$mkId])->fetchAll() as $r) {
        $cat[$r['mahasiswa_id']][(int)$r['pertemuan_ke']] = $r['status'];
    }

    $pembagi = max(1, count($selesai));
    $rows = [];
    foreach ($mhs as $m) {
        $st = $cat[$m['id']] ?? [];
        $c = ['hadir' => 0, 'terlambat' => 0, 'manual' => 0, 'alpa' => 0];
        foreach ($st as $v) {
            $c[$v] = ($c[$v] ?? 0) + 1;
        }
        $hadir = $c['hadir'] + $c['terlambat'] + $c['manual'];
        $rows[] = $m + ['status' => $st] + $c + [
            'jml_hadir' => $hadir,
            'persen'    => count($selesai) ? (int)round($hadir * 100 / $pembagi) : 0,
            'memenuhi'  => $hadir >= $minimal,
        ];
    }
    return ['mk' => $mk, 'kelas' => $kelas, 'total' => $total, 'selesai' => count($selesai), 'minimal' => $minimal, 'rows' => $rows];
}
