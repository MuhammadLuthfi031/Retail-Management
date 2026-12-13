<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsRetailData;
use Tests\TestCase;

/**
 * Desain ulang menu Laporan, Fase 3: tab Ringkasan sebagai halaman pertama.
 * Waktu dibekukan pada 17 Des 2026 (default periode = 1 s.d. 17 Des 2026).
 * Angka bersih-retur diuji di SalesReturnReportTest (helper sale()/retur() ada di sana).
 */
class LaporanRingkasanTest extends TestCase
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

    private function ringkasan(array $query = [])
    {
        return $this->actingAs($this->admin)->get(route('admin.laporan.ringkasan', $query));
    }

    public function test_url_laporan_adalah_ringkasan_dan_hanya_untuk_admin(): void
    {
        $this->assertSame('/admin/laporan', parse_url(route('admin.laporan.ringkasan'), PHP_URL_PATH));

        $this->ringkasan()->assertOk();
        $this->actingAs(User::factory()->kasir()->create())->get(route('admin.laporan.ringkasan'))->assertForbidden();
        $this->actingAs(User::factory()->gudang()->create())->get(route('admin.laporan.ringkasan'))->assertForbidden();
    }

    public function test_default_periode_bulan_ini_untuk_semua_sumber_data(): void
    {
        $res = $this->ringkasan()->assertOk();

        $this->assertSame('2026-12-01', $res->viewData('from')->toDateString());
        $this->assertSame('2026-12-17', $res->viewData('to')->toDateString());
        $this->assertSame(1, preg_match_all('/aria-current="true"[^>]*>\s*Bulan ini\s*</', $res->getContent()));
    }

    public function test_hanya_transaksi_dalam_periode_yang_dihitung(): void
    {
        $this->makeTransaction(['grand_total' => 100000, 'created_at' => Carbon::parse('2026-12-10 09:00:00', 'Asia/Jakarta')]);
        $this->makeTransaction(['grand_total' => 70000, 'created_at' => Carbon::parse('2026-11-20 09:00:00', 'Asia/Jakarta')]);

        $this->assertSame(100000, $this->ringkasan()->viewData('jual')['total_omzet']);
        $this->assertSame(70000, $this->ringkasan(['from' => '2026-11-01', 'to' => '2026-11-30'])->viewData('jual')['total_omzet']);
    }

    public function test_tab_urut_ringkasan_penjualan_untung_stok_dan_periode_ikut_terbawa(): void
    {
        $html = $this->ringkasan(['from' => '2026-12-03', 'to' => '2026-12-09'])->assertOk()->getContent();

        $this->assertSame(1, preg_match('/Ringkasan.*Penjualan.*Untung.*Stok/s', substr($html, strpos($html, '<nav'))));
        $this->assertSame(1, preg_match('/aria-current="page"[^>]*>\s*Ringkasan\s*</', $html));

        preg_match_all('/<a href="([^"]+)"[^>]*>\s*(Penjualan|Untung|Stok)\s*<\/a>/', $html, $m, PREG_SET_ORDER);
        $href = [];
        foreach ($m as $baris) {
            $href[$baris[2]] = html_entity_decode($baris[1]);
        }
        $this->assertStringContainsString('from=2026-12-03', $href['Penjualan']);
        $this->assertStringContainsString('to=2026-12-09', $href['Untung']);
        $this->assertStringNotContainsString('from=', $href['Stok']);   // Stok tidak memakai periode
    }

    public function test_tautan_rincian_membawa_periode_yang_dipilih(): void
    {
        $html = html_entity_decode($this->ringkasan(['from' => '2026-12-03', 'to' => '2026-12-09'])->getContent());

        foreach (['Lihat rincian penjualan', 'Untung per produk', 'Daftar transaksi'] as $teks) {
            $this->assertSame(1, preg_match('/<a href="([^"]+)"[^>]*>\s*'.preg_quote($teks, '/').'/', $html, $m), $teks);
            $this->assertStringContainsString('from=2026-12-03', $m[1], $teks);
            $this->assertStringContainsString('to=2026-12-09', $m[1], $teks);
        }
    }

    public function test_tanpa_tombol_export_pdf_karena_ringkasan_tidak_punya_pdf(): void
    {
        $this->ringkasan()->assertOk()->assertDontSee('Export PDF');
    }

    public function test_kondisi_kosong_tampil_nol_dan_pesan_bukan_error(): void
    {
        $this->ringkasan()->assertOk()
            ->assertSee('Rp 0')
            ->assertSee('Belum ada penjualan di periode ini.')
            ->assertSee('Tidak ada produk yang habis.');
    }

    public function test_terlaris_dibatasi_lima(): void
    {
        for ($i = 1; $i <= 7; $i++) {
            $p = $this->makeProduct(['name' => "Produk {$i}", 'stock' => 100]);
            $this->makeTransaction(
                ['grand_total' => $i * 1000, 'created_at' => Carbon::parse('2026-12-10 09:00:00', 'Asia/Jakarta')],
                [['product_id' => $p->id, 'product_name' => $p->name, 'quantity' => $i, 'price' => 1000, 'unit_cost' => 600, 'subtotal' => $i * 1000]]
            );
        }

        $this->assertCount(5, $this->ringkasan()->assertOk()->viewData('terlaris'));
    }

    public function test_perlu_dibeli_menyaring_habis_atau_hampir_habis(): void
    {
        $this->makeProduct(['name' => 'Gula Habis', 'stock' => 0, 'min_stock' => 5]);
        $this->makeProduct(['name' => 'Teh Hampir', 'stock' => 2, 'min_stock' => 5]);
        $this->makeProduct(['name' => 'Kopi Aman', 'stock' => 50, 'min_stock' => 5]);
        $this->makeProduct(['name' => 'Susu Aman', 'stock' => 50, 'min_stock' => 5]);

        $this->ringkasan()->assertOk()->assertSee('Gula Habis')->assertDontSee('Teh Hampir')->assertDontSee('Kopi Aman');
        $this->ringkasan(['beli' => 'hampir'])->assertOk()->assertSee('Teh Hampir')->assertDontSee('Gula Habis');
        $this->ringkasan(['beli' => 'sembarang'])->assertOk()->assertSee('Gula Habis');   // nilai tak dikenal = habis
    }

    public function test_bila_separuh_lebih_produk_berstok_nol_tampil_banner_bukan_daftar(): void
    {
        $this->makeProduct(['name' => 'Beras Nol', 'stock' => 0]);
        $this->makeProduct(['name' => 'Minyak Nol', 'stock' => 0]);
        $this->makeProduct(['name' => 'Teh Hampir', 'stock' => 2, 'min_stock' => 5]);

        $this->ringkasan()->assertOk()
            ->assertSee('2 dari 3 produk berstok 0')
            ->assertSee('Kemungkinan stok awal belum diisi')
            ->assertDontSee('Beras Nol');   // daftar 179 produk berstok 0 tidak membantu keputusan beli

        // Tab "Hampir habis" tetap menampilkan daftar nyata.
        $this->ringkasan(['beli' => 'hampir'])->assertOk()->assertSee('Teh Hampir')->assertDontSee('Kemungkinan stok awal belum diisi');
    }

    public function test_lihat_semua_perlu_dibeli_menuju_tab_stok_dengan_status(): void
    {
        $this->makeProduct(['stock' => 0]);
        $html = html_entity_decode($this->ringkasan(['beli' => 'hampir'])->getContent());

        $this->assertSame(1, preg_match('/<a href="([^"]*laporan\/stok[^"]*)"[^>]*>\s*Lihat semua ›/u', $html, $m));
        $this->assertStringContainsString('status=hampir', $m[1]);
    }

    public function test_menu_laporan_di_sidebar_mengarah_ke_ringkasan(): void
    {
        $html = $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('href="'.route('admin.laporan.ringkasan').'"', $html);
    }
}