<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Lists the exam domains of every certification, each certification's domains in the order of its exam guide; a
 * value is unique over all certifications.
 */
enum ExamTopic: string
{
    case AgenticArchitecture = 'agentic_architecture';
    case ToolDesignMcp = 'tool_design_mcp';
    case ClaudeCode = 'claude_code';
    case PromptEngineering = 'prompt_engineering';
    case ContextManagement = 'context_management';
    case DevAgentsWorkflows = 'dev_agents_workflows';
    case DevApplicationsIntegration = 'dev_applications_integration';
    case DevClaudeCode = 'dev_claude_code';
    case DevEvalTestingDebugging = 'dev_eval_testing_debugging';
    case DevModelSelection = 'dev_model_selection';
    case DevPromptContext = 'dev_prompt_context';
    case DevSecuritySafety = 'dev_security_safety';
    case DevToolsMcp = 'dev_tools_mcp';

    /** The request field that names one exam topic. */
    public const string FIELD = 'topic';

    public const string MESSAGE_UNKNOWN = 'Pick an exam domain from the list.';

    /**
     * Returns the domains of the certification, in the order of its exam guide.
     *
     * @param Certification $certification
     *
     * @return list<self>
     */
    public static function of(Certification $certification): array
    {
        $result = [];
        $topics = self::cases();

        foreach ($topics as $topic) {
            if ($certification === $topic->certification()) {
                $result[] = $topic;
            }
        }

        return $result;
    }

    /**
     * Returns the certification's topics the values name, in the order of the exam guide; an unknown value and a
     * topic of another certification name none.
     *
     * @param list<string> $values
     * @param Certification $certification
     *
     * @return list<self>
     */
    public static function listOf(array $values, Certification $certification): array
    {
        $result = [];
        $topics = self::of($certification);

        foreach ($topics as $topic) {
            if (in_array($topic->value, $values, strict: true)) {
                $result[] = $topic;
            }
        }

        return $result;
    }

    /**
     * Returns the certification's domain the value names; null for an unknown value and a domain of another
     * certification.
     *
     * @param string $value
     * @param Certification $certification
     *
     * @return self|null
     */
    public static function tryOf(string $value, Certification $certification): ?self
    {
        $result = self::tryFrom($value);

        if ($certification !== $result?->certification()) {
            $result = null;
        }

        return $result;
    }

    /**
     * Returns the certification whose exam guide lists the domain.
     *
     * @return Certification
     */
    public function certification(): Certification
    {
        return match ($this) {
            self::AgenticArchitecture => Certification::ClaudeArchitect,
            self::ToolDesignMcp => Certification::ClaudeArchitect,
            self::ClaudeCode => Certification::ClaudeArchitect,
            self::PromptEngineering => Certification::ClaudeArchitect,
            self::ContextManagement => Certification::ClaudeArchitect,
            self::DevAgentsWorkflows => Certification::ClaudeDeveloper,
            self::DevApplicationsIntegration => Certification::ClaudeDeveloper,
            self::DevClaudeCode => Certification::ClaudeDeveloper,
            self::DevEvalTestingDebugging => Certification::ClaudeDeveloper,
            self::DevModelSelection => Certification::ClaudeDeveloper,
            self::DevPromptContext => Certification::ClaudeDeveloper,
            self::DevSecuritySafety => Certification::ClaudeDeveloper,
            self::DevToolsMcp => Certification::ClaudeDeveloper,
        };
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
            self::DevAgentsWorkflows => 'Agents and Workflows',
            self::DevApplicationsIntegration => 'Applications and Integration',
            self::DevClaudeCode => 'Claude Code',
            self::DevEvalTestingDebugging => 'Eval, Testing, and Debugging',
            self::DevModelSelection => 'Model Selection and Optimization',
            self::DevPromptContext => 'Prompt and Context Engineering',
            self::DevSecuritySafety => 'Security and Safety',
            self::DevToolsMcp => 'Tools and MCP',
        };
    }

    /**
     * Returns the domain's share of the scored exam questions, in percent; the shares of one certification add up to 100.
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
            self::DevAgentsWorkflows => 17,
            self::DevApplicationsIntegration => 20,
            self::DevClaudeCode => 8,
            self::DevEvalTestingDebugging => 10,
            self::DevModelSelection => 12,
            self::DevPromptContext => 15,
            self::DevSecuritySafety => 8,
            self::DevToolsMcp => 10,
        };
    }
}
