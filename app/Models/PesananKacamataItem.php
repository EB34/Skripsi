<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PesananKacamataItem extends Model
{
    protected $table = 'pesanan_kacamata_item';
    protected $guarded = [];

    protected $casts = [
        'dikerjakan_pada'   => 'datetime',
        'siap_diambil_pada' => 'datetime',
    ];

    public function pesanan()     { return $this->belongsTo(PesananKacamata::class, 'pesanan_id'); }
    public function frameDetail() { return $this->belongsTo(DetailPenjualan::class, 'frame_detail_id'); }
    public function lensaOd()     { return $this->belongsTo(DetailPenjualan::class, 'lensa_od_detail_id'); }
    public function lensaOs()     { return $this->belongsTo(DetailPenjualan::class, 'lensa_os_detail_id'); }
    public function refraksi()    { return $this->belongsTo(Refraksi::class, 'refraksi_id'); }
    public function petugas()     { return $this->belongsTo(User::class, 'petugas_id'); }
}