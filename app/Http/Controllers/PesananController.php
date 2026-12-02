<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Penjualan;
use App\Models\PesananKacamata;
use App\Models\PesananKacamataItem;
use App\Services\NotifikasiService;
use App\Services\PesananService;
use App\Services\StokPesananService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

class PesananController extends Controller
{
    public function index(Request $request)
    {
        $cari   = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');
        if (! array_key_exists($status, PesananKacamata::STATUS)) {
            $status = '';
        }

        $query = PesananKacamata::with([
            'customer', 'pencatat', 'pembatal',
            'items.frameDetail.barang', 'items.lensaOd.barang', 'items.lensaOs.barang',
            'items.refraksi', 'items.petugas',
            'penjualan' => fn ($q) => $q->withSum('pembayaran', 'jumlah'),
        ]);

        if ($cari !== '') {
            // Nomor yang diketik 0812... dicocokkan juga dengan format tersimpan 62812...
            $angka = preg_replace('/\D/', '', $cari);
            if (str_starts_with($angka, '0')) {
                $angka = '62' . substr($angka, 1);
            }

            $query->where(function ($w) use ($cari, $angka) {
                $w->where('nomor_pesanan', 'like', "%{$cari}%")
                  ->orWhereHas('customer', function ($c) use ($cari, $angka) {
                      $c->where('nama', 'like', "%{$cari}%")
                        ->orWhere(Customer::KOLOM_WA, 'like', "%{$cari}%");
                      if ($angka !== '') {
                          $c->orWhere(Customer::KOLOM_WA, 'like', "%{$angka}%");
                      }
                  })
                  ->orWhereHas('penjualan', fn ($n) => $n->where('nomor_nota', 'like', "%{$cari}%"));
            });
        }

        if ($status !== '') {
            $query->where('status', $status);
        }

        // $pesanan = $query->latest('id')->paginate(15)->withQueryString();
        $pesanan = $query
            ->orderByRaw("FIELD(status, 'dikerjakan', 'menunggu', 'siap_diambil', 'batal', 'selesai')")
            ->orderByDesc('id')   // di dalam status yang sama, yang terbaru di atas
            ->paginate(15)
            ->withQueryString();

        // Kartu statistik selalu menghitung semua pesanan (tidak ikut filter)
        $hitung = PesananKacamata::select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $statistik = [
            'total'        => (int) $hitung->sum(),
            'menunggu'     => (int) ($hitung['menunggu'] ?? 0),
            'dikerjakan'   => (int) ($hitung['dikerjakan'] ?? 0),
            'siap_diambil' => (int) ($hitung['siap_diambil'] ?? 0),
            'selesai'      => (int) ($hitung['selesai'] ?? 0),
        ];

        // Nota yang boleh dibuatkan pesanan: masih berjalan, belum punya pesanan, ada pelanggan, berisi frame atau lensa
        $notaTersedia = Penjualan::with(['customer', 'detail.barang'])
            ->where('status', 'berjalan')
            ->whereNotNull('customer_id')
            ->whereDoesntHave('pesanan')
            ->whereHas('detail.barang', fn ($q) => $q->whereRaw('LOWER(jenis) in (?, ?)', ['frame', 'lensa']))
            ->latest('id')
            ->limit(100)
            ->get();

        $customerNota = Customer::with('refraksi')
            ->whereIn('id', $notaTersedia->pluck('customer_id')->unique())
            ->get();

        // Unit frame dan lensa per biji untuk tiap nota + batas jumlah kacamata
        $unitPerNota = [];
        foreach ($notaTersedia as $n) {
            $unitPerNota[$n->id] = PesananService::unitNota($n->detail);
        }

        return view('pesanan.index', [
            'pesanan'             => $pesanan,
            'statistik'           => $statistik,
            'cari'                => $cari,
            'status'              => $status,
            'notaTersedia'        => $notaTersedia,
            'unitPerNota'         => $unitPerNota,
            'refraksiPerCustomer' => PesananService::refraksiPerCustomer($customerNota),
        ]);
    }

