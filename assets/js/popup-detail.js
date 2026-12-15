/* Popup detail pesanan: dipakai urus-pesanan.php dan riwayat-pesanan.php */
(function () {
    var dlg = document.getElementById('dlg-detail');
    var isi = document.getElementById('detail-isi');
    if (!dlg || !isi) return;

    var halaman = location.pathname;

    function formatRibuan(angka) {
        return String(angka).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }

    function ambilAngka(str) {
        var bersih = String(str || '').replace(/[^0-9]/g, '');
        return bersih === '' ? 0 : parseInt(bersih, 10);
    }

    function hitungKembalian() {
        var inpUang = document.getElementById('pop-uang-diterima');
        var inpKembali = document.getElementById('pop-kembalian');
        var infoKurang = document.getElementById('pop-kurang-info');
        if (!inpUang || !inpKembali) return;

        if (inpUang.getAttribute('data-qris') === '1') {
            inpKembali.value = 'Rp0';
            if (infoKurang) infoKurang.hidden = true;
            return;
        }

        var total = parseInt(inpUang.getAttribute('data-total') || '0', 10);
        var uang = ambilAngka(inpUang.value);

        if (uang === 0) {
            inpKembali.value = 'Rp0';
            if (infoKurang) infoKurang.hidden = true;
            return;
        }

        if (uang < total) {
            inpKembali.value = 'Rp0';
            if (infoKurang) {
                infoKurang.textContent = 'Uang kurang Rp' + formatRibuan(total - uang);
                infoKurang.hidden = false;
            }
        } else {
            inpKembali.value = 'Rp' + formatRibuan(uang - total);
            if (infoKurang) infoKurang.hidden = true;
        }
    }

    function muat(id) {
        var url = halaman + '?fragment=1&order_id=' + encodeURIComponent(id);
        return fetch(url, { credentials: 'same-origin' }).then(function (r) {
            if (r.status === 401) { location.href = 'login.php'; throw new Error('sesi habis'); }
            if (!r.ok) throw new Error('gagal memuat');
            return r.text();
        });
    }

    function buka(id, cetak) {
        isi.innerHTML = '<p class="pop-loading">Memuat detail pesanan...</p>';
        if (!dlg.open) dlg.showModal();

        muat(id).then(function (html) {
            isi.innerHTML = html;
            hitungKembalian();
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
        if (ev.target.closest('[data-tutup]')) { dlg.close(); return; }

        // Klik template nominal cepat (10.000, 20.000, 50.000, 100.000)
        var btnNom = ev.target.closest('[data-nominal]');
        if (btnNom) {
            var inpUang = document.getElementById('pop-uang-diterima');
            if (inpUang && !inpUang.readOnly) {
                var nom = parseInt(btnNom.getAttribute('data-nominal') || '0', 10);
                inpUang.value = formatRibuan(nom);
                isi.querySelectorAll('[data-nominal]').forEach(function (b) { b.classList.remove('aktif'); });
                btnNom.classList.add('aktif');
                hitungKembalian();
                inpUang.focus();
            }
            return;
        }

        // Klik pilihan status (Proses / Menunggu atau Proses / Selesai)
        var btnStatus = ev.target.closest('[data-status-val]');
        if (btnStatus) {
            var hiddenStatus = document.getElementById('pop-status-val');
            if (hiddenStatus) {
                hiddenStatus.value = btnStatus.getAttribute('data-status-val');
                isi.querySelectorAll('[data-status-val]').forEach(function (b) { b.classList.remove('aktif'); });
                btnStatus.classList.add('aktif');
            }
        }
    });

    // Hitung kembalian otomatis saat kasir mengetik manual di Uang Diterima
    document.addEventListener('input', function (ev) {
        if (ev.target && ev.target.id === 'pop-uang-diterima') {
            var angka = ambilAngka(ev.target.value);
            ev.target.value = angka > 0 ? formatRibuan(angka) : '';
            isi.querySelectorAll('[data-nominal]').forEach(function (b) { b.classList.remove('aktif'); });
            hitungKembalian();
        }
    });

    // Validasi saat submit: status wajib dipilih, uang diterima (cash) wajib diisi dan >= total.
    // Status tidak bisa hanya andalkan atribut required di hidden input (diabaikan browser),
    // jadi dicek eksplisit di sini dan divalidasi ulang di server (koneksi.php).
    document.addEventListener('submit', function (ev) {
        if (!ev.target || ev.target.id !== 'pop-order-form') return;

        var hiddenStatus = document.getElementById('pop-status-val');
        if (hiddenStatus && String(hiddenStatus.value || '').trim() === '') {
            ev.preventDefault();
            alert('Status pesanan wajib dipilih.');
            var pillPertama = isi.querySelector('[data-status-val]');
            if (pillPertama) pillPertama.focus();
            return;
        }

        var inpUang = document.getElementById('pop-uang-diterima');
        if (inpUang && !inpUang.readOnly && inpUang.getAttribute('data-qris') !== '1') {
            var total = parseInt(inpUang.getAttribute('data-total') || '0', 10);
            var uang = ambilAngka(inpUang.value);
            if (uang === 0) {
                ev.preventDefault();
                alert('Uang diterima wajib diisi.');
                inpUang.focus();
            } else if (uang < total) {
                ev.preventDefault();
                alert('Uang diterima masih kurang dari Total Bayar (Rp' + formatRibuan(total) + ').');
                inpUang.focus();
            }
        }
    });

    // klik di luar kotak popup menutupnya
    dlg.addEventListener('click', function (ev) {
        if (ev.target === dlg) dlg.close();
    });

    // buka otomatis bila halaman dimuat dengan ?order_id=
    var awal = dlg.getAttribute('data-awal');
    if (awal) buka(awal, false);
})();