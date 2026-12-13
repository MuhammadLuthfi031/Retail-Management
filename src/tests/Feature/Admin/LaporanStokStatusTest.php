<?php

namespace Tests\Feature\Admin;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsRetailData;
use Tests\TestCase;

/**
 * Desain ulang menu Laporan, Fase 2c: tab Stok memakai tiga status yang saling lepas
 * (Habis / Hampir habis / Aman) menggantikan satu status "menipis".
 *
 * Aturan: Habis = stok <= 0; Hampir habis = 0 < stok <= batas minimum; Aman = stok > batas minimum.
 * Ringkasan & filter status hanya menghitung produk AKTIF.
 */
class LaporanStokStatusTest extends TestCase
{
    use BuildsRetailData;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    private function stok(array $query = [])
    {
        return $this->actingAs($this->admin)->get(route('admin.laporan.stok', $query));
    }

    /** @return array<string, Product> */
    private function katalog(): array
    {
        return [
            'habis' => $this->makeProduct(['name' => 'A Habis', 'stock' => 0, 'min_stock' => 5]),
            'hampir' => $this->makeProduct(['name' => 'B Hampir', 'stock' => 3, 'min_stock' => 5]),
            'batas' => $this->makeProduct(['name' => 'C Batas', 'stock' => 5, 'min_stock' => 5]),   // tepat di batas = hampir habis
            'aman' => $this->makeProduct(['name' => 'D Aman', 'stock' => 6, 'min_stock' => 5]),
            'nolNol' => $this->makeProduct(['name' => 'E Nol', 'stock' => 0, 'min_stock' => 0]),     // stok 0 tetap habis walau batas 0
            'nonaktif' => $this->makeProduct(['name' => 'F Nonaktif', 'stock' => 0, 'min_stock' => 5, 'is_active' => false]),
        ];
    }

    private function idProduk($response): array
    {
        return $response->viewData('produk')->pluck('id')->all();
    }

    public function test_status_stok_saling_lepas_dan_batasnya_tepat(): void
    {
        $p = $this->katalog();

        $this->assertSame('habis', $p['habis']->stockStatus());
        $this->assertSame('hampir', $p['hampir']->stockStatus());
        $this->assertSame('hampir', $p['batas']->stockStatus());
        $this->assertSame('aman', $p['aman']->stockStatus());
        $this->assertSame('habis', $p['nolNol']->stockStatus());

        // Stok pecahan (barang curah): 0,2 kg dengan batas 0,5 kg = hampir habis, bukan habis.
        $curah = $this->makeProduct(['stock' => 0.2, 'min_stock' => 0.5]);
        $this->assertSame('hampir', $curah->fresh()->stockStatus());
    }

    public function test_ringkasan_status_hanya_menghitung_produk_aktif(): void
    {
        $this->katalog();

        $this->assertSame(
            ['habis' => 2, 'hampir' => 2, 'aman' => 1, 'total' => 5],
            $this->stok()->assertOk()->viewData('ringkasanStatus')
        );
    }

    public function test_filter_status_menyaring_produk_aktif_saja(): void
    {
        $p = $this->katalog();

        $this->assertEqualsCanonicalizing([$p['habis']->id, $p['nolNol']->id], $this->idProduk($this->stok(['status' => 'habis'])));
        $this->assertEqualsCanonicalizing([$p['hampir']->id, $p['batas']->id], $this->idProduk($this->stok(['status' => 'hampir'])));
        $this->assertSame([$p['aman']->id], $this->idProduk($this->stok(['status' => 'aman'])));
    }

    public function test_status_tidak_dikenal_diabaikan_dan_tidak_error(): void
    {
        $this->katalog();

        $this->assertCount(6, $this->idProduk($this->stok(['status' => 'sembarang'])->assertOk()));
        $this->stok(['status' => ['habis', 'aman']])->assertOk();   // array tidak boleh membuat 500
    }

