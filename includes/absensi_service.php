<?php
/**
 * Aturan absensi: status sesi, terlambat, alpa otomatis, peserta sesi.
 * Dipakai bersama oleh halaman admin dan API aplikasi mahasiswa.
 */

/** Status yang dihitung sebagai KEHADIRAN (untuk minimal pertemuan). */
const STATUS_HADIR = ['hadir', 'terlambat', 'manual'];

const STATUS_LABEL = ['hadir' => 'Hadir', 'terlambat' => 'Terlambat', 'manual' => 'Manual', 'alpa' => 'Alpa'];
const STATUS_WARNA = ['hadir' => 'green', 'terlambat' => 'amber', 'manual' => 'slate', 'alpa' => 'red'];

/**
 * Status sebuah sesi terhadap waktu sekarang: akan_datang | belum_mulai | berlangsung | selesai
 * ($s berisi kolom tanggal 'Y-m-d', jam_mulai & jam_selesai 'HH:MM[:SS]').
 */
function sesi_status(array $s, ?int $now = null): string
{
    $now     = $now ?? time();
    $hariIni = date('Y-m-d', $now);
    $tanggal = substr((string)$s['tanggal'], 0, 10);
    if ($tanggal > $hariIni) {
        return 'akan_datang';
    }
    if ($tanggal < $hariIni) {
        return 'selesai';
    }
    $t       = date('H:i:s', $now);
    $mulai   = jam_detik((string)$s['jam_mulai']);
    $selesai = jam_detik((string)$s['jam_selesai']);
    if ($t < $mulai) {
        return 'belum_mulai';
    }
    if ($t > $selesai) {
        return 'selesai';
    }
    return 'berlangsung';
}

function jam_detik(string $j): string
{
    return strlen($j) === 5 ? $j . ':00' : $j;
}

function jam_hm(?string $j): string
{
    return $j === null ? '' : substr($j, 0, 5);
}

/** Toleransi (menit) sebelum dianggap terlambat: milik sesi, atau pengaturan umum. */
function toleransi_menit(array $s): int
{
    if (isset($s['toleransi_menit']) && $s['toleransi_menit'] !== '' && $s['toleransi_menit'] !== null) {
        return max(0, (int)$s['toleransi_menit']);
    }
    return max(0, (int)get_config('toleransi_terlambat', '15'));
}

/** Batas waktu tepat (timestamp): jam mulai + toleransi. */
function batas_tepat_waktu(array $s): int
{
    return strtotime(substr((string)$s['tanggal'], 0, 10) . ' ' . jam_detik((string)$s['jam_mulai'])) + toleransi_menit($s) * 60;
}

/** Menit keterlambatan dihitung dari jam mulai (0 bila tepat waktu). */
function menit_terlambat(array $s, int $ts): int
{
    $mulai = strtotime(substr((string)$s['tanggal'], 0, 10) . ' ' . jam_detik((string)$s['jam_mulai']));
    return ($ts > batas_tepat_waktu($s)) ? (int)ceil(($ts - $mulai) / 60) : 0;
}

/** 'hadir' bila masih dalam toleransi, selain itu 'terlambat'. */
function status_dari_waktu(array $s, int $ts): string
{
    return $ts > batas_tepat_waktu($s) ? 'terlambat' : 'hadir';
}

/**
 * Daftar nama kelas peserta sebuah sesi. Array kosong = semua mahasiswa aktif.
 */
function sesi_kelas_peserta(array $s): array
{
    if (($s['kelas'] ?? '') !== '') {
        return [$s['kelas']];
    }
    if (!empty($s['matakuliah_id'])) {
        $k = q('SELECT kelas FROM matakuliah_kelas WHERE matakuliah_id = ?', [(int)$s['matakuliah_id']])->fetchAll(PDO::FETCH_COLUMN);
        if ($k) {
            return $k;
        }
    }
    return [];
}

/** Mahasiswa aktif peserta sesi (id, nim, nama, kelas, created_at). */
function sesi_peserta(array $s): array
{
    $kelas = sesi_kelas_peserta($s);
    if ($kelas) {
        $in = implode(',', array_fill(0, count($kelas), '?'));
        return q("SELECT id, nim, nama, kelas, created_at FROM mahasiswa WHERE status_aktif = 1 AND kelas IN ($in) ORDER BY nama", $kelas)->fetchAll();
    }
    return q('SELECT id, nim, nama, kelas, created_at FROM mahasiswa WHERE status_aktif = 1 ORDER BY nama')->fetchAll();
}

/**
 * ALPA OTOMATIS. Setiap sesi yang sudah berakhir dan belum diproses: peserta tanpa catatan presensi dicatat 'alpa'.
 * Idempoten (penanda sesi_presensi.alpa_diproses + batas unik). Mahasiswa yang dibuat SETELAH sesi berakhir tidak dialpakan.
 * Dipanggil otomatis oleh API/halaman admin, jadi tidak perlu cron.
 */
