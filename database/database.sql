-- ============================================================
-- Database: Presensi ITH - Panel Admin & Super Admin + Aplikasi Mahasiswa
-- Cara pakai: http://localhost/phpmyadmin -> tab "Import" -> pilih file ini -> Go
-- Aman diimpor ulang: tabel yang sudah ada TIDAK dihapus dan data lama tidak tertimpa.
-- Database LAMA (versi presensi wajah) diperbarui otomatis oleh panel saat pertama dibuka
-- (lihat includes/migrasi.php); mengimpor file ini lebih dulu juga aman.
-- ============================================================

CREATE DATABASE IF NOT EXISTS `presensi_wajah`
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `presensi_wajah`;

-- ---------------------------------------------------------------- Akun pengelola
CREATE TABLE IF NOT EXISTS `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(50) NOT NULL,
  `nama_lengkap` VARCHAR(100) NOT NULL,
  `email` VARCHAR(120) DEFAULT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('admin','superadmin') NOT NULL DEFAULT 'admin',
  `status_aktif` TINYINT(1) NOT NULL DEFAULT 1,
  `last_login` DATETIME DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ip` VARCHAR(45) NOT NULL,
  `username` VARCHAR(50) NOT NULL,
  `waktu` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ip_waktu` (`ip`,`waktu`),
  KEY `idx_user_waktu` (`username`,`waktu`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `konfigurasi` (
  `kunci` VARCHAR(60) NOT NULL,
  `nilai` VARCHAR(255) NOT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` VARCHAR(50) DEFAULT NULL,
  PRIMARY KEY (`kunci`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_id` INT UNSIGNED DEFAULT NULL,
  `actor_username` VARCHAR(50) DEFAULT NULL,
  `aksi` VARCHAR(80) NOT NULL,
  `target` VARCHAR(255) DEFAULT NULL,
  `hasil` VARCHAR(20) NOT NULL DEFAULT 'berhasil',
  `ip` VARCHAR(45) DEFAULT NULL,
  `waktu` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_waktu` (`waktu`),
  KEY `idx_aksi` (`aksi`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- Master akademik
CREATE TABLE IF NOT EXISTS `jurusan` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kode` VARCHAR(20) NOT NULL,
  `nama` VARCHAR(120) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `kode` (`kode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Wilayah absen: titik pusat + radius. Sesi yang memilih wilayah hanya bisa diabsen dari dalam radius itu.
CREATE TABLE IF NOT EXISTS `wilayah` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nama` VARCHAR(100) NOT NULL,
  `lat` DOUBLE NOT NULL,
  `lng` DOUBLE NOT NULL,
  `radius_m` INT NOT NULL DEFAULT 100,
  `alamat` VARCHAR(255) NULL,
  `dibuat_oleh` VARCHAR(100) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `nama` (`nama`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `prodi` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kode` VARCHAR(20) NOT NULL,
  `nama` VARCHAR(120) NOT NULL,
  `jurusan_id` INT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `kode` (`kode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `kelas` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nama` VARCHAR(50) NOT NULL,
  `prodi_id` INT NULL,
  `dibuat_oleh` INT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `nama` (`nama`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `matakuliah` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kode` VARCHAR(20) NOT NULL,
  `nama` VARCHAR(120) NOT NULL,
  `dosen` VARCHAR(100) NULL,
  `sks` INT NOT NULL DEFAULT 0,
  `prodi_id` INT NULL,
  `minimal_hadir` INT NOT NULL DEFAULT 16,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_mk_kode` (`kode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kelas yang mengambil mata kuliah (satu mata kuliah dapat dipakai beberapa kelas; kode yang sama boleh dipakai untuk kelas berbeda)
CREATE TABLE IF NOT EXISTS `matakuliah_kelas` (
  `matakuliah_id` INT NOT NULL,
  `kelas` VARCHAR(50) NOT NULL,
  PRIMARY KEY (`matakuliah_id`,`kelas`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mahasiswa` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nim` VARCHAR(30) NOT NULL,
  `nama` VARCHAR(120) NOT NULL,
  `kelas` VARCHAR(50) NOT NULL DEFAULT '',
  `email` VARCHAR(120) DEFAULT NULL,
  `status_aktif` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_nim` (`nim`),
  KEY `idx_kelas` (`kelas`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- Pendaftaran mahasiswa (menunggu persetujuan admin)
-- status: menunggu | disetujui | ditolak. Password disimpan sebagai hash bcrypt, tidak pernah dikirim lewat email.
CREATE TABLE IF NOT EXISTS `pendaftaran_mhs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nim` VARCHAR(30) NOT NULL,
  `nama` VARCHAR(120) NOT NULL,
  `kelas` VARCHAR(50) NOT NULL DEFAULT '',
  `email` VARCHAR(120) NOT NULL,
  `password_hash` VARCHAR(255) DEFAULT NULL,
  `status` VARCHAR(12) NOT NULL DEFAULT 'menunggu',
  `alasan_tolak` VARCHAR(255) DEFAULT NULL,
  `diproses_oleh` VARCHAR(50) DEFAULT NULL,
  `diproses_pada` DATETIME DEFAULT NULL,
  `email_status` VARCHAR(10) NOT NULL DEFAULT 'belum',
  `email_error` VARCHAR(255) DEFAULT NULL,
  `email_waktu` DATETIME DEFAULT NULL,
  `ip` VARCHAR(45) DEFAULT NULL,
  `jumlah_foto` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pend_status` (`status`,`created_at`),
  KEY `idx_pend_nim` (`nim`),
  KEY `idx_pend_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- Sesi & absensi
-- Satu baris = satu pertemuan mata kuliah untuk satu kelas. kelas = '' berarti semua kelas peserta mata kuliah.
CREATE TABLE IF NOT EXISTS `sesi_presensi` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `matakuliah_id` INT NULL,
  `pertemuan_ke` INT NULL,
  `nama` VARCHAR(50) NOT NULL,
  `tanggal` DATE NOT NULL,
  `jam_mulai` TIME NOT NULL,
  `jam_selesai` TIME NOT NULL,
  `kelas` VARCHAR(50) NOT NULL DEFAULT '',
  `wilayah_id` INT NULL,
  `toleransi_menit` INT NULL,
  `status_aktif` TINYINT(1) NOT NULL DEFAULT 1,
  `alpa_diproses` TINYINT NOT NULL DEFAULT 0,
  `jam_selesai_awal` TIME NULL,
  `ditutup_oleh` VARCHAR(100) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_tanggal` (`tanggal`),
  KEY `idx_sesi_mk` (`matakuliah_id`,`kelas`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Satu catatan per mahasiswa per sesi. status: hadir | terlambat | manual | alpa
CREATE TABLE IF NOT EXISTS `presensi` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `mahasiswa_id` INT UNSIGNED NOT NULL,
  `tanggal` DATE NOT NULL,
  `sesi` VARCHAR(50) NOT NULL DEFAULT 'Sesi 1',
  `sesi_id` INT NULL,
  `waktu` DATETIME NOT NULL,
  `confidence` DECIMAL(5,4) DEFAULT NULL,
  `status` ENUM('hadir','terlambat','manual','alpa') NOT NULL DEFAULT 'hadir',
  `device_id` VARCHAR(50) DEFAULT NULL,
  `model_version` VARCHAR(50) DEFAULT NULL,
  `transaction_id` CHAR(36) NOT NULL,
  `keterangan` VARCHAR(255) DEFAULT NULL,
  `lat` DECIMAL(10,7) NULL,
  `lng` DECIMAL(10,7) NULL,
  `akurasi_m` FLOAT NULL,
  `alamat` VARCHAR(255) NULL,
  `lokasi_palsu` TINYINT NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_transaksi` (`transaction_id`),
  UNIQUE KEY `uk_mhs_sesi` (`mahasiswa_id`,`tanggal`,`sesi`),
  KEY `idx_tanggal` (`tanggal`),
  KEY `idx_presensi_sesi` (`sesi_id`),
  CONSTRAINT `fk_presensi_mhs` FOREIGN KEY (`mahasiswa_id`) REFERENCES `mahasiswa`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------- Akun & sesi login aplikasi mahasiswa
CREATE TABLE IF NOT EXISTS `mahasiswa_akun` (
  `mahasiswa_id` INT UNSIGNED NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `last_login` DATETIME DEFAULT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`mahasiswa_id`),
  CONSTRAINT `fk_akun_mhs` FOREIGN KEY (`mahasiswa_id`) REFERENCES `mahasiswa`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mahasiswa_token` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `mahasiswa_id` INT UNSIGNED NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `perangkat` VARCHAR(100) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_used` DATETIME DEFAULT NULL,
  `expires_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_token` (`token_hash`),
  KEY `idx_mhs` (`mahasiswa_id`),
  CONSTRAINT `fk_token_mhs` FOREIGN KEY (`mahasiswa_id`) REFERENCES `mahasiswa`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Status pendaftaran wajah mahasiswa. Data wajahnya (embedding) disimpan layanan AI, per NIM.
CREATE TABLE IF NOT EXISTS `mahasiswa_wajah` (
  `mahasiswa_id` INT UNSIGNED NOT NULL,
  `jumlah_foto` INT NOT NULL DEFAULT 0,
  `terdaftar_pada` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`mahasiswa_id`),
  CONSTRAINT `fk_wajah_mhs` FOREIGN KEY (`mahasiswa_id`) REFERENCES `mahasiswa`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- DATA AWAL
-- Akun panel (WAJIB diganti setelah login pertama):
--   superadmin / SuperAdmin@123      admin / Admin@12345
-- Akun aplikasi mahasiswa: NIM + password awal = NIM (ganti lewat Profil > Ubah password di aplikasi).
-- ------------------------------------------------------------
INSERT IGNORE INTO `users` (`username`,`nama_lengkap`,`email`,`password_hash`,`role`,`status_aktif`) VALUES
('superadmin','Super Administrator','superadmin@example.com','$2y$10$TY/rlG7QO8i9kOQk2k7Ng.i8bIKYPL8XwG1EaxfIXRNmjAq86h64m','superadmin',1),
('admin','Administrator','admin@example.com','$2y$10$9D3FvfUqpKvle8qQZl9yNOU6pby7LeLaEYLaC7jiKuzEdG9k8i.Kq','admin',1);

INSERT IGNORE INTO `konfigurasi` (`kunci`,`nilai`,`updated_by`) VALUES
('zona_waktu','Asia/Jakarta','system'),
('skema_versi','8','system'),
('daftar_foto_wajib','1','system'),
('toleransi_terlambat','15','system'),
('min_unduh','14','system'),
('minimal_hadir','16','system'),
('daftar_terbuka','1','system'),
('daftar_perlu_acc','1','system'),
('email_domain_diizinkan','','system'),
('email_cek_mx','0','system'),
('smtp_host','','system'),
('smtp_port','587','system'),
('smtp_enkripsi','tls','system'),
('smtp_user','','system'),
('smtp_pass','','system'),
('email_pengirim','','system'),
('email_nama_pengirim','','system'),
('lokasi_wajib','1','system'),
('wajah_wajib','1','system'),
('ai_url','','system'),
('ai_api_key','','system'),
('kampus_lat','','system'),
('kampus_lng','','system'),
('kampus_radius_m','300','system');

INSERT IGNORE INTO `jurusan` (`id`,`kode`,`nama`) VALUES (1,'TI','Teknologi Informasi');
INSERT IGNORE INTO `prodi` (`id`,`kode`,`nama`,`jurusan_id`) VALUES (1,'IK','Ilmu Komputer',1);

INSERT IGNORE INTO `kelas` (`id`,`nama`,`prodi_id`) VALUES (1,'IK24-A',1),(2,'IK24-B',1),(3,'IK24-C',1);

INSERT IGNORE INTO `matakuliah` (`id`,`kode`,`nama`,`dosen`,`sks`,`prodi_id`,`minimal_hadir`) VALUES
(1,'IK2401','Pemrograman Mobile',NULL,3,1,16),
(2,'IK2402','Basis Data',NULL,3,1,16),
(3,'IK2403','Jaringan Komputer',NULL,3,1,16);

INSERT IGNORE INTO `matakuliah_kelas` (`matakuliah_id`,`kelas`) VALUES
(1,'IK24-A'),(1,'IK24-B'),(1,'IK24-C'),
(2,'IK24-A'),(2,'IK24-B'),(2,'IK24-C'),
(3,'IK24-A'),(3,'IK24-B'),(3,'IK24-C');

-- Mahasiswa dari Data_MHS.pdf
INSERT IGNORE INTO `mahasiswa` (`nim`,`nama`,`kelas`,`status_aktif`) VALUES
('241011125','Syahrul Ramadhan','IK24-A',1),
('241011127','Imelda','IK24-B',1),
('241011097','Riagni','IK24-C',1);

INSERT INTO `mahasiswa_akun` (`mahasiswa_id`, `password_hash`)
SELECT m.`id`, CASE m.`nim`
  WHEN '241011125' THEN '$2y$10$B1JBPzo4108uWup2/ilT/.ehm4TUSLAIPk7FKQpi0wMJjzSwbcI3e'
  WHEN '241011127' THEN '$2y$10$7Vx6uzc36mIc5LQIYNtW2.SGqMYUQJyGR21UWduCWXUHYRpL3b.y.'
  ELSE '$2y$10$Hfvj7UfzOiNLjTxGjTD9LufZqoUwCe7pendmrD42T7rZmZwPTRtne' END
FROM `mahasiswa` m
WHERE m.`nim` IN ('241011125','241011127','241011097')
  AND NOT EXISTS (SELECT 1 FROM `mahasiswa_akun` a WHERE a.`mahasiswa_id` = m.`id`);
