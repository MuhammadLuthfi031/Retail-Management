<?php

namespace Tests\Feature\Admin;

use App\Models\PurchaseReturn;
use App\Models\User;
use App\Services\PurchaseReturnService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsRetailData;
use Tests\TestCase;

/**
 * Dashboard Admin bentuk baru (sesuai wireframe): tiga angka HARI INI, "Perlu perhatian", grafik
 * batang penjualan bersih 7 hari, dan 5 terlaris hari ini. Periode lain & rincian ada di Laporan.
 *
 * Kalender uji: "hari ini" = 14 Okt 2026 12:00. Angka ekspektasi dihitung tangan.
 */
class DashboardWireframeTest extends TestCase
{
    use BuildsRetailData;
    use RefreshDatabase;

    private User $admin;

    private string $dirBackup;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-10-14 12:00:00'));
        $this->hindariIdUserPertama();
        $this->admin = User::factory()->admin()->create();

        // Folder backup sementara supaya test tidak menyentuh storage sungguhan.
        $this->dirBackup = sys_get_temp_dir().'/backup-uji-'.Str::random(8);
        mkdir($this->dirBackup, 0777, true);
        config(['backup.path' => $this->dirBackup]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dirBackup.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dirBackup);
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function dash()
    {
        return $this->actingAs($this->admin)->get(route('admin.dashboard'));
    }

    /** Penjualan dengan modal (unit_cost) tercatat. */
    private function jual(int $qty, int $harga, int $modal, string $at = '2026-10-14 10:00:00', ?string $nama = null)
    {
        $p = $this->makeProduct(['stock' => 1000, 'name' => $nama ?? 'Produk '.Str::random(4)]);
        $subtotal = $qty * $harga;

        return $this->makeTransaction(
            ['grand_total' => $subtotal, 'total_amount' => $subtotal, 'created_at' => Carbon::parse($at)],
            [['product_id' => $p->id, 'product_name' => $p->name, 'unit_conversion' => 1, 'price' => $harga, 'unit_cost' => $modal, 'quantity' => $qty, 'subtotal' => $subtotal]]
        );
    }

    private function teksHalaman(string $html): string
    {
        return preg_replace('/\s+/', ' ', strip_tags($html));
    }

    // ----------------------------------------------------------------- bentuk halaman

    public function test_bagian_wireframe_tampil_dan_widget_lama_tidak_ada(): void
    {
        $res = $this->dash()->assertOk();

        foreach (['Penjualan hari ini', 'Untung kotor hari ini', 'Transaksi hari ini', 'Perlu perhatian',
            'Retur ke supplier menunggu keputusan', 'Produk habis, perlu dibeli', 'Backup terakhir',
            'Penjualan 7 hari terakhir', '5 terlaris hari ini', 'sudah dikurangi retur', 'belum dikurangi biaya operasional'] as $teks) {
            $res->assertSee($teks);
        }

        foreach (['Tren Barang Masuk', 'Riwayat Transaksi Terbaru', 'Produk Stok Menipis', 'Tren Penjualan ('] as $lama) {
            $res->assertDontSee($lama);
        }
    }

    public function test_data_grafik_hanya_penjualan_karena_barang_masuk_dihapus(): void
    {
        $this->assertSame(1, preg_match('/<script type="application\/json" id="dashboard-chart-data">(.*?)<\/script>/s', $this->dash()->getContent(), $m));

        $this->assertSame(['penjualan'], array_keys(json_decode($m[1], true)));
    }

    public function test_tautan_dashboard_menuju_halaman_yang_tepat(): void
    {
        $html = html_entity_decode($this->dash()->getContent());

        foreach ([
            route('kasir.riwayat'),
            route('admin.retur-pembelian.index'),
            route('admin.laporan.stok', ['status' => 'habis']),
            route('admin.backup.index'),
            route('admin.laporan.ringkasan'),
        ] as $url) {
            $this->assertStringContainsString('href="'.$url.'"', $html, $url);
        }
    }

    // ----------------------------------------------------------------- angka

    public function test_untung_kotor_dihitung_tangan_dan_sama_dengan_laporan_untung(): void
    {
        $this->jual(10, 5000, 3000);                              // 50.000 - 30.000
        $this->jual(4, 6000, 2500);                               // 24.000 - 10.000
        $this->jual(9, 9000, 1000, '2026-10-13 23:59:59');        // kemarin: tidak ikut

        $kpi = $this->dash()->assertOk()->viewData('kpi');

        $this->assertSame(74000, $kpi['omzet']);
        $this->assertSame(34000, $kpi['untung_kotor']);

        $laporan = $this->actingAs($this->admin)
            ->get(route('admin.laporan.laba-rugi', ['from' => '2026-10-14', 'to' => '2026-10-14']))->assertOk();
        $laporan->assertViewHas('totalOmzet', $kpi['omzet']);
        $laporan->assertViewHas('totalLaba', $kpi['untung_kotor']);
    }

    public function test_untung_kotor_negatif_tampil_merah_dan_apa_adanya(): void
    {
        $this->jual(10, 1000, 1500);   // 10.000 - 15.000 = -5.000

        $res = $this->dash()->assertOk();

        $this->assertSame(-5000, $res->viewData('kpi')['untung_kotor']);
        $this->assertMatchesRegularExpression('/text-red-600[^>]*>Rp -5\.000</', $res->getContent());
    }