function proses_alpa(): int
{
    static $sudah = false;
    if ($sudah) {
        return 0;
    }
    $sudah = true;
    $now   = date('Y-m-d H:i:s');
    $dibuat = 0;
    $sesi = q('SELECT * FROM sesi_presensi WHERE alpa_diproses = 0 AND tanggal <= ? AND status_aktif = 1', [date('Y-m-d')])->fetchAll();
    foreach ($sesi as $s) {
        $akhir = substr((string)$s['tanggal'], 0, 10) . ' ' . jam_detik((string)$s['jam_selesai']);
        if ($akhir >= $now) {
            continue;
        }
        $db = db();
        $db->beginTransaction();
        try {
            $klaim = q('UPDATE sesi_presensi SET alpa_diproses = 1 WHERE id = ? AND alpa_diproses = 0', [$s['id']]);
            if ($klaim->rowCount() === 1) {
                $sudahAda = q('SELECT mahasiswa_id FROM presensi WHERE sesi_id = ?', [$s['id']])->fetchAll(PDO::FETCH_COLUMN);
                $sudahAda = array_flip($sudahAda);
                foreach (sesi_peserta($s) as $m) {
                    if (isset($sudahAda[$m['id']]) || (string)$m['created_at'] > $akhir) {
                        continue;
                    }
                    q('INSERT INTO presensi (mahasiswa_id, tanggal, sesi, sesi_id, waktu, status, transaction_id, keterangan)
                       VALUES (?,?,?,?,?,?,?,?)', [
                        $m['id'], substr((string)$s['tanggal'], 0, 10), $s['nama'], $s['id'], $akhir, 'alpa',
                        'alpa-' . $s['id'] . '-' . $m['id'], 'Tidak absen sampai sesi berakhir',
                    ]);
                    $dibuat++;
                }
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('[alpa] sesi ' . $s['id'] . ': ' . $e->getMessage());
        }
    }
    return $dibuat;
}

/** Jarak dua titik GPS (meter), rumus haversine. */
function jarak_meter(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $r  = 6371000.0;
    $p1 = deg2rad($lat1);
    $p2 = deg2rad($lat2);
    $a  = sin(($p2 - $p1) / 2) ** 2 + cos($p1) * cos($p2) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;
    return 2 * $r * asin(min(1.0, sqrt($a)));
}

function lokasi_dari_row(array $r): ?array
{
    if (!isset($r['lat']) || $r['lat'] === null || $r['lng'] === null) {
        return null;
    }
    return [
        'lat'     => (float)$r['lat'],
        'lng'     => (float)$r['lng'],
        'akurasi' => isset($r['akurasi_m']) && $r['akurasi_m'] !== null ? (float)$r['akurasi_m'] : null,
        'alamat'  => $r['alamat'] ?? null,
    ];
}

/** Teks lokasi untuk tabel/ekspor: alamat bila ada, selain itu koordinat. */
function lokasi_teks(array $r): string
{
    if (!isset($r['lat']) || $r['lat'] === null || $r['lat'] === '') {
        return '';
    }
    $koor = number_format((float)$r['lat'], 6, '.', '') . ', ' . number_format((float)$r['lng'], 6, '.', '');
    return !empty($r['alamat']) ? $r['alamat'] . ' (' . $koor . ')' : $koor;
}

function lokasi_peta_url(array $r): string
{
    if (!isset($r['lat']) || $r['lat'] === null || $r['lat'] === '') {
        return '';
    }
    return 'https://www.google.com/maps?q=' . rawurlencode(number_format((float)$r['lat'], 6, '.', '') . ',' . number_format((float)$r['lng'], 6, '.', ''));
}

/** Nama sesi otomatis: "<Mata kuliah> - Pertemuan N (<kelas>)". */
function nama_sesi_otomatis(string $matkul, ?int $pertemuan, string $kelas): string
{
    $n = $matkul . ($pertemuan ? ' - Pertemuan ' . $pertemuan : '');
    if ($kelas !== '') {
        $n .= ' (' . $kelas . ')';
    }
    return mb_substr($n, 0, 50);
}

/** Pertemuan berikutnya yang belum dipakai untuk mata kuliah + kelas. */
function pertemuan_berikutnya(int $matakuliahId, string $kelas): int
{
    $maks = q('SELECT MAX(pertemuan_ke) FROM sesi_presensi WHERE matakuliah_id = ? AND kelas = ?', [$matakuliahId, $kelas])->fetchColumn();
    return ((int)$maks) + 1;
}

