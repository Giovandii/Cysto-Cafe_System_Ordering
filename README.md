# Cysto Cafe — System Ordering

Sistem pemesanan kafe berbasis web (*self-service QR ordering*) dan manajemen operasional kasir, dapur, serta admin untuk **Cysto Cafe** (Proyek PBL).

---

## Fitur Utama

### 1. Pelanggan (*Self-Service* via QR Meja)
- **Akses Berbasis Meja / Take Away**: Validasi parameter meja dari QR Code (`?meja=<uuid>` atau Take Away) pada [`pelanggan/menu.php`](pelanggan/menu.php) dengan pembersihan keranjang otomatis saat berpindah meja.
- **Katalog Menu & Filter**: Pencarian menu serta filter kategori (`Semua`, `Makanan`, `Minuman`, `Snack`).
- **Catatan Khusus per Porsi**: Pelanggan dapat menambahkan catatan berbeda pada item yang sama tanpa saling menimpa di keranjang.
- **Keranjang & Ringkasan Pesanan**: Pengelolaan kuantitas item di [`pelanggan/keranjang.php`](pelanggan/keranjang.php) dan konfirmasi pesanan beserta pemilihan metode pembayaran di [`pelanggan/ringkasan.php`](pelanggan/ringkasan.php).
- **Pembayaran & Pelacakan Realtime**:
  - Pembayaran **Tunai (Bayar ke Kasir)** atau **QRIS (Midtrans Core API Sandbox)** pada [`pelanggan/order-detail.php`](pelanggan/order-detail.php).
  - Pembaruan status pesanan otomatis (*live polling* setiap 3 detik) dari `menunggu_pembayaran` &rarr; `diproses` &rarr; `selesai`.
  - Riwayat status pesanan per meja dalam 10 jam terakhir di [`pelanggan/status-pesanan.php`](pelanggan/status-pesanan.php).

### 2. Petugas (Admin, Kasir, dan Dapur)
Akses portal petugas melalui [`index.php`](index.php) &rarr; [`admin/login.php`](admin/login.php), dengan hak akses sidebar berbasis role ([`includes/sidebar.php`](includes/sidebar.php)):
- **Urus Pesanan** (`admin`, `kasir`, `dapur`): Memantau pesanan masuk, melihat detail item dan catatan, serta memperbarui status pesanan & transaksi ([`admin/urus-pesanan.php`](admin/urus-pesanan.php)).
- **Riwayat Pesanan** (`admin`, `kasir`): Melihat rekap pesanan yang telah selesai atau dibatalkan ([`admin/riwayat-pesanan.php`](admin/riwayat-pesanan.php)).
- **Stok Item** (`admin`, `dapur`): Mengelola ketersediaan stok menu ([`admin/stok-item.php`](admin/stok-item.php)).
- **Kelola Item** (`admin`): CRUD daftar menu kafe ([`admin/kelola-item.php`](admin/kelola-item.php)).
- **Kelola Kasir** (`admin`): Manajemen akun petugas/kasir ([`admin/kelola-kasir.php`](admin/kelola-kasir.php)).
- **Pendapatan** (`admin`): Laporan pendapatan kafe ([`admin/pendapatan.php`](admin/pendapatan.php)).

### 3. Integrasi API / Webhook
- [`api/webhook_qris.php`](api/webhook_qris.php): *Webhook listener* untuk menerima notifikasi pembayaran QRIS berdasarkan kecocokan nominal dan memperbarui status pesanan menjadi `diproses` serta mencatat transaksi.

---

## Teknologi yang Digunakan

- **Backend**: PHP Native (kompatibel dengan PHP 8.3) + PDO PostgreSQL
- **Database**: PostgreSQL
- **Frontend**: HTML5, CSS3, Vanilla JavaScript (Fetch API / AJAX Polling)
- **Payment Gateway**: Midtrans Core API (QRIS Sandbox)
- **Deployment**: Zerops (`zerops.yml` dengan `php@8.3` / `php-nginx@8.3`)

---

## Struktur Direktori

