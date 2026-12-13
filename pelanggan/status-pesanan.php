<?php
/**
 * ==============================================================================
 * HALAMAN: STATUS PESANAN PER MEJA (PELANGGAN)
 * Lokasi File: pelanggan/status-pesanan.php
 * Proyek     : Sistem Informasi Kafe (Cysto Cafe) - PBL
 * ==============================================================================
 * Fitur:
 * 1. Menampilkan pesanan milik meja pelanggan dalam selang waktu 10 jam terakhir.
 * 2. Dikelompokkan menjadi 3 akordeon: Menunggu Pembayaran / Sedang Proses /
 *    Pesanan Selesai (frame Figma: StatusTable).
 * 3. Setiap pesanan bisa dibuka detailnya di order-detail.php.
 * 4. Polling ?action=daftar untuk menyegarkan daftar tanpa reload halaman.
 * ==============================================================================
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/tampilan-pesanan.php';

// -----------------------------------------------------------------------------
// 1. PROTEKSI MEJA (anti ID enumeration: hanya pesanan milik meja session)
// -----------------------------------------------------------------------------
// Pulihkan sesi meja dari parameter ?meja=<uuid> jika sesi sempat habis
if (isset($_GET['meja']) && trim((string)$_GET['meja']) !== '') {
    $meja_input = trim((string)$_GET['meja']);
    $meja_valid = validasi_dan_ambil_meja($pdo, $meja_input);
    if ($meja_valid !== false) {
        $_SESSION['id_meja']    = $meja_input;
        $_SESSION['nomor_meja'] = $meja_valid;
    }
}

$id_meja_session = (string)($_SESSION['id_meja'] ?? '');

if ($id_meja_session === '') {
    if (($_GET['action'] ?? '') === 'daftar') {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => false, 'message' => 'Sesi meja tidak ditemukan.']);
        exit;
    }
    header('Location: menu.php');
    exit;
}

$nomor_meja = $_SESSION['nomor_meja'] ?? (validasi_dan_ambil_meja($pdo, $id_meja_session) ?: $id_meja_session);
$meja_param = uuid_dari_nomor_meja($pdo, $id_meja_session);
$url_menu   = 'menu.php' . ($meja_param !== false && $meja_param !== '' ? '?meja=' . urlencode($meja_param) : '');

// -----------------------------------------------------------------------------
// 2. AMBIL DATA PESANAN 10 JAM TERAKHIR + ITEMNYA (jendela: 10 jam)
// -----------------------------------------------------------------------------
$daftar_kelompok = [
    'menunggu_pembayaran' => [],
    'diproses'            => [],
    'selesai'             => [],
];

$label_kelompok = [
    'menunggu_pembayaran' => 'Menunggu Pembayaran',
    'diproses'            => 'Sedang Proses',
    'selesai'             => 'Pesanan Selesai',
];

try {
    $stmt = $pdo->prepare("
        SELECT p.id_pesanan, p.waktu_pesan, p.total, p.status,
               COALESCE(t.metode, '-') AS metode
        FROM pesanan p
        LEFT JOIN transaksi t ON t.id_pesanan = p.id_pesanan
        WHERE p.id_meja = :meja
          AND p.waktu_pesan >= NOW() - INTERVAL '10 hours'
          AND LOWER(p.status) IN ('menunggu_pembayaran', 'diproses', 'selesai')
        ORDER BY p.waktu_pesan DESC
    ");
    $stmt->execute([':meja' => (string)$nomor_meja]);
    $semua_pesanan = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt_item = $pdo->prepare("
        SELECT dp.id_pesanan, m.nama, dp.jumlah, dp.harga_satuan, dp.subtotal, dp.catatan
        FROM detail_pesanan dp
        JOIN pesanan p ON p.id_pesanan = dp.id_pesanan
        JOIN menu m    ON m.id_menu  = dp.id_menu
        WHERE p.id_meja = :meja
          AND p.waktu_pesan >= NOW() - INTERVAL '10 hours'
          AND LOWER(p.status) IN ('menunggu_pembayaran', 'diproses', 'selesai')
        ORDER BY dp.id_detail
    ");
    $stmt_item->execute([':meja' => (string)$nomor_meja]);
    $semua_item = $stmt_item->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $semua_pesanan = [];
    $semua_item    = [];
    $error_msg     = 'Gagal memuat daftar pesanan: ' . $e->getMessage();
}

$item_per_pesanan = [];
foreach ($semua_item as $item) {
    $item_per_pesanan[$item['id_pesanan']][] = $item;
}

foreach ($semua_pesanan as $pesanan) {
    $status = strtolower((string)$pesanan['status']);
    if (!isset($daftar_kelompok[$status])) {
        continue;
    }
    $daftar_kelompok[$status][] = [
        'id_pesanan'  => $pesanan['id_pesanan'],
        'waktu_pesan' => $pesanan['waktu_pesan'],
        'total'       => $pesanan['total'],
        'status'      => $status,
        'metode'      => $pesanan['metode'],
        'items'       => $item_per_pesanan[$pesanan['id_pesanan']] ?? [],
    ];
}

// Akordeon yang terbuka secara bawaan: kelompok dari pesanan terbaru
$grup_terbuka = 'menunggu_pembayaran';
foreach ($daftar_kelompok as $key => $daftar) {
    if (!empty($daftar)) {
        $grup_terbuka = $key;
        break;
    }
}

/**
 * Render isi satu akordeon (dipakai saat render awal maupun hasil polling).
 */
