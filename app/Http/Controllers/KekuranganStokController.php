<?php

namespace App\Http\Controllers;

use App\Models\DetailPenjualan;
use Illuminate\Support\Facades\Auth;

class KekuranganStokController extends Controller
{
    /** Menandai barang yang stoknya kurang saat dijual sebagai "sudah dipesan ke supplier" (hilang dari dashboard). */
    public function tandai(DetailPenjualan $detail)
    {
        if ((int) $detail->jumlah_kurang <= 0) {
            return back()->with('error', 'Barang ini sudah terpenuhi dan tidak perlu dipesan lagi.');
        }

        if ($detail->sudah_dipesan_pada !== null) {
            return back()->with('error', 'Barang ini sudah ditandai dipesan sebelumnya.');
        }

        // forceFill: tidak bergantung pada $fillable di model DetailPenjualan
        $detail->forceFill([
            'sudah_dipesan_pada' => now(),
            'sudah_dipesan_oleh' => Auth::id(),
        ])->save();

        return back()->with('success', 'Ditandai sudah dipesan. Barang dihapus dari daftar di dashboard.');
    }
}