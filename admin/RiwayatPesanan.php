<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    // permintaan popup (fetch) cukup diberi kode 401, bukan redirect
    if (($_GET['fragment'] ?? '') === '1') { http_response_code(401); exit; }
    header('Location: Login.php');
    exit;
}

$active_menu = 'RiwayatPesanan';

require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/detail_pesanan.php';

// Isi popup dimuat lewat fetch: ?fragment=1&order_id=...
if (($_GET['fragment'] ?? '') === '1') {
    header('Content-Type: text/html; charset=UTF-8');
    $detail = ambil_detail_pesanan($pdo, (string)($_GET['order_id'] ?? ''));
    if ($detail === null) {
        http_response_code(404);
        echo '<p class="pop-error">Pesanan tidak ditemukan.</p>'
           . '<div class="pop-foot"><button type="button" class="pop-btn pop-btn-batal" data-tutup>Tutup</button></div>';
    } else {
        render_detail_pesanan($detail, 'riwayat');
    }
    exit;
}

// Filter Status dari tombol tab di atas
$filter_status = $_GET['status'] ?? 'semua';
$filter_waktu = $_GET['waktu'] ?? 'hari_ini';
$search_query = $_GET['q'] ?? '';
$search_by = $_GET['by'] ?? 'id';

// Susun Query Berdasarkan Filter
$sql = "
    SELECT p.id_pesanan, p.waktu_pesan, p.id_meja, p.total, p.status,
           COALESCE(t.metode, '-') AS metode, t.waktu_transaksi
    FROM pesanan p
    LEFT JOIN transaksi t ON p.id_pesanan = t.id_pesanan
    WHERE 1=1
";

$params = [];

if ($filter_status === 'terlayani') {
    $sql .= " AND LOWER(p.status) = 'selesai'";
} elseif ($filter_status === 'batal') {
    $sql .= " AND LOWER(p.status) = 'batal'";
}

