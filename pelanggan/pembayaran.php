<?php
/**
 * ==============================================================================
 * PINTU REDIRECT: PEMBAYARAN -> DETAIL PESANAN
 * Lokasi File: pelanggan/pembayaran.php
 * Proyek     : Sistem Informasi Kafe (Cysto Cafe) - PBL
 * ==============================================================================
 * Halaman pembayaran sudah dimigrasikan ke pelanggan/order-detail.php
 * (frame Figma OrderDetail-Payment s.d. OrderDetail-Complete). File ini hanya
 * mempertahankan URL lama agar tetap hidup dan dialihkan ke halaman baru.
 * ==============================================================================
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$order_id = (string)($_GET['order_id'] ?? ($_POST['order_id'] ?? ''));
$metode   = strtolower((string)($_GET['metode'] ?? ($_POST['metode'] ?? 'kasir')));

if ($order_id === '') {
    header('Location: status-pesanan.php', true, 302);
    exit;
}

header('Location: order-detail.php?order_id=' . urlencode($order_id) . '&metode=' . urlencode($metode), true, 302);
exit;
