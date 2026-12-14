<?php
if (!defined('APP_INSTITUSI')) {
    define('APP_INSTITUSI', 'Institut Teknologi Bacharuddin Jusuf Habibie');
}

/**
 * Fungsi bantu umum.
 */

/** Escape output HTML. */
function e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Buat URL absolut-path dari BASE_URL. */
function url(string $path = ''): string
{
    return rtrim(BASE_URL, '/') . '/' . ltrim($path, '/');
}

function redirect(string $path)
{
    header('Location: ' . url($path));
    exit;
}

function client_ip(): string
{
    return substr($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 0, 45);
}

// ---------- CSRF ----------
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

/** Panggil di awal penanganan POST. */
function csrf_check(): void
{
    $sent = (string)($_POST['csrf'] ?? '');
    if (!hash_equals($_SESSION['csrf'] ?? '', $sent)) {
        http_response_code(419);
        exit('Token keamanan tidak valid atau kedaluwarsa. Silakan muat ulang halaman dan coba lagi.');
    }
}

// ---------- Flash message ----------
function flash(string $type, string $msg): void
{
    $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg];
}

function flash_render(): string
{
    if (empty($_SESSION['flash'])) {
        return '';
    }
    $html = '';
    foreach ($_SESSION['flash'] as $f) {
        $html .= '<div class="alert alert-' . e($f['type']) . '">' . e($f['msg']) . '</div>';
    }
    unset($_SESSION['flash']);
    return $html;
}

// ---------- Konfigurasi sistem ----------
function get_config(string $key, string $default = ''): string
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach (q('SELECT kunci, nilai FROM konfigurasi')->fetchAll() as $r) {
            $cache[$r['kunci']] = $r['nilai'];
        }
    }
    return $cache[$key] ?? $default;
}

function set_config(string $key, string $value): void
{
    $by = current_user()['username'] ?? 'system';
    $ada = q('SELECT 1 FROM konfigurasi WHERE kunci = ?', [$key])->fetchColumn();
    if ($ada) {
        q('UPDATE konfigurasi SET nilai = ?, updated_by = ? WHERE kunci = ?', [$value, $by, $key]);
    } else {
        q('INSERT INTO konfigurasi (kunci, nilai, updated_by) VALUES (?,?,?)', [$key, $value, $by]);
    }
}

/**
 * Samakan zona waktu PHP dan MySQL dengan nilai 'zona_waktu' pada tabel konfigurasi.
 * Bila tabel belum ada (database belum diimpor), pakai APP_TIMEZONE bawaan.
 */
function apply_timezone(): void
{
    try {
        $tz = get_config('zona_waktu', APP_TIMEZONE);
        if (in_array($tz, timezone_identifiers_list(), true)) {
            date_default_timezone_set($tz);
            if (db_driver() === 'mysql') {
                $offset = (new DateTime('now', new DateTimeZone($tz)))->format('P');
                db()->exec("SET time_zone = '" . $offset . "'");
            }
        }
    } catch (Throwable $e) {
        // diabaikan: pakai zona waktu bawaan dari config.php
    }
}

// ---------- Audit log (FR-20, NFR-12) ----------
function audit(string $aksi, string $target = '', string $hasil = 'berhasil'): void
{
    $u = current_user();
    try {
        q('INSERT INTO audit_log (actor_id, actor_username, aksi, target, hasil, ip) VALUES (?,?,?,?,?,?)', [
            $u['id'] ?? null,
            $u['username'] ?? null,
            mb_substr($aksi, 0, 80),
            mb_substr($target, 0, 255),
            mb_substr($hasil, 0, 20),
            client_ip(),
        ]);
    } catch (Throwable $e) {
        // Kegagalan audit tidak boleh menghentikan alur utama
    }
}

// ---------- Paginasi ----------
function paginate(int $total, int $perPage = 15): array
{
    $pages  = max(1, (int)ceil($total / $perPage));
    $page   = min(max(1, (int)($_GET['page'] ?? 1)), $pages);
    $offset = ($page - 1) * $perPage;
    return ['page' => $page, 'pages' => $pages, 'offset' => $offset, 'limit' => $perPage, 'total' => $total];
}