```text
Cysto-Cafe_System_Ordering/
├── admin/                  # Halaman portal Admin, Kasir, dan Dapur
│   ├── login.php
│   ├── logout.php
│   ├── urus-pesanan.php
│   ├── riwayat-pesanan.php
│   ├── stok-item.php
│   ├── kelola-item.php
│   ├── kelola-kasir.php
│   └── pendapatan.php
├── api/                    # Endpoint webhook / integrasi eksternal
│   └── webhook_qris.php
├── assets/                 # File CSS, font, dan gambar menu
├── includes/               # Konfigurasi, koneksi DB, auth, CSRF, helper, sidebar
│   ├── config.php
│   ├── koneksi.php
│   ├── helpers.php
│   ├── auth.php
│   ├── csrf.php
│   ├── sidebar.php
│   ├── detail-pesanan.php
│   └── tampilan-pesanan.php
├── laporan/                # Direktori laporan
├── pelanggan/              # Antarmuka pemesanan self-service pelanggan
│   ├── menu.php
│   ├── keranjang.php
│   ├── ringkasan.php
│   ├── order-detail.php
│   ├── status-pesanan.php
│   └── pembayaran.php      # Redirect ke order-detail.php
├── sql/                    # Skema tabel, migrasi, dan data dummy PostgreSQL
│   ├── skema.sql
│   ├── migrasi-meja.sql
│   └── datadummy.sql
├── index.php               # Halaman beranda portal petugas
└── zerops.yml              # Konfigurasi deployment Zerops
```

---

## Struktur Database (PostgreSQL)

Skema utama berada di [`sql/skema.sql`](sql/skema.sql):
1. `menu` — Master data menu (`food`, `drink`, `snack`), harga, stok, gambar, deskripsi, status aktif.
2. `pengguna` — Akun petugas beserta `role` (`admin`, `kasir`, `dapur`).
3. `pesanan` — Header pesanan pelanggan (`id_pesanan`, `waktu_pesan`, `id_meja`, `total`, `status`).
4. `detail_pesanan` — Rincian item per pesanan beserta `catatan`.
5. `transaksi` — Catatan pembayaran (`Cash` / `QRIS`), nominal bayar, kembalian, dan kasir yang memproses.

Tersedia juga skrip [`sql/migrasi-meja.sql`](sql/migrasi-meja.sql) untuk penyesuaian tipe kolom `id_meja` serta *materialized views* (`mv_status_pesanan_meja`, `mv_detail_pesanan_lengkap`, `mv_status_pesanan_id`).

---

## Cara Menjalankan Secara Lokal

### 1. Prasyarat
- PHP 8.x (dengan ekstensi `pdo_pgsql` dan `curl` aktif)
- PostgreSQL

### 2. Setup Database
1. Buat database baru di PostgreSQL (default: `pbl_cafe`).
2. Jalankan skrip SQL secara berurutan:
   - `sql/skema.sql`
   - `sql/migrasi-meja.sql` *(opsional/jika migrasi UUID meja diperlukan)*
   - `sql/datadummy.sql` *(untuk data awal menu dan akun petugas)*

### 3. Konfigurasi Aplikasi
Buka [`includes/config.php`](includes/config.php) dan sesuaikan koneksi PostgreSQL (atau atur melalui *environment variables* `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`) serta kredensial Midtrans Sandbox (`midtrans_server_key`, `midtrans_client_key`).

> **Catatan Keamanan:** Jangan mengunggah kredensial database produksi atau *Server Key* Midtrans asli ke repositori publik.

### 4. Jalankan Server Lokal
```bash
php -S localhost:8000
```
- **Portal Petugas**: `http://localhost:8000/index.php` (atau `http://localhost:8000/admin/login.php`)
- **Halaman Pelanggan**: `http://localhost:8000/pelanggan/menu.php?meja=<id_meja>`

---

## Akun Uji Coba Default (`sql/datadummy.sql`)

| Role | Username | Password |
| :--- | :--- | :--- |
| Admin | `admin` | `admin123` |
| Kasir | `kasir1` / `dina` | `kasir123` |
| Dapur | `dapur1` | `dapur123` |

---

## Deployment (Zerops)

Repositori ini sudah menyertakan [`zerops.yml`](zerops.yml) untuk menjalankan aplikasi di atas `php-nginx@8.3` dengan injeksi variabel lingkungan database PostgreSQL otomatis (`DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`).
