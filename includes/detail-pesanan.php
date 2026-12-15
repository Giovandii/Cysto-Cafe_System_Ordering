<?php
/**
 * Mengambil data lengkap pesanan beserta item menu dan transaksi.
 */
function ambil_detail_pesanan(PDO $pdo, string $id_pesanan): ?array
{
    if ($id_pesanan === '') return null;

    $st = $pdo->prepare("
        SELECT p.id_pesanan, p.waktu_pesan, p.id_meja, p.total, p.status,
               COALESCE(t.metode, 'tunai') AS metode,
               t.terbayar, t.kembali, t.waktu_transaksi, t.kasir_username
        FROM pesanan p
        LEFT JOIN transaksi t ON p.id_pesanan = t.id_pesanan
        WHERE p.id_pesanan = :id
        LIMIT 1
    ");
    $st->execute([':id' => $id_pesanan]);
    $order = $st->fetch(PDO::FETCH_ASSOC);
    if (!$order) return null;

    $stItems = $pdo->prepare("
        SELECT d.id_detail, d.jumlah, d.harga_satuan, d.subtotal, d.catatan, m.nama AS nama_menu
        FROM detail_pesanan d
        JOIN menu m ON d.id_menu = m.id_menu
        WHERE d.id_pesanan = :id
        ORDER BY d.id_detail ASC
    ");
    $stItems->execute([':id' => $id_pesanan]);
    $items = $stItems->fetchAll(PDO::FETCH_ASSOC);

    return [
        'order' => $order,
        'items' => $items,
    ];
}

/**
 * Merender isi HTML popup detail pesanan untuk urus-pesanan ('urus') atau riwayat-pesanan ('riwayat').
 */
function render_detail_pesanan(array $detail, string $mode = 'urus'): void
{
    $o      = $detail['order'];
    $items  = $detail['items'];
    $role   = strtolower($_SESSION['role'] ?? 'kasir');
    $isDapur = ($role === 'dapur');
    $isAdmin = ($role === 'admin');
    $isRiwayat = ($mode === 'riwayat');

    $total     = (float)$o['total'];
    $metodeRaw = strtolower((string)($o['metode'] ?? 'tunai'));
    $isQris    = ($metodeRaw === 'qris');
    $statusNow = strtolower((string)$o['status']);

    // Uang diterima & kembalian awal
    if ($isQris) {
        $uangDiterima = $total;
        $kembalian    = 0;
    } else {
        $uangDiterima = isset($o['terbayar']) && $o['terbayar'] !== null ? (float)$o['terbayar'] : 0;
        $kembalian    = isset($o['kembali']) && $o['kembali'] !== null
            ? (float)$o['kembali']
            : ($uangDiterima > 0 ? max(0, $uangDiterima - $total) : 0);
    }

    // Dapur atau QRIS atau Riwayat tidak bisa mengubah nominal uang diterima
    $lockUang = ($isRiwayat || $isDapur || $isQris);

    $fmt = fn($n) => 'Rp' . number_format((float)$n, 0, ',', '.');
    $fmtAngka = fn($n) => $n > 0 ? number_format((float)$n, 0, ',', '.') : '';
    ?>
    <div class="pop-print-only">Struk Pesanan - Cafe Menu</div>

    <div class="pop-head">
        <span><?= $isRiwayat ? 'Rincian Riwayat Order' : 'Detail/Edit Order' ?>: ID <?= e($o['id_pesanan']) ?> (<?= e(label_meja($o['id_meja'])) ?>)</span>
        <button type="button" class="pop-x no-print" data-tutup aria-label="Tutup">&times;</button>
    </div>

    <form method="POST" action="" id="pop-order-form">
        <input type="hidden" name="action" value="update_order">
        <input type="hidden" name="id_pesanan" value="<?= e($o['id_pesanan']) ?>">
        <input type="hidden" name="metode" value="<?= e($o['metode']) ?>">

        <div class="pop-body">
            <!-- KIRI: TABEL ITEM + TOTAL -->
            <div class="pop-left">
                <table class="pop-table">
                    <thead>
                        <tr>
                            <th>No.</th>
                            <th>Nama Item</th>
                            <th>Jumlah</th>
                            <th>Harga</th>
                            <th>Subtotal</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($items)): ?>
                            <tr><td colspan="5" class="pop-kosong">Tidak ada rincian item.</td></tr>
                        <?php else: $no = 1; foreach ($items as $it): ?>
                            <tr>
                                <td><?= $no++ ?></td>
                                <td><strong><?= e($it['nama_menu']) ?></strong></td>
                                <td><?= (int)$it['jumlah'] ?></td>
                                <td><?= $fmt($it['harga_satuan']) ?></td>
                                <td><?= $fmt($it['subtotal']) ?></td>
                            </tr>
                            <?php if (!empty(trim((string)($it['catatan'] ?? '')))): ?>
                                <tr class="pop-subrow">
                                    <td colspan="5">Catatan : <?= e($it['catatan']) ?></td>
                                </tr>
                            <?php endif; ?>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>

                <div class="pop-total">
                    Total Bayar : <?= $fmt($total) ?>
                </div>
            </div>

            <!-- KANAN: TIPE PEMBAYARAN, UANG DITERIMA, KEMBALIAN, STATUS -->
            <div class="pop-right">
                <p class="pop-judul">Tipe Pembayaran</p>
                <div class="pop-pay">
                    <span class="pill <?= !$isQris ? 'aktif' : '' ?>">Cash</span>
                    <span class="pill <?= $isQris ? 'aktif' : '' ?>">QRIS</span>
                </div>

                <p class="pop-judul">Uang Diterima</p>
                <input type="text"
                       name="terbayar"
                       id="pop-uang-diterima"
                       class="pop-input <?= $lockUang ? 'is-locked' : '' ?>"
                       data-total="<?= (int)$total ?>"
                       data-qris="<?= $isQris ? '1' : '0' ?>"
                       inputmode="numeric"
                       placeholder="<?= $isQris ? $fmt($total) : 'Masukkan nominal...' ?>"
                       value="<?= $isQris ? $fmt($total) : $fmtAngka($uangDiterima) ?>"
                       <?= $lockUang ? 'readonly' : 'required' ?>>

                <?php if (!$lockUang): ?>
                    <div class="pop-nominals no-print">
                        <?php foreach ([10000, 20000, 50000, 100000] as $nom): ?>
                            <button type="button" class="pop-nominal-btn" data-nominal="<?= $nom ?>">
                                <?= number_format($nom, 0, ',', '.') ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <p class="pop-judul">Kembalian</p>
                <input type="text"
                       id="pop-kembalian"
                       class="pop-input is-locked"
                       value="<?= $isQris ? 'Rp0' : ($uangDiterima > 0 ? $fmt($kembalian) : 'Rp0') ?>"
                       readonly>
                <p class="pop-kurang" id="pop-kurang-info" hidden></p>

                <?php if (!$isRiwayat): ?>
                    <?php
                    if ($isDapur) {
                        $opsiStatus = [
                            'diproses' => 'Proses',
                            'selesai'  => 'Selesai',
                        ];
                        $statusDefault = ($statusNow === 'selesai') ? 'selesai' : 'diproses';
                    }  else if ($isAdmin) {
                        $opsiStatus = [
                            'menunggu_pembayaran' => 'Menunggu',
                            'diproses' => 'Proses',
                            'selesai'  => 'Selesai',
                        ];
                        // Pertahankan status sekarang; fallback ke 'menunggu_pembayaran' (cash) bila tidak dikenal.
                        // Tanpa ini $statusDefault kosong dan pesanan tersimpan dengan status '' (hilang dari semua tabel).
                        $statusDefault = in_array($statusNow, ['menunggu_pembayaran', 'diproses', 'selesai'], true)
                            ? $statusNow
                            : 'menunggu_pembayaran';
                    }
                    else {
                        $opsiStatus = [
                            'diproses'            => 'Proses',
                            'menunggu_pembayaran' => 'Menunggu',
                        ];
                        $statusDefault = ($statusNow === 'diproses') ? 'diproses' : 'menunggu_pembayaran';
                    }
                    ?>
                    <p class="pop-judul">Status</p>
                    <input type="hidden" name="status" id="pop-status-val" value="<?= e($statusDefault) ?>" required>
                    <div class="pop-status-group no-print">
                        <?php foreach ($opsiStatus as $val => $lbl): ?>
                            <button type="button"
                                    class="pop-status-pill <?= $statusDefault === $val ? 'aktif' : '' ?>"
                                    data-status-val="<?= e($val) ?>">
                                <?= e($lbl) ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="pop-judul">Info Transaksi</p>
                    <dl class="pop-info">
                        <dt>Status:</dt><dd><strong><?= ucfirst(str_replace('_', ' ', e($o['status']))) ?></strong></dd>
                        <dt>Waktu:</dt><dd><?= date('d-m-Y, H:i:s', strtotime($o['waktu_pesan'])) ?></dd>
                        <?php if (!empty($o['kasir_username'])): ?>
                            <dt>Petugas:</dt><dd><?= e($o['kasir_username']) ?></dd>
                        <?php endif; ?>
                    </dl>
                <?php endif; ?>
            </div>
        </div>

        <div class="pop-foot no-print">
            <?php if (!$isRiwayat): ?>
                <button type="button" class="pop-btn pop-btn-batal" data-tutup>Batal</button>
                <button type="submit" class="pop-btn pop-btn-simpan">Simpan</button>
            <?php else: ?>
                <button type="button" class="pop-btn pop-btn-batal" data-tutup>Tutup</button>
                <button type="button" class="pop-btn pop-btn-simpan" data-cetak-popup>Cetak</button>
            <?php endif; ?>
        </div>
    </form>
    <?php
}