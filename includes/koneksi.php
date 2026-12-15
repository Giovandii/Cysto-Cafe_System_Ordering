<?php
$config = require __DIR__ . '/config.php';

try {
    $pdo = new PDO(
        "pgsql:host={$config['db_host']};port={$config['db_port']};dbname={$config['db_name']}",
        $config['db_user'],
        $config['db_pass']
    );
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Koneksi database gagal: " . $e->getMessage());
}

// PROSES UPDATE STATUS PESANAN OLEH KASIR/ADMIN
// PROSES UPDATE STATUS PESANAN OLEH KASIR/ADMIN/DAPUR
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_order') {
    $id_pesanan   = trim((string)($_POST['id_pesanan'] ?? ''));
    $status_baru  = trim((string)($_POST['status'] ?? ''));
    $metode_bayar = trim((string)($_POST['metode'] ?? '')) ?: 'tunai';
    $role_user    = strtolower($_SESSION['role'] ?? 'kasir');
    $kasir_user   = $_SESSION['username'] ?? 'kasir1';

    if (!empty($id_pesanan)) {
        // Ambil metode pembayaran asli & total pesanan
        $stmt_curr = $pdo->prepare("SELECT metode FROM transaksi WHERE id_pesanan = :id");
        $stmt_curr->execute([':id' => $id_pesanan]);
        $existing_metode = $stmt_curr->fetchColumn();
        if ($existing_metode) {
            $metode_bayar = $existing_metode;
        }

        $stmt_cek = $pdo->prepare("SELECT total FROM pesanan WHERE id_pesanan = :id");
        $stmt_cek->execute([':id' => $id_pesanan]);
        $total_bayar = (float)($stmt_cek->fetchColumn() ?: 0);

        // Validasi SEBELUM update: status wajib terisi & masuk whitelist role.
        // Tanpa ini status '' lolos ke DB dan pesanan hilang dari semua tabel
        // (urus-pesanan hanya menampilkan menunggu_pembayaran/menunggu/diproses, riwayat hanya selesai).
        $whitelist_status = [
            'dapur' => ['diproses', 'selesai'],
            'admin' => ['menunggu_pembayaran', 'diproses', 'selesai'],
        ];
        $status_diizinkan = $whitelist_status[$role_user] ?? ['menunggu_pembayaran', 'diproses'];
        if (!in_array($status_baru, $status_diizinkan, true)) {
            header("Location: urus-pesanan.php?order_id=" . urlencode($id_pesanan) . "&pesan=gagal");
            exit;
        }

        // Cash (non-dapur, non-QRIS): uang diterima wajib diisi dan >= total.
        // QRIS otomatis sebesar total; dapur tidak mengubah uang.
        if ($role_user !== 'dapur' && strtolower($metode_bayar) !== 'qris') {
            $raw_terbayar_validasi = preg_replace('/[^0-9]/', '', (string)($_POST['terbayar'] ?? ''));
            if ($raw_terbayar_validasi === '' || (float)$raw_terbayar_validasi < $total_bayar) {
                header("Location: urus-pesanan.php?order_id=" . urlencode($id_pesanan) . "&pesan=gagal");
                exit;
            }
        }

        // 1. Update status di tabel pesanan
        $stmt_up = $pdo->prepare("UPDATE pesanan SET status = :status WHERE id_pesanan = :id");
        $stmt_up->execute([':status' => $status_baru, ':id' => $id_pesanan]);

        // 2. Simpan uang diterima & kembalian (hanya boleh diubah oleh kasir/admin, dapur dibekukan)
        if ($role_user !== 'dapur' && isset($_POST['terbayar']) && $_POST['terbayar'] !== '') {
            $raw_terbayar = preg_replace('/[^0-9]/', '', (string)$_POST['terbayar']);
            $terbayar = $raw_terbayar !== '' ? (float)$raw_terbayar : $total_bayar;
            if (strtolower($metode_bayar) === 'qris') {
                $terbayar = $total_bayar;
            }
            $kembali = max(0, $terbayar - $total_bayar);

            $id_trx = 'TRX-' . time();
            $stmt_trx = $pdo->prepare("
                INSERT INTO transaksi (id_transaksi, id_pesanan, total_bayar, metode, terbayar, kembali, kasir_username)
                VALUES (:id_trx, :id_pesanan, :total, :metode, :terbayar, :kembali, :kasir)
                ON CONFLICT (id_pesanan) DO UPDATE 
                SET total_bayar = EXCLUDED.total_bayar,
                    terbayar    = EXCLUDED.terbayar,
                    kembali     = EXCLUDED.kembali,
                    kasir_username = EXCLUDED.kasir_username
            ");
            $stmt_trx->execute([
                ':id_trx'     => $id_trx,
                ':id_pesanan' => $id_pesanan,
                ':total'      => $total_bayar,
                ':metode'     => $metode_bayar,
                ':terbayar'   => $terbayar,
                ':kembali'    => $kembali,
                ':kasir'      => $kasir_user
            ]);
        } elseif ($status_baru === 'selesai') {
            // Jika belum ada record transaksi saat selesai (misal langsung dari dapur), buat default tanpa menimpa yg sudah ada
            $id_trx = 'TRX-' . time();
            $stmt_trx = $pdo->prepare("
                INSERT INTO transaksi (id_transaksi, id_pesanan, total_bayar, metode, terbayar, kembali, kasir_username)
                VALUES (:id_trx, :id_pesanan, :total, :metode, :total, 0, :kasir)
                ON CONFLICT (id_pesanan) DO NOTHING
            ");
            $stmt_trx->execute([
                ':id_trx'     => $id_trx,
                ':id_pesanan' => $id_pesanan,
                ':total'      => $total_bayar,
                ':metode'     => $metode_bayar,
                ':kasir'      => $kasir_user
            ]);
        }

        header("Location: urus-pesanan.php?order_id=" . urlencode($id_pesanan) . "&pesan=sukses");
        exit;
    }
}