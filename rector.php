<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Concat\DirnameDirConcatStringToDirectStringPathRector;
use Rector\CodeQuality\Rector\FunctionLike\SimplifyUselessVariableRector;
use Rector\CodeQuality\Rector\Identical\SimplifyBoolIdenticalTrueRector;
use Rector\CodeQuality\Rector\If_\ExplicitNullableObjectInstanceRector;
use Rector\CodingStyle\Rector\FuncCall\FunctionFirstClassCallableRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Cast\RecastingRemovalRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveMixedDocblockOverruledByNativeTypeRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessParamTagRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessReturnTagRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUselessUnionReturnDocblockRector;
use Rector\DeadCode\Rector\Property\RemoveUselessVarTagRector;
use Rector\EarlyReturn\Rector\Return_\PreparedValueToEarlyReturnRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;

$root = __DIR__;

// A check: "make rector" is a dry run (CI too), "make rector-fix" applies it.
return RectorConfig::configure()
    ->withPaths(["{$root}/bin", "{$root}/config", "{$root}/deploy/check-trusted-hosts.php", "{$root}/public", "{$root}/src", "{$root}/tests", "{$root}/tools/coverage-check.php"])
    ->withSkip([
        "{$root}/config/bundles.php",
        "{$root}/config/reference.php",
        // These undo the project's style: explicit null and true comparisons, one return into $result.
        ExplicitNullableObjectInstanceRector::class,
        SimplifyBoolIdenticalTrueRector::class,
        SimplifyUselessVariableRector::class,
        PreparedValueToEarlyReturnRector::class,
        // Docblocks keep their @param, @return and @var tags.
        RemoveUselessParamTagRector::class,
        RemoveUselessReturnTagRector::class,
        RemoveUselessUnionReturnDocblockRector::class,
        RemoveMixedDocblockOverruledByNativeTypeRector::class,
        RemoveUselessVarTagRector::class,
        // A callable string such as 'strval' stays as it is.
        FunctionFirstClassCallableRector::class,
        // An entity keeps its mapped properties and their docblock types apart from the constructor.
        ClassPropertyAssignToConstructorPromotionRector::class => ["{$root}/src/Entity"],
        // dirname(__DIR__) stays: no "/../" in paths.
        DirnameDirConcatStringToDirectStringPathRector::class,
        // A cast that only looks useless stays (Rector cannot see that a mixed value is never false or null).
        RecastingRemovalRector::class,
    ])
    ->withCache("{$root}/var/cache/rector")
    ->withImportNames(importShortClasses: false, removeUnusedImports: true)
    ->withPhpSets()
    ->withComposerBased(doctrine: true, phpunit: true, symfony: true)
    ->withAttributesSets()
    ->withPreparedSets(deadCode: true, codeQuality: true, typeDeclarations: true, privatization: true);
