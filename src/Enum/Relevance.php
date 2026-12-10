<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Says how well a question category fits the current exam: current, legacy or outdated.
 */
enum Relevance: string
{
    case Current = 'current';
    case Legacy = 'legacy';
    case Outdated = 'outdated';
}
