<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsRetailData;
use Tests\TestCase;

/**
 * QA-004 (bagian Dashboard, §7.1 spesifikasi) — korektivitas ANGKA yang
 * tampil di Admin/DashboardController: KPI hari ini, grafik penjualan,
 * dan produk terlaris (bentuk Dashboard sesuai wireframe: hari ini + hal yang perlu tindakan).
 *
 * Dashboard adalah tempat pemilik toko "sekali lihat langsung paham", dan
 * kesalahan agregasi di sini TIDAK memunculkan error — hanya angka keliru di
 * layar. Karena itu semua angka ekspektasi dihitung TANGAN, dan semua batas
 * hari (00:00:00 / 23:59:59) diuji eksplisit.
 *
 * Semua waktu dibangun RELATIF terhadap timezone aplikasi (Carbon::parse tanpa
 * zona), bukan UTC-hardcoded, supaya test tetap benar kalau timezone aplikasi
 * diganti nanti (lihat temuan timezone QA-004).
 *
 * Kalender uji: "hari ini" = 14 Okt 2026 12:00. Jendela 7 hari = 08–14 Okt,
 * grafik 7 hari tidak lagi punya padanan 30 hari.
 */
class DashboardKorektivitasTest extends TestCase
{
    use BuildsRetailData;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-10-14 12:00:00'));

        $this->hindariIdUserPertama();
        $this->admin = User::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // === Helper ===

    private function dash(array $query = [])
    {
        return $this->actingAs($this->admin)->get(route('admin.dashboard', $query));
    }

    /** Transaksi pada waktu tertentu; total_amount dibuat sama dengan grand_total (tanpa diskon). */
    private function trx(int $grandTotal, string $at, array $attr = [], array $items = [])
    {
        return $this->makeTransaction(array_merge([
            'grand_total' => $grandTotal,
            'total_amount' => $grandTotal,
            'created_at' => Carbon::parse($at),
        ], $attr), $items);
    }

    /** Baris detail penjualan: produk nyata (FK), nama snapshot, omzet bersih, qty. */
    private function baris(string $nama, int $subtotal, float $qty = 1, ?int $productId = null): array
    {
        return [
            'product_id' => $productId ?? $this->makeProduct()->id,
            'product_name' => $nama,
            'subtotal' => $subtotal,
            'quantity' => $qty,
        ];
    }

    private function kpi(array $query = []): array
    {
        return $this->dash($query)->assertOk()->viewData('kpi');
    }

    /** @return array<string, int> label => nilai */
    private function seri(string $key, array $query = []): array
    {
        $g = $this->dash($query)->assertOk()->viewData($key);

        return array_combine($g['labels'], $g['values']);
    }

    private function terlaris(array $query = []): array
    {
        return $this->dash($query)->assertOk()->viewData('produkTerlaris')
            ->map(fn ($r) => [$r->product_name, (int) $r->total_omzet])->all();
    }

    // =====================================================================
    // KPI hari ini
    // =====================================================================

    public function test_kpi_omzet_dan_jumlah_transaksi_hari_ini_dihitung_benar(): void
    {
        $this->trx(10000, '2026-10-14 08:00:00');
        $this->trx(20000, '2026-10-14 12:00:00');
        $this->trx(25000, '2026-10-14 18:30:00');

        $kpi = $this->kpi();

        $this->assertSame(55000, $kpi['omzet']);
        $this->assertSame(3, $kpi['jumlah_transaksi']);
    }

    public function test_kpi_tanpa_transaksi_semua_nol_tanpa_pembagian_nol(): void
    {
        $kpi = $this->kpi();

        $this->assertSame(0, $kpi['omzet']);
        $this->assertSame(0, $kpi['jumlah_transaksi']);
        $this->assertSame(0, $kpi['untung_kotor']);
    }

    public function test_omzet_memakai_grand_total_setelah_diskon_bukan_total_sebelum_diskon(): void
    {
        $this->trx(90000, '2026-10-14 10:00:00', ['total_amount' => 100000, 'discount_amount' => 10000]);

        $this->assertSame(90000, $this->kpi()['omzet']);
    }

    public function test_kpi_hanya_menghitung_transaksi_completed(): void
    {
        $this->trx(10000, '2026-10-14 10:00:00');
        $this->trx(99000, '2026-10-14 10:05:00', ['status' => 'refunded']);
        $this->trx(77000, '2026-10-14 10:10:00', ['status' => 'cancelled']);

        $kpi = $this->kpi();

        $this->assertSame(10000, $kpi['omzet']);
        $this->assertSame(1, $kpi['jumlah_transaksi']);
    }

