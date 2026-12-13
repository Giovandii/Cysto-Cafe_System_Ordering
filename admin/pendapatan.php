<?php
session_start();

// Proteksi Login Khusus Admin
if (!isset($_SESSION['user_id']) || strtolower($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: login.php?role=admin');
    exit;
}

// Menandai menu aktif di sidebar.php
$active_menu = 'pendapatan';

require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../includes/helpers.php';

// Periode yang dipilih ('hari_ini', 'mingguan', 'bulanan')
$periode = $_GET['periode'] ?? 'hari_ini';
$allowed_periode = ['hari_ini', 'mingguan', 'bulanan'];
if (!in_array($periode, $allowed_periode, true)) {
    $periode = 'hari_ini';
}

// Rentang waktu [mulai, akhir) dalam zona waktu kafe (selaras dengan riwayat-pesanan.php)
$tz       = new DateTimeZone('Asia/Jakarta');
$hari_ini = new DateTimeImmutable('today', $tz);

if ($periode === 'mingguan') {
    $mulai = $hari_ini->modify('monday this week');
    $akhir = $mulai->modify('+7 days');
} elseif ($periode === 'bulanan') {
    $mulai = $hari_ini->modify('first day of this month');
    $akhir = $mulai->modify('first day of next month');
} else {
    $mulai = $hari_ini;
    $akhir = $hari_ini->modify('+1 day');
}

// Query Rekapitulasi Pendapatan & Jumlah Transaksi (hanya pesanan berstatus selesai)
$total_pendapatan = 0;
$total_transaksi  = 0;
$pendapatan_qris  = 0;
$pendapatan_tunai = 0;

try {
    $sql = "
        SELECT 
            COALESCE(SUM(p.total), 0) AS total_pendapatan,
            COUNT(p.id_pesanan) AS total_transaksi,
            COALESCE(SUM(CASE WHEN UPPER(TRIM(COALESCE(t.metode, ''))) = 'QRIS' THEN p.total ELSE 0 END), 0) AS total_qris,
            COALESCE(SUM(CASE WHEN UPPER(TRIM(COALESCE(t.metode, ''))) <> 'QRIS' THEN p.total ELSE 0 END), 0) AS total_tunai
        FROM pesanan p
        LEFT JOIN transaksi t ON p.id_pesanan = t.id_pesanan
        WHERE p.waktu_pesan >= :mulai
          AND p.waktu_pesan < :akhir
          AND LOWER(p.status) = 'selesai'
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':mulai' => $mulai->format('Y-m-d H:i:s'),
        ':akhir' => $akhir->format('Y-m-d H:i:s'),
    ]);
    $rekap = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($rekap) {
        $total_pendapatan = (float)$rekap['total_pendapatan'];
        $total_transaksi  = (int)$rekap['total_transaksi'];
        $pendapatan_qris  = (float)$rekap['total_qris'];
        $pendapatan_tunai = (float)$rekap['total_tunai'];
    }
} catch (PDOException $e) {
    // Jika terjadi kendala query, nilai default tetap 0
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rekap Pendapatan - Cafe Menu</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <style>
        /* ================= STYLING KHUSUS REKAP PENDAPATAN ================= */
        .periode-filter-bar {
            display: inline-flex;
            align-items: center;
            gap: 14px;
            background-color: #FFFFFF;
            border: 1px solid #D8C8B9;
            border-radius: 12px;
            padding: 8px 16px;
            margin-bottom: 18px;
            flex-wrap: wrap;
        }

        .periode-label {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 13.5px;
            font-weight: 600;
            color:  #5C4033;
        }

        .periode-btn-group {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        /* Varian Tombol Periode sesuai Figma */
        .btn-periode {
            text-decoration: none;
            background-color: #FFFFFF;
            color: #3D281E;
            border: 1px solid #D8C8B9;
            border-radius: 8px;
            padding: 7px 22px;
            font-size: 12.5px;
            font-weight: 600;
            transition: all 0.2s ease;
        }

        .btn-periode:hover {
            background-color: #F0E8DF;
        }

        .btn-periode.active {
            background-color: #EAE0D5;
            color: #3D281E;
            border: 1.5px solid #5C4033;
            font-weight: 700;
            box-shadow: 0 2px 6px rgba(90, 61, 45, 0.10);
        }

        .section-divider {
            border: none;
            border-top: 1px solid #E8DED3;
            margin-bottom: 22px;
        }

        /* Grid 2x2 Kartu Ringkasan Pendapatan sesuai Figma */
        .revenue-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 24px;
            max-width: 920px;
        }

        .revenue-card {
            background-color:  #FFFFFF;
            border: 1.5px solid #E8DED3;
            border-radius: 16px;
            padding: 20px 24px;
            min-height: 175px;
            display: flex;
            flex-direction: column;
            box-shadow: 0 3px 10px rgba(90, 61, 45, 0.08);
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }

        .revenue-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 14px rgba(90, 61, 45, 0.10);
        }

        .revenue-card-title {
            font-size: 15px;
            font-weight: 600;
            color: #3D281E;
        }

        .revenue-card-value-wrap {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            padding-bottom: 10px;
        }

        .revenue-card-value {
            font-size: 30px;
            font-weight: 800;
            color: #5C4033;
            letter-spacing: -0.3px;
        }

        @media (max-width: 768px) {
            .revenue-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:ital,wght@0,300;0,400;0,500;0,600;0,700;0,800;1,400;1,600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../assets/css/font.css">
</head>
<body class="dashboard-body">

<div class="dashboard-layout">
        <?php include __DIR__ . '/../includes/sidebar.php'; ?>

        <!-- Konten Utama -->
        <main class="dashboard-content">
            <div class="content-header">
                <h1 class="page-title">Rekap Pendapatan</h1>
                <p class="page-subtitle">Rekap Riwayat Pendapatan</p>
            </div>

            <!-- Filter Berdasarkan Periode -->
            <div>
                <div class="periode-filter-bar">
                    <div class="periode-label">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"></polygon>
                        </svg>
                        <span>Filter berdasarkan periode</span>
                    </div>

                    <div class="periode-btn-group">
                        <a href="?periode=hari_ini" class="btn-periode <?= $periode === 'hari_ini' ? 'active' : '' ?>">Hari ini</a>
                        <a href="?periode=mingguan" class="btn-periode <?= $periode === 'mingguan' ? 'active' : '' ?>">Mingguan</a>
                        <a href="?periode=bulanan" class="btn-periode <?= $periode === 'bulanan' ? 'active' : '' ?>">Bulanan</a>
                    </div>
                </div>
            </div>

            <hr class="section-divider">

            <!-- Grid 4 Kartu Ringkasan -->
            <div class="revenue-grid">
                <!-- Kartu 1: Total Pendapatan -->
                <div class="revenue-card">
                    <div class="revenue-card-title">Total Pendapatan</div>
                    <div class="revenue-card-value-wrap">
                        <div class="revenue-card-value">Rp. <?= number_format($total_pendapatan, 0, ',', '.') ?></div>
                    </div>
                </div>

                <!-- Kartu 2: Total Transaksi -->
                <div class="revenue-card">
                    <div class="revenue-card-title">Total Transaksi</div>
                    <div class="revenue-card-value-wrap">
                        <div class="revenue-card-value"><?= number_format($total_transaksi, 0, ',', '.') ?></div>
                    </div>
                </div>

                <!-- Kartu 3: Pembayaran QRIS -->
                <div class="revenue-card">
                    <div class="revenue-card-title">Pembayaran QRIS</div>
                    <div class="revenue-card-value-wrap">
                        <div class="revenue-card-value">Rp. <?= number_format($pendapatan_qris, 0, ',', '.') ?></div>
                    </div>
                </div>

                <!-- Kartu 4: Pembayaran Tunai -->
                <div class="revenue-card">
                    <div class="revenue-card-title">Pembayaran Tunai</div>
                    <div class="revenue-card-value-wrap">
                        <div class="revenue-card-value">Rp. <?= number_format($pendapatan_tunai, 0, ',', '.') ?></div>
                    </div>
                </div>
            </div>
        </main>
    </div>

</body>
</html>