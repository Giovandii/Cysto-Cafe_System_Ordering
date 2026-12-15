<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Permintaan popup (fetch) yang belum login cukup diberi kode 401, bukan redirect
if (($_GET['fragment'] ?? '') === '1' && !isset($_SESSION['user_id'])) {
    http_response_code(401);
    exit;
}

// Proteksi Login & Anti-Cache
require_once __DIR__ . '/../includes/auth.php';

$active_menu = 'urus_pesanan';
$is_dapur = (strtolower($_SESSION['role'] ?? '') === 'dapur');

// 1. Hubungkan ke database & helper
require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/detail-pesanan.php';

// 2. Isi popup dimuat lewat fetch: ?fragment=1&order_id=...
if (($_GET['fragment'] ?? '') === '1') {
    header('Content-Type: text/html; charset=UTF-8');
    $detail = ambil_detail_pesanan($pdo, (string)($_GET['order_id'] ?? ''));
    if ($detail === null) {
        http_response_code(404);
        echo '<p class="pop-error">Pesanan tidak ditemukan.</p>'
           . '<div class="pop-foot"><button type="button" class="pop-btn pop-btn-batal" data-tutup>Tutup</button></div>';
    } else {
        render_detail_pesanan($detail, 'urus');
    }
    exit;
}

$search_query = trim($_GET['q'] ?? '');

$where_sql = $is_dapur
    ? "WHERE LOWER(p.status) = 'diproses'"
    : "WHERE LOWER(p.status) IN ('menunggu_pembayaran', 'menunggu', 'diproses')";

$params = [];

if ($search_query !== '') {
    $where_sql .= " AND (p.id_pesanan ILIKE :search_id OR CAST(p.id_meja AS TEXT) ILIKE :search_meja)";

    $params[':search_id'] = '%' . $search_query . '%';
    $params[':search_meja'] = '%' . str_ireplace('meja', '', $search_query) . '%';
}
$order_dir = $is_dapur ? "ASC" : "DESC";

$per_page = 10;
$page = max(1, (int)($_GET['page'] ?? 1));

