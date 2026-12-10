<?php

declare(strict_types=1);

namespace App\Tests;

use App\Check\CheckEntry;
use App\Check\Evidence;
use App\Entity\Question;
use App\Entity\QuestionCheck;
use App\Enum\CheckVerdict;
use App\Enum\EvidenceKind;

/**
 * Stores answer checks of questions for the page tests; the class that uses it holds the entity manager.
 */
trait CheckFactoryTrait
{
    private const string CHECK_EXPLANATION = 'The `<b>tool_use</b>` stop reason <i>starts</i> the tool call.';

    private const string CHECK_DOCS_URL = 'https://platform.claude.com/docs/en/agents-and-tools/tool-use/overview#how-tool-use-works';

    /**
     * @param list<string> $suggestedKeys
     * @param list<Evidence>|null $evidence null: two docs links
     */
    private function storeCheck(
        Question $question,
        CheckVerdict $verdict,
        int $trust,
        array $suggestedKeys = [],
        ?string $contentHash = null,
        ?array $evidence = null,
    ): void {
        $defaultEvidence = [
            new Evidence(EvidenceKind::Docs, self::CHECK_DOCS_URL, 'Tool use'),
            new Evidence(EvidenceKind::Docs, 'https://modelcontextprotocol.io/docs/learn/architecture', 'MCP architecture'),
        ];
        $entry = new CheckEntry($question->getStableKey(), $contentHash ?? $question->getContentHash(), $trust, $verdict, $suggestedKeys, self::CHECK_EXPLANATION, $evidence ?? $defaultEvidence, '2026-12-08');
        $this->entityManager->persist(new QuestionCheck($question, $entry));
        $this->entityManager->flush();
    }
}
