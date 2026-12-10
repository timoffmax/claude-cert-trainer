<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Lists the five domains of the exam "Claude Certified Architect - Foundations", in the order of the exam guide.
 */
enum ExamTopic: string
{
    case AgenticArchitecture = 'agentic_architecture';
    case ToolDesignMcp = 'tool_design_mcp';
    case ClaudeCode = 'claude_code';
    case PromptEngineering = 'prompt_engineering';
    case ContextManagement = 'context_management';

    /** The request field that names one exam topic. */
    public const string FIELD = 'topic';

    public const string MESSAGE_UNKNOWN = 'Pick an exam domain from the list.';

    /**
     * Returns the topics the values name, in the order of the exam guide; an unknown value names none.
     *
     * @param list<string> $values
     *
     * @return list<self>
     */
    public static function listOf(array $values): array
    {
        $result = [];
        $topics = self::cases();

        foreach ($topics as $topic) {
            if (in_array($topic->value, $values, strict: true)) {
                $result[] = $topic;
            }
        }

        return $result;
    }

    /**
     * Returns the domain name as the exam guide writes it.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::AgenticArchitecture => 'Agentic Architecture & Orchestration',
            self::ToolDesignMcp => 'Tool Design & MCP Integration',
            self::ClaudeCode => 'Claude Code Configuration & Workflows',
            self::PromptEngineering => 'Prompt Engineering & Structured Output',
            self::ContextManagement => 'Context Management & Reliability',
        };
    }

    /**
     * Returns the domain's share of the scored exam questions, in percent; the five shares add up to 100.
     *
     * @return int
     */
    public function weight(): int
    {
        return match ($this) {
            self::AgenticArchitecture => 27,
            self::ToolDesignMcp => 18,
            self::ClaudeCode => 20,
            self::PromptEngineering => 20,
            self::ContextManagement => 15,
        };
    }
}