function pagination_html(array $p): string
{
    if ($p['pages'] <= 1) {
        return '';
    }
    $query = $_GET;
    $html  = '<div class="pagination">';
    $link  = function (int $n, string $label, bool $active = false) use ($query) {
        $query['page'] = $n;
        $cls = $active ? ' class="active"' : '';
        return '<a' . $cls . ' href="?' . e(http_build_query($query)) . '">' . e($label) . '</a>';
    };
    if ($p['page'] > 1) {
        $html .= $link($p['page'] - 1, '‹');
    }
    $start = max(1, $p['page'] - 2);
    $end   = min($p['pages'], $p['page'] + 2);
    for ($i = $start; $i <= $end; $i++) {
        $html .= $link($i, (string)$i, $i === $p['page']);
    }
    if ($p['page'] < $p['pages']) {
        $html .= $link($p['page'] + 1, '›');
    }
    return $html . '</div>';
}

// ---------- Format ----------
function tgl_id(?string $date): string
{
    if (!$date) {
        return '-';
    }
    $t = strtotime($date);
    return $t ? date('d/m/Y', $t) : '-';
}

function waktu_id(?string $dt): string
{
    if (!$dt) {
        return '-';
    }
    $t = strtotime($dt);
    return $t ? date('d/m/Y H:i', $t) : '-';
}

/** Cegah CSV/Excel formula injection. */
function csv_safe($v): string
{
    $s = (string)$v;
    if (is_numeric($s)) {
        return $s; // angka (mis. koordinat negatif) tidak perlu diberi awalan
    }
    if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        $s = "'" . $s;
    }
    return $s;
}

/** UUID v4 sederhana untuk transaction_id. */
function uuid4(): string
{
    $d = random_bytes(16);
    $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
    $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
}

/** Validasi kekuatan password: minimal 8 karakter, ada huruf dan angka. */
function password_error(string $pw): ?string
{
    if (strlen($pw) < 8) {
        return 'Password minimal 8 karakter.';
    }
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) {
        return 'Password harus mengandung huruf dan angka.';
    }
    return null;
}

/**
 * Apakah tabel ini sudah ada? (dipakai agar halaman tidak error bila database.sql belum diimpor ulang
 * setelah pembaruan). $tabel hanya boleh literal dari kode, bukan input pengguna.
 */
function tabel_ada(string $tabel): bool
{
    static $cache = [];
    if (!isset($cache[$tabel])) {
        try {
            db()->query('SELECT 1 FROM ' . $tabel . ' LIMIT 1');
            $cache[$tabel] = true;
        } catch (Throwable $e) {
            $cache[$tabel] = false;
        }
    }
    return $cache[$tabel];
}

