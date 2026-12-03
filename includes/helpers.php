<?php
/**
 * ==============================================================================
 * MODUL PUSTAKA BANTUAN (HELPERS) & FUNGSI UTILITAS
 * Lokasi File: includes/helpers.php
 * Proyek     : Sistem Informasi Kafe (Cysto Cafe) - PBL
 * ==============================================================================
 * Fitur:
 * 1. Sanitasi teks input/output untuk mencegah serangan XSS.
 * 2. Request QRIS Resmi ke Midtrans Core API (Sandbox Mode).
 * 3. Pengecekan status transaksi ke Midtrans secara realtime.
 * ==============================================================================
 */

/**
 * ------------------------------------------------------------------------------
 * FUNGSI 1: SANITASI OUTPUT HTML (XSS PROTECTION)
 * ------------------------------------------------------------------------------
 */
function e($value)
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function label_meja($meja)
{
    $s = trim((string)($meja ?? ''));
    if (strtolower($s) === 'take away' || strtolower($s) === 'takeaway') {
        return 'Take Away';
    }
    return 'Meja ' . $s;
}

/**
 * ------------------------------------------------------------------------------
 * FUNGSI 2: BUAT TRANSAKSI QRIS RESMI VIA MIDTRANS CORE API
 * ------------------------------------------------------------------------------
 * Mengembalikan gambar QR Code resmi dari Midtrans beserta string QRIS EMVCo-nya.
 *
 * @param string $order_id     ID unik pesanan kafe
 * @param int|float $gross_amount Total tagihan pesanan
 * @return array|false Informasi transaksi QRIS dari Midtrans
 */
function buat_midtrans_qris($order_id, $gross_amount)
{
    static $config = null;
    if ($config === null) {
        $config = require __DIR__ . '/config.php';
    }

    $server_key = $config['midtrans_server_key'] ?? '';
    if (empty($server_key)) {
        return false;
    }

    $is_prod = $config['midtrans_is_production'] ?? false;
    $url = $is_prod 
        ? 'https://api.midtrans.com/v2/charge' 
        : 'https://api.sandbox.midtrans.com/v2/charge';

    $payload = [
        'payment_type' => 'qris',
        'transaction_details' => [
            'order_id'     => $order_id . '-' . time(),
            'gross_amount' => (int)$gross_amount
        ],
        'qris' => [
            'acquirer' => 'gopay'
        ]
    ];

    $auth = base64_encode($server_key . ':');
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Accept: application/json',
        'Authorization: Basic ' . $auth
    ]);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    $res = curl_exec($ch);
    curl_close($ch);

    $json = json_decode($res, true);
    if (!empty($json['actions'][0]['url'])) {
        return [
            'midtrans_order_id' => $json['order_id'],
            'qr_image_url'      => $json['actions'][0]['url'],
            'qr_string'         => $json['qr_string'] ?? '',
            'transaction_id'    => $json['transaction_id'] ?? ''
        ];
    }

    return false;
}

/**
 * ------------------------------------------------------------------------------
 * FUNGSI 3A: QRIS UNTUK SATU PESANAN (DENGAN CACHE SESI)
 * ------------------------------------------------------------------------------
 * buat_midtrans_qris() membuat charge baru di Midtrans setiap kali dipanggil,
 * sehingga refresh halaman menghasilkan QR baru dan charge lama jadi yatim.
 * Fungsi ini menyimpan hasil charge per order_id di sesi pelanggan sehingga QR
 * yang tampil stabil selama satu kunjungan.
 *
 * @param string $order_id      ID unik pesanan kafe
 * @param int|float $gross_amount Total tagihan pesanan
 * @return array|false Informasi QRIS dari Midtrans
 */
function qris_untuk_pesanan($order_id, $gross_amount)
{
    $kunci = 'midtrans_qris_' . $order_id;

    if (!empty($_SESSION[$kunci]) && is_array($_SESSION[$kunci])) {
        return $_SESSION[$kunci];
    }

    $data = buat_midtrans_qris($order_id, $gross_amount);
    if ($data !== false) {
        $_SESSION[$kunci] = $data;
    }

    return $data;
}

/**
 * Buang cache QRIS sebuah pesanan (dipanggil saat pembayaran sudah lunas).
 */
function lupakan_qris_pesanan($order_id)
{
    unset($_SESSION['midtrans_qris_' . $order_id]);
}

/**
 * ------------------------------------------------------------------------------
 * FUNGSI 3: CEK STATUS TRANSAKSI KE MIDTRANS
 * ------------------------------------------------------------------------------
 * Digunakan untuk mengecek apakah pelanggan sudah membayar QRIS di simulator.
 */
function cek_status_midtrans($midtrans_order_id)
{
    static $config = null;
    if ($config === null) {
        $config = require __DIR__ . '/config.php';
    }

    $server_key = $config['midtrans_server_key'] ?? '';
    if (empty($server_key) || empty($midtrans_order_id)) {
        return false;
    }

    $is_prod = $config['midtrans_is_production'] ?? false;
    $url = $is_prod 
        ? "https://api.midtrans.com/v2/{$midtrans_order_id}/status" 
        : "https://api.sandbox.midtrans.com/v2/{$midtrans_order_id}/status";

    $auth = base64_encode($server_key . ':');
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Accept: application/json',
        'Authorization: Basic ' . $auth
    ]);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $res = curl_exec($ch);
    curl_close($ch);

    $json = json_decode($res, true);
    return $json['transaction_status'] ?? 'pending';
}