    public function test_daftar_mengutamakan_yang_perlu_dibeli(): void
    {
        $this->makeProduct(['name' => 'Aaa Aman', 'stock' => 50, 'min_stock' => 5]);
        $this->makeProduct(['name' => 'Bbb Hampir', 'stock' => 2, 'min_stock' => 5]);
        $this->makeProduct(['name' => 'Ccc Habis', 'stock' => 0, 'min_stock' => 5]);

        // Urutan abjad saja akan memberi Aaa, Bbb, Ccc; yang benar: habis, hampir habis, aman.
        $this->assertSame(
            ['Ccc Habis', 'Bbb Hampir', 'Aaa Aman'],
            $this->stok()->viewData('produk')->pluck('name')->all()
        );
    }

    public function test_banner_stok_awal_tampil_bila_separuh_atau_lebih_produk_berstok_nol(): void
    {
        $this->makeProduct(['stock' => 0]);
        $this->makeProduct(['stock' => 0]);
        $this->makeProduct(['stock' => 50]);

        $this->stok()->assertOk()
            ->assertSee('2 dari 3 produk berstok 0')
            ->assertSee('Kemungkinan stok awal belum diisi')
            ->assertDontSee('Kemungkinan stok minimum');   // diagnosis lama (batas minimum) tidak boleh kembali
    }

    public function test_banner_stok_awal_tidak_tampil_bila_sebagian_kecil_habis(): void
    {
        $this->makeProduct(['stock' => 0]);
        $this->makeProduct(['stock' => 50]);
        $this->makeProduct(['stock' => 50]);
        $this->makeProduct(['stock' => 50]);

        $this->stok()->assertOk()->assertDontSee('Kemungkinan stok awal belum diisi');
    }

    public function test_kartu_status_menjaga_kategori_dan_membuang_halaman(): void
    {
        $kategori = $this->makeCategory();
        $this->makeProduct(['category_id' => $kategori->id, 'stock' => 0]);

        $html = $this->stok(['category_id' => $kategori->id, 'page' => 2])->assertOk()->getContent();

        $this->assertSame(1, preg_match('/<a href="([^"]*status=habis[^"]*)"/', $html, $m));
        $href = html_entity_decode($m[1]);
        $this->assertStringContainsString('category_id='.$kategori->id, $href);
        $this->assertStringNotContainsString('page=', $href);
    }

    public function test_kartu_aktif_ditandai_dan_klik_lagi_melepas_filter(): void
    {
        $this->katalog();

        $html = $this->stok(['status' => 'habis'])->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'aria-current="true"'));
        $this->assertSame(1, preg_match('/<a href="([^"]+)"\s+aria-current="true"/', $html, $m));
        $this->assertStringNotContainsString('status=', html_entity_decode($m[1]));
    }

    public function test_status_ditulis_dengan_kata_dan_label_nilai_persediaan_jelas(): void
    {
        $this->katalog();

        $this->stok()->assertOk()
            ->assertSee('Hampir habis')
            ->assertSee('Aman')
            ->assertSee('Nilai persediaan (harga modal)')
            ->assertSee('bukan harga jual');
    }

    public function test_filter_low_stock_lama_tetap_berfungsi(): void
    {
        $p = $this->katalog();

        $ids = $this->idProduk($this->stok(['low_stock' => 1])->assertOk());

        $this->assertNotContains($p['aman']->id, $ids);
        $this->assertContains($p['batas']->id, $ids);
    }

    public function test_lowStock_dashboard_tidak_berubah_artinya_habis_digabung_hampir_habis(): void
    {
        $p = $this->katalog();

        $ids = Product::active()->lowStock()->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$p['habis']->id, $p['hampir']->id, $p['batas']->id, $p['nolNol']->id], $ids);
    }

    public function test_pdf_stok_menerima_filter_status_dan_menulis_status_dengan_kata(): void
    {
        $this->katalog();

        $this->actingAs($this->admin)->get(route('admin.laporan.stok.pdf', ['status' => 'habis']))->assertOk();

        $p = Product::with('units')->where('name', 'B Hampir')->first();
        $html = view('admin.laporan.pdf.stok', [
            'produk' => collect([$p]), 'totalNilaiInventori' => 0, 'jumlahProdukSesuaiFilter' => 1, 'lowStockProducts' => collect(),
            'terlaris' => collect(), 'from' => now()->startOfMonth(), 'to' => now(), 'filterCategoryName' => null, 'dibatasi' => false,
        ])->render();
        $this->assertStringContainsString('B Hampir (hampir habis)', $html);
    }
}