<?php

namespace Tests\Feature\Admin;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnReceipt;
use App\Models\PurchaseReturnReceiptItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\PurchaseReturnService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\BuildsRetailData;
use Tests\TestCase;

/**
 * Tahap 2b — barang pengganti atas retur ke supplier (lapisan service).
 *
 * Fixture: satuan dus=144, renceng=12, sachet=1 (dasar). Skenario dasar: stok 288 sachet,
 * average_cost 1.500, PO 1 dus @ Rp 288.000. Retur 1 dus (nilai 288.000) -> stok 144,
 * average_cost 1.000 (QA-025). Pengganti penuh 1 dus bernilai 288.000 -> (144x1.000 + 288.000)/288
 * = 1.500: rata-rata kembali persis ke semula.
 */
class PurchaseReturnReplacementTest extends TestCase
{
    private const BUKTI = 'purchase-return-receipts/uji.png';

    use BuildsRetailData;
    use RefreshDatabase;

    private User $admin;
    private User $gudang;
    private PurchaseReturnService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-10-14 12:00:00'));

        $this->hindariIdUserPertama();
        $this->admin = User::factory()->admin()->create();
        $this->gudang = User::factory()->gudang()->create();
        $this->service = new PurchaseReturnService();
    }

    protected function tearDown(): void
    {
        Product::flushEventListeners();
        PurchaseOrder::flushEventListeners();
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return array{0: PurchaseOrder, 1: PurchaseOrderItem, 2: Product} */
    private function poDiterima(int $stock = 288, int $avg = 1500, int $pricePerDus = 288000, int|float $received = 1, array $productAttrs = [], ?array $units = null): array
    {
        $product = $this->makeProduct(['stock' => $stock, 'average_cost' => $avg] + $productAttrs, $units);

        $po = $this->makePurchaseOrder(['status' => 'received'], [[
            'product' => $product,
            'quantity_ordered' => $received,
            'quantity_received' => $received,
            'unit_price' => $pricePerDus,
            'subtotal' => (int) round($pricePerDus * $received),
        ]]);

        return [$po, $po->items->first(), $product];
    }

    private function unitId(Product $p, string $name): int
    {
        return $p->units->firstWhere('unit_name', $name)->id;
    }

    /** Retur via service (jalur resmi), atas nama Gudang. */
    private function buatRetur(PurchaseOrder $po, PurchaseOrderItem $item, string|int|float $qty, ?int $unitId = null): PurchaseReturn
    {
        return $this->service->process(
            $po,
            [$item->id => ['qty' => (string) $qty, 'unit_id' => $unitId ?? $item->product_unit_id]],
            'Kemasan rusak',
            (string) Str::uuid(),
            $this->gudang->id,
        );
    }

    /** Retur 1 dus + Admin menandai pengganti: kondisi awal hampir semua test. */
    private function returMenungguPengganti(int $stock = 288, int $avg = 1500, int $pricePerDus = 288000): array
    {
        [$po, $item, $product] = $this->poDiterima($stock, $avg, $pricePerDus);
        $return = $this->buatRetur($po, $item, 1);
        $return = $this->service->markReplacement($return, 'Supplier kirim ganti', $this->admin->id);

        return [$return, $po, $item, $product, $return->items()->first()];
    }

    private function terima(PurchaseReturn $return, $returnItem, string|int|float $qty, ?int $unitId = null, ?string $key = null, ?int $userId = null, string $proof = self::BUKTI)
    {
        return $this->service->receiveReplacement(
            $return,
            [$returnItem->id => ['qty' => (string) $qty, 'unit_id' => $unitId ?? $this->unitId($returnItem->product, 'dus')]],
            $key ?? (string) Str::uuid(),
            $userId ?? $this->gudang->id,
            $proof,
        );
    }

    private function gagal(callable $fn, string $needle, string $key = 'items'): void
    {
        try {
            $fn();
            $this->fail('Seharusnya melempar ValidationException');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($needle, $e->errors()[$key][0] ?? '');
        }
    }

    private function stock(Product $p): float
    {
        return (float) Product::find($p->id)->stock;
    }

    private function avg(Product $p): int
    {
        return (int) Product::find($p->id)->average_cost;
    }

    // ----------------------------------------------------------- menandai pengganti (Admin)

    public function test_admin_menandai_pengganti_status_tetap_pending_dan_stok_tidak_berubah(): void
    {
        [$po, $item, $product] = $this->poDiterima();
        $return = $this->buatRetur($po, $item, 1);

        $marked = $this->service->markReplacement($return, 'Supplier kirim ganti minggu depan', $this->admin->id);

        $fresh = PurchaseReturn::find($return->id);
        $this->assertSame('pending', $fresh->status, 'Belum tuntas: barang pengganti belum diterima');
        $this->assertSame('replacement', $fresh->settlement_type);
        $this->assertSame('Supplier kirim ganti minggu depan', $fresh->settlement_note);
        $this->assertSame($this->admin->id, $fresh->replacement_marked_by);
        $this->assertNotNull($fresh->replacement_marked_at);
        $this->assertNull($fresh->settled_by);
        $this->assertNull($fresh->settled_at);
        $this->assertTrue($fresh->isAwaitingReplacement());
        $this->assertSame($fresh->id, $marked->id);

        $this->assertEquals(144, $this->stock($product), 'Menandai tidak menambah stok');
        $this->assertSame(1000, $this->avg($product));
        $this->assertSame(0, PurchaseReturnReceipt::count());
    }

    public function test_catatan_penandaan_boleh_kosong(): void
    {
        [$po, $item] = $this->poDiterima();
        $return = $this->buatRetur($po, $item, 1);

        $this->service->markReplacement($return, null, $this->admin->id);

        $this->assertNull(PurchaseReturn::find($return->id)->settlement_note);
    }

    public function test_tidak_bisa_menandai_dua_kali_atau_setelah_selesai(): void
    {
        [$po, $item] = $this->poDiterima();
        $return = $this->buatRetur($po, $item, 1);
        $this->service->markReplacement($return, 'pertama', $this->admin->id);

        $this->gagal(fn () => $this->service->markReplacement($return, 'kedua', $this->admin->id), 'sudah ditandai menunggu', 'settlement_type');
        $this->assertSame('pertama', PurchaseReturn::find($return->id)->settlement_note, 'Catatan pertama tidak tertimpa');

        [$po2, $item2] = $this->poDiterima();
        $selesai = $this->buatRetur($po2, $item2, 1);
        $this->service->settle($selesai, 'refund', null, $this->admin->id);
        $this->gagal(fn () => $this->service->markReplacement($selesai, null, $this->admin->id), 'sudah diselesaikan', 'status');
        $this->assertSame('refund', PurchaseReturn::find($selesai->id)->settlement_type);
    }

    public function test_retur_yang_menunggu_pengganti_tidak_bisa_diselesaikan_dengan_refund_atau_potong_tagihan(): void
    {
        [$return] = $this->returMenungguPengganti();

        foreach (['refund', 'credit'] as $type) {
            $this->gagal(fn () => $this->service->settle($return, $type, null, $this->admin->id), 'menunggu barang pengganti', 'status');
        }

        $fresh = PurchaseReturn::find($return->id);
        $this->assertSame('pending', $fresh->status);
        $this->assertSame('replacement', $fresh->settlement_type);
    }

    public function test_jenis_replacement_tidak_menuntaskan_retur_lewat_settle(): void
    {
        // 'replacement' bukan jenis yang langsung menuntaskan: settle() harus menolaknya.
        [$po, $item] = $this->poDiterima();
        $return = $this->buatRetur($po, $item, 1);

        $this->gagal(fn () => $this->service->settle($return, 'replacement', null, $this->admin->id), 'tidak valid', 'settlement_type');
        $this->assertSame('pending', PurchaseReturn::find($return->id)->status);
        $this->assertNull(PurchaseReturn::find($return->id)->settlement_type);
    }

    // ----------------------------------------------------------- menerima pengganti (Gudang)

    public function test_pengganti_penuh_menambah_stok_mengembalikan_rata_rata_dan_menuntaskan_retur(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();
        $this->assertEquals(144, $this->stock($product));
        $this->assertSame(1000, $this->avg($product));

        $receipt = $this->terima($return, $returnItem, 1);

        // Stok kembali 288; rata-rata (144x1.000 + 288.000)/288 = 1.500 — persis semula.
        $this->assertEquals(288, $this->stock($product));
        $this->assertSame(1500, $this->avg($product));
        // Nilai persediaan kembali penuh.
        $this->assertSame(432000, (int) round($this->stock($product) * $this->avg($product)));

        $fresh = PurchaseReturn::find($return->id);
        $this->assertSame('settled', $fresh->status);
        $this->assertSame('replacement', $fresh->settlement_type);
        $this->assertSame($this->gudang->id, $fresh->settled_by, 'settled_by = pelaku penerimaan terakhir');
        $this->assertNotNull($fresh->settled_at);
        $this->assertSame($this->admin->id, $fresh->replacement_marked_by, 'Pemutus pengganti tetap tercatat');
        $this->assertFalse($fresh->isAwaitingReplacement());

        $this->assertTrue($receipt->wasRecentlyCreated);
        $this->assertSame($this->gudang->id, $receipt->user_id);
        $ri = $receipt->items()->first();
        $this->assertSame('dus', $ri->unit_name);
        $this->assertEquals(1, $ri->quantity);
        $this->assertEquals(144, $ri->quantity_base);
        $this->assertSame(288000, (int) $ri->value);
    }

    public function test_movement_pengganti_tercatat_sebagai_barang_masuk_dengan_referensi_nomor_retur(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();

        $this->terima($return, $returnItem, 1);

        $m = StockMovement::where('product_id', $product->id)->where('type', 'in')->latest('id')->first();
        $this->assertNotNull($m);
        $this->assertEquals(144, $m->quantity);
        $this->assertEquals(144, $m->stock_before);
        $this->assertEquals(288, $m->stock_after);
        $this->assertSame($return->return_number, $m->reference);
        $this->assertStringStartsNotWith('PO:', $m->reference, 'Jangan bercampur dengan penerimaan PO (keputusan D2)');
        $this->assertSame(2000, (int) $m->unit_cost, 'Jejak audit: 288.000 / 144');
        $this->assertSame($this->gudang->id, $m->user_id);
        $this->assertStringContainsString($return->return_number, $m->note);
    }

    public function test_pengganti_tidak_mengubah_po_maupun_item_retur(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();
        $poSebelum = PurchaseOrder::find($po->id)->only(['status', 'total_amount']);
        $itemSebelum = PurchaseOrderItem::find($item->id)->quantity_received;
        $retSebelum = $returnItem->fresh()->only(['quantity', 'quantity_base', 'value']);

        $this->terima($return, $returnItem, 1);

        $this->assertSame($poSebelum, PurchaseOrder::find($po->id)->only(['status', 'total_amount']));
        $this->assertEquals($itemSebelum, PurchaseOrderItem::find($item->id)->quantity_received);
        $this->assertEquals($retSebelum, $returnItem->fresh()->only(['quantity', 'quantity_base', 'value']));
    }

    public function test_pengganti_sebagian_lalu_sisanya_rata_rata_berantai_dan_total_nilai_tepat(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();

        // 0,5 dus = 72 sachet, nilai 144.000. (144x1.000 + 144.000)/216 = 1.333,33 -> 1.333.
        $this->terima($return, $returnItem, '0.5');
        $this->assertEquals(216, $this->stock($product));
        $this->assertSame(1333, $this->avg($product));
        $this->assertSame('pending', PurchaseReturn::find($return->id)->status, 'Belum semua pengganti diterima');
        $this->assertTrue($this->service->canReceiveReplacement(PurchaseReturn::find($return->id)));
        $this->assertEquals(72, $this->service->replacementStates($return)->first()['remaining_base_milli'] / 1000);

        // Sisa 72 sachet mengambil SISA nilai (144.000): (216x1.333 + 144.000)/288 = 1.499,75 -> 1.500.
        $this->terima($return, $returnItem, '0.5');
        $this->assertEquals(288, $this->stock($product));
        $this->assertSame(1500, $this->avg($product));
        $this->assertSame('settled', PurchaseReturn::find($return->id)->status);
        $this->assertFalse($this->service->canReceiveReplacement(PurchaseReturn::find($return->id)));

        $this->assertSame(288000, (int) PurchaseReturnReceiptItem::sum('value'), 'Total biaya semua penerimaan = nilai item retur');
        $this->assertSame(2, PurchaseReturnReceipt::count());
    }

    public function test_pembulatan_nilai_pengganti_per_penerimaan_total_tetap_tepat(): void
    {
        // Nilai item 100.001 dibagi tiga penerimaan 48 sachet: 33.334 + 33.334 + sisa 33.333.
        [$po, $item, $product] = $this->poDiterima(288, 1500, 100001);
        $return = $this->buatRetur($po, $item, 1);
        $return = $this->service->markReplacement($return, null, $this->admin->id);
        $returnItem = $return->items()->first();
        $sachet = $this->unitId($product, 'sachet');

        foreach ([48, 48, 48] as $qty) {
            $this->terima($return, $returnItem, $qty, $sachet);
        }

        // 3 x 48 = 144 sachet = seluruh yang diretur; terima dalam urutan id.
        $values = PurchaseReturnReceiptItem::orderBy('id')->pluck('value')->map(fn ($v) => (int) $v)->all();
        $this->assertSame([33334, 33334, 33333], $values);
        $this->assertSame(100001, array_sum($values));
        $this->assertSame('settled', PurchaseReturn::find($return->id)->status);
    }

    public function test_batas_qty_pengganti_kumulatif_tidak_pernah_melebihi_yang_diretur(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();

        $this->gagal(fn () => $this->terima($return, $returnItem, 2), 'melebihi sisa');
        $this->assertEquals(144, $this->stock($product));

        $this->terima($return, $returnItem, '0.75');                       // 108 sachet
        $this->gagal(fn () => $this->terima($return, $returnItem, '0.5'), 'melebihi sisa');   // sisa tinggal 0,25 dus
        $this->assertEquals(252, $this->stock($product));

        $this->terima($return, $returnItem, '0.25');                       // tepat di batas lolos
        $this->assertEquals(288, $this->stock($product));
        $this->assertSame('settled', PurchaseReturn::find($return->id)->status);
    }

    public function test_pesan_batas_menyebut_sisa_dalam_satuan_dasar(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();

        $this->gagal(fn () => $this->terima($return, $returnItem, 2), '144 sachet');
    }

    public function test_satuan_penerimaan_boleh_beda_dari_satuan_retur(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();

        // 6 renceng = 72 sachet (nilai 144.000), lalu 72 sachet sisanya.
        $this->terima($return, $returnItem, 6, $this->unitId($product, 'renceng'));
        $this->assertEquals(216, $this->stock($product));
        $this->terima($return, $returnItem, 72, $this->unitId($product, 'sachet'));

        $this->assertEquals(288, $this->stock($product));
        $this->assertSame('settled', PurchaseReturn::find($return->id)->status);
        $this->assertSame(['renceng', 'sachet'], PurchaseReturnReceiptItem::orderBy('id')->pluck('unit_name')->all());
    }

    public function test_satuan_milik_produk_lain_ditolak(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();
        $lain = $this->makeProduct();

        $this->gagal(fn () => $this->terima($return, $returnItem, 1, $lain->units->first()->id), 'satuan yang valid');
        $this->assertEquals(144, $this->stock($product));
    }

    public function test_produk_non_curah_tidak_boleh_pecahan_satuan_dasar_curah_boleh(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();

        // 0,5 sachet = pecahan satuan dasar untuk produk biasa.
        $this->gagal(fn () => $this->terima($return, $returnItem, '0.5', $this->unitId($product, 'sachet')), 'tidak bisa diterima dalam pecahan');

        // Curah: karung 25 kg; 2 karung @250.000 diterima, stok 50 kg; retur 1 karung (25 kg, nilai 250.000).
        $units = [
            ['unit_name' => 'karung', 'conversion_to_base' => 25, 'is_purchase_unit' => true],
            ['unit_name' => 'kg', 'conversion_to_base' => 1, 'selling_price' => 12000, 'is_base_unit' => true],
        ];
        [$po2, $item2, $curah] = $this->poDiterima(50, 10000, 250000, 2, ['tracking_mode' => 'weight', 'allow_fractional_sale' => true], $units);
        $ret2 = $this->service->markReplacement($this->buatRetur($po2, $item2, 1), null, $this->admin->id);
        $ri2 = $ret2->items()->first();

        // 12,5 kg pengganti: nilai 125.000; stok 25 -> 37,5; rata-rata (25x10.000 + 125.000)/37,5 = 10.000.
        $this->terima($ret2, $ri2, '12.5', $this->unitId($curah, 'kg'));
        $this->assertEquals(37.5, $this->stock($curah));
        $this->assertSame(10000, $this->avg($curah));
    }

    public function test_stok_nol_setelah_retur_pengganti_menetapkan_rata_rata_dari_nilai_retur(): void
    {
        // Satu-satunya batch (144 sachet @2.000) diretur penuh: stok 0, rata-rata lama dipertahankan.
        // PO-nya @432.000/dus (3.000/sachet): pengganti dinilai dari harga PO itu, bukan rata-rata lama.
        [$po, $item, $product] = $this->poDiterima(144, 2000, 432000);
        $return = $this->buatRetur($po, $item, 1);
        $this->assertEquals(0, $this->stock($product));
        $this->assertSame(2000, $this->avg($product));

        $return = $this->service->markReplacement($return, null, $this->admin->id);
        $this->terima($return, $return->items()->first(), 1);

        $this->assertEquals(144, $this->stock($product));
        $this->assertSame(3000, $this->avg($product), 'Stok 0 -> rata-rata ikut biaya batch pengganti (432.000/144)');
    }

    public function test_biaya_pengganti_exact_bukan_per_satuan_dasar_yang_dibulatkan(): void
    {
        // Stok 145 @923, PO 1 dus (144 sachet) @ Rp 137.288 (= 953,39/sachet, tidak habis dibagi).
        // Retur 1 dus: stok 1; (145x923 - 137.288) negatif -> rata-rata dijepit 0.
        // Pengganti: (1x0 + 137.288)/145 = 946,8 -> 947.
        // Memakai biaya per sachet yang dibulatkan (953 x 144 = 137.232) akan menghasilkan 946.
        [$po, $item, $product] = $this->poDiterima(145, 923, 137288);
        $return = $this->buatRetur($po, $item, 1);
        $this->assertEquals(1, $this->stock($product));
        $this->assertSame(0, $this->avg($product));

        $return = $this->service->markReplacement($return, null, $this->admin->id);
        $this->terima($return, $return->items()->first(), 1);

        $this->assertEquals(145, $this->stock($product));
        $this->assertSame(947, $this->avg($product));
    }

    public function test_barang_yang_sebagian_sudah_terjual_rata_rata_tetap_benar(): void
    {
        // Stok 288 @1.500; retur 1 dus (stok 144, avg 1.000); 100 sachet terjual (stok 44, avg tetap 1.000);
        // pengganti 1 dus (144 @ 2.000 = 288.000): (44x1.000 + 288.000)/188 = 1.765,96 -> 1.766.
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();
        StockMovement::record($product, 'sale', 100, $this->gudang->id, 'INV-X');
        $this->assertEquals(44, $this->stock($product));
        $this->assertSame(1000, $this->avg($product));

        $this->terima($return, $returnItem, 1);

        $this->assertEquals(188, $this->stock($product));
        $this->assertSame(1766, $this->avg($product));
    }

    // ----------------------------------------------------------- status & hak

    public function test_belum_ditandai_pengganti_penerimaan_ditolak(): void
    {
        [$po, $item, $product] = $this->poDiterima();
        $return = $this->buatRetur($po, $item, 1);
        $returnItem = $return->items()->first();

        $this->gagal(fn () => $this->terima($return, $returnItem, 1), 'belum menandai');
        $this->assertEquals(144, $this->stock($product));
        $this->assertSame(0, PurchaseReturnReceipt::count());
    }

    public function test_retur_yang_sudah_selesai_dengan_refund_tidak_menerima_pengganti(): void
    {
        [$po, $item, $product] = $this->poDiterima();
        $return = $this->buatRetur($po, $item, 1);
        $this->service->settle($return, 'refund', null, $this->admin->id);

        $this->gagal(fn () => $this->terima($return, $return->items()->first(), 1), 'sudah selesai');
        $this->assertEquals(144, $this->stock($product));
    }

    public function test_setelah_tuntas_tidak_bisa_menerima_lagi(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();
        $this->terima($return, $returnItem, 1);

        $this->gagal(fn () => $this->terima($return, $returnItem, '0.25'), 'sudah selesai');
        $this->assertEquals(288, $this->stock($product));
        $this->assertSame(1, PurchaseReturnReceipt::count());
    }

    public function test_baris_dari_retur_lain_atau_semua_kosong_ditolak(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();
        [$retLain, , , , $itemLain] = $this->returMenungguPengganti();

        // Item milik retur lain.
        $this->gagal(fn () => $this->service->receiveReplacement(
            $return,
            [$itemLain->id => ['qty' => '1', 'unit_id' => $this->unitId($itemLain->product, 'dus')]],
            (string) Str::uuid(),
            $this->gudang->id,
            self::BUKTI,
        ), 'bukan bagian dari retur ini');

        // Semua qty kosong/nol.
        foreach ([[''], ['0'], [null]] as [$qty]) {
            $this->gagal(fn () => $this->service->receiveReplacement(
                $return,
                [$returnItem->id => ['qty' => $qty, 'unit_id' => $this->unitId($product, 'dus')]],
                (string) Str::uuid(),
                $this->gudang->id,
                self::BUKTI,
            ), 'minimal pada satu barang');
        }

        $this->assertSame(0, PurchaseReturnReceipt::count());
    }

    public function test_baris_qty_nol_diabaikan_baris_lain_diproses(): void
    {
        $p1 = $this->makeProduct(['stock' => 288, 'average_cost' => 1500]);
        $p2 = $this->makeProduct(['stock' => 288, 'average_cost' => 1500]);
        $po = $this->makePurchaseOrder(['status' => 'received'], [
            ['product' => $p1, 'quantity_ordered' => 1, 'quantity_received' => 1, 'unit_price' => 288000, 'subtotal' => 288000],
            ['product' => $p2, 'quantity_ordered' => 1, 'quantity_received' => 1, 'unit_price' => 288000, 'subtotal' => 288000],
        ]);
        [$i1, $i2] = $po->items->all();
        $return = $this->service->process($po, [
            $i1->id => ['qty' => '1', 'unit_id' => $i1->product_unit_id],
            $i2->id => ['qty' => '1', 'unit_id' => $i2->product_unit_id],
        ], 'Rusak', (string) Str::uuid(), $this->gudang->id, self::BUKTI);
        $return = $this->service->markReplacement($return, null, $this->admin->id);
        [$r1, $r2] = $return->items()->orderBy('id')->get()->all();

        $this->service->receiveReplacement($return, [
            $r1->id => ['qty' => '1', 'unit_id' => $this->unitId($p1, 'dus')],
            $r2->id => ['qty' => '0', 'unit_id' => $this->unitId($p2, 'dus')],
        ], (string) Str::uuid(), $this->gudang->id, self::BUKTI);

        $this->assertEquals(288, $this->stock($p1));
        $this->assertEquals(144, $this->stock($p2), 'Produk ke-2 belum diganti');
        $this->assertSame('pending', PurchaseReturn::find($return->id)->status, 'Belum semua barang terganti');
        $this->assertSame(1, PurchaseReturnReceiptItem::count());
    }

    // ----------------------------------------------------------- atomik & idempotensi

    public function test_satu_baris_tidak_valid_membatalkan_seluruh_penerimaan(): void
    {
        $p1 = $this->makeProduct(['stock' => 288, 'average_cost' => 1500]);
        $p2 = $this->makeProduct(['stock' => 288, 'average_cost' => 1500]);
        $po = $this->makePurchaseOrder(['status' => 'received'], [
            ['product' => $p1, 'quantity_ordered' => 1, 'quantity_received' => 1, 'unit_price' => 288000, 'subtotal' => 288000],
            ['product' => $p2, 'quantity_ordered' => 1, 'quantity_received' => 1, 'unit_price' => 288000, 'subtotal' => 288000],
        ]);
        [$i1, $i2] = $po->items->all();
        $return = $this->service->process($po, [
            $i1->id => ['qty' => '1', 'unit_id' => $i1->product_unit_id],
            $i2->id => ['qty' => '1', 'unit_id' => $i2->product_unit_id],
        ], 'Rusak', (string) Str::uuid(), $this->gudang->id, self::BUKTI);
        $return = $this->service->markReplacement($return, null, $this->admin->id);
        [$r1, $r2] = $return->items()->orderBy('id')->get()->all();

        $this->gagal(fn () => $this->service->receiveReplacement($return, [
            $r1->id => ['qty' => '1', 'unit_id' => $this->unitId($p1, 'dus')],
            $r2->id => ['qty' => '5', 'unit_id' => $this->unitId($p2, 'dus')],   // melebihi sisa
        ], (string) Str::uuid(), $this->gudang->id, self::BUKTI), 'melebihi sisa');

        $this->assertEquals(144, $this->stock($p1), 'Baris valid pun tidak boleh ikut masuk');
        $this->assertSame(1000, $this->avg($p1));
        $this->assertSame(0, PurchaseReturnReceipt::count());
        $this->assertSame(0, PurchaseReturnReceiptItem::count());
    }

    public function test_kegagalan_di_tengah_proses_membatalkan_seluruh_penerimaan(): void
    {
        $p1 = $this->makeProduct(['stock' => 288, 'average_cost' => 1500]);
        $p2 = $this->makeProduct(['stock' => 288, 'average_cost' => 1500]);
        $po = $this->makePurchaseOrder(['status' => 'received'], [
            ['product' => $p1, 'quantity_ordered' => 1, 'quantity_received' => 1, 'unit_price' => 288000, 'subtotal' => 288000],
            ['product' => $p2, 'quantity_ordered' => 1, 'quantity_received' => 1, 'unit_price' => 288000, 'subtotal' => 288000],
        ]);
        [$i1, $i2] = $po->items->all();
        $return = $this->service->process($po, [
            $i1->id => ['qty' => '1', 'unit_id' => $i1->product_unit_id],
            $i2->id => ['qty' => '1', 'unit_id' => $i2->product_unit_id],
        ], 'Rusak', (string) Str::uuid(), $this->gudang->id, self::BUKTI);
        $return = $this->service->markReplacement($return, null, $this->admin->id);
        [$r1, $r2] = $return->items()->orderBy('id')->get()->all();

        // DB gagal saat menambah stok produk ke-2 (SETELAH produk ke-1 berhasil).
        Product::saving(function (Product $p) use ($p2) {
            if ($p->id === $p2->id && $p->isDirty('stock')) {
                throw new \RuntimeException('simulasi gagal');
            }
        });

        try {
            $this->service->receiveReplacement($return, [
                $r1->id => ['qty' => '1', 'unit_id' => $this->unitId($p1, 'dus')],
                $r2->id => ['qty' => '1', 'unit_id' => $this->unitId($p2, 'dus')],
            ], (string) Str::uuid(), $this->gudang->id, self::BUKTI);
            $this->fail('Seharusnya melempar exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulasi gagal', $e->getMessage());
        }

        $this->assertEquals(144, $this->stock($p1), 'Stok produk ke-1 harus ikut ter-rollback');
        $this->assertSame(1000, $this->avg($p1), 'average_cost produk ke-1 ikut ter-rollback');
        $this->assertSame(0, PurchaseReturnReceipt::count());
        $this->assertSame('pending', PurchaseReturn::find($return->id)->status);
    }

    public function test_kirim_ulang_dengan_kunci_sama_tidak_menambah_stok_dua_kali(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();
        $key = (string) Str::uuid();

        $pertama = $this->terima($return, $returnItem, '0.25', null, $key);   // 36 sachet
        $kedua = $this->terima($return, $returnItem, '0.25', null, $key);     // dobel-klik

        $this->assertTrue($pertama->wasRecentlyCreated);
        $this->assertFalse($kedua->wasRecentlyCreated);
        $this->assertSame($pertama->id, $kedua->id);
        $this->assertEquals(180, $this->stock($product), '144 + 36 sekali saja');
        $this->assertSame(1, PurchaseReturnReceipt::count());
        $this->assertSame(1, StockMovement::where('reference', $return->return_number)->where('type', 'in')->count());
    }

    public function test_replay_tetap_dikenali_walau_retur_sudah_tuntas(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();
        $key = (string) Str::uuid();

        $pertama = $this->terima($return, $returnItem, 1, null, $key);
        $this->assertSame('settled', PurchaseReturn::find($return->id)->status);

        $ulang = $this->terima($return, $returnItem, 1, null, $key);

        $this->assertSame($pertama->id, $ulang->id);
        $this->assertEquals(288, $this->stock($product));
    }

    public function test_kunci_yang_sama_untuk_retur_atau_pelaku_lain_ditolak(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();
        [$retLain, , , , $itemLain] = $this->returMenungguPengganti();
        $key = (string) Str::uuid();
        $this->terima($return, $returnItem, '0.25', null, $key);

        // Retur lain memakai kunci itu.
        $this->gagal(fn () => $this->terima($retLain, $itemLain, '0.25', null, $key), 'sudah dipakai', 'idempotency_key');
        // Pelaku lain pada retur yang sama.
        $this->gagal(fn () => $this->terima($return, $returnItem, '0.25', null, $key, $this->admin->id), 'sudah dipakai', 'idempotency_key');

        $this->assertSame(1, PurchaseReturnReceipt::count());
    }

    // ----------------------------------------------------------- bantu tampilan (tahap berikutnya)

    public function test_replacement_states_melaporkan_sisa_dan_nilai(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();
        $this->terima($return, $returnItem, '0.5');

        $s = $this->service->replacementStates(PurchaseReturn::find($return->id))->first();

        $this->assertSame(144000, $s['returned_base_milli']);
        $this->assertSame(72000, $s['received_base_milli']);
        $this->assertSame(72000, $s['remaining_base_milli']);
        $this->assertSame(288000, $s['total_value']);
        $this->assertSame(144000, $s['received_value']);
        $this->assertSame(144000, $s['remaining_value']);
        $this->assertSame('sachet', $s['base_unit_name']);
    }

    // ----------------------------------------------------------- foto bukti (wajib)

    public function test_penerimaan_pengganti_tanpa_foto_bukti_ditolak_dan_tidak_ada_yang_berubah(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();

        foreach (['', '   '] as $kosong) {
            $this->gagal(fn () => $this->terima($return, $returnItem, 1, null, null, null, $kosong), 'Foto bukti', 'proof');
        }

        $this->assertEquals(144, $this->stock($product));
        $this->assertSame(1000, $this->avg($product));
        $this->assertSame(0, PurchaseReturnReceipt::count());
        $this->assertSame('pending', PurchaseReturn::find($return->id)->status);
    }

    public function test_path_foto_bukti_tersimpan_di_penerimaan(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();

        $receipt = $this->terima($return, $returnItem, '0.5', null, null, null, 'purchase-return-receipts/abc123.jpg');

        $this->assertSame('purchase-return-receipts/abc123.jpg', $receipt->fresh()->proof_path);
    }

    public function test_replay_mengembalikan_penerimaan_lama_dengan_foto_lama(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();
        $key = (string) Str::uuid();

        $pertama = $this->terima($return, $returnItem, '0.25', null, $key, null, 'purchase-return-receipts/pertama.jpg');
        $ulang = $this->terima($return, $returnItem, '0.25', null, $key, null, 'purchase-return-receipts/kedua.jpg');

        $this->assertSame($pertama->id, $ulang->id);
        $this->assertFalse($ulang->wasRecentlyCreated);
        $this->assertSame('purchase-return-receipts/pertama.jpg', $ulang->fresh()->proof_path, 'Foto kedua tidak menimpa; caller menghapusnya');
    }

    // ----------------------------------------------------------- ringkasan untuk kartu PO

    public function test_replacement_progress_hanya_untuk_retur_yang_menunggu_pengganti(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();
        [$poLain, $itemLain] = $this->poDiterima();
        $returLain = $this->buatRetur($poLain, $itemLain, 1);   // belum ditandai pengganti
        [$poRefund, $itemRefund] = $this->poDiterima();
        $returRefund = $this->buatRetur($poRefund, $itemRefund, 1);
        $this->service->settle($returRefund, 'refund', null, $this->admin->id);

        $semua = collect([PurchaseReturn::find($return->id), PurchaseReturn::find($returLain->id), PurchaseReturn::find($returRefund->id)]);
        $progress = $this->service->replacementProgress($semua);

        $this->assertSame([$return->id], array_keys($progress));
        $this->assertSame(['can_receive' => true, 'any_received' => false], $progress[$return->id]);
        $this->assertSame([], $this->service->replacementProgress(collect()));
    }

    public function test_replacement_progress_melacak_sebagian_dan_tuntas_per_item(): void
    {
        [$return, $po, $item, $product, $returnItem] = $this->returMenungguPengganti();

        $this->terima($return, $returnItem, '0.5');
        $p = $this->service->replacementProgress(collect([PurchaseReturn::find($return->id)]));
        $this->assertSame(['can_receive' => true, 'any_received' => true], $p[$return->id]);

        $this->terima($return, $returnItem, '0.5');
        // Sudah tuntas (settled): tidak lagi dianggap menunggu pengganti.
        $this->assertSame([], $this->service->replacementProgress(collect([PurchaseReturn::find($return->id)])));
    }

    public function test_replacement_progress_dua_item_satu_lengkap_satu_belum(): void
    {
        $p1 = $this->makeProduct(['stock' => 288, 'average_cost' => 1500]);
        $p2 = $this->makeProduct(['stock' => 288, 'average_cost' => 1500]);
        $po = $this->makePurchaseOrder(['status' => 'received'], [
            ['product' => $p1, 'quantity_ordered' => 1, 'quantity_received' => 1, 'unit_price' => 288000, 'subtotal' => 288000],
            ['product' => $p2, 'quantity_ordered' => 1, 'quantity_received' => 1, 'unit_price' => 288000, 'subtotal' => 288000],
        ]);
        [$i1, $i2] = $po->items->all();
        $return = $this->service->process($po, [
            $i1->id => ['qty' => '1', 'unit_id' => $i1->product_unit_id],
            $i2->id => ['qty' => '1', 'unit_id' => $i2->product_unit_id],
        ], 'Rusak', (string) Str::uuid(), $this->gudang->id);
        $return = $this->service->markReplacement($return, null, $this->admin->id);
        [$r1] = $return->items()->orderBy('id')->get()->all();

        $this->service->receiveReplacement($return, [$r1->id => ['qty' => '1', 'unit_id' => $this->unitId($p1, 'dus')]], (string) Str::uuid(), $this->gudang->id, self::BUKTI);

        $p = $this->service->replacementProgress(collect([PurchaseReturn::find($return->id)]));
        $this->assertSame(['can_receive' => true, 'any_received' => true], $p[$return->id], 'Item ke-2 belum diganti');
    }

    public function test_can_receive_replacement_hanya_saat_menunggu_pengganti(): void
    {
        [$po, $item] = $this->poDiterima();
        $return = $this->buatRetur($po, $item, 1);
        $this->assertFalse($this->service->canReceiveReplacement($return), 'Belum ditandai');

        $return = $this->service->markReplacement($return, null, $this->admin->id);
        $this->assertTrue($this->service->canReceiveReplacement($return));

        $this->terima($return, $return->items()->first(), 1);
        $this->assertFalse($this->service->canReceiveReplacement(PurchaseReturn::find($return->id)), 'Sudah tuntas');
    }

    public function test_retur_yang_sudah_ada_sebelum_migrasi_tetap_bisa_diselesaikan_seperti_biasa(): void
    {
        // Retur lama (tanpa kolom pengganti terisi): alur refund/credit tidak berubah.
        [$po, $item, $product] = $this->poDiterima();
        $return = $this->buatRetur($po, $item, 1);
        $this->assertNull($return->replacement_marked_by);
        $this->assertNull($return->replacement_marked_at);

        $this->service->settle($return, 'credit', 'Potong tagihan', $this->admin->id);

        $fresh = PurchaseReturn::find($return->id);
        $this->assertSame('settled', $fresh->status);
        $this->assertSame('credit', $fresh->settlement_type);
        $this->assertNull($fresh->replacement_marked_by);
    }
}