    public function test_batas_hari_kpi_00_00_00_masuk_dan_23_59_59_hari_sebelumnya_dan_besok_tidak(): void
    {
        $this->trx(1000, '2026-10-13 23:59:59');   // kemarin   -> tidak
        $this->trx(2000, '2026-10-14 00:00:00');   // awal hari -> masuk
        $this->trx(4000, '2026-10-14 23:59:59');   // akhir hari-> masuk
        $this->trx(8000, '2026-10-15 00:00:00');   // besok     -> tidak

        $kpi = $this->kpi();

        $this->assertSame(6000, $kpi['omzet']);
        $this->assertSame(2, $kpi['jumlah_transaksi']);
    }

    public function test_kpi_hanya_hari_ini_walau_ada_transaksi_di_hari_hari_sebelumnya(): void
    {
        $this->trx(5000, '2026-10-14 10:00:00');
        $this->trx(7000, '2026-10-12 10:00:00'); // 2 hari lalu: ikut grafik 7 hari, bukan KPI

        $kpi = $this->kpi();

        $this->assertSame(5000, $kpi['omzet']);
        $this->assertSame(1, $kpi['jumlah_transaksi']);
    }

    public function test_grafik_penjualan_7_hari_menjumlah_per_hari_dan_mengisi_hari_kosong_dengan_nol(): void
    {
        $this->trx(1000, '2026-10-08 09:00:00');
        $this->trx(2000, '2026-10-10 09:00:00');
        $this->trx(3000, '2026-10-10 20:00:00');
        // Ada diskon: grafik harus memakai grand_total (4.000), BUKAN total_amount sebelum diskon (5.000).
        $this->trx(4000, '2026-10-14 11:00:00', ['total_amount' => 5000, 'discount_amount' => 1000]);

        $this->assertSame([
            '08 Oct' => 1000,
            '09 Oct' => 0,
            '10 Oct' => 5000,
            '11 Oct' => 0,
            '12 Oct' => 0,
            '13 Oct' => 0,
            '14 Oct' => 4000,
        ], $this->seri('grafikPenjualan'));
    }

    public function test_grafik_penjualan_batas_jendela_7_hari_inklusif_di_awal_dan_akhir(): void
    {
        $this->trx(100, '2026-10-07 23:59:59');    // 1 detik SEBELUM jendela -> tidak
        $this->trx(200, '2026-10-08 00:00:00');    // tepat awal jendela      -> masuk
        $this->trx(400, '2026-10-14 23:59:59');    // tepat akhir hari ini    -> masuk (QA-006)
        $this->trx(800, '2026-10-15 00:00:00');    // besok                   -> tidak

        $seri = $this->seri('grafikPenjualan');

        $this->assertSame(200, $seri['08 Oct']);
        $this->assertSame(400, $seri['14 Oct']);
        $this->assertSame(600, array_sum($seri));
    }

    public function test_grafik_penjualan_hanya_transaksi_completed(): void
    {
        $this->trx(1000, '2026-10-14 10:00:00');
        $this->trx(5000, '2026-10-14 10:00:00', ['status' => 'refunded']);
        $this->trx(9000, '2026-10-14 10:00:00', ['status' => 'cancelled']);

        $this->assertSame(1000, $this->seri('grafikPenjualan')['14 Oct']);
    }

    public function test_grafik_selalu_7_hari_dan_parameter_days_lama_diabaikan(): void
    {
        // Toggle 7/30 hari sudah dihapus dari Dashboard (periode lain ada di Laporan).
        foreach ([[], ['days' => 30], ['days' => 'abc'], ['days' => 0]] as $query) {
            $this->assertCount(7, $this->seri('grafikPenjualan', $query));
        }
    }

    public function test_top_5_diurutkan_berdasarkan_omzet_bukan_qty_dan_dibatasi_5(): void
    {
        $this->trx(0, '2026-10-14 10:00:00', [], [
            $this->baris('Produk G', 100000, 1),
            $this->baris('Produk F', 200000, 1),
            $this->baris('Produk E', 300000, 1),
            $this->baris('Produk D', 400000, 1),
            $this->baris('Produk C', 500000, 1),
            $this->baris('Produk B', 600000, 1),
            // Qty paling banyak tapi omzet kecil -> tidak boleh menang hanya karena qty.
            $this->baris('Permen', 10000, 500),
        ]);

        $this->assertSame([
            ['Produk B', 600000],
            ['Produk C', 500000],
            ['Produk D', 400000],
            ['Produk E', 300000],
            ['Produk F', 200000],
        ], $this->terlaris());
    }

