<?php

declare(strict_types=1);

namespace App\Fix;

use App\Entity\QuestionFix;
use App\Kernel;
use App\Repository\QuestionFixRepository;
use DateTimeInterface;
use DateTimeZone;

/**
 * Builds the JSON copy of every fix: keyed by stable key, the correct answers by text, ordered by stable key, so two
 * exports of the same fixes are identical.
 */
final readonly class FixExporter
{
    /**
     * Takes the fix repository.
     *
     * @param QuestionFixRepository $questionFixRepository
     */
    public function __construct(private QuestionFixRepository $questionFixRepository)
    {
    }

    /**
     * Returns the encoded file content, with a newline at the end.
     *
     * @return string
     */
    public function exportJson(): string
    {
        $data = $this->export();
        $json = json_encode($data, FixFile::JSON_FLAGS);

        return "{$json}\n";
    }

    /**
     * Returns the file data: the format, its version and one entry per fix.
     *
     * @return array{format: string, version: int, fixes: list<array<string, mixed>>}
     */
    public function export(): array
    {
        $entries = [];
        $fixes = $this->questionFixRepository->findAllByStableKey();

        foreach ($fixes as $fix) {
            $entries[] = $this->entry($fix);
        }

        return [
            FixFile::KEY_FORMAT => FixFile::FORMAT,
            FixFile::KEY_VERSION => FixFile::VERSION,
            FixFile::KEY_FIXES => $entries,
        ];
    }

    /**
     * Returns one fix as a file entry; a correct key goes by its answer text when exactly one answer has that text.
     *
     * @param QuestionFix $fix
     *
     * @return array<string, mixed>
     */
    private function entry(QuestionFix $fix): array
    {
        $question = $fix->getQuestion();
        $answers = $question->getAnswers();
        $textsByKey = array_column($answers, 'text', 'key');
        $answerTexts = array_column($answers, 'text');
        $textCounts = array_count_values($answerTexts);
        $correctKeys = $fix->getCorrectKeys();
        $correctAnswers = [];
        $keptKeys = [];
        $timeZone = new DateTimeZone(Kernel::TIME_ZONE);
        $updatedAt = $fix->getUpdatedAt();
        $utcUpdatedAt = $updatedAt->setTimezone($timeZone);

        foreach ($correctKeys as $key) {
            $text = $textsByKey[$key] ?? null;
            $isUniqueText = ((null !== $text) && (1 === $textCounts[$text]));

            if ($isUniqueText) {
                $correctAnswers[] = $text;
            }

            if (false === $isUniqueText) {
                $keptKeys[] = $key;
            }
        }

        return [
            FixFile::KEY_STABLE_KEY => $question->getStableKey(),
            FixFile::KEY_QUESTION => $question->getText(),
            FixFile::KEY_STATUS => $fix->getStatus()->value,
            FixFile::KEY_CORRECT_ANSWERS => $correctAnswers,
            FixFile::KEY_CORRECT_KEYS => $keptKeys,
            FixFile::KEY_NOTE => $fix->getNote(),
            FixFile::KEY_DOC_URL => $fix->getDocUrl(),
            FixFile::KEY_BASED_ON_HASH => $fix->getBasedOnHash(),
            FixFile::KEY_UPDATED_AT => $utcUpdatedAt->format(DateTimeInterface::ATOM),
        ];
    }
}
