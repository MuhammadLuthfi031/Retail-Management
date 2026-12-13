<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsRetailData;
use Tests\TestCase;

/**
 * Desain ulang menu Laporan, Fase 1: filter bersama (periode cepat, "Pilih tanggal",
 * "Filter lanjutan") di Laporan Penjualan dan Laba/Rugi. Waktu dibekukan pada
 * 17 Des 2026 supaya tanggal tiap periode cepat bisa dicocokkan persis.
 */
class LaporanFilterTest extends TestCase
{
    use BuildsRetailData;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'Asia/Jakarta'));
        $this->admin = User::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function halaman(string $route, array $query = []): string
    {
        return $this->actingAs($this->admin)->get(route($route, $query))->assertOk()->getContent();
    }

    /** Label periode cepat yang ditandai aktif (aria-current). */
    private function labelAktif(string $html): array
    {
        preg_match_all('/<a [^>]*aria-current="true"[^>]*>\s*([^<]+?)\s*<\/a>/', $html, $m);

        return $m[1];
    }

    /** href tautan periode cepat dengan label tertentu (sudah di-decode dari &amp;). */
    private function hrefPreset(string $html, string $label): string
    {
        $this->assertSame(1, preg_match('/<a href="([^"]+)"[^>]*>\s*'.preg_quote($label, '/').'\s*<\/a>/', $html, $m), "Tautan '{$label}' tidak ditemukan");

        return html_entity_decode($m[1]);
    }

    private function kelasForm(string $html, string $id): string
    {
        $this->assertSame(1, preg_match('/<form [^>]*id="'.$id.'"[^>]*class="([^"]*)"/', $html, $m), "Form #{$id} tidak ditemukan");

        return $m[1];
    }

    public function test_tanpa_parameter_bulan_ini_yang_aktif(): void
    {
        $this->assertSame(['Bulan ini'], $this->labelAktif($this->halaman('admin.laporan.penjualan')));
        $this->assertSame(['Bulan ini'], $this->labelAktif($this->halaman('admin.laporan.laba-rugi')));
    }

    public function test_tiap_periode_cepat_menandai_dirinya_sendiri_saja(): void
    {
        $kasus = [
            'Hari ini' => ['2026-12-17', '2026-12-17'],
            '7 hari' => ['2026-12-11', '2026-12-17'],
            'Bulan ini' => ['2026-12-01', '2026-12-17'],
            'Bulan lalu' => ['2026-11-01', '2026-11-30'],
        ];

        foreach ($kasus as $label => [$from, $to]) {
            $html = $this->halaman('admin.laporan.penjualan', ['from' => $from, 'to' => $to]);
            $this->assertSame([$label], $this->labelAktif($html), "Periode {$from} s.d. {$to}");
        }
    }

    public function test_tautan_periode_cepat_berisi_tanggal_yang_benar(): void
    {
        $html = $this->halaman('admin.laporan.penjualan');

        $this->assertStringContainsString('from=2026-12-17&to=2026-12-17', $this->hrefPreset($html, 'Hari ini'));
        $this->assertStringContainsString('from=2026-12-11&to=2026-12-17', $this->hrefPreset($html, '7 hari'));
        $this->assertStringContainsString('from=2026-12-01&to=2026-12-17', $this->hrefPreset($html, 'Bulan ini'));
        $this->assertStringContainsString('from=2026-11-01&to=2026-11-30', $this->hrefPreset($html, 'Bulan lalu'));
    }

    public function test_bulan_lalu_benar_saat_bulan_ini_lebih_panjang_dari_bulan_lalu(): void
    {
        // 31 Mar: bulan lalu = Februari 2027 (28 hari), bukan meluncur ke Maret.
        Carbon::setTestNow(Carbon::parse('2027-03-31 10:00:00', 'Asia/Jakarta'));

        $this->assertStringContainsString('from=2027-02-01&to=2027-02-28', $this->hrefPreset($this->halaman('admin.laporan.penjualan'), 'Bulan lalu'));
    }

    public function test_rentang_kustom_tidak_menandai_periode_cepat_dan_membuka_panel_tanggal(): void
    {
        $html = $this->halaman('admin.laporan.penjualan', ['from' => '2026-12-03', 'to' => '2026-12-09']);

        $this->assertSame([], $this->labelAktif($html));
        $this->assertStringNotContainsString('hidden', $this->kelasForm($html, 'laporan-tanggal'));
        $this->assertStringContainsString('value="2026-12-03"', $html);
        $this->assertStringContainsString('value="2026-12-09"', $html);
    }

    public function test_panel_tanggal_tertutup_saat_memakai_periode_cepat(): void
    {
        $html = $this->halaman('admin.laporan.penjualan', ['from' => '2026-12-17', 'to' => '2026-12-17']);

        $this->assertStringContainsString('hidden', $this->kelasForm($html, 'laporan-tanggal'));
    }

    public function test_periode_cepat_membawa_kasir_dan_metode_bayar_tapi_membuang_halaman(): void
    {
        $kasir = User::factory()->kasir()->create();

        $html = $this->halaman('admin.laporan.penjualan', ['user_id' => $kasir->id, 'payment_method' => 'cash', 'page' => 3]);
        $href = $this->hrefPreset($html, '7 hari');

        $this->assertStringContainsString('user_id='.$kasir->id, $href);
        $this->assertStringContainsString('payment_method=cash', $href);
        $this->assertStringNotContainsString('page=', $href);
    }

    public function test_filter_lanjutan_terbuka_dan_menghitung_filter_yang_aktif(): void
    {
        $kasir = User::factory()->kasir()->create();

        $html = $this->halaman('admin.laporan.penjualan', ['user_id' => $kasir->id, 'payment_method' => 'qris']);

        $this->assertStringContainsString('Filter lanjutan (2 aktif)', $html);
        $this->assertStringNotContainsString('hidden', $this->kelasForm($html, 'laporan-lanjutan'));
    }

    public function test_filter_lanjutan_tertutup_tanpa_filter_aktif(): void
    {
        $html = $this->halaman('admin.laporan.penjualan');

        $this->assertStringContainsString('Filter lanjutan', $html);
        $this->assertStringNotContainsString('aktif)', $html);
        $this->assertStringContainsString('hidden', $this->kelasForm($html, 'laporan-lanjutan'));
    }

    public function test_laba_rugi_tidak_punya_filter_lanjutan_dan_tautannya_ke_halaman_sendiri(): void
    {
        $html = $this->halaman('admin.laporan.laba-rugi');

        $this->assertStringNotContainsString('Filter lanjutan', $html);
        $this->assertStringContainsString('/admin/laporan/laba-rugi?', $this->hrefPreset($html, '7 hari'));
    }

    public function test_tautan_pdf_meneruskan_filter_yang_sedang_dipakai(): void
    {
        $html = $this->halaman('admin.laporan.penjualan', ['from' => '2026-12-03', 'to' => '2026-12-09', 'payment_method' => 'cash']);

        $this->assertSame(1, preg_match('/<a href="([^"]*laporan\/penjualan\/pdf[^"]*)"/', $html, $m));
        $pdf = html_entity_decode($m[1]);
        $this->assertStringContainsString('from=2026-12-03', $pdf);
        $this->assertStringContainsString('to=2026-12-09', $pdf);
        $this->assertStringContainsString('payment_method=cash', $pdf);
    }

    public function test_periode_cepat_menghasilkan_angka_penjualan_yang_benar(): void
    {
        $this->makeTransaction(['grand_total' => 100000, 'created_at' => Carbon::parse('2026-12-17 09:00:00', 'Asia/Jakarta')]);
        $this->makeTransaction(['grand_total' => 70000, 'created_at' => Carbon::parse('2026-12-14 09:00:00', 'Asia/Jakarta')]);
        $this->makeTransaction(['grand_total' => 200000, 'created_at' => Carbon::parse('2026-11-20 09:00:00', 'Asia/Jakarta')]);

        $hasil = fn (string $label) => $this->actingAs($this->admin)->get($this->hrefPreset($this->halaman('admin.laporan.penjualan'), $label));

        $hasil('Hari ini')->assertViewHas('total_omzet', 100000);
        $hasil('7 hari')->assertViewHas('total_omzet', 170000);
        $hasil('Bulan ini')->assertViewHas('total_omzet', 170000);
        $hasil('Bulan lalu')->assertViewHas('total_omzet', 200000);
    }
}