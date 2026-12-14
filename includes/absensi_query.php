<?php
/**
 * Query & format data absensi. Dipakai halaman Data absensi dan ekspor (Excel).
 */

/** Filter dari query string. */
function absensi_filter(array $src): array
{
    $f = [
        'dari'          => trim((string)($src['dari'] ?? '')),
        'sampai'        => trim((string)($src['sampai'] ?? '')),
        'matakuliah_id' => (int)($src['matakuliah_id'] ?? 0),
        'kelas'         => trim((string)($src['kelas'] ?? '')),
        'status'        => trim((string)($src['status'] ?? '')),
        'cari'          => trim((string)($src['cari'] ?? '')),
        'sesi_id'       => (int)($src['sesi_id'] ?? 0),
        'mahasiswa_id'  => (int)($src['mahasiswa_id'] ?? 0),
    ];
    foreach (['dari', 'sampai'] as $k) {
        $d = DateTime::createFromFormat('Y-m-d', $f[$k]);
        if (!$d || $d->format('Y-m-d') !== $f[$k]) {
            $f[$k] = '';
        }
    }
    if (!isset(STATUS_LABEL[$f['status']])) {
        $f['status'] = '';
    }
    return $f;
}

/** [SQL where, params] untuk filter di atas (alias: p=presensi, m=mahasiswa, s=sesi_presensi, k=matakuliah). */
function absensi_where(array $f): array
{
    $w = ['1=1'];
    $p = [];
    if ($f['dari'] !== '')  { $w[] = 'p.tanggal >= ?'; $p[] = $f['dari']; }
    if ($f['sampai'] !== '') { $w[] = 'p.tanggal <= ?'; $p[] = $f['sampai']; }
    if ($f['matakuliah_id'] > 0) { $w[] = 's.matakuliah_id = ?'; $p[] = $f['matakuliah_id']; }
    if ($f['kelas'] !== '') { $w[] = 'm.kelas = ?'; $p[] = $f['kelas']; }
    if ($f['status'] !== '') { $w[] = 'p.status = ?'; $p[] = $f['status']; }
    if ($f['sesi_id'] > 0) { $w[] = 'p.sesi_id = ?'; $p[] = $f['sesi_id']; }
    if ($f['mahasiswa_id'] > 0) { $w[] = 'p.mahasiswa_id = ?'; $p[] = $f['mahasiswa_id']; }
    if ($f['cari'] !== '') {
        $w[] = '(m.nim LIKE ? OR m.nama LIKE ?)';
        $p[] = '%' . $f['cari'] . '%';
        $p[] = '%' . $f['cari'] . '%';
    }
    return [implode(' AND ', $w), $p];
}

const ABSENSI_FROM = 'FROM presensi p
    JOIN mahasiswa m ON m.id = p.mahasiswa_id
    LEFT JOIN sesi_presensi s ON s.id = p.sesi_id
    LEFT JOIN matakuliah k ON k.id = s.matakuliah_id';

function absensi_hitung(array $f): int
{
    [$w, $p] = absensi_where($f);
    return (int)q('SELECT COUNT(*) ' . ABSENSI_FROM . " WHERE $w", $p)->fetchColumn();
}

/** Baris absensi lengkap (limit 0 = semua). */
function absensi_ambil(array $f, int $limit = 0, int $offset = 0): array
{
    [$w, $p] = absensi_where($f);
    $sql = 'SELECT p.*, m.nim, m.nama AS mhs_nama, m.kelas AS mhs_kelas,
                   s.pertemuan_ke, s.jam_mulai AS s_mulai, s.jam_selesai AS s_selesai, s.tanggal AS s_tanggal, s.toleransi_menit AS s_toleransi,
                   k.kode AS mk_kode, k.nama AS mk_nama ' . ABSENSI_FROM . " WHERE $w
           ORDER BY p.waktu DESC, p.id DESC";
    if ($limit > 0) {
        $sql .= ' LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset;
    }
    return q($sql, $p)->fetchAll();
}

/** Menit terlambat sebuah baris absensi (0 bila tidak terlambat). */
function absensi_menit_telat(array $r): int
{
    if ($r['status'] !== 'terlambat' || empty($r['s_mulai'])) {
        return 0;
    }
    $s = ['tanggal' => $r['s_tanggal'], 'jam_mulai' => $r['s_mulai'], 'toleransi_menit' => $r['s_toleransi']];
    $mulai = strtotime(substr((string)$r['s_tanggal'], 0, 10) . ' ' . jam_detik((string)$r['s_mulai']));
    return max(0, (int)ceil((strtotime((string)$r['waktu']) - $mulai) / 60));
}

/** Keterangan gabungan untuk tampilan/ekspor. */
function absensi_keterangan(array $r): string
{
    $parts = [];
    $m = absensi_menit_telat($r);
    if ($m > 0) {
        $parts[] = 'Terlambat ' . $m . ' menit';
    }
    if (!empty($r['lokasi_palsu'])) {
        $parts[] = 'Terdeteksi lokasi palsu';
    }
    if (!empty($r['keterangan'])) {
        $parts[] = $r['keterangan'];
    }
    return implode('; ', $parts);
}

/** Judul kolom & baris data untuk ekspor absensi. */
function absensi_kolom_ekspor(): array
{
    return ['No', 'Hari', 'Tanggal', 'Jam absen', 'NIM', 'Nama', 'Kelas', 'Kode MK', 'Mata kuliah', 'Pertemuan ke',
            'Jadwal sesi', 'Batas tepat waktu', 'Status', 'Terlambat (menit)',
            'Lokasi', 'Latitude', 'Longitude', 'Akurasi (m)', 'Link peta', 'Kemiripan wajah (%)', 'Keterangan'];
}

function absensi_baris_ekspor(array $r, int $no): array
{
    $tgl   = substr((string)$r['tanggal'], 0, 10);
    $tanpaWaktu = $r['status'] === 'alpa';
    $jadwal = '';
    $batas  = '';
    if (!empty($r['s_mulai'])) {
        $jadwal = jam_hm($r['s_mulai']) . ' - ' . jam_hm($r['s_selesai']);
        $batas  = date('H:i', batas_tepat_waktu(['tanggal' => $r['s_tanggal'], 'jam_mulai' => $r['s_mulai'], 'toleransi_menit' => $r['s_toleransi']]));
    }
    return [
        $no,
        hari_nama($tgl),
        $tgl,
        $tanpaWaktu ? '' : date('H:i:s', strtotime((string)$r['waktu'])),
        $r['nim'], $r['mhs_nama'], $r['mhs_kelas'],
        $r['mk_kode'] ?? '', $r['mk_nama'] ?? $r['sesi'],
        $r['pertemuan_ke'] !== null ? (int)$r['pertemuan_ke'] : '',
        $jadwal, $batas,
        STATUS_LABEL[$r['status']] ?? $r['status'],
        absensi_menit_telat($r) ?: '',
        $r['alamat'] ?? '',
        $r['lat'] !== null ? number_format((float)$r['lat'], 7, '.', '') : '',
        $r['lng'] !== null ? number_format((float)$r['lng'], 7, '.', '') : '',
        $r['akurasi_m'] !== null ? round((float)$r['akurasi_m']) : '',
        lokasi_peta_url($r),
        ($r['confidence'] ?? null) !== null ? round((float)$r['confidence'] * 100, 1) : '',
        absensi_keterangan($r),
    ];
}
