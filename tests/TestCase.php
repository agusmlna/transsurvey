<?php

namespace Tests;

use Illuminate\Support\Facades\DB;

abstract class TestCase extends \Illuminate\Foundation\Testing\TestCase
{
    protected function setUp(): void
    {
        // Config cache membuat phpunit.xml diabaikan: APP_ENV tidak lagi
        // "testing" dan koneksi DB ikut nilai .env (mis. MySQL staging).
        // Gagal sebelum RefreshDatabase supaya database nyata tidak disentuh.
        $cachedConfig = dirname(__DIR__).'/bootstrap/cache/config.php';

        if (is_file($cachedConfig)) {
            $this->fail(
                'Config cache aktif (bootstrap/cache/config.php). '
                .'Jalankan `php artisan optimize:clear` sebelum `php artisan test`.'
            );
        }

        parent::setUp();

        $connection = DB::connection();

        // Lapis kedua: pastikan tes benar-benar memakai SQLite in-memory,
        // apa pun isi konfigurasi yang terbaca.
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            $this->fail(sprintf(
                'Tes tidak memakai SQLite in-memory (driver=%s, database=%s). '
                .'Hentikan dan periksa phpunit.xml.',
                $connection->getDriverName(),
                $connection->getDatabaseName(),
            ));
        }
    }
}
