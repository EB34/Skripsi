<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Barang extends Model
{
    protected $table = 'barang';
    protected $guarded = [];

    protected $casts = [
        'tanpa_stok' => 'boolean',
    ];

    public function detailPembelian() { return $this->hasMany(DetailPembelian::class, 'barang_id'); }
    public function mutasiStok() { return $this->hasMany(MutasiStok::class, 'barang_id'); }
    public function kondisi() { return $this->hasMany(KondisiBarang::class, 'barang_id'); }
    public function laporanRusak() { return $this->hasMany(BarangRusak::class, 'barang_id'); }
    public function stokLokasi() { return $this->hasMany(StokLokasi::class, 'barang_id'); }

    // BARU: kategori barang (material frame / tipe lensa / tipe softlens), boleh kosong
    public function kategori() { return $this->belongsTo(KategoriBarang::class, 'kategori_id'); }

    /**
     * Barang yang stoknya mencapai atau di bawah batas minimumnya sendiri (sudah termasuk yang habis).
     * Barang tanpa stok (lensa custom) tidak pernah dihitung.
     */
    public function scopeMenipis($query)
    {
        return $query->where('tanpa_stok', false)
            ->whereColumn('stok_tersedia', '<=', 'stok_minimum');
    }

    /** Batch FIFO yang masih ada sisanya, dari yang terlama (aturan sama dengan keluarFifo). */
    public function batchAktif()
    {
        return $this->hasMany(DetailPembelian::class, 'barang_id')
            ->where('sisa_jumlah', '>', 0)
            ->whereNotNull('tanggal_masuk')
            ->orderBy('tanggal_masuk')
            ->orderBy('id');
    }

    /** Nilai persediaan = jumlah (sisa_jumlah x harga_beli) semua batch aktif. */
    public function nilaiPersediaan(): float
    {
        return (float) DetailPembelian::where('barang_id', $this->id)
            ->where('sisa_jumlah', '>', 0)
            ->whereNotNull('tanggal_masuk')
            ->selectRaw('COALESCE(SUM(sisa_jumlah * harga_beli), 0) as total')
            ->value('total');
    }

    /**
     * Status stok: habis / menipis / aman.
     * "Menipis" jika stok <= stok_minimum milik barang itu sendiri.
     * Barang tanpa stok (lensa custom) selalu "aman" karena memang tidak punya stok.
     */
    public function getStatusStokAttribute(): string
    {
        if ($this->tanpa_stok) {
            return 'aman';
        }
        if ($this->stok_tersedia <= 0) {
            return 'habis';
        }
        if ($this->stok_tersedia <= $this->stok_minimum) {
            return 'menipis';
        }
        return 'aman';
    }

    /** Label jenis barang untuk tabel monitoring. */
    public function getKategoriLabelAttribute(): string
    {
        return match ($this->jenis) {
            'frame'    => 'Frame Kacamata',
            'lensa'    => 'Lensa',
            'softlens' => 'Softlens',
            default    => ucfirst((string) $this->jenis),
        };
    }

    /**
     * Ukuran sebagai teks, misalnya "SPH -2.25 / CYL -0.50".
     * Berlaku untuk lensa dan softlens. Null untuk frame, lensa custom, atau barang yang SPH-nya belum diisi.
     */
    public function getUkuranLabelAttribute(): ?string
    {
        if (! in_array($this->jenis, ['lensa', 'softlens'], true) || $this->sph === null) {
            return null;
        }

        $f = fn ($v) => ((float) $v > 0 ? '+' : '') . number_format((float) $v, 2, '.', '');

        return 'SPH ' . $f($this->sph) . ' / CYL ' . $f($this->cyl ?? 0);
    }

        /** URL gambar produk, atau null kalau belum ada gambar. Butuh `php artisan storage:link`. */
    public function getGambarUrlAttribute(): ?string
    {
        return $this->gambar ? asset('storage/' . $this->gambar) : null;
    }

    /** Label untuk dropdown: "SVWMC - Lensa Single Vision MC index 1,56 | SPH -1.50 / CYL 0.00" */
    public function getLabelLengkapAttribute(): string
    {
        $label = $this->kode_model . ' - ' . $this->merk;

        return $this->ukuran_label ? $label . ' | ' . $this->ukuran_label : $label;
    }
}