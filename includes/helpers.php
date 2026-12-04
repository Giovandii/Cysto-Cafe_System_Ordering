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
 * 4. Pembatasan isi keranjang sesuai stok menu.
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
    //curl_close($ch);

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
    //curl_close($ch);

    $json = json_decode($res, true);
    return $json['transaction_status'] ?? 'pending';
}

/**
 * ------------------------------------------------------------------------------
 * FUNGSI 4: VALIDASI DAN PEMETAAN UUID MEJA KE NOMOR MEJA FISIK
 * ------------------------------------------------------------------------------
 * Mencegah ID Enumeration. Mengunci akses agar parameter angka biasa (seperti ?meja=9)
 * DITOLAK otomatis. Hanya menerima UUID resmi yang terdaftar bagi stakeholder.
 * Kolom meja.nomor_meja bertipe VARCHAR, sehingga nomor meja dikembalikan sebagai string.
 */
function peta_meja_resmi()
{
    // Daftar Pemetaan UUID Meja Resmi Stakeholder (nomor_meja VARCHAR)
    return [
        'c8a1b2c3-4d5e-4f6a-8b9c-1d2e3f4a5b01' => '1',
        'd9b2c3d4-5e6f-4a7b-9c0d-2e3f4a5b6c02' => '2',
        'e0c3d4e5-6f7a-4b8c-0d1e-3f4a5b6c7d03' => '3',
        'f1d4e5f6-7a8b-4c9d-1e2f-4a5b6c7d8e04' => '4',
        'a2e5f6a7-8b9c-4d0e-2f3a-5b6c7d8e9f05' => '5',
        'b3f6a7b8-9c0d-4e1f-3a4b-6c7d8e9f0a06' => '6',
        'c4a7b8c9-0d1e-4f2a-4b5c-7d8e9f0a1b07' => '7',
        'd5b8c9d0-1e2f-4a3b-5c6d-8e9f0a1b2c08' => '8',
        'e6c9d0e1-2f3a-4b4c-6d7e-9f0a1b2c3d09' => '9',
        'f7d0e1f2-3a4b-4c5d-7e8f-0a1b2c3d4e10' => '10',
    ];
}

/**
 * @param PDO|null $pdo Instance koneksi database
 * @param string $id_meja String UUID dari parameter URL
 * @return string|false Nomor meja (string), 'Take Away', atau false jika ditolak
 */
function validasi_dan_ambil_meja($pdo, $id_meja)
{
    $id_meja = trim((string)$id_meja);

    if (strtolower($id_meja) === 'take away' || strtolower($id_meja) === 'takeaway') {
        return 'Take Away';
    }

    // 1. BLOKIR KERAS JIKA BERUPA ANGKA LANGSUNG (Misal ?meja=9, ?meja=1, dsb)
    if ($id_meja === '' || preg_match('/^\d+$/', $id_meja) || is_numeric($id_meja)) {
        return false;
    }

    // 2. Cek ke tabel meja di database jika koneksi tersedia
    if ($pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare("SELECT nomor_meja FROM meja WHERE id_meja = :id LIMIT 1");
            $stmt->execute([':id' => $id_meja]);
            $nomor = $stmt->fetchColumn();
            if ($nomor !== false && $nomor !== null && trim((string)$nomor) !== '') {
                return trim((string)$nomor);
            }
        } catch (Exception $e) {
            // Jika tabel meja belum dieksekusi di database, lanjutkan ke daftar resmi
        }
    }

    // 3. Cek ke daftar pemetaan resmi
    $daftar_meja_resmi = peta_meja_resmi();
    if (isset($daftar_meja_resmi[$id_meja])) {
        return (string)$daftar_meja_resmi[$id_meja];
    }

    // Tidak ditemukan di daftar resmi
    return false;
}

