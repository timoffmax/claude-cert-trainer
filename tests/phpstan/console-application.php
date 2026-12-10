<?php

declare(strict_types=1);

// The console application that PHPStan's Symfony extension reads the command definitions from.
use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;

$root = __DIR__;

require_once "{$root}/test-env.php";

$kernel = new Kernel(PHPSTAN_ENV, debug: true);
$application = new Application($kernel);

return $application;