/**
 * ------------------------------------------------------------------------------
 * FUNGSI 4: VALIDASI DAN PEMETAAN UUID MEJA KE NOMOR MEJA FISIK
 * ------------------------------------------------------------------------------
 * Mencegah ID Enumeration. Mengunci akses agar parameter angka biasa (seperti ?meja=9)
 * DITOLAK otomatis. Hanya menerima UUID resmi yang terdaftar bagi stakeholder.
 *
 * @param PDO|null $pdo Instance koneksi database
 * @param string $id_meja String UUID dari parameter URL
 * @return int|false Nomor meja fisik jika valid, atau false jika ditolak/tidak valid
 */
function peta_meja_resmi()
{
    // Daftar Pemetaan UUID Meja Resmi Stakeholder (Meja 1 s.d 10)
    return [
        'c8a1b2c3-4d5e-4f6a-8b9c-1d2e3f4a5b01' => 1,
        'd9b2c3d4-5e6f-4a7b-9c0d-2e3f4a5b6c02' => 2,
        'e0c3d4e5-6f7a-4b8c-0d1e-3f4a5b6c7d03' => 3,
        'f1d4e5f6-7a8b-4c9d-1e2f-4a5b6c7d8e04' => 4,
        'a2e5f6a7-8b9c-4d0e-2f3a-5b6c7d8e9f05' => 5,
        'b3f6a7b8-9c0d-4e1f-3a4b-6c7d8e9f0a06' => 6,
        'c4a7b8c9-0d1e-4f2a-4b5c-7d8e9f0a1b07' => 7,
        'd5b8c9d0-1e2f-4a3b-5c6d-8e9f0a1b2c08' => 8,
        'e6c9d0e1-2f3a-4b4c-6d7e-9f0a1b2c3d09' => 9,
        'f7d0e1f2-3a4b-4c5d-7e8f-0a1b2c3d4e10' => 10,
    ];
}

function validasi_dan_ambil_meja($pdo, $id_meja)
{
    $id_meja = trim((string)$id_meja);

    if (strtolower($id_meja) === 'take away' || strtolower($id_meja) === 'takeaway') {
        return 'Take Away';
    }

// 1. BLOKIR KERAS JIKA BERUPA ANGKA LANGSUNG (Misal ?meja=9, ?meja=1, dsb)
    if (empty($id_meja) || preg_match('/^\d+$/', $id_meja) || is_numeric($id_meja)) {
        return false;
    }

    // 2. Daftar Pemetaan UUID Meja Resmi Stakeholder (Meja 1 s.d 10)
    $daftar_meja_resmi = peta_meja_resmi();

    // 3. Cek ke tabel meja di database jika koneksi tersedia
    if ($pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare("SELECT nomor_meja FROM meja WHERE id_meja = :id LIMIT 1");
            $stmt->execute([':id' => $id_meja]);
            $nomor = $stmt->fetchColumn();
            if ($nomor !== false) {
                return (int)$nomor;
            }
        } catch (Exception $e) {
            // Jika tabel meja belum dieksekusi di database, lanjutkan ke daftar resmi
        }
    }

    // 4. Cek ke daftar pemetaan resmi
    if (isset($daftar_meja_resmi[$id_meja])) {
        return (int)$daftar_meja_resmi[$id_meja];
    }

    // Tidak ditemukan di daftar resmi
    return false;
}

/**
 * ------------------------------------------------------------------------------
 * FUNGSI 5: PEMETAAN BALIK NOMOR MEJA FISIK KE UUID
 * ------------------------------------------------------------------------------
 * Kebalikan dari validasi_dan_ambil_meja(). Dipakai saat URL menu dibangun dari
 * data pesanan (pesanan.id_meja menyimpan nomor fisik int, bukan UUID).
 * Menu.php menolak angka murni, sehingga redirect harus dikonversi dulu ke UUID.
 *
 * @param PDO|null $pdo Instance koneksi database
 * @param string $nomor_meja Nomor meja fisik (misal "5") atau string UUID/takeaway
 * @return string|false UUID meja, 'Take Away', atau false jika tidak ada pemetaan
 */
function uuid_dari_nomor_meja($pdo, $nomor_meja)
{
    $nomor = trim((string)$nomor_meja);

    if ($nomor === '') {
        return false;
    }

    if (strtolower($nomor) === 'take away' || strtolower($nomor) === 'takeaway') {
        return 'Take Away';
    }

    // Sudah berupa UUID resmi (atau takeaway), pakai apa adanya
    if (validasi_dan_ambil_meja($pdo, $nomor) !== false) {
        return $nomor;
    }

    // Bukan digit murni dan bukan UUID resmi -> tidak ada pemetaan
    if (!preg_match('/^\d+$/', $nomor)) {
        return false;
    }

    // 1. Cek ke tabel meja di database jika koneksi tersedia
    if ($pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare("SELECT id_meja FROM meja WHERE nomor_meja = :nomor LIMIT 1");
            $stmt->execute([':nomor' => (int)$nomor]);
            $uuid = $stmt->fetchColumn();
            if ($uuid !== false && $uuid !== null && trim((string)$uuid) !== '') {
                return (string)$uuid;
            }
        } catch (Exception $e) {
            // Jika tabel meja belum dieksekusi di database, lanjutkan ke daftar resmi
        }
    }

    // 2. Fallback: balikkan daftar pemetaan resmi
    $peta_balik = array_flip(peta_meja_resmi());

    return $peta_balik[(int)$nomor] ?? false;
}