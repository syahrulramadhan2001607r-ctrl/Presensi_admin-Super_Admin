<?php
/**
 * Penghubung ke layanan AI pengenalan wajah (folder layanan_ai, FastAPI).
 * Alamat dan API key diatur di panel: Super Admin > Konfigurasi (kunci ai_url, ai_api_key).
 * Layanan AI hanya mencocokkan wajah berdasarkan NIM; data mahasiswa tetap di database panel ini.
 */

const AI_URL_BAWAAN = 'http://127.0.0.1:8000';
const AI_FOTO_MIN   = 3;
const AI_FOTO_MAKS  = 8;
const AI_FOTO_BYTES = 6 * 1024 * 1024;

function wajah_wajib(): bool
{
    return get_config('wajah_wajib', '1') === '1';
}

function ai_url(): string
{
    $u = trim((string)(get_config('ai_url', '') ?: (getenv('PRESENSI_AI_URL') ?: AI_URL_BAWAAN)));
    return rtrim($u, '/');
}

/**
 * Kunci yang sedang dipakai. Urutan: isian di Konfigurasi, lalu variabel lingkungan, lalu hasil pairing otomatis.
 * $baru mengganti kunci untuk sisa permintaan ini (get_config menyimpan cache, jadi tidak bisa dibaca ulang).
 */
function ai_key(?string $baru = null): string
{
    static $sesi = null;
    static $sudahCoba = false;
    if ($baru !== null) {
        $sesi = $baru;
        return $sesi;
    }
    if ($sesi !== null) {
        return $sesi;
    }
    $k = (string)(get_config('ai_api_key', '') ?: (getenv('PRESENSI_AI_KEY') ?: ''));
    if ($k !== '') {
        return $sesi = $k;
    }
    // Belum ada kunci: minta langsung ke layanan AI (sekali per permintaan halaman).
    if (!$sudahCoba) {
        $sudahCoba = true;
        if (ai_pair()) {
            return $sesi;
        }
    }
    return 'dev-key';
}

/**
 * Ambil kunci dari layanan AI (GET /pair). Hanya berhasil bila layanan berjalan tanpa API_KEY di komputer yang sama.
 * Kunci hasilnya disimpan di Konfigurasi dan dipakai langsung. @return bool true bila kunci berubah atau baru didapat.
 */
function ai_pair(): bool
{
    $r = ai_http('GET', '/pair', [], [], 4, '');
    $k = is_array($r['data']) ? (string)($r['data']['api_key'] ?? '') : '';
    if (!$r['ok'] || strlen($k) < 8 || strlen($k) > 200 || !preg_match('/^[\x21-\x7e]+$/', $k)) {
        return false;
    }
    $lama = (string)get_config('ai_api_key', '');
    ai_key($k);
    if ($lama === $k) {
        return false;
    }
    $GLOBALS['ai_dipasangkan'] = true; // dipakai ai_health untuk memberi tahu admin
    try {
        set_config('ai_api_key', $k);
    } catch (Throwable $e) {
        // Kunci tetap dipakai untuk permintaan ini walau gagal disimpan.
    }
    return true;
}

/**
 * Permintaan ke layanan AI.
 * @param array $fields kolom teks multipart
 * @param array $files  daftar ['path'=>..., 'nama'=>..., 'mime'=>...] dikirim sebagai kolom "files"
 * @return array{ok:bool, code:int, data:?array, error:string}
 */
function ai_http(string $method, string $path, array $fields = [], array $files = [], int $timeout = 40, ?string $kunci = null): array
{
    $r = ai_kirim($method, $path, $fields, $files, $timeout, $kunci);
    // Ditolak karena kunci salah: coba ambil kunci yang benar dari layanan (bila berjalan di mode otomatis), lalu ulangi sekali.
    if ($r['code'] === 401 && $kunci === null && $path !== '/pair' && ai_pair()) {
        $r = ai_kirim($method, $path, $fields, $files, $timeout, null);
    }
    return $r;
}

