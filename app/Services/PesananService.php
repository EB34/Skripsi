<?php

namespace App\Services;

use App\Models\Penjualan;
use App\Models\PesananKacamata;
use App\Models\Refraksi;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PesananService
{
    public const SISI = ['od', 'os'];
    public const KOLOM_UKURAN = ['sphere', 'cylinder', 'axis', 'add', 'mono_pd'];

    /** Aturan: nilai harus berkelipatan 0,25 (dipakai untuk SPH, CYL, ADD). */
    private static function aturanKelipatan025(): Closure
    {
        return function (string $attribute, $value, Closure $fail) {
            if ($value === null || $value === '') {
                return;
            }
            $x = (float) $value * 4;
            if (abs($x - round($x)) > 0.00001) {
                $fail(':attribute harus berkelipatan 0,25 (contoh: -2.25).');
            }
        };
    }

    /** Aturan validasi isian pesanan. Tiap kacamata: pesanan[kacamata][urutan][...]. */
    public static function aturan(): array
    {
        $unit = ['nullable', 'regex:/^\d+-\d+$/'];   // kunci unit "idDetail-nomorBiji", mis. 12-1

        $aturan = [
            'pesanan.estimasi_selesai'        => ['nullable', 'date', 'after_or_equal:today'],
            'pesanan.keterangan'              => ['nullable', 'string', 'max:255'],
            'pesanan.kacamata'                => ['required', 'array', 'min:1'],
            'pesanan.kacamata.*.refraksi_id'  => ['nullable', 'exists:refraksi,id'],
            'pesanan.kacamata.*.pd_total'     => ['nullable', 'numeric', 'between:40,90'],
            'pesanan.kacamata.*.frame_unit'   => $unit,
            'pesanan.kacamata.*.unit_od'      => $unit,
            'pesanan.kacamata.*.unit_os'      => $unit,
        ];

        foreach (self::SISI as $s) {
            $aturan["pesanan.kacamata.*.{$s}_sphere"]   = ['nullable', 'numeric', 'between:-20,20', self::aturanKelipatan025()];
            $aturan["pesanan.kacamata.*.{$s}_cylinder"] = ['nullable', 'numeric', 'between:-10,10', self::aturanKelipatan025()];
            $aturan["pesanan.kacamata.*.{$s}_axis"]     = ['nullable', 'integer', 'between:0,180'];
            $aturan["pesanan.kacamata.*.{$s}_add"]      = ['nullable', 'numeric', 'between:0,10', self::aturanKelipatan025()];
            $aturan["pesanan.kacamata.*.{$s}_mono_pd"]  = ['nullable', 'numeric', 'between:10,50'];
        }

        return $aturan;
    }

    /** Nama field dalam bahasa Indonesia untuk pesan error validasi. */
    public static function namaAtribut(): array
    {
        $nama = [
            'pesanan.estimasi_selesai'       => 'Estimasi selesai',
            'pesanan.keterangan'             => 'Keterangan pesanan',
            'pesanan.kacamata'               => 'Kacamata',
            'pesanan.kacamata.*.refraksi_id' => 'Data refraksi',
            'pesanan.kacamata.*.pd_total'    => 'PD total',
            'pesanan.kacamata.*.frame_unit'  => 'Frame',
            'pesanan.kacamata.*.unit_od'     => 'Lensa mata kanan (OD)',
            'pesanan.kacamata.*.unit_os'     => 'Lensa mata kiri (OS)',
        ];
        $sisi  = ['od' => 'mata kanan (OD)', 'os' => 'mata kiri (OS)'];
        $kolom = ['sphere' => 'Sphere', 'cylinder' => 'Cylinder', 'axis' => 'Axis', 'add' => 'Add', 'mono_pd' => 'PD'];

        foreach ($sisi as $s => $labelSisi) {
            foreach ($kolom as $k => $labelKolom) {
                $nama["pesanan.kacamata.*.{$s}_{$k}"] = "{$labelKolom} {$labelSisi}";
            }
        }

        return $nama;
    }

    /**
     * Riwayat refraksi tiap pelanggan untuk dropdown "ambil ukuran dari refraksi".
     * Kembalian: [customer_id => [['id', 'label', 'nilai' => [...]], ...]]
     */
    public static function refraksiPerCustomer(Collection $customers): array
    {
        $hasil = [];

        foreach ($customers as $c) {
            $hasil[$c->id] = $c->refraksi->map(function ($r) {
                $nilai = [];
                foreach (self::SISI as $s) {
                    foreach (self::KOLOM_UKURAN as $k) {
                        $nilai["{$s}_{$k}"] = $r->{"{$s}_{$k}"};
                    }
                }
                $nilai['pd_total'] = $r->pd_total;

                return [
                    'id'    => $r->id,
                    'label' => $r->tanggal_periksa->format('d/m/Y')
                        . ' | OD ' . self::fmt($r->od_sphere) . '/' . self::fmt($r->od_cylinder) . '/' . ($r->od_axis ?? '-')
                        . ' | OS ' . self::fmt($r->os_sphere) . '/' . self::fmt($r->os_cylinder) . '/' . ($r->os_axis ?? '-'),
                    'nilai' => $nilai,
                ];
            })->values()->all();
        }

        return $hasil;
    }

    /**
     * Memecah baris frame pada nota menjadi unit per buah.
     * 1 baris x 3 frame = 3 unit (kunci "idDetail-1", "idDetail-2", ...).
     */
    public static function unitFrame(Collection $detailFrame): array
    {
        $unit = [];

        foreach ($detailFrame as $d) {
            $b     = $d->barang;
            $label = trim(($b->merk ?? '') . ' ' . ($b->kode_model ?? ''));

            for ($i = 1; $i <= (int) $d->jumlah; $i++) {
                $unit[] = [
                    'key'       => $d->id . '-' . $i,
                    'detail_id' => $d->id,
                    'no'        => $i,
                    'label'     => $label . ((int) $d->jumlah > 1 ? " (unit {$i})" : ''),
                ];
            }
        }

        return $unit;
    }

    /**
     * Memecah baris lensa pada nota menjadi unit per biji.
     * Lensa biasa: SPH/CYL dari data barang. Lensa custom: SPH/CYL/AXIS/ADD dari kolom lensa_* pada baris nota.
     */
    public static function unitLensa(Collection $detailLensa): array
    {
        $unit = [];

        foreach ($detailLensa as $d) {
            $b      = $d->barang;
            $custom = (bool) ($b->tanpa_stok ?? false);

            $label   = trim(($b->merk ?? '') . ' ' . ($b->kode_model ?? ''));
            $rincian = $custom ? trim((string) $d->keterangan) : (string) ($b->ukuran_label ?? '');
            if ($rincian !== '') {
                $label .= ' | ' . $rincian;
            }

            for ($i = 1; $i <= (int) $d->jumlah; $i++) {
                $unit[] = [
                    'key'       => $d->id . '-' . $i,
                    'detail_id' => $d->id,
                    'no'        => $i,
                    'label'     => $label . ((int) $d->jumlah > 1 ? " (biji {$i})" : ''),
                    'custom'    => $custom,
                    'sph'       => $custom ? self::angka($d->lensa_sph) : self::angka($b->sph ?? null),
                    'cyl'       => $custom ? self::angka($d->lensa_cyl) : self::angka($b->cyl ?? null),
                    'axis'      => $custom ? ($d->lensa_axis !== null ? (int) $d->lensa_axis : null) : null,
                    'add'       => $custom ? self::angka($d->lensa_add) : null,
                ];
            }
        }

        return $unit;
    }

    /**
     * Semua unit frame dan lensa pada satu nota, plus batas jumlah kacamata.
     * Batas = jumlah frame; kalau nota tanpa frame (frame bawaan pelanggan) = jumlah lensa dibagi 2, minimal 1.
     */
    public static function unitNota(Collection $detail): array
    {
        $frame = $detail->filter(fn ($d) => strtolower((string) $d->barang->jenis) === 'frame');
        $lensa = $detail->filter(fn ($d) => strtolower((string) $d->barang->jenis) === 'lensa');

        $uf = self::unitFrame($frame);
        $ul = self::unitLensa($lensa);

        return [
            'frame' => $uf,
            'lensa' => $ul,
            'maks'  => count($uf) > 0 ? count($uf) : max(1, (int) ceil(count($ul) / 2)),
        ];
    }

    private static function angka($v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }

        return rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.') ?: '0';
    }

    private static function fmt($v): string
    {
        if ($v === null || $v === '') {
            return '-';
        }
        $teks = rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');

        return ((float) $v > 0 ? '+' : '') . $teks;
    }

    private static function bersih($v)
    {
        return ($v === '' || $v === null) ? null : $v;
    }

    /**
     * Membuat pesanan dari sebuah nota, berisi satu atau lebih kacamata.
     * Frame dan lensa tiap kacamata dipilih dari unit pada nota; yang tidak dipilih berarti milik pelanggan
     * (bawaan) atau dibawa pulang. Melempar RuntimeException kalau aturan dilanggar.
     */
    public function buatDariNota(Penjualan $penjualan, array $data, ?int $userId = null, ?\Carbon\Carbon $waktu = null): PesananKacamata
    {
        $waktu ??= now();

        return DB::transaction(function () use ($penjualan, $data, $userId, $waktu) {
            $nota = Penjualan::with('detail.barang')->lockForUpdate()->findOrFail($penjualan->id);

            if ($nota->status !== 'berjalan') {
                $label = strtolower(Penjualan::STATUS[$nota->status] ?? $nota->status);
                throw new RuntimeException("Nota {$nota->nomor_nota} berstatus {$label}, tidak bisa dibuatkan pesanan.");
            }
            if (PesananKacamata::where('penjualan_id', $nota->id)->exists()) {
                throw new RuntimeException("Nota {$nota->nomor_nota} sudah punya pesanan.");
            }
            if (! $nota->customer_id) {
                throw new RuntimeException('Nota tanpa pelanggan tidak bisa dibuatkan pesanan.');
            }

            $unit = self::unitNota($nota->detail);
            if (! $unit['frame'] && ! $unit['lensa']) {
                throw new RuntimeException("Nota {$nota->nomor_nota} tidak berisi frame atau lensa, jadi tidak bisa dibuatkan pesanan.");
            }

            $petaFrame = collect($unit['frame'])->keyBy('key');
            $petaLensa = collect($unit['lensa'])->keyBy('key');

            $kotak = array_values($data['kacamata'] ?? []);
            if (! $kotak) {
                throw new RuntimeException('Minimal satu kacamata harus diisi.');
            }
            if (count($kotak) > $unit['maks']) {
                throw new RuntimeException("Nota ini hanya bisa dibuatkan maksimal {$unit['maks']} kacamata.");
            }

            $frameDipakai = [];
            $lensaDipakai = [];
            $itemBaru     = [];

            foreach ($kotak as $i => $k) {
                $no = $i + 1;

                $kunciFrame = self::bersih($k['frame_unit'] ?? null);
                $kunciLensa = [
                    'od' => self::bersih($k['unit_od'] ?? null),
                    'os' => self::bersih($k['unit_os'] ?? null),
                ];

                // ---- Frame ----
                $frameDetail = null;
                $frameNo     = null;
                if ($kunciFrame !== null) {
                    if (! $petaFrame->has($kunciFrame)) {
                        throw new RuntimeException("Kacamata {$no}: frame yang dipilih tidak berasal dari nota ini.");
                    }
                    if (in_array($kunciFrame, $frameDipakai, true)) {
                        throw new RuntimeException("Kacamata {$no}: frame yang sama sudah dipakai kacamata lain.");
                    }
                    $frameDipakai[] = $kunciFrame;
                    $frameDetail    = $petaFrame[$kunciFrame]['detail_id'];
                    $frameNo        = $petaFrame[$kunciFrame]['no'];
                }

                // ---- Lensa ----
                foreach ($kunciLensa as $kunci) {
                    if ($kunci === null) {
                        continue;
                    }
                    if (! $petaLensa->has($kunci)) {
                        throw new RuntimeException("Kacamata {$no}: lensa yang dipilih tidak berasal dari nota ini.");
                    }
                    if (in_array($kunci, $lensaDipakai, true)) {
                        throw new RuntimeException("Kacamata {$no}: lensa yang sama sudah dipakai di kacamata atau mata lain.");
                    }
                    $lensaDipakai[] = $kunci;
                }

                $jumlahLensa = count(array_filter($kunciLensa, fn ($v) => $v !== null));
                if ($kunciFrame === null && $jumlahLensa === 0) {
                    throw new RuntimeException("Kacamata {$no}: pilih minimal frame atau lensa dari nota.");
                }

                // ---- Refraksi: hanya acuan, tapi harus milik pelanggan di nota ----
                $refraksiId = self::bersih($k['refraksi_id'] ?? null);
                if ($refraksiId !== null) {
                    $milik = Refraksi::where('id', $refraksiId)->where('customer_id', $nota->customer_id)->exists();
                    if (! $milik) {
                        throw new RuntimeException("Kacamata {$no}: data refraksi yang dipilih bukan milik pelanggan di nota ini.");
                    }
                }

                // ---- Ukuran ----
                $ukuran = [];
                foreach (self::SISI as $s) {
                    foreach (self::KOLOM_UKURAN as $kol) {
                        $ukuran["{$s}_{$kol}"] = self::bersih($k["{$s}_{$kol}"] ?? null);
                    }
                }
                $ukuran['pd_total'] = self::bersih($k['pd_total'] ?? null);

                $detailMata = ['od' => null, 'os' => null];
                $noMata     = ['od' => null, 'os' => null];

                if ($jumlahLensa > 0) {
                    foreach (self::SISI as $s) {
                        $kunci = $kunciLensa[$s];

                        // if ($kunci === null) {
                        //     // Mata yang tidak memakai lensa dari nota: SPH/CYL dikosongkan
                        //     $ukuran["{$s}_sphere"]   = null;
                        //     $ukuran["{$s}_cylinder"] = null;
                        //     continue;
                        // }
                        if ($kunci === null) {
                            // Mata ini memakai lensa lama pelanggan: ukuran dari form dipakai apa adanya
                            continue;
                        }

                        $u = $petaLensa[$kunci];
                        $detailMata[$s] = $u['detail_id'];
                        $noMata[$s]     = $u['no'];

                        // Ukuran lensa yang sudah tercatat: SPH/CYL mengikuti data lensa, bukan kiriman form
                        if ($u['sph'] !== null) {
                            $ukuran["{$s}_sphere"]   = $u['sph'];
                            $ukuran["{$s}_cylinder"] = $u['cyl'];
                        }
                        // Lensa custom: AXIS dan ADD juga sudah tercatat di nota
                        if ($u['custom']) {
                            $ukuran["{$s}_axis"] = $u['axis'];
                            $ukuran["{$s}_add"]  = $u['add'];
                        }

                        if ($ukuran["{$s}_sphere"] === null && $ukuran["{$s}_cylinder"] === null) {
                            $mata = $s === 'od' ? 'mata kanan (OD)' : 'mata kiri (OS)';
                            throw new RuntimeException("Kacamata {$no}: ukuran lensa {$mata} belum diisi.");
                        }
                    }
                }

                $itemBaru[] = array_merge($ukuran, [
                    'urutan'             => $no,
                    'frame_detail_id'    => $frameDetail,
                    'frame_no'           => $frameNo,
                    'lensa_od_detail_id' => $detailMata['od'],
                    'lensa_od_no'        => $noMata['od'],
                    'lensa_os_detail_id' => $detailMata['os'],
                    'lensa_os_no'        => $noMata['os'],
                    'refraksi_id'        => $refraksiId,
                    'status'             => 'menunggu',
                ]);
            }

            $urut  = PesananKacamata::whereDate('created_at', $waktu->toDateString())->count() + 1;
            $nomor = 'ORD-' . $waktu->format('dmY') . '-' . $urut;

            $pesanan = PesananKacamata::create([
                'nomor_pesanan'    => $nomor,
                'penjualan_id'     => $nota->id,
                'customer_id'      => $nota->customer_id,
                'dibuat_oleh'      => $userId,
                'status'           => 'menunggu',
                'estimasi_selesai' => self::bersih($data['estimasi_selesai'] ?? null),
                'keterangan'       => self::bersih($data['keterangan'] ?? null),
                'jumlah_lensa'     => count($lensaDipakai),   // kolom lama, dipertahankan agar tidak error
                'created_at'       => $waktu,
                'updated_at'       => $waktu,
            ]);

            foreach ($itemBaru as $baris) {
                $pesanan->items()->create($baris);
            }

            return $pesanan;
        });
    }
}