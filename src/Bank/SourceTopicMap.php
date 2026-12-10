<?php

declare(strict_types=1);

namespace App\Bank;

use App\Enum\ExamTopic;
use App\Enum\Relevance;
use UnexpectedValueException;

/**
 * Maps the topic file names of a pack to an exam domain and a relevance; an unknown name fails.
 */
final readonly class SourceTopicMap
{
    private const string HASH_ALGORITHM = 'sha256';

    /**
     * Topic file names (without the extension) of the categories YAML and choices JSON formats; a name is unique over
     * all certifications, so the file name alone gives the domain and with it the certification.
     */
    public const array FILE_TOPICS = [
        'agentic-architecture' => [ExamTopic::AgenticArchitecture, Relevance::Current],
        'tool-design-mcp' => [ExamTopic::ToolDesignMcp, Relevance::Current],
        'claude-code' => [ExamTopic::ClaudeCode, Relevance::Current],
        'prompt-engineering' => [ExamTopic::PromptEngineering, Relevance::Current],
        'context-management' => [ExamTopic::ContextManagement, Relevance::Current],
        'dev-agents-workflows' => [ExamTopic::DevAgentsWorkflows, Relevance::Current],
        'dev-applications-integration' => [ExamTopic::DevApplicationsIntegration, Relevance::Current],
        'dev-claude-code' => [ExamTopic::DevClaudeCode, Relevance::Current],
        'dev-eval-testing-debugging' => [ExamTopic::DevEvalTestingDebugging, Relevance::Current],
        'dev-model-selection' => [ExamTopic::DevModelSelection, Relevance::Current],
        'dev-prompt-context' => [ExamTopic::DevPromptContext, Relevance::Current],
        'dev-security-safety' => [ExamTopic::DevSecuritySafety, Relevance::Current],
        'dev-tools-mcp' => [ExamTopic::DevToolsMcp, Relevance::Current],
    ];

    /**
     * Returns the topic assignment of a topic file name, or fails when the map does not know it.
     *
     * @param string $name
     *
     * @return TopicAssignment
     */
    public function fileTopic(string $name): TopicAssignment
    {
        $entry = self::FILE_TOPICS[$name] ?? null;

        if (null === $entry) {
            throw new UnexpectedValueException("The topic file \"{$name}\" has no exam topic.");
        }

        [$topic, $relevance] = $entry;

        return new TopicAssignment($topic, $relevance);
    }

    /**
     * Returns a hash of the map, so that a map change makes "--if-changed" import again.
     *
     * @return string
     */
    public function fingerprint(): string
    {
        $json = json_encode(self::FILE_TOPICS, JSON_THROW_ON_ERROR);

        return hash(self::HASH_ALGORITHM, $json);
    }
}
