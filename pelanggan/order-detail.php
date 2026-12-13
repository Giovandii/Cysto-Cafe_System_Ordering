<?php
/**
 * ==============================================================================
 * HALAMAN: DETAIL PESANAN & PEMBAYARAN (PELANGGAN)
 * Lokasi File: pelanggan/order-detail.php
 * Proyek     : Sistem Informasi Kafe (Cysto Cafe) - PBL
 * ==============================================================================
 * Menggantikan pelanggan/pembayaran.php. Satu halaman untuk seluruh proses:
 *   1. Tahap BAYAR  -> kartu pay-card-main (QRIS Midtrans / instruksi tunai)
 *   2. Tahap PROSES -> pelacak tahap: Pesanan Dibayar > Diproses di Dapur
 *   3. Tahap SELESAI-> pelacak tahap seluruhnya centang (Ringkasan Pesanan)
 * Update berjalan otomatis lewat polling ?action=live tiap 3 detik, baik yang
 * dipicu simulator, webhook QRIS, maupun update status dari kasir/dapur.
 *
 * Referensi Figma: OrderDetail-Payment, OrderDetail-PostProcess,
 * OrderDetail-PostPayment, OrderDetail-Complete.
 * ==============================================================================
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/tampilan-pesanan.php';

// -----------------------------------------------------------------------------
// 1. TANGKAP PARAMETER & PESANAN
// -----------------------------------------------------------------------------
$order_id = (string)($_GET['order_id'] ?? ($_POST['order_id'] ?? ''));
$metode   = strtolower((string)($_GET['metode'] ?? ($_POST['metode'] ?? 'kasir')));
$is_ajax  = ($_POST['action'] ?? '') !== '' || ($_GET['action'] ?? '') !== '';

if ($order_id === '') {
    if ($is_ajax) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => false, 'message' => 'Kode pesanan tidak ditemukan.']);
        exit;
    }
    die("
    <link href='https://fonts.googleapis.com/css2?family=Poppins:ital,wght@0,300;0,400;0,500;0,600;0,700;0,800;1,400;1,600&display=swap' rel='stylesheet'>
    <div style='font-family: Poppins, sans-serif; text-align: center; padding: 70px 20px; background-color: #F7F4EE; min-height: 100vh;'>
        <h2 style='color: #5C4033;'>Pesanan Tidak Ditemukan</h2>
        <p style='color: #7A6252; margin-top: 8px;'>Silakan lakukan pemesanan kembali dari menu kafe.</p>
        <a href='menu.php' style='display:inline-block; margin-top:15px; color:#5C4033; font-weight:bold;'>Kembali ke Menu</a>
    </div>
    ");
}

// Proteksi meja: tanpa sesi meja, halaman ini tidak boleh dibuka
$id_meja_session = (string)($_SESSION['id_meja'] ?? '');
if ($id_meja_session === '') {
    if ($is_ajax) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => false, 'message' => 'Sesi meja tidak ditemukan.']);
        exit;
    }
    header('Location: menu.php');
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT p.*, COALESCE(t.metode, :metode_default) AS metode_bayar, t.id_transaksi
        FROM pesanan p
        LEFT JOIN transaksi t ON p.id_pesanan = t.id_pesanan
        WHERE p.id_pesanan = :id
    ");
    $stmt->execute([
        ':id'             => $order_id,
        ':metode_default' => ($metode === 'qris' ? 'QRIS' : 'Cash'),
    ]);
    $pesanan = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $pesanan = null;
}

if (!$pesanan) {
    if ($is_ajax) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => false, 'message' => 'Pesanan tidak ditemukan.']);
        exit;
    }
    die("Pesanan dengan ID " . htmlspecialchars($order_id) . " tidak ditemukan.");
}

// -----------------------------------------------------------------------------
// 2. PEMERIKSAAN MILIK MEJA (anti ID enumeration)
// -----------------------------------------------------------------------------
$nomor_meja = $_SESSION['nomor_meja'] ?? validasi_dan_ambil_meja($pdo, $id_meja_session);
$nomor_meja = ($nomor_meja === false || $nomor_meja === '') ? $id_meja_session : $nomor_meja;

if ((string)$pesanan['id_meja'] !== (string)$nomor_meja) {
    if ($is_ajax) {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => false, 'message' => 'Pesanan bukan milik meja ini.']);
        exit;
    }
    header('Location: status-pesanan.php');
    exit;
}

$meja_param = uuid_dari_nomor_meja($pdo, $id_meja_session);
$query_meja = ($meja_param !== false && $meja_param !== '' ? '?meja=' . urlencode($meja_param) : '');
$url_menu   = 'menu.php' . $query_meja;
$url_status = 'status-pesanan.php' . $query_meja;

// -----------------------------------------------------------------------------
// 3. DATA ITEM PESANAN
// -----------------------------------------------------------------------------
try {
    $stmt_item = $pdo->prepare("
        SELECT m.nama, dp.jumlah, dp.harga_satuan, dp.subtotal, dp.catatan
        FROM detail_pesanan dp
        JOIN menu m ON m.id_menu = dp.id_menu
        WHERE dp.id_pesanan = :id
        ORDER BY dp.id_detail
    ");
    $stmt_item->execute([':id' => $order_id]);
    $items = $stmt_item->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $items = [];
}

$total_bayar    = (float)$pesanan['total'];
$status_pesanan = strtolower((string)($pesanan['status'] ?? 'menunggu_pembayaran'));
$metode_bayar   = strtolower((string)$pesanan['metode_bayar']);
$is_qris        = ($metode === 'qris' || $metode_bayar === 'qris');

// -----------------------------------------------------------------------------
// 4. FUNGSI TAHAP & PELACAK LANGKAH
// -----------------------------------------------------------------------------
/**
 * Petakan status database ke tahap halaman.
 * batal / nilai tak dikenal -> 'lainnya' (tanpa state khusus, sesuai keputusan proyek)
 */