// Hitung total baris untuk pagination
$stmt_count = $pdo->prepare(
    "SELECT COUNT(*) FROM pesanan p {$where_sql}"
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

// 3. Query Mengambil Daftar Pesanan Aktif + Metode Pembayaran (jika ada) + Pagination
$sql = "
    SELECT p.id_pesanan, p.waktu_pesan, p.id_meja, p.total, p.status,
           COALESCE(t.metode, '-') AS metode, t.id_transaksi
    FROM pesanan p
    LEFT JOIN transaksi t ON p.id_pesanan = t.id_pesanan
    {$where_sql}
    ORDER BY p.waktu_pesan {$order_dir}
    LIMIT " . (int)$per_page . " OFFSET " . (int)$offset;

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

// 4. Pesanan yang dipilih (baris disorot). Popup terbuka otomatis kalau ada ?order_id=
//    kecuali setelah simpan (?pesan=sukses), supaya popup tidak muncul lagi.
$selected_id = $_GET['order_id'] ?? '';
$pesan_sukses = (($_GET['pesan'] ?? '') === 'sukses');
$pesan_gagal  = (($_GET['pesan'] ?? '') === 'gagal');
$buka_awal = ($selected_id !== '' && !$pesan_sukses) ? $selected_id : '';
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Urus Pesanan - Cafe Menu</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/popup-detail.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:ital,wght@0,300;0,400;0,500;0,600;0,700;0,800;1,400;1,600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/font.css">
</head>

<body class="dashboard-body">

    <div class="dashboard-layout">
        <!-- Panggil Sidebar Modular -->
        <?php include __DIR__ . '/../includes/sidebar.php'; ?>

        <!-- Konten Utama -->
        <main class="dashboard-content">
            <div class="content-header">
                <h1 class="page-title"><?= $is_dapur ? 'Pesanan Dapur' : 'Urus Pesanan' ?></h1>
                <p class="page-subtitle"><?= $is_dapur ? 'Daftar pesanan yang sedang diproses untuk segera disiapkan' : 'Kelola pesanan pelanggan dengan mudah' ?></p>
            </div>

            <div class="order-main-panel">

                <?php if ($pesan_sukses): ?>
                    <p class="pop-flash" role="status">Perubahan pesanan berhasil disimpan.</p>
                <?php elseif ($pesan_gagal): ?>
                    <p class="pop-flash pop-flash-gagal" role="alert">Perubahan tidak disimpan: status wajib dipilih dan uang diterima (cash) wajib diisi minimal sebesar total. Periksa lagi pesanan ini.</p>
                <?php endif; ?>

                <!-- Filter & Search Bar -->
                <form method="GET" class="filter-bar">
                    <div class="search-group">
                        <div class="search-input-box">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                <circle cx="11" cy="11" r="8"></circle>
                                <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                            </svg>
                            <input type="text" name="q" placeholder="Cari pesanan (ID/meja)" value="<?= e($search_query) ?>">
                            <button type="submit" class="btn-action">Cari</button>
                        </div>
                    </div>
                </form>

                <!-- TABEL PESANAN (DINAMIS DARI DATABASE) -->
                <div class="table-responsive">
                    <table class="order-table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Waktu Pesan</th>
                                <th>Meja</th>
                                <th>Payment</th>
                                <th>Status</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($orders)): ?>
                                <tr>
                                    <td colspan="6" style="text-align:center; padding: 20px;">Belum ada data pesanan di database.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($orders as $o): ?>
                                    <?php
                                    // Penyesuaian warna badge status
                                    $badge_class = 'badge-danger';
                                    $status_label = 'Menunggu';
                                    if (strtolower($o['status']) === 'selesai') {
                                        $badge_class = 'badge-success';
                                        $status_label = 'Selesai';
                                    } elseif (strtolower($o['status']) === 'diproses') {
                                        $badge_class = 'badge-warning';
                                        $status_label = 'Diproses';
                                    }
                                    ?>
                                    <tr style="<?= ($selected_id === $o['id_pesanan']) ? 'background-color: #EDE5DD;' : '' ?>">
                                        <td class="fw-bold"><?= e($o['id_pesanan']) ?></td>
                                        <td><?= date('d-m-Y, H:i:s', strtotime($o['waktu_pesan'])) ?></td>
                                        <td><?= e(label_meja($o['id_meja'])) ?></td>
                                        <td><?= strtoupper(e($o['metode'])) ?></td>
                                        <td><span class="badge <?= $badge_class ?>"><?= $status_label ?></span></td>
                                        <td class="action-btns">
                                            <!-- Detail membuka popup (isi dimuat oleh popup-detail.js) -->
                                            <a href="?<?= e(http_build_query(['order_id' => $o['id_pesanan'],'page' => $page, 'q' => $search_query])) ?>"
                                               data-detail="<?= e($o['id_pesanan']) ?>"
                                               class="btn-action btn-detail" style="text-decoration:none;">Detail</a>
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
                            Menampilkan <?= $baris_awal ?>&ndash;<?= $baris_akhir ?> dari <?= $total_rows ?> pesanan
                        </span>
                        <nav class="pagination">
                            <?php if ($page > 1): ?>
                                <a class="page-btn"  href="?<?= e(http_build_query(['q' => $search_query, 'page' => $page - 1])) ?>">&lsaquo; Sebelumnya</a>
                            <?php else: ?>
                                <span class="page-btn is-disabled">&lsaquo; Sebelumnya</span>
                            <?php endif; ?>

                            <?php foreach ($daftar_halaman as $h): ?>
                                <?php if ($h === '...'): ?>
                                    <span class="page-dots">&hellip;</span>
                                <?php elseif ($h === $page): ?>
                                    <span class="page-btn active"><?= $h ?></span>
                                <?php else: ?>
                                    <a class="page-btn" href="?<?= e(http_build_query(['q' => $search_query, 'page' => $h])) ?>"><?= $h ?></a>
                                <?php endif; ?>
                            <?php endforeach; ?>

                            <?php if ($page < $total_pages): ?>
                                <a class="page-btn"  href="?<?= e(http_build_query(['q' => $search_query, 'page' => $page + 1])) ?>">Berikutnya &rsaquo;</a>
                            <?php else: ?>
                                <span class="page-btn is-disabled">&rsaquo; Berikutnya</span>
                            <?php endif; ?>
                        </nav>
                    </div>
                <?php endif; ?>

            </div>
        </main>
    </div>

    <!-- POPUP DETAIL PESANAN (isi dimuat lewat fetch) -->
    <dialog class="pop-detail" id="dlg-detail" data-awal="<?= e($buka_awal) ?>" aria-label="Detail pesanan">
        <div id="detail-isi"></div>
    </dialog>

    <script src="../assets/js/popup-detail.js"></script>
</body>

</html>