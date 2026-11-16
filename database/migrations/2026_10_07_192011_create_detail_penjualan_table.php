<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('detail_penjualan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('penjualan_id')->constrained('penjualan')->cascadeOnDelete();
            $table->foreignId('barang_id')->constrained('barang');
            $table->unsignedInteger('jumlah');
            $table->unsignedInteger('jumlah_kembali')->default(0);   // frame yang dikembalikan ke stok saat pesanan batal
            $table->decimal('harga_jual', 12, 2);
            $table->decimal('hpp', 12, 2)->default(0);

            // Bagian dari "jumlah" yang terjual saat stok sistem kosong/kurang (belum ada barangnya).
            // Berkurang otomatis saat PO diverifikasi dan barangnya masuk. HPP bagian ini diisi saat itu.
            $table->unsignedInteger('jumlah_kurang')->default(0);
            // Diisi saat petugas/Owner mencentang "Sudah dipesan" di dashboard (baris hilang dari daftar).
            $table->timestamp('sudah_dipesan_pada')->nullable();
            $table->unsignedBigInteger('sudah_dipesan_oleh')->nullable();

            // Teks ukuran lensa custom. Disusun otomatis server dari kolom lensa_* di bawah (bukan diketik petugas).
            $table->string('keterangan', 150)->nullable();

            // Ukuran lensa custom per biji (kosong untuk barang biasa)
            $table->decimal('lensa_sph', 4, 2)->nullable();
            $table->decimal('lensa_cyl', 4, 2)->nullable();
            $table->unsignedSmallInteger('lensa_axis')->nullable();
            $table->decimal('lensa_add', 4, 2)->nullable();

            $table->timestamps();

            $table->index(['barang_id', 'jumlah_kurang']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('detail_penjualan');
    }
};