function tahap_pesanan(string $status): string
{
    if ($status === 'menunggu_pembayaran') {
        return 'bayar';
    }
    if ($status === 'diproses') {
        return 'proses';
    }
    if ($status === 'selesai') {
        return 'selesai';
    }
    return 'lainnya';
}

function judul_tahap(string $tahap): string
{
    if ($tahap === 'bayar') {
        return 'Menunggu Pembayaran';
    }
    if ($tahap === 'proses') {
        return 'Pesanan Anda Sedang Diproses';
    }
    if ($tahap === 'selesai') {
        return 'Ringkasan Pesanan';
    }
    return 'Status Pesanan';
}

/**
 * Daftar langkah pelacak (3 langkah, tanpa status 'diantar').
 */
function langkah_tahap(string $status): array
{
    $terbayar = in_array($status, ['diproses', 'selesai'], true);
    $diproses = in_array($status, ['diproses', 'selesai'], true);

    return [
        ['label' => 'Pesanan Dibayar',    'done' => $terbayar, 'active' => false],
        ['label' => 'Diproses di Dapur',  'done' => $diproses && $status === 'selesai', 'active' => $status === 'diproses'],
        ['label' => 'Selesai',            'done' => $status === 'selesai', 'active' => false],
    ];
}

function render_langkah_tahap(string $status): string
{
    $langkah = langkah_tahap($status);
    $html    = '<ol class="track-steps">';

    foreach ($langkah as $step) {
        $kelas = 'track-step';
        if ($step['done']) {
            $kelas .= ' is-done';
        } elseif ($step['active']) {
            $kelas .= ' is-active';
        }

        $html .= '<li class="' . $kelas . '">'
              . '<span class="track-dot">'
              . '<svg class="ico-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>'
              . '<svg class="ico-wave" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12c2-3 4 3 6 0s4 3 6 0 4 3 6 0"></path></svg>'
              . '</span>'
              . '<span class="track-label">' . e($step['label']) . '</span>'
              . '</li>';
    }

    return $html . '</ol>';
}

/**
 * Panel pembayaran (migrasi frame pay-card-main dari pelanggan/pembayaran.php)
 */
