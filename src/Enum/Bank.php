<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Names the question bank that a question comes from; Private holds every private pack of banks-private/.
 */
enum Bank: string
{
    case ClaudeArchitect = 'claude-architect';
    case ClaudeDeveloper = 'claude-developer';
    case Private = 'private';

    /**
     * Returns the name the pages show.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::ClaudeArchitect => 'Claude Architect',
            self::ClaudeDeveloper => 'Claude Developer',
            self::Private => 'Private packs',
        };
    }

    /**
     * Tells whether the pages show a question text's part after its first blank line as a code block. A reader of
     * the bank can put a code snippet there (ReaderSupport::withCode); the rule holds for every question of the bank.
     *
     * @return bool
     */
    public function appendsCode(): bool
    {
        return (self::Private === $this);
    }
}
