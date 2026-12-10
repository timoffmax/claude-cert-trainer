<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;

$projectDir = dirname(__DIR__);

require "{$projectDir}/vendor/autoload.php";

// Each run gets its own SQLite file in the system temp dir; a real variable wins over the .env files.
const TEST_DATABASE_PREFIX = 'claude-cert-trainer-test-';
const SQLITE_SIDE_FILES = ['', '-wal', '-shm'];

$databaseFile = tempnam(sys_get_temp_dir(), TEST_DATABASE_PREFIX);
$databaseUrl = "sqlite:///{$databaseFile}";
$_SERVER['DATABASE_URL'] = $databaseUrl;
$_ENV['DATABASE_URL'] = $databaseUrl;

register_shutdown_function(
    static function () use ($databaseFile): void {
        foreach (SQLITE_SIDE_FILES as $suffix) {
            $path = "{$databaseFile}{$suffix}";

            if (true === is_file($path)) {
                unlink($path);
            }
        }
    },
);

$envFile = "{$projectDir}/.env";
$dotenv = new Dotenv();
$dotenv->bootEnv($envFile);

if (true === (bool)$_SERVER['APP_DEBUG']) {
    umask(0o000);
}
