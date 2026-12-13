DROP MATERIALIZED VIEW IF EXISTS mv_status_pesanan_meja, mv_detail_pesanan_lengkap, mv_status_pesanan_id;

ALTER TABLE pesanan ALTER COLUMN id_meja TYPE VARCHAR(50) USING id_meja::VARCHAR(50);

CREATE MATERIALIZED VIEW mv_status_pesanan_meja AS
SELECT pesanan.id_meja,
       count(pesanan.id_pesanan) AS total_pesanan,
       count(CASE WHEN pesanan.status::text = 'menunggu_pembayaran'::text THEN 1 ELSE NULL::integer END) AS jml_menunggu,
       count(CASE WHEN pesanan.status::text = 'diproses'::text THEN 1 ELSE NULL::integer END) AS jml_diproses,
       count(CASE WHEN pesanan.status::text = 'selesai'::text THEN 1 ELSE NULL::integer END) AS jml_selesai,
       count(CASE WHEN pesanan.status::text = 'batal'::text THEN 1 ELSE NULL::integer END) AS jml_batal,
       COALESCE(sum(CASE WHEN pesanan.status::text = 'selesai'::text THEN pesanan.total ELSE 0::numeric END), 0::numeric) AS total_omset_meja,
       max(pesanan.waktu_pesan) AS pesanan_terakhir
FROM pesanan
GROUP BY pesanan.id_meja;

CREATE MATERIALIZED VIEW mv_detail_pesanan_lengkap AS
SELECT dp.id_pesanan,
       p.id_meja,
       p.status AS status_pesanan,
       p.waktu_pesan,
       count(dp.id_detail) AS total_ragam_menu,
       sum(dp.jumlah) AS total_item_dipesan,
       p.total AS total_tagihan_pesanan,
       string_agg(concat(dp.jumlah, 'x ', m.nama,
           CASE
               WHEN dp.catatan IS NOT NULL AND dp.catatan::text <> ''::text THEN concat(' (', dp.catatan, ')')
               ELSE ''::text
           END), ', '::text) AS daftar_menu_pesanan
FROM detail_pesanan dp
JOIN pesanan p ON dp.id_pesanan::text = p.id_pesanan::text
JOIN menu m ON dp.id_menu = m.id_menu
GROUP BY dp.id_pesanan, p.id_meja, p.status, p.waktu_pesan, p.total;

CREATE MATERIALIZED VIEW mv_status_pesanan_id AS
SELECT p.id_pesanan,
       p.id_meja,
       p.status AS status_pesanan,
       p.waktu_pesan,
       p.total AS total_tagihan,
       COALESCE(t.metode, 'Belum Bayar'::character varying) AS metode_bayar,
       COALESCE(t.id_transaksi, '-'::character varying) AS id_transaksi,
       t.waktu_transaksi,
       t.kasir_username
FROM pesanan p
LEFT JOIN transaksi t ON p.id_pesanan::text = t.id_pesanan::text;