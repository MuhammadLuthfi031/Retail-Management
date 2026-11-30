<?php

namespace Tests\Feature\Admin;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnReceipt;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\PurchaseReturnService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\BuildsRetailData;
use Tests\TestCase;

/**
 * Tahap 2b — barang pengganti atas retur ke supplier (lapisan HTTP: rute, controller, tampilan).
 * Aturan bisnis/angka diuji di PurchaseReturnReplacementTest; di sini: akses per peran, uang tidak
 * bocor ke Gudang, foto bukti wajib & aman, file yatim, replay, dan isi halaman.
 *
 * Skenario dasar: stok 288 sachet @1.500, PO 1 dus @ Rp 288.000; retur 1 dus (stok 144, avg 1.000).
 */
class PurchaseReturnReplacementHttpTest extends TestCase
{
    use BuildsRetailData;
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private User $admin;
    private User $gudang;
    private PurchaseReturnService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-10-14 12:00:00'));
        Storage::fake('public');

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

    // ------------------------------------------------------------------ bantu

    /** File dengan ISI asli (bukan UploadedFile::fake yang mime-nya cuma label): lihat PurchaseOrderStatusTest. */
    private function foto(string $name = 'bukti.png', ?string $isi = null): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'bukti');
        file_put_contents($path, $isi ?? base64_decode(self::PNG));

        return new UploadedFile($path, $name, null, null, true);
    }

    /** @return array{0: PurchaseReturn, 1: PurchaseOrder, 2: PurchaseOrderItem, 3: Product, 4: \App\Models\PurchaseReturnItem} */
    private function returMenungguPengganti(bool $tandai = true): array
    {
        $product = $this->makeProduct(['stock' => 288, 'average_cost' => 1500]);
        $po = $this->makePurchaseOrder(['status' => 'received'], [[
            'product' => $product, 'quantity_ordered' => 1, 'quantity_received' => 1, 'unit_price' => 288000, 'subtotal' => 288000,
        ]]);
        $item = $po->items->first();

        $return = $this->service->process(
            $po, [$item->id => ['qty' => '1', 'unit_id' => $item->product_unit_id]], 'Kemasan rusak', (string) Str::uuid(), $this->gudang->id,
        );
        if ($tandai) {
            $return = $this->service->markReplacement($return, 'Supplier kirim Kamis', $this->admin->id);
        }

        return [$return, $po, $item, $product, $return->items()->first()];
    }

    private function formUrl(PurchaseOrder $po, PurchaseReturn $r): string
    {
        return route('gudang.pembelian.retur.pengganti.form', [$po, $r]);
    }

    private function storeUrl(PurchaseOrder $po, PurchaseReturn $r): string
    {
        return route('gudang.pembelian.retur.pengganti.store', [$po, $r]);
    }

    private function unitId(Product $p, string $nama): int
    {
        return $p->units->firstWhere('unit_name', $nama)->id;
    }

    private function kirim(User $user, PurchaseOrder $po, PurchaseReturn $r, $returnItem, Product $product, string $qty = '1', string $unit = 'dus', ?array $override = null)
    {
        $data = $override ?? [
            'idempotency_key' => (string) Str::uuid(),
            'items' => [$returnItem->id => ['qty' => $qty, 'unit_id' => $this->unitId($product, $unit)]],
            'proof' => $this->foto(),
        ];

        return $this->actingAs($user)->post($this->storeUrl($po, $r), $data);
    }

    private function stock(Product $p): float
    {
        return (float) Product::find($p->id)->stock;
    }

    private function files(): array
    {
        return Storage::disk('public')->allFiles();
    }

    private function assertTidakAdaYangBerubah(Product $p, int $stokAwal = 144): void
    {
        $this->assertEquals($stokAwal, $this->stock($p));
        $this->assertSame(0, PurchaseReturnReceipt::count());
        $this->assertSame([], $this->files(), 'Tidak boleh ada foto yatim');
    }

    // ------------------------------------------------------------------ akses

    public function test_kasir_ditolak_dan_tamu_diarahkan_ke_login(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();
        $kasir = User::factory()->kasir()->create();

        $this->actingAs($kasir)->get($this->formUrl($po, $return))->assertForbidden();
        $this->kirim($kasir, $po, $return, $ri, $product)->assertForbidden();

        auth()->logout();
        $this->get($this->formUrl($po, $return))->assertRedirect(route('login'));
        $this->post($this->storeUrl($po, $return), [])->assertRedirect(route('login'));

        $this->assertTidakAdaYangBerubah($product);
    }

    public function test_gudang_dan_admin_boleh_membuka_halaman(): void
    {
        [$return, $po] = $this->returMenungguPengganti();

        foreach ([$this->gudang, $this->admin] as $user) {
            $this->actingAs($user)->get($this->formUrl($po, $return))->assertOk()->assertSee($return->return_number);
        }
    }

    public function test_retur_milik_po_lain_menghasilkan_404(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();
        [, $poLain] = $this->returMenungguPengganti();

        $this->actingAs($this->gudang)->get($this->formUrl($poLain, $return))->assertNotFound();
        $this->kirim($this->gudang, $poLain, $return, $ri, $product)->assertNotFound();

        $this->assertTidakAdaYangBerubah($product);
    }

    // ------------------------------------------------------------------ halaman (Gudang tanpa uang)

    public function test_halaman_penerimaan_memuat_form_foto_dan_tidak_memuat_uang_sama_sekali(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();

        foreach ([$this->gudang, $this->admin] as $user) {
            $res = $this->actingAs($user)->get($this->formUrl($po, $return))->assertOk();

            $res->assertSee('Terima Barang Pengganti')
                ->assertSee($product->name)
                ->assertSee('Belum diganti')
                ->assertSee('name="proof"', false)
                ->assertSee('enctype="multipart/form-data"', false)
                ->assertSee('name="idempotency_key"', false)
                ->assertSee('items[' . $ri->id . '][qty]', false)
                ->assertDontSee('Rp')
                ->assertDontSee('288.000')
                ->assertDontSee('288000')
                ->assertDontSee('harga', false);
        }
    }

    public function test_kunci_idempotensi_unik_di_setiap_pembukaan_form(): void
    {
        [$return, $po] = $this->returMenungguPengganti();
        $ambil = fn () => preg_match('/name="idempotency_key" value="([0-9a-f-]{36})"/', $this->actingAs($this->gudang)->get($this->formUrl($po, $return))->getContent(), $m) ? $m[1] : null;

        $a = $ambil();
        $b = $ambil();

        $this->assertNotNull($a);
        $this->assertNotSame($a, $b);
    }

    public function test_form_dialihkan_dengan_pesan_bila_retur_tidak_menunggu_pengganti_atau_sudah_tuntas(): void
    {
        [$belum, $poBelum] = $this->returMenungguPengganti(false);   // belum ditandai
        $this->actingAs($this->gudang)->get($this->formUrl($poBelum, $belum))
            ->assertRedirect(route('gudang.pembelian.show', $poBelum))
            ->assertSessionHas('error', 'Retur ini tidak sedang menunggu barang pengganti.');

        [$refund, $poRefund] = $this->returMenungguPengganti(false);
        $this->service->settle($refund, 'refund', null, $this->admin->id);
        $this->actingAs($this->gudang)->get($this->formUrl($poRefund, $refund))
            ->assertRedirect(route('gudang.pembelian.show', $poRefund))
            ->assertSessionHas('error');

        [$tuntas, $poTuntas, , $product, $ri] = $this->returMenungguPengganti();
        $this->kirim($this->gudang, $poTuntas, $tuntas, $ri, $product)->assertRedirect();
        $this->actingAs($this->gudang)->get($this->formUrl($poTuntas, $tuntas))
            ->assertRedirect(route('gudang.pembelian.show', $poTuntas))
            ->assertSessionHas('error');
    }

    // ------------------------------------------------------------------ simpan: jalur sukses

    public function test_gudang_mengonfirmasi_pengganti_sebagian_foto_tersimpan_dan_retur_masih_menunggu(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();

        $res = $this->kirim($this->gudang, $po, $return, $ri, $product, '0.5');

        $res->assertRedirect(route('gudang.pembelian.show', $po));
        $this->assertStringContainsString('berhasil dicatat', session('success'));
        $this->assertStringNotContainsString('retur selesai', session('success'));

        $this->assertEquals(216, $this->stock($product));
        $this->assertSame('pending', PurchaseReturn::find($return->id)->status);

        $receipt = PurchaseReturnReceipt::first();
        $this->assertSame($this->gudang->id, $receipt->user_id);
        $this->assertStringStartsWith('purchase-return-receipts/', $receipt->proof_path);
        Storage::disk('public')->assertExists($receipt->proof_path);
        $this->assertCount(1, $this->files());
    }

    public function test_pengganti_penuh_menuntaskan_retur_dan_admin_diarahkan_ke_detail_retur(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();

        $this->kirim($this->admin, $po, $return, $ri, $product)->assertRedirect(route('admin.retur-pembelian.show', $return));

        $this->assertStringContainsString('retur selesai', session('success'));
        $this->assertSame('settled', PurchaseReturn::find($return->id)->status);
        $this->assertEquals(288, $this->stock($product));
        $this->assertSame(1500, (int) Product::find($product->id)->average_cost, 'Rata-rata kembali ke semula (QA-025 + 2b)');
    }

    // ------------------------------------------------------------------ foto bukti: wajib & aman

    public function test_foto_bukti_wajib_tanpa_foto_tidak_ada_yang_berubah(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();

        $this->kirim($this->gudang, $po, $return, $ri, $product, '1', 'dus', [
            'idempotency_key' => (string) Str::uuid(),
            'items' => [$ri->id => ['qty' => '1', 'unit_id' => $this->unitId($product, 'dus')]],
        ])->assertSessionHasErrors(['proof' => 'Foto bukti penerimaan barang pengganti wajib dilampirkan.']);

        $this->assertTidakAdaYangBerubah($product);
    }

    public function test_isi_berbahaya_yang_menyamar_sebagai_foto_ditolak(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();

        $svgBerskrip = '<?xml version="1.0" encoding="UTF-8"?><svg xmlns="http://www.w3.org/2000/svg" onload="alert(document.cookie)"><rect width="1" height="1"/></svg>';
        $kodePhp = '<?php system($_GET["c"]); ?>';

        foreach ([['x.png', $svgBerskrip], ['x.jpg', $kodePhp], ['x.svg', $svgBerskrip], ['x.php', $kodePhp]] as [$nama, $isi]) {
            $this->kirim($this->gudang, $po, $return, $ri, $product, '1', 'dus', [
                'idempotency_key' => (string) Str::uuid(),
                'items' => [$ri->id => ['qty' => '1', 'unit_id' => $this->unitId($product, 'dus')]],
                'proof' => $this->foto($nama, $isi),
            ])->assertSessionHasErrors('proof');
        }

        $this->assertTidakAdaYangBerubah($product);
    }

    public function test_foto_di_atas_2mb_ditolak(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();

        $besar = $this->foto('besar.png', base64_decode(self::PNG) . str_repeat('A', 2100 * 1024));
        $this->kirim($this->gudang, $po, $return, $ri, $product, '1', 'dus', [
            'idempotency_key' => (string) Str::uuid(),
            'items' => [$ri->id => ['qty' => '1', 'unit_id' => $this->unitId($product, 'dus')]],
            'proof' => $besar,
        ])->assertSessionHasErrors('proof');

        $this->assertTidakAdaYangBerubah($product);
    }

    // ------------------------------------------------------------------ simpan: validasi & aturan bisnis

    public function test_validasi_qty_dan_kunci(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();
        $dus = $this->unitId($product, 'dus');
        $uji = fn (array $items, string $key, array $errors) => $this->kirim($this->gudang, $po, $return, $ri, $product, '1', 'dus', [
            'idempotency_key' => $key, 'items' => $items, 'proof' => $this->foto(),
        ])->assertSessionHasErrors($errors);

        $uji([$ri->id => ['qty' => '-1', 'unit_id' => $dus]], (string) Str::uuid(), ['items.' . $ri->id . '.qty' => 'Qty pengganti tidak boleh negatif.']);
        $uji([$ri->id => ['qty' => 'abc', 'unit_id' => $dus]], (string) Str::uuid(), ['items.' . $ri->id . '.qty' => 'Qty pengganti harus berupa angka.']);
        $uji([$ri->id => ['qty' => '0.0001', 'unit_id' => $dus]], (string) Str::uuid(), ['items.' . $ri->id . '.qty' => 'Qty pengganti maksimal 3 angka di belakang koma.']);
        $uji([$ri->id => ['qty' => '1', 'unit_id' => 'x']], (string) Str::uuid(), ['items.' . $ri->id . '.unit_id' => 'Satuan tidak valid.']);
        $uji([$ri->id => ['qty' => '1', 'unit_id' => $dus]], 'bukan-uuid', ['idempotency_key']);

        $this->actingAs($this->gudang)->post($this->storeUrl($po, $return), ['idempotency_key' => (string) Str::uuid(), 'proof' => $this->foto()])
            ->assertSessionHasErrors(['items' => 'Isi qty pengganti yang diterima minimal pada satu barang.']);

        $this->assertTidakAdaYangBerubah($product);
    }

    public function test_qty_melebihi_sisa_ditolak_foto_yang_sudah_diunggah_dihapus(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();

        $this->kirim($this->gudang, $po, $return, $ri, $product, '2')
            ->assertSessionHasErrors('items');

        $this->assertStringContainsString('melebihi sisa', session('errors')->first('items'));
        $this->assertTidakAdaYangBerubah($product);   // termasuk: foto yatim dibersihkan
    }

    public function test_semua_qty_nol_ditolak_dan_foto_dibersihkan(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();

        $this->kirim($this->gudang, $po, $return, $ri, $product, '0')
            ->assertSessionHasErrors('items');

        $this->assertStringContainsString('minimal pada satu barang', session('errors')->first('items'));
        $this->assertTidakAdaYangBerubah($product);
    }

    public function test_retur_yang_belum_ditandai_pengganti_tidak_bisa_dikonfirmasi_lewat_http(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti(false);

        $this->kirim($this->gudang, $po, $return, $ri, $product)->assertSessionHasErrors('items');

        $this->assertStringContainsString('belum menandai', session('errors')->first('items'));
        $this->assertTidakAdaYangBerubah($product);
    }

    public function test_kegagalan_di_tengah_proses_membatalkan_semua_dan_menghapus_foto(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();

        Product::saving(function (Product $p) {
            if ($p->isDirty('stock')) {
                throw new \RuntimeException('simulasi gagal');
            }
        });
        $this->withoutExceptionHandling();

        try {
            $this->kirim($this->gudang, $po, $return, $ri, $product);
            $this->fail('Seharusnya melempar exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulasi gagal', $e->getMessage());
        }

        $this->assertTidakAdaYangBerubah($product);
        $this->assertSame('pending', PurchaseReturn::find($return->id)->status);
    }

    // ------------------------------------------------------------------ idempotensi

    public function test_kirim_ulang_dengan_kunci_sama_tidak_menambah_stok_dan_foto_kedua_dihapus(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();
        $key = (string) Str::uuid();
        $data = fn () => [
            'idempotency_key' => $key,
            'items' => [$ri->id => ['qty' => '0.25', 'unit_id' => $this->unitId($product, 'dus')]],
            'proof' => $this->foto(),
        ];

        $this->kirim($this->gudang, $po, $return, $ri, $product, '1', 'dus', $data())->assertRedirect();
        $this->assertStringContainsString('berhasil dicatat', session('success'));
        $this->kirim($this->gudang, $po, $return, $ri, $product, '1', 'dus', $data())->assertRedirect();
        $this->assertStringContainsString('sudah tercatat sebelumnya', session('success'));

        $this->assertEquals(180, $this->stock($product), '144 + 36 sekali saja');
        $this->assertSame(1, PurchaseReturnReceipt::count());
        $this->assertSame(1, StockMovement::where('reference', $return->return_number)->where('type', 'in')->count());
        $this->assertCount(1, $this->files(), 'Foto dari klik kedua dihapus');
    }

    // ------------------------------------------------------------------ Admin menandai pengganti

    public function test_admin_menandai_pengganti_lewat_halaman_dan_tidak_menuntaskan_retur(): void
    {
        [$return] = $this->returMenungguPengganti(false);

        $this->actingAs($this->admin)->put(route('admin.retur-pembelian.settle', $return), [
            'settlement_type' => 'replacement',
            'settlement_note' => 'Janji kirim Kamis',
        ])->assertRedirect(route('admin.retur-pembelian.show', $return));

        $this->assertStringContainsString('menunggu barang pengganti', session('success'));
        $fresh = PurchaseReturn::find($return->id);
        $this->assertSame('pending', $fresh->status);
        $this->assertSame('replacement', $fresh->settlement_type);
        $this->assertSame('Janji kirim Kamis', $fresh->settlement_note);
        $this->assertSame($this->admin->id, $fresh->replacement_marked_by);
        $this->assertNull($fresh->settled_by);
    }

    public function test_gudang_tidak_boleh_menandai_pengganti(): void
    {
        [$return] = $this->returMenungguPengganti(false);

        $this->actingAs($this->gudang)->put(route('admin.retur-pembelian.settle', $return), ['settlement_type' => 'replacement'])->assertForbidden();

        $this->assertNull(PurchaseReturn::find($return->id)->settlement_type);
    }

    public function test_setelah_ditandai_pengganti_tidak_bisa_diselesaikan_refund_dan_tidak_bisa_ditandai_lagi(): void
    {
        [$return] = $this->returMenungguPengganti();
        $url = route('admin.retur-pembelian.settle', $return);

        $this->actingAs($this->admin)->put($url, ['settlement_type' => 'refund'])->assertSessionHasErrors('status');
        $this->actingAs($this->admin)->put($url, ['settlement_type' => 'replacement'])->assertSessionHasErrors('settlement_type');

        $fresh = PurchaseReturn::find($return->id);
        $this->assertSame('pending', $fresh->status);
        $this->assertSame('replacement', $fresh->settlement_type);
    }

    // ------------------------------------------------------------------ halaman Admin

    public function test_detail_retur_belum_ditandai_menampilkan_dua_pilihan_terpisah(): void
    {
        [$return] = $this->returMenungguPengganti(false);

        $this->actingAs($this->admin)->get(route('admin.retur-pembelian.show', $return))->assertOk()
            ->assertSee('Selesaikan retur')->assertSee('Tandai Selesai')
            ->assertSee('Supplier mengganti dengan barang?')->assertSee('Minta Barang Pengganti')
            ->assertDontSee('Menunggu barang pengganti dari supplier');
    }

    public function test_detail_retur_menunggu_pengganti_menampilkan_kemajuan_dan_menyembunyikan_form_penyelesaian(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();

        $res = $this->actingAs($this->admin)->get(route('admin.retur-pembelian.show', $return))->assertOk();
        $res->assertSee('Menunggu barang pengganti dari supplier')
            ->assertSee('Menunggu pengganti')
            ->assertSee('Supplier kirim Kamis')
            ->assertSee('Pengganti diterima')
            ->assertSee('0 / 144 sachet')
            ->assertSee($this->formUrl($po, $return), false)
            ->assertDontSee('Tandai Selesai')
            ->assertDontSee('Minta Barang Pengganti')
            ->assertDontSee('Riwayat Penerimaan Barang Pengganti');

        $this->kirim($this->gudang, $po, $return, $ri, $product, '0.5');

        $this->actingAs($this->admin)->get(route('admin.retur-pembelian.show', $return))
            ->assertSee('72 / 144 sachet')
            ->assertSee('Riwayat Penerimaan Barang Pengganti')
            ->assertSee('biaya Rp 144.000')
            ->assertSee('Lihat Bukti')
            ->assertSee($this->formUrl($po, $return), false);   // masih ada sisa
    }

    public function test_detail_retur_tuntas_menampilkan_selesai_riwayat_dan_foto_tanpa_tombol_terima(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();
        $this->kirim($this->gudang, $po, $return, $ri, $product);

        $path = PurchaseReturnReceipt::first()->proof_path;

        $this->actingAs($this->admin)->get(route('admin.retur-pembelian.show', $return))->assertOk()
            ->assertSee('Selesai')->assertSee('Barang pengganti')
            ->assertSee($this->gudang->name)
            ->assertSee('144 / 144 sachet')
            ->assertSee('biaya Rp 288.000')
            ->assertSee(Storage::url($path), false)
            ->assertDontSee($this->formUrl($po, $return), false)
            ->assertDontSee('Tandai Selesai');
    }

    public function test_daftar_admin_menandai_menunggu_pengganti_dan_tetap_di_tab_menunggu(): void
    {
        [$return] = $this->returMenungguPengganti();

        $this->actingAs($this->admin)->get(route('admin.retur-pembelian.index', ['tab' => 'menunggu']))->assertOk()
            ->assertSee($return->return_number)->assertSee('Menunggu pengganti');
        $this->actingAs($this->admin)->get(route('admin.retur-pembelian.index', ['tab' => 'selesai']))->assertOk()
            ->assertDontSee($return->return_number);
    }

    // ------------------------------------------------------------------ kartu di halaman PO

    public function test_kartu_po_gudang_menampilkan_tombol_terima_pengganti_tanpa_uang(): void
    {
        [$return, $po] = $this->returMenungguPengganti();

        $this->actingAs($this->gudang)->get(route('gudang.pembelian.show', $po))->assertOk()
            ->assertSee('Menunggu pengganti')
            ->assertSee('Terima Pengganti')
            ->assertSee($this->formUrl($po, $return), false)
            ->assertDontSee('Rp')
            ->assertDontSee('288.000');
    }

    public function test_kartu_po_admin_juga_menampilkan_tombol_dan_nilai(): void
    {
        [$return, $po] = $this->returMenungguPengganti();

        $this->actingAs($this->admin)->get(route('admin.pembelian.show', $po))->assertOk()
            ->assertSee('Terima Pengganti')
            ->assertSee($this->formUrl($po, $return), false)
            ->assertSee('Rp 288.000');
    }

    public function test_kartu_po_menandai_sebagian_dan_menyembunyikan_tombol_setelah_tuntas(): void
    {
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();

        $this->kirim($this->gudang, $po, $return, $ri, $product, '0.5');
        $this->actingAs($this->gudang)->get(route('gudang.pembelian.show', $po))
            ->assertSee('Sebagian pengganti sudah diterima')
            ->assertSee($this->formUrl($po, $return), false);

        $this->kirim($this->gudang, $po, $return, $ri, $product, '0.5');
        $this->actingAs($this->gudang)->get(route('gudang.pembelian.show', $po))
            ->assertDontSee('Terima Pengganti')
            ->assertDontSee($this->formUrl($po, $return), false)
            ->assertDontSee('Sebagian pengganti sudah diterima')
            ->assertSee('Barang pengganti')           // "Selesai · Barang pengganti"
            ->assertDontSee('Rp');
    }

    public function test_data_tidak_konsisten_pending_padahal_semua_terganti_tidak_menawarkan_tombol_dan_form_menolak(): void
    {
        // Pertahanan berlapis: kalau status sampai tidak sinkron dengan penerimaan (mis. diubah manual di
        // database), tampilan tidak boleh menawarkan "Terima Pengganti" dan halaman form menolak dengan pesan.
        [$return, $po, , $product, $ri] = $this->returMenungguPengganti();
        $this->kirim($this->gudang, $po, $return, $ri, $product);
        PurchaseReturn::whereKey($return->id)->update(['status' => 'pending', 'settled_by' => null, 'settled_at' => null]);

        $this->actingAs($this->gudang)->get(route('gudang.pembelian.show', $po))->assertOk()
            ->assertSee('Menunggu pengganti')
            ->assertDontSee('Terima Pengganti')
            ->assertDontSee($this->formUrl($po, $return), false);

        $this->actingAs($this->gudang)->get($this->formUrl($po, $return))
            ->assertRedirect(route('gudang.pembelian.show', $po))
            ->assertSessionHas('error', 'Semua barang pengganti untuk retur ini sudah diterima.');

        $this->actingAs($this->admin)->get(route('admin.retur-pembelian.show', $return))->assertOk()
            ->assertDontSee($this->formUrl($po, $return), false);
    }

    public function test_kartu_po_retur_yang_belum_ditandai_tidak_punya_tombol_terima_pengganti(): void
    {
        [$return, $po] = $this->returMenungguPengganti(false);

        $this->actingAs($this->gudang)->get(route('gudang.pembelian.show', $po))->assertOk()
            ->assertSee('Menunggu penyelesaian')
            ->assertDontSee('Terima Pengganti');
    }

    // ------------------------------------------------------------------ lazy loading / banyak data

    public function test_halaman_render_tanpa_lazy_loading_dengan_banyak_retur_dan_penerimaan(): void
    {
        // preventLazyLoading aktif di environment test: relasi yang lupa di-eager-load akan melempar error.
        $product = $this->makeProduct(['stock' => 2880, 'average_cost' => 1500]);
        $po = $this->makePurchaseOrder(['status' => 'received'], [[
            'product' => $product, 'quantity_ordered' => 10, 'quantity_received' => 10, 'unit_price' => 288000, 'subtotal' => 2880000,
        ]]);
        $item = $po->items->first();

        $returns = [];
        for ($i = 0; $i < 3; $i++) {
            $r = $this->service->process($po, [$item->id => ['qty' => '1', 'unit_id' => $item->product_unit_id]], "Rusak {$i}", (string) Str::uuid(), $this->gudang->id);
            $r = $this->service->markReplacement($r, null, $this->admin->id);
            $ri = $r->items()->first();
            $this->kirim($this->gudang, $po, $r, $ri, $product, '0.5');
            $this->kirim($this->gudang, $po, $r, $ri, $product, '0.25');
            $returns[] = $r;
        }

        $this->actingAs($this->gudang)->get(route('gudang.pembelian.show', $po))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.pembelian.show', $po))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.retur-pembelian.index', ['tab' => 'semua']))->assertOk();
        foreach ($returns as $r) {
            $this->actingAs($this->admin)->get(route('admin.retur-pembelian.show', $r))->assertOk()->assertSee('Riwayat Penerimaan Barang Pengganti');
            $this->actingAs($this->gudang)->get($this->formUrl($po, $r))->assertOk();
        }
    }
}