function panel_pembayaran(array $pesanan, string $metode_param, bool $is_qris, ?array $qris_data, float $total, string $nomor_meja): string
{
    $id_pesanan = (string)$pesanan['id_pesanan'];
    $html       = '<div class="pay-card-main">';

    if ($is_qris) {
        $html .= '<span class="pay-status-badge badge-pending">⏱ Menunggu Scan QRIS</span>';
        $html .= '<div class="qris-header"><span class="qris-badge-title">QRIS</span>'
              . '<span style="font-size: 11px; background: #C0292B; color: white; padding: 2px 6px; border-radius: 4px; font-weight: bold;">GPN / MIDTRANS</span></div>';
        $html .= '<p style="font-size: 13px; color: #7A6252;">Scan kode QR di bawah untuk menyelesaikan pembayaran:</p>';

        if (!empty($qris_data['qr_image_url'])) {
            $html .= '<div class="qris-box-qr"><img src="' . e($qris_data['qr_image_url']) . '" '
                  . 'alt="QR Code QRIS Midtrans" class="qris-img" '
                  . 'onerror="this.onerror=null; this.src=\'../assets/images/coffee-icon.svg\';"></div>';
        } else {
            $html .= '<div style="padding: 14px; background: #FFF3CD; color: #856404; border-radius: 10px; font-size: 13px; margin: 15px 0;">'
                  . 'Gagal memuat QRIS dari server Midtrans.</div>';
        }

        $html .= '<div style="font-size: 12px; color: #8C7D70; margin-bottom: 3px;">Total Tagihan:</div>'
              . '<div style="font-size: 24px; font-weight: 800; color: var(--color-primary); margin-bottom: 4px;">' . e(rupiah($total)) . '</div>'
              . '<div style="font-size: 12px; color: #8C7D70; margin-bottom: 14px;">Kode Pesanan: <strong>' . e($id_pesanan) . '</strong> (' . e(label_meja($nomor_meja)) . ')</div>';

        $html .= '<div class="info-step-list"><strong>Cara Pembayaran:</strong><ol>'
              . '<li>Buka aplikasi m-Banking (BCA, Mandiri) atau E-Wallet (GoPay, OVO, ShopeePay, DANA).</li>'
              . '<li>Pilih menu <strong>Scan QRIS</strong> dan arahkan kamera ke kode di atas.</li>'
              . '<li>Pastikan nama merchant: <strong>Cysto</strong> dengan nominal yang sesuai.</li>'
              . '</ol></div>';

        $html .= '<div class="mock-sandbox-box" style="margin-top: 15px;">'
              . '<div class="mock-sandbox-title"><span>SIMULATOR SANDBOX</span></div>'
              . '<div class="mock-sandbox-desc">Untuk demo PBL, klik tombol di bawah setelah scan untuk menyimulasikan respon sukses:</div>'
              . '<button type="button" class="btn-simulate-pay" id="btnSimulatePay" onclick="bayarSekarang()">'
              . '<span>✓ Konfirmasi Bayar Berhasil</span></button></div>';
    } else {
        $html .= '<span class="pay-status-badge badge-pending">⏱ Menunggu Pembayaran Tunai</span>';
        $html .= '<h3 style="font-size: 16px; color: var(--color-text-title); margin-bottom: 6px;">Tunjukkan Kode Ini ke Kasir</h3>'
              . '<p style="font-size: 12.5px; color: #7A6252;">Sebutkan kode pesananmu kepada kasir untuk melakukan pembayaran:</p>';
        $html .= '<div><span class="order-id-highlight">' . e($id_pesanan) . '</span></div>';
        $html .= '<div style="margin: 10px 0 16px 0;">'
              . '<div style="font-size: 12px; color: #8C7D70; margin-bottom: 3px;">Total yang Harus Dibayar:</div>'
              . '<div style="font-size: 22px; font-weight: 800; color: var(--color-primary);">' . e(rupiah($total)) . '</div></div>';
        $html .= '<div class="info-step-list"><strong>Langkah Selanjutnya:</strong><ol>'
              . '<li>Silakan menuju meja kasir Cysto Cafe.</li>'
              . '<li>Tunjukkan atau sebutkan Kode Pesanan <strong>' . e($id_pesanan) . '</strong> (' . e(label_meja($nomor_meja)) . ').</li>'
              . '<li>Lakukan pembayaran tunai sesuai nominal di atas.</li>'
              . '<li>Kasir akan mengonfirmasi pesananmu di sistem kasir dan pesanan akan segera diantar ke mejamu.</li>'
              . '</ol></div>';
    }

    return $html . '</div>';
}