    public function test_terlaris_hari_ini_menampilkan_satuan_dasar_dan_tidak_ikut_kemarin(): void
    {
        $trx = $this->jual(8, 5000, 3000, nama: 'Kopi Hari Ini');
        $this->jual(20, 9000, 1000, '2026-10-13 10:00:00', 'Kopi Kemarin');
        $unit = $trx->details->first()->product->baseUnit->unit_name;

        $res = $this->dash()->assertOk();
        $teks = $this->teksHalaman($res->getContent());

        $this->assertNotSame('', $unit);
        $this->assertStringContainsString('Kopi Hari Ini 8 '.$unit, $teks);
        $res->assertDontSee('Kopi Kemarin');
    }

    public function test_terlaris_kosong_menampilkan_pesan(): void
    {
        $this->dash()->assertOk()->assertSee('Belum ada penjualan hari ini.');
    }

    // ----------------------------------------------------------------- perlu perhatian

    public function test_produk_habis_hanya_yang_aktif_dan_sama_dengan_laporan_stok(): void
    {
        $this->makeProduct(['stock' => 0]);
        $this->makeProduct(['stock' => 0]);
        $this->makeProduct(['stock' => 0, 'is_active' => false]);   // nonaktif: tidak dihitung
        $this->makeProduct(['stock' => 2, 'min_stock' => 5]);       // hampir habis: bukan habis
        $this->makeProduct(['stock' => 50, 'min_stock' => 5]);

        $habis = $this->dash()->assertOk()->viewData('perhatian')['produk_habis'];

        $this->assertSame(2, $habis);
        $this->assertSame($habis, $this->actingAs($this->admin)->get(route('admin.laporan.stok'))->viewData('ringkasanStatus')['habis']);
    }

    public function test_retur_supplier_hanya_yang_masih_menunggu_keputusan(): void
    {
        $gudang = User::factory()->gudang()->create();
        $product = $this->makeProduct(['stock' => 600, 'average_cost' => 1500]);
        $po = $this->makePurchaseOrder(['status' => 'received'], [[
            'product' => $product, 'quantity_ordered' => 2, 'quantity_received' => 2,
            'unit_price' => 288000, 'subtotal' => 576000, 'received_at' => Carbon::parse('2026-10-10 09:00:00'),
        ]]);
        $item = $po->items->first();

        $service = app(PurchaseReturnService::class);
        $r1 = $service->process($po, [$item->id => ['qty' => '1', 'unit_id' => $item->product_unit_id]], 'Rusak', (string) Str::uuid(), $gudang->id);
        $service->process($po->fresh(), [$item->id => ['qty' => '1', 'unit_id' => $item->product_unit_id]], 'Salah', (string) Str::uuid(), $gudang->id);
        $this->assertSame(2, $this->dash()->viewData('perhatian')['retur_supplier']);

        PurchaseReturn::whereKey($r1->id)->update(['status' => 'settled']);

        $this->assertSame(1, $this->dash()->viewData('perhatian')['retur_supplier']);
    }

    public function test_tanpa_retur_dan_produk_habis_angkanya_nol(): void
    {
        $p = $this->dash()->assertOk()->viewData('perhatian');

        $this->assertSame(0, $p['retur_supplier']);
        $this->assertSame(0, $p['produk_habis']);
    }

    // ----------------------------------------------------------------- status backup

    public static function kasusBackup(): array
    {
        // [jam lalu sukses, jam lalu gagal, status, label]. Batas basi = 26 jam (config backup.stale_after_hours).
        return [
            'belum pernah' => [null, null, 'belum', 'Belum ada'],
            'baru berhasil' => [2, null, 'berhasil', 'Berhasil'],
            'sudah lama' => [30, null, 'lama', 'Sudah lama'],
            'gagal setelah sukses' => [5, 1, 'gagal', 'Gagal'],
            'gagal lama, sukses baru' => [1, 5, 'berhasil', 'Berhasil'],
            'tepat di batas 26 jam masih berhasil' => [26, null, 'berhasil', 'Berhasil'],
        ];
    }

    #[DataProvider('kasusBackup')]
    public function test_status_backup_diringkas_jadi_satu_kata(?int $jamSukses, ?int $jamGagal, string $status, string $label): void
    {
        $iso = fn (int $jam) => Carbon::now('Asia/Jakarta')->subHours($jam)->toIso8601String();
        $json = array_filter([
            'last_success_at' => $jamSukses !== null ? $iso($jamSukses) : null,
            'last_failure_at' => $jamGagal !== null ? $iso($jamGagal) : null,
        ]);
        if ($json !== []) {
            file_put_contents($this->dirBackup.'/status.json', json_encode($json));
        }

        $res = $this->dash()->assertOk();

        $this->assertSame($status, $res->viewData('perhatian')['backup']['status']);
        $res->assertSee($label);
    }

    public function test_waktu_backup_terakhir_tampil_dalam_format_indonesia(): void
    {
        file_put_contents($this->dirBackup.'/status.json', json_encode(['last_success_at' => '2026-10-14T10:05:00+07:00']));

        $this->dash()->assertOk()->assertSee('14 Okt 2026, 10:05');
    }

    public function test_tanpa_backup_tampil_belum_ada(): void
    {
        $this->assertStringContainsString('Backup terakhir: belum ada', $this->teksHalaman($this->dash()->assertOk()->getContent()));
    }
}