<?php

namespace App\Http\Controllers;

use App\Models\KerugianOperasional;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class KerugianController extends Controller
{
    public function index(Request $request)
    {
        $aturan = [
            'jenis'  => ['nullable', 'in:' . implode(',', array_keys(KerugianOperasional::JENIS))],
            'dari'   => ['nullable', 'date'],
            'sampai' => ['nullable', 'date'],
        ];
        // Aturan "sampai ga blh sblm dr" cmn dipake klo tgl "dari" diisi
        if ($request->filled('dari')) {
            $aturan['sampai'][] = 'after_or_equal:dari';
        }

        $data = $request->validate($aturan, [
            'jenis.in'               => 'Jenis kerugian tidak valid.',
            'dari.date'              => 'Tanggal awal tidak valid.',
            'sampai.date'            => 'Tanggal akhir tidak valid.',
            'sampai.after_or_equal'  => 'Tanggal akhir tidak boleh sebelum tanggal awal.',
        ]);

        $jenis  = $data['jenis'] ?? null;
        $dari   = $data['dari'] ?? null;
        $sampai = $data['sampai'] ?? null;

        // Ringkasan per jenis= cmn mengikuti periode,ga ngikutin filter jenis
        $baris = $this->terapkanPeriode(KerugianOperasional::query(), $dari, $sampai)
            ->selectRaw('jenis, SUM(nilai) as total, SUM(jumlah) as unit')
            ->groupBy('jenis')
            ->get()
            ->keyBy('jenis');

            // Buat card di view, ga ngikutin filter jenis
        $ringkas = [];
        foreach (KerugianOperasional::JENIS as $kode => $label) {
            $ringkas[$kode] = [
                'label' => $label,
                'nilai' => (float) ($baris[$kode]->total ?? 0),
                'unit'  => (int) ($baris[$kode]->unit ?? 0),
            ];
        }
        $totalPeriode = array_sum(array_column($ringkas, 'nilai'));

        // Daftar= mengikuti periode + jenis
        $daftar = $this->terapkanPeriode(KerugianOperasional::with(['barang', 'user']), $dari, $sampai);
        if ($jenis) {
            $daftar->where('jenis', $jenis);
        }

        $totalTampil = (float) (clone $daftar)->sum('nilai');

        $daftar = $daftar->orderByDesc('tanggal')->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('kerugian.index', [
            'daftar'       => $daftar,
            'ringkas'      => $ringkas,
            'totalPeriode' => $totalPeriode,
            'totalTampil'  => $totalTampil,
            'jenisOpsi'    => KerugianOperasional::JENIS,
            'jenis'        => $jenis,
            'dari'         => $dari,
            'sampai'       => $sampai,
        ]);
    }

    // Batasin tanggal awal dan akhir di query
    private function terapkanPeriode($query, ?string $dari, ?string $sampai)
    {
        if ($dari) {
            $query->where('tanggal', '>=', Carbon::parse($dari)->startOfDay());
        }
        if ($sampai) {
            $query->where('tanggal', '<=', Carbon::parse($sampai)->endOfDay());
        }

        return $query;
    }
}