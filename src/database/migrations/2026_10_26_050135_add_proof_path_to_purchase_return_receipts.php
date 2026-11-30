<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Foto bukti fisik barang pengganti yang datang (sama seperti bukti penerimaan PO),
        // diunggah Gudang saat mengonfirmasi. Penerimaan pengganti MENAMBAH stok, jadi wajib
        // ada bukti.
        //
        // Sengaja nullable di level database: migrasi sebelumnya (tabel ini) sudah mungkin
        // dijalankan, dan SQLite menolak kolom NOT NULL tanpa default. KEWAJIBAN foto dijaga
        // di PurchaseReturnService::receiveReplacement() dan di controller (keduanya menolak
        // bukti kosong), serta diuji.
        Schema::table('purchase_return_receipts', function (Blueprint $table) {
            $table->string('proof_path')->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_return_receipts', function (Blueprint $table) {
            $table->dropColumn('proof_path');
        });
    }
};