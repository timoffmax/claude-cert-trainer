<?php

declare(strict_types=1);

$projectDir = dirname(__DIR__);
$files = glob("{$projectDir}/var/cache/prod/*.preload.php");

if (false === $files) {
    $files = [];
}

foreach ($files as $file) {
    require $file;
}
