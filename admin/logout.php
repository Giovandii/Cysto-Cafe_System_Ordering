<?php
session_start();

// Hapus hanya data session milik staff (agar sesi meja/keranjang pelanggan di tab lain tidak ikut terhapus)
unset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['role'], $_SESSION['csrf_token']);

if (empty($_SESSION)) {
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params["path"],
            $params["domain"],
            $params["secure"],
            $params["httponly"]
        );
    }

    session_destroy();
} else {
    session_regenerate_id(true);
}

// Bersihkan cache browser saat logout agar halaman sebelumnya tidak bisa dibuka lewat tombol Back
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header('Clear-Site-Data: "cache"');

// Kembalikan ke halaman awal pemilihan role
header('Location: ../index.php');
exit;