    /** Tombol "Buat Pesanan Baru": pesanan (satu atau lebih kacamata) dibuat dari nota yang sudah ada. */
    public function store(Request $request, PesananService $layanan)
    {
        $data = $request->validate(array_merge([
            'penjualan_id' => ['required', 'exists:penjualan,id'],
        ], PesananService::aturan()), [
            'penjualan_id.required' => 'Nota belum dipilih.',
            'pesanan.kacamata.required' => 'Minimal satu kacamata harus diisi.',
        ], PesananService::namaAtribut());

        $nota = Penjualan::findOrFail($data['penjualan_id']);

        try {
            $pesanan = $layanan->buatDariNota($nota, $data['pesanan'] ?? [], Auth::id());
        } catch (RuntimeException $e) {
            return back()->withInput()->withErrors(['pesanan_gagal' => $e->getMessage()]);
        }

        return redirect()->route('pesanan.index')
            ->with('success', "Pesanan {$pesanan->nomor_pesanan} dicatat untuk nota {$nota->nomor_nota}.");
    }

    /**
     * Self-assignment per kacamata: petugas mengambil SATU kacamata dengan akunnya sendiri.
     * Petugas berbeda boleh mengerjakan kacamata berbeda pada pesanan yang sama.
     */
    public function ambil(PesananKacamataItem $item)
    {
        $nomor = null;

        try {
            DB::transaction(function () use ($item, &$nomor) {
                // Header dikunci dulu (urutan kunci selalu header -> item), lalu item
                $p = PesananKacamata::lockForUpdate()->findOrFail($item->pesanan_id);
                $i = PesananKacamataItem::lockForUpdate()->findOrFail($item->id);
                $nomor = $p->nomor_pesanan;

                if (! in_array($p->status, ['menunggu', 'dikerjakan'], true)) {
                    throw new RuntimeException("Pesanan {$p->nomor_pesanan} sudah tidak bisa dikerjakan.");
                }
                if ($i->status !== 'menunggu' || $i->petugas_id !== null) {
                    throw new RuntimeException("Kacamata {$i->urutan} pada {$p->nomor_pesanan} sudah diambil petugas lain.");
                }

                $i->update([
                    'petugas_id'      => Auth::id(),
                    'status'          => 'dikerjakan',
                    'dikerjakan_pada' => now(),
                ]);

                $p->sinkronStatus();
            });
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Kacamata {$item->urutan} pada pesanan {$nomor} kini Anda kerjakan.");
    }

    /**
     * Dikerjakan -> Siap Diambil untuk SATU kacamata. Hanya petugas yang mengerjakan (atau Owner).
     * WhatsApp dikirim sekali, ketika kacamata TERAKHIR menjadi Siap Diambil, dan SETELAH transaksi database selesai,
     * supaya kunci baris tidak tertahan dan kegagalan WhatsApp tidak membatalkan perubahan status.
     */
    public function ubahStatus(Request $request, PesananKacamataItem $item, NotifikasiService $notifikasi)
    {
        if ($request->input('status') !== 'siap_diambil') {
            return back()->with('error', 'Perubahan status tidak valid.');
        }

        $semuaSiap = false;
        $nomor     = null;
        $idPesanan = null;

        try {
            DB::transaction(function () use ($item, &$semuaSiap, &$nomor, &$idPesanan) {
                $p = PesananKacamata::lockForUpdate()->findOrFail($item->pesanan_id);
                $i = PesananKacamataItem::lockForUpdate()->findOrFail($item->id);

                /** @var \App\Models\User $user */
                $user = Auth::user();

                if (in_array($p->status, ['selesai', 'batal'], true)) {
                    throw new RuntimeException("Pesanan {$p->nomor_pesanan} sudah " . strtolower(PesananKacamata::STATUS[$p->status]) . '.');
                }
                if ($i->status !== 'dikerjakan') {
                    throw new RuntimeException('Hanya kacamata yang sedang dikerjakan yang bisa diubah menjadi Siap Diambil.');
                }
                if ((int) $i->petugas_id !== (int) $user->id && ! $user->isOwner()) {
                    throw new RuntimeException('Kacamata ini sedang dikerjakan petugas lain.');
                }

                $i->update(['status' => 'siap_diambil', 'siap_diambil_pada' => now()]);

                $semuaSiap = $p->sinkronStatus();   // true hanya kalau ini kacamata terakhir
                $nomor     = $p->nomor_pesanan;
                $idPesanan = $p->id;
            });
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $pesan = "Kacamata {$item->urutan} pada pesanan {$nomor} diubah menjadi Siap Diambil.";

        if (! $semuaSiap) {
            return back()->with('success', $pesan . ' Notifikasi WhatsApp dikirim setelah semua kacamata siap.');
        }

        // Status sudah tersimpan. Apa pun yang terjadi pada notifikasi tidak boleh membatalkannya.
        try {
            $log = $notifikasi->kirimSiapDiambil(PesananKacamata::findOrFail($idPesanan));

            if ($log) {
                $pesan .= $log->status === 'terkirim'
                    ? ' Semua kacamata siap, notifikasi WhatsApp terkirim ke pelanggan.'
                    : ' Semua kacamata siap, tetapi notifikasi WhatsApp belum terkirim (status: ' . $log->status . '), lihat Log Notifikasi.';
            }
        } catch (Throwable $e) {
            report($e);
            $pesan .= ' Notifikasi WhatsApp gagal diproses, lihat storage/logs/laravel.log.';
        }

        return back()->with('success', $pesan);
    }

    /**
     * Pelanggan mengambil barang: sisa pembayaran dilunasi saat itu juga, lalu pesanan dan nota selesai.
     * Hanya untuk pesanan yang SEMUA kacamatanya siap (status header "siap_diambil").
     */
    public function selesaikan(Request $request, PesananKacamata $pesanan)
    {
        $v = Validator::make($request->all(), [
            'metode_pembayaran' => ['nullable', Rule::in(['tunai', 'qris', 'transfer', 'kartu'])],
            'uang_diterima'     => ['nullable', 'numeric', 'min:0'],
        ]);
        if ($v->fails()) {
            return back()->with('error', $v->errors()->first());
        }

        $kembalian = null;
        $dilunasi  = 0.0;

        try {
            DB::transaction(function () use ($pesanan, $request, &$kembalian, &$dilunasi) {
                $p = PesananKacamata::lockForUpdate()->findOrFail($pesanan->id);

                if ($p->status !== 'siap_diambil') {
                    throw new RuntimeException('Hanya pesanan yang semua kacamatanya siap diambil yang bisa diselesaikan.');
                }

                $nota    = Penjualan::lockForUpdate()->findOrFail($p->penjualan_id);
                $dibayar = (float) $nota->pembayaran()->sum('jumlah');
                $sisa    = max((float) $nota->total - $dibayar, 0);

                if ($sisa > 0) {
                    $metode = $request->input('metode_pembayaran');
                    if (! $metode) {
                        throw new RuntimeException('Pilih metode pembayaran untuk pelunasan.');
                    }

                    $uang = null;
                    if ($metode === 'tunai') {
                        $uang = (float) $request->input('uang_diterima', 0);
                        if ($uang < $sisa) {
                            throw new RuntimeException('Uang yang diterima kurang dari sisa pembayaran.');
                        }
                        $kembalian = $uang - $sisa;
                    }

                    $nota->pembayaran()->create([
                        'jenis'         => 'pelunasan',
                        'metode'        => $metode,
                        'jumlah'        => $sisa,
                        'uang_diterima' => $uang,
                        'dibayar_pada'  => now(),
                        'user_id'       => Auth::id(),
                    ]);

                    $dilunasi = $sisa;
                }

                $p->update(['status' => 'selesai', 'selesai_pada' => now()]);
                $nota->update(['status' => 'selesai']);
            });
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $pesan = "Pesanan {$pesanan->nomor_pesanan} selesai.";
        if ($dilunasi > 0) {
            $pesan .= ' Pelunasan Rp ' . number_format($dilunasi, 0, ',', '.') . ' diterima.';
            if ($kembalian !== null && $kembalian > 0) {
                $pesan .= ' Kembalian Rp ' . number_format($kembalian, 0, ',', '.') . '.';
            }
        }

        return back()->with('success', $pesan);
    }

    /**
     * Pembatalan pesanan yang masih berstatus DP: DP hangus, nota ikut batal, lensa tidak kembali ke stok.
     * Frame toko yang dipakai di kacamata-kacamata pesanan ini boleh dikembalikan ke stok kalau dicentang.
     */
    public function batalkan(Request $request, PesananKacamata $pesanan, StokPesananService $stok)
    {
        $v = Validator::make($request->all(), [
            'alasan_batal'     => ['required', 'string', 'max:255'],
            'kembalikan_frame' => ['nullable', 'boolean'],
        ], [
            'alasan_batal.required' => 'Alasan pembatalan wajib diisi.',
        ]);
        if ($v->fails()) {
            return back()->with('error', $v->errors()->first());
        }

        $alasan     = trim((string) $request->input('alasan_batal'));
        $kembalikan = $request->boolean('kembalikan_frame');
        $frameBalik = false;

        try {
            DB::transaction(function () use ($pesanan, $alasan, $kembalikan, $stok, &$frameBalik) {
                $p = PesananKacamata::lockForUpdate()->findOrFail($pesanan->id);

                if (in_array($p->status, ['selesai', 'batal'], true)) {
                    throw new RuntimeException("Pesanan {$p->nomor_pesanan} sudah " . strtolower(PesananKacamata::STATUS[$p->status]) . ', tidak bisa dibatalkan.');
                }

                $nota    = Penjualan::lockForUpdate()->findOrFail($p->penjualan_id);
                $dibayar = (float) $nota->pembayaran()->sum('jumlah');
                $sisa    = max((float) $nota->total - $dibayar, 0);

                if ($sisa <= 0) {
                    throw new RuntimeException('Pesanan ini sudah lunas. Pembatalan dan pengembalian dana untuk pesanan lunas ditangani lewat Modul Retur (belum tersedia).');
                }

                if ($kembalikan) {
                    // Frame toko yang dipakai kacamata pada pesanan ini, dikelompokkan per baris nota
                    $grup = $p->items()->whereNotNull('frame_detail_id')->get()->groupBy('frame_detail_id');

                    if ($grup->isEmpty()) {
                        throw new RuntimeException('Pesanan ini memakai frame bawaan pelanggan, jadi tidak ada frame toko yang bisa dikembalikan ke stok.');
                    }

                    foreach ($grup as $detailId => $daftarItem) {
                        $qty   = $daftarItem->count();
                        $baris = $nota->detail()->whereKey($detailId)->lockForUpdate()->first();
                        if (! $baris) {
                            throw new RuntimeException('Baris frame pada nota tidak ditemukan.');
                        }

                        $bisaKembali = (int) $baris->jumlah - (int) $baris->jumlah_kembali;
                        if ($bisaKembali < $qty) {
                            throw new RuntimeException('Frame pada nota ini sudah pernah dikembalikan ke stok.');
                        }

                        // Harga beli batch baru = HPP rata-rata per unit saat frame dijual
                        $hppPerUnit = $baris->jumlah > 0 ? round((float) $baris->hpp / (int) $baris->jumlah, 2) : 0.0;

                        $stok->kembalikanKeStok(
                            (int) $baris->barang_id,
                            $qty,
                            $hppPerUnit,
                            'penjualan',
                            $nota->id,
                            "Frame dikembalikan ke stok, pesanan {$p->nomor_pesanan} dibatalkan",
                            Auth::id()
                        );

                        $baris->increment('jumlah_kembali', $qty);
                        $frameBalik = true;
                    }
                }

                $p->update([
                    'status'             => 'batal',
                    'alasan_batal'       => $alasan,
                    'dibatalkan_pada'    => now(),
                    'dibatalkan_oleh'    => Auth::id(),
                    'frame_dikembalikan' => $frameBalik,
                ]);
                $nota->update(['status' => 'batal']);
            });
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $pesan = "Pesanan {$pesanan->nomor_pesanan} dibatalkan, DP hangus.";
        if ($frameBalik) {
            $pesan .= ' Frame dikembalikan ke stok.';
        }

        return back()->with('success', $pesan);
    }
}