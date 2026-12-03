<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\BarangRusak;
use App\Models\PembayaranPenjualan;
use App\Models\Penjualan;
use App\Models\PesananKacamata;
use App\Models\ReturSupplier;
use App\Models\User;
use App\Models\DetailPenjualan;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        /** @var User $user */
        $user    = Auth::user();
        $isOwner = $user->isOwner();

        // Periodeper minggu ato bulan
        $periode  = $request->query('periode') === 'bulan' ? 'bulan' : 'minggu';
        $sekarang = Carbon::now();

        if ($periode === 'bulan') {
            $awal  = $sekarang->copy()->startOfMonth();
            $akhir = $sekarang->copy()->endOfMonth();
        } else {
            $awal  = $sekarang->copy()->startOfWeek(Carbon::MONDAY);
            $akhir = $sekarang->copy()->endOfWeek(Carbon::SUNDAY);
        }

        $labelPeriode = $awal->copy()->locale('id')->translatedFormat('j M')
            . ' - ' . $akhir->copy()->locale('id')->translatedFormat('j M Y');

        // ===== Data Owner + Staff =====
        $data = [
            'isOwner'      => $isOwner,
            'periode'      => $periode,
            'labelPeriode' => $labelPeriode,

            'stokMenipis'  => Barang::menipis()->count(),
            'stokKritis'   => Barang::menipis()
                ->orderByRaw('CAST(stok_tersedia AS SIGNED) - CAST(stok_minimum AS SIGNED) asc')
                ->orderBy('kode_model')
                ->limit(5)
                ->get(),

            'antrean' => PesananKacamata::aktif()
                ->with([
                        'customer',
                        'items.frameDetail.barang',
                        'items.lensaOd.barang',
                        'items.lensaOs.barang',
                        'items.petugas',
                    ])
                ->orderByRaw("FIELD(status, 'siap_diambil', 'dikerjakan', 'menunggu')")
                ->orderBy('id')
                ->limit(6)
                ->get(),

            'pesananMenunggu'   => PesananKacamata::where('status', 'menunggu')->count(),
            'pesananDikerjakan' => PesananKacamata::where('status', 'dikerjakan')->count(),
            'pesananSiap'       => PesananKacamata::where('status', 'siap_diambil')->count(),
            'pesananBelumAda'   => PesananKacamata::where('status', 'menunggu')->whereNull('petugas_id')->count(),
            'pesananSaya'       => PesananKacamata::where('status', 'dikerjakan')->where('petugas_id', $user->id)->count(),

            // Jmlh nota dlm periode
            'jumlahNota' => Penjualan::whereBetween('tanggal', [$awal->toDateString(), $akhir->toDateString()])->count(),

            // Barang yg terjual wkt stok sistem kurang dan belum ditandai sudah dipesan
            'kurangStok' => DetailPenjualan::with(['barang', 'penjualan.customer'])
                ->where('jumlah_kurang', '>', 0)
                ->whereNull('sudah_dipesan_pada')
                ->whereHas('penjualan', fn ($q) => $q->where('status', '!=', 'batal'))
                ->orderBy('id')
                ->get(),
        ];

            // ===== Data khusus Staff =====
            if (! $isOwner) {
                $data['rusakSaya'] = BarangRusak::where('user_id', $user->id)
                    ->whereBetween('created_at', [$awal, $akhir])
                    ->count();

                return view('dashboard', $data);
            }

        // ===== Data khusus Owner =====
        $data['uangMasuk'] = (float) PembayaranPenjualan::whereBetween('dibayar_pada', [$awal, $akhir])->sum('jumlah');

        // Piutang = buat liat total transaksi yg blm lunas/bru dp
        $data['piutang'] = Penjualan::where('status', 'berjalan')
            ->withSum('pembayaran', 'jumlah')
            ->get()
            ->sum(fn (Penjualan $p) => $p->sisa_bayar);

        $rusak = BarangRusak::whereBetween('created_at', [$awal, $akhir]);
        $data['rusakDilaporkan'] = (clone $rusak)->count();
        $data['rusakMenunggu']   = (clone $rusak)->where('status', 'menunggu_barang_rusak' === '' ? '' : 'menunggu_keputusan')->count();

        $data['returPerStatus'] = ReturSupplier::whereBetween('tanggal', [$awal->toDateString(), $akhir->toDateString()])
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return view('dashboard', $data);
    }
}