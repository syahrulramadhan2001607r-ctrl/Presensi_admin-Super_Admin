#!/usr/bin/env python3
"""
Uji otomatis panel admin + API mahasiswa memakai SQLite (tanpa MySQL).

  python3 tests/jalankan.py

Syarat: php (CLI, ekstensi pdo_sqlite) dan python3. Dua skenario diuji:
  A. database BARU dari database/database.sql
  B. database LAMA (skema versi presensi wajah) yang dimigrasi otomatis
Skema MySQL dikonversi ke SQLite hanya untuk pengujian; produksi tetap MySQL/MariaDB.
"""
import http.cookiejar, http.server, io, json, os, re, shutil, socket, sqlite3, struct, subprocess, sys, tempfile, threading, time, urllib.error, urllib.parse, urllib.request, uuid, zipfile, zlib
from datetime import datetime, timedelta, timezone

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
WIB = timezone(timedelta(hours=7))
GAGAL = []
LULUS = 0


def cek(kondisi, pesan):
    global LULUS
    if kondisi:
        LULUS += 1
    else:
        GAGAL.append(pesan)
        print("  GAGAL:", pesan)


def mysql_ke_sqlite(sql):
    """Konversi DDL/INSERT MySQL sederhana milik proyek ini ke SQLite."""
    sql = re.sub(r"^CREATE DATABASE.*?;\s*$", "", sql, flags=re.S | re.M)
    sql = re.sub(r"^USE .*?;\s*$", "", sql, flags=re.M)
    sql = re.sub(r"--[^\n]*", "", sql).replace("CURDATE()", "date('now')")
    out, indeks = [], []
    for stmt in re.split(r";\s*\n", sql):
        s = stmt.strip()
        if not s:
            continue
        s = re.sub(r"^INSERT IGNORE", "INSERT OR IGNORE", s)
        m = re.match(r"CREATE TABLE IF NOT EXISTS `(\w+)` \((.*)\)\s*ENGINE=.*$", s, flags=re.S)
        if m:
            tabel, isi = m.group(1), m.group(2)
            baris = []
            for ln in [x.strip().rstrip(",") for x in isi.split("\n") if x.strip()]:
                if ln.startswith("CONSTRAINT"):
                    continue
                mk = re.match(r"(UNIQUE )?KEY `(\w+)` \((.*)\)", ln)
                if mk:
                    indeks.append("CREATE %sINDEX IF NOT EXISTS `%s_%s` ON `%s` (%s)" % ("UNIQUE " if mk.group(1) else "", tabel, mk.group(2), tabel, mk.group(3)))
                    continue
                if re.match(r"PRIMARY KEY \(`id`\)", ln):
                    continue
                ln = re.sub(r"`id` (?:BIGINT|INT)(?: UNSIGNED)? NOT NULL AUTO_INCREMENT", "`id` INTEGER PRIMARY KEY AUTOINCREMENT", ln)
                ln = re.sub(r"ENUM\([^)]*\)", "TEXT", ln)
                ln = ln.replace(" UNSIGNED", "").replace(" ON UPDATE CURRENT_TIMESTAMP", "")
                baris.append(ln)
            out.append("CREATE TABLE IF NOT EXISTS `%s` (%s)" % (tabel, ",\n".join(baris)))
        else:
            out.append(s)
    return ";\n".join(out + indeks) + ";\n"


class Klien:
    def __init__(self, base):
        self.base = base
        self.jar = http.cookiejar.CookieJar()
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))

    def req(self, path, data=None, headers=None, multipart=False):
        url = self.base + path
        h = dict(headers or {})
        body = None
        if data is not None:
            if multipart:
                b = "----t" + uuid.uuid4().hex
                parts = []
                for k, v in data.items():
                    if isinstance(v, list):  # daftar berkas: [(nama, bytes, mime), ...]
                        for nama, isi, mime in v:
                            parts.append(("--%s\r\nContent-Disposition: form-data; name=\"%s\"; filename=\"%s\"\r\nContent-Type: %s\r\n\r\n" % (b, k, nama, mime)).encode() + isi + b"\r\n")
                        continue
                    parts.append(("--%s\r\nContent-Disposition: form-data; name=\"%s\"\r\n\r\n%s\r\n" % (b, k, v)).encode())
                parts.append(("--%s--\r\n" % b).encode())
                body = b"".join(parts)
                h["Content-Type"] = "multipart/form-data; boundary=" + b
            else:
                body = urllib.parse.urlencode(data).encode()
        try:
            r = self.op.open(urllib.request.Request(url, data=body, headers=h), timeout=30)
            return r.status, r.read(), r.headers
        except urllib.error.HTTPError as e:
            return e.code, e.read(), e.headers

    def html(self, path, data=None):
        s, b, h = self.req(path, data)
        return s, b.decode("utf-8", "replace")

    def csrf(self, path):
        _, t = self.html(path)
        m = re.search(r'name="csrf" value="([0-9a-f]+)"', t)
        return m.group(1) if m else ""

    def post(self, path, data, csrf_dari=None):
        data = dict(data)
        data["csrf"] = self.csrf(csrf_dari or path)
        return self.html(path, data)

    def login(self, user, pw, role):
        tok = self.csrf("/login.php")
        s, t = self.html("/login.php", {"csrf": tok, "username": user, "password": pw, "role": role})
        return "Masuk ke panel" not in t

    def api(self, path, data=None, token=None):
        h = {"Authorization": "Bearer " + token} if token else {}
        if data is not None and token is None:
            h["Content-Type"] = "application/json"
            s, b, _ = self.req(path, headers=h) if False else self._json(path, data, h)
            return s, b
        if data is not None:
            return self._mp(path, data, h)
        s, b, _ = self.req(path, headers=h)
        return s, json.loads(b or b"{}")

    def _json(self, path, data, h):
        req = urllib.request.Request(self.base + path, data=json.dumps(data).encode(), headers=h)
        try:
            r = urllib.request.urlopen(req, timeout=30)
            return r.status, json.loads(r.read()), None
        except urllib.error.HTTPError as e:
            return e.code, json.loads(e.read() or b"{}"), None

    def _mp(self, path, data, h):
        s, b, _ = self.req(path, data=data, headers=h, multipart=True)
        return s, json.loads(b or b"{}")


def bersih(t):
    return not re.search(r"(Fatal error|Warning:|Notice:|Deprecated:|Parse error|Stack trace)", t)


