@php
    $kolomUkuran = ['sphere' => 'SPH', 'cylinder' => 'CYL', 'axis' => 'AXIS', 'add' => 'ADD', 'mono_pd' => 'PD'];
    $sisiUkuran  = ['od' => 'OD (R)', 'os' => 'OS (L)'];

    // Kenaikan tiap kolom: SPH, CYL, dan ADD berkelipatan 0,25; AXIS dan PD bebas
    $langkah = ['sphere' => '0.25', 'cylinder' => '0.25', 'axis' => 'any', 'add' => '0.25', 'mono_pd' => 'any'];
@endphp

@push('styles')
<style>
    .psn-kotak { border: 1px solid #cfcfcf; border-radius: 10px; padding: 10px 12px; margin-bottom: 12px; background: #fafafa; }
    .psn-ukuran { width: 100%; font-size: .68rem; margin-bottom: 8px; }
    .psn-ukuran th { font-weight: 600; text-align: center; padding: 2px; white-space: nowrap; }
    .psn-ukuran td { padding: 2px; }
    .psn-ukuran input { padding: 2px 3px; font-size: .7rem; text-align: center; min-width: 0; }
    .psn-ukuran input[readonly] { background: #e9ecef; }
</style>
@endpush

{{-- Data umum pesanan --}}
<div class="row g-2 mb-3">
    <div class="col-5">
        <label class="form-label mb-1" style="font-size:.72rem">Estimasi selesai</label>
        <input type="date" name="pesanan[estimasi_selesai]" min="{{ now()->toDateString() }}"
               value="{{ old('pesanan.estimasi_selesai') }}" class="form-control form-control-sm">
    </div>
    <div class="col-7">
        <label class="form-label mb-1" style="font-size:.72rem">Keterangan</label>
        <input type="text" name="pesanan[keterangan]" maxlength="255" value="{{ old('pesanan.keterangan') }}"
               class="form-control form-control-sm" placeholder="Catatan pengerjaan (opsional)">
    </div>
</div>

{{-- Daftar kacamata (dibuat oleh JavaScript dari template di bawah) --}}
<div id="psn_daftar"></div>

<div class="d-flex align-items-center gap-2 mb-2">
    <button type="button" id="psn_tambah" class="btn btn-outline-primary btn-sm d-none" style="font-size:.75rem">
        <i class="bi bi-plus-lg"></i> Tambah kacamata
    </button>
    <span class="form-text m-0" id="psn_info_maks" style="font-size:.68rem"></span>
</div>
<div class="form-text" style="font-size:.68rem">
    SPH, CYL, dan ADD berkelipatan 0,25 (contoh: -2.25). Lensa yang sudah dipilih di satu kacamata tidak muncul lagi di kacamata lain.
    Lensa yang tidak dipilih dianggap dibawa pulang pelanggan.
</div>

{{-- Template satu kacamata: __I__ diganti nomor urut oleh JavaScript. Isi template tidak ikut terkirim. --}}
<template id="psn_template">
    <div class="psn-kotak" data-kotak>
        <div class="d-flex justify-content-between align-items-center mb-2">
            <strong class="psn-judul" style="font-size:.82rem">Kacamata</strong>
            <button type="button" class="btn btn-outline-danger btn-sm psn-hapus d-none" style="font-size:.68rem">
                <i class="bi bi-trash"></i> Hapus
            </button>
        </div>

        <div class="row g-2 mb-2">
            <div class="col-12">
                <label class="form-label mb-1" style="font-size:.72rem">Frame</label>
                <select name="pesanan[kacamata][__I__][frame_unit]" class="form-select form-select-sm psn-frame"></select>
            </div>
            <div class="col-6">
                <label class="form-label mb-1" style="font-size:.72rem">Lensa mata kanan (OD)</label>
                <select name="pesanan[kacamata][__I__][unit_od]" class="form-select form-select-sm psn-unit-od"></select>
            </div>
            <div class="col-6">
                <label class="form-label mb-1" style="font-size:.72rem">Lensa mata kiri (OS)</label>
                <select name="pesanan[kacamata][__I__][unit_os]" class="form-select form-select-sm psn-unit-os"></select>
            </div>
        </div>

        {{-- Sumber ukuran + tombol tukar --}}
        <div class="row g-2 mb-1 align-items-end">
            <div class="col-9">
                <label class="form-label mb-1" style="font-size:.72rem">Sumber ukuran</label>
                <select name="pesanan[kacamata][__I__][sumber_ukuran]" class="form-select form-select-sm psn-sumber">
                    <option value="nota">Ambil dari nota pembelian</option>
                    <option value="refraksi">Ambil dari riwayat refraksi</option>
                    <option value="manual">Isi ukuran manual</option>
                </select>
            </div>
            <div class="col-3 text-end">
                <button type="button" class="btn btn-light btn-sm psn-tukar" style="font-size:.68rem">
                    <i class="bi bi-arrow-left-right"></i> Tukar OD/OS
                </button>
            </div>
        </div>

        {{-- Dropdown refraksi: hanya tampil kalau sumber = riwayat refraksi --}}
        <div class="mb-1 psn-blok-ref d-none">
            <label class="form-label mb-1" style="font-size:.72rem">Pilih riwayat refraksi</label>
            <select name="pesanan[kacamata][__I__][refraksi_id]" class="form-select form-select-sm psn-ref"></select>
        </div>

        <div class="form-text mb-2 psn-ket-sumber" style="font-size:.66rem"></div>

        <table class="psn-ukuran">
            <thead>
                <tr><th></th>@foreach ($kolomUkuran as $label)<th>{{ $label }}</th>@endforeach</tr>
            </thead>
            <tbody>
                @foreach ($sisiUkuran as $sisi => $labelSisi)
                    <tr>
                        <th>{{ $labelSisi }}</th>
                        @foreach ($kolomUkuran as $kolom => $label)
                            <td>
                                <input type="number" step="{{ $langkah[$kolom] }}" class="form-control form-control-sm"
                                       name="pesanan[kacamata][__I__][{{ $sisi }}_{{ $kolom }}]"
                                       data-s="{{ $sisi }}" data-k="{{ $kolom }}">
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>

        <div class="row g-2">
            <div class="col-4">
                <label class="form-label mb-1" style="font-size:.72rem">PD total</label>
                <input type="number" step="any" name="pesanan[kacamata][__I__][pd_total]" data-k="pd_total"
                       class="form-control form-control-sm">
            </div>
        </div>
    </div>
</template>

{{-- Data untuk script di bawah --}}
<div id="psn_sumber" hidden
     data-refraksi="{{ json_encode($refraksiPerCustomer ?? []) }}"
     data-lama="{{ json_encode(old('pesanan.kacamata', [])) }}"></div>

@push('scripts')
<script>
(function () {
    var SISI  = ['od', 'os'];
    var KOLOM = ['sphere', 'cylinder', 'axis', 'add', 'mono_pd'];

    var KETERANGAN = {
        nota:     'SPH/CYL mengikuti lensa yang dipilih di atas dan terkunci. AXIS, ADD, dan PD diisi manual (kecuali lensa custom).',
        refraksi: 'Ukuran diisi dari riwayat refraksi dan boleh diubah, misalnya diturunkan atas permintaan pelanggan.',
        manual:   'Semua ukuran diketik manual.'
    };

    function el(id) { return document.getElementById(id); }
    function q(k, sel) { return k.querySelector(sel); }
    function inp(k, s, kol) { return k.querySelector('[data-s="' + s + '"][data-k="' + kol + '"]'); }

    var info      = el('psn_sumber');
    var daftar    = el('psn_daftar');
    var tpl       = el('psn_template');
    var btnTambah = el('psn_tambah');
    var infoMaks  = el('psn_info_maks');

    var peta = {};
    try { peta = JSON.parse(info.dataset.refraksi); } catch (e) { peta = {}; }

    // Isian lama (setelah validasi gagal), dipakai sekali lalu dikosongkan
    var lama = [];
    try { lama = Object.values(JSON.parse(info.dataset.lama || '[]') || []); } catch (e) { lama = []; }

    var customerSekarang = null;
    var nota   = { frame: [], lensa: [], maks: 1 };   // unit pada nota yang sedang dipilih
    var nextIdx = 0;

    function kotakList() { return Array.prototype.slice.call(daftar.querySelectorAll('[data-kotak]')); }
    function cariLensa(key) { return nota.lensa.find(function (u) { return u.key === key; }) || null; }
    function sumberDefault() { return nota.lensa.length ? 'nota' : 'manual'; }

    // Isi sebuah select dengan unit, kecuali unit yang sudah dipakai di tempat lain
    function isiSelect(sel, items, teksKosong, nilai, kecuali) {
        sel.innerHTML = '';
        var kosong = document.createElement('option');
        kosong.value = '';
        kosong.textContent = teksKosong;
        sel.appendChild(kosong);

        items.forEach(function (u) {
            if (kecuali.indexOf(u.key) !== -1) { return; }
            var o = document.createElement('option');
            o.value = u.key;
            o.textContent = u.label;
            sel.appendChild(o);
        });
        sel.value = nilai || '';
    }

    // ---------- Refraksi ----------
    function isiRefraksi(k) {
        var sel = q(k, '.psn-ref');
        var dipilih = sel.value;
        sel.innerHTML = '';

        var kosong = document.createElement('option');
        kosong.value = '';
        kosong.textContent = 'Pilih riwayat refraksi';
        sel.appendChild(kosong);

        var data = customerSekarang && peta[customerSekarang] ? peta[customerSekarang] : [];
        data.forEach(function (r) {
            var o = document.createElement('option');
            o.value = r.id;
            o.textContent = r.label;
            sel.appendChild(o);
        });
        sel.value = dipilih;
    }

    // Dipanggil saat nota/pelanggan berubah
    window.psnGantiCustomer = function (customerId) {
        var id = customerId ? String(customerId) : '';
        if (id === customerSekarang) { return; }
        customerSekarang = id;
        kotakList().forEach(isiRefraksi);
    };

    // Isi kolom ukuran dari refraksi yang dipilih (hanya kolom yang tidak terkunci)
    function isiDariRefraksi(k) {
        var data = customerSekarang && peta[customerSekarang] ? peta[customerSekarang] : [];
        var val  = q(k, '.psn-ref').value;
        var dipilih = data.find(function (r) { return String(r.id) === val; });
        if (!dipilih) { return; }

        Object.keys(dipilih.nilai).forEach(function (kunci) {
            var i = kunci === 'pd_total'
                ? q(k, '[data-k="pd_total"]')
                : inp(k, kunci.substring(0, 2), kunci.substring(3));
            if (i && !i.readOnly) { i.value = dipilih.nilai[kunci] === null ? '' : dipilih.nilai[kunci]; }
        });
    }

    // ---------- Ukuran mengikuti sumber dan lensa ----------
    function lepas(i, tanda) {
        if (i.dataset[tanda] === '1') { i.value = ''; delete i.dataset[tanda]; }
    }

    // Tampilkan/sembunyikan dropdown refraksi dan ganti teks keterangan sesuai sumber
    function aturSumber(k) {
        var sumber = q(k, '.psn-sumber').value;
        q(k, '.psn-blok-ref').classList.toggle('d-none', sumber !== 'refraksi');
        q(k, '.psn-ket-sumber').textContent = KETERANGAN[sumber] || '';
    }

    // Sumber nota: SPH/CYL (dan AXIS/ADD untuk lensa custom) terisi dan terkunci mengikuti lensa.
    // Sumber refraksi atau manual: semua kolom terbuka dan bebas diubah.
    function terapkanUkuran(k) {
        var sumber = q(k, '.psn-sumber').value;

        if (sumber !== 'nota') {
            SISI.forEach(function (s) {
                ['sphere', 'cylinder'].forEach(function (kol) {
                    var i = inp(k, s, kol); lepas(i, 'dariLensa'); i.readOnly = false;
                });
                ['axis', 'add'].forEach(function (kol) {
                    var i = inp(k, s, kol); lepas(i, 'dariCustom'); i.readOnly = false;
                });
            });
            return;
        }

        var adaLensa = !!(q(k, '.psn-unit-od').value || q(k, '.psn-unit-os').value);

        SISI.forEach(function (s) {
            var u    = cariLensa(q(k, '.psn-unit-' + s).value);
            var sph  = inp(k, s, 'sphere');
            var cyl  = inp(k, s, 'cylinder');
            var axis = inp(k, s, 'axis');
            var add  = inp(k, s, 'add');

            if (u && u.custom) {
                sph.value  = u.sph  === null ? '' : u.sph;
                cyl.value  = u.cyl  === null ? '' : u.cyl;
                axis.value = u.axis === null ? '' : u.axis;
                add.value  = u.add  === null ? '' : u.add;
                [sph, cyl, axis, add].forEach(function (i) { i.readOnly = true; });
                sph.dataset.dariLensa = '1'; cyl.dataset.dariLensa = '1';
                axis.dataset.dariCustom = '1'; add.dataset.dariCustom = '1';
                return;
            }

            lepas(axis, 'dariCustom');
            lepas(add, 'dariCustom');
            axis.readOnly = false;
            add.readOnly = false;

            if (u && u.sph !== null) {
                sph.value = u.sph;
                cyl.value = u.cyl === null ? '' : u.cyl;
                sph.readOnly = true; cyl.readOnly = true;
                sph.dataset.dariLensa = '1'; cyl.dataset.dariLensa = '1';
            } else if (u) {
                // Ukuran lensa belum tercatat: petugas mengetik sendiri
                lepas(sph, 'dariLensa'); lepas(cyl, 'dariLensa');
                sph.readOnly = false; cyl.readOnly = false;
            } else {
                // Mata ini memakai lensa lama pelanggan: bebas diisi manual
                lepas(sph, 'dariLensa'); lepas(cyl, 'dariLensa');
                sph.readOnly = false; cyl.readOnly = false;
            }
        });
    }

    // ---------- Segarkan semua kotak ----------
    function nilaiSemua() {
        return kotakList().map(function (k) {
            return { frame: q(k, '.psn-frame').value, od: q(k, '.psn-unit-od').value, os: q(k, '.psn-unit-os').value };
        });
    }

    // Bangun ulang semua dropdown supaya satu unit tidak bisa dipilih dua kali
    function segarkan() {
        var snap  = nilaiSemua();
        var kotak = kotakList();

        kotak.forEach(function (k, i) {
            var lainFrame = [], lainLensa = [];
            snap.forEach(function (s, j) {
                if (j === i) { return; }
                if (s.frame) { lainFrame.push(s.frame); }
                if (s.od) { lainLensa.push(s.od); }
                if (s.os) { lainLensa.push(s.os); }
            });
            var me = snap[i];

            isiSelect(q(k, '.psn-frame'), nota.frame, 'Frame bawaan pelanggan (bukan dari nota)', me.frame, lainFrame);
            isiSelect(q(k, '.psn-unit-od'), nota.lensa, 'Lensa lama / tidak dari nota', me.od, lainLensa.concat(me.os ? [me.os] : []));
            isiSelect(q(k, '.psn-unit-os'), nota.lensa, 'Lensa lama / tidak dari nota', me.os, lainLensa.concat(me.od ? [me.od] : []));

            // Nota tanpa lensa: opsi "dari nota" dimatikan
            var selSumber = q(k, '.psn-sumber');
            selSumber.querySelector('option[value="nota"]').disabled = nota.lensa.length === 0;
            if (selSumber.value === 'nota' && nota.lensa.length === 0) { selSumber.value = 'manual'; }

            aturSumber(k);
            terapkanUkuran(k);
            q(k, '.psn-judul').textContent = 'Kacamata ' + (i + 1);
            q(k, '.psn-hapus').classList.toggle('d-none', kotak.length < 2);
        });

        btnTambah.classList.toggle('d-none', nota.maks <= 1 || kotak.length >= nota.maks);
        infoMaks.textContent = nota.maks > 1
            ? 'Nota ini bisa dibuatkan maksimal ' + nota.maks + ' kacamata.'
            : '';
    }

    // ---------- Tambah / pulihkan / hapus kotak ----------
    function pulihkan(k, d) {
        isiSelect(q(k, '.psn-frame'), nota.frame, '', d.frame_unit || '', []);
        isiSelect(q(k, '.psn-unit-od'), nota.lensa, '', d.unit_od || '', []);
        isiSelect(q(k, '.psn-unit-os'), nota.lensa, '', d.unit_os || '', []);
        if (d.sumber_ukuran) { q(k, '.psn-sumber').value = d.sumber_ukuran; }
        q(k, '.psn-ref').value = d.refraksi_id || '';

        k.querySelectorAll('[data-k]').forEach(function (i) {
            var kunci = i.dataset.s ? i.dataset.s + '_' + i.dataset.k : i.dataset.k;
            if (d[kunci] !== undefined && d[kunci] !== null) { i.value = d[kunci]; }
        });
    }

    // Kacamata baru: otomatis memilih frame dan lensa (maksimal 2) yang masih bebas
    function isiAwal(k) {
        var snap = nilaiSemua();
        var frameDipakai = [], lensaDipakai = [];
        snap.forEach(function (s) {
            if (s.frame) { frameDipakai.push(s.frame); }
            if (s.od) { lensaDipakai.push(s.od); }
            if (s.os) { lensaDipakai.push(s.os); }
        });

        var frameBebas = nota.frame.filter(function (u) { return frameDipakai.indexOf(u.key) === -1; });
        var lensaBebas = nota.lensa.filter(function (u) { return lensaDipakai.indexOf(u.key) === -1; });

        isiSelect(q(k, '.psn-frame'), nota.frame, '', frameBebas.length ? frameBebas[0].key : '', []);
        isiSelect(q(k, '.psn-unit-od'), nota.lensa, '', lensaBebas.length > 0 ? lensaBebas[0].key : '', []);
        isiSelect(q(k, '.psn-unit-os'), nota.lensa, '', lensaBebas.length > 1 ? lensaBebas[1].key : '', []);
    }

    function tambahKotak(d) {
        var idx  = nextIdx++;
        var wrap = document.createElement('div');
        wrap.innerHTML = tpl.innerHTML.replace(/__I__/g, idx).trim();
        var k = wrap.firstElementChild;
        daftar.appendChild(k);

        isiRefraksi(k);
        q(k, '.psn-sumber').value = sumberDefault();
        if (d && typeof d === 'object' && !(d instanceof Event)) { pulihkan(k, d); } else { isiAwal(k); }
        segarkan();
    }

    btnTambah.addEventListener('click', function () { tambahKotak(null); });

    daftar.addEventListener('change', function (e) {
        var c = e.target.classList;
        var k = e.target.closest('[data-kotak]');

        // Ganti sumber ukuran: buka/kunci kolom, lalu isi dari refraksi kalau sudah ada pilihan
        if (c.contains('psn-sumber')) {
            if (e.target.value !== 'refraksi') { q(k, '.psn-ref').value = ''; }
            segarkan();
            if (e.target.value === 'refraksi') { isiDariRefraksi(k); }
            return;
        }

        // Pilih refraksi: isi kolom ukuran (tetap bisa diubah)
        if (c.contains('psn-ref')) {
            isiDariRefraksi(k);
            return;
        }

        if (c.contains('psn-frame') || c.contains('psn-unit-od') || c.contains('psn-unit-os')) { segarkan(); }
    });

    daftar.addEventListener('click', function (e) {
        var hapus = e.target.closest('.psn-hapus');
        var tukar = e.target.closest('.psn-tukar');

        if (hapus) {
            hapus.closest('[data-kotak]').remove();
            segarkan();
            return;
        }

        if (tukar) {
            var k = tukar.closest('[data-kotak]');

            // Tukar semua ukuran OD <-> OS
            KOLOM.forEach(function (kol) {
                var a = inp(k, 'od', kol), b = inp(k, 'os', kol);
                var t = a.value; a.value = b.value; b.value = t;
            });

            // Tukar pilihan lensa; pada sumber "nota", ukuran terkunci ikut menyesuaikan lensa barunya
            var od = q(k, '.psn-unit-od'), os = q(k, '.psn-unit-os');
            var vOd = od.value, vOs = os.value;
            isiSelect(od, nota.lensa, 'Lensa lama / tidak dari nota', vOs, []);
            isiSelect(os, nota.lensa, 'Lensa lama / tidak dari nota', vOd, []);
            segarkan();
        }
    });

    // Dipanggil dari halaman Pesanan setiap kali nota dipilih. d = { frame: [...], lensa: [...], maks: n }
    window.psnGantiNota = function (d) {
        nota = { frame: (d && d.frame) || [], lensa: (d && d.lensa) || [], maks: (d && d.maks) || 1 };
        daftar.innerHTML = '';
        nextIdx = 0;

        var pulih = lama;
        lama = [];

        if (pulih.length) {
            pulih.slice(0, nota.maks).forEach(function (d1) { tambahKotak(d1); });
        } else {
            tambahKotak(null);
        }
    };
})();
</script>
@endpush