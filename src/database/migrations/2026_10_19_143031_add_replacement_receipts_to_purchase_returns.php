<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tahap 2b — barang pengganti dari supplier atas retur.
        //
        // Alur: Admin menandai retur 'replacement' (status TETAP 'pending' sampai semua
        // pengganti diterima), lalu Gudang mengonfirmasi penerimaan pengganti (boleh
        // bertahap). Retur menjadi 'settled' saat semua barang yang diretur sudah terganti.
        Schema::table('purchase_returns', function (Blueprint $table) {
            // Siapa & kapan Admin memutuskan "minta pengganti" (settled_by/settled_at baru
            // terisi saat retur tuntas, dan memuat pelaku penerimaan terakhir).
            $table->foreignId('replacement_marked_by')->nullable()->after('settled_at')
                ->constrained('users')->restrictOnDelete();
            $table->timestamp('replacement_marked_at')->nullable()->after('replacement_marked_by');
        });

        // Satu baris = satu kali Gudang mengonfirmasi penerimaan pengganti (bisa sebagian).
        // idempotency_key mencegah dobel-klik menambah stok dua kali.
        Schema::create('purchase_return_receipts', function (Blueprint $table) {
            $table->id();
            $table->uuid('idempotency_key')->unique();
            $table->foreignId('purchase_return_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete(); // penerima (Gudang/Admin)
            $table->timestamps();

            $table->index('purchase_return_id');
        });

        Schema::create('purchase_return_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_return_receipt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_return_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();

            // Snapshot satuan saat diterima (boleh beda dari satuan retur, seperti saat retur).
            $table->string('unit_name');
            $table->decimal('unit_conversion', 12, 3);
            $table->decimal('quantity', 12, 3);       // dalam satuan yang dipilih
            $table->decimal('quantity_base', 14, 3);  // dalam satuan dasar — dasar batas & penambahan stok

            // Biaya persediaan batch ini = bagian proporsional dari nilai item retur (harga asli
            // di PO), BUKAN harga nol: dipakai menghitung ulang average_cost. HANYA terlihat Admin.
            $table->unsignedBigInteger('value');
            $table->timestamps();

            $table->index('purchase_return_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_return_receipt_items');
        Schema::dropIfExists('purchase_return_receipts');

        Schema::table('purchase_returns', function (Blueprint $table) {
            $table->dropForeign(['replacement_marked_by']);
            $table->dropColumn(['replacement_marked_by', 'replacement_marked_at']);
        });
    }
};