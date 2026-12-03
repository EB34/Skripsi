<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\DetailPembelian;
use App\Models\DetailPenjualan;
use App\Models\DetailReturSupplier;
use App\Models\Pembelian;
use App\Models\ReturSupplier;
use App\Models\Supplier;
use App\Services\StokService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class PembelianController extends Controller
{
        public function index(Request $request)
    {
        $isOwner = $request->user()->isOwner();

        $pembelian = Pembelian::with([
                'supplier', 'detail.barang', 'retur',
                'detail.detailPenjualan.penjualan.customer',
            ])
            ->latest('tanggal')
            ->latest('id')
            ->paginate(10);

        // Data buat popup Buat PO
        $supplier = collect();
        $barang   = collect();
        $custom   = collect();
        $prefill  = [];

        if ($isOwner) {
            $supplier = Supplier::with('kontak')->orderBy('nama_perusahaan')->get();

            // PO barang stok, lensa custom ga ikt
            $barang = Barang::where('tanpa_stok', false)
            ->orderBy('kode_model')
            ->orderBy('cyl')
            ->orderBy('sph')
            ->get();

            // Lensa custom yg msh menunggu dipesan, nota berjalan dan ga punya PO aktif
            $custom = DetailPenjualan::with(['barang', 'penjualan.customer'])
                ->whereHas('barang', fn ($q) => $q->where('tanpa_stok', true))
                ->whereHas('penjualan', fn ($q) => $q->where('status', 'berjalan'))
                ->whereDoesntHave('pembelianAktif')
                ->orderBy('id')
                ->get();

            // Buat prefill bagian tombol buat PO di dashboard, Barang + jumlah diambil dari baris itu
            if ($request->filled('kurang')) {
                $baris = DetailPenjualan::where('jumlah_kurang', '>', 0)
                    ->whereNull('sudah_dipesan_pada')
                    ->find($request->input('kurang'));

                if ($baris && $barang->contains('id', $baris->barang_id)) {
                    $prefill = [[
                        'barang_id' => $baris->barang_id,
                        'jumlah'    => (int) $baris->jumlah_kurang,
                    ]];
                }
            }
        }

        return view('pembelian.index', compact('pembelian', 'supplier', 'barang', 'custom', 'isOwner', 'prefill'));
    }

    public function store(Request $request)
    {
        $custom = $request->input('jenis') === 'custom';

        $rules = [
            'supplier_id'        => ['required', 'exists:supplier,id'],
            'tanggal'            => ['required', 'date'],
            'jenis'              => ['required', 'in:stok,custom'],
            'items'              => ['required', 'array', 'min:1'],
            'items.*.harga_beli' => ['required', 'numeric', 'min:0'],
        ];

        $rules += $custom
            ? ['items.*.detail_penjualan_id' => ['required', 'distinct', 'exists:detail_penjualan,id']]
            : [
                'items.*.barang_id' => ['required', 'exists:barang,id'],
                'items.*.jumlah'    => ['required', 'integer', 'min:1'],
            ];

        $data = $request->validate($rules, [
            'items.required' => 'Tambahkan minimal satu barang.',
        ]);

        try {
            $pembelian = DB::transaction(function () use ($data, $custom) {
                if ($custom) {
                    $ids   = collect($data['items'])->pluck('detail_penjualan_id');
                    $baris = DetailPenjualan::with(['barang', 'penjualan'])
                        ->whereIn('id', $ids)
                        // Kunci baris spy tdk dipesan 2x oleh 2 user yg berbeda
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                    foreach ($data['items'] as $item) {
                        $dp = $baris[$item['detail_penjualan_id']] ?? null;

                        // Memastikan yg dipilih adlh lensa custom
                        if (! $dp || ! $dp->barang->tanpa_stok) {
                            throw new RuntimeException('Ada baris yang bukan lensa custom.');
                        }
                        if ($dp->penjualan->status !== 'berjalan') {
                            throw new RuntimeException("{$dp->label_nota}: nota tidak lagi berjalan, tidak bisa dipesan.");
                        }
                        // Lensa custom cmn blh dipesan klo nota msh berjalan
                        $sudahAda = DetailPembelian::where('detail_penjualan_id', $dp->id)
                            ->where('diretur', false)
                            ->exists();
                        if ($sudahAda) {
                            throw new RuntimeException("{$dp->label_nota}: lensa ini sudah pernah dipesan ke supplier.");
                        }
                    }
                } else {
                    // Mencegah pemesanan double, Cmn PO yg blm diretur yg dihitung
                    $ada = Barang::whereIn('id', collect($data['items'])->pluck('barang_id'))
                        ->where('tanpa_stok', true)->exists();
                    if ($ada) {
                        throw new RuntimeException('Lensa custom dipesan lewat jenis "Lensa Custom", bukan sebagai barang stok.');
                    }
                }

                // Buat no + header PO, Nomor PO= PO-ddmmyyyy-urutan di hari itu, Cth: PO-31082026-1
                $urut  = Pembelian::whereDate('tanggal', $data['tanggal'])->count() + 1;
                $nomor = 'PO-' . date('dmY', strtotime($data['tanggal'])) . '-' . $urut;

                $p = Pembelian::create([
                    'nomor_po'    => $nomor,
                    'tanggal'     => $data['tanggal'],
                    'supplier_id' => $data['supplier_id'],
                    'status'      => 'menunggu_pengiriman',
                ]);

                // Buat baris detail PO, lensa custom + stok dipisah
                foreach ($data['items'] as $item) {
                    if ($custom) {
                        $dp = $baris[$item['detail_penjualan_id']];
                        $p->detail()->create([
                            'barang_id'           => $dp->barang_id,
                            'detail_penjualan_id' => $dp->id,
                            'keterangan_ukuran'   => $dp->keterangan,
                            'jumlah_dipesan'      => 1,
                            'harga_beli'          => $item['harga_beli'],
                            'sisa_jumlah'         => 0,
                        ]);
                    } else {
                        // Klo lensa custom, sll referensi ke nota
                        $p->detail()->create([
                            'barang_id'      => $item['barang_id'],
                            'jumlah_dipesan' => $item['jumlah'],
                            'harga_beli'     => $item['harga_beli'],
                            'sisa_jumlah'    => 0,
                        ]);
                    }
                }

                return $p;
            });
        } catch (RuntimeException $e) {
            // withErrors + withInput spy popup Buat PO terbuka lagi dan sdh terisi dgn isian tadi
            return back()->withInput()->withErrors(['items' => $e->getMessage()]);
        }

        return redirect()->route('pembelian.index')
            ->with('success', "Pesanan {$pembelian->nomor_po} berhasil dibuat.");
    }

    public function show(Request $request, Pembelian $pembelian)
    {
        $pembelian->load([
            'supplier', 'detail.barang', 'retur.detail.barang',
            'detail.detailPenjualan.penjualan.customer',
        ]);

        $isOwner = $request->user()->isOwner();

        return view('pembelian.show', compact('pembelian', 'isOwner'));
    }

    public function terima(Request $request, Pembelian $pembelian, StokService $stok)
    {
        $request->validate([
            'nomor_invoice_supplier' => ['nullable', 'string', 'max:100'],
            'item'                   => ['required', 'array'],
            'item.*.diterima'        => ['required', 'integer', 'min:0'],
            'item.*.cacat'           => ['required', 'integer', 'min:0'],
            'item.*.keterangan'      => ['nullable', 'string', 'max:255'],
            'catatan_penerima'       => ['nullable', 'string'],
        ]);

        $pembelian->load('detail.barang');

        // Cek aturan dlu
        foreach ($pembelian->detail as $d) {
            $in = $request->input("item.{$d->id}");

            if (! $in) {
                return back()->with('error', 'Data barang pada checklist tidak lengkap.');
            }

            $diterima = (int) $in['diterima'];
            $cacat    = (int) $in['cacat'];
            $kode     = $d->barang->kode_model;

            if ($diterima > $d->jumlah_dipesan) {
                return back()->with('error', "{$kode}: jumlah diterima melebihi jumlah dipesan ({$d->jumlah_dipesan}).");
            }
            if ($cacat > $diterima) {
                return back()->with('error', "{$kode}: jumlah cacat tidak boleh lebih besar dari jumlah diterima.");
            }
        }

        try {
            DB::transaction(function () use ($request, $pembelian, $stok) {
                // Ambil ulang dgn kunci, spy pesanan yg sm tdk bs diverifikasi 2x
                $p = Pembelian::lockForUpdate()->with('detail')->findOrFail($pembelian->id);

                if ($p->status !== 'menunggu_pengiriman') {
                    throw new RuntimeException('Pesanan ini sudah diverifikasi sebelumnya.');
                }

                $lengkap    = true;
                $returItems = [];

                foreach ($p->detail as $d) {
                    $in       = $request->input("item.{$d->id}");
                    $diterima = (int) $in['diterima'];
                    $cacat    = (int) $in['cacat'];
                    $bagus    = $diterima - $cacat;
                    $isCustom = $d->detail_penjualan_id !== null;
                    $ket      = $in['keterangan'] ?? null;

                    if ($isCustom) {
                        // Lensa custom bukan batch FIFO, tidak masuk stok
                        $d->update([
                            'jumlah_diterima'  => $diterima,
                            'jumlah_cacat'     => $cacat,
                            'keterangan_cacat' => $ket,
                            'sisa_jumlah'      => 0,
                            'tanggal_masuk'    => null,
                        ]);

                        // HPP dr nota = harga beli x jumlah yg baik, klo cacat, HPP ttp 0 smpe ada pengganti
                        if ($bagus > 0) {
                            DetailPenjualan::whereKey($d->detail_penjualan_id)
                                ->update(['hpp' => (float) $d->harga_beli * $bagus]);
                        }

                        // Ukuran ikt ke keterangan spy muncul di surat jalan retur
                        if ($cacat > 0) {
                            $ket = Str::limit(
                                trim(($ket ?: 'Cacat') . ' [Ukuran: ' . ($d->keterangan_ukuran ?: '-') . ']'),
                                255, ''
                            );
                        }
                    } else {
                        $d->update([
                            'jumlah_diterima'  => $diterima,
                            'jumlah_cacat'     => $cacat,
                            'keterangan_cacat' => $ket,
                            'sisa_jumlah'      => $bagus,     // batch FIFO baru
                            'tanggal_masuk'    => $bagus > 0 ? now() : null,
                        ]);

                        if ($bagus > 0) {
                            $stok->barangMasuk($d->barang_id, $bagus, 'pembelian', $p->id);

                            // Nota yg tadinya terjual saat stok krg dipenuhin dulu dr barang yg bru masuk
                            $this->penuhiKekurangan($stok, (int) $d->barang_id);
                        }
                    }

                    if ($cacat > 0) {
                        $returItems[] = [
                            'barang_id'           => $d->barang_id,
                            'detail_pembelian_id' => $isCustom ? $d->id : null,
                            'jumlah'              => $cacat,
                            'keterangan'          => $ket,
                        ];
                    }
                    if ($diterima < $d->jumlah_dipesan || $cacat > 0) {
                        $lengkap = false;
                    }
                }

                // Unit cacat otomatis diajukan retur ke supplier
                if ($returItems) {
                    $retur = ReturSupplier::create([
                        'pembelian_id' => $p->id,
                        'tanggal'      => now()->toDateString(),
                        'status'       => 'diajukan',
                    ]);

                    foreach ($returItems as $r) {
                        DetailReturSupplier::create([
                            'retur_supplier_id'   => $retur->id,
                            'barang_id'           => $r['barang_id'],
                            'detail_pembelian_id' => $r['detail_pembelian_id'],
                            'jumlah'              => $r['jumlah'],
                            'alasan'              => 'cacat',
                            'keterangan'          => $r['keterangan'],
                        ]);
                    }
                }

                $invoice = trim((string) $request->input('nomor_invoice_supplier'));

                $p->update([
                    'status'                 => $lengkap ? 'diterima_lengkap' : 'diterima_sebagian',
                    'catatan_penerima'       => $request->catatan_penerima,
                    'diterima_pada'          => now(),
                    'nomor_invoice_supplier' => $invoice !== '' ? $invoice : null,
                ]);
            });
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('pembelian.index')
            ->with('success', "Penerimaan {$pembelian->nomor_po} berhasil diverifikasi dan stok sudah diperbarui.");
    }

    // Buat memenuhi penjualan yg sdh tercatat tp barang blm ada di stok
    private function penuhiKekurangan(StokService $stok, int $barangId): void
    {
        $antrean = DetailPenjualan::where('barang_id', $barangId)
            ->where('jumlah_kurang', '>', 0)
            ->whereHas('penjualan', fn ($q) => $q->where('status', '!=', 'batal'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($antrean as $baris) {
            $tersedia = (int) Barang::whereKey($barangId)->value('stok_tersedia');
            if ($tersedia <= 0) {
                break;
            }

            $ambil = min((int) $baris->jumlah_kurang, $tersedia);

            // Keluarin stok dgn fifo
            $hpp = $stok->keluarFifo(
                $barangId,
                $ambil,
                'terjual',
                'penjualan',
                (int) $baris->penjualan_id,
                'Memenuhi stok yang kurang saat nota dibuat'
            );

            // Update baris nota
            $baris->forceFill([
                'hpp'           => (float) $baris->hpp + $hpp,
                'jumlah_kurang' => (int) $baris->jumlah_kurang - $ambil,
            ])->save();
        }
    }
}