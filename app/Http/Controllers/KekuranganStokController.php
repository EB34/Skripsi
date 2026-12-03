<?php

namespace App\Http\Controllers;

use App\Models\DetailPenjualan;
use Illuminate\Support\Facades\Auth;

class KekuranganStokController extends Controller
{
    // Tandain barang yg stoknya krg wkt dijual sbg sudah dipesan ke supplier spy hilang dari dashboard
    public function tandai(DetailPenjualan $detail)
    {
        if ((int) $detail->jumlah_kurang <= 0) {
            return back()->with('error', 'Barang ini sudah terpenuhi dan tidak perlu dipesan lagi.');
        }

        if ($detail->sudah_dipesan_pada !== null) {
            return back()->with('error', 'Barang ini sudah ditandai dipesan sebelumnya.');
        }

        $detail->forceFill([
            'sudah_dipesan_pada' => now(),
            'sudah_dipesan_oleh' => Auth::id(),
        ])->save();

        return back()->with('success', 'Ditandai sudah dipesan. Barang dihapus dari daftar di dashboard.');
    }
}