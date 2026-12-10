<?php

declare(strict_types=1);

namespace App\Tests\Doctrine;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * Collects the SQL that DBAL's logging middleware reports, only between start() and stop(): the import tests run
 * too many statements to keep.
 */
final class QueryLog extends AbstractLogger
{
    private const string SQL_KEY = 'sql';

    private bool $isRecording = false;

    /** @var list<string> */
    private array $statements = [];

    public function start(): void
    {
        $this->statements = [];
        $this->isRecording = true;
    }

    /**
     * @return list<string>
     */
    public function stop(): array
    {
        $this->isRecording = false;

        return $this->statements;
    }

    /**
     * @param mixed $level
     * @param array<array-key, mixed> $context
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $sql = $context[self::SQL_KEY] ?? null;

        if ($this->isRecording && is_string($sql)) {
            $this->statements[] = $sql;
        }
    }
}
