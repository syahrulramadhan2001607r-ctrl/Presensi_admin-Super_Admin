# syntax=docker/dockerfile:1
# =============================================================================
# Presensi Terpadu: satu Dockerfile, dua target image.
#   docker build --target admin -t presensi-admin .   # panel admin PHP + Apache
#   docker build --target ai    -t presensi-ai    .   # layanan AI wajah (FastAPI)
# Dipakai lewat docker-compose.yml (konteks build = folder root repo ini).
# Aplikasi Flutter (aplikasi_mahasiswa) tidak dibuat di Docker: build APK di mesin dev.
# =============================================================================

# -----------------------------------------------------------------------------
# Target 1: panel admin (PHP 8.2 + Apache, koneksi MySQL/MariaDB)
# -----------------------------------------------------------------------------
FROM php:8.2-apache AS admin

# pdo_mysql wajib. curl, mbstring, openssl sudah ada di image resmi php.
RUN docker-php-ext-install -j"$(nproc)" pdo_mysql \
    && a2enmod rewrite headers

# .htaccess proyek (blokir config/includes, teruskan header Authorization) butuh AllowOverride All.
# Alamat root diarahkan ke /presensi_admin/ supaya BASE_URL terdeteksi sama seperti di XAMPP.
RUN { \
      echo '<Directory /var/www/html>'; \
      echo '    AllowOverride All'; \
      echo '    Require all granted'; \
      echo '</Directory>'; \
      echo 'RedirectMatch ^/$ /presensi_admin/'; \
      echo 'ServerTokens Prod'; \
      echo 'ServerSignature Off'; \
    } > /etc/apache2/conf-available/presensi.conf \
    && a2enconf presensi

# Upload foto wajah (5 foto, maks. 6 MB per foto) dan zona waktu institusi.
RUN { \
      echo 'upload_max_filesize = 16M'; \
      echo 'post_max_size = 64M'; \
      echo 'memory_limit = 256M'; \
      echo 'date.timezone = Asia/Jakarta'; \
      echo 'expose_php = Off'; \
    } > /usr/local/etc/php/conf.d/presensi.ini

# Folder harus bernama presensi_admin: aplikasi Android memanggil http://HOST/presensi_admin/api/mhs/*
WORKDIR /var/www/html/presensi_admin
COPY presensi_admin/ ./

# config.php tidak ikut image (lihat .dockerignore). Dibuat dari config.example.php lalu dibaca dari
# variabel lingkungan, jadi tidak ada password yang tertulis di image. Build gagal bila pola tidak cocok.
RUN cp config/config.example.php config/config.php \
    && sed -i \
        -e "s#define('DB_HOST', '[^']*');#define('DB_HOST', getenv('DB_HOST') ?: 'localhost');#" \
        -e "s#define('DB_NAME', '[^']*');#define('DB_NAME', getenv('DB_NAME') ?: 'presensi_wajah');#" \
        -e "s#define('DB_USER', '[^']*');#define('DB_USER', getenv('DB_USER') ?: 'root');#" \
        -e "s#define('DB_PASS', '[^']*');#define('DB_PASS', getenv('DB_PASS') ?: '');#" \
        -e "s#define('APP_DEBUG', [a-z]*);#define('APP_DEBUG', filter_var(getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOLEAN));#" \
        config/config.php \
    && grep -q "getenv('DB_HOST')" config/config.php \
    && grep -q "getenv('DB_NAME')" config/config.php \
    && grep -q "getenv('DB_USER')" config/config.php \
    && grep -q "getenv('DB_PASS')" config/config.php \
    && grep -q "getenv('APP_DEBUG')" config/config.php

# storage/ = foto pendaftaran sementara (dibuat panel, harus bisa ditulis www-data). Dipasang sebagai volume.
RUN mkdir -p storage && chown -R www-data:www-data storage

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD ["php", "-r", "exit(@file_get_contents('http://127.0.0.1/presensi_admin/api/mhs/ping.php') === false ? 1 : 0);"]

# -----------------------------------------------------------------------------
# Target 2: layanan AI pengenalan wajah (Python 3.11 + FastAPI + DeepFace)
# -----------------------------------------------------------------------------
FROM python:3.11-slim AS ai

ENV PYTHONUNBUFFERED=1 \
    PYTHONDONTWRITEBYTECODE=1 \
    PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1 \
    TF_CPP_MIN_LOG_LEVEL=2 \
    TF_USE_LEGACY_KERAS=1 \
    DATA_DIR=/data

# opencv-python (bukan headless) butuh libGL dan glib.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libgl1 libglib2.0-0 \
    && rm -rf /var/lib/apt/lists/*

# Jalan sebagai user biasa. /data = SQLite embedding wajah, ~/.deepface = bobot model (diunduh sekali).
RUN useradd --create-home --uid 10001 app \
    && mkdir -p /data /home/app/.deepface \
    && chown -R app:app /data /home/app

WORKDIR /app/backend

# Pasang dependensi lebih dulu supaya layer ini ter-cache (paket TensorFlow besar, 5 sampai 15 menit).
COPY layanan_ai/backend/requirements.txt ./
RUN pip install -r requirements.txt

# main.py menyajikan ../web (halaman kiosk lama), jadi struktur /app/backend + /app/web dipertahankan.
COPY --chown=app:app layanan_ai/backend/ ./
COPY --chown=app:app layanan_ai/web/ /app/web/

USER app
EXPOSE 8000

# Peluncuran pertama mengunduh model (butuh internet), makanya start-period panjang.
HEALTHCHECK --interval=30s --timeout=10s --start-period=300s --retries=5 \
    CMD ["python", "-c", "import urllib.request,sys; sys.exit(0 if urllib.request.urlopen('http://127.0.0.1:8000/health', timeout=5).status == 200 else 1)"]

# 0.0.0.0 hanya di dalam jaringan Docker; port 8000 tidak dipublikasikan ke host (lihat docker-compose.yml).
# Jangan pakai --workers > 1: model dimuat per proses dan memori membengkak.
CMD ["uvicorn", "main:app", "--host", "0.0.0.0", "--port", "8000"]
