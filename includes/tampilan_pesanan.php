<?php
/**
 * ==============================================================================
 * MODUL TAMPILAN KARTU PESANAN (dipakai bersama)
 * Lokasi File: includes/tampilan_pesanan.php
 * Proyek     : Sistem Informasi Kafe (Cysto Cafe) - PBL
 * ==============================================================================
 * Dua mode render:
 *   - kartu_pesanan_ringkas(): kartu ringkas di halaman status-pesanan.php
 *   - kartu_pesanan_detail():  kartu lengkap (ada catatan & total) di order-detail.php
 * Keduanya memakai struktur Order ID / tanggal / item / total dari frame Figma
 * StatusTable dan OrderDetail-*.
 * ==============================================================================
 */

/**
 * Format rupiah tanpa desimal: Rp 18.000
 */
function rupiah($nilai)
{
    return 'Rp ' . number_format((float)$nilai, 0, ',', '.');
}

/**
 * Tanggal & jam pesanan dalam Bahasa Indonesia: "Senin, 30 Februari 2067" / "17:08:45"
 */
function tanggal_pesan($waktu)
{
    $hari = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
    $bulan = [
        1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'
    ];
    $ts = strtotime((string)$waktu);

    return $hari[(int)date('w', $ts)] . ', ' . (int)date('j', $ts) . ' '
         . $bulan[(int)date('n', $ts)] . ' ' . date('Y', $ts);
}

/**
 * Bagian kepala kartu: Order ID di kiri, tanggal + jam di kanan
 */
function kepala_kartu_pesanan(array $pesanan)
{
    ?>
    <div class="order-card-head">
        <div>
            <span class="oc-label">Order ID</span>
            <span class="oc-id"><?= e($pesanan['id_pesanan']) ?></span>
        </div>
        <div class="oc-date">
            <strong><?= e(tanggal_pesan($pesanan['waktu_pesan'])) ?></strong>
            <span><?= e(date('H:i:s', strtotime($pesanan['waktu_pesan']))) ?></span>
        </div>
    </div>
    <?php
}

/**
 * Kartu ringkas untuk daftar status pesanan (tanpa baris catatan & total).
 *
 * @param array $pesanan Baris pesanan: id_pesanan, waktu_pesan, total, status
 * @param array $items   Daftar item: nama, jumlah, harga_satuan, subtotal, catatan
 */
function kartu_pesanan_ringkas(array $pesanan, array $items)
{
    ?>
    <article class="order-card">
        <?= kepala_kartu_pesanan($pesanan) ?>

        <div class="order-card-items">
            <?php if (empty($items)): ?>
                <div class="oc-item">
                    <div class="oc-item-main">
                        <span class="oc-item-name">Detail item tidak tersedia</span>
                    </div>
                </div>
            <?php else: ?>
                <?php foreach ($items as $item): ?>
                    <div class="oc-item">
                        <div class="oc-item-main">
                            <span class="oc-item-name"><?= e($item['nama']) ?></span>
                        </div>
                        <span class="oc-item-price"><?= e(rupiah($item['harga_satuan'])) ?></span>
                        <span class="oc-item-qty"><?= (int)$item['jumlah'] ?>x</span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <div class="order-card-foot">
            <span class="oc-total">Total : <?= e(rupiah($pesanan['total'])) ?></span>
            <a class="btn-detail" href="order-detail.php?order_id=<?= urlencode($pesanan['id_pesanan']) ?>">Detail</a>
        </div>
    </article>
    <?php
}

/**
 * Kartu lengkap untuk halaman detail pesanan (ada baris catatan & baris total).
 *
 * @param array $pesanan Baris pesanan: id_pesanan, waktu_pesan, total, status
 * @param array $items   Daftar item: nama, jumlah, harga_satuan, subtotal, catatan
 */
function kartu_pesanan_detail(array $pesanan, array $items)
{
    ?>
    <article class="order-card order-card-detail">
        <?= kepala_kartu_pesanan($pesanan) ?>

        <div class="order-card-items">
            <?php if (empty($items)): ?>
                <div class="oc-item">
                    <div class="oc-item-main">
                        <span class="oc-item-name">Detail item tidak tersedia</span>
                    </div>
                </div>
            <?php else: ?>
                <?php foreach ($items as $item): ?>
                    <div class="oc-item">
                        <div class="oc-item-main">
                            <span class="oc-item-name"><?= e($item['nama']) ?></span>
                            <span class="oc-item-sub"><?= (int)$item['jumlah'] ?>x <?= e(rupiah($item['harga_satuan'])) ?></span>
                        </div>
                        <span class="oc-item-price"><?= e(rupiah($item['subtotal'])) ?></span>
                    </div>
                    <?php if (!empty($item['catatan'])): ?>
                        <div class="oc-item oc-item-note">Catatan : <?= e($item['catatan']) ?></div>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <div class="order-card-total">
            <span>Total</span>
            <span><?= e(rupiah($pesanan['total'])) ?></span>
        </div>
    </article>
    <?php
}
