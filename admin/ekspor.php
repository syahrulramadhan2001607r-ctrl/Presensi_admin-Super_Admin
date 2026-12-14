<?php
/**
 * Ekspor data ke Excel (.xlsx) (.xlsx).
 * ?jenis=absensi|rekap|mahasiswa|sesi|matakuliah & format=xlsx (+ filter yang sama dengan halaman terkait).
 */
ini_set('display_errors', '0'); // peringatan PHP tidak boleh ikut tertulis ke dalam berkas unduhan
ob_start();
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/rekap_helper.php';
require_once __DIR__ . '/../includes/xlsx.php';
require_login(['admin', 'superadmin']);
proses_alpa();

$jenis  = (string)($_GET['jenis'] ?? 'absensi');
$format = (string)($_GET['format'] ?? 'xlsx');
if (!in_array($jenis, ['absensi', 'rekap', 'mahasiswa', 'sesi', 'matakuliah'], true) || $format !== 'xlsx') {
    http_response_code(400);
    exit('Parameter ekspor tidak valid.');
}

const GAYA_STATUS = ['hadir' => 2, 'terlambat' => 3, 'alpa' => 4, 'manual' => 5];
const HURUF_STATUS = ['hadir' => 'H', 'terlambat' => 'T', 'alpa' => 'A', 'manual' => 'M'];

function sel(string $v, int $gaya): array { return ['v' => $v, 's' => $gaya]; }
function judul_baris(array $kolom): array { return array_map(fn($k) => sel((string)$k, 1), $kolom); }
function info_baris(string $label, $nilai): array { return [sel($label, 8), $nilai]; }
function pecen(int $a, int $b): string { return $b > 0 ? round($a * 100 / $b) . '%' : '-'; }
function aman(string $s): string { return preg_replace('/[^A-Za-z0-9_-]/', '', $s) ?? ''; }

$diekspor = tgl_id(date('Y-m-d')) . ' ' . date('H:i') . ' (' . APP_TIMEZONE . ')';
$oleh     = current_user()['nama'] ?? '-';

$sheets = [];   // untuk xlsx
$judul = $baris = [];   // judul kolom + baris data