/** Hapus sesi beserta seluruh catatan absensinya. */
function hapus_sesi_beserta_absensi(array $s): void
{
    q('DELETE FROM presensi WHERE sesi_id = ?', [$s['id']]);
    q('DELETE FROM presensi WHERE sesi_id IS NULL AND tanggal = ? AND sesi = ?', [substr((string)$s['tanggal'], 0, 10), $s['nama']]);
    q('DELETE FROM sesi_presensi WHERE id = ?', [$s['id']]);
}


/** Label mata kuliah untuk pilihan/dropdown: "KODE - Nama (kelas, kelas)". Kode yang sama dapat dipakai beberapa kelas. */
function matkul_label(array $m): string
{
    $kelas = q('SELECT kelas FROM matakuliah_kelas WHERE matakuliah_id = ? ORDER BY kelas', [$m['id']])->fetchAll(PDO::FETCH_COLUMN);
    return $m['kode'] . ' - ' . $m['nama'] . ($kelas ? ' (' . implode(', ', $kelas) . ')' : '');
}


/** Detik tersisa sampai sesi berakhir (hanya bila sedang berlangsung), selain itu null. */
function sisa_detik_sesi(array $s, ?int $now = null): ?int
{
    $now = $now ?? time();
    if (sesi_status($s, $now) !== 'berlangsung') {
        return null;
    }
    return max(0, strtotime(substr((string)$s['tanggal'], 0, 10) . ' ' . jam_detik((string)$s['jam_selesai'])) - $now);
}

/** Detik menuju sesi dimulai (hari ini, belum mulai), selain itu null. */
function mulai_dalam_detik(array $s, ?int $now = null): ?int
{
    $now = $now ?? time();
    if (sesi_status($s, $now) !== 'belum_mulai') {
        return null;
    }
    return max(0, strtotime(substr((string)$s['tanggal'], 0, 10) . ' ' . jam_detik((string)$s['jam_mulai'])) - $now);
}

/** Akhiri sesi lebih awal. $menit = null -> tutup sekarang; angka -> tutup N menit lagi. Mengembalikan pesan galat atau null. */
function tutup_sesi_lebih_awal(array $s, ?int $menit, string $oleh): ?string
{
    $now = time();
    if (sesi_status($s, $now) !== 'berlangsung') {
        return 'Sesi hanya dapat dipercepat penutupannya saat sedang berlangsung.';
    }
    $tgl    = substr((string)$s['tanggal'], 0, 10);
    $mulai  = strtotime($tgl . ' ' . jam_detik((string)$s['jam_mulai']));
    $akhirLama = strtotime($tgl . ' ' . jam_detik((string)$s['jam_selesai']));
    $akhir  = $menit === null ? max($now - 1, $mulai) : $now + $menit * 60;
    if ($akhir >= $akhirLama) {
        return 'Waktu penutupan baru harus lebih awal dari jadwal semula (' . jam_hm($s['jam_selesai']) . ').';
    }
    q('UPDATE sesi_presensi SET jam_selesai = ?, jam_selesai_awal = COALESCE(jam_selesai_awal, jam_selesai), ditutup_oleh = ?, alpa_diproses = 0 WHERE id = ?',
        [date('H:i:s', $akhir), $oleh, $s['id']]);
    return null;
}

/** Sesi pertemuan sebelumnya (N-1) untuk mata kuliah & kelas yang sama, atau null bila tidak ada. */
function pertemuan_sebelumnya(array $s): ?array
{
    $r = q('SELECT * FROM sesi_presensi WHERE matakuliah_id = ? AND kelas = ? AND pertemuan_ke = ? ORDER BY id LIMIT 1',
        [$s['matakuliah_id'], $s['kelas'], (int)$s['pertemuan_ke'] - 1])->fetch();
    return $r ?: null;
}

/** Absensi pertemuan N baru boleh diisi setelah pertemuan N-1 selesai. Galat dalam teks, atau null bila boleh. */
function galat_urutan_absensi(array $s): ?string
{
    if (empty($s['matakuliah_id']) || (int)($s['pertemuan_ke'] ?? 0) <= 1) {
        return null;
    }
    $prev = pertemuan_sebelumnya($s);
    if (!$prev) {
        return 'Pertemuan ' . ((int)$s['pertemuan_ke'] - 1) . ' belum dibuat. Absensi harus diisi berurutan.';
    }
    if (sesi_status($prev) !== 'selesai') {
        return 'Pertemuan ' . (int)$prev['pertemuan_ke'] . ' belum selesai. Absensi harus diisi berurutan.';
    }
    return null;
}

