# Presensi ITH – Panel Admin (v2)

Panel web (PHP + MySQL, XAMPP) untuk mengelola absensi, sekaligus server untuk aplikasi Android mahasiswa (`api/mhs/*`).
Pengenalan wajah dikerjakan oleh **layanan AI** terpisah (`../layanan_ai`). Panel ini menyimpan status pendaftaran wajah dan skor kemiripan, tidak ada kiosk/kamera di panel.

## Pasang (XAMPP)
1. Salin folder ini ke `C:\xampp\htdocs\presensi_admin`, jalankan Apache + MySQL.
2. phpMyAdmin → tab **Import** → pilih `database/database.sql`. (Database lama otomatis diperbarui saat panel pertama dibuka, data tidak dihapus.)
3. Buka `http://localhost/presensi_admin/` dan login:
   - Super Admin: `superadmin` / `SuperAdmin@123`
   - Admin: `admin` / `Admin@12345`  → **ganti segera** lewat "Profil & password".
4. Ekspor Excel (.xlsx) tidak memerlukan ekstensi PHP tambahan.

## Fitur admin
| Menu | Fungsi |
|---|---|
| Jurusan, Prodi, Kelas, Mata kuliah | Tambah / ubah / hapus. Jurusan menaungi prodi (prodi dipilihkan jurusannya). Mengganti nama kelas ikut memperbarui mahasiswa, sesi, dan mata kuliah. |
| Mahasiswa | Tambah / ubah / hapus, aktif-nonaktif, reset password ke NIM, **reset wajah** (agar mahasiswa mendaftar ulang). Kolom *Wajah* menunjukkan status pendaftaran. Password awal akun aplikasi = NIM. |
| Pendaftaran (`pendaftaran/`) | Antrean pendaftaran dari aplikasi. **Admin dan Super Admin** menyetujui (boleh mengganti kelas) atau menolak (alasan wajib); mahasiswa menerima surat di email yang ia daftarkan. Tombol *Kirim ulang email* bila gagal; Super Admin dapat menghapus riwayat. |
| Wilayah absen | Titik GPS + radius (meter), tombol "Pakai lokasi saya" dan pratinjau peta. Dipilih per sesi (juga di sesi massal): mahasiswa **hanya bisa absen bila berada di dalam radius**, diperiksa server; lokasi wajib dan lokasi palsu ditolak. Sesi tanpa wilayah memakai area bawaan di Konfigurasi. Wilayah yang masih dipakai sesi tidak bisa dihapus. |
| Sesi pertemuan | Buat satu sesi atau banyak pertemuan sekaligus (mis. 16 minggu), ubah, hapus, **hapus semua riwayat sesi** (ketik `HAPUS`). Toleransi terlambat per sesi. |
| Data absensi | Waktu absen, pertemuan ke-, lokasi (alamat + tautan peta), status Hadir / **Terlambat** / Alpa / Manual, keterangan menit terlambat. Filter, **ubah, hapus** (satuan / dicentang), absen manual. |
| Rekap absensi | Matriks mahasiswa × pertemuan, jumlah hadir/telat/alpa, persentase, status minimal hadir. |
| Ekspor | **Excel (.xlsx)** untuk Data absensi (hari, tanggal, jam absen, pertemuan, jadwal sesi, batas tepat waktu, status, menit terlambat, lokasi + koordinat + link peta, keterangan) dan Rekap. File Excel berisi sheet data + sheet ringkasan. Tombol Excel juga ada di Mahasiswa, Sesi, dan Mata kuliah. |

Super Admin tambahan: **Backup data** (unduh `.sql`, dapat diimpor lewat phpMyAdmin), Konfigurasi (**pengenalan wajah**: wajib/tidak, alamat layanan AI dan API key (boleh kosong: panel mengambil kunci sendiri lewat `/pair`), dengan status koneksi; zona waktu, toleransi terlambat, minimal hadir, batas unduh rekap, lokasi kampus + radius), Kelola admin, Audit log.

## Aturan absensi
- **Terlambat**: absen setelah `jam mulai + toleransi` (bawaan 15 menit) dan sebelum jam selesai. Keterangan menitnya tampil di panel dan ekspor.
- **Alpa otomatis**: setelah sesi berakhir, mahasiswa peserta yang tidak absen dicatat Alpa (tanpa cron; dijalankan saat panel/aplikasi diakses). Mahasiswa yang dibuat setelah sesi berakhir tidak dialpakan.
- Hadir, Terlambat, dan Manual dihitung sebagai kehadiran untuk minimal pertemuan.
- Waktu selalu dari jam server.

