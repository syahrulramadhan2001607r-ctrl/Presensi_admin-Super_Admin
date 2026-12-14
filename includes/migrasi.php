<?php
/**
 * Migrasi skema otomatis (idempoten). Dijalankan sekali oleh bootstrap bila konfigurasi 'skema_versi' < SKEMA_VERSI.
 * Aman untuk database BARU (database.sql terbaru) maupun database LAMA (versi presensi wajah sebelumnya):
 * tabel/kolom yang sudah ada dilewati, tidak ada data yang dihapus.
 */
const SKEMA_VERSI = 8;

function migrasi_otomatis(): void
{
    try {
        if (!tabel_ada('konfigurasi')) {
            return; // database.sql belum diimpor
        }
        if ((int)get_config('skema_versi', '0') >= SKEMA_VERSI) {
            return;
        }
        migrasi_jalankan();
    } catch (Throwable $e) {
        error_log('[migrasi] ' . $e->getMessage());
        if (defined('APP_DEBUG') && APP_DEBUG && !defined('API_MODE')) {
            echo '<pre>Migrasi gagal: ' . htmlspecialchars($e->getMessage()) . '</pre>';
        }
    }
}

function mig_kolom_ada(string $tabel, string $kolom): bool
{
    if (db_driver() === 'sqlite') {
        foreach (db()->query('PRAGMA table_info(' . $tabel . ')')->fetchAll() as $r) {
            if (strcasecmp($r['name'], $kolom) === 0) {
                return true;
            }
        }
        return false;
    }
    return (bool)q('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$tabel, $kolom])->fetchColumn();
}

function mig_indeks_ada(string $tabel, string $indeks): bool
{
    if (db_driver() === 'sqlite') {
        foreach (db()->query('PRAGMA index_list(' . $tabel . ')')->fetchAll() as $r) {
            if (strcasecmp($r['name'], $indeks) === 0) {
                return true;
            }
        }
        return false;
    }
    return (bool)q('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
        [$tabel, $indeks])->fetchColumn();
}

/** Buat tabel bila belum ada. $kolom memakai {PK} untuk kunci utama otomatis. */
function mig_tabel(string $nama, string $kolom): void
{
    $sqlite = db_driver() === 'sqlite';
    $pk  = $sqlite ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : 'id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
    $akhir = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    db()->exec('CREATE TABLE IF NOT EXISTS ' . $nama . ' (' . str_replace('{PK}', $pk, $kolom) . ')' . $akhir);
}

function mig_tambah_kolom(string $tabel, string $kolom, string $definisi): void
{
    if (!mig_kolom_ada($tabel, $kolom)) {
        db()->exec("ALTER TABLE $tabel ADD COLUMN $kolom $definisi");
    }
}

function mig_config_awal(string $kunci, string $nilai): void
{
    if (!q('SELECT 1 FROM konfigurasi WHERE kunci = ?', [$kunci])->fetchColumn()) {
        q('INSERT INTO konfigurasi (kunci, nilai, updated_by) VALUES (?,?,?)', [$kunci, $nilai, 'system']);
    }
}

function migrasi_jalankan(): void
{
    $sqlite = db_driver() === 'sqlite';
    $sekarang = date('Y-m-d H:i:s');

    // --- Tabel master baru ---
    mig_tabel('jurusan', '{PK}, kode VARCHAR(20) NOT NULL UNIQUE, nama VARCHAR(120) NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
    mig_tabel('wilayah', '{PK}, nama VARCHAR(100) NOT NULL UNIQUE, lat DOUBLE NOT NULL, lng DOUBLE NOT NULL, radius_m INT NOT NULL DEFAULT 100, '
        . 'alamat VARCHAR(255) NULL, dibuat_oleh VARCHAR(100) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
    mig_tabel('prodi', '{PK}, kode VARCHAR(20) NOT NULL UNIQUE, nama VARCHAR(120) NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
    mig_tabel('kelas', '{PK}, nama VARCHAR(50) NOT NULL UNIQUE, prodi_id INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
    mig_tabel('matakuliah', '{PK}, kode VARCHAR(20) NOT NULL, nama VARCHAR(120) NOT NULL, dosen VARCHAR(100) NULL, '
        . 'sks INT NOT NULL DEFAULT 0, prodi_id INT NULL, minimal_hadir INT NOT NULL DEFAULT 16, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
    mig_tabel('matakuliah_kelas', 'matakuliah_id INT NOT NULL, kelas VARCHAR(50) NOT NULL, PRIMARY KEY (matakuliah_id, kelas)');

    // --- Tabel yang belum ada pada database versi paling lama ---
    mig_tabel('sesi_presensi', '{PK}, matakuliah_id INT NULL, pertemuan_ke INT NULL, nama VARCHAR(50) NOT NULL, tanggal DATE NOT NULL, '
        . "jam_mulai TIME NOT NULL, jam_selesai TIME NOT NULL, kelas VARCHAR(50) NOT NULL DEFAULT '', toleransi_menit INT NULL, "
        . 'status_aktif TINYINT NOT NULL DEFAULT 1, alpa_diproses TINYINT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
    mig_tabel('mahasiswa_akun', 'mahasiswa_id INT NOT NULL PRIMARY KEY, password_hash VARCHAR(255) NOT NULL, last_login DATETIME NULL, '
        . 'updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
    mig_tabel('mahasiswa_token', '{PK}, mahasiswa_id INT NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE, perangkat VARCHAR(100) NULL, '
        . 'created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, last_used DATETIME NULL, expires_at DATETIME NOT NULL');

    // --- Akun aplikasi untuk mahasiswa lama yang belum punya (password awal = NIM) ---
    $tanpaAkun = q('SELECT m.id, m.nim FROM mahasiswa m LEFT JOIN mahasiswa_akun a ON a.mahasiswa_id = m.id WHERE a.mahasiswa_id IS NULL')->fetchAll();
    foreach ($tanpaAkun as $m) {
        q('INSERT INTO mahasiswa_akun (mahasiswa_id, password_hash, updated_at) VALUES (?,?,?)',
            [$m['id'], password_hash((string)$m['nim'], PASSWORD_DEFAULT), date('Y-m-d H:i:s')]);
    }

    // --- Kolom baru pada sesi & presensi ---
    mig_tambah_kolom('prodi', 'jurusan_id', 'INT NULL');
    mig_tambah_kolom('sesi_presensi', 'wilayah_id', 'INT NULL');
    mig_tambah_kolom('sesi_presensi', 'matakuliah_id', 'INT NULL');
    mig_tambah_kolom('sesi_presensi', 'pertemuan_ke', 'INT NULL');
    mig_tambah_kolom('sesi_presensi', 'toleransi_menit', 'INT NULL');
    $barisAlpaBaru = !mig_kolom_ada('sesi_presensi', 'alpa_diproses');
    mig_tambah_kolom('sesi_presensi', 'alpa_diproses', 'TINYINT NOT NULL DEFAULT 0');
    mig_tambah_kolom('sesi_presensi', 'jam_selesai_awal', 'TIME NULL');
    mig_tambah_kolom('sesi_presensi', 'ditutup_oleh', 'VARCHAR(100) NULL');
    mig_tambah_kolom('kelas', 'dibuat_oleh', 'INT NULL');
    mig_tambah_kolom('presensi', 'sesi_id', 'INT NULL');
    mig_tambah_kolom('presensi', 'lat', 'DECIMAL(10,7) NULL');
    mig_tambah_kolom('presensi', 'lng', 'DECIMAL(10,7) NULL');
    mig_tambah_kolom('presensi', 'akurasi_m', 'FLOAT NULL');
    mig_tambah_kolom('presensi', 'alamat', 'VARCHAR(255) NULL');
    mig_tambah_kolom('presensi', 'lokasi_palsu', 'TINYINT NOT NULL DEFAULT 0');
    mig_tambah_kolom('presensi', 'confidence', 'DECIMAL(5,4) NULL');
    // Status pendaftaran wajah (data wajahnya sendiri disimpan layanan AI, dikunci per NIM)
    mig_tabel('mahasiswa_wajah', 'mahasiswa_id INT NOT NULL PRIMARY KEY, jumlah_foto INT NOT NULL DEFAULT 0, terdaftar_pada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');

    if (!$sqlite) {
        // status presensi bertambah: terlambat & alpa
        db()->exec("ALTER TABLE presensi MODIFY status ENUM('hadir','terlambat','manual','alpa') NOT NULL DEFAULT 'hadir'");
        // nama sesi tidak lagi harus unik per tanggal (beberapa mata kuliah bisa punya "Pertemuan 3" di hari yang sama)
        if (mig_indeks_ada('sesi_presensi', 'uk_sesi')) {
            db()->exec('ALTER TABLE sesi_presensi DROP INDEX uk_sesi');
        }
        // kode mata kuliah tidak lagi harus unik (kode sama dapat dipakai kelas berbeda)
        if (mig_indeks_ada('matakuliah', 'kode')) {
            db()->exec('ALTER TABLE matakuliah DROP INDEX kode');
        }
        if (!mig_indeks_ada('matakuliah', 'idx_mk_kode')) {
            db()->exec('ALTER TABLE matakuliah ADD INDEX idx_mk_kode (kode)');
        }
        if (!mig_indeks_ada('presensi', 'idx_presensi_sesi')) {
            db()->exec('ALTER TABLE presensi ADD INDEX idx_presensi_sesi (sesi_id)');
        }
        if (!mig_indeks_ada('sesi_presensi', 'idx_sesi_mk')) {
            db()->exec('ALTER TABLE sesi_presensi ADD INDEX idx_sesi_mk (matakuliah_id, kelas)');
        }
    } else {
        db()->exec('CREATE INDEX IF NOT EXISTS idx_presensi_sesi ON presensi (sesi_id)');
    }

    // --- Data: kelas diambil dari kelas yang sudah dipakai mahasiswa/sesi ---
    foreach (q("SELECT DISTINCT kelas FROM mahasiswa WHERE kelas <> '' UNION SELECT DISTINCT kelas FROM sesi_presensi WHERE kelas <> ''")->fetchAll(PDO::FETCH_COLUMN) as $k) {
        if (!q('SELECT 1 FROM kelas WHERE nama = ?', [$k])->fetchColumn()) {
            q('INSERT INTO kelas (nama, created_at) VALUES (?,?)', [$k, $sekarang]);
        }
    }
    // Catatan presensi lama ditautkan ke sesinya (berdasarkan tanggal + nama sesi)
    db()->exec('UPDATE presensi SET sesi_id = (SELECT s.id FROM sesi_presensi s WHERE s.tanggal = presensi.tanggal AND s.nama = presensi.sesi LIMIT 1) WHERE sesi_id IS NULL');
    // Sesi yang sudah lewat sebelum pembaruan tidak dialpakan mundur
    if ($barisAlpaBaru) {
        q('UPDATE sesi_presensi SET alpa_diproses = 1 WHERE tanggal < ?', [date('Y-m-d')]);
    }

    // --- Pengaturan bawaan ---
    mig_config_awal('toleransi_terlambat', '15');
    mig_config_awal('min_unduh', '14');
    mig_config_awal('minimal_hadir', '16');
    mig_config_awal('daftar_terbuka', '1');
    mig_config_awal('lokasi_wajib', '1');
    mig_config_awal('wajah_wajib', '1');
    mig_config_awal('ai_url', '');
    mig_config_awal('ai_api_key', '');
    mig_config_awal('kampus_lat', '');
    mig_config_awal('kampus_lng', '');
    mig_config_awal('kampus_radius_m', '300');

    // --- v7: pendaftaran mahasiswa dengan persetujuan admin + email ---
    mig_tabel('pendaftaran_mhs', '{PK}, nim VARCHAR(30) NOT NULL, nama VARCHAR(120) NOT NULL, kelas VARCHAR(50) NOT NULL DEFAULT \'\', '
        . 'email VARCHAR(120) NOT NULL, password_hash VARCHAR(255) NULL, status VARCHAR(12) NOT NULL DEFAULT \'menunggu\', '
        . 'alasan_tolak VARCHAR(255) NULL, diproses_oleh VARCHAR(50) NULL, diproses_pada DATETIME NULL, '
        . 'email_status VARCHAR(10) NOT NULL DEFAULT \'belum\', email_error VARCHAR(255) NULL, email_waktu DATETIME NULL, '
        . 'ip VARCHAR(45) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP');
    mig_tambah_kolom('mahasiswa', 'email', 'VARCHAR(120) NULL');
    if ($sqlite) {
        db()->exec('CREATE INDEX IF NOT EXISTS idx_pend_status ON pendaftaran_mhs (status, created_at)');
        db()->exec('CREATE INDEX IF NOT EXISTS idx_pend_nim ON pendaftaran_mhs (nim)');
        db()->exec('CREATE INDEX IF NOT EXISTS idx_pend_email ON pendaftaran_mhs (email)');
    } else {
        foreach (['idx_pend_status' => 'status, created_at', 'idx_pend_nim' => 'nim', 'idx_pend_email' => 'email'] as $nm => $kol) {
            if (!mig_indeks_ada('pendaftaran_mhs', $nm)) {
                db()->exec("ALTER TABLE pendaftaran_mhs ADD INDEX $nm ($kol)");
            }
        }
    }
    // --- v8: foto wajah ikut dikirim saat mendaftar (disimpan sementara sampai admin memproses) ---
    mig_tambah_kolom('pendaftaran_mhs', 'jumlah_foto', 'INT NOT NULL DEFAULT 0');
    mig_config_awal('daftar_foto_wajib', '1');
    mig_config_awal('daftar_perlu_acc', '1');
    mig_config_awal('email_domain_diizinkan', '');
    mig_config_awal('email_cek_mx', '0');
    mig_config_awal('smtp_host', '');
    mig_config_awal('smtp_port', '587');
    mig_config_awal('smtp_enkripsi', 'tls');
    mig_config_awal('smtp_user', '');
    mig_config_awal('smtp_pass', '');
    mig_config_awal('email_pengirim', '');
    mig_config_awal('email_nama_pengirim', '');
    set_config('skema_versi', (string)SKEMA_VERSI);
}