    public function test_omzet_produk_dijumlah_lintas_transaksi_dan_memakai_subtotal_bersih_diskon_baris(): void
    {
        $produk = $this->makeProduct();

        // subtotal = harga x qty SETELAH diskon baris (kolom ini sudah bersih).
        $this->trx(0, '2026-10-14 09:00:00', [], [$this->baris('Kopi', 18000, 2, $produk->id)]);
        $this->trx(0, '2026-10-14 15:00:00', [], [$this->baris('Kopi', 27000, 3, $produk->id)]);

        $this->assertSame([['Kopi', 45000]], $this->terlaris());
    }

    public function test_produk_terlaris_hanya_transaksi_completed_dan_hanya_hari_ini(): void
    {
        $this->trx(0, '2026-10-14 09:00:00', [], [$this->baris('Aktif', 10000)]);
        $this->trx(0, '2026-10-14 09:00:00', ['status' => 'refunded'], [$this->baris('Refund', 99000)]);
        $this->trx(0, '2026-10-14 09:00:00', ['status' => 'cancelled'], [$this->baris('Batal', 88000)]);
        $this->trx(0, '2026-10-13 23:59:59', [], [$this->baris('Kemarin', 77000)]);   // 1 detik sebelum hari ini
        $this->trx(0, '2026-10-15 00:00:00', [], [$this->baris('Besok', 66000)]);

        $this->assertSame([['Aktif', 10000]], $this->terlaris());
    }

    /**
     * Regresi QA-004: Dashboard mengelompokkan per NAMA saja, sedangkan Laporan
     * per product_id + nama — dua produk BERBEDA yang kebetulan bernama sama
     * (mis. beda ukuran/kategori) tergabung jadi satu baris di Dashboard.
     */
    public function test_dua_produk_berbeda_dengan_nama_sama_tidak_digabung(): void
    {
        $this->trx(0, '2026-10-14 09:00:00', [], [
            $this->baris('Aqua', 30000, 1, $this->makeProduct()->id),
            $this->baris('Aqua', 20000, 1, $this->makeProduct()->id),
        ]);

        $this->assertSame([['Aqua', 30000], ['Aqua', 20000]], $this->terlaris());
    }

    public function test_dashboard_dan_laporan_penjualan_sepakat_tentang_omzet_hari_ini(): void
    {
        $this->trx(55000, '2026-10-14 08:00:00', ['total_amount' => 60000, 'discount_amount' => 5000]);
        $this->trx(45000, '2026-10-14 16:00:00');
        $this->trx(99999, '2026-10-14 17:00:00', ['status' => 'cancelled']);
        $this->trx(12345, '2026-10-13 23:59:59');   // kemarin

        $hariIni = '2026-10-14';
        $laporan = $this->actingAs($this->admin)
            ->get(route('admin.laporan.penjualan', ['from' => $hariIni, 'to' => $hariIni]))->assertOk();

        $kpi = $this->kpi();

        $this->assertSame(100000, $kpi['omzet']);
        $laporan->assertViewHas('total_omzet', $kpi['omzet']);
        $laporan->assertViewHas('jumlah_transaksi', $kpi['jumlah_transaksi']);
    }

    // =====================================================================
    // Render & akses
    // =====================================================================

    public function test_halaman_dashboard_render_penuh_dengan_semua_widget_terisi_dan_format_rupiah(): void
    {
        $this->makeProduct(['name' => 'Gula Habis', 'stock' => 0, 'min_stock' => 5]);
        $this->trx(55000, '2026-10-14 10:00:00', [], [$this->baris('Beras 5kg', 55000)]);

        // assertOk juga membuktikan tidak ada lazy-loading terlarang (preventLazyLoading aktif di non-produksi).
        $this->dash()->assertOk()
            ->assertSee('Rp 55.000')
            ->assertSee('Beras 5kg');
    }

    #[DataProvider('roleNonAdmin')]
    public function test_role_selain_admin_ditolak_membuka_dashboard_admin(string $role): void
    {
        $this->actingAs(User::factory()->{$role}()->create())
            ->get(route('admin.dashboard'))->assertForbidden();
    }

    public static function roleNonAdmin(): array
    {
        return ['kasir' => ['kasir'], 'gudang' => ['gudang']];
    }

    public function test_tamu_diarahkan_ke_login_saat_membuka_dashboard_admin(): void
    {
        // Setiap test Laravel dimulai sebagai tamu (setUp hanya membuat user, tidak login).
        $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
    }

    public function test_admin_boleh_membuka_dashboard_admin(): void
    {
        $this->dash()->assertOk();
    }
}