if ($jenis === 'absensi') {
    $f    = absensi_filter($_GET);
    $data = absensi_ambil($f);
    $judul = absensi_kolom_ekspor();
    foreach ($data as $i => $r) {
        $baris[] = absensi_baris_ekspor($r, $i + 1);
    }
    $nama = 'absensi_' . date('Ymd_His');
    $idxStatus = array_search('Status', $judul, true);
    $lebar = [5, 10, 12, 10, 14, 28, 11, 10, 28, 9, 14, 11, 11, 10, 36, 12, 12, 9, 40, 12, 34];
    audit('ekspor_absensi_' . $format, count($baris) . ' baris');

    if ($format === 'xlsx') {
        $isi = [judul_baris($judul)];
        foreach ($baris as $b) {
            $st = array_search($b[$idxStatus], STATUS_LABEL, true);
            if ($st !== false) {
                $b[$idxStatus] = sel($b[$idxStatus], GAYA_STATUS[$st] ?? 0);
            }
            $isi[] = $b;
        }
        $sheets[] = ['nama' => 'Absensi', 'lebar' => $lebar, 'baris' => $isi, 'bekukan' => 1, 'filter' => true];

        // Sheet ringkasan
        $total = count($data);
        $cnt = ['hadir' => 0, 'terlambat' => 0, 'manual' => 0, 'alpa' => 0];
        $perMk = [];
        foreach ($data as $r) {
            $cnt[$r['status']] = ($cnt[$r['status']] ?? 0) + 1;
            $k = ($r['mk_kode'] ? $r['mk_kode'] . ' - ' : '') . ($r['mk_nama'] ?? $r['sesi']);
            $perMk[$k] = $perMk[$k] ?? ['hadir' => 0, 'terlambat' => 0, 'manual' => 0, 'alpa' => 0];
            $perMk[$k][$r['status']]++;
        }
        $mkNama = '';
        if ($f['matakuliah_id'] > 0) {
            $mkNama = (string)q('SELECT nama FROM matakuliah WHERE id = ?', [$f['matakuliah_id']])->fetchColumn();
        }
        $rg = [[sel('Laporan data absensi', 7)],
            info_baris('Diekspor', $diekspor), info_baris('Diekspor oleh', $oleh),
            info_baris('Periode', ($f['dari'] ?: 'awal') . ' s/d ' . ($f['sampai'] ?: 'sekarang')),
            info_baris('Mata kuliah', $mkNama ?: 'Semua'), info_baris('Kelas', $f['kelas'] ?: 'Semua'),
            info_baris('Status', $f['status'] ? STATUS_LABEL[$f['status']] : 'Semua'),
            info_baris('Kata kunci', $f['cari'] ?: '-'),
            info_baris('Jumlah catatan', $total), [],
            judul_baris(['Status', 'Jumlah', 'Persentase'])];
        foreach (['hadir', 'terlambat', 'manual', 'alpa'] as $st) {
            $rg[] = [sel(STATUS_LABEL[$st], GAYA_STATUS[$st]), $cnt[$st], pecen($cnt[$st], $total)];
        }
        $rg[] = [sel('Total', 8), $total, $total ? '100%' : '-'];
        $rg[] = [];
        $rg[] = judul_baris(['Mata kuliah', 'Hadir', 'Terlambat', 'Manual', 'Alpa', 'Total', '% hadir*']);
        ksort($perMk);
        foreach ($perMk as $k => $c) {
            $t = array_sum($c);
            $rg[] = [$k, $c['hadir'], $c['terlambat'], $c['manual'], $c['alpa'], $t, pecen($c['hadir'] + $c['terlambat'] + $c['manual'], $t)];
        }
        $rg[] = [];
        $rg[] = ['* % hadir = (hadir + terlambat + manual) dibagi seluruh catatan, termasuk alpa.'];
        $sheets[] = ['nama' => 'Ringkasan', 'lebar' => [30, 12, 12, 10, 10, 10, 12], 'baris' => $rg, 'bekukan' => 0];
    }
} elseif ($jenis === 'rekap') {
    $rekap = rekap_data((int)($_GET['matakuliah_id'] ?? 0), trim((string)($_GET['kelas'] ?? '')));
    if (!$rekap) {
        http_response_code(404);
        exit('Mata kuliah tidak ditemukan.');
    }
    $mk = $rekap['mk'];
    $judul = ['No', 'NIM', 'Nama', 'Kelas'];
    for ($i = 1; $i <= $rekap['total']; $i++) {
        $judul[] = 'P' . $i;
    }
    array_push($judul, 'Hadir', 'Terlambat', 'Manual', 'Alpa', '% hadir', 'Minimal ' . $rekap['minimal'], 'Keterangan');
    foreach ($rekap['rows'] as $i => $r) {
        $b = [$i + 1, $r['nim'], $r['nama'], $r['kelas']];
        for ($p = 1; $p <= $rekap['total']; $p++) {
            $s = $r['status'][$p] ?? '';
            $b[] = $format === 'xlsx' ? ($s ? sel(HURUF_STATUS[$s], GAYA_STATUS[$s]) : '') : (HURUF_STATUS[$s] ?? '');
        }
        $kurang = max(0, $rekap['minimal'] - $r['jml_hadir']);
        array_push($b, $r['jml_hadir'], $r['terlambat'], $r['manual'], $r['alpa'], $r['persen'] . '%',
            $r['memenuhi'] ? 'Terpenuhi' : 'Belum', $r['memenuhi'] ? '' : 'Kurang ' . $kurang . ' pertemuan');
        $baris[] = $b;
    }
    $nama = 'rekap_' . aman($mk['kode']) . ($rekap['kelas'] !== '' ? '_' . aman($rekap['kelas']) : '') . '_' . date('Ymd');
    audit('ekspor_rekap_' . $format, $mk['kode'] . ' ' . $rekap['kelas'] . ' (' . count($baris) . ' mahasiswa)');

    if ($format === 'xlsx') {
        $lebar = array_merge([5, 14, 30, 12], array_fill(0, $rekap['total'], 4.5), [8, 10, 8, 8, 10, 14, 22]);
        $sheets[] = ['nama' => 'Rekap ' . $mk['kode'], 'lebar' => $lebar, 'baris' => array_merge([judul_baris($judul)], $baris), 'bekukan' => 1, 'filter' => true];

        $rg = [[sel('Rekap absensi - ' . $mk['nama'], 7)],
            info_baris('Kode mata kuliah', $mk['kode']), info_baris('Dosen', $mk['dosen'] ?: '-'),
            info_baris('Kelas', $rekap['kelas'] ?: 'Semua kelas peserta'),
            info_baris('Pertemuan terlaksana', $rekap['selesai'] . ' dari ' . $rekap['total']),
            info_baris('Minimal kehadiran', $rekap['minimal'] . ' pertemuan'),
            info_baris('Jumlah mahasiswa', count($rekap['rows'])),
            info_baris('Diekspor', $diekspor), info_baris('Diekspor oleh', $oleh),
            [], [sel('Keterangan kode: H = Hadir, T = Terlambat, M = Manual (diinput admin), A = Alpa', 0)], [],
            judul_baris(['Pertemuan', 'Hari', 'Tanggal', 'Jam', 'Kelas', 'Status sesi', 'Hadir', 'Terlambat', 'Manual', 'Alpa', 'Belum tercatat'])];
        $sesiRows = q('SELECT * FROM sesi_presensi WHERE matakuliah_id = ? AND pertemuan_ke IS NOT NULL'
            . ($rekap['kelas'] !== '' ? " AND (kelas = ? OR kelas = '')" : '') . ' ORDER BY pertemuan_ke, kelas',
            $rekap['kelas'] !== '' ? [$mk['id'], $rekap['kelas']] : [$mk['id']])->fetchAll();
        $label = ['berlangsung' => 'Berlangsung', 'selesai' => 'Selesai'];
        foreach ($sesiRows as $s) {
            $p = (int)$s['pertemuan_ke'];
            $c = ['hadir' => 0, 'terlambat' => 0, 'manual' => 0, 'alpa' => 0];
            foreach ($rekap['rows'] as $r) {
                if (isset($r['status'][$p]) && ($s['kelas'] === '' || $s['kelas'] === $r['kelas'])) {
                    $c[$r['status'][$p]]++;
                }
            }
            $peserta = count(array_filter($rekap['rows'], fn($r) => $s['kelas'] === '' || $s['kelas'] === $r['kelas']));
            $tgl = substr((string)$s['tanggal'], 0, 10);
            $rg[] = [$p, hari_nama($tgl), $tgl, jam_hm($s['jam_mulai']) . ' - ' . jam_hm($s['jam_selesai']), $s['kelas'] ?: 'Semua',
                $label[sesi_status($s)] ?? 'Belum mulai', $c['hadir'], $c['terlambat'], $c['manual'], $c['alpa'], max(0, $peserta - array_sum($c))];
        }
        $sheets[] = ['nama' => 'Info & pertemuan', 'lebar' => [22, 10, 12, 14, 12, 14, 8, 10, 8, 8, 14], 'baris' => $rg, 'bekukan' => 0];
    }
} else {
    // Tabel data master: mahasiswa, sesi, matakuliah
    if ($jenis === 'mahasiswa') {
        $judul = ['No', 'NIM', 'Nama', 'Kelas', 'Status', 'Akun aplikasi', 'Login terakhir', 'Hadir', 'Terlambat', 'Manual', 'Alpa', 'Terdaftar'];
        $lebar = [5, 14, 30, 12, 10, 13, 18, 8, 10, 8, 8, 18];
        $rows = q("SELECT m.*, a.last_login, a.mahasiswa_id AS punya_akun,
            (SELECT COUNT(*) FROM presensi p WHERE p.mahasiswa_id = m.id AND p.status = 'hadir') AS n_hadir,
            (SELECT COUNT(*) FROM presensi p WHERE p.mahasiswa_id = m.id AND p.status = 'terlambat') AS n_telat,
            (SELECT COUNT(*) FROM presensi p WHERE p.mahasiswa_id = m.id AND p.status = 'manual') AS n_manual,
            (SELECT COUNT(*) FROM presensi p WHERE p.mahasiswa_id = m.id AND p.status = 'alpa') AS n_alpa
            FROM mahasiswa m LEFT JOIN mahasiswa_akun a ON a.mahasiswa_id = m.id ORDER BY m.kelas, m.nama")->fetchAll();
        foreach ($rows as $i => $r) {
            $baris[] = [$i + 1, $r['nim'], $r['nama'], $r['kelas'], $r['status_aktif'] ? 'Aktif' : 'Nonaktif', $r['punya_akun'] ? 'Ada' : 'Belum',
                $r['last_login'] ?: '', (int)$r['n_hadir'], (int)$r['n_telat'], (int)$r['n_manual'], (int)$r['n_alpa'], $r['created_at']];
        }
        $sheetNama = 'Mahasiswa';
    } elseif ($jenis === 'sesi') {
        $judul = ['No', 'Mata kuliah', 'Pertemuan ke', 'Hari', 'Tanggal', 'Jam mulai', 'Jam selesai', 'Kelas', 'Toleransi (menit)', 'Batas tepat waktu', 'Status sesi', 'Hadir', 'Terlambat', 'Manual', 'Alpa'];
        $lebar = [5, 30, 10, 10, 12, 10, 11, 12, 11, 12, 13, 8, 10, 8, 8];
        $rows = q("SELECT s.*, k.nama AS mk_nama,
            (SELECT COUNT(*) FROM presensi p WHERE p.sesi_id = s.id AND p.status = 'hadir') AS n_hadir,
            (SELECT COUNT(*) FROM presensi p WHERE p.sesi_id = s.id AND p.status = 'terlambat') AS n_telat,
            (SELECT COUNT(*) FROM presensi p WHERE p.sesi_id = s.id AND p.status = 'manual') AS n_manual,
            (SELECT COUNT(*) FROM presensi p WHERE p.sesi_id = s.id AND p.status = 'alpa') AS n_alpa
            FROM sesi_presensi s LEFT JOIN matakuliah k ON k.id = s.matakuliah_id ORDER BY s.tanggal DESC, s.jam_mulai DESC, s.id DESC")->fetchAll();
        $label = ['berlangsung' => 'Berlangsung', 'selesai' => 'Selesai'];
        foreach ($rows as $i => $r) {
            $tgl = substr((string)$r['tanggal'], 0, 10);
            $baris[] = [$i + 1, $r['mk_nama'] ?? $r['nama'], $r['pertemuan_ke'] !== null ? (int)$r['pertemuan_ke'] : '', hari_nama($tgl), $tgl,
                jam_hm($r['jam_mulai']), jam_hm($r['jam_selesai']), $r['kelas'] ?: 'Semua', toleransi_menit($r), date('H:i', batas_tepat_waktu($r)),
                $r['status_aktif'] ? ($label[sesi_status($r)] ?? 'Belum mulai') : 'Nonaktif',
                (int)$r['n_hadir'], (int)$r['n_telat'], (int)$r['n_manual'], (int)$r['n_alpa']];
        }
        $sheetNama = 'Sesi pertemuan';
    } else {
        $judul = ['No', 'Kode', 'Mata kuliah', 'Dosen', 'SKS', 'Minimal hadir', 'Kelas peserta', 'Jumlah sesi'];
        $lebar = [5, 12, 32, 26, 6, 13, 30, 12];
        $rows = q('SELECT k.*, (SELECT COUNT(*) FROM sesi_presensi s WHERE s.matakuliah_id = k.id) AS n_sesi FROM matakuliah k ORDER BY k.kode')->fetchAll();
        foreach ($rows as $i => $r) {
            $kls = q('SELECT kelas FROM matakuliah_kelas WHERE matakuliah_id = ? ORDER BY kelas', [$r['id']])->fetchAll(PDO::FETCH_COLUMN);
            $baris[] = [$i + 1, $r['kode'], $r['nama'], $r['dosen'] ?: '', (int)$r['sks'], (int)$r['minimal_hadir'], implode(', ', $kls), (int)$r['n_sesi']];
        }
        $sheetNama = 'Mata kuliah';
    }
    $nama = $jenis . '_' . date('Ymd_His');
    audit('ekspor_' . $jenis . '_' . $format, count($baris) . ' baris');
    if ($format === 'xlsx') {
        $sheets[] = ['nama' => $sheetNama, 'lebar' => $lebar, 'baris' => array_merge([judul_baris($judul)], $baris), 'bekukan' => 1, 'filter' => true];
    }
}

session_write_close();
while (ob_get_level() > 0) {
    ob_end_clean();
}

$path = xlsx_buat($sheets);
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $nama . '.xlsx"');
header('Content-Length: ' . filesize($path));
header('Cache-Control: no-store');
readfile($path);
@unlink($path);
exit;