def jalankan_server(dbfile):
    port = 18000 + (os.getpid() % 1000)
    env = dict(os.environ, PRESENSI_DSN="sqlite:" + dbfile, PRESENSI_MAIL_DIR=os.environ.get("PRESENSI_MAIL_DIR", ""))
    p = subprocess.Popen(["php", "-S", "127.0.0.1:%d" % port, "-t", ROOT], env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(50):
        try:
            urllib.request.urlopen("http://127.0.0.1:%d/login.php" % port, timeout=1)
            break
        except Exception:
            time.sleep(0.1)
    return p, "http://127.0.0.1:%d" % port


def siapkan_baru(dbfile):
    con = sqlite3.connect(dbfile)
    con.executescript(mysql_ke_sqlite(open(os.path.join(ROOT, "database", "database.sql"), encoding="utf-8").read()))
    con.commit()
    con.close()


def siapkan_lama(dbfile):
    """Skema versi presensi wajah + beberapa data, harus dimigrasi otomatis."""
    lama = os.environ.get("DB_LAMA_SQL")
    if not lama or not os.path.exists(lama):
        return False
    con = sqlite3.connect(dbfile)
    sql = open(lama, encoding="utf-8").read()
    sql = re.sub(r"SET FOREIGN_KEY_CHECKS\s*=\s*\d;", "", sql)
    sql = re.sub(r"DROP TABLE IF EXISTS[^;]*;", "", sql)
    sql = sql.replace("CREATE TABLE `", "CREATE TABLE IF NOT EXISTS `")
    con.executescript(mysql_ke_sqlite(sql))
    con.execute("INSERT INTO presensi (mahasiswa_id, tanggal, sesi, waktu, status, transaction_id) VALUES (1,'2026-01-05','Sesi 1','2026-01-05 08:03:00','hadir','legacy-0001')")
    con.commit()
    con.close()
    return True


def uji_panel(c, jam):
    print("== Panel admin")
    cek(c.login("admin", "Admin@12345", "admin"), "login admin")
    for hal in ["dashboard", "jurusan", "wilayah", "prodi", "kelas", "matakuliah", "mahasiswa", "mahasiswa_form", "sesi", "sesi_form", "sesi_massal", "absensi", "absensi_form", "rekap", "profil"]:
        s, t = c.html("/admin/%s.php" % hal)
        cek(s == 200 and bersih(t), "halaman admin/%s.php (HTTP %s)" % (hal, s))
    s, t = c.html("/superadmin/dashboard.php")
    cek(s == 403, "admin biasa tidak boleh buka superadmin")

    # Prodi: tambah, ubah, hapus
    c.post("/admin/prodi.php", {"aksi": "simpan", "id": 0, "kode": "TI", "nama": "Teknik Informatika"})
    _, t = c.html("/admin/prodi.php")
    cek("Teknik Informatika" in t, "tambah prodi")
    pid = re.search(r"\?ubah=(\d+)\">Ubah</a>\s*<form[^>]*>.*?<input type=\"hidden\" name=\"id\" value=\"\d+\">\s*<button[^>]*>Hapus</button>", t, flags=re.S)
    m = re.findall(r"<td><b>TI</b></td>.*?\?ubah=(\d+)", t, flags=re.S)
    pid = m[0] if m else "0"
    c.post("/admin/prodi.php", {"aksi": "simpan", "id": pid, "kode": "TI", "nama": "Teknik Informatika Baru"})
    _, t = c.html("/admin/prodi.php")
    cek("Teknik Informatika Baru" in t, "ubah prodi")
    c.post("/admin/prodi.php", {"aksi": "hapus", "id": pid})
    _, t = c.html("/admin/prodi.php")
    cek("Teknik Informatika Baru" not in t, "hapus prodi")

    # Kelas: rename harus ikut ke mahasiswa
    _, t = c.html("/admin/kelas.php")
    m = re.search(r"<td><b>IK24-A</b></td>.*?\?ubah=(\d+)", t, flags=re.S)
    kid = m.group(1) if m else "0"
    c.post("/admin/kelas.php", {"aksi": "simpan", "id": kid, "nama": "IK24-AA", "prodi_id": "1"})
    _, t = c.html("/admin/mahasiswa.php?kelas=IK24-AA")
    cek("Syahrul" in t, "rename kelas ikut ke mahasiswa")
    c.post("/admin/kelas.php", {"aksi": "simpan", "id": kid, "nama": "IK24-A", "prodi_id": "1"})
    c.post("/admin/kelas.php", {"aksi": "hapus", "id": kid})
    _, t = c.html("/admin/kelas.php")
    cek("IK24-A</b>" in t, "kelas yang masih dipakai tidak boleh dihapus")
    c.post("/admin/kelas.php", {"aksi": "simpan", "id": 0, "nama": "KOSONG-1", "prodi_id": ""})
    _, t = c.html("/admin/kelas.php")
    m = re.search(r"<td><b>KOSONG-1</b></td>.*?\?ubah=(\d+)", t, flags=re.S)
    c.post("/admin/kelas.php", {"aksi": "hapus", "id": m.group(1)})
    _, t = c.html("/admin/kelas.php")
    cek("KOSONG-1" not in t, "hapus kelas kosong")

    # Mata kuliah
    c.post("/admin/matakuliah.php", {"aksi": "simpan", "id": 0, "kode": "ZZ100", "nama": "Uji Coba", "dosen": "Dr. X", "sks": 2, "prodi_id": "", "minimal_hadir": 16, "kelas[]": "IK24-A"})
    _, t = c.html("/admin/matakuliah.php")
    cek("Uji Coba" in t, "tambah mata kuliah")
    # kode yang sama untuk kelas berbeda diperbolehkan; kelas yang sama ditolak
    c.post("/admin/matakuliah.php", {"aksi": "simpan", "id": 0, "kode": "ZZ100", "nama": "Uji Coba", "dosen": "Dr. Y", "sks": 2, "prodi_id": "", "minimal_hadir": 16, "kelas[]": "IK24-B"})
    c.post("/admin/matakuliah.php", {"aksi": "simpan", "id": 0, "kode": "ZZ100", "nama": "Uji Coba", "dosen": "Dr. Z", "sks": 2, "prodi_id": "", "minimal_hadir": 16, "kelas[]": "IK24-A"})
    n = sqlite3.connect(os.environ["DBFILE"]).execute("SELECT COUNT(*) FROM matakuliah WHERE kode='ZZ100'").fetchone()[0]
    cek(n == 2, "kode sama boleh untuk kelas berbeda, ditolak untuk kelas sama (dapat %s)" % n)

    # Sesi massal: 16 pertemuan, ulang = dilewati
    c.post("/admin/sesi_massal.php", {"matakuliah_id": 1, "kelas": "IK24-A", "jumlah": 16, "dari_pertemuan": 1, "jarak_hari": 7,
                                       "mulai_tanggal": "2027-02-01", "jam_mulai": "08:00", "jam_selesai": "10:00", "toleransi_menit": ""})
    con = sqlite3.connect(os.environ["DBFILE"])
    n = con.execute("SELECT COUNT(*) FROM sesi_presensi WHERE matakuliah_id=1 AND kelas='IK24-A' AND tanggal>='2027-02-01'").fetchone()[0]
    cek(n == 16, "sesi massal membuat 16 pertemuan (dapat %s)" % n)
    c.post("/admin/sesi_massal.php", {"matakuliah_id": 1, "kelas": "IK24-A", "jumlah": 16, "dari_pertemuan": 1, "jarak_hari": 7,
                                       "mulai_tanggal": "2027-02-01", "jam_mulai": "08:00", "jam_selesai": "10:00", "toleransi_menit": ""})
    n2 = con.execute("SELECT COUNT(*) FROM sesi_presensi WHERE matakuliah_id=1 AND kelas='IK24-A' AND tanggal>='2027-02-01'").fetchone()[0]
    cek(n2 == 16, "sesi massal tidak menggandakan")
    # hapus semua riwayat tanpa konfirmasi = ditolak
    c.post("/admin/sesi.php", {"aksi": "hapus_semua", "matakuliah_id": 0, "konfirmasi": "hapus"})
    cek(con.execute("SELECT COUNT(*) FROM sesi_presensi").fetchone()[0] > 0, "hapus semua ditolak tanpa kata HAPUS")
    con.close()

    # Sesi ubah (edit) + sesi dengan waktu sekarang
    now = datetime.now(WIB)
    hari = now.strftime("%Y-%m-%d")
    ak = min(now + timedelta(minutes=60), now.replace(hour=23, minute=59))
    def sesi(mk, kelas, pert, mulai, selesai, tol=""):
        c.post("/admin/sesi_form.php", {"id": 0, "matakuliah_id": mk, "pertemuan_ke": pert, "kelas": kelas, "tanggal": hari,
                                        "jam_mulai": mulai.strftime("%H:%M"), "jam_selesai": selesai.strftime("%H:%M"), "toleransi_menit": tol, "nama": "", "status_aktif": 1})
    sesi(2, "IK24-A", 1, now - timedelta(minutes=5), ak)      # tepat waktu (hadir)
    sesi(3, "IK24-A", 1, now - timedelta(minutes=40), ak, 15)  # terlambat
    return hari


def uji_api(c, hari):
    print("== API mahasiswa")
    s, r = c.api("/api/mhs/login.php", {"nim": "241011125", "password": "241011125"})
    cek(s == 200 and r.get("status") == "ok", "login mahasiswa (NIM=password awal) -> %s" % r)
    tok = r.get("token", "")
    s, r = c.api("/api/mhs/login.php", {"nim": "241011125", "password": "salah"})
    cek(s == 401, "password salah ditolak")
    s, r = c.api("/api/mhs/kelas.php")
    cek(s == 200 and "IK24-A" in json.dumps(r), "daftar kelas publik")
    s, r = c.api("/api/mhs/matakuliah.php", token=tok)
    cek(s == 200 and len(r.get("matakuliah", [])) >= 3, "daftar mata kuliah")
    hasil = {}
    for mk in (2, 3):
        s, r = c.api("/api/mhs/sesi.php?matakuliah_id=%d" % mk, token=tok)
        sesi = [x for x in r.get("sesi", []) if str(x.get("tanggal", ""))[:10] == hari]
        cek(len(sesi) >= 1, "sesi hari ini tersedia untuk matkul %d" % mk)
        if not sesi:
            continue
        sid = sesi[0]["id"]
        s, r = c.api("/api/mhs/presensi.php", {"sesi_id": sid, "lat": "-6.2", "lng": "106.8", "akurasi": "12", "alamat": "Kampus ITH", "lokasi_palsu": "0"}, token=tok)
        hasil[mk] = r.get("status")
        if mk == 2:
            cek(r.get("status") == "hadir", "absen tepat waktu = hadir (%s)" % r)
        else:
            cek(r.get("status") == "terlambat" and r.get("terlambat_menit", 0) >= 40, "absen lewat toleransi = terlambat (%s)" % r)
        s, r2 = c.api("/api/mhs/presensi.php", {"sesi_id": sid, "lat": "-6.2", "lng": "106.8"}, token=tok)
        cek(r2.get("status") == "sudah_presensi", "absen ganda tidak menggandakan")
    s, r = c.api("/api/mhs/presensi.php", {"sesi_id": 1, "lat": "-6.2", "lng": "106.8", "lokasi_palsu": "1"}, token=tok)
    cek(r.get("status") in ("lokasi_palsu", "sesi_belum_mulai", "sesi_tidak_ditemukan"), "lokasi palsu / sesi lain ditolak (%s)" % r.get("status"))
    s, r = c.api("/api/mhs/riwayat.php", token=tok)
    cek(s == 200 and "terlambat" in json.dumps(r), "riwayat memuat status terlambat")
    s, r = c.api("/api/mhs/rekap_detail.php?matakuliah_id=2", token=tok)
    cek(s == 403, "rekap_detail ditolak sebelum pertemuan ke-14 (%s)" % s)
    # daftar akun baru
    s, r = c.api("/api/mhs/daftar.php", {"nim": "249999001", "nama": "Uji Daftar", "kelas": "IK24-B", "password": "Rahasia123", "email": "u%s@contoh.ac.id" % uuid.uuid4().hex[:8]})
    cek(s in (200, 201) and r.get("status") in ("ok", "terdaftar"), "daftar akun baru (%s)" % r)
    s, r = c.api("/api/mhs/login.php", {"nim": "249999001", "password": "Rahasia123", "email": "u%s@contoh.ac.id" % uuid.uuid4().hex[:8]})
    cek(r.get("status") == "ok", "login akun baru")


# ---------------------------------------------------------------- layanan AI tiruan
def png(marker=b""):
    """PNG 1x1 valid; penanda (WAJAH:A / SPOOF / KOSONG) disisipkan di chunk tEXt agar AI tiruan bisa 'mengenali'."""
    def chunk(t, d):
        return struct.pack(">I", len(d)) + t + d + struct.pack(">I", zlib.crc32(t + d) & 0xffffffff)
    return (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", 1, 1, 8, 2, 0, 0, 0))
            + chunk(b"tEXt", b"m\x00" + marker) + chunk(b"IDAT", zlib.compress(b"\x00\xff\xff\xff")) + chunk(b"IEND", b""))


def fotos(marker, n=4, kunci="foto[]"):
    return {kunci: [("f%d.png" % i, png(marker), "image/png") for i in range(n)]}


class AiTiruan:
    """Meniru API layanan_ai: /health, /faces/register, /verify, DELETE /faces/{nim}. Keputusan dari penanda di gambar."""
    KUNCI = "kunci-uji"

    def __init__(self):
        self.pengguna = {}
        self.log = []
        self.pair_aktif = False   # meniru layanan tanpa API_KEY (mode otomatis)
        self.pair_header = []     # header yang dikirim panel ke /pair
        ai = self

        class H(http.server.BaseHTTPRequestHandler):
            def log_message(self, *a):
                pass

            def _kirim(self, kode, data):
                b = json.dumps(data).encode()
                self.send_response(kode)
                self.send_header("Content-Type", "application/json")
                self.send_header("Content-Length", str(len(b)))
                self.end_headers()
                self.wfile.write(b)

            def _body(self):
                n = int(self.headers.get("Content-Length") or 0)
                return self.rfile.read(n) if n else b""

            def _auth(self):
                if self.headers.get("X-API-Key") != ai.KUNCI:
                    self._kirim(401, {"detail": "API key salah"})
                    return False
                return True

            def do_GET(self):
                if self.path == "/health":
                    return self._kirim(200, {"status": "ok", "pengguna_terdaftar": len(ai.pengguna),
                                             "kunci_valid": self.headers.get("X-API-Key") == ai.KUNCI, "pair_tersedia": ai.pair_aktif})
                if self.path == "/pair":
                    ai.pair_header.append({k.lower(): v for k, v in self.headers.items()})
                    if not ai.pair_aktif:
                        return self._kirim(404, {"detail": "Not Found"})
                    return self._kirim(200, {"api_key": ai.KUNCI})
                self._kirim(404, {})

            def do_DELETE(self):
                if not self._auth():
                    return
                nim = urllib.parse.unquote(self.path.rsplit("/", 1)[-1])
                ada = ai.pengguna.pop(nim, None) is not None
                ai.log.append(("hapus", nim))
                self._kirim(200, {"nim": nim, "dihapus": ada})

            def do_POST(self):
                if not self._auth():
                    return
                b = self._body()
                m = re.search(rb'name="nim"\r\n\r\n(.*?)\r\n', b)
                nim = m.group(1).decode() if m else ""
                n = b.count(b'name="files"')
                penanda = re.findall(rb"m\x00(WAJAH:\w+|SPOOF|KOSONG)", b)
                ai.log.append((self.path, nim, n))
                if self.path == "/faces/check":
                    if penanda and all(p == b"KOSONG" for p in penanda):
                        return self._kirim(200, {"status": "tidak_ada_wajah", "foto_valid": 0})
                    if b"SPOOF" in b:
                        return self._kirim(200, {"status": "spoof", "foto_valid": 0})
                    wajah = [p for p in penanda if p.startswith(b"WAJAH")]
                    if len(wajah) < 3:
                        return self._kirim(200, {"status": "foto_kurang", "foto_valid": len(wajah)})
                    return self._kirim(200, {"status": "layak", "foto_valid": len(wajah)})
                if self.path == "/faces/register":
                    if penanda and all(p == b"KOSONG" for p in penanda):
                        return self._kirim(200, {"status": "tidak_ada_wajah", "foto_valid": 0})
                    if b"SPOOF" in b:
                        return self._kirim(200, {"status": "spoof", "foto_valid": 0})
                    wajah = [p for p in penanda if p.startswith(b"WAJAH")]
                    if len(wajah) < 3:
                        return self._kirim(200, {"status": "foto_kurang", "foto_valid": len(wajah)})
                    ai.pengguna[nim] = wajah[0].decode()
                    return self._kirim(200, {"status": "terdaftar", "nim": nim, "foto_valid": len(wajah)})
                if self.path == "/verify":
                    if nim not in ai.pengguna:
                        return self._kirim(200, {"status": "belum_terdaftar"})
                    if penanda and all(p == b"KOSONG" for p in penanda):
                        return self._kirim(200, {"status": "tidak_ada_wajah"})
                    if b"SPOOF" in b:
                        return self._kirim(200, {"status": "spoof", "live": False})
                    cocok = any(p.decode() == ai.pengguna[nim] for p in penanda)
                    return self._kirim(200, {"status": "cocok" if cocok else "tidak_cocok", "live": True, "skor": 0.93 if cocok else 0.31})
                self._kirim(404, {})

        sock = socket.socket()
        sock.bind(("127.0.0.1", 0))
        self.port = sock.getsockname()[1]
        sock.close()
        self.srv = http.server.ThreadingHTTPServer(("127.0.0.1", self.port), H)
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()
        self.url = "http://127.0.0.1:%d" % self.port

    def stop(self):
        self.srv.shutdown()
        self.srv.server_close()


def set_cfg(dbfile, **kv):
    con = sqlite3.connect(dbfile)
    for k, v in kv.items():
        con.execute("INSERT OR REPLACE INTO konfigurasi (kunci, nilai) VALUES (?,?)", (k, v))
    con.commit()
    con.close()


def uji_wajah(c, dbfile, hari):
    print("== Pengenalan wajah (layanan AI tiruan)")
    ai = AiTiruan()
    try:
        _uji_wajah(c, ai, dbfile, hari)
    finally:
        ai.stop()


def _uji_wajah(c, ai, dbfile, hari):
    set_cfg(dbfile, wajah_wajib="1", daftar_foto_wajib="0", ai_url=ai.url, ai_api_key=AiTiruan.KUNCI)   # akun dibuat tanpa foto, wajah didaftarkan lewat wajah.php
    api = Klien(c.base)
    nim = "249999777"
    s, r = api.api("/api/mhs/daftar.php", {"nim": nim, "nama": "Uji Wajah", "kelas": "IK24-A", "password": "Rahasia123", "email": "u%s@contoh.ac.id" % uuid.uuid4().hex[:8]})
    s, r = api.api("/api/mhs/login.php", {"nim": nim, "password": "Rahasia123", "email": "u%s@contoh.ac.id" % uuid.uuid4().hex[:8]})
    tok = r.get("token", "")
    cek(bool(tok), "login mahasiswa uji wajah")
    s, me = api.api("/api/mhs/me.php", token=tok)
    cek(me.get("mahasiswa", me).get("wajah_terdaftar") is False and me.get("mahasiswa", me).get("wajah_wajib") is True, "profil: wajah belum terdaftar, wajib aktif (%s)" % me)
    s, r = api.api("/api/mhs/wajah.php", token=tok)
    cek(s == 200 and r.get("terdaftar") is False and r.get("wajah_wajib") is True, "GET wajah.php belum terdaftar")

    con = sqlite3.connect(dbfile)
    sid = {}
    for mk in (2, 3):
        _, rs = api.api("/api/mhs/sesi.php?matakuliah_id=%d" % mk, token=tok)
        ss = [x for x in rs.get("sesi", []) if str(x.get("tanggal", ""))[:10] == hari]
        cek(len(ss) >= 1, "sesi hari ini untuk matkul %d" % mk)
        if ss:
            sid[mk] = ss[0]["id"]
    lok = {"lat": "-6.2", "lng": "106.8", "akurasi": "10", "alamat": "Kampus ITH", "lokasi_palsu": "0"}

    def absen(mk, foto=None, **ekstra):
        d = dict(lok, sesi_id=sid[mk], **ekstra)
        if foto:
            d.update(foto)
        return api.api("/api/mhs/presensi.php", d, token=tok)

    s, r = absen(2)
    cek(s == 409 and r.get("status") == "wajah_belum_terdaftar", "absen sebelum daftar wajah ditolak (%s)" % r)

    # --- pendaftaran wajah ---
    s, r = api.api("/api/mhs/wajah.php", fotos(b"WAJAH:A", 2), token=tok)
    cek(s == 422 and r.get("status") == "foto_kurang", "daftar wajah 2 foto ditolak (%s)" % r)
    s, r = api.api("/api/mhs/wajah.php", {"x": "1"}, token=tok)
    cek(s == 422 and r.get("status") == "foto_kurang", "daftar wajah tanpa foto ditolak (%s)" % r)
    s, r = api.api("/api/mhs/wajah.php", {"foto[]": [("a.txt", b"bukan gambar", "text/plain")] * 3}, token=tok)
    cek(s == 422 and r.get("status") == "foto_tidak_valid", "berkas bukan gambar ditolak (%s)" % r)
    s, r = api.api("/api/mhs/wajah.php", fotos(b"SPOOF", 4), token=tok)
    cek(s == 422 and r.get("status") == "spoof_terdeteksi", "daftar dengan foto layar ditolak (%s)" % r)
    s, r = api.api("/api/mhs/wajah.php", fotos(b"KOSONG", 4), token=tok)
    cek(s == 422 and r.get("status") == "tidak_ada_wajah", "daftar tanpa wajah ditolak (%s)" % r)
    cek(con.execute("SELECT COUNT(*) FROM mahasiswa_wajah").fetchone()[0] == 0, "penolakan tidak menyimpan status wajah")
    s, r = api.api("/api/mhs/wajah.php", fotos(b"WAJAH:A", 4), token=tok)
    cek(s == 200 and r.get("status") == "terdaftar" and r.get("jumlah_foto") == 4, "daftar wajah berhasil (%s)" % r)
    cek(ai.pengguna.get(nim) == "WAJAH:A", "wajah tersimpan di layanan AI atas NIM")
    s, r = api.api("/api/mhs/wajah.php", fotos(b"WAJAH:B", 4), token=tok)
    cek(s == 409 and r.get("status") == "sudah_terdaftar", "daftar ulang dari aplikasi ditolak (%s)" % r)
    cek(ai.pengguna.get(nim) == "WAJAH:A", "wajah lama tidak tertimpa")
    s, me = api.api("/api/mhs/me.php", token=tok)
    cek(me.get("mahasiswa", me).get("wajah_terdaftar") is True and me.get("mahasiswa", me).get("jumlah_foto") == 4, "profil: wajah terdaftar")

    # --- presensi dengan verifikasi ---
    s, r = absen(2)
    cek(s == 422 and r.get("status") == "foto_wajah_tidak_ada", "absen tanpa foto ditolak (%s)" % r)
    s, r = absen(2, fotos(b"WAJAH:B", 2))
    cek(s == 403 and r.get("status") == "wajah_tidak_cocok", "wajah orang lain ditolak (%s)" % r)
    s, r = absen(2, fotos(b"SPOOF", 2))
    cek(s == 403 and r.get("status") == "spoof_terdeteksi", "foto layar ditolak (%s)" % r)
    s, r = absen(2, fotos(b"KOSONG", 2))
    cek(s == 422 and r.get("status") == "tidak_ada_wajah", "tanpa wajah ditolak (%s)" % r)
    cek(con.execute("SELECT COUNT(*) FROM presensi WHERE mahasiswa_id=(SELECT id FROM mahasiswa WHERE nim=?)", (nim,)).fetchone()[0] == 0, "penolakan wajah tidak mencatat absensi")
    s, r = absen(2, fotos(b"WAJAH:A", 2))
    cek(s == 200 and r.get("status") == "hadir" and abs((r.get("confidence") or 0) - 0.93) < 1e-6, "wajah cocok -> hadir + skor (%s)" % r)
    cek(con.execute("SELECT confidence FROM presensi WHERE mahasiswa_id=(SELECT id FROM mahasiswa WHERE nim=?)", (nim,)).fetchone()[0] == 0.93, "skor wajah tersimpan di database")
    s, r = absen(2)
    cek(r.get("status") == "sudah_presensi", "kirim ulang tanpa foto = sudah_presensi, tidak perlu wajah lagi")
    cek(len([l for l in ai.log if l[0] == "/verify"]) == 4, "verifikasi dipanggil hanya saat perlu (%s)" % len([l for l in ai.log if l[0] == "/verify"]))

    # --- layanan AI bermasalah: absen ditolak, bukan lolos ---
    set_cfg(dbfile, ai_api_key="salah")
    s, r = absen(3, fotos(b"WAJAH:A", 2))
    cek(s == 503 and r.get("status") == "layanan_pengenalan_tidak_tersedia", "API key AI salah -> 503 (%s)" % r)
    set_cfg(dbfile, ai_api_key=AiTiruan.KUNCI, ai_url="http://127.0.0.1:1")
    s, r = absen(3, fotos(b"WAJAH:A", 2))
    cek(s == 503 and r.get("status") == "layanan_pengenalan_tidak_tersedia", "layanan AI mati -> 503 (%s)" % r)
    s, r = api.api("/api/mhs/wajah.php", fotos(b"WAJAH:A", 4), token=tok)
    cek(s == 409, "daftar saat AI mati tidak mengubah apa pun")
    set_cfg(dbfile, ai_url=ai.url)

    # --- data wajah hilang di layanan AI: aplikasi diminta daftar ulang ---
    ai.pengguna.clear()
    s, r = absen(3, fotos(b"WAJAH:A", 2))
    cek(s == 409 and r.get("status") == "wajah_belum_terdaftar", "data wajah hilang di AI -> daftar ulang (%s)" % r)
    s, r = api.api("/api/mhs/wajah.php", token=tok)
    cek(r.get("terdaftar") is False, "status wajah di panel ikut dibersihkan")
    s, r = api.api("/api/mhs/wajah.php", fotos(b"WAJAH:A", 5), token=tok)
    cek(s == 200 and r.get("jumlah_foto") == 5, "daftar ulang berhasil")
    s, r = absen(3, fotos(b"WAJAH:A", 1))
    cek(s == 200 and r.get("status") == "terlambat" and r.get("confidence"), "absen terlambat tetap mencatat skor wajah (%s)" % r)

    # --- panel admin ---
    _, t = c.html("/admin/mahasiswa.php?cari=" + nim)
    cek("Reset wajah" in t and "Terdaftar" in t and bersih(t), "daftar mahasiswa menampilkan status wajah")
    _, t = c.html("/admin/absensi.php")
    cek("wajah 93%" in t and bersih(t), "data absensi menampilkan kemiripan wajah")
    s, b, _ = c.req("/admin/ekspor.php?jenis=absensi&format=xlsx")
    z = zipfile.ZipFile(io.BytesIO(b))
    xml = z.read("xl/worksheets/sheet1.xml").decode("utf8") + z.read("xl/sharedStrings.xml").decode("utf8") if "xl/sharedStrings.xml" in z.namelist() else z.read("xl/worksheets/sheet1.xml").decode("utf8")
    cek(s == 200 and "Kemiripan wajah" in xml and "93" in xml, "ekspor Excel memuat kolom kemiripan wajah")
    sa = Klien(c.base)
    cek(sa.login("superadmin", "SuperAdmin@123", "superadmin"), "login superadmin")
    _, t = sa.html("/superadmin/konfigurasi.php")
    cek("Layanan AI aktif" in t and "wajah_wajib" in t and bersih(t), "konfigurasi menampilkan status layanan AI")
    _, t = sa.html("/superadmin/dashboard.php")
    cek("Aktif" in t and "Wajah terdaftar" in t and bersih(t), "dashboard super admin menampilkan status AI")
    sa.post("/superadmin/konfigurasi.php", {"zona_waktu": "Asia/Jakarta", "toleransi_terlambat": "15", "minimal_hadir": "16", "min_unduh": "14",
            "daftar_terbuka": "1", "lokasi_wajib": "1", "wajah_wajib": "1", "ai_url": "bukan-url", "ai_api_key": "k", "kampus_lat": "", "kampus_lng": "", "kampus_radius_m": "300"})
    cek(con.execute("SELECT nilai FROM konfigurasi WHERE kunci='ai_url'").fetchone()[0] == ai.url, "alamat AI tidak valid ditolak")

    mid = con.execute("SELECT id FROM mahasiswa WHERE nim=?", (nim,)).fetchone()[0]
    c.post("/admin/mahasiswa.php", {"aksi": "reset_wajah", "id": mid})
    cek(nim not in ai.pengguna and con.execute("SELECT COUNT(*) FROM mahasiswa_wajah WHERE mahasiswa_id=?", (mid,)).fetchone()[0] == 0, "admin reset wajah: terhapus di panel dan di layanan AI")
    s, r = api.api("/api/mhs/wajah.php", fotos(b"WAJAH:C", 3), token=tok)
    cek(s == 200 and ai.pengguna.get(nim) == "WAJAH:C", "setelah reset, mahasiswa bisa mendaftar wajah baru")
    # ganti NIM -> wajah direset (data di AI dikunci per NIM)
    c.post("/admin/mahasiswa_form.php?id=%d" % mid, {"id": mid, "nim": "249999778", "nama": "Uji Wajah", "kelas": "IK24-A", "status_aktif": 1, "password_akun": ""})
    cek(con.execute("SELECT COUNT(*) FROM mahasiswa_wajah WHERE mahasiswa_id=?", (mid,)).fetchone()[0] == 0 and nim not in ai.pengguna, "ganti NIM mereset wajah")
    c.post("/admin/mahasiswa.php", {"aksi": "hapus", "id": mid})
    cek(("hapus", "249999778") in ai.log, "hapus mahasiswa juga menghapus data wajah di AI")

    # --- verifikasi dimatikan: absen tanpa foto & tanpa AI ---
    set_cfg(dbfile, wajah_wajib="0", ai_url="http://127.0.0.1:1")
    _, t = sa.html("/superadmin/dashboard.php")
    cek("Verifikasi dimatikan" in t and bersih(t), "dashboard menandai verifikasi wajah dimatikan")
    con.close()


def uji_jurusan_wilayah(c, dbfile, hari):
    print("== Jurusan & wilayah absen")
    # --- jurusan ---
    c.post("/admin/jurusan.php", {"aksi": "simpan", "id": 0, "kode": "FTI", "nama": "Fakultas Teknologi Industri"})
    _, t = c.html("/admin/jurusan.php")
    cek("Fakultas Teknologi Industri" in t and bersih(t), "tambah jurusan")
    c.post("/admin/jurusan.php", {"aksi": "simpan", "id": 0, "kode": "FTI", "nama": "Dobel"})
    _, t = c.html("/admin/jurusan.php")
    cek("Dobel" not in t, "kode jurusan ganda ditolak")
    con = sqlite3.connect(dbfile)
    jid = con.execute("SELECT id FROM jurusan WHERE kode='FTI'").fetchone()[0]
    c.post("/admin/prodi.php", {"aksi": "simpan", "id": 0, "kode": "TX", "nama": "Teknik Uji", "jurusan_id": jid})
    pid = con.execute("SELECT id FROM prodi WHERE kode='TX'").fetchone()[0]
    cek(con.execute("SELECT jurusan_id FROM prodi WHERE id=?", (pid,)).fetchone()[0] == jid, "prodi tersimpan di bawah jurusan")
    _, t = c.html("/admin/prodi.php")
    cek("Teknik Uji" in t and "FTI" in t and bersih(t), "daftar prodi menampilkan jurusan")
    _, t = c.html("/admin/prodi.php?jurusan_id=%d" % jid)
    cek("Teknik Uji" in t and "Menampilkan prodi satu jurusan" in t and bersih(t), "filter prodi per jurusan")
    _, t = c.html("/admin/jurusan.php")
    cek(re.search(r"FTI.*?>1</a>", t, re.S) is not None, "jurusan menghitung prodinya")
    c.post("/admin/prodi.php", {"aksi": "simpan", "id": pid, "kode": "TX", "nama": "Teknik Uji", "jurusan_id": 99999})
    cek(con.execute("SELECT jurusan_id FROM prodi WHERE id=?", (pid,)).fetchone()[0] == jid, "jurusan tidak dikenal ditolak")
    c.post("/admin/jurusan.php", {"aksi": "hapus", "id": jid})
    cek(con.execute("SELECT COUNT(*) FROM jurusan WHERE id=?", (jid,)).fetchone()[0] == 1, "jurusan yang masih punya prodi tidak bisa dihapus")
    c.post("/admin/prodi.php", {"aksi": "hapus", "id": pid})
    c.post("/admin/jurusan.php", {"aksi": "hapus", "id": jid})
    cek(con.execute("SELECT COUNT(*) FROM jurusan WHERE id=?", (jid,)).fetchone()[0] == 0, "jurusan kosong bisa dihapus")

    # --- wilayah: validasi & CRUD ---
    base = {"aksi": "simpan", "id": 0, "nama": "Gedung Uji", "lat": "-6.2", "lng": "106.8", "radius_m": "100", "alamat": "Lantai 2"}
    for k, v, ket in [("lat", "abc", "latitude bukan angka"), ("lat", "95", "latitude di luar batas"), ("lng", "190", "longitude di luar batas"),
                      ("radius_m", "5", "radius terlalu kecil"), ("radius_m", "9000", "radius terlalu besar"), ("nama", "", "nama kosong")]:
        c.post("/admin/wilayah.php", dict(base, **{k: v}))
        cek(con.execute("SELECT COUNT(*) FROM wilayah").fetchone()[0] == 0, "wilayah ditolak: " + ket)
    c.post("/admin/wilayah.php", dict(base, lat="-6,2"))   # koma desimal diterima
    wid = con.execute("SELECT id FROM wilayah WHERE nama='Gedung Uji'").fetchone()[0]
    cek(abs(con.execute("SELECT lat FROM wilayah WHERE id=?", (wid,)).fetchone()[0] + 6.2) < 1e-9, "tambah wilayah (koma desimal diterima)")
    c.post("/admin/wilayah.php", base)
    cek(con.execute("SELECT COUNT(*) FROM wilayah").fetchone()[0] == 1, "nama wilayah ganda ditolak")
    _, t = c.html("/admin/wilayah.php")
    cek("Gedung Uji" in t and "100 m" in t and "google.com/maps" in t and bersih(t), "daftar wilayah")
    _, t = c.html("/admin/wilayah.php?ubah=%d" % wid)
    cek("Ubah wilayah" in t and "openstreetmap.org" in t and bersih(t), "form ubah wilayah + pratinjau peta")

    # --- sesi memakai wilayah ---
    now = datetime.now(WIB)
    jm = max(now - timedelta(minutes=5), now.replace(hour=0, minute=0)).strftime("%H:%M")
    js = min(now + timedelta(minutes=60), now.replace(hour=23, minute=59)).strftime("%H:%M")
    sesi = {"matakuliah_id": 0, "pertemuan_ke": "", "nama": "Sesi Wilayah Uji", "tanggal": hari, "jam_mulai": jm, "jam_selesai": js,
            "kelas": "IK24-A", "wilayah_id": wid, "toleransi_menit": "", "status_aktif": 1}
    c.post("/admin/sesi_form.php", dict(sesi, wilayah_id=99999, nama="Sesi Salah"))
    cek(con.execute("SELECT COUNT(*) FROM sesi_presensi WHERE nama='Sesi Salah'").fetchone()[0] == 0, "sesi dengan wilayah tidak dikenal ditolak")
    c.post("/admin/sesi_form.php", sesi)
    c.post("/admin/sesi_form.php", dict(sesi, nama="Sesi Tanpa Wilayah", wilayah_id=0))
    cek(con.execute("SELECT wilayah_id FROM sesi_presensi WHERE nama='Sesi Wilayah Uji'").fetchone()[0] == wid, "sesi menyimpan wilayah")
    cek(con.execute("SELECT wilayah_id FROM sesi_presensi WHERE nama='Sesi Tanpa Wilayah'").fetchone()[0] is None, "sesi tanpa wilayah")
    _, t = c.html("/admin/sesi.php?wilayah_id=%d" % wid)
    cek("Wilayah: Gedung Uji" in t and "Sesi Wilayah Uji" in t and "Sesi Tanpa Wilayah" not in t and bersih(t), "daftar sesi: label dan filter wilayah")
    _, t = c.html("/admin/sesi_form.php")
    cek("Wilayah absen" in t and "Gedung Uji (radius 100 m)" in t, "form sesi memuat pilihan wilayah")
    _, t = c.html("/admin/sesi_massal.php")
    cek("Wilayah absen" in t and "Gedung Uji" in t and bersih(t), "form sesi massal memuat pilihan wilayah")
    c.post("/admin/wilayah.php", {"aksi": "hapus", "id": wid})
    cek(con.execute("SELECT COUNT(*) FROM wilayah WHERE id=?", (wid,)).fetchone()[0] == 1, "wilayah yang dipakai sesi tidak bisa dihapus")

    # --- absen dibatasi wilayah ---
    set_cfg(dbfile, wajah_wajib="0", lokasi_wajib="0", kampus_lat="", kampus_lng="")
    api = Klien(c.base)
    nim = "249999881"
    api.api("/api/mhs/daftar.php", {"nim": nim, "nama": "Uji Wilayah", "kelas": "IK24-A", "password": "Rahasia123", "email": "u%s@contoh.ac.id" % uuid.uuid4().hex[:8]})
    _, r = api.api("/api/mhs/login.php", {"nim": nim, "password": "Rahasia123", "email": "u%s@contoh.ac.id" % uuid.uuid4().hex[:8]})
    tok = r.get("token", "")
    _, rs = api.api("/api/mhs/sesi.php", token=tok)
    ids = {x["nama"]: x for x in rs.get("sesi", [])}
    cek("Sesi Wilayah Uji" in ids and "Sesi Tanpa Wilayah" in ids, "sesi tampil di aplikasi")
    w = ids["Sesi Wilayah Uji"].get("wilayah") or {}
    cek(w.get("nama") == "Gedung Uji" and w.get("radius_m") == 100 and abs(w.get("lat", 0) + 6.2) < 1e-9, "API sesi memuat wilayah (%s)" % w)
    cek(ids["Sesi Tanpa Wilayah"].get("wilayah") is None, "API sesi tanpa wilayah = null")
    sw, st = ids["Sesi Wilayah Uji"]["id"], ids["Sesi Tanpa Wilayah"]["id"]

    def absen(sid, lat=None, lng=None, palsu="0"):
        d = {"sesi_id": sid, "lokasi_palsu": palsu, "akurasi": "8", "alamat": "uji"}
        if lat is not None:
            d.update(lat=lat, lng=lng)
        return api.api("/api/mhs/presensi.php", d, token=tok)

    s_, r = absen(sw)
    cek(s_ == 422 and r.get("status") == "lokasi_tidak_ada", "wilayah: tanpa lokasi ditolak walau lokasi_wajib dimatikan (%s)" % r)
    s_, r = absen(sw, "-6.3", "106.8")
    cek(s_ == 403 and r.get("status") == "lokasi_di_luar_area" and r.get("jarak_m", 0) > 10000 and r.get("radius_m") == 100 and "Gedung Uji" in r.get("pesan", ""), "wilayah: di luar radius ditolak (%s)" % r)
    s_, r = absen(sw, "-6.2008", "106.8")   # +-89 m, tepat di dalam 100 m? 0.0008 deg = 89 m
    cek(s_ == 200 and r.get("status") in ("hadir", "terlambat"), "wilayah: di dalam radius (89 m) diterima (%s)" % r)
    cek(con.execute("SELECT COUNT(*) FROM presensi WHERE sesi_id=? AND status<>'alpa'", (sw,)).fetchone()[0] == 1, "absen di dalam wilayah tercatat")
    s_, r = absen(st, "-7.5", "110.5")
    cek(s_ == 200 and r.get("status") in ("hadir", "terlambat"), "sesi tanpa wilayah: bebas lokasi bila area bawaan kosong (%s)" % r)

    # tepi radius & lokasi palsu, memakai mahasiswa kedua
    api2 = Klien(c.base)
    nim2 = "249999882"
    api2.api("/api/mhs/daftar.php", {"nim": nim2, "nama": "Uji Wilayah Dua", "kelas": "IK24-A", "password": "Rahasia123", "email": "u%s@contoh.ac.id" % uuid.uuid4().hex[:8]})
    _, r = api2.api("/api/mhs/login.php", {"nim": nim2, "password": "Rahasia123", "email": "u%s@contoh.ac.id" % uuid.uuid4().hex[:8]})
    tok2 = r.get("token", "")
    d = {"sesi_id": sw, "akurasi": "8", "alamat": "uji"}
    s_, r = api2.api("/api/mhs/presensi.php", dict(d, lat="-6.2", lng="106.8", lokasi_palsu="1"), token=tok2)
    cek(s_ == 403 and r.get("status") == "lokasi_palsu", "wilayah: lokasi palsu ditolak walau di titik pusat")
    s_, r = api2.api("/api/mhs/presensi.php", dict(d, lat="-6.2012", lng="106.8", lokasi_palsu="0"), token=tok2)   # ~133 m
    cek(s_ == 403 and r.get("status") == "lokasi_di_luar_area", "wilayah: 133 m dari pusat ditolak (radius 100 m)")
    # admin memperlebar radius -> berlaku langsung
    c.post("/admin/wilayah.php", dict(base, id=wid, radius_m="200"))
    cek(con.execute("SELECT radius_m FROM wilayah WHERE id=?", (wid,)).fetchone()[0] == 200, "ubah radius wilayah")
    s_, r = api2.api("/api/mhs/presensi.php", dict(d, lat="-6.2012", lng="106.8", lokasi_palsu="0"), token=tok2)
    cek(s_ == 200 and r.get("status") in ("hadir", "terlambat"), "radius diperlebar -> langsung berlaku (%s)" % r)

    # area bawaan (Konfigurasi) tetap berlaku untuk sesi tanpa wilayah
    set_cfg(dbfile, kampus_lat="-6.2", kampus_lng="106.8", kampus_radius_m="300")
    api3 = Klien(c.base)
    api3.api("/api/mhs/daftar.php", {"nim": "249999883", "nama": "Uji Tiga", "kelas": "IK24-A", "password": "Rahasia123", "email": "u%s@contoh.ac.id" % uuid.uuid4().hex[:8]})
    _, r = api3.api("/api/mhs/login.php", {"nim": "249999883", "password": "Rahasia123", "email": "u%s@contoh.ac.id" % uuid.uuid4().hex[:8]})
    s_, r = api3.api("/api/mhs/presensi.php", {"sesi_id": st, "lat": "-7.5", "lng": "110.5", "akurasi": "8", "alamat": "uji"}, token=r.get("token", ""))
    cek(s_ == 403 and r.get("status") == "lokasi_di_luar_area", "sesi tanpa wilayah memakai area bawaan Konfigurasi (%s)" % r)
    set_cfg(dbfile, kampus_lat="", kampus_lng="", lokasi_wajib="1")

    # wilayah terhapus setelah sesi dipindah/dihapus
    c.post("/admin/sesi.php", {"aksi": "hapus", "id": sw})
    c.post("/admin/wilayah.php", {"aksi": "hapus", "id": wid})
    cek(con.execute("SELECT COUNT(*) FROM wilayah WHERE id=?", (wid,)).fetchone()[0] == 0, "wilayah bisa dihapus setelah tidak dipakai sesi")
    con.close()


def uji_v4(c, api, dbfile, hari):
    print("== Kelas pemilik, timer, tutup awal, urutan pertemuan")
    con = sqlite3.connect(dbfile)
    # --- 1. kelas hanya dapat diubah/dihapus pembuatnya ---
    c.post("/admin/kelas.php", {"aksi": "simpan", "id": 0, "nama": "OWN-1", "prodi_id": ""})
    k = con.execute("SELECT id, dibuat_oleh FROM kelas WHERE nama='OWN-1'").fetchone()
    cek(k is not None and k[1] is not None, "kelas mencatat admin pembuatnya")
    h = subprocess.check_output(["php", "-r", "echo password_hash('Admin2@12345', PASSWORD_DEFAULT);"]).decode()
    con.execute("INSERT INTO users (username,nama_lengkap,email,password_hash,role,status_aktif) VALUES ('admin2','Admin Dua','a2@x.id',?,'admin',1)", (h,))
    con.commit()
    a2 = Klien(c.base)
    cek(a2.login("admin2", "Admin2@12345", "admin"), "login admin kedua")
    a2.post("/admin/kelas.php", {"aksi": "simpan", "id": k[0], "nama": "OWN-1X", "prodi_id": ""}, csrf_dari="/admin/kelas.php")
    cek(con.execute("SELECT COUNT(*) FROM kelas WHERE nama='OWN-1'").fetchone()[0] == 1, "admin lain tidak dapat mengubah kelas")
    a2.post("/admin/kelas.php", {"aksi": "hapus", "id": k[0]}, csrf_dari="/admin/kelas.php")
    cek(con.execute("SELECT COUNT(*) FROM kelas WHERE nama='OWN-1'").fetchone()[0] == 1, "admin lain tidak dapat menghapus kelas")
    _, t = a2.html("/admin/kelas.php")
    cek("Terkunci" in t, "kelas orang lain tampil terkunci")
    sa2 = Klien(c.base)
    sa2.login("superadmin", "SuperAdmin@123", "superadmin")
    sa2.post("/admin/kelas.php", {"aksi": "simpan", "id": k[0], "nama": "OWN-1S", "prodi_id": ""}, csrf_dari="/admin/kelas.php")
    cek(con.execute("SELECT COUNT(*) FROM kelas WHERE nama='OWN-1S'").fetchone()[0] == 1, "superadmin dapat mengubah kelas siapa pun")
    c.post("/admin/kelas.php", {"aksi": "hapus", "id": k[0]})
    cek(con.execute("SELECT COUNT(*) FROM kelas WHERE id=?", (k[0],)).fetchone()[0] == 0, "pembuat dapat menghapus kelasnya")

    # --- 4. urutan pertemuan ---
    c.post("/admin/matakuliah.php", {"aksi": "simpan", "id": 0, "kode": "V4", "nama": "Uji Urutan", "dosen": "", "sks": 2, "prodi_id": "", "minimal_hadir": 16, "kelas[]": "IK24-A"})
    mk = con.execute("SELECT id FROM matakuliah WHERE kode='V4'").fetchone()[0]
    now = datetime.now(WIB)
    besok = (now + timedelta(days=1)).strftime("%Y-%m-%d")
    def form(pert, tgl, mulai="00:00", selesai="23:59"):
        c.post("/admin/sesi_form.php", {"id": 0, "matakuliah_id": mk, "pertemuan_ke": pert, "kelas": "IK24-A", "tanggal": tgl,
                                        "jam_mulai": mulai, "jam_selesai": selesai, "toleransi_menit": "", "nama": "", "status_aktif": 1})
        return con.execute("SELECT COUNT(*) FROM sesi_presensi WHERE matakuliah_id=? AND pertemuan_ke=?", (mk, pert)).fetchone()[0]
    con.close()
    con = sqlite3.connect(dbfile)
    cek(form(2, besok) == 0, "pertemuan 2 ditolak sebelum pertemuan 1 dibuat")
    con = sqlite3.connect(dbfile)
    cek(form(1, hari) == 1, "pertemuan 1 dibuat")
    con = sqlite3.connect(dbfile)
    cek(form(3, besok) == 0, "pertemuan 3 ditolak (melompat)")
    con = sqlite3.connect(dbfile)
    cek(form(2, hari) == 0, "pertemuan 2 pada jadwal yang tumpang tindih ditolak")
    con = sqlite3.connect(dbfile)
    cek(form(2, besok) == 1, "pertemuan 2 dibuat berurutan")
    con = sqlite3.connect(dbfile)
    p1, p2 = [r[0] for r in con.execute("SELECT id FROM sesi_presensi WHERE matakuliah_id=? ORDER BY pertemuan_ke", (mk,))]
    # hapus pertemuan 1 saat pertemuan 2 ada = ditolak
    c.post("/admin/sesi.php", {"aksi": "hapus", "id": p1})
    cek(con.execute("SELECT COUNT(*) FROM sesi_presensi WHERE id=?", (p1,)).fetchone()[0] == 1, "tidak boleh menghapus pertemuan di tengah urutan")

    # API: timer pada sesi berlangsung, pertemuan 2 terkunci
    s, r = api.api("/api/mhs/login.php", {"nim": "241011125", "password": "241011125"})
    tok = r.get("token", "")
    s, r = api.api("/api/mhs/sesi.php?matakuliah_id=%d" % mk, token=tok)
    d = {x["id"]: x for x in r.get("sesi", [])}
    cek(d.get(p1, {}).get("sisa_detik", 0) > 0, "API memberi sisa_detik pada sesi berlangsung")
    cek(d.get(p2, {}).get("terkunci") is True and d[p2].get("pesan_terkunci"), "pertemuan 2 terkunci selama pertemuan 1 belum selesai")
    # paksa pertemuan 2 berlangsung hari ini: absen harus ditolak karena urutan
    con.execute("UPDATE sesi_presensi SET tanggal=?, jam_mulai='00:00:00', jam_selesai='23:59:59' WHERE id=?", (hari, p2))
    con.commit()
    s, r = api.api("/api/mhs/presensi.php", {"sesi_id": p2, "lat": "-6.2", "lng": "106.8", "akurasi": "10"}, token=tok)
    cek(s == 409 and r.get("status") == "urutan_belum_terpenuhi", "absen pertemuan 2 ditolak sebelum pertemuan 1 selesai (%s)" % r)
    # admin input manual juga ditolak
    c.post("/admin/absensi_form.php", {"id": 0, "sesi_id": p2, "mahasiswa_id": 1, "status": "hadir", "waktu": now.strftime("%Y-%m-%dT%H:%M"), "keterangan": "", "alamat": ""}, csrf_dari="/admin/absensi_form.php?sesi_id=%d" % p2)
    cek(con.execute("SELECT COUNT(*) FROM presensi WHERE sesi_id=?", (p2,)).fetchone()[0] == 0, "absen manual pertemuan 2 ditolak sebelum pertemuan 1 selesai")

    # --- 3. tutup lebih awal ---
    c.post("/admin/sesi.php", {"aksi": "tutup", "mode": "menit", "menit": 500, "id": p1})
    cek(con.execute("SELECT ditutup_oleh FROM sesi_presensi WHERE id=?", (p1,)).fetchone()[0] is None, "menit di luar 1-240 ditolak")
    c.post("/admin/sesi.php", {"aksi": "tutup", "mode": "sekarang", "id": p1})
    r1 = con.execute("SELECT jam_selesai, jam_selesai_awal, ditutup_oleh FROM sesi_presensi WHERE id=?", (p1,)).fetchone()
    cek(r1[2] is not None and r1[1] is not None and r1[0] < r1[1], "tutup sekarang: jam selesai dimajukan & tercatat siapa (%s)" % (r1,))
    n = con.execute("SELECT COUNT(*) FROM presensi WHERE sesi_id=? AND status='alpa'", (p1,)).fetchone()[0]
    cek(n >= 1, "tutup sekarang langsung mencatat alpa bagi yang belum absen (%d)" % n)
    s, r = api.api("/api/mhs/sesi.php?matakuliah_id=%d" % mk, token=tok)
    d = {x["id"]: x for x in r.get("sesi", [])}
    cek(d.get(p1, {}).get("status") == "selesai" and d.get(p2, {}).get("terkunci") is False, "setelah pertemuan 1 ditutup, pertemuan 2 terbuka")
    s, r = api.api("/api/mhs/presensi.php", {"sesi_id": p2, "lat": "-6.2", "lng": "106.8", "akurasi": "10", "alamat": "Kampus"}, token=tok)
    cek(r.get("status") in ("hadir", "terlambat"), "absen pertemuan 2 berhasil setelah pertemuan 1 selesai (%s)" % r)
    # percepat dengan menit
    c.post("/admin/sesi.php", {"aksi": "tutup", "mode": "menit", "menit": 30, "id": p2})
    r2 = con.execute("SELECT jam_selesai, ditutup_oleh FROM sesi_presensi WHERE id=?", (p2,)).fetchone()
    cek(r2[1] is not None and r2[0] < "23:59:59", "tutup dalam N menit memajukan jam selesai")
    _, t = c.html("/admin/dashboard.php")
    cek(bersih(t), "dashboard tampil dengan sesi berlangsung")
    _, t = c.html("/admin/sesi.php")
    cek(bersih(t) and 'data-hitung="sisa"' in t, "daftar sesi menampilkan timer")
    con.close()


def uji_alpa_ekspor_backup(c, dbfile):
    print("== Alpa otomatis, ekspor, backup")
    # sesi kemarin untuk IK24-B: mahasiswa tidak absen -> alpa otomatis
    kemarin = (datetime.now(WIB) - timedelta(days=1)).strftime("%Y-%m-%d")
    _c = sqlite3.connect(dbfile)
    _c.execute("UPDATE mahasiswa SET created_at='2020-01-01 00:00:00'")  # mahasiswa lama (bukan dibuat setelah sesi)
    _c.commit()
    _c.close()
    c.post("/admin/sesi_form.php", {"id": 0, "matakuliah_id": 1, "pertemuan_ke": 1, "kelas": "IK24-B", "tanggal": kemarin,
                                    "jam_mulai": "08:00", "jam_selesai": "09:00", "toleransi_menit": "", "nama": "", "status_aktif": 1})
    c.html("/admin/absensi.php")
    con = sqlite3.connect(dbfile)
    n = con.execute("SELECT COUNT(*) FROM presensi WHERE status='alpa' AND tanggal=?", (kemarin,)).fetchone()[0]
    cek(n >= 1, "alpa otomatis untuk sesi yang sudah lewat (%s)" % n)
    n2 = con.execute("SELECT COUNT(*) FROM presensi WHERE status='alpa' AND tanggal=?", (kemarin,)).fetchone()[0]
    c.html("/admin/absensi.php")
    n3 = con.execute("SELECT COUNT(*) FROM presensi WHERE status='alpa' AND tanggal=?", (kemarin,)).fetchone()[0]
    cek(n2 == n3, "alpa idempoten")
    _, t = c.html("/admin/absensi.php")
    cek(bersih(t) and "Terlambat" in t and "Kampus ITH" in t, "halaman absensi menampilkan terlambat + lokasi")
    cek("Terlambat 4" in t, "keterangan menit terlambat tampil")

    # Edit & hapus absensi
    pid = con.execute("SELECT id FROM presensi WHERE status='hadir' ORDER BY id DESC LIMIT 1").fetchone()
    if pid:
        c.post("/admin/absensi_form.php", {"id": pid[0], "status": "manual", "waktu": datetime.now(WIB).strftime("%Y-%m-%dT%H:%M"), "keterangan": "Sakit", "alamat": "Ruang A"}, "/admin/absensi_form.php?id=%d" % pid[0])
        st = con.execute("SELECT status, keterangan FROM presensi WHERE id=?", (pid[0],)).fetchone()
        cek(st == ("manual", "Sakit"), "edit absensi (%s)" % (st,))
        c.post("/admin/absensi.php", {"hapus_satu": pid[0]})
        cek(con.execute("SELECT COUNT(*) FROM presensi WHERE id=?", (pid[0],)).fetchone()[0] == 0, "hapus absensi")
    sid = con.execute("SELECT id FROM sesi_presensi WHERE matakuliah_id=1 AND kelas='IK24-B' LIMIT 1").fetchone()[0]
    c.post("/admin/absensi_form.php", {"id": 0, "sesi_id": sid, "mahasiswa_id": 2, "status": "manual", "waktu": kemarin + "T08:30", "keterangan": "", "alamat": ""}, "/admin/absensi_form.php?sesi_id=%d" % sid)
    # absen manual menggantikan alpa? tidak: sudah ada catatan -> ditolak, catatan alpa tetap satu
    cek(con.execute("SELECT COUNT(*) FROM presensi WHERE sesi_id=? AND mahasiswa_id=2", (sid,)).fetchone()[0] == 1, "tidak ada absensi ganda per sesi")

    # Ekspor XLSX: buka sebagai zip, cek isi
    s, b, h = c.req("/admin/ekspor.php?jenis=absensi&format=xlsx")
    ok = False
    try:
        z = zipfile.ZipFile(io.BytesIO(b))
        sh = z.read("xl/worksheets/sheet1.xml").decode()
        z.read("xl/styles.xml")
        ok = "Jam absen" in sh and "Kampus ITH" in sh and "Terlambat" in sh
        import xml.dom.minidom
        for nama in z.namelist():
            xml.dom.minidom.parseString(z.read(nama))
    except Exception as e:
        print("   ", e)
    cek(s == 200 and ok, "XLSX absensi valid (zip+xml) dan berisi data")
    s, b, h = c.req("/admin/ekspor.php?jenis=rekap&format=xlsx&matakuliah_id=2&kelas=IK24-A")
    ok = s == 200 and zipfile.ZipFile(io.BytesIO(b)).read("xl/worksheets/sheet1.xml").count(b"<row".decode().encode()) >= 2 if s == 200 else False
    cek(ok, "XLSX rekap")
    s, b, h = c.req("/admin/ekspor.php?jenis=absensi&format=csv")
    cek(s == 400, "format CSV sudah dihapus")
    for jn in ["mahasiswa", "sesi", "matakuliah"]:
        s, b, h = c.req("/admin/ekspor.php?jenis=%s&format=xlsx" % jn)
        cek(s == 200 and zipfile.ZipFile(io.BytesIO(b)).testzip() is None, "XLSX %s" % jn)
    _, t = c.html("/admin/rekap.php?matakuliah_id=2&kelas=IK24-A")
    cek(bersih(t) and "strip" in t, "halaman rekap tampil")

    # Superadmin
    sa = Klien(c.base)
    cek(sa.login("superadmin", "SuperAdmin@123", "superadmin"), "login superadmin")
    for hal in ["dashboard", "users", "konfigurasi", "backup", "audit"]:
        s, t = sa.html("/superadmin/%s.php" % hal)
        cek(s == 200 and bersih(t), "halaman superadmin/%s.php (HTTP %s)" % (hal, s))
    sa.post("/superadmin/konfigurasi.php", {"zona_waktu": "Asia/Jakarta", "toleransi_terlambat": 20, "minimal_hadir": 16, "min_unduh": 14,
                                            "daftar_terbuka": 1, "lokasi_wajib": 1, "kampus_lat": "", "kampus_lng": "", "kampus_radius_m": 300})
    _, t = sa.html("/superadmin/konfigurasi.php")
    cek('value="20"' in t, "ubah konfigurasi toleransi")
    s, b, h = sa.req("/superadmin/backup.php", data={"csrf": sa.csrf("/superadmin/backup.php")})
    t = b.decode("utf-8")
    cek(s == 200 and "CREATE TABLE" in t and "INSERT INTO `presensi`" in t and "mahasiswa_token" not in t, "backup SQL berisi struktur + data (tanpa token)")
    # backup bisa dipulihkan ke SQLite kosong
    con2 = sqlite3.connect(":memory:")
    try:
        sql = "\n".join(l for l in t.splitlines() if not l.startswith(("SET ", "--")))
        con2.executescript(sql)
        cek(con2.execute("SELECT COUNT(*) FROM presensi").fetchone()[0] > 0, "backup dapat dipulihkan")
    except Exception as e:
        cek(False, "backup dapat dipulihkan: %s" % e)
    s, t = c.html("/superadmin/backup.php")
    cek(s == 403, "admin biasa tidak bisa backup")
    s, b, h = sa.req("/superadmin/backup.php", data={"csrf": "salah"})
    cek(s == 419, "backup menolak CSRF salah")

    # hapus semua riwayat sesi
    sa.post("/admin/sesi.php", {"aksi": "hapus_semua", "matakuliah_id": 0, "konfirmasi": "HAPUS"}, "/admin/sesi.php")
    cek(con.execute("SELECT COUNT(*) FROM sesi_presensi").fetchone()[0] == 0 and con.execute("SELECT COUNT(*) FROM presensi").fetchone()[0] == 0, "hapus semua riwayat sesi + absensi")
    con.close()
    # tidak ada fitur wajah tersisa
    for hal in ("kiosk", "wajah", "foto"):
        s, _ = c.html("/admin/%s.php" % hal)
        cek(s == 404, "admin/%s.php sudah dihapus" % hal)


# ---------------------------------------------------------------- pendaftaran + persetujuan admin + email
def baca_email(dbfile):
    """Semua email uji (urut waktu) sebagai list dict(ke, subjek, teks, html)."""
    import email, email.header, email.policy
    folder = os.path.join(os.path.dirname(dbfile), "mail")
    hasil = []
    for nama in sorted(os.listdir(folder)) if os.path.isdir(folder) else []:
        m = email.message_from_bytes(open(os.path.join(folder, nama), "rb").read(), policy=email.policy.default)
        d = {"ke": str(m["To"]), "subjek": str(m["Subject"]), "teks": "", "html": ""}
        for bag in m.walk():
            if bag.get_content_type() == "text/plain":
                d["teks"] = bag.get_content()
            elif bag.get_content_type() == "text/html":
                d["html"] = bag.get_content()
        hasil.append(d)
    return hasil


def uji_pendaftaran(c, dbfile):
    print("== Pendaftaran + persetujuan admin + email")
    set_cfg(dbfile, daftar_perlu_acc="1", wajah_wajib="0", daftar_terbuka="1", email_domain_diizinkan="", email_cek_mx="0")
    api = Klien(c.base)
    adm = Klien(c.base)
    sup = Klien(c.base)
    cek(adm.login("admin", "Admin@12345", "admin"), "login admin (pendaftaran)")
    cek(sup.login("superadmin", "SuperAdmin@123", "superadmin"), "login superadmin (pendaftaran)")

    def daftar(**kw):
        d = {"nim": "249990001", "nama": "Budi Santoso", "kelas": "IK24-A", "email": "budi@contoh.ac.id", "password": "Rahasia123"}
        d.update(kw)
        return api.api("/api/mhs/daftar.php", d)

    def db(sql, *a):
        con = sqlite3.connect(dbfile)
        try:
            return con.execute(sql, a).fetchall()
        finally:
            con.close()

    # --- validator: semua ditolak 422 dengan galat per kolom
    for kw, kolom, ket in [
        ({"email": "bukan-email"}, "email", "email tanpa @"),
        ({"email": "budi@@contoh.ac.id"}, "email", "email dua @"),
        ({"email": "budi@contoh"}, "email", "email tanpa TLD"),
        ({"email": "budi baru@contoh.ac.id"}, "email", "email berspasi"),
        ({"email": ""}, "email", "email kosong"),
        ({"email": "x@mailinator.com"}, "email", "email sekali-pakai"),
        ({"nim": "12ab"}, "nim", "NIM bukan angka"),
        ({"nim": "123"}, "nim", "NIM terlalu pendek"),
        ({"nama": "B"}, "nama", "nama terlalu pendek"),
        ({"nama": "Budi123"}, "nama", "nama berisi angka"),
        ({"kelas": "IK 24;DROP"}, "kelas", "kelas berisi simbol"),
        ({"password": "abc"}, "password", "password pendek"),
        ({"password": "abcdefgh"}, "password", "password tanpa angka"),
        ({"password": "249990001"}, "password", "password = NIM"),
        ({"password": "budi"}, "password", "password pendek = depan email"),
    ]:
        s, r = daftar(**kw)
        cek(s == 422 and r.get("status") == "data_tidak_valid" and kolom in r.get("galat", {}), "validator: %s ditolak (%s %s)" % (ket, s, r.get("galat")))
    s, r = daftar(kelas="ZZ99-X")
    cek(s == 422 and r.get("status") == "kelas_tidak_ditemukan", "kelas tidak ada ditolak")
    cek(db("SELECT COUNT(*) FROM pendaftaran_mhs")[0][0] == 0, "data tidak valid tidak masuk antrean")

    # --- domain kampus
    set_cfg(dbfile, email_domain_diizinkan="ithb.ac.id")
    s, r = daftar(email="budi@gmail.com")
    cek(s == 422 and "email" in r.get("galat", {}), "email di luar domain kampus ditolak")
    set_cfg(dbfile, email_domain_diizinkan="")

    # --- daftar sukses: masuk antrean, TANPA token
    s, r = daftar()
    cek(s == 200 and r.get("status") == "menunggu_persetujuan" and "token" not in r, "daftar masuk antrean tanpa token (%s)" % r)
    cek(db("SELECT status, email FROM pendaftaran_mhs WHERE nim='249990001'") == [("menunggu", "budi@contoh.ac.id")], "baris pendaftaran tersimpan, status menunggu")
    cek(db("SELECT COUNT(*) FROM mahasiswa WHERE nim='249990001'")[0][0] == 0, "belum menjadi mahasiswa sebelum disetujui")
    cek(db("SELECT password_hash FROM pendaftaran_mhs WHERE nim='249990001'")[0][0].startswith("$2y$"), "password disimpan sebagai hash bcrypt")

    # --- login saat menunggu
    s, r = api.api("/api/mhs/login.php", {"nim": "249990001", "password": "Rahasia123"})
    cek(s == 403 and r.get("status") == "pendaftaran_menunggu", "login saat menunggu -> pendaftaran_menunggu (%s)" % r)
    s, r = api.api("/api/mhs/login.php", {"nim": "249990001", "password": "salahsalah1"})
    cek(s == 401 and r.get("status") == "login_gagal", "password salah tidak membocorkan status pendaftaran")

    # --- duplikat
    s, r = daftar(email="lain@contoh.ac.id")
    cek(s == 409 and r.get("status") == "pendaftaran_menunggu", "NIM yang sama saat menunggu ditolak")
    s, r = daftar(nim="249990002", email="BUDI@contoh.ac.id")
    cek(s == 409 and r.get("status") == "email_sudah_dipakai", "email sama (beda huruf besar) ditolak")
    s, r = daftar(nim="241011125", email="baru@contoh.ac.id")
    cek(s == 409 and r.get("status") == "nim_sudah_terdaftar", "NIM mahasiswa yang sudah ada ditolak")

    # --- halaman admin
    for nama, k in (("admin", adm), ("superadmin", sup)):
        s, t = k.html("/pendaftaran/index.php")
        cek(s == 200 and bersih(t) and "Budi Santoso" in t and "budi@contoh.ac.id" in t, "%s melihat antrean pendaftaran" % nama)
    s, t = api.html("/pendaftaran/index.php")
    cek("Masuk ke panel" in t or s in (302, 401, 403), "halaman pendaftaran butuh login")
    s, t = adm.html("/admin/dashboard.php")
    cek("pendaftaran/index.php" in t, "menu Pendaftaran tampil di panel")

    # --- tolak tanpa alasan -> gagal
    pid = db("SELECT id FROM pendaftaran_mhs WHERE nim='249990001'")[0][0]
    adm.post("/pendaftaran/proses.php", {"aksi": "tolak", "id": pid, "alasan": ""}, csrf_dari="/pendaftaran/index.php")
    cek(db("SELECT status FROM pendaftaran_mhs WHERE id=?", pid)[0][0] == "menunggu", "tolak tanpa alasan tidak diproses")
    s, b, _ = adm.req("/pendaftaran/proses.php", data={"aksi": "setujui", "id": pid, "kelas": "IK24-A", "csrf": "salah"})
    cek(s == 419 and db("SELECT status FROM pendaftaran_mhs WHERE id=?", pid)[0][0] == "menunggu", "CSRF salah ditolak")
    adm.post("/pendaftaran/proses.php", {"aksi": "setujui", "id": pid, "kelas": "TIDAK-ADA"}, csrf_dari="/pendaftaran/index.php")
    cek(db("SELECT status FROM pendaftaran_mhs WHERE id=?", pid)[0][0] == "menunggu", "setujui dengan kelas tidak ada ditolak")

    # --- setujui (admin boleh ganti kelas)
    adm.post("/pendaftaran/proses.php", {"aksi": "setujui", "id": pid, "kelas": "IK24-B"}, csrf_dari="/pendaftaran/index.php")
    cek(db("SELECT status, diproses_oleh, email_status FROM pendaftaran_mhs WHERE id=?", pid) == [("disetujui", "admin", "terkirim")], "pendaftaran disetujui, email tercatat terkirim")
    cek(db("SELECT kelas, email FROM mahasiswa WHERE nim='249990001'") == [("IK24-B", "budi@contoh.ac.id")], "akun mahasiswa dibuat dengan kelas pilihan admin + email")
    surat = baca_email(dbfile)
    cek(len(surat) == 1 and "budi@contoh.ac.id" in surat[0]["ke"] and "disetujui" in surat[0]["subjek"].lower() and "Budi Santoso" in surat[0]["teks"] and "Budi Santoso" in surat[0]["html"], "surat 'disetujui' terkirim ke email pendaftar")
    cek("Rahasia123" not in surat[0]["teks"] + surat[0]["html"], "password tidak pernah ada di email")
    adm.post("/pendaftaran/proses.php", {"aksi": "setujui", "id": pid, "kelas": "IK24-A"}, csrf_dari="/pendaftaran/index.php")
    cek(db("SELECT COUNT(*) FROM mahasiswa WHERE nim='249990001'")[0][0] == 1 and len(baca_email(dbfile)) == 1, "setujui dua kali tidak menggandakan akun/email")
    s, r = api.api("/api/mhs/login.php", {"nim": "249990001", "password": "Rahasia123"})
    cek(s == 200 and r.get("status") == "ok" and r.get("token"), "login berhasil setelah disetujui (%s)" % r.get("status"))

    # --- tolak dengan alasan (HTML di alasan harus di-escape di email)
    s, r = daftar(nim="249990003", nama="Siti Aminah", email="siti@contoh.ac.id")
    cek(s == 200 and r.get("status") == "menunggu_persetujuan", "pendaftar kedua masuk antrean")
    pid2 = db("SELECT id FROM pendaftaran_mhs WHERE nim='249990003'")[0][0]
    sup.post("/pendaftaran/proses.php", {"aksi": "tolak", "id": pid2, "alasan": "NIM tidak ada di data <b>akademik</b>"}, csrf_dari="/pendaftaran/index.php")
    cek(db("SELECT status, diproses_oleh, email_status FROM pendaftaran_mhs WHERE id=?", pid2) == [("ditolak", "superadmin", "terkirim")], "superadmin dapat menolak")
    cek(db("SELECT COUNT(*) FROM mahasiswa WHERE nim='249990003'")[0][0] == 0, "yang ditolak tidak menjadi mahasiswa")
    surat = baca_email(dbfile)
    cek(len(surat) == 2 and "siti@contoh.ac.id" in surat[1]["ke"] and "NIM tidak ada di data" in surat[1]["teks"], "surat 'ditolak' berisi alasan")
    cek("<b>akademik</b>" not in surat[1]["html"] and "&lt;b&gt;akademik" in surat[1]["html"], "alasan penolakan di-escape pada email HTML")
    s, r = api.api("/api/mhs/login.php", {"nim": "249990003", "password": "Rahasia123"})
    cek(s == 403 and r.get("status") == "pendaftaran_ditolak" and "NIM tidak ada" in r.get("pesan", ""), "login saat ditolak menampilkan alasan")

    # --- daftar ulang setelah ditolak diperbolehkan
    s, r = daftar(nim="249990003", nama="Siti Aminah", email="siti@contoh.ac.id")
    cek(s == 200 and r.get("status") == "menunggu_persetujuan", "boleh mendaftar ulang setelah ditolak")

    # --- kirim ulang email + hak hapus
    adm.post("/pendaftaran/proses.php", {"aksi": "kirim_ulang", "id": pid}, csrf_dari="/pendaftaran/index.php")
    cek(len(baca_email(dbfile)) == 3, "kirim ulang email mengirim surat lagi")
    adm.post("/pendaftaran/proses.php", {"aksi": "hapus", "id": pid2}, csrf_dari="/pendaftaran/index.php")
    cek(db("SELECT COUNT(*) FROM pendaftaran_mhs WHERE id=?", pid2)[0][0] == 1, "admin biasa tidak boleh menghapus riwayat")
    sup.post("/pendaftaran/proses.php", {"aksi": "hapus", "id": pid2}, csrf_dari="/pendaftaran/index.php")
    cek(db("SELECT COUNT(*) FROM pendaftaran_mhs WHERE id=?", pid2)[0][0] == 0, "superadmin dapat menghapus riwayat")
    menunggu = db("SELECT id FROM pendaftaran_mhs WHERE status='menunggu'")[0][0]
    sup.post("/pendaftaran/proses.php", {"aksi": "hapus", "id": menunggu}, csrf_dari="/pendaftaran/index.php")
    cek(db("SELECT COUNT(*) FROM pendaftaran_mhs WHERE id=?", menunggu)[0][0] == 1, "pendaftaran yang masih menunggu tidak bisa dihapus")

    # --- audit log
    cek(db("SELECT COUNT(*) FROM audit_log WHERE aksi IN ('pendaftaran_setujui','pendaftaran_tolak')")[0][0] >= 2, "persetujuan/penolakan tercatat di audit log")

    # --- pembatasan per IP: 5 per jam
    for i in range(10, 14):
        s, r = daftar(nim="24999%04d" % i, nama="Uji Batas", email="batas%d@contoh.ac.id" % i)
        if s == 429:
            break
    cek(s == 429 and r.get("status") == "terlalu_banyak_pendaftaran", "pendaftaran dibatasi per IP (%s)" % s)

    # --- konfigurasi super admin
    s, t = sup.html("/superadmin/konfigurasi.php")
    cek(s == 200 and bersih(t) and "disetujui Admin" in t and "Server SMTP" in t, "konfigurasi memuat pengaturan persetujuan & email")
    s, t = adm.html("/superadmin/konfigurasi.php")
    cek(s == 403, "admin biasa tidak boleh membuka konfigurasi email")
    sup.post("/superadmin/konfigurasi.php", {"aksi": "uji_email", "ke": "tes@contoh.ac.id"})
    cek(len(baca_email(dbfile)) == 4, "email uji dari konfigurasi terkirim")
    sup.post("/superadmin/konfigurasi.php", {"aksi": "uji_email", "ke": "salah"})
    cek(len(baca_email(dbfile)) == 4, "email uji ke alamat tidak valid ditolak")
    s, t = sup.post("/superadmin/konfigurasi.php", {"zona_waktu": "Asia/Jakarta", "toleransi_terlambat": "15", "minimal_hadir": "16", "min_unduh": "14",
        "daftar_terbuka": "1", "daftar_perlu_acc": "1", "lokasi_wajib": "1", "wajah_wajib": "0", "kampus_radius_m": "300", "smtp_host": "http://salah", "smtp_port": "587", "smtp_enkripsi": "tls"})
    cek("Server SMTP hanya berisi nama host" in t, "konfigurasi SMTP: host tidak valid ditolak")
    sup.post("/superadmin/konfigurasi.php", {"zona_waktu": "Asia/Jakarta", "toleransi_terlambat": "15", "minimal_hadir": "16", "min_unduh": "14",
        "daftar_terbuka": "1", "daftar_perlu_acc": "1", "lokasi_wajib": "1", "wajah_wajib": "0", "kampus_radius_m": "300", "smtp_host": "smtp.contoh.ac.id", "smtp_port": "587",
        "smtp_enkripsi": "tls", "smtp_user": "akademik@contoh.ac.id", "smtp_pass": "rahasia-smtp", "email_pengirim": "akademik@contoh.ac.id"})
    cek(db("SELECT nilai FROM konfigurasi WHERE kunci='smtp_pass'")[0][0] == "rahasia-smtp", "password SMTP tersimpan")
    s, t = sup.html("/superadmin/konfigurasi.php")
    cek("rahasia-smtp" not in t, "password SMTP tidak ditampilkan kembali di form")
    sup.post("/superadmin/konfigurasi.php", {"zona_waktu": "Asia/Jakarta", "toleransi_terlambat": "15", "minimal_hadir": "16", "min_unduh": "14",
        "daftar_terbuka": "1", "daftar_perlu_acc": "1", "lokasi_wajib": "1", "wajah_wajib": "0", "kampus_radius_m": "300", "smtp_host": "smtp.contoh.ac.id", "smtp_port": "587", "smtp_enkripsi": "tls"})
    cek(db("SELECT nilai FROM konfigurasi WHERE kunci='smtp_pass'")[0][0] == "rahasia-smtp", "password SMTP dipertahankan bila kolom dikosongkan")

    # --- persetujuan dimatikan -> langsung masuk (alur lama), email wajib tetap valid
    set_cfg(dbfile, daftar_perlu_acc="0")
    s, r = daftar(nim="249990050", nama="Langsung Masuk", email="langsung@contoh.ac.id")
    cek(s == 200 and r.get("status") == "ok" and r.get("token"), "persetujuan dimatikan: langsung masuk (%s)" % r.get("status"))
    cek(db("SELECT email FROM mahasiswa WHERE nim='249990050'") == [("langsung@contoh.ac.id",)], "email tersimpan pada mahasiswa (mode langsung)")
    s, r = daftar(nim="249990051", email="bukan-email")
    cek(s == 422, "mode langsung tetap memvalidasi email")



def uji_daftar_foto(c, dbfile):
    """Pendaftaran dengan foto wajah dari kamera aplikasi: periksa AI, simpan sementara, admin periksa, wajah didaftarkan saat disetujui."""
    print("== Pendaftaran dengan foto wajah")
    import glob
    ai = AiTiruan()
    akar = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
    simpan = os.path.join(akar, "storage", "pendaftaran")
    try:
        set_cfg(dbfile, daftar_perlu_acc="1", wajah_wajib="1", daftar_foto_wajib="1", daftar_terbuka="1", email_domain_diizinkan="",
                email_cek_mx="0", ai_url=ai.url, ai_api_key=AiTiruan.KUNCI)
        api, adm = Klien(c.base), Klien(c.base)
        cek(adm.login("admin", "Admin@12345", "admin"), "login admin (foto)")
        con = sqlite3.connect(dbfile)
        con.execute("DELETE FROM pendaftaran_mhs")   # mulai bersih (batas pendaftaran per IP juga dihitung dari tabel ini)
        con.commit()

        def ajukan(nim, foto=None, **kw):
            d = {"nim": nim, "nama": "Budi Santoso", "kelas": "IK24-A", "email": "%s@contoh.ac.id" % nim, "password": "Rahasia123", "perangkat": "HP uji"}
            d.update(kw)
            if foto is not None:
                d.update(foto)
            return api._mp("/api/mhs/daftar.php", d, {})

        def dir_foto(pid):
            g = glob.glob(os.path.join(simpan, "%d-*" % pid))
            return g[0] if g else None

        def n_foto(pid):
            d = dir_foto(pid)
            return len(os.listdir(d)) if d else 0

        # --- cek isian sebelum kamera
        s, r = api.api("/api/mhs/daftar_cek.php", {"nim": "249995001", "nama": "Budi Santoso", "kelas": "IK24-A", "email": "a5001@contoh.ac.id", "password": "Rahasia123"})
        cek(s == 200 and r.get("status") == "ok" and r.get("perlu_foto") is True, "daftar_cek: isian benar -> perlu_foto (%s)" % r)
        s, r = api.api("/api/mhs/daftar_cek.php", {"nim": "249995001", "nama": "B", "kelas": "IK24-A", "email": "bukan", "password": "x"})
        cek(s == 422 and "email" in r.get("galat", {}) and "nama" in r.get("galat", {}), "daftar_cek: galat per kolom")
        s, r = api.api("/api/mhs/daftar_cek.php", {"nim": "241011125", "nama": "Budi Santoso", "kelas": "IK24-A", "email": "z@contoh.ac.id", "password": "Rahasia123"})
        cek(s == 409 and r.get("status") == "nim_sudah_terdaftar", "daftar_cek: NIM yang sudah punya akun")
        cek(con.execute("SELECT COUNT(*) FROM pendaftaran_mhs").fetchone()[0] == 0, "daftar_cek tidak menyimpan apa pun")

        # --- validasi foto
        s, r = ajukan("249995001", None)
        cek(s == 422 and r.get("status") == "foto_kurang", "tanpa foto ditolak saat foto wajib (%s)" % r)
        s, r = ajukan("249995001", fotos(b"WAJAH:A", 2))
        cek(s == 422 and r.get("status") == "foto_kurang", "2 foto ditolak")
        s, r = ajukan("249995001", fotos(b"SPOOF"))
        cek(s == 422 and r.get("status") == "spoof_terdeteksi", "foto layar ditolak")
        s, r = ajukan("249995001", fotos(b"KOSONG"))
        cek(s == 422 and r.get("status") == "tidak_ada_wajah", "foto tanpa wajah ditolak")
        cek(con.execute("SELECT COUNT(*) FROM pendaftaran_mhs").fetchone()[0] == 0, "foto yang gagal tidak masuk antrean")
        set_cfg(dbfile, ai_url="http://127.0.0.1:1")
        s, r = ajukan("249995001", fotos(b"WAJAH:A"))
        cek(s == 503 and r.get("status") == "layanan_pengenalan_tidak_tersedia", "AI mati -> 503, tidak diloloskan")
        set_cfg(dbfile, ai_url=ai.url)

        # --- sukses
        s, r = ajukan("249995001", fotos(b"WAJAH:A"))
        cek(s == 200 and r.get("status") == "menunggu_persetujuan" and "token" not in r, "pendaftaran + 4 foto masuk antrean (%s)" % r)
        pid = con.execute("SELECT id FROM pendaftaran_mhs WHERE nim='249995001'").fetchone()[0]
        cek(con.execute("SELECT jumlah_foto FROM pendaftaran_mhs WHERE id=?", (pid,)).fetchone()[0] == 4 and n_foto(pid) == 4, "4 foto tersimpan sementara")
        cek(os.path.isfile(os.path.join(os.path.dirname(simpan), ".htaccess")), "storage/.htaccess menolak akses langsung")
        _, t = adm.html("/pendaftaran/index.php")
        cek("Budi Santoso" in t and "pendaftaran/detail.php?id=%d" % pid in t and bersih(t), "daftar admin menampilkan jumlah foto dan tombol Periksa")
        _, t = adm.html("/pendaftaran/detail.php?id=%d" % pid)
        cek("pendaftaran/foto.php?id=%d" % pid in t and bersih(t), "halaman periksa menampilkan foto")
        nama = sorted(os.listdir(dir_foto(pid)))[0]
        st, b, h = adm.req("/pendaftaran/foto.php?id=%d&f=%s" % (pid, nama))
        cek(st == 200 and h.get("Content-Type", "").startswith("image/") and b[:4] == b"\x89PNG", "admin dapat melihat foto")
        tamu = Klien(c.base)
        st, b, h = tamu.req("/pendaftaran/foto.php?id=%d&f=%s" % (pid, nama))
        cek(not h.get("Content-Type", "").startswith("image/"), "foto tidak terbuka tanpa login")
        st, b, h = adm.req("/pendaftaran/foto.php?id=%d&f=../../config/config.php" % pid)
        cek(st == 404, "path traversal pada foto ditolak")
        st, b, h = adm.req("/storage/pendaftaran/%d/%s" % (pid, nama))
        cek(st == 404, "nama folder foto tidak bisa ditebak dari nomor pendaftaran")

        # --- AI mati saat menyetujui: tetap menunggu
        set_cfg(dbfile, ai_url="http://127.0.0.1:1")
        _, t = adm.post("/pendaftaran/proses.php", {"aksi": "setujui", "id": pid, "kelas": "IK24-A", "ke": "detail"}, csrf_dari="/pendaftaran/detail.php?id=%d" % pid)
        cek(con.execute("SELECT status FROM pendaftaran_mhs WHERE id=?", (pid,)).fetchone()[0] == "menunggu" and "tidak aktif" in t, "AI mati saat menyetujui: tetap menunggu")
        cek(con.execute("SELECT COUNT(*) FROM mahasiswa WHERE nim='249995001'").fetchone()[0] == 0 and n_foto(pid) == 4, "akun tidak dibuat, foto tetap ada")
        set_cfg(dbfile, ai_url=ai.url)

        # --- setujui: wajah ikut terdaftar
        _, t = adm.post("/pendaftaran/proses.php", {"aksi": "setujui", "id": pid, "kelas": "IK24-A"}, csrf_dari="/pendaftaran/detail.php?id=%d" % pid)
        cek(con.execute("SELECT status FROM pendaftaran_mhs WHERE id=?", (pid,)).fetchone()[0] == "disetujui", "status disetujui")
        mid = con.execute("SELECT id FROM mahasiswa WHERE nim='249995001'").fetchone()
        cek(mid is not None, "akun mahasiswa dibuat")
        cek(mid and con.execute("SELECT COUNT(*) FROM mahasiswa_wajah WHERE mahasiswa_id=?", (mid[0],)).fetchone()[0] == 1 and "249995001" in ai.pengguna,
            "wajah didaftarkan ke layanan AI saat disetujui")
        cek(n_foto(pid) == 0, "foto dihapus setelah disetujui")
        s, r = api.api("/api/mhs/login.php", {"nim": "249995001", "password": "Rahasia123"})
        cek(s == 200 and r.get("status") == "ok", "login setelah disetujui")
        s, r2 = api.api("/api/mhs/wajah.php", token=r.get("token", ""))
        cek(r2.get("terdaftar") is True, "profil: wajah sudah terdaftar, tidak perlu mendaftar lagi")

        # --- tolak: foto dihapus
        s, r = ajukan("249995002", fotos(b"WAJAH:B"), nama="Siti Rahma")
        pid2 = con.execute("SELECT id FROM pendaftaran_mhs WHERE nim='249995002'").fetchone()[0]
        adm.post("/pendaftaran/proses.php", {"aksi": "tolak", "id": pid2, "alasan": "NIM tidak ditemukan."}, csrf_dari="/pendaftaran/detail.php?id=%d" % pid2)
        cek(con.execute("SELECT status FROM pendaftaran_mhs WHERE id=?", (pid2,)).fetchone()[0] == "ditolak" and n_foto(pid2) == 0 and "249995002" not in ai.pengguna,
            "ditolak: foto dihapus, wajah tidak didaftarkan")

        # --- foto tidak wajib: JSON tanpa foto diterima, disetujui tanpa wajah
        set_cfg(dbfile, daftar_foto_wajib="0")
        s, r = api.api("/api/mhs/daftar.php", {"nim": "249995003", "nama": "Rina Putri", "kelas": "IK24-A", "email": "r5003@contoh.ac.id", "password": "Rahasia123"})
        cek(s == 200 and r.get("status") == "menunggu_persetujuan", "foto tidak wajib: JSON tanpa foto diterima (%s)" % r)
        pid3 = con.execute("SELECT id FROM pendaftaran_mhs WHERE nim='249995003'").fetchone()[0]
        adm.post("/pendaftaran/proses.php", {"aksi": "setujui", "id": pid3, "kelas": "IK24-A"}, csrf_dari="/pendaftaran/index.php")
        m3 = con.execute("SELECT id FROM mahasiswa WHERE nim='249995003'").fetchone()
        cek(m3 is not None and con.execute("SELECT COUNT(*) FROM mahasiswa_wajah WHERE mahasiswa_id=?", (m3[0],)).fetchone()[0] == 0, "disetujui tanpa data wajah")
        set_cfg(dbfile, daftar_foto_wajib="1")

        # --- mode langsung dengan foto
        set_cfg(dbfile, daftar_perlu_acc="0")
        s, r = ajukan("249995004", fotos(b"WAJAH:D"), nama="Dedi Kurnia")
        cek(s == 200 and r.get("status") == "ok" and r.get("token") and "249995004" in ai.pengguna, "mode langsung: akun + wajah terdaftar (%s)" % r.get("status"))
        set_cfg(dbfile, daftar_perlu_acc="1", wajah_wajib="0")
        con.close()
    finally:
        ai.stop()
        shutil.rmtree(os.path.join(akar, "storage"), ignore_errors=True)


def uji_pair_otomatis(c, dbfile):
    """Panel menyambung ke layanan AI tanpa kunci diisi manual (GET /pair) dan memperbaiki kunci yang salah."""
    print("== Sambungan otomatis panel <-> layanan AI")
    ai = AiTiruan()
    try:
        con = sqlite3.connect(dbfile)

        def kunci_db():
            r = con.execute("SELECT nilai FROM konfigurasi WHERE kunci='ai_api_key'").fetchone()
            return r[0] if r else ""

        sa = Klien(c.base)
        cek(sa.login("superadmin", "SuperAdmin@123", "superadmin"), "login superadmin (pair)")

        # 1. Kunci kosong + layanan mode otomatis -> panel mengambil sendiri
        set_cfg(dbfile, ai_url=ai.url, ai_api_key="", wajah_wajib="1")
        ai.pair_aktif = True
        _, t = sa.html("/superadmin/konfigurasi.php")
        cek("tersambung otomatis" in t, "kunci kosong -> status 'tersambung otomatis'")
        cek(kunci_db() == AiTiruan.KUNCI, "kunci hasil pairing disimpan di Konfigurasi (%r)" % kunci_db())
        h = ai.pair_header[-1] if ai.pair_header else {}
        cek("x-api-key" not in h and "origin" not in h and "referer" not in h, "permintaan /pair tanpa X-API-Key/Origin (%s)" % sorted(h))
        _, t = sa.html("/superadmin/dashboard.php")
        cek("Aktif" in t and "Kunci ditolak" not in t, "dashboard: layanan AI Aktif")
        n = len(ai.pair_header)
        _, t = sa.html("/superadmin/konfigurasi.php")
        cek("tersambung otomatis" not in t and "Layanan AI aktif di" in t and len(ai.pair_header) == n, "kunci sudah benar -> tidak pairing lagi")

        # 2. Kunci tersimpan salah (mis. layanan dibuat ulang) -> diperbaiki sendiri
        set_cfg(dbfile, ai_api_key="kunci-lama-salah")
        _, t = sa.html("/superadmin/konfigurasi.php")
        cek(kunci_db() == AiTiruan.KUNCI and "Layanan AI aktif di" in t, "kunci salah diganti otomatis (%r)" % kunci_db())

        # 3. Alur nyata: pendaftaran dengan foto memicu 401 -> pairing -> ulang otomatis
        set_cfg(dbfile, ai_api_key="salah-lagi", daftar_perlu_acc="1", daftar_foto_wajib="1", daftar_terbuka="1",
                email_domain_diizinkan="", email_cek_mx="0")
        con.execute("DELETE FROM pendaftaran_mhs")
        con.commit()
        api = Klien(c.base)
        d = {"nim": "249996001", "nama": "Budi Santoso", "kelas": "IK24-A", "email": "p6001@contoh.ac.id", "password": "Rahasia123", "perangkat": "HP uji"}
        d.update(fotos(b"WAJAH:A"))
        s, r = api._mp("/api/mhs/daftar.php", d, {})
        cek(s in (200, 201) and r.get("status") == "menunggu_persetujuan", "daftar dengan kunci salah tetap berhasil lewat pairing (%s %s)" % (s, r))
        cek(kunci_db() == AiTiruan.KUNCI, "kunci diperbaiki saat permintaan daftar")

        # 4. Layanan mode manual (tanpa /pair): kunci salah tidak diubah, pesan jelas
        ai.pair_aktif = False
        set_cfg(dbfile, ai_api_key="kunci-ketikan-manual")
        _, t = sa.html("/superadmin/konfigurasi.php")
        cek("menolak API key" in t and kunci_db() == "kunci-ketikan-manual", "mode manual: kunci ditolak dilaporkan, tidak ditimpa")
        _, t = sa.html("/superadmin/dashboard.php")
        cek("Kunci ditolak" in t, "dashboard menampilkan 'Kunci ditolak'")

        # 5. Layanan mati
        set_cfg(dbfile, ai_url="http://127.0.0.1:1", ai_api_key="")
        _, t = sa.html("/superadmin/konfigurasi.php")
        cek("tidak terjangkau" in t and "jalankan_ai.bat" in t, "layanan mati -> pesan arahan jalankan_ai.bat")
    finally:
        ai.stop()
        set_cfg(dbfile, wajah_wajib="0", ai_url="", ai_api_key="", daftar_perlu_acc="0")


def uji_lama(c, dbfile):
    """Database versi lama: migrasi otomatis, data lama selamat, semua halaman & API jalan."""
    print("== Migrasi database lama")
    cek(c.login("admin", "Admin@12345", "admin"), "login admin (db lama)")
    con = sqlite3.connect(dbfile)
    tabel = {r[0] for r in con.execute("SELECT name FROM sqlite_master WHERE type='table'")}
    cek({"prodi", "kelas", "matakuliah", "matakuliah_kelas"} <= tabel, "tabel baru dibuat oleh migrasi")
    kol = {r[1] for r in con.execute("PRAGMA table_info(presensi)")}
    cek({"sesi_id", "lat", "lng", "alamat"} <= kol, "kolom lokasi + sesi_id ditambahkan")
    cek(con.execute("SELECT COUNT(*) FROM presensi WHERE transaction_id='legacy-0001'").fetchone()[0] == 1, "absensi lama tidak hilang")
    cek(con.execute("SELECT COUNT(*) FROM kelas").fetchone()[0] >= 1, "kelas diisi dari data mahasiswa lama")
    for hal in ["dashboard", "prodi", "kelas", "matakuliah", "mahasiswa", "sesi", "absensi", "rekap"]:
        s_, t = c.html("/admin/%s.php" % hal)
        cek(s_ == 200 and bersih(t), "halaman admin/%s.php pada db lama" % hal)
    s_, b, h = c.req("/admin/ekspor.php?jenis=absensi&format=xlsx")
    cek(s_ == 200 and zipfile.ZipFile(io.BytesIO(b)).testzip() is None, "xlsx db lama")
    nim = con.execute("SELECT nim FROM mahasiswa ORDER BY id LIMIT 1").fetchone()[0]
    con.close()
    api = Klien(c.base)
    s_, r = api.api("/api/mhs/login.php", {"nim": nim, "password": nim})
    cek(r.get("status") == "ok", "login mahasiswa db lama (%s)" % r.get("status"))
    s_, r = api.api("/api/mhs/matakuliah.php", token=r.get("token", ""))
    cek(s_ == 200, "API matakuliah db lama")


def skenario(nama, siapkan, uji=None):
    global GAGAL
    print("\n##### Skenario %s" % nama)
    tmp = tempfile.mkdtemp()
    dbfile = os.path.join(tmp, "uji.sqlite")
    os.environ["DBFILE"] = dbfile
    os.environ["PRESENSI_MAIL_DIR"] = os.path.join(tmp, "mail")
    if siapkan(dbfile) is False:
        print("  dilewati (set DB_LAMA_SQL=/path/database_lama.sql untuk menguji migrasi database lama)")
        return
    p, base = jalankan_server(dbfile)
    try:
        c = Klien(base)
        if uji:
            uji(c, dbfile)
            return
        hari = uji_panel(c, None)
        api = Klien(base)
        set_cfg(dbfile, wajah_wajib="0", daftar_perlu_acc="0")   # uji_api memeriksa alur dasar tanpa wajah dan tanpa persetujuan
        uji_api(api, hari)
        uji_wajah(c, dbfile, hari)
        uji_jurusan_wilayah(c, dbfile, hari)
        uji_v4(c, api, dbfile, hari)
        uji_alpa_ekspor_backup(c, dbfile)
        uji_pendaftaran(c, dbfile)
        uji_daftar_foto(c, dbfile)
        uji_pair_otomatis(c, dbfile)
    finally:
        p.terminate()
        shutil.rmtree(tmp, ignore_errors=True)


if __name__ == "__main__":
    skenario("A: database baru", siapkan_baru)

    def lama(dbfile):
        ok = siapkan_lama(dbfile)
        if ok:
            # migrasi lama: login pertama memicu migrasi; pastikan data lama selamat
            pass
        return ok
    skenario("B: database lama dimigrasi", lama, uji_lama)
    print("\nLulus: %d  Gagal: %d" % (LULUS, len(GAGAL)))
    for g in GAGAL:
        print(" -", g)
    sys.exit(1 if GAGAL else 0)
