<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PesananKacamata extends Model
{
    protected $table = 'pesanan_kacamata';
    protected $guarded = [];

    protected $casts = [
        'estimasi_selesai'   => 'date',
        'dikerjakan_pada'    => 'datetime',
        'siap_diambil_pada'  => 'datetime',
        'selesai_pada'       => 'datetime',
        'dibatalkan_pada'    => 'datetime',
        'frame_dikembalikan' => 'boolean',
    ];

    public const STATUS = [
        'menunggu'     => 'Menunggu Pengerjaan',
        'dikerjakan'   => 'Sedang Dikerjakan',
        'siap_diambil' => 'Siap Diambil',
        'selesai'      => 'Selesai',
        'batal'        => 'Dibatalkan',
    ];

    public function penjualan() { return $this->belongsTo(Penjualan::class, 'penjualan_id'); }
    public function customer()  { return $this->belongsTo(Customer::class, 'customer_id'); }
    public function pencatat()  { return $this->belongsTo(User::class, 'dibuat_oleh'); }
    public function pembatal()  { return $this->belongsTo(User::class, 'dibatalkan_oleh'); }

    // Satu pesanan berisi satu atau lebih kacamata
    public function items() { return $this->hasMany(PesananKacamataItem::class, 'pesanan_id')->orderBy('urutan'); }

    public function logNotifikasi()
    {
        return $this->hasMany(LogNotifikasi::class, 'referensi_id')
            ->where('referensi_tipe', 'pesanan');
    }

    public function scopeAktif($query)
    {
        return $query->whereNotIn('status', ['selesai', 'batal']);
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUS[$this->status] ?? $this->status;
    }

    /**
     * Menyamakan status header dengan status semua kacamata.
     * Panggil di dalam transaksi, setelah header dikunci (lockForUpdate).
     * Mengembalikan true kalau pesanan BARU SAJA menjadi "siap_diambil" (saatnya kirim WhatsApp).
     */
    public function sinkronStatus(): bool
    {
        if (! in_array($this->status, ['menunggu', 'dikerjakan', 'siap_diambil'], true)) {
            return false;
        }

        $status = $this->items()->pluck('status');
        if ($status->isEmpty()) {
            return false;
        }

        if ($status->every(fn ($s) => $s === 'siap_diambil')) {
            $baru = 'siap_diambil';
        } elseif ($status->every(fn ($s) => $s === 'menunggu')) {
            $baru = 'menunggu';
        } else {
            $baru = 'dikerjakan';
        }

        if ($baru === $this->status) {
            return false;
        }

        $ubah = ['status' => $baru];
        if ($baru === 'dikerjakan' && ! $this->dikerjakan_pada) {
            $ubah['dikerjakan_pada'] = now();
        }
        if ($baru === 'siap_diambil') {
            $ubah['siap_diambil_pada'] = now();
        }
        $this->update($ubah);

        return $baru === 'siap_diambil';
    }
}