<?php

/**
 * Penuaran log aplikasi untuk `composer run dev`.
 *
 * `php artisan pail` mewajibkan ekstensi pcntl, yang tidak tersedia di PHP
 * Windows. Script ini memakai Pail bila pcntl ada (Linux/macOS), dan
 * fallback ke penuaran file log berbasis PHP murni bila tidak (Windows).
 *
 * Pemakaian: php scripts/tail-logs.php
 */

$root = dirname(__DIR__);

if (function_exists('pcntl_fork')) {
    passthru(
        escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/artisan').' pail --timeout=0',
        $exitCode,
    );

    exit($exitCode);
}

require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$channel = (string) config('logging.default');
$config = (array) config("logging.channels.{$channel}", []);

/**
 * Path file log untuk channel aktif. Channel `daily` menambahkan tanggal
 * pada nama file (laravel-YYYY-MM-DD.log), jadi path dihitung ulang tiap
 * putaran agar pergantian hari tetap terpantau.
 */
$logPath = static function () use ($config): string {
    $path = (string) ($config['path'] ?? storage_path('logs/laravel.log'));

    if (($config['driver'] ?? null) === 'daily') {
        $name = pathinfo($path, PATHINFO_FILENAME);
        $ext = pathinfo($path, PATHINFO_EXTENSION) ?: 'log';

        $path = dirname($path).DIRECTORY_SEPARATOR.$name.'-'.date('Y-m-d').'.'.$ext;
    }

    return $path;
};

echo PHP_EOL.'  INFO  Menampilkan log baru: '.$logPath().PHP_EOL;
echo '  Tekan Ctrl+C untuk keluar.'.PHP_EOL.PHP_EOL;

$current = null;
$offset = null;

while (true) {
    $file = $logPath();

    if ($file !== $current) {
        $current = $file;
        // File baru (atau ganti hari): mulai dari akhir file agar tidak
        // mendump riwayat lama — hanya baris baru yang ditampilkan.
        $offset = is_file($file) ? (int) filesize($file) : 0;
    }

    clearstatcache(true, $file);

    if (is_file($file)) {
        $size = filesize($file);

        // File dipotong/dirotasi → mulai lagi dari awal.
        if ($size !== false && $size < $offset) {
            $offset = 0;
        }

        if ($size !== false && $size > $offset) {
            $handle = fopen($file, 'rb');

            if ($handle !== false) {
                fseek($handle, $offset);

                while (! feof($handle)) {
                    $chunk = fread($handle, 8192);

                    if ($chunk === false || $chunk === '') {
                        break;
                    }

                    echo $chunk;
                }

                $offset = ftell($handle) ?: $offset;
                fclose($handle);

                flush();
            }
        }
    }

    sleep(1);
}
