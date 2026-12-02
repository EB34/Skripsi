<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pesanan_kacamata_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pesanan_id')->constrained('pesanan_kacamata')->cascadeOnDelete();
            $table->unsignedTinyInteger('urutan')->default(1);                      // Kacamata 1, 2, 3 ...
            $table->unique(['pesanan_id', 'urutan']);

            // Unit pada nota: baris detail_penjualan + nomor buah/biji di baris itu
            $table->foreignId('frame_detail_id')->nullable()->constrained('detail_penjualan')->nullOnDelete(); // kosong = frame bawaan pelanggan
            $table->unsignedSmallInteger('frame_no')->nullable();
            $table->foreignId('lensa_od_detail_id')->nullable()->constrained('detail_penjualan')->nullOnDelete(); // kosong = lensa lama / tidak dari nota
            $table->unsignedSmallInteger('lensa_od_no')->nullable();
            $table->foreignId('lensa_os_detail_id')->nullable()->constrained('detail_penjualan')->nullOnDelete();
            $table->unsignedSmallInteger('lensa_os_no')->nullable();

            $table->foreignId('refraksi_id')->nullable()->constrained('refraksi')->nullOnDelete(); // hanya acuan awal ukuran

            // Ukuran yang benar-benar dikerjakan (boleh berbeda dari refraksi)
            $table->decimal('od_sphere', 5, 2)->nullable();
            $table->decimal('od_cylinder', 5, 2)->nullable();
            $table->unsignedSmallInteger('od_axis')->nullable();
            $table->decimal('od_add', 4, 2)->nullable();
            $table->decimal('od_mono_pd', 4, 1)->nullable();
            $table->decimal('os_sphere', 5, 2)->nullable();
            $table->decimal('os_cylinder', 5, 2)->nullable();
            $table->unsignedSmallInteger('os_axis')->nullable();
            $table->decimal('os_add', 4, 2)->nullable();
            $table->decimal('os_mono_pd', 4, 1)->nullable();
            $table->decimal('pd_total', 4, 1)->nullable();

            // Pengerjaan per kacamata (self-assignment)
            $table->foreignId('petugas_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('status', ['menunggu', 'dikerjakan', 'siap_diambil'])->default('menunggu');
            $table->timestamp('dikerjakan_pada')->nullable();
            $table->timestamp('siap_diambil_pada')->nullable();

            $table->timestamps();
        });

        // Salin pesanan lama: tiap pesanan lama menjadi "Kacamata 1" pada pesanan yang sama.
        // Tabel pesanan_kacamata tidak diubah sama sekali.
        DB::table('pesanan_kacamata')->orderBy('id')->chunkById(100, function ($rows) {
            foreach ($rows as $p) {
                $cariDetail = fn ($barangId) => DB::table('detail_penjualan')
                    ->where('penjualan_id', $p->penjualan_id)
                    ->where('barang_id', $barangId)
                    ->value('id');

                // ---- Frame ----
                $frameDetail = $p->frame_id ? $cariDetail($p->frame_id) : null;

                // ---- Lensa per mata ----
                $od   = $p->lensa_od_detail_id ? (int) $p->lensa_od_detail_id : null;
                $os   = $p->lensa_os_detail_id ? (int) $p->lensa_os_detail_id : null;
                $noOd = null;
                $noOs = null;

                if ($od || $os) {
                    // Pesanan lama yang sudah memilih lensa per mata dari nota
                    $noOd = $od ? 1 : null;
                    $noOs = $os ? ($os === $od ? 2 : 1) : null;
                } elseif ($p->lensa_id && ($detailLensa = $cariDetail($p->lensa_id))) {
                    // Pesanan lama tanpa pilihan per mata: tentukan sisi dari ukuran yang terisi
                    $detailLensa = (int) $detailLensa;
                    $odIsi = $p->od_sphere !== null || $p->od_cylinder !== null;
                    $osIsi = $p->os_sphere !== null || $p->os_cylinder !== null;

                    if ((int) $p->jumlah_lensa >= 2 || ($odIsi && $osIsi)) {
                        $od = $detailLensa; $noOd = 1;
                        $os = $detailLensa; $noOs = 2;
                    } elseif ($osIsi && ! $odIsi) {
                        $os = $detailLensa; $noOs = 1;
                    } else {
                        $od = $detailLensa; $noOd = 1;
                    }
                }

                // ---- Status kacamata mengikuti riwayat pesanan lama ----
                if (in_array($p->status, ['menunggu', 'dikerjakan', 'siap_diambil'], true)) {
                    $status = $p->status;
                } elseif ($p->siap_diambil_pada) {
                    $status = 'siap_diambil';
                } elseif ($p->dikerjakan_pada || $p->petugas_id) {
                    $status = 'dikerjakan';
                } else {
                    $status = 'menunggu';
                }

                $baris = [
                    'pesanan_id'         => $p->id,
                    'urutan'             => 1,
                    'frame_detail_id'    => $frameDetail,
                    'frame_no'           => $frameDetail ? 1 : null,
                    'lensa_od_detail_id' => $od,
                    'lensa_od_no'        => $noOd,
                    'lensa_os_detail_id' => $os,
                    'lensa_os_no'        => $noOs,
                    'refraksi_id'        => $p->refraksi_id,
                    'pd_total'           => $p->pd_total,
                    'petugas_id'         => $p->petugas_id,
                    'status'             => $status,
                    'dikerjakan_pada'    => $p->dikerjakan_pada,
                    'siap_diambil_pada'  => $p->siap_diambil_pada,
                    'created_at'         => $p->created_at,
                    'updated_at'         => $p->updated_at,
                ];

                foreach (['od', 'os'] as $s) {
                    foreach (['sphere', 'cylinder', 'axis', 'add', 'mono_pd'] as $k) {
                        $baris["{$s}_{$k}"] = $p->{"{$s}_{$k}"};
                    }
                }

                DB::table('pesanan_kacamata_item')->insert($baris);
            }
        });
    }

    public function down(): void
    {
        // Data lama aman: semuanya masih ada di pesanan_kacamata
        Schema::dropIfExists('pesanan_kacamata_item');
    }
};