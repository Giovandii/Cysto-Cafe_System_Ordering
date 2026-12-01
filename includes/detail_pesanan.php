<?php
/**
 * includes/detail_pesanan.php
 * Dipakai UrusPesanan.php dan RiwayatPesanan.php untuk mengisi popup detail pesanan.
 * Membutuhkan fungsi e() dari includes/helpers.php.
 */

/** Ambil satu pesanan beserta item-itemnya. Mengembalikan null bila tidak ditemukan. */
function ambil_detail_pesanan(PDO $pdo, string $id): ?array
{
    if ($id === '') return null;

    $st = $pdo->prepare("
        SELECT p.*,
               t.metode          AS metode_trx,
               t.total_bayar     AS total_transaksi,
               t.waktu_transaksi AS waktu_transaksi,
               t.kasir_username  AS kasir_username
        FROM pesanan p
        LEFT JOIN transaksi t ON p.id_pesanan = t.id_pesanan
        WHERE p.id_pesanan = :id
    ");
    $st->execute([':id' => $id]);
    $order = $st->fetch(PDO::FETCH_ASSOC);
    if (!$order) return null;

    $st = $pdo->prepare("
        SELECT d.id_detail, d.jumlah, d.harga_satuan, d.subtotal, d.catatan, m.nama AS nama_menu
        FROM detail_pesanan d
        JOIN menu m ON d.id_menu = m.id_menu
        WHERE d.id_pesanan = :id
        ORDER BY d.id_detail ASC
    ");
    $st->execute([':id' => $id]);

    return ['order' => $order, 'items' => $st->fetchAll(PDO::FETCH_ASSOC)];
}

/**
 * Cetak isi popup.
 * $mode 'urus'    : ada form ubah status + tombol Batal / Simpan Perubahan
 * $mode 'riwayat' : hanya baca + tombol Tutup / Cetak
 */
function render_detail_pesanan(array $d, string $mode = 'riwayat'): void
{
    $o     = $d['order'];
    $items = $d['items'];
    $urus  = ($mode === 'urus');
    $rp    = fn($n) => 'Rp' . number_format((float)$n, 0, ',', '.');

    // Metode pembayaran
    $metode_raw = trim((string)($o['metode_trx'] ?? ''));
    if ($metode_raw === '') $metode_raw = $urus ? 'Cash' : '-';
    $metode = strtoupper($metode_raw);

    // Total: pakai total transaksi bila sudah ada, kalau belum hitung kode unik QRIS (nomor meja)
    $subtotal = (float)$o['total'];
    $no_meja  = (int)$o['id_meja'];
    if (!empty($o['total_transaksi'])) {
        $total_final = (float)$o['total_transaksi'];
        $kode_unik   = max(0, $total_final - $subtotal);
    } else {
        $kode_unik   = ($metode === 'QRIS') ? $no_meja : 0;
        $total_final = $subtotal + $kode_unik;
    }

    // Status
    $status = strtolower((string)$o['status']);
    $label_status = ['selesai' => 'Selesai', 'diproses' => 'Diproses', 'batal' => 'Batal'][$status] ?? 'Menunggu Pembayaran';

    // Catatan: gabungan catatan tiap item
    $catatan = [];
    foreach ($items as $it) {
        if (!empty($it['catatan'])) $catatan[] = $it['nama_menu'] . ': ' . $it['catatan'];
    }

    $buka  = $urus ? '<form method="post" action="UrusPesanan.php" class="pop-form">' : '<div class="pop-form">';
    $tutup = $urus ? '</form>' : '</div>';
    ?>
    <?= $buka ?>
        <div class="pop-head">
            <span>Detail Pesanan : <?= e($o['id_pesanan']) ?></span>
            <button type="button" class="pop-x no-print" data-tutup aria-label="Tutup">&times;</button>
        </div>

        <p class="pop-print-only">Cafe Menu</p>

        <div class="pop-body">
            <!-- Kiri: daftar item -->
            <div class="pop-left">
                <h4 class="pop-judul">Daftar Item</h4>
                <table class="pop-table">
                    <thead>
                        <tr><th>No.</th><th>Nama Item</th><th>Jumlah</th><th>Harga</th><th>Subtotal</th></tr>
                    </thead>
                    <tbody>
                    <?php if (!$items): ?>
                        <tr><td colspan="5" class="pop-kosong">Tidak ada item pesanan.</td></tr>
                    <?php else: $no = 1; foreach ($items as $it): ?>
                        <tr>
                            <td><?= $no++ ?></td>
                            <td><?= e($it['nama_menu']) ?></td>
                            <td><?= (int)$it['jumlah'] ?></td>
                            <td><?= $rp($it['harga_satuan']) ?></td>
                            <td><?= $rp($it['subtotal']) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>

                <div class="pop-total">
                    <?php if ($kode_unik > 0): ?>
                        <div class="pop-total-rinci">Subtotal Menu : <?= $rp($subtotal) ?></div>
                        <div class="pop-total-rinci">Kode Unik Meja <?= $no_meja ?> : + <?= $rp($kode_unik) ?></div>
                    <?php endif; ?>
                    <div>Total Bayar : <?= $rp($total_final) ?></div>
                </div>
            </div>

            <!-- Kanan: informasi, metode, catatan -->
            <div class="pop-right">
                <h4 class="pop-judul">Informasi Pesanan</h4>
                <dl class="pop-info">
                    <dt>ID Pesanan</dt><dd>: <?= e($o['id_pesanan']) ?></dd>
                    <dt>Waktu Pesanan</dt><dd>: <?= e(date('d-m-Y, H:i:s', strtotime($o['waktu_pesan']))) ?></dd>
                    <dt>Meja</dt><dd>: Meja <?= $no_meja ?></dd>
                    <?php if (!empty($o['nama_pemesan'])): ?>
                        <dt>Nama Pemesan</dt><dd>: <?= e($o['nama_pemesan']) ?></dd>
                    <?php endif; ?>
                    <?php if (!$urus): ?>
                        <dt>Status</dt><dd>: <?= e($label_status) ?></dd>
                        <?php if (!empty($o['waktu_transaksi'])): ?>
                            <dt>Dibayar</dt><dd>: <?= e(date('d-m-Y, H:i:s', strtotime($o['waktu_transaksi']))) ?></dd>
                        <?php endif; ?>
                        <?php if (!empty($o['kasir_username'])): ?>
                            <dt>Kasir</dt><dd>: <?= e($o['kasir_username']) ?></dd>
                        <?php endif; ?>
                    <?php endif; ?>
                </dl>

                <h4 class="pop-judul">Metode Pembayaran</h4>
                <div class="pop-pay">
                    <span class="pill<?= $metode === 'CASH' ? ' aktif' : '' ?>">Cash</span>
                    <span class="pill<?= $metode === 'QRIS' ? ' aktif' : '' ?>">QRIS</span>
                </div>

                <h4 class="pop-judul">Catatan Pesanan</h4>
                <textarea class="pop-catatan" readonly rows="3"><?= e(implode("\n", $catatan)) ?></textarea>

                <?php if ($urus): ?>
                    <input type="hidden" name="action" value="update_order">
                    <input type="hidden" name="id_pesanan" value="<?= e($o['id_pesanan']) ?>">
                    <input type="hidden" name="metode" value="<?= e($metode_raw) ?>">

                    <h4 class="pop-judul no-print">Status Pesanan</h4>
                    <select name="status" class="pop-select no-print">
                        <option value="menunggu_pembayaran" <?= $status === 'menunggu_pembayaran' ? 'selected' : '' ?>>Menunggu Pembayaran</option>
                        <option value="diproses" <?= $status === 'diproses' ? 'selected' : '' ?>>Diproses (Sedang Dimasak)</option>
                        <option value="selesai" <?= $status === 'selesai' ? 'selected' : '' ?>>Selesai (Sudah Lunas)</option>
                        <?php if ($status === 'batal'): ?>
                            <option value="batal" selected>Batal</option>
                        <?php endif; ?>
                    </select>
                <?php endif; ?>
            </div>
        </div>

        <div class="pop-foot no-print">
            <?php if ($urus): ?>
                <button type="button" class="pop-btn pop-btn-batal" data-tutup>Batal</button>
                <button type="submit" class="pop-btn pop-btn-simpan">Simpan Perubahan</button>
            <?php else: ?>
                <button type="button" class="pop-btn pop-btn-batal" data-tutup>Tutup</button>
                <button type="button" class="pop-btn pop-btn-simpan" data-cetak-popup>Cetak</button>
            <?php endif; ?>
        </div>
    <?= $tutup ?>
    <?php
}