$sql .= " ORDER BY p.waktu_pesan DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$history_orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Riwayat Pesanan - Cafe Menu</title>
    <!-- Memakai stylesheet dashboard yang sama -->
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/popup_detail.css">
</head>
<body class="dashboard-body">

    <div class="dashboard-layout">
        <!-- 1. Panggil Sidebar Modular (Otomatis menyesuaikan Admin / Kasir) -->
        <?php include __DIR__ . '/../includes/sidebar.php'; ?>

        <!-- 2. Konten Utama: Riwayat Pesanan -->
        <main class="dashboard-content">
            <div class="content-header">
                <h1 class="page-title">Riwayat Pesanan</h1>
                <p class="page-subtitle">Arsip data riwayat pesanan dan rekapan transaksi</p>
            </div>

            <!-- Panel Pembungkus Utama -->
            <div class="order-main-panel">

                <!-- Baris Filter 1: Filter Waktu & Tab Status (Semua, Terlayani, Batal) -->
                <div class="top-filter-row">
                    <!-- Dropdown Filter Waktu -->
                    <div class="time-filter-box">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                            <polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"></polygon>
                        </svg>
                        <span>Filter Waktu:</span>
                        <select onchange="location = this.value;">
                            <option value="?waktu=hari_ini&status=<?= e($filter_status) ?>" <?= $filter_waktu === 'hari_ini' ? 'selected' : '' ?>>Hari ini</option>
                            <option value="?waktu=kemarin&status=<?= e($filter_status) ?>" <?= $filter_waktu === 'kemarin' ? 'selected' : '' ?>>Kemarin</option>
                            <option value="?waktu=minggu_ini&status=<?= e($filter_status) ?>" <?= $filter_waktu === 'minggu_ini' ? 'selected' : '' ?>>Minggu ini</option>
                            <option value="?waktu=bulan_ini&status=<?= e($filter_status) ?>" <?= $filter_waktu === 'bulan_ini' ? 'selected' : '' ?>>Bulan ini</option>
                        </select>
                    </div>

                    <!-- Tombol Tab Status: Sesuai Figma [Semua] [Terlayani] [Batal] -->
                    <div class="status-tab-group">
                        <a href="?status=semua&waktu=<?= e($filter_waktu) ?>" class="btn-tab <?= $filter_status === 'semua' ? 'active' : '' ?>">Semua</a>
                        <a href="?status=terlayani&waktu=<?= e($filter_waktu) ?>" class="btn-tab <?= $filter_status === 'terlayani' ? 'active' : '' ?>">Terlayani</a>
                        <a href="?status=batal&waktu=<?= e($filter_waktu) ?>" class="btn-tab <?= $filter_status === 'batal' ? 'active' : '' ?>">Batal</a>
                    </div>
                </div>

                <!-- Baris Filter 2: Search Input & Cari Berdasarkan -->
                <div class="filter-bar" style="margin-bottom: 20px;">
                    <div class="search-group">
                        <div class="search-input-box">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="11" cy="11" r="8"></circle>
                                <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                            </svg>
                            <input type="text" placeholder="Cari arsip pesanan..." value="<?= e($search_query) ?>">
                        </div>
                        <div class="select-search-by">
                            <span>Cari Berdasarkan:</span>
                            <select>
                                <option value="id" <?= $search_by === 'id' ? 'selected' : '' ?>>ID Pesanan</option>
                                <option value="meja" <?= $search_by === 'meja' ? 'selected' : '' ?>>Nomor Meja</option>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- Tabel Data Riwayat Pesanan -->
                <div class="table-responsive">
                    <table class="order-table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Waktu Pesan</th>
                                <th>Meja</th>
                                <th>Payment</th>
                                <th>Total</th>
                                <th>Status</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
    <?php if (empty($history_orders)): ?>
        <tr>
            <td colspan="7" style="text-align: center; padding: 20px;">Tidak ada riwayat transaksi yang ditemukan.</td>
        </tr>
    <?php else: ?>
        <?php foreach ($history_orders as $h): ?>
            <?php
                $is_selesai = strtolower($h['status']) === 'selesai';
                $badge_class = $is_selesai ? 'badge-success' : 'badge-danger';
                $label = $is_selesai ? 'Terlayani' : 'Batal';
            ?>
            <tr>
                <td class="fw-bold"><?= e($h['id_pesanan']) ?></td>
                <td><?= date('d-m-Y, H:i:s', strtotime($h['waktu_pesan'])) ?></td>
                <td>Meja <?= e($h['id_meja']) ?></td>
                <td><?= strtoupper(e($h['metode'])) ?></td>
                <td class="fw-bold">Rp<?= number_format($h['total'], 0, ',', '.') ?></td>
                <td><span class="badge <?= $badge_class ?>"><?= $label ?></span></td>
                <td class="action-btns">
                    <!-- Detail membuka popup -->
                    <a href="?order_id=<?= urlencode($h['id_pesanan']) ?>&status=<?= e($filter_status) ?>"
                       data-detail="<?= e($h['id_pesanan']) ?>"
                       class="btn-action btn-detail" style="text-decoration:none;">Detail</a>
                    <?php if ($is_selesai): ?>
                        <!-- Cetak membuka popup detail pesanan ini lalu mencetaknya -->
                        <button type="button" class="btn-action"
                                data-detail="<?= e($h['id_pesanan']) ?>" data-cetak="1">Cetak</button>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    <?php endif; ?>
</tbody>
                    </table>
                </div>

            </div>
        </main>
    </div>

    <!-- POPUP DETAIL PESANAN (isi dimuat lewat fetch) -->
    <dialog class="pop-detail" id="dlg-detail" aria-label="Detail pesanan">
        <div id="detail-isi"></div>
    </dialog>

    <script src="../assets/js/popup_detail.js"></script>
</body>
</html>
