<?php

declare(strict_types=1);

namespace App\Tests;

use App\Doctrine\DbValue;
use Doctrine\DBAL\Connection;

/**
 * Builds answer check entries as a check file holds them, with docs evidence on an allowed host.
 */
trait CheckDataTrait
{
    private const string DOCS_EVIDENCE_URL = 'https://platform.claude.com/docs/en/agents-and-tools/tool-use/overview#how-tool-use-works';

    private const string SECOND_EVIDENCE_URL = 'https://modelcontextprotocol.io/docs/learn/architecture';

    /**
     * @param array<string, mixed> $changes fields to replace (a null value removes the field)
     *
     * @return array<string, mixed>
     */
    private function checkEntry(string $contentHash, array $changes = []): array
    {
        $result = [
            'content_hash' => $contentHash,
            'trust' => 92,
            'verdict' => 'correct',
            'suggested_keys' => [],
            'explanation' => 'The stop reason is `tool_use`; the <b>loop</b> runs the tool.',
            'evidence' => [
                ['kind' => 'docs', 'url' => self::DOCS_EVIDENCE_URL, 'label' => 'Tool use: How tool use works'],
                ['kind' => 'docs', 'url' => self::SECOND_EVIDENCE_URL, 'label' => 'MCP architecture'],
            ],
            'checked' => '2026-12-08',
        ];

        foreach ($changes as $field => $value) {
            $result[$field] = $value;

            if (null === $value) {
                unset($result[$field]);
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $entries
     */
    private function writeChecks(string $file, array $entries): void
    {
        file_put_contents($file, json_encode($entries, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function storedContentHash(Connection $connection, string $stableKey): string
    {
        return DbValue::toString($connection->fetchOne('SELECT content_hash FROM question WHERE stable_key = ?', [$stableKey]));
    }

    private function storedAnswerKey(Connection $connection, string $stableKey, int $index): string
    {
        $answers = json_decode(DbValue::toString($connection->fetchOne('SELECT answers FROM question WHERE stable_key = ?', [$stableKey])), associative: true);
        self::assertIsArray($answers);
        self::assertIsArray($answers[$index]);

        return DbValue::toString($answers[$index]['key']);
    }
}
