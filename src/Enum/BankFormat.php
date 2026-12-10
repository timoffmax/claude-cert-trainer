<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Names the file format that the "format" line of a private pack's SOURCE file chooses.
 */
enum BankFormat: string
{
    case CategoriesYaml = 'categories-yaml';
    case ChoicesJson = 'choices-json';
}
