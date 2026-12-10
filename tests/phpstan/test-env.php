<?php

declare(strict_types=1);

$testsDirectory = dirname(__DIR__);

// Shared by the PHPStan loaders (loaded once): the test env, as phpunit.dist.xml forces it. bootstrap.php sets
// umask 0 in debug mode, so the caller's umask comes back afterwards.
const PHPSTAN_ENV_NAME = 'APP_ENV';
const PHPSTAN_ENV = 'test';

$_SERVER[PHPSTAN_ENV_NAME] = PHPSTAN_ENV;
$_ENV[PHPSTAN_ENV_NAME] = PHPSTAN_ENV;
$umask = umask();

require_once "{$testsDirectory}/bootstrap.php";

umask($umask);