/**
 * Seluruh isi #live-region: judul + kartu pesanan + panel tahap
 */
function render_area_live(array $pesanan, array $items, string $tahap, bool $is_qris, ?array $qris_data, float $total, string $nomor_meja, string $metode_param): string
{
    ob_start();
    ?>
    <h2 class="page-title"><?= e(judul_tahap($tahap)) ?></h2>

    <?php if ($tahap === 'bayar'): ?>
        <?= kartu_pesanan_detail($pesanan, $items) ?>
        <?= panel_pembayaran($pesanan, $metode_param, $is_qris, $qris_data, $total, $nomor_meja) ?>
    <?php elseif ($tahap === 'lainnya'): ?>
        <?= kartu_pesanan_detail($pesanan, $items) ?>
        <div class="status-banner">Pesanan ini tidak dapat diproses lebih lanjut. Hubungi kasir Cysto Cafe untuk informasi.</div>
        <?= render_langkah_tahap((string)$pesanan['status']) ?>
    <?php else: ?>
        <?= kartu_pesanan_detail($pesanan, $items) ?>
        <?= render_langkah_tahap((string)$pesanan['status']) ?>
    <?php endif; ?>
    <?php
    return (string)ob_get_clean();
}

/**
 * Tandai pesanan QRIS lunas. Aman dipanggil berkali-kali (idempoten).
 * @return string 'lunas' | 'sudah_lunas' | 'tidak_valid' | 'gagal'
 */
function tandai_lunas_qris(PDO $pdo, string $order_id): string
{
    try {
        $pdo->beginTransaction();

        // Kunci baris supaya simulator & polling tidak balapan
        $stmt = $pdo->prepare("SELECT total, status FROM pesanan WHERE id_pesanan = :id FOR UPDATE");
        $stmt->execute([':id' => $order_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $pdo->rollBack();
            return 'tidak_valid';
        }

        $status = strtolower((string)$row['status']);
        if (in_array($status, ['diproses', 'selesai'], true)) {
            $pdo->rollBack();
            return 'sudah_lunas';
        }
        if ($status !== 'menunggu_pembayaran') {   // mis. batal
            $pdo->rollBack();
            return 'tidak_valid';
        }

        $total = (float)$row['total'];

        $pdo->prepare("UPDATE pesanan SET status = 'diproses' WHERE id_pesanan = :id")
            ->execute([':id' => $order_id]);

        $pdo->prepare("
            INSERT INTO transaksi (id_transaksi, id_pesanan, total_bayar, metode, terbayar, kembali, kasir_username)
            VALUES (:id_trx, :id_pesanan, :total_bayar, 'QRIS', :terbayar, 0, NULL)
            ON CONFLICT (id_pesanan) DO UPDATE
            SET metode = 'QRIS', total_bayar = EXCLUDED.total_bayar,
                terbayar = EXCLUDED.terbayar, kembali = 0, kasir_username = NULL
        ")->execute([
            ':id_trx'      => 'TRX-' . strtoupper(bin2hex(random_bytes(5))),
            ':id_pesanan'  => $order_id,
            ':total_bayar' => $total,
            ':terbayar'    => $total,
        ]);

        $pdo->commit();
        lupakan_qris_pesanan($order_id);
        return 'lunas';
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('tandai_lunas_qris(' . $order_id . '): ' . $e->getMessage());
        return 'gagal';
    }
}

// -----------------------------------------------------------------------------
// 5. HANDLER AJAX
// -----------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=UTF-8');