/**
 * ------------------------------------------------------------------------------
 * FUNGSI 5: PEMETAAN BALIK NOMOR MEJA FISIK KE UUID
 * ------------------------------------------------------------------------------
 * Kebalikan dari validasi_dan_ambil_meja(). Dipakai saat URL menu dibangun dari
 * data pesanan (pesanan.id_meja menyimpan nomor meja, bukan UUID).
 * Menu.php menolak angka murni, sehingga redirect harus dikonversi dulu ke UUID.
 *
 * @param PDO|null $pdo Instance koneksi database
 * @param string $nomor_meja Nomor meja (misal "5") atau string UUID/takeaway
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

    // Sudah berupa UUID resmi, pakai apa adanya
    if (validasi_dan_ambil_meja($pdo, $nomor) !== false) {
        return $nomor;
    }

    // 1. Cek ke tabel meja (bind sebagai string karena kolom VARCHAR)
    if ($pdo instanceof PDO) {
        try {
            $stmt = $pdo->prepare("SELECT id_meja FROM meja WHERE nomor_meja = :nomor LIMIT 1");
            $stmt->execute([':nomor' => $nomor]);
            $uuid = $stmt->fetchColumn();
            if ($uuid !== false && $uuid !== null && trim((string)$uuid) !== '') {
                return (string)$uuid;
            }
        } catch (Exception $e) {
            // Jika tabel meja belum dieksekusi di database, lanjutkan ke daftar resmi
        }
    }

    // 2. Fallback: cari di daftar resmi (perbandingan string ketat)
    $uuid = array_search($nomor, peta_meja_resmi(), true);
    return $uuid !== false ? $uuid : false;
}

/**
 * ------------------------------------------------------------------------------
 * FUNGSI 6: PEMBATASAN KERANJANG SESUAI STOK
 * ------------------------------------------------------------------------------
 */

/** Stok terkini beberapa menu sekaligus: [id_menu => stok] */
function ambil_stok_menu(PDO $pdo, array $id_menu_list): array
{
    $ids = array_values(array_unique(array_map('intval', $id_menu_list)));
    if (empty($ids)) {
        return [];
    }

    $ph   = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT id_menu, stok FROM menu WHERE id_menu IN ($ph)");
    $stmt->execute($ids);

    $hasil = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $hasil[(int)$r['id_menu']] = max(0, (int)$r['stok']);
    }
    return $hasil;
}

/** Total porsi satu menu di keranjang (gabungan semua varian catatan) */
function qty_menu_di_keranjang(array $keranjang, int $id_menu): int
{
    $total = 0;
    foreach ($keranjang as $item) {
        if ((int)$item['id_menu'] === $id_menu) {
            $total += (int)$item['jumlah'];
        }
    }
    return $total;
}

/**
 * Pangkas isi keranjang supaya tidak melebihi stok terkini
 * (stok bisa berkurang karena dipesan pelanggan lain / diubah admin).
 * @return string[] Pesan untuk ditampilkan ke pelanggan
 */
function sesuaikan_keranjang_dengan_stok(PDO $pdo): array
{
    if (empty($_SESSION['keranjang'])) {
        return [];
    }

    $stok     = ambil_stok_menu($pdo, array_column($_SESSION['keranjang'], 'id_menu'));
    $terpakai = [];
    $pesan    = [];

    foreach ($_SESSION['keranjang'] as $key => $item) {
        $id   = (int)$item['id_menu'];
        $sisa = ($stok[$id] ?? 0) - ($terpakai[$id] ?? 0);

        if ($sisa <= 0) {
            unset($_SESSION['keranjang'][$key]);
            $pesan[$id] = $item['nama'] . ' sudah habis, dihapus dari keranjang.';
            continue;
        }

        if ((int)$item['jumlah'] > $sisa) {
            $_SESSION['keranjang'][$key]['jumlah'] = $sisa;
            $pesan[$id] = 'Stok ' . $item['nama'] . ' hanya ' . $stok[$id] . ' porsi, jumlah disesuaikan.';
        }

        $terpakai[$id] = ($terpakai[$id] ?? 0) + (int)$_SESSION['keranjang'][$key]['jumlah'];
    }

    return array_values($pesan);
}