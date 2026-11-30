<?php

namespace Tests\Feature\Admin;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\User;
use App\Services\PurchaseReturnReport;
use App\Services\PurchaseReturnService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\BuildsRetailData;
use Tests\TestCase;

/**
 * QA-026 — retur ke supplier (dan barang penggantinya) tercermin di grafik "barang masuk" Dashboard
 * dan di rincian nilai PO. Semua angka dihitung tangan.
 *
 * Aturan yang dikunci:
 *  - PO tidak diubah retur: barang masuk BRUTO = penerimaan PO.
 *  - Grafik NETO per hari = penerimaan PO − retur (tanggal retur) + pengganti diterima (tanggal terima).
 *  - Pengganti BUKAN pembelian baru: retur 288.000 lalu diganti penuh = neto tetap 288.000 (bukan 0, bukan 576.000).
 *
 * Jendela default 7 hari = 8–14 Okt 2026 (hari ini 14 Okt).
 */
class PurchaseReturnReportTest extends TestCase
{
    use BuildsRetailData;
    use RefreshDatabase;

    private const SEKARANG = '2026-10-14 12:00:00';

    private User $admin;
    private User $gudang;
    private PurchaseReturnService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::SEKARANG));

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

    /** Jalankan $fn seolah-olah sekarang = $waktu, lalu kembalikan jam ke hari ini. */
    private function pada(string $waktu, callable $fn)
    {
        Carbon::setTestNow(Carbon::parse($waktu));
        try {
            return $fn();
        } finally {
            Carbon::setTestNow(Carbon::parse(self::SEKARANG));
        }
    }

    /** PO: 1 dus @288.000 diterima 10 Okt (barang masuk bruto 288.000). Stok 288 sachet. */
    private function poDasar(string $diterima = '2026-10-10 09:00:00', int $stok = 288): array
    {
        $product = $this->makeProduct(['stock' => $stok, 'average_cost' => 1500]);
        $po = $this->makePurchaseOrder(['status' => 'received'], [[
            'product' => $product, 'quantity_ordered' => 1, 'quantity_received' => 1,
            'unit_price' => 288000, 'subtotal' => 288000, 'received_at' => Carbon::parse($diterima),
        ]]);

        return [$po, $po->items->first(), $product];
    }

    private function retur(PurchaseOrder $po, $item, string $qty, string $waktu): PurchaseReturn
    {
        return $this->pada($waktu, fn () => $this->service->process(
            $po, [$item->id => ['qty' => $qty, 'unit_id' => $item->product_unit_id]], 'Rusak', (string) Str::uuid(), $this->gudang->id,
        ));
    }

    private function pengganti(PurchaseReturn $return, Product $product, string $qty, string $waktu): void
    {
        $return = PurchaseReturn::find($return->id);
        if ($return->settlement_type === null) {
            $this->service->markReplacement($return, null, $this->admin->id);
        }
        $ri = $return->items()->first();

        $this->pada($waktu, fn () => $this->service->receiveReplacement(
            $return,
            [$ri->id => ['qty' => $qty, 'unit_id' => $product->units->firstWhere('unit_name', 'dus')->id]],
            (string) Str::uuid(), $this->gudang->id, 'purchase-return-receipts/uji.png',
        ));
    }

    private function dash(array $query = [])
    {
        return $this->actingAs($this->admin)->get(route('admin.dashboard', $query));
    }

    private function seri(array $query = []): array
    {
        $g = $this->dash($query)->assertOk()->viewData('grafikBarangMasuk');

        return array_combine($g['labels'], $g['values']);
    }

    // ------------------------------------------------------------------ grafik neto

    public function test_tanpa_retur_grafik_sama_dengan_bruto_dan_tanpa_keterangan(): void
    {
        $this->poDasar();

        $seri = $this->seri();

        $this->assertSame(288000, $seri['10 Oct']);
        $this->assertSame(288000, array_sum($seri));
        $this->dash()->assertSee('Nilai Pembelian Neto')->assertDontSee('Neto: sudah dikurangi retur');
    }

    public function test_retur_mengurangi_grafik_pada_tanggal_retur_bukan_tanggal_penerimaan_po(): void
    {
        [$po, $item] = $this->poDasar();
        $this->retur($po, $item, '1', '2026-10-12 10:00:00');

        $seri = $this->seri();

        $this->assertSame(288000, $seri['10 Oct'], 'Penerimaan PO tetap di tanggalnya (bruto tidak diubah)');
        $this->assertSame(-288000, $seri['12 Oct'], 'Retur mengurangi di tanggal retur; boleh negatif');
        $this->assertSame(0, array_sum($seri));
    }

    public function test_retur_lalu_diganti_penuh_neto_tetap_bukan_nol_dan_bukan_dua_kali_lipat(): void
    {
        [$po, $item, $product] = $this->poDasar();
        $return = $this->retur($po, $item, '1', '2026-10-12 10:00:00');
        $this->pengganti($return, $product, '1', '2026-10-13 10:00:00');

        $seri = $this->seri();

        $this->assertSame(288000, $seri['10 Oct']);
        $this->assertSame(-288000, $seri['12 Oct']);
        $this->assertSame(288000, $seri['13 Oct'], 'Pengganti mengimbangi retur di hari diterimanya');
        $this->assertSame(288000, array_sum($seri), 'Dibeli 288.000, diretur lalu diganti: neto 288.000');
    }

    public function test_pengganti_sebagian_hanya_mengimbangi_sebagian(): void
    {
        [$po, $item, $product] = $this->poDasar();
        $return = $this->retur($po, $item, '1', '2026-10-12 10:00:00');
        $this->pengganti($return, $product, '0.5', '2026-10-13 10:00:00');   // nilai 144.000

        $seri = $this->seri();

        $this->assertSame(144000, $seri['13 Oct']);
        $this->assertSame(144000, array_sum($seri), '288.000 − 288.000 + 144.000');
    }

    public function test_retur_dan_pengganti_di_hari_yang_sama_saling_mengimbangi(): void
    {
        [$po, $item, $product] = $this->poDasar();
        $return = $this->retur($po, $item, '1', '2026-10-12 08:00:00');
        $this->pengganti($return, $product, '1', '2026-10-12 17:00:00');

        $seri = $this->seri();

        $this->assertSame(0, $seri['12 Oct']);
        $this->assertSame(288000, array_sum($seri));
    }

    public function test_semua_jenis_penyelesaian_retur_mengurangi_barang_masuk(): void
    {
        foreach (['refund', 'credit', null] as $jenis) {
            [$po, $item] = $this->poDasar('2026-10-09 09:00:00');
            $return = $this->retur($po, $item, '0.5', '2026-10-11 10:00:00');   // 144.000
            if ($jenis) {
                $this->service->settle($return, $jenis, null, $this->admin->id);
            }
        }

        // 3 PO x 288.000 di 9 Okt; 3 retur x 144.000 di 11 Okt.
        $seri = $this->seri();
        $this->assertSame(864000, $seri['09 Oct']);
        $this->assertSame(-432000, $seri['11 Oct']);
    }

    public function test_batas_jendela_retur_inklusif_awal_dan_akhir_dan_di_luar_diabaikan(): void
    {
        [$po, $item] = $this->poDasar('2026-10-09 09:00:00', 2880);
        // Jendela 7 hari = 8 Okt 00:00:00 .. 14 Okt 23:59:59.
        $this->retur($po, $item, '0.25', '2026-10-08 00:00:00');   // 72.000 awal jendela (masuk)
        $this->retur($po, $item, '0.25', '2026-10-14 23:59:59');   // 72.000 akhir jendela (masuk)
        $this->retur($po, $item, '0.25', '2026-10-07 23:59:59');   // di luar (sehari sebelum)

        $seri = $this->seri();

        $this->assertSame(-72000, $seri['08 Oct']);
        $this->assertSame(-72000, $seri['14 Oct']);
        $this->assertArrayNotHasKey('07 Oct', $seri);
        $this->assertSame(288000 - 144000, array_sum($seri));

        // Toggle 30 hari menyertakan retur 7 Okt.
        $seri30 = $this->seri(['days' => 30]);
        $this->assertSame(-72000, $seri30['07 Oct']);
    }

    public function test_keterangan_di_bawah_grafik_menyebut_retur_dan_pengganti_pada_periode(): void
    {
        [$po, $item, $product] = $this->poDasar();
        $return = $this->retur($po, $item, '1', '2026-10-12 10:00:00');
        $this->pengganti($return, $product, '0.5', '2026-10-13 10:00:00');

        $this->dash()->assertOk()
            ->assertSee('Neto: sudah dikurangi retur ke supplier Rp 288.000')
            ->assertSee('(1 retur)')
            ->assertSee('ditambah barang pengganti yang diterima Rp 144.000')
            ->assertSee('Barang pengganti bukan pembelian baru');
    }

    public function test_keterangan_tanpa_pengganti_tidak_menyebut_pengganti(): void
    {
        [$po, $item] = $this->poDasar();
        $this->retur($po, $item, '1', '2026-10-12 10:00:00');

        $this->dash()->assertOk()
            ->assertSee('Neto: sudah dikurangi retur ke supplier Rp 288.000')
            ->assertDontSee('ditambah barang pengganti yang diterima');
    }

    public function test_net_deduction_per_date_menggabungkan_retur_dan_pengganti(): void
    {
        [$po, $item, $product] = $this->poDasar('2026-10-09 09:00:00', 2880);
        // PO menerima 1 dus: dua retur 0,5 dus (total 1 dus, tepat di batas).
        $r1 = $this->retur($po, $item, '0.5', '2026-10-11 10:00:00');
        $this->retur($po, $item, '0.5', '2026-10-11 15:00:00');
        $this->pengganti($r1, $product, '0.25', '2026-10-12 10:00:00');

        $rows = PurchaseReturnReport::netDeductionPerDate(Carbon::parse('2026-10-08')->startOfDay(), Carbon::parse('2026-10-14')->endOfDay())
            ->mapWithKeys(fn ($r) => [$r->tanggal => (int) $r->total])->all();

        // 11 Okt: retur 144.000 + 144.000 = 288.000; 12 Okt: pengganti 0,25 dus = 72.000 -> pengurang −72.000.
        $this->assertSame(['2026-10-11' => 288000, '2026-10-12' => -72000], $rows);
    }

    // ------------------------------------------------------------------ rincian nilai PO

    /** PO 10 dus @100.000 = 1.000.000 dengan empat retur berjenis berbeda. */
    private function poDenganEmpatRetur(string $paymentStatus = 'unpaid'): PurchaseOrder
    {
        $product = $this->makeProduct(['stock' => 1440, 'average_cost' => 700]);
        $po = $this->makePurchaseOrder(['status' => 'received', 'payment_status' => $paymentStatus], [[
            'product' => $product, 'quantity_ordered' => 10, 'quantity_received' => 10,
            'unit_price' => 100000, 'subtotal' => 1000000, 'received_at' => Carbon::parse('2026-10-10 09:00:00'),
        ]]);
        $item = $po->items->first();

        $r1 = $this->retur($po, $item, '2', '2026-10-11 10:00:00');   // 200.000
        $this->service->settle($r1, 'credit', null, $this->admin->id);

        $r2 = $this->retur($po, $item, '1', '2026-10-11 11:00:00');   // 100.000
        $this->service->settle($r2, 'refund', null, $this->admin->id);

        $r3 = $this->retur($po, $item, '3', '2026-10-11 12:00:00');   // 300.000, diganti 100.000
        $this->pengganti($r3, $product, '1', '2026-10-12 10:00:00');

        $this->retur($po, $item, '1', '2026-10-11 13:00:00');          // 100.000 belum diputuskan

        return $po->fresh();
    }

    public function test_rincian_nilai_po_dengan_empat_jenis_retur(): void
    {
        $v = PurchaseReturnReport::forPurchaseOrder($this->poDenganEmpatRetur());

        $this->assertSame(4, $v['count']);
        $this->assertSame(1000000, $v['received']);
        $this->assertSame(700000, $v['returned']);
        $this->assertSame(200000, $v['credit']);
        $this->assertSame(100000, $v['refund']);
        $this->assertSame(300000, $v['replacement']);
        $this->assertSame(100000, $v['undecided']);
        $this->assertSame(100000, $v['replaced']);
        $this->assertSame(200000, $v['awaiting']);
        $this->assertSame(400000, $v['net'], '1.000.000 − 700.000 + 100.000');
        $this->assertSame(800000, $v['billable'], '1.000.000 − potong tagihan 200.000');
    }

    public function test_hubungan_antar_angka_rincian_selalu_berlaku(): void
    {
        $v = PurchaseReturnReport::forPurchaseOrder($this->poDenganEmpatRetur());

        $this->assertSame($v['returned'], $v['credit'] + $v['refund'] + $v['replacement'] + $v['undecided']);
        $this->assertSame($v['replacement'], $v['replaced'] + $v['awaiting']);
        $this->assertSame($v['net'], $v['received'] - $v['returned'] + $v['replaced']);
    }

    public function test_pengganti_penuh_tidak_menyisakan_menunggu(): void
    {
        [$po, $item, $product] = $this->poDasar();
        $return = $this->retur($po, $item, '1', '2026-10-12 10:00:00');
        $this->pengganti($return, $product, '1', '2026-10-13 10:00:00');

        $v = PurchaseReturnReport::forPurchaseOrder($po->fresh());

        $this->assertSame(288000, $v['replacement']);
        $this->assertSame(288000, $v['replaced']);
        $this->assertSame(0, $v['awaiting']);
        $this->assertSame(288000, $v['net'], 'Diganti penuh: nilai neto kembali penuh');
        $this->assertSame(288000, $v['billable'], 'Pengganti tidak mengubah tagihan');
    }

    public function test_nilai_diterima_memakai_qty_diterima_bukan_dipesan_dan_dibulatkan_sekali(): void
    {
        // Dipesan 10, diterima 4 x 100.000 = 400.000 (bukan total_amount 1.000.000).
        $product = $this->makeProduct();
        $po = $this->makePurchaseOrder(['status' => 'partially_received'], [
            ['product' => $product, 'quantity_ordered' => 10, 'quantity_received' => 4, 'unit_price' => 100000, 'subtotal' => 1000000],
        ]);
        $this->assertSame(400000, PurchaseReturnReport::forPurchaseOrder($po)['received']);

        // Dua baris 1,5 x 333 = 499,5 masing-masing: dijumlah 999 lalu dibulatkan SEKALI (bukan 500 + 500 = 1.000).
        $p1 = $this->makeProduct();
        $p2 = $this->makeProduct();
        $po2 = $this->makePurchaseOrder(['status' => 'received'], [
            ['product' => $p1, 'quantity_ordered' => 1.5, 'quantity_received' => 1.5, 'unit_price' => 333, 'subtotal' => 500],
            ['product' => $p2, 'quantity_ordered' => 1.5, 'quantity_received' => 1.5, 'unit_price' => 333, 'subtotal' => 500],
        ]);
        $this->assertSame(999, PurchaseReturnReport::forPurchaseOrder($po2)['received']);
    }

    public function test_hanya_retur_milik_po_itu_yang_dihitung(): void
    {
        [$po, $item] = $this->poDasar();
        [$poLain, $itemLain] = $this->poDasar();
        $this->retur($po, $item, '1', '2026-10-12 10:00:00');
        $this->retur($poLain, $itemLain, '0.5', '2026-10-12 10:00:00');

        $this->assertSame(288000, PurchaseReturnReport::forPurchaseOrder($po)['returned']);
        $this->assertSame(144000, PurchaseReturnReport::forPurchaseOrder($poLain)['returned']);
    }

    public function test_po_tanpa_retur_semua_nol_dan_net_sama_dengan_diterima(): void
    {
        [$po] = $this->poDasar();

        $v = PurchaseReturnReport::forPurchaseOrder($po);

        $this->assertSame(0, $v['count']);
        $this->assertSame(288000, $v['received']);
        $this->assertSame(288000, $v['net']);
        $this->assertSame(288000, $v['billable']);
        $this->assertSame([0, 0, 0, 0, 0], [$v['returned'], $v['credit'], $v['refund'], $v['replacement'], $v['undecided']]);
    }

    public function test_peringatan_lunas_atau_sebagian_hanya_bila_ada_potongan_tagihan(): void
    {
        $this->assertTrue(PurchaseReturnReport::forPurchaseOrder($this->poDenganEmpatRetur('paid'))['paid_with_credit']);
        $this->assertFalse(PurchaseReturnReport::forPurchaseOrder($this->poDenganEmpatRetur('paid'))['partial_with_credit']);
        $this->assertTrue(PurchaseReturnReport::forPurchaseOrder($this->poDenganEmpatRetur('partial'))['partial_with_credit']);

        $belumBayar = PurchaseReturnReport::forPurchaseOrder($this->poDenganEmpatRetur('unpaid'));
        $this->assertFalse($belumBayar['paid_with_credit']);
        $this->assertFalse($belumBayar['partial_with_credit']);

        // Lunas tetapi TANPA retur potong tagihan (hanya refund): tidak ada peringatan.
        [$po, $item] = $this->poDasar();
        $po->update(['payment_status' => 'paid']);
        $r = $this->retur($po, $item, '1', '2026-10-12 10:00:00');
        $this->service->settle($r, 'refund', null, $this->admin->id);
        $v = PurchaseReturnReport::forPurchaseOrder($po->fresh());
        $this->assertFalse($v['paid_with_credit']);
        $this->assertSame(0, $v['credit']);
    }

    // ------------------------------------------------------------------ halaman PO

    public function test_halaman_po_admin_menampilkan_rincian_nilai_setelah_retur(): void
    {
        $po = $this->poDenganEmpatRetur();

        $this->actingAs($this->admin)->get(route('admin.pembelian.show', $po))->assertOk()
            ->assertSee('Nilai PO Setelah Retur')
            ->assertSee('Nilai barang diterima')
            ->assertSee('Rp 1.000.000')
            ->assertSee('(4 retur)')
            ->assertSee('Rp 700.000')
            ->assertSee('Barang pengganti diterima')
            ->assertSee('Rp 100.000')
            ->assertSee('Nilai barang neto')
            ->assertSee('Rp 400.000')
            ->assertSee('Potong tagihan')
            ->assertSee('Rp 200.000')
            ->assertSee('Refund (uang kembali dari supplier)')
            ->assertSee('(menunggu Rp 200.000)')
            ->assertSee('Belum diputuskan')
            ->assertSee('Tagihan setelah potongan retur')
            ->assertSee('Rp 800.000')
            ->assertSee('Belum termasuk retur yang belum diputuskan (Rp 100.000)')
            ->assertSee('bukan jumlahnya')
            ->assertDontSee('sudah ditandai lunas')
            ->assertDontSee('dibayar sebagian');
    }

    public function test_halaman_po_admin_peringatan_lunas_dan_sebagian(): void
    {
        $lunas = $this->poDenganEmpatRetur('paid');
        $this->actingAs($this->admin)->get(route('admin.pembelian.show', $lunas))->assertOk()
            ->assertSee('sudah ditandai', false)->assertSee('lunas')
            ->assertSee('potongan tagihan dari retur sebesar Rp 200.000');

        $sebagian = $this->poDenganEmpatRetur('partial');
        $this->actingAs($this->admin)->get(route('admin.pembelian.show', $sebagian))->assertOk()
            ->assertSee('dibayar sebagian')
            ->assertSee('Sesuaikan sisa pembayaran dengan potongan tersebut')
            ->assertDontSee('sudah ditandai lunas');
    }

    public function test_halaman_po_tanpa_retur_tidak_menampilkan_rincian(): void
    {
        [$po] = $this->poDasar();

        $this->actingAs($this->admin)->get(route('admin.pembelian.show', $po))->assertOk()
            ->assertDontSee('Nilai PO Setelah Retur');
    }

    public function test_halaman_po_gudang_tidak_pernah_memuat_rincian_nilai_atau_uang(): void
    {
        $po = $this->poDenganEmpatRetur('paid');

        $this->actingAs($this->gudang)->get(route('gudang.pembelian.show', $po))->assertOk()
            ->assertDontSee('Nilai PO Setelah Retur')
            ->assertDontSee('Tagihan setelah potongan')
            ->assertDontSee('Rp')
            ->assertDontSee('700.000')
            ->assertDontSee('800.000');
    }

    public function test_dashboard_dan_halaman_po_render_dengan_banyak_retur_tanpa_lazy_loading(): void
    {
        $po = $this->poDenganEmpatRetur();

        $this->dash()->assertOk();
        $this->dash(['days' => 30])->assertOk();
        $this->actingAs($this->admin)->get(route('admin.pembelian.show', $po))->assertOk();
    }
}