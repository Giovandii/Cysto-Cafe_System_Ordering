# Cysto Cafe — Sistem Pemesanan & Manajemen Kafe

Aplikasi web **Cysto Cafe** untuk pemesanan menu pelanggan berbasis **QR Code (Dine-In & Take Away)** yang terintegrasi dengan pengelolaan pesanan kasir, antrean dapur, manajemen stok/menu admin, dan pembayaran **QRIS Midtrans (Sandbox)**.

---

## Fitur Utama

### 1. Pelanggan (QR Menu)
- **Akses QR Meja & Take Away**: Mendukung parameter `?meja=<UUID_meja>` untuk Dine-In dan `?meja=takeaway` untuk Take Away (angka meja langsung seperti `?meja=8` ditolak otomatis).
- **Katalog Menu Responsif**: Filter kategori (*Semua, Makanan, Minuman, Snack*), pencarian menu, status stok habis, dan penyembunyian menu musiman/nonaktif.
- **Keranjang & Catatan Khusus**: Tambah item dengan pilihan catatan (*Ice/No Ice*, *Pedas/Tidak Pedas*, atau catatan manual) serta validasi stok.
- **Pembayaran**: Pilihan **Bayar ke Kasir (Tunai)** atau **QRIS (Midtrans Core API)** beserta pengecekan status pesanan.

### 2. Petugas (Portal Login Satu Pintu)
Login melalui `index.php` -> `admin/Login.php` dengan hak akses otomatis berdasarkan `role` di tabel `pengguna`:

- **Kasir**
  - **Urus Pesanan**: Melihat pesanan aktif (`menunggu_pembayaran` & `diproses`), input **Uang Diterima** (manual atau template nominal `10.000`, `20.000`, `50.000`, `100.000`), perhitungan **Kembalian** otomatis, serta pembaruan status (*Menunggu* / *Proses*).
  - **Riwayat Pesanan**: Melihat arsip pesanan (`selesai` & `batal`), pagination, popup detail transaksi, dan cetak struk.
- **Dapur**
  - **Urus Pesanan (Mode Dapur)**: Hanya menampilkan antrean pesanan berstatus `diproses` (nominal pembayaran dibekukan) untuk diubah menjadi `Selesai` melalui popup detail.
  - **Stok Item**: Mengelola jumlah stok menu.
- **Admin**
  - Seluruh akses Kasir & Dapur, ditambah:
  - **Kelola Item**: Tambah/edit item menu, upload gambar, deskripsi, serta tombol **Sembunyikan/Tampilkan Menu** sementara.
  - **Kelola Kasir** & **Rekap Pendapatan**.

---

## Teknologi yang Digunakan

- **Backend**: PHP (PDO PostgreSQL, cURL)
- **Database**: PostgreSQL
- **Frontend**: HTML, CSS, JavaScript (Vanilla)
- **Payment Gateway**: Midtrans Core API (QRIS Sandbox)
- **Deployment**: Konfigurasi tersedia di `zerops.yaml`

---

## Struktur Direktori

```text
├── index.php                 # Halaman awal portal petugas
├── zerops.yaml               # Konfigurasi deployment Zerops
├── admin/                    # Halaman dashboard Admin, Kasir, dan Dapur
│   ├── Login.php             # Portal login petugas
│   ├── logout.php            # Proses logout & clear cache
│   ├── UrusPesanan.php       # Kelola pesanan aktif
│   ├── RiwayatPesanan.php    # Arsip & cetak struk pesanan
│   ├── StokItem.php          # Kelola stok item
│   └── kelola_item.php       # CRUD menu & hide/show item
├── pelanggan/                # Halaman pemesanan pelanggan
│   ├── Menu.php              # Daftar menu (Dine-In / Take Away)
│   ├── keranjang.php         # Keranjang belanja
│   ├── ringkasan.php         # Ringkasan & pilih metode pembayaran
│   └── Pembayaran.php        # Instruksi tunai / QRIS Midtrans
├── includes/                 # Modul & helper bersama
│   ├── config.php            # Konfigurasi DB & Midtrans
│   ├── koneksi.php           # Koneksi PDO & handler update pesanan
│   ├── auth.php              # Proteksi sesi & anti-cache
│   ├── csrf.php              # Token CSRF
│   ├── helpers.php           # Sanitasi, label meja, validasi UUID, Midtrans API
│   ├── SideBar.php           # Navigasi dinamis sesuai role
│   └── detail_pesanan.php    # Render popup detail pesanan
├── api/                      # Endpoint webhook QRIS
├── assets/                   # CSS, JS, dan gambar menu
└── sql/                      # Skema tabel & data dummy PostgreSQL
```

---

## Cara Menjalankan di Lokal

1. **Siapkan Database PostgreSQL**
   - Buat database (misalnya `pbl_cafe`).
   - Jalankan file SQL di folder `sql/` secara berurutan:
     1. `sql/pengguna.sql`
     2. `sql/menu.sql`
     3. `sql/meja.sql`
     4. `sql/pesanan.sql`
     5. `sql/detail_pesanan.sql`
     6. `sql/transaksi.sql`
     7. `sql/datadummy.sql`
   - Pastikan kolom tambahan pada tabel `menu` dan `pesanan` tersedia:
     ```sql
     ALTER TABLE menu ADD COLUMN IF NOT EXISTS deskripsi TEXT;
     ALTER TABLE menu ADD COLUMN IF NOT EXISTS aktif BOOLEAN NOT NULL DEFAULT TRUE;
     ALTER TABLE pesanan ALTER COLUMN id_meja TYPE VARCHAR(50) USING id_meja::VARCHAR(50);
     ```

2. **Konfigurasi Koneksi**
   - Sesuaikan kredensial database dan `midtrans_server_key` di `includes/config.php` (atau environment variables saat deploy).

3. **Jalankan Server PHP**
   ```bash
   php -S localhost:8000
   ```

4. **Akses Aplikasi**
   - **Portal Petugas**: `http://localhost:8000/index.php`
   - **Menu Pelanggan (Contoh Meja 1)**: `http://localhost:8000/pelanggan/Menu.php?meja=c8a1b2c3-4d5e-4f6a-8b9c-1d2e3f4a5b01`
   - **Menu Pelanggan (Take Away)**: `http://localhost:8000/pelanggan/Menu.php?meja=takeaway`

---

## Akun Data Dummy

Berdasarkan `sql/datadummy.sql`:

| Role | Username | Password |
|---|---|---|
| Admin | `admin` | `admin123` |
| Kasir | `kasir1` / `dina` | `kasir123` |

Untuk menambahkan akun dapur:
```sql
INSERT INTO pengguna (username, password, role)
VALUES ('dapur1', 'dapur123', 'dapur')
ON CONFLICT (username) DO NOTHING;
```
