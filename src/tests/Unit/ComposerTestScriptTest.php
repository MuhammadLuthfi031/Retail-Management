<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\ComposerTestScript;

/**
 * Mengunci dua cacat yang pernah terjadi pada `composer test`:
 *  1. Composer memotong skrip di 300 detik (process-timeout) sehingga suite besar tidak pernah selesai.
 *  2. Argumen tambahan (`-- --filter=x`) ditempelkan ke tiap perintah "@php"; perintah persiapan
 *     yang memakai "@php -r" ikut rusak. Hanya perintah TERAKHIR (artisan test) yang boleh "@php".
 * Serta memastikan skrip tetap memaksa SQLite :memory: (jangan sampai kembali ke database kerja).
 */
class ComposerTestScriptTest extends TestCase
{
    /** @return list<string> */
    private function scriptTest(): array
    {
        $composer = json_decode(file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        return $composer['scripts']['test'];
    }

    public function test_batas_waktu_proses_composer_dimatikan_sebagai_langkah_pertama(): void
    {
        $this->assertSame('Composer\\Config::disableProcessTimeout', $this->scriptTest()[0]);
    }

    public function test_hanya_perintah_terakhir_yang_memakai_php_dan_menerima_argumen(): void
    {
        $steps = $this->scriptTest();
        $last = array_pop($steps);

        $this->assertSame('@php artisan test', $last);

        foreach ($steps as $step) {
            $this->assertStringStartsNotWith('@php', $step, "Langkah \"{$step}\" akan ikut menerima argumen tambahan Composer dan rusak.");
        }
    }

    public function test_skrip_memaksa_sqlite_memori_sebelum_menjalankan_test(): void
    {
        $steps = $this->scriptTest();

        $this->assertContains('@putenv DB_CONNECTION=sqlite', $steps);
        $this->assertContains('@putenv DB_DATABASE=:memory:', $steps);
        $this->assertLessThan(array_search('@php artisan test', $steps, true), array_search('@putenv DB_DATABASE=:memory:', $steps, true));
    }

    public function test_langkah_callable_ada_dan_bisa_dipanggil(): void
    {
        $this->assertContains('Tests\\Support\\ComposerTestScript::clearConfigCache', $this->scriptTest());
        $this->assertTrue(is_callable([ComposerTestScript::class, 'clearConfigCache']));
    }

    public function test_membuang_cache_config_bila_ada(): void
    {
        $file = dirname(__DIR__, 2) . '/bootstrap/cache/config.php';
        $ada = file_exists($file);
        $this->assertFalse($ada, 'Cache config tidak boleh ada saat test berjalan (env tidak akan berlaku)');

        file_put_contents($file, '<?php return [];');
        ComposerTestScript::clearConfigCache();

        $this->assertFileDoesNotExist($file);
    }
}