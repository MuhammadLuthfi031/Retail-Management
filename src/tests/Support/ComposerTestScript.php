<?php

namespace Tests\Support;

/**
 * Langkah persiapan untuk `composer test` (lihat "scripts.test" di composer.json).
 *
 * Sengaja berupa CALLABLE PHP, bukan "@php -r ...": Composer menempelkan argumen tambahan
 * (`composer test -- --filter=x --profile`) ke SETIAP perintah "@php" di sebuah skrip, sehingga
 * `php -r "..." --profile` gagal karena PHP membaca "--profile" sebagai opsinya sendiri.
 * Callable tidak menerima argumen itu.
 */
class ComposerTestScript
{
    /**
     * Buang cache config. Bila `php artisan config:cache` pernah dijalankan, Laravel mengabaikan
     * seluruh environment — termasuk DB_CONNECTION=sqlite yang dipasang skrip test — dan tes akan
     * berjalan di database yang di-cache (bisa database kerja).
     */
    public static function clearConfigCache(): void
    {
        @unlink(dirname(__DIR__, 2) . '/bootstrap/cache/config.php');
    }
}