// ---------- Tampilan ----------
/** Ikon SVG garis (24x24). */
function ikon(string $nama): string
{
    static $p = [
        'dashboard' => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
        'jurusan'   => '<path d="M3 21h18M5 21V9l7-5 7 5v12"/><path d="M9 21v-6h6v6M9 11h.01M15 11h.01"/>',
        'wilayah'   => '<path d="M12 21s-7-6.2-7-11.5A7 7 0 0119 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/>',
        'prodi'     => '<path d="M3 9l9-5 9 5-9 5-9-5z"/><path d="M7 11.5V16c0 1.2 2.2 2.5 5 2.5s5-1.3 5-2.5v-4.5"/>',
        'kelas'     => '<rect x="3" y="4" width="18" height="12" rx="1.5"/><path d="M8 20h8M12 16v4"/>',
        'matkul'    => '<path d="M5 4h11a3 3 0 013 3v13H8a3 3 0 01-3-3V4z"/><path d="M5 17a3 3 0 013-3h11"/>',
        'mahasiswa' => '<circle cx="9" cy="8" r="3.2"/><path d="M3 20c0-3.3 2.7-5.5 6-5.5s6 2.2 6 5.5"/><path d="M16 5.5a3 3 0 010 5.6M18 14.8c1.7.6 3 2.2 3 4.7"/>',
        'sesi'      => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'absensi'   => '<path d="M5 12.5l4.2 4.2L19 7"/>',
        'rekap'     => '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M3 15h18M9 3v18M15 3v18"/>',
        'profil'    => '<circle cx="12" cy="8" r="3.5"/><path d="M5 20c0-3.6 3-6 7-6s7 2.4 7 6"/>',
        'admin'     => '<path d="M12 3l7 3v5c0 4.5-3 8-7 10-4-2-7-5.5-7-10V6l7-3z"/>',
        'gear'      => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1"/>',
        'backup'    => '<ellipse cx="12" cy="6" rx="8" ry="3"/><path d="M4 6v6c0 1.7 3.6 3 8 3s8-1.3 8-3V6M4 12v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/>',
        'audit'     => '<path d="M6 3h9l4 4v14H6z"/><path d="M14 3v5h5M9 13h7M9 17h7"/>',
        'unduh'     => '<path d="M12 4v11M7.5 10.5L12 15l4.5-4.5M5 19h14"/>',
        'tambah'    => '<path d="M12 5v14M5 12h14"/>',
        'menu'      => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'keluar'    => '<path d="M14 4h5v16h-5M10 8l-4 4 4 4M6 12h10"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . ($p[$nama] ?? '') . '</svg>';
}

/** Lencana status absensi (hadir/terlambat/manual/alpa). */
function badge_status(string $status): string
{
    $label = STATUS_LABEL[$status] ?? $status;
    $warna = STATUS_WARNA[$status] ?? 'gray';
    return '<span class="badge badge-' . e($warna) . '">' . e($label) . '</span>';
}

/** Kelas CSS baris tabel menurut status. */
function baris_status(string $status): string
{
    return in_array($status, ['hadir', 'terlambat', 'manual', 'alpa'], true) ? 'st-' . $status : '';
}

/** Nama hari + tanggal Indonesia: "Sen, 24/11/2026". */
function tgl_hari(?string $date): string
{
    if (!$date) {
        return '-';
    }
    $t = strtotime($date);
    if (!$t) {
        return '-';
    }
    $h = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'][(int)date('w', $t)];
    return $h . ', ' . date('d/m/Y', $t);
}

/** Pilihan <option> dari array nilai => label. */
function opsi_html(array $pilihan, string $dipilih = ''): string
{
    $h = '';
    foreach ($pilihan as $v => $l) {
        $h .= '<option value="' . e($v) . '"' . ((string)$v === $dipilih ? ' selected' : '') . '>' . e($l) . '</option>';
    }
    return $h;
}

/** Legenda warna status (dipakai bersama strip pertemuan). */
function legenda_status(): string
{
    return '<div class="legend"><span><i style="background:var(--hadir)"></i>Hadir</span><span><i style="background:var(--telat)"></i>Terlambat</span>'
        . '<span><i style="background:var(--alpa)"></i>Alpa</span><span><i style="background:var(--manual)"></i>Manual</span>'
        . '<span><i style="border:1px dashed #c2ccd7"></i>Belum ada / bukan peserta</span></div>';
}

/** Strip pertemuan: $sel = [nomor pertemuan => status]; $total = jumlah kotak. */
function strip_pertemuan(array $sel, int $total): string
{
    $kls = ['hadir' => 'h', 'terlambat' => 't', 'alpa' => 'a', 'manual' => 'm'];
    $h = '<div class="strip">';
    for ($i = 1; $i <= $total; $i++) {
        $st = $sel[$i] ?? '';
        $label = $st !== '' ? (STATUS_LABEL[$st] ?? $st) : 'Belum ada';
        $h .= '<span class="cell ' . ($kls[$st] ?? 'x') . '" title="Pertemuan ' . $i . ': ' . e($label) . '">' . $i . '</span>';
    }
    return $h . '</div>';
}


/** Nama hari penuh dalam bahasa Indonesia untuk tanggal Y-m-d. */
function hari_nama(?string $date): string
{
    $t = $date ? strtotime($date) : false;
    return $t ? ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'][(int)date('w', $t)] : '';
}