if ($_POST['action'] === 'sukses_bayar') {
    $config = require __DIR__ . '/../includes/config.php';

    // Simulator HANYA untuk sandbox & pesanan QRIS
    if (!empty($config['midtrans_is_production']) || !$is_qris) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Simulasi pembayaran tidak tersedia.']);
        exit;
    }

    $hasil = tandai_lunas_qris($pdo, $order_id);

    if ($hasil === 'lunas' || $hasil === 'sudah_lunas') {
        echo json_encode(['ok' => true, 'status' => 'success', 'message' => 'Pembayaran QRIS berhasil dikonfirmasi!']);
    } elseif ($hasil === 'tidak_valid') {
        echo json_encode(['ok' => false, 'message' => 'Pesanan ini tidak bisa dibayar (mungkin sudah dibatalkan).']);
    } else {
        echo json_encode(['ok' => false, 'message' => 'Gagal menyimpan pembayaran. Coba lagi.']);
    }
    exit;
}

    // =========================================================================
    // AKSI B: POLLING STATUS LIVE (INTERNAL & MIDTRANS)
    // =========================================================================
    if ($_POST['action'] === 'live') {
        $tahap_client = (string)($_POST['stage'] ?? '');

        // Tanyakan Midtrans bila masih menunggu pembayaran QRIS
        $midtrans_id = (string)($_POST['midtrans_order_id'] ?? '');
        if ($midtrans_id === '') {
            $tersimpan = $_SESSION['midtrans_qris_' . $order_id] ?? null;
            $midtrans_id = is_array($tersimpan) ? (string)($tersimpan['midtrans_order_id'] ?? '') : '';
        }

        if ($midtrans_id !== '' && $status_pesanan === 'menunggu_pembayaran') {
            $midtrans_status = cek_status_midtrans($midtrans_id);
            if ($midtrans_status === 'settlement' || $midtrans_status === 'capture') {
    tandai_lunas_qris($pdo, $order_id);
}
        }

        // Baca ulang status terkini (bisa saja diubah kasir/dapur)
        try {
            $stmt_status = $pdo->prepare("SELECT status FROM pesanan WHERE id_pesanan = :id");
            $stmt_status->execute([':id' => $order_id]);
            $status_kini = strtolower((string)($stmt_status->fetchColumn() ?: 'menunggu_pembayaran'));
        } catch (PDOException $e) {
            $status_kini = $status_pesanan;
        }

        $tahap_kini = tahap_pesanan($status_kini);
        $berubah    = ($tahap_kini !== $tahap_client);

        $payload = [
            'ok'     => true,
            'stage'  => $tahap_kini,
            'status' => $status_kini,
            'changed'=> $berubah,
            'html'   => '',
        ];

        if ($berubah) {
            // Muat ulang item & transaksi agar kartu ikut segar
            try {
                $stmt_item2 = $pdo->prepare("
                    SELECT m.nama, dp.jumlah, dp.harga_satuan, dp.subtotal, dp.catatan
                    FROM detail_pesanan dp
                    JOIN menu m ON m.id_menu = dp.id_menu
                    WHERE dp.id_pesanan = :id
                    ORDER BY dp.id_detail
                ");
                $stmt_item2->execute([':id' => $order_id]);
                $items_kini = $stmt_item2->fetchAll(PDO::FETCH_ASSOC);
            } catch (PDOException $e) {
                $items_kini = $items;
            }

            $pesanan_kini = $pesanan;
            $pesanan_kini['status'] = $status_kini;

            $qris_kini = $tahap_kini === 'bayar' && $is_qris ? qris_untuk_pesanan($order_id, $total_bayar) : null;

            $payload['html'] = render_area_live(
                $pesanan_kini,
                $items_kini,
                $tahap_kini,
                $is_qris,
                is_array($qris_kini) ? $qris_kini : null,
                $total_bayar,
                $nomor_meja,
                $metode
            );
        }

        echo json_encode($payload);
        exit;
    }

    echo json_encode(['ok' => false, 'message' => 'Aksi tidak dikenal.']);
    exit;
}

// -----------------------------------------------------------------------------
// 6. RENDER HALAMAN
// -----------------------------------------------------------------------------
$tahap_awal = tahap_pesanan($status_pesanan);
$qris_data  = null;

