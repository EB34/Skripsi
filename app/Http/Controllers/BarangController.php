<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\KategoriBarang;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class BarangController extends Controller
{
    // Barang yg pny ukuran
    private const JENIS_BERUKURAN = ['lensa', 'softlens'];

    // Ukuran kelipatan 0.25
    private function kelipatanSeperempat(): \Closure
    {
        // atribut = nama field kek sph, nilai = isi yg diketik user, gagal = callback bt nambah error
        return function (string $atribut, $nilai, \Closure $gagal) {
            if ($nilai === null || $nilai === '') {
                return;
            }
            if (((int) round((float) $nilai * 100)) % 25 !== 0) {
                $gagal("{$atribut} harus kelipatan 0,25 (contoh: -2.25).");
            }
        };
    }

    // Satu aturan validasti buat create + edit
    private function aturan(): array
    {
        return [
            'kode_model' => ['required', 'string', 'max:255'],
            'jenis'      => ['required', Rule::in(['frame', 'lensa', 'softlens'])],
            'merk'       => ['required', 'string', 'max:255'],
            // Kategori opsional, tp klo diisi hrs kategori dr jenis yg sama dgn jenis barang
            'kategori_id' => ['nullable', Rule::exists('kategori_barang', 'id')->where('jenis', request('jenis'))],
            'harga_jual' => ['required', 'numeric', 'min:0'],
            'tanpa_stok' => ['boolean'],
            // SPH wajib bt lensa + softlens, kec lensa custom (ukuran diisi wkt transaksi)
            'sph'        => [
                'nullable',
                Rule::requiredIf(fn () => in_array(request('jenis'), self::JENIS_BERUKURAN, true) && ! request()->boolean('tanpa_stok')),
                'numeric', 'between:-20,20', $this->kelipatanSeperempat(),
            ],
            'cyl'        => ['nullable', 'numeric', 'between:-10,10', $this->kelipatanSeperempat()],
            // Gambar produk opsional, hapus_gambar cmn dipake wkt ubah
            'gambar'       => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'hapus_gambar' => ['nullable', 'boolean'],
        ];
    }

    private function siapkan(Request $request): void
    {
        // Double space + tab dijadiin 1 spy "FR  001" dan "FR 001" ga jd 2 kode berbeda
        $request->merge([
            'kode_model' => preg_replace('/\s+/', ' ', trim((string) $request->input('kode_model'))),
            'merk'       => preg_replace('/\s+/', ' ', trim((string) $request->input('merk'))),
        ]);

        $jenis  = $request->input('jenis');
        // Tanpa stok cmn berlaku bt lensa, jd SPH/CYL bs dikosongin
        $custom = $jenis === 'lensa' && $request->boolean('tanpa_stok');

        // Checkbox yg ga dicentang ga dikirim browser, jd klo ga ada berarti false
        $request->merge(['tanpa_stok' => $custom]);

        if ($custom || ! in_array($jenis, self::JENIS_BERUKURAN, true)) {
            $request->merge(['sph' => null, 'cyl' => null]);
        } elseif ($request->input('cyl') === null || $request->input('cyl') === '') {
            $request->merge(['cyl' => 0]);
        }
    }

    // Pesan error untuk validasi selain kode model
    private function pesan(): array
    {
        return [
            'sph.required'       => 'SPH wajib diisi untuk lensa dan softlens (kecuali lensa custom).',
            'kategori_id.exists' => 'Kategori tidak sesuai dengan jenis barang.',
            'gambar.image'       => 'File gambar harus berupa gambar (JPG, PNG, atau WEBP).',
            'gambar.mimes'       => 'Format gambar harus JPG, PNG, atau WEBP.',
            'gambar.max'         => 'Ukuran gambar maksimal 2 MB.',
            'gambar.uploaded'    => 'Gambar gagal diunggah. Ukuran file mungkin melebihi batas server (2 MB).',
        ];
    }

    private function namaAtribut(): array
    {
        return ['sph' => 'SPH', 'cyl' => 'CYL', 'kategori_id' => 'Kategori', 'gambar' => 'Gambar'];
    }

    private function prosesGambar(Request $request, array $data, ?Barang $barang = null): array
    {
        // Buang field yg ga perlu masuk ke database
        unset($data['gambar'], $data['hapus_gambar']);

        // Cek user upload gambar ga, klo upload disimpan distorage
        if ($request->hasFile('gambar')) {
            $data['gambar'] = $request->file('gambar')->store('barang', 'public');

            // Kl udh ada gambar lama, hapus file lama dr storage
            if ($barang?->gambar) {
                Storage::disk('public')->delete($barang->gambar);
            }
            // Klo user centang hapus gambar, hps file lama dr storage + set gambar jd null
        } elseif ($barang && $barang->gambar && $request->boolean('hapus_gambar')) {
            Storage::disk('public')->delete($barang->gambar);
            $data['gambar'] = null;
        }

        return $data;
    }

    public function index(Request $request)
    {
        $barang = Barang::query()
            ->with('kategori')
            // Klo user ketik di search, cari di kode model,merk,nama kategori,ukuran. Klo kosong tampilin smw
            ->when($request->q, function ($query, $cari) {
                $query->where(function ($w) use ($cari) {
                    $w->where('kode_model', 'like', "%{$cari}%")
                        ->orWhere('merk', 'like', "%{$cari}%")
                        ->orWhereHas('kategori', fn ($k) => $k->where('nama', 'like', "%{$cari}%"));

                        // Buat cari ukuran
                    $angka = str_replace(',', '.', trim($cari));
                    if (is_numeric($angka)) {
                        $w->orWhere('sph', (float) $angka);
                        $w->orWhere('cyl', (float) $angka);
                    }
                });
            })
            ->when($request->jenis, fn ($query, $jenis) => $query->where('jenis', $jenis))
            ->when($request->kategori, fn ($query, $id) => $query->where('kategori_id', $id))
            ->orderBy('merk')
            ->orderBy('kode_model')
            ->paginate(15)
            ->withQueryString();

        return view('barang.index', [
            'barang'         => $barang,
            'daftarKategori' => KategoriBarang::orderBy('jenis')->orderBy('nama')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $this->siapkan($request);
        $data = $request->validate($this->aturan(), $this->pesan(), $this->namaAtribut());

        Barang::create($this->prosesGambar($request, $data));

        return redirect()->route('barang.index')->with('success', 'Barang berhasil ditambahkan.');
    }

    public function update(Request $request, Barang $barang)
    {
        $this->siapkan($request);
        $data = $request->validate($this->aturan(), $this->pesan(), $this->namaAtribut());

        $barang->update($this->prosesGambar($request, $data, $barang));

        return redirect()->route('barang.index')->with('success', 'Barang berhasil diperbarui.');
    }

    public function destroy(Barang $barang)
    {
        // Simpan nama file gambar, spy bs didelete dr storage stlh barang dihapus
        $gambar = $barang->gambar;

        try {
            $barang->delete();
        } catch (QueryException $e) {
            return back()->with('error', 'Barang tidak bisa dihapus karena sudah dipakai di transaksi atau riwayat stok.');
        }

        // gambar dhiapus stlh barang dihapus dari database
        if ($gambar) {
            Storage::disk('public')->delete($gambar);
        }

        return redirect()->route('barang.index')->with('success', 'Barang berhasil dihapus.');
    }
}