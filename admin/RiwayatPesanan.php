<?php
require_once __DIR__ . '/../includes/auth.php';

$active_menu = 'riwayat_pesanan';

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

$per_page = 10;
$page = max(1, (int)($_GET['page'] ?? 1));

// Susun klausa WHERE
// Whitelist nilai filter
$pilihan_status = ['semua', 'terlayani'];
$pilihan_waktu  = ['hari_ini', 'kemarin', 'minggu_ini', 'bulan_ini', 'semua'];
if (!in_array($filter_status, $pilihan_status, true)) $filter_status = 'semua';
if (!in_array($filter_waktu, $pilihan_waktu, true))   $filter_waktu  = 'hari_ini';

// Susun klausa WHERE
$sql_where = " WHERE 1=1";
$params = [];

if ($filter_status === 'terlayani') {
    $sql_where .= " AND LOWER(p.status) = 'selesai'";
}

// Rentang waktu [mulai, akhir) dalam zona waktu kafe
$tz       = new DateTimeZone('Asia/Jakarta');
$hari_ini = new DateTimeImmutable('today', $tz);   // 00:00:00 hari ini
$mulai = $akhir = null;

switch ($filter_waktu) {
    case 'hari_ini':
        $mulai = $hari_ini;
        $akhir = $hari_ini->modify('+1 day');
        break;
    case 'kemarin':
        $mulai = $hari_ini->modify('-1 day');
        $akhir = $hari_ini;
        break;
    case 'minggu_ini': // Senin s.d. Minggu
        $mulai = $hari_ini->modify('monday this week');
        $akhir = $mulai->modify('+7 days');
        break;
    case 'bulan_ini':
        $mulai = $hari_ini->modify('first day of this month');
        $akhir = $mulai->modify('first day of next month');
        break;
    // 'semua' -> tanpa batas waktu
}

if ($mulai !== null) {
    $sql_where .= " AND p.waktu_pesan >= :mulai AND p.waktu_pesan < :akhir";
    $params[':mulai'] = $mulai->format('Y-m-d H:i:s');
    $params[':akhir'] = $akhir->format('Y-m-d H:i:s');
}

// Filter pencarian berdasarkan ID Pesanan atau Nomor Meja
if ($search_query !== '') {
    if ($search_by === 'id') {
        $sql_where .= " AND p.id_pesanan ILIKE :search";
        $params[':search'] = '%' . trim($search_query) . '%';
    } elseif ($search_by === 'meja') {
        $sql_where .= " AND CAST(p.id_meja AS TEXT) ILIKE :search";
        $params[':search'] = '%' . trim($search_query) . '%';
    }
}

// Hitung total baris untuk pagination
$stmt_count = $pdo->prepare(
    "SELECT COUNT(*) FROM pesanan p LEFT JOIN transaksi t ON p.id_pesanan = t.id_pesanan" . $sql_where
);
$stmt_count->execute($params);
$total_rows = (int)$stmt_count->fetchColumn();
$total_pages = max(1, (int)ceil($total_rows / $per_page));
$page = min($page, $total_pages);
$offset = ($page - 1) * $per_page;
$baris_awal = ($total_rows === 0) ? 0 : $offset + 1;
$baris_akhir = min($offset + $per_page, $total_rows);

// Daftar nomor halaman dengan windowing: 1 ... 4 5 [6] 7 8 ... 20
$daftar_halaman = [];
for ($i = 1; $i <= $total_pages; $i++) {
    if ($i === 1 || $i === $total_pages || abs($i - $page) <= 1) {
        $daftar_halaman[] = $i;
    } elseif (end($daftar_halaman) !== '...') {
        $daftar_halaman[] = '...';
    }
}

$params_nav = [
    'status' => $filter_status,
    'waktu'  => $filter_waktu,
    'q'      => $search_query,
    'by'     => $search_by
];

// Susun Query Berdasarkan Filter + Pagination
$sql = "
    SELECT p.id_pesanan, p.waktu_pesan, p.id_meja, p.total, p.status,
           COALESCE(t.metode, '-') AS metode, t.waktu_transaksi
    FROM pesanan p
    LEFT JOIN transaksi t ON p.id_pesanan = t.id_pesanan
" . $sql_where . "
    ORDER BY p.waktu_pesan DESC
    LIMIT " . (int)$per_page . " OFFSET " . (int)$offset;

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
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:ital,wght@0,300;0,400;0,500;0,600;0,700;0,800;1,400;1,600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/font.css">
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
                    </div>
                </div>

                <!-- Baris Filter 2: Search Input & Cari Berdasarkan -->
                <div class="filter-bar" style="margin-bottom: 20px;">
                    <form method="GET" class="search-group">
                        <input type="hidden" name="status" value="<?= e($filter_status) ?>">
                        <input type="hidden" name="waktu" value="<?= e($filter_waktu) ?>">
                        <div class="search-input-box">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="11" cy="11" r="8"></circle>
                                <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                            </svg>
                            <input type="text" name="q" placeholder="Cari arsip pesanan..." value="<?= e($search_query) ?>">
                        </div>
                        <div class="select-search-by">
                            <span>Cari Berdasarkan:</span>
                            <select name="by" onchange="this.form.submit()">
                                <option value="id" <?= $search_by === 'id' ? 'selected' : '' ?>>ID Pesanan</option>
                                <option value="meja" <?= $search_by === 'meja' ? 'selected' : '' ?>>Nomor Meja</option>
                            </select>
                        </div>
                    </form>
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
                <td><?= e(label_meja($h['id_meja'])) ?></td>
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

                <!-- PAGINATION -->
                <?php if ($total_rows > 0): ?>
                    <div class="pagination-bar">
                        <span class="pagination-info">
                            Menampilkan <?= $baris_awal ?>&ndash;<?= $baris_akhir ?> dari <?= $total_rows ?> riwayat
                        </span>
                        <nav class="pagination">
                            <?php if ($page > 1): ?>
                                <a class="page-btn" href="?<?= e(http_build_query(array_merge($params_nav, ['page' => $page - 1]))) ?>">&lsaquo; Sebelumnya</a>
                            <?php else: ?>
                                <span class="page-btn is-disabled">&lsaquo; Sebelumnya</span>
                            <?php endif; ?>

                            <?php foreach ($daftar_halaman as $h): ?>
                                <?php if ($h === '...'): ?>
                                    <span class="page-dots">&hellip;</span>
                                <?php elseif ($h === $page): ?>
                                    <span class="page-btn active"><?= $h ?></span>
                                <?php else: ?>
                                    <a class="page-btn" href="?<?= e(http_build_query(array_merge($params_nav, ['page' => $h]))) ?>"><?= $h ?></a>
                                <?php endif; ?>
                            <?php endforeach; ?>

                            <?php if ($page < $total_pages): ?>
                                <a class="page-btn" href="?<?= e(http_build_query(array_merge($params_nav, ['page' => $page + 1]))) ?>">Berikutnya &rsaquo;</a>
                            <?php else: ?>
                                <span class="page-btn is-disabled">Berikutnya &rsaquo;</span>
                            <?php endif; ?>
                        </nav>
                    </div>
                <?php endif; ?>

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