/** Validasi urutan saat membuat/mengubah sesi: tanpa lompatan nomor dan jadwal berurutan. */
function galat_urutan_sesi(int $mkId, string $kelas, int $pert, string $tanggal, string $mulai, string $selesai, int $abaikanId = 0): ?string
{
    $maks = q('SELECT MAX(pertemuan_ke) FROM sesi_presensi WHERE matakuliah_id = ? AND kelas = ? AND id <> ?', [$mkId, $kelas, $abaikanId])->fetchColumn();
    $maks = (int)$maks;
    if ($pert > $maks + 1) {
        return 'Pertemuan harus berurutan: pertemuan berikutnya yang dapat dibuat adalah ke-' . ($maks + 1) . ($maks ? ' (setelah pertemuan ' . $maks . ')' : '') . '.';
    }
    $awal  = $tanggal . ' ' . jam_detik($mulai);
    $akhir = $tanggal . ' ' . jam_detik($selesai);
    $prev = q('SELECT * FROM sesi_presensi WHERE matakuliah_id = ? AND kelas = ? AND pertemuan_ke = ? AND id <> ?', [$mkId, $kelas, $pert - 1, $abaikanId])->fetch();
    if ($prev && $awal < substr((string)$prev['tanggal'], 0, 10) . ' ' . jam_detik($prev['jam_selesai'])) {
        return 'Pertemuan ' . $pert . ' harus dijadwalkan setelah pertemuan ' . ($pert - 1) . ' selesai (' . tgl_id(substr((string)$prev['tanggal'], 0, 10)) . ' ' . jam_hm($prev['jam_selesai']) . ').';
    }
    $next = q('SELECT * FROM sesi_presensi WHERE matakuliah_id = ? AND kelas = ? AND pertemuan_ke = ? AND id <> ?', [$mkId, $kelas, $pert + 1, $abaikanId])->fetch();
    if ($next && $akhir > substr((string)$next['tanggal'], 0, 10) . ' ' . jam_detik($next['jam_mulai'])) {
        return 'Pertemuan ' . $pert . ' harus selesai sebelum pertemuan ' . ($pert + 1) . ' dimulai (' . tgl_id(substr((string)$next['tanggal'], 0, 10)) . ' ' . jam_hm($next['jam_mulai']) . ').';
    }
    return null;
}


/** Penghitung mundur (diperbarui oleh assets/js/app.js). $jenis: 'sisa' | 'mulai'. */
function timer_html(int $detik, string $jenis = 'sisa', string $kelas = 'timer'): string
{
    return '<span class="' . e($kelas) . '" data-hitung="' . e($jenis) . '" data-detik="' . $detik . '" data-awalan="' . ($jenis === 'sisa' ? 'Sisa ' : 'Mulai dalam ') . '">'
        . e(($jenis === 'sisa' ? 'Sisa ' : 'Mulai dalam ') . gmdate('H:i:s', $detik)) . '</span>';
}

/** Formulir percepat penutupan sesi yang sedang berlangsung. */
function tutup_form_html(array $s, string $kembali = ''): string
{
    $id = (int)$s['id'];
    $h  = '<form method="post" action="' . e(url('admin/sesi.php')) . '" class="inline tutup-form" data-confirm="Tutup sesi ' . e($s['nama']) . ' sekarang? Mahasiswa yang belum absen akan tercatat alpa.">'
        . csrf_field() . '<input type="hidden" name="aksi" value="tutup"><input type="hidden" name="mode" value="sekarang">'
        . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="kembali" value="' . e($kembali) . '">'
        . '<button class="btn btn-sm btn-danger" type="submit">Tutup sekarang</button></form>'
        . '<form method="post" action="' . e(url('admin/sesi.php')) . '" class="inline tutup-form" data-confirm="Percepat penutupan sesi ' . e($s['nama']) . '?">'
        . csrf_field() . '<input type="hidden" name="aksi" value="tutup"><input type="hidden" name="mode" value="menit">'
        . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="kembali" value="' . e($kembali) . '">'
        . '<input class="input input-sm" type="number" name="menit" min="1" max="240" required aria-label="Tutup dalam berapa menit" placeholder="menit" style="width:5rem">'
        . '<button class="btn btn-sm" type="submit">Tutup dalam</button></form>';
    return $h;
}


/** Wilayah absen (cache per permintaan). null bila tidak ada. */
function wilayah_by_id(?int $id): ?array
{
    static $cache = [];
    if (!$id) {
        return null;
    }
    if (!array_key_exists($id, $cache)) {
        $r = q('SELECT * FROM wilayah WHERE id = ?', [$id])->fetch();
        $cache[$id] = $r ?: null;
    }
    return $cache[$id];
}

/** Opsi dropdown wilayah untuk form sesi. */
function opsi_wilayah(string $kosong): array
{
    $o = ['0' => $kosong];
    foreach (q('SELECT id, nama, radius_m FROM wilayah ORDER BY nama')->fetchAll() as $w) {
        $o[$w['id']] = $w['nama'] . ' (radius ' . (int)$w['radius_m'] . ' m)';
    }
    return $o;
}