if ($tahap_awal === 'bayar' && $is_qris) {
    $qris_data = qris_untuk_pesanan($order_id, $total_bayar);
    $qris_data = is_array($qris_data) ? $qris_data : null;
}

$midtrans_client = (string)($qris_data['midtrans_order_id'] ?? '');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Detail Pesanan - Cysto</title>
    <link rel="stylesheet" href="../assets/css/menu-pelanggan.css">
    <link rel="stylesheet" href="../assets/css/pembayaran.css">
    <link rel="stylesheet" href="../assets/css/status-pesanan.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:ital,wght@0,300;0,400;0,500;0,600;0,700;0,800;1,400;1,600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/font.css">
</head>
<body>

    <div class="mobile-container">

        <!-- Header -->
        <header class="top-header">
            <div class="brand-area">
                <div class="brand-icon">
                    <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M7 2v2"></path><path d="M11 1v3"></path><path d="M15 2v2"></path>
                        <path d="M4 8h12v6a4 4 0 0 1-4 4H8a4 4 0 0 1-4-4V8z"></path>
                        <path d="M16 9h1.5a2.5 2.5 0 0 1 0 5H16"></path>
                    </svg>
                </div>
                <span class="brand-name">Cysto</span>
            </div>

            <div class="table-pill">
                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path>
                    <circle cx="12" cy="10" r="3"></circle>
                </svg>
                <span><?= e(label_meja($nomor_meja)) ?></span>
            </div>
        </header>

        <!-- Region yang di-update saat polling berubah tahap -->
        <div id="live-region">
            <?= render_area_live($pesanan, $items, $tahap_awal, $is_qris, $qris_data, $total_bayar, $nomor_meja, $metode) ?>
        </div>

        <!-- Tombol Bawah Tetap -->
        <a href="<?= e($url_status) ?>" class="bottom-fixed is-back">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <line x1="19" y1="12" x2="5" y2="12"></line>
                <polyline points="12 19 5 12 12 5"></polyline>
            </svg>
            <span>Kembali Ke Status Pesanan</span>
        </a>

    </div>

    <div class="toast-pay" id="toastPay">✓ Pembayaran berhasil, pesananmu sedang disiapkan.</div>

    <script>
    <?php $js_flag = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT; ?>
    const orderId         = <?= json_encode($order_id, $js_flag) ?>;
    const menuUrl         = <?= json_encode($url_menu, $js_flag) ?>;
    const midtransOrderId = <?= json_encode($midtrans_client, $js_flag) ?>;
    let stageSekarang     = <?= json_encode($tahap_awal, $js_flag) ?>;

    // 1. Konfirmasi bayar (simulator sandbox)
    function bayarSekarang() {
        const btn = document.getElementById('btnSimulatePay');
        if (btn) btn.disabled = true;

        const formData = new FormData();
        formData.append('action', 'sukses_bayar');
        formData.append('order_id', orderId);

        fetch('', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if (data.ok) {
                    pollSekarang();
                } else {
                    alert('Gagal: ' + (data.message || 'Terjadi kesalahan'));
                    if (btn) btn.disabled = false;
                }
            })
            .catch(() => { if (btn) btn.disabled = false; });
    }

    function tampilkanToast() {
        const toast = document.getElementById('toastPay');
        toast.classList.add('is-show');
        setTimeout(() => toast.classList.remove('is-show'), 3500);
    }

    // 2. Penyegaran status tiap 3 detik (tanpa reload halaman)
    function pollSekarang() {
        const formData = new FormData();
        formData.append('action', 'live');
        formData.append('order_id', orderId);
        formData.append('stage', stageSekarang);
        if (midtransOrderId && stageSekarang === 'bayar') {
            formData.append('midtrans_order_id', midtransOrderId);
        }

        fetch('', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if (!data.ok) return;

                if (data.changed) {
                    stageSekarang = data.stage;
                    document.getElementById('live-region').innerHTML = data.html;
                    if (data.stage !== 'bayar') {
                        tampilkanToast();
                    }
                } else {
                    stageSekarang = data.stage;
                }
            })
            .catch(() => {});
    }

    setInterval(pollSekarang, 3000);
    </script>

</body>
</html>