## API aplikasi mahasiswa (`api/mhs/`)
`login`, `daftar`, `kelas`, `data_diri`, `me`, `logout`, `password`, `matakuliah`, `sesi`, `wajah` (daftar wajah), `presensi` (multipart `foto[]`; status `hadir|terlambat|sudah_presensi`, atau ditolak: `wajah_tidak_cocok|spoof_terdeteksi|...`), `riwayat`, `rekap_detail` (HTTP 403 `belum_bisa_unduh` sebelum pertemuan ke-`min_unduh`), `ping`.

## Pengujian
`python3 tests/jalankan.py` (perlu php CLI + pdo_sqlite). Menguji login, seluruh halaman, CRUD, sesi massal, API (hadir/terlambat/alpa), ekspor Excel, backup, dan migrasi database lama (`DB_LAMA_SQL=/path/database_lama.sql`). Produksi tetap MySQL/MariaDB; SQLite hanya untuk pengujian.

## Catatan
- Nama database tetap `presensi_wajah` agar database lama langsung terbaca; boleh diganti di `config/config.php`.
- Bila layanan AI mati dan *Wajib verifikasi wajah* aktif, absen dari aplikasi ditolak (bukan dilewatkan). Matikan opsi itu di Konfigurasi untuk absen tanpa wajah.
- Data absensi dan ekspor Excel memuat kolom kemiripan wajah.


## Aturan tambahan (v5)
- **Kelas** hanya dapat diubah/dihapus oleh admin yang membuatnya dan super admin. Kelas lama tanpa pemilik dapat dikelola semua admin.
- **Timer**: sesi yang sedang berlangsung menampilkan hitung mundur di Dashboard dan Sesi pertemuan (dan di aplikasi mahasiswa).
- **Percepat penutupan**: admin/super admin dapat memilih "Tutup sekarang" atau "Tutup dalam N menit". Mahasiswa yang belum absen langsung dicatat alpa; jadwal semula tetap tersimpan dan ditampilkan.
- **Absensi berurutan**: pertemuan dibuat berurutan per mata kuliah dan kelas (tanpa lompatan nomor, jadwal tidak tumpang tindih). Absensi pertemuan N (oleh mahasiswa maupun input manual admin) baru dapat diisi setelah pertemuan N-1 selesai. Pertemuan di tengah urutan tidak dapat dihapus.

## Pendaftaran mahasiswa + email
- Folder `pendaftaran/`: `index.php` (antrean + filter + pencarian), `detail.php` (periksa data + **foto wajah** dari kamera aplikasi, lalu setujui/tolak), `foto.php` (foto hanya untuk admin yang login; disimpan di `storage/`, dihapus setelah diproses) dan `proses.php` (setujui / tolak / kirim ulang / hapus, hanya POST + CSRF).
  Logika di `includes/pendaftaran_service.php`; validasi di `includes/validator.php`; pengirim email di `includes/mailer.php`.
- **Super Admin > Konfigurasi** mengatur: persetujuan wajib (on/off), domain email yang diizinkan (mis. `ithb.ac.id`), cek DNS domain email,
  server SMTP (host, port, STARTTLS/SSL, user, password, pengirim) dan tombol **Kirim email uji**.
- Gmail: aktifkan verifikasi 2 langkah, buat *App Password*, isi `smtp.gmail.com`, port 587, STARTTLS, username = alamat Gmail.
- Bila SMTP kosong, panel memakai `mail()` PHP (di XAMPP biasanya gagal). Pendaftaran tetap tersimpan walau email gagal; gunakan *Kirim ulang email*.
- Pengujian tanpa SMTP: set variabel lingkungan `PRESENSI_MAIL_DIR=/folder` agar email ditulis sebagai berkas `.eml` (dipakai `tests/jalankan.py`).
- Foto wajah ikut dikirim saat mendaftar (Konfigurasi > *Pendaftar wajib melampirkan foto wajah*). Layanan AI memeriksa foto lebih dulu (`/faces/check`); saat disetujui wajah didaftarkan otomatis. Bila layanan AI mati, pendaftaran tetap menunggu dan tidak ada akun setengah jadi.
- Database lama diperbarui otomatis (skema v8, v7 untuk tabel `pendaftaran_mhs`): tabel `pendaftaran_mhs`, kolom `mahasiswa.email`, dan pengaturan baru.
