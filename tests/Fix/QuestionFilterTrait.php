<?php

declare(strict_types=1);

namespace App\Tests\Fix;

use App\Enum\Certification;
use App\Fix\QuestionFilter;
use Symfony\Component\HttpFoundation\Request;

trait QuestionFilterTrait
{
    /**
     * @param array<string, string> $fields
     */
    private function filter(array $fields, Certification $certification = Certification::ClaudeArchitect): QuestionFilter
    {
        return QuestionFilter::fromQuery(Request::create('/questions', Request::METHOD_GET, $fields)->query, $certification);
    }
}
