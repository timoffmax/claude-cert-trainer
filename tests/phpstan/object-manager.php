<?php

declare(strict_types=1);

// The entity manager that PHPStan's Doctrine extension reads the mapping from: the test kernel, no query is run.
use App\Kernel;

$root = __DIR__;

require_once "{$root}/test-env.php";

$kernel = new Kernel(PHPSTAN_ENV, debug: true);
$kernel->boot();
$entityManager = $kernel->getContainer()->get('doctrine')->getManager();

return $entityManager;
