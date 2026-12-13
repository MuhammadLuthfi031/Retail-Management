<?php

namespace App\Models;

use App\Support\Number;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;

class Product extends Model
{
    use HasFactory;

    protected $fillable = [
        'category_id',
        'tracking_mode',
        'name',
        'sku',
        // 'stock' SENGAJA TIDAK fillable (§QA-007) — satu-satunya jalur sah
        // untuk mengubah stok adalah StockMovement::record(), yang menulisnya
        // lewat assignment atribut langsung ($product->stock = ...), BUKAN
        // mass-assignment. Kalau ada kode baru mencoba
        // Product::create(['stock' => ...]) atau $product->update(['stock' =>
        // ...]) langsung, itu akan gagal EKSPLISIT (lihat
        // Model::preventSilentlyDiscardingAttributes() di AppServiceProvider)
        // alih-alih lolos diam-diam tanpa tercatat di stock_movements.
        'min_stock',
        'average_cost',
        'allow_fractional_sale',
        'image',
        'description',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'allow_fractional_sale' => 'boolean',
            'stock' => 'decimal:3',
            'min_stock' => 'decimal:3',
        ];
    }

    // === Relasi ===

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function units()
    {
        // PENTING: urutkan berdasarkan conversion_to_base TERBESAR ke
        // TERKECIL dulu (bukan cuma sort_order) sebagai default DI LEVEL
        // RELASI INI — supaya aturan "satuan dasar selalu di baris PALING
        // BAWAH" (§3.2) otomatis berlaku self-healing di MANA PUN relasi ini
        // dipakai, termasuk kalau nanti ada kode baru yang query
        // `$product->units` polos tanpa override manual seperti yang selama
        // ini dilakukan ProductController & PosController. conversion_to_base
        // satuan dasar SELALU 1 (angka terkecil yang mungkin), jadi urutan
        // ini otomatis menaruhnya di baris terakhir apa pun nilai sort_order
        // yang tersimpan (termasuk data legacy yang sort_order-nya salah).
        // sort_order tetap dipakai sbg tie-breaker kedua (mis. 2 satuan yang
        // kebetulan sama conversion_to_base-nya).
        return $this->hasMany(ProductUnit::class)->orderByDesc('conversion_to_base')->orderBy('sort_order');
    }

    public function baseUnit()
    {
        return $this->hasOne(ProductUnit::class)->where('is_base_unit', true);
    }

    public function purchaseUnit()
    {
        return $this->hasOne(ProductUnit::class)->where('is_purchase_unit', true);
    }

    public function stockMovements()
    {
        return $this->hasMany(StockMovement::class);
    }

    public function transactionDetails()
    {
        return $this->hasMany(TransactionDetail::class);
    }

    public function purchaseOrderItems()
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    // === Helper ===

    public function isLowStock(): bool
    {
        return $this->stock <= $this->min_stock;
    }

    /** Label mode tracking yang enak dibaca di UI. */
    public function trackingModeLabel(): string
    {
        return $this->tracking_mode === 'weight' ? 'Timbang / Curah' : 'Satuan Diskrit';
    }

    public function scopeLowStock(Builder $query): Builder
    {
        return $query->whereColumn('stock', '<=', 'min_stock');
    }

    /**
     * Tiga status stok yang saling lepas (laporan Stok): habis | hampir habis | aman.
     * scopeLowStock() sengaja TIDAK diubah: ia menggabungkan habis + hampir habis dan masih
     * dipakai Dashboard, POS, dan Gudang.
     */
    public function scopeHabis(Builder $query): Builder
    {
        return $query->where('stock', '<=', 0);
    }

    public function scopeHampirHabis(Builder $query): Builder
    {
        return $query->where('stock', '>', 0)->whereColumn('stock', '<=', 'min_stock');
    }

    public function scopeAman(Builder $query): Builder
    {
        return $query->where('stock', '>', 0)->whereColumn('stock', '>', 'min_stock');
    }

    /** @return 'habis'|'hampir'|'aman' */
    public function stockStatus(): string
    {
        $stock = (float) $this->stock;

        if ($stock <= 0) {
            return 'habis';
        }

        return $stock <= (float) $this->min_stock ? 'hampir' : 'aman';
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Auto-generate SKU urut ("PRD-0001") kalau kolom sku dikosongkan di form
     * (lihat createWithUniqueSku()). PENTING (race condition): kunci baris
     * produk TERAKHIR yang SKU-nya mengikuti pola auto-generate ini dengan
     * lockForUpdate() — pola yang sama dengan
     * Transaction::generateInvoiceNumber() dan PurchaseOrder::generatePoNumber().
     * WAJIB dipanggil dari dalam DB::transaction() yang sudah berjalan.
     */
    public static function generateSku(): string
    {
        $last = self::where('sku', 'like', 'PRD-%')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        $number = $last ? ((int) substr($last->sku, 4)) + 1 : 1;

        // PENTING (QA-004): kolom `sku` juga bisa diisi MANUAL, dan SKU manual
        // boleh saja berawalan "PRD-" tapi bukan angka (mis. "PRD-ABC" => (int)
        // 0 => kandidat "PRD-0001") atau lebih kecil dari SKU auto yang sudah
        // ada. Tanpa pengecekan ini kandidat bisa menabrak SKU existing, dan
        // karena generateSku() deterministik, 3x percobaan ulang di
        // createWithUniqueSku() menghasilkan kandidat yang sama persis -> HTTP
        // 500. Naikkan nomor sampai menemukan yang benar-benar kosong (query
        // tambahan hanya terjadi saat memang ada tabrakan).
        while (self::where('sku', self::formatAutoSku($number))->exists()) {
            $number++;
        }

        return self::formatAutoSku($number);
    }

    private static function formatAutoSku(int $number): string
    {
        return 'PRD-' . str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Simpan Product baru dengan SKU yang DIJAMIN unik, walau ada 2 admin/gudang
     * yang buat produk baru nyaris bersamaan tanpa isi SKU manual. Dipakai
     * ProductController::store() sebagai pengganti
     * `self::create([...'sku' => generateSku()...])` langsung.
     *
     * Kalau caller SUDAH mengisi 'sku' manual (bukan dikosongkan), retry di
     * sini dilewati sama sekali — keunikannya sudah divalidasi di level
     * request (`unique:products,sku`) sebelum sampai ke method ini, jadi
     * generateSku() tidak relevan untuk kasus itu.
     *
     * Kenapa perlu lapis retry padahal generateSku() sudah dikunci: sama
     * seperti Transaction::createWithUniqueInvoice() — lock di atas cuma
     * bekerja kalau SUDAH ADA baris produk lain dengan pola SKU itu untuk
     * dikunci. Untuk produk PERTAMA yang dibuat dengan pola ini, 2 proses
     * bisa sama-sama lolos dengan angka yang sama lalu sama-sama coba INSERT.
     */
    public static function createWithUniqueSku(array $attributes, int $maxAttempts = 3): self
    {
        if (! empty($attributes['sku'])) {
            return self::create($attributes);
        }

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return self::create([
                    ...$attributes,
                    'sku' => self::generateSku(),
                ]);
            } catch (QueryException $e) {
                $isIntegrityViolation = $e->getCode() === '23000';

                if (! $isIntegrityViolation || $attempt === $maxAttempts) {
                    throw $e;
                }
                // Lanjut ke percobaan berikutnya dengan SKU baru.
            }
        }

        // Baris ini secara LOGIKA tidak akan pernah kesampaian — percobaan
        // terakhir ($attempt === $maxAttempts) di atas selalu throw kalau
        // masih gagal. Tetap ditulis eksplisit supaya PHP & static analyzer
        // tidak menganggap method ber-return-type `self` ini diam-diam bisa
        // menghasilkan null.
        throw new \RuntimeException('Gagal membuat SKU produk yang unik setelah beberapa kali percobaan.');
    }

    /**
     * Hitung ulang harga pokok rata-rata tertimbang setelah ada barang masuk.
     * Dipanggil dari proses konfirmasi penerimaan pembelian (PurchaseOrderItem).
     *
     * PENTING: parameter kedua adalah TOTAL biaya batch yang masuk (harga_beli
     * x qty_beli, dalam satuan pembelian aslinya) — BUKAN harga per satuan
     * dasar yang sudah dibulatkan. Alasannya: kalau caller membulatkan dulu
     * "harga per satuan dasar" (mis. harga per dus dibagi konversi ke sachet)
     * SEBELUM dikalikan lagi dengan qty di sini, hasilnya jadi pembulatan
     * GANDA yang nilainya kecil per transaksi tapi TERAKUMULASI setiap kali
     * ada penerimaan barang sepanjang umur produk — lama-lama HPP tercatat
     * bisa menyimpang cukup jauh dari yang seharusnya, padahal ini basis
     * Laporan Laba/Rugi (§7.3). Total biaya batch (unit_price x qty_beli)
     * SELALU exact tanpa pembagian apa pun, jadi pembulatan cukup dilakukan
     * SATU KALI di akhir formula ini saja.
     */
    public function recalculateAverageCost(float $incomingQty, float $incomingTotalCost): int
    {
        $currentStock = (float) $this->stock;
        $currentAvgCost = (int) $this->average_cost;

        if ($currentStock <= 0) {
            return (int) round($incomingTotalCost / max($incomingQty, 0.001));
        }

        $newAvgCost = (($currentStock * $currentAvgCost) + $incomingTotalCost)
            / ($currentStock + $incomingQty);

        return (int) round($newAvgCost);
    }

    /**
     * Hitung ulang harga pokok rata-rata setelah sebagian persediaan DIKELUARKAN dengan
     * nilai tertentu (retur ke supplier, QA-025). Kebalikan recalculateAverageCost():
     *
     *   avg baru = (stok x avg - nilai keluar) / (stok - qty keluar)
     *
     * Contoh: stok 200 @1.500 (total Rp 300.000); batch kedua 100 @2.000 diretur penuh
     * (nilai Rp 200.000) -> (300.000 - 200.000) / 100 = Rp 1.000.
     *
     * Kasus tepi (sengaja):
     *  - Stok habis (sisa <= 0): rata-rata lama DIPERTAHANKAN. Tidak ada barang tersisa yang
     *    perlu dinilai, dan penerimaan berikutnya mengabaikan rata-rata lama (stok <= 0).
     *  - Hasil negatif (nilai retur > nilai persediaan tercatat, mis. harga PO jauh di atas
     *    rata-rata karena batch lain lebih murah): dijepit ke 0, tidak pernah negatif.
     *  - Pembulatan hanya SATU KALI di akhir, dari nilai exact (sama seperti saat barang masuk).
     *
     * Dipanggil HANYA dari StockMovement::record() SEBELUM stok dikurangi ($this->stock =
     * stok LAMA, sebelum retur ini).
     */
    public function recalculateAverageCostAfterRemoval(float $outgoingQty, float $outgoingValue): int
    {
        $currentStock = (float) $this->stock;
        $currentAvgCost = (int) $this->average_cost;
        $remaining = $currentStock - $outgoingQty;

        if ($remaining <= 0.0005) {
            return $currentAvgCost;
        }

        $newAvgCost = (($currentStock * $currentAvgCost) - $outgoingValue) / $remaining;

        return max(0, (int) round($newAvgCost));
    }

    /**
     * Pecah sebuah kuantitas (dalam satuan dasar) jadi kombinasi satuan dari
     * yang TERBESAR ke TERKECIL — supaya angka besar di satuan dasar enak
     * dibaca. Contoh (1 dus=288 sachet, 1 renceng=12 sachet, dasar=sachet):
     *   290 -> [['dus', 1], ['sachet', 2]]      (renceng dilewati, sisanya 0)
     *    20 -> [['renceng', 1], ['sachet', 8]]
     *
     * PENTING: relasi `units` harus SUDAH di-eager-load oleh controller
     * pemanggil (bukan lazy-load di sini) — kalau tidak, dan environment
     * mengaktifkan `Model::preventLazyLoading()`, ini akan melempar
     * LazyLoadingViolationException.
     *
     * Hanya berlaku untuk mode `unit`. Untuk mode `weight` (timbang/curah),
     * breakdown berjenjang tidak relevan karena kuantitasnya kontinu/bebas —
     * caller sebaiknya cek `tracking_mode` dulu atau langsung pakai formatStock().
     */
    public function stockBreakdown(float $quantity): array
    {
        $units = $this->units->sortByDesc('conversion_to_base')->values();

        if ($units->isEmpty()) {
            return [['unit_name' => '', 'qty' => round($quantity, 3)]];
        }

        $remaining = round($quantity, 3);
        $result = [];

        foreach ($units as $unit) {
            $conversion = (float) $unit->conversion_to_base;
            if ($conversion <= 0) {
                continue;
            }

            if ($unit->is_base_unit) {
                // Baris dasar selalu jadi "penampung" sisa akhir — termasuk
                // kalau sisanya pecahan (jarang, tapi mungkin untuk data lama).
                // Kalau belum ada satuan lain yang kepakai sama sekali (misal
                // stok 0), tetap tampilkan "0 <satuan dasar>" daripada kosong.
                if ($remaining > 0.0001 || empty($result)) {
                    $result[] = ['unit_name' => $unit->unit_name, 'qty' => $remaining];
                }
                continue;
            }

            $count = floor(($remaining + 0.0001) / $conversion);
            if ($count >= 1) {
                $result[] = ['unit_name' => $unit->unit_name, 'qty' => $count];
                $remaining = round($remaining - ($count * $conversion), 3);
            }
        }

        return $result;
    }

    /**
     * Format kuantitas (satuan dasar) jadi teks siap tampil di UI, breakdown
     * berjenjang dari satuan terbesar ke terkecil — berlaku untuk KEDUA mode
     * (`unit` maupun `weight`). Sisa akhir di satuan dasar ditampilkan apa
     * adanya termasuk kalau pecahan (misal "1 kg 500.75 gram"), karena mode
     * `weight` memang mendukung kuantitas pecahan bebas.
     */
    public function formatStock(float $quantity): string
    {
        // Ambil satuan dasar dari collection $units yang sudah ter-load (bukan
        // lewat relasi baseUnit() terpisah), supaya cukup satu relasi ('units')
        // saja yang perlu di-eager-load oleh controller pemanggil.
        $base = $this->units->firstWhere('is_base_unit', true);

        if (! $base) {
            return Number::trim($quantity);
        }

        return collect($this->stockBreakdown($quantity))
            ->map(fn ($row) => Number::trim($row['qty']) . ' ' . $row['unit_name'])
            ->implode(' ');
    }
}