/** Satu kali permintaan HTTP ke layanan AI. $kunci '' = tanpa header kunci, null = pakai ai_key(). */
function ai_kirim(string $method, string $path, array $fields, array $files, int $timeout, ?string $kunci): array
{
    $url = ai_url() . $path;
    $k = $kunci ?? ai_key();
    $headers = ['Accept: application/json'];
    if ($k !== '') {
        array_unshift($headers, 'X-API-Key: ' . $k);
    }
    $body = null;
    if ($fields || $files) {
        $b = 'ai' . bin2hex(random_bytes(12));
        $body = '';
        foreach ($fields as $k => $v) {
            $body .= "--$b\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n$v\r\n";
        }
        foreach ($files as $f) {
            $isi = file_get_contents($f['path']);
            if ($isi === false) {
                continue;
            }
            $nama = preg_replace('/[^A-Za-z0-9._-]/', '_', $f['nama'] ?? 'foto.jpg');
            $body .= "--$b\r\nContent-Disposition: form-data; name=\"files\"; filename=\"$nama\"\r\nContent-Type: " . ($f['mime'] ?? 'image/jpeg') . "\r\n\r\n$isi\r\n";
        }
        $body .= "--$b--\r\n";
        $headers[] = "Content-Type: multipart/form-data; boundary=$b";
    }

    $raw = null;
    $code = 0;
    $err = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($raw === false) {
            $err = curl_error($ch);
            $raw = null;
        }
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body ?? '',
            'timeout' => $timeout, 'ignore_errors' => true,
        ]]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false) {
            $err = 'tidak dapat terhubung';
            $raw = null;
        }
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $mm)) {
                $code = (int)$mm[1];
            }
        }
    }
    if ($raw === null) {
        return ['ok' => false, 'code' => 0, 'data' => null, 'error' => $err ?: 'tidak dapat terhubung'];
    }
    $data = json_decode($raw, true);
    return ['ok' => $code >= 200 && $code < 300 && is_array($data), 'code' => $code,
            'data' => is_array($data) ? $data : null, 'error' => $code >= 400 ? 'HTTP ' . $code : ''];
}

/**
 * Cek layanan AI. Bila hidup tetapi menolak kunci, coba sambungkan otomatis dulu.
 * @return array{ok:bool, info:?array, error:string, kunci_valid:bool, otomatis:bool, pair_tersedia:bool}
 */
function ai_health(): array
{
    $r = ai_http('GET', '/health', [], [], 5);
    $info = $r['data'];
    $ditaut = !empty($GLOBALS['ai_dipasangkan']);
    if ($r['ok'] && is_array($info) && ($info['kunci_valid'] ?? true) === false && ai_pair()) {
        $r = ai_http('GET', '/health', [], [], 5);
        $info = $r['data'];
        $ditaut = true;
    }
    return [
        'ok'            => $r['ok'],
        'info'          => $info,
        'error'         => $r['error'],
        'kunci_valid'   => $r['ok'] && is_array($info) && ($info['kunci_valid'] ?? true) !== false,
        'otomatis'      => $ditaut,
        'pair_tersedia' => $r['ok'] && is_array($info) && !empty($info['pair_tersedia']),
    ];
}

function ai_daftar(string $nim, string $nama, array $foto): array
{
    return ai_http('POST', '/faces/register', ['nim' => $nim, 'name' => $nama, 'liveness' => '1', 'min_photos' => (string)AI_FOTO_MIN], $foto, 90);
}

/** Periksa foto (ada wajah asli? cukup jumlahnya?) tanpa menyimpan apa pun di layanan AI. */
function ai_cek(array $foto): array
{
    return ai_http('POST', '/faces/check', ['liveness' => '1', 'min_photos' => (string)AI_FOTO_MIN], $foto, 90);
}

function ai_verifikasi(string $nim, array $foto): array
{
    return ai_http('POST', '/verify', ['nim' => $nim, 'liveness' => '1'], $foto, 40);
}

function ai_hapus(string $nim): bool
{
    $r = ai_http('DELETE', '/faces/' . rawurlencode($nim), [], [], 10);
    return $r['ok'];
}

/**
 * Ambil foto unggahan $_FILES[$kunci] (array). Hanya JPEG/PNG, maks AI_FOTO_BYTES per foto, maksimal $maks foto. Jumlah minimal diperiksa pemanggil.
 * @return array{foto:array, galat:?string}
 */
function ai_ambil_foto(string $kunci, int $maks): array
{
    $out = [];
    $f = $_FILES[$kunci] ?? null;
    if (!$f) {
        return ['foto' => [], 'galat' => null];
    }
    $nama = is_array($f['name']) ? $f['name'] : [$f['name']];
    $tmp  = is_array($f['tmp_name']) ? $f['tmp_name'] : [$f['tmp_name']];
    $err  = is_array($f['error']) ? $f['error'] : [$f['error']];
    foreach ($tmp as $i => $path) {
        if (($err[$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($path)) {
            continue;
        }
        if (filesize($path) > AI_FOTO_BYTES) {
            return ['foto' => [], 'galat' => 'Ukuran foto terlalu besar (maksimal 6 MB per foto).'];
        }
        $info = @getimagesize($path);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            return ['foto' => [], 'galat' => 'Foto harus berformat JPEG atau PNG.'];
        }
        $out[] = ['path' => $path, 'nama' => 'foto' . count($out) . ($info[2] === IMAGETYPE_PNG ? '.png' : '.jpg'), 'mime' => $info['mime']];
    }
    if (count($out) > $maks) {
        return ['foto' => [], 'galat' => "Maksimal $maks foto."];
    }
    return ['foto' => $out, 'galat' => null];
}

/** Baris status wajah mahasiswa, atau null bila belum terdaftar. */
function wajah_terdaftar_row(int $mahasiswaId): ?array
{
    $r = q('SELECT * FROM mahasiswa_wajah WHERE mahasiswa_id = ?', [$mahasiswaId])->fetch();
    return $r ?: null;
}