function isi_kelompok_pesanan(array $daftar): string
{
    if (empty($daftar)) {
        return '<div class="status-empty">Belum ada pesanan dalam 10 jam terakhir.</div>';
    }

    ob_start();
    foreach ($daftar as $pesanan) {
        kartu_pesanan_ringkas($pesanan, $pesanan['items']);
    }
    return (string)ob_get_clean();
}

// -----------------------------------------------------------------------------
// 3. HANDLER AJAX: SEDARKAN DAFTAR (POLLING)
// -----------------------------------------------------------------------------
if (($_GET['action'] ?? '') === 'daftar') {
    header('Content-Type: application/json; charset=UTF-8');

    $payload_groups = [];
    $payload_count  = [];
    foreach ($daftar_kelompok as $key => $daftar) {
        $payload_groups[$key] = isi_kelompok_pesanan($daftar);
        $payload_count[$key]  = count($daftar);
    }

    echo json_encode([
        'ok'     => true,
        'groups' => $payload_groups,
        'counts' => $payload_count,
        'now'    => date('H:i:s'),
    ]);
    exit;
}

$judul_kelompok = $label_kelompok;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Status Pesanan - Cysto</title>
    <link rel="stylesheet" href="../assets/css/menu-pelanggan.css">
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

        <h2 class="page-title">Status Pesanan</h2>

        <?php if (!empty($error_msg)): ?>
            <div class="status-banner"><?= e($error_msg) ?></div>
        <?php endif; ?>

        <!-- Kelompok Akordeon -->
        <div id="statusGroups">
            <?php foreach ($daftar_kelompok as $key => $daftar): ?>
                <section class="status-group" data-key="<?= e($key) ?>">
                    <button type="button" class="status-group-head" data-toggle aria-expanded="<?= $key === $grup_terbuka ? 'true' : 'false' ?>">
                        <span class="status-group-title"><?= e($judul_kelompok[$key]) ?></span>
                        <span class="status-group-count" data-count><?= count($daftar) ?></span>
                        <span class="status-group-icon" data-icon><?= $key === $grup_terbuka ? '&minus;' : '+' ?></span>
                    </button>
                    <div class="status-group-body" data-body <?= $key === $grup_terbuka ? '' : 'hidden' ?>>
                        <?= isi_kelompok_pesanan($daftar) ?>
                    </div>
                </section>
            <?php endforeach; ?>
        </div>

        <!-- Tombol Bawah Tetap -->
        <a href="<?= e($url_menu) ?>" class="bottom-fixed">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <line x1="19" y1="12" x2="5" y2="12"></line>
                <polyline points="12 19 5 12 12 5"></polyline>
            </svg>
            <span>Kembali ke Menu Awal</span>
        </a>

    </div>

    <script>
    const daftarUrl  = "<?= e($_SERVER['REQUEST_URI']) ?>";
    const kelompokTerbuka = new Set(
        Array.from(document.querySelectorAll('[data-body]'))
            .filter(el => !el.hasAttribute('hidden'))
            .map(el => el.closest('.status-group').dataset.key)
    );

    // 1. Buka / tutup akordeon
    document.querySelectorAll('[data-toggle]').forEach(btn => {
        btn.addEventListener('click', () => {
            const group = btn.closest('.status-group');
            const key   = group.dataset.key;
            const body  = group.querySelector('[data-body]');
            const icon  = group.querySelector('[data-icon]');
            const buka  = body.hasAttribute('hidden');

            if (buka) {
                body.removeAttribute('hidden');
                kelompokTerbuka.add(key);
            } else {
                body.setAttribute('hidden', '');
                kelompokTerbuka.delete(key);
            }
            btn.setAttribute('aria-expanded', buka ? 'true' : 'false');
            icon.innerHTML = buka ? '&minus;' : '+';
        });
    });

    // 2. Penyegaran data tanpa reload (state akordeon tetap)
    function segarkanDaftar() {
        fetch(daftarUrl + (daftarUrl.includes('?') ? '&' : '?') + 'action=daftar')
            .then(res => res.json())
            .then(data => {
                if (!data.ok) return;

                Object.keys(data.groups).forEach(key => {
                    const group = document.querySelector('.status-group[data-key="' + key + '"]');
                    if (!group) return;

                    group.querySelector('[data-body]').innerHTML = data.groups[key];
                    group.querySelector('[data-count]').innerText = data.counts[key];

                    const body  = group.querySelector('[data-body]');
                    const icon  = group.querySelector('[data-icon]');
                    const btn   = group.querySelector('[data-toggle]');
                    const buka  = kelompokTerbuka.has(key);

                    if (buka) body.removeAttribute('hidden');
                    else body.setAttribute('hidden', '');
                    icon.innerHTML = buka ? '&minus;' : '+';
                    btn.setAttribute('aria-expanded', buka ? 'true' : 'false');
                });
            })
            .catch(() => {});
    }

    setInterval(segarkanDaftar, 5000);
    </script>

</body>
</html>
