/* Popup detail pesanan: dipakai UrusPesanan.php dan RiwayatPesanan.php */
(function () {
    var dlg = document.getElementById('dlg-detail');
    var isi = document.getElementById('detail-isi');
    if (!dlg || !isi) return;

    var halaman = location.pathname;

    function muat(id) {
        var url = halaman + '?fragment=1&order_id=' + encodeURIComponent(id);
        return fetch(url, { credentials: 'same-origin' }).then(function (r) {
            if (r.status === 401) { location.href = 'Login.php'; throw new Error('sesi habis'); }
            if (!r.ok) throw new Error('gagal memuat');
            return r.text();
        });
    }

    function buka(id, cetak) {
        isi.innerHTML = '<p class="pop-loading">Memuat detail pesanan...</p>';
        if (!dlg.open) dlg.showModal();

        muat(id).then(function (html) {
            isi.innerHTML = html;
            if (cetak) setTimeout(function () { window.print(); }, 150);
        }).catch(function () {
            isi.innerHTML = '<p class="pop-error">Detail pesanan tidak bisa dimuat. Muat ulang halaman lalu coba lagi.</p>' +
                            '<div class="pop-foot"><button type="button" class="pop-btn pop-btn-batal" data-tutup>Tutup</button></div>';
        });
    }

    document.addEventListener('click', function (ev) {
        var pemicu = ev.target.closest('[data-detail]');
        if (pemicu) {
            ev.preventDefault();
            buka(pemicu.getAttribute('data-detail'), pemicu.getAttribute('data-cetak') === '1');
            return;
        }
        if (ev.target.closest('[data-cetak-popup]')) { window.print(); return; }
        if (ev.target.closest('[data-tutup]')) { dlg.close(); }
    });

    // klik di luar kotak popup menutupnya
    dlg.addEventListener('click', function (ev) {
        if (ev.target === dlg) dlg.close();
    });

    // buka otomatis bila halaman dimuat dengan ?order_id=
    var awal = dlg.getAttribute('data-awal');
    if (awal) buka(awal, false);
})();
