<?php

declare(strict_types=1);

/*
 * Opens an app-style connection to the SQLite file in argv[1], writes one row in a transaction, prints "locked" and
 * holds the write lock for HOLD_MICROSECONDS before it commits.
 */

use App\Doctrine\SqlitePragmaMiddleware;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

const HOLD_MICROSECONDS = 300_000;
const LOCKED_LINE = "locked\n";

$path = $argv[1] ?? '';
$configuration = new Configuration()->setMiddlewares([new SqlitePragmaMiddleware()]);
$connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path], $configuration);
$connection->beginTransaction();
$connection->insert('item', ['label' => 'child']);
fwrite(STDOUT, LOCKED_LINE);
fflush(STDOUT);
usleep(HOLD_MICROSECONDS);
$connection->commit();
