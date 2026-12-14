<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\DbValue;
use App\Entity\User;
use App\Enum\AttemptMode;
use App\Enum\AttemptStatus;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Enum\FixStatus;
use App\Stats\AnswerEvent;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Read-only SQL for the stats page and the weak list of one user and one certification. It counts only scored items
 * of the user's closed (finished or expired) attempts of that certification (docs/user-guide.md has the counting rules).
 */
final readonly class StatsRepository
{
    private const string PARAM_CERTIFICATION = 'certification';

    private const string PARAM_CLOSED = 'closed';

    private const string PARAM_EXAM_MODE = 'examMode';

    private const string PARAM_TOPICS = 'topics';

    private const string PARAM_UNSCORED_FIXES = 'unscoredFixes';

    private const string PARAM_USER = 'userId';

    private const array CLOSED_STATUSES = [AttemptStatus::Finished, AttemptStatus::Expired];

    /** Fixes that stop a question from counting, so that the question leaves the coverage pool; a stale fix does too. */
    private const array UNSCORED_FIX_STATUSES = [FixStatus::Disputed, FixStatus::Excluded];

    private const string SCORED_ITEMS = 'FROM attempt_item i JOIN attempt a ON a.id = i.attempt_id JOIN question q ON q.id = i.question_id WHERE a.user_id = :' . self::PARAM_USER . ' AND a.certification = :' . self::PARAM_CERTIFICATION . ' AND q.exam_topic IN (:' . self::PARAM_TOPICS . ') AND a.status IN (:' . self::PARAM_CLOSED . ') AND i.was_scored = 1';

    private const string CORRECT_SUM = 'SUM(CASE WHEN i.is_correct = 1 THEN 1 ELSE 0 END) AS correct';

    /** The minute of the UTC text: every time zone offset is whole minutes, so PHP can still group by local week. */
    private const string TOPIC_MINUTE_SQL = 'SELECT q.exam_topic AS topic, substr(COALESCE(i.answered_at, a.finished_at), 1, 16) AS minute, COUNT(*) AS total, ' . self::CORRECT_SUM . ' ' . self::SCORED_ITEMS . ' GROUP BY topic, minute ORDER BY minute, topic';

    private const string BANK_CATEGORY_SQL = 'SELECT q.bank AS bank, q.category AS category, COUNT(*) AS total, ' . self::CORRECT_SUM . ' ' . self::SCORED_ITEMS . ' GROUP BY bank, category ORDER BY bank, category';

    /** Groups by domain too: a category name is free text, so two domains of a private pack may share one. */
    private const string TOPIC_CATEGORY_SQL = 'SELECT q.exam_topic AS topic, q.category AS category, COUNT(*) AS total, ' . self::CORRECT_SUM . ' ' . self::SCORED_ITEMS . ' GROUP BY topic, category ORDER BY topic, category';

    /** The correct keys the item was graded against decide single or multi, so that an owner's override counts. */
    private const string ANSWER_KIND_SQL = 'SELECT CASE WHEN json_array_length(i.correct_keys_at_grading) > 1 THEN 1 ELSE 0 END AS is_multi, COUNT(*) AS total, ' . self::CORRECT_SUM . ' ' . self::SCORED_ITEMS . ' GROUP BY is_multi ORDER BY is_multi';

    private const string EXAM_SCORE_SQL = 'SELECT id, finished_at, scored_count, correct_count FROM attempt WHERE user_id = :' . self::PARAM_USER . ' AND certification = :' . self::PARAM_CERTIFICATION . ' AND mode = :' . self::PARAM_EXAM_MODE . ' AND status IN (:' . self::PARAM_CLOSED . ') AND scored_count > 0 ORDER BY finished_at, id';

    private const string SEEN_SUBQUERY = 'SELECT i.question_id FROM attempt_item i JOIN attempt a ON a.id = i.attempt_id WHERE a.user_id = :' . self::PARAM_USER . ' AND a.certification = :' . self::PARAM_CERTIFICATION . ' AND a.status IN (:' . self::PARAM_CLOSED . ') AND i.was_scored = 1 AND i.answered_at IS NOT NULL';

    private const string SEEN_IDS_SQL = 'SELECT DISTINCT s.question_id FROM (' . self::SEEN_SUBQUERY . ') s ORDER BY s.question_id';

    private const string COVERAGE_SQL = 'SELECT q.exam_topic AS topic, COUNT(*) AS pool, SUM(CASE WHEN q.id IN (' . self::SEEN_SUBQUERY . ') THEN 1 ELSE 0 END) AS seen FROM question q LEFT JOIN question_fix f ON f.question_id = q.id WHERE q.retired_at IS NULL AND q.exam_topic IN (:' . self::PARAM_TOPICS . ') AND (f.id IS NULL OR (f.status NOT IN (:' . self::PARAM_UNSCORED_FIXES . ') AND f.based_on_hash = q.content_hash)) GROUP BY topic ORDER BY topic';

    /** Only an item with stored keys ("I don't know" stores an empty list): an unanswered exam item tells nothing about knowledge. */
    private const string ANSWER_EVENT_SQL = 'SELECT i.question_id, i.is_correct, i.answered_at AS answered_at, q.exam_topic AS topic, CASE WHEN q.retired_at IS NULL THEN 0 ELSE 1 END AS is_retired ' . self::SCORED_ITEMS . ' AND i.selected_keys IS NOT NULL ORDER BY answered_at, i.id';

    /**
     * Takes the DBAL connection.
     *
     * @param Connection $connection
     */
    public function __construct(private Connection $connection)
    {
    }

    /**
     * Returns the scored items per exam topic and UTC minute ("Y-m-d H:i").
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return list<array{topic: string, minute: string, total: int, correct: int}>
     */
    public function topicMinuteTotals(User $user, Certification $certification): array
    {
        $result = [];
        $rows = $this->fetchScored(self::TOPIC_MINUTE_SQL, $user, $certification);

        foreach ($rows as $row) {
            $result[] = [
                'topic' => DbValue::toString($row['topic']),
                'minute' => DbValue::toString($row['minute']),
                'total' => DbValue::toInt($row['total']),
                'correct' => DbValue::toInt($row['correct']),
            ];
        }

        return $result;
    }

    /**
     * Returns the scored items per bank and raw category, the public bank first.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return list<array{bank: string, category: string, total: int, correct: int}>
     */
    public function bankCategoryTotals(User $user, Certification $certification): array
    {
        $result = [];
        $rows = $this->fetchScored(self::BANK_CATEGORY_SQL, $user, $certification);

        foreach ($rows as $row) {
            $result[] = [
                'bank' => DbValue::toString($row['bank']),
                'category' => DbValue::toString($row['category']),
                'total' => DbValue::toInt($row['total']),
                'correct' => DbValue::toInt($row['correct']),
            ];
        }

        return $result;
    }

    /**
     * Returns the scored items per domain and raw category over every bank.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return list<array{topic: string, category: string, total: int, correct: int}>
     */
    public function topicCategoryTotals(User $user, Certification $certification): array
    {
        $result = [];
        $rows = $this->fetchScored(self::TOPIC_CATEGORY_SQL, $user, $certification);

        foreach ($rows as $row) {
            $result[] = [
                'topic' => DbValue::toString($row['topic']),
                'category' => DbValue::toString($row['category']),
                'total' => DbValue::toInt($row['total']),
                'correct' => DbValue::toInt($row['correct']),
            ];
        }

        return $result;
    }

    /**
     * Returns the scored items of single-answer and of multi-answer questions.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return list<array{is_multi: bool, total: int, correct: int}>
     */
    public function answerKindTotals(User $user, Certification $certification): array
    {
        $result = [];
        $rows = $this->fetchScored(self::ANSWER_KIND_SQL, $user, $certification);

        foreach ($rows as $row) {
            $result[] = [
                'is_multi' => (1 === DbValue::toInt($row['is_multi'])),
                'total' => DbValue::toInt($row['total']),
                'correct' => DbValue::toInt($row['correct']),
            ];
        }

        return $result;
    }

    /**
     * Returns every closed timed exam with a scored item, oldest first.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return list<array{id: int, finished_at: string, scored: int, correct: int}>
     */
    public function timedExamScores(User $user, Certification $certification): array
    {
        $result = [];
        $closedValues = $this->closedStatusValues();
        $userId = $user->getId();
        $rows = $this->connection->fetchAllAssociative(
            self::EXAM_SCORE_SQL,
            [
                self::PARAM_USER => $userId,
                self::PARAM_CERTIFICATION => $certification->value,
                self::PARAM_EXAM_MODE => AttemptMode::TimedExam->value,
                self::PARAM_CLOSED => $closedValues,
            ],
            [self::PARAM_CLOSED => ArrayParameterType::STRING],
        );

        foreach ($rows as $row) {
            $result[] = [
                'id' => DbValue::toInt($row['id']),
                'finished_at' => DbValue::toString($row['finished_at']),
                'scored' => DbValue::toInt($row['scored_count']),
                'correct' => DbValue::toInt($row['correct_count']),
            ];
        }

        return $result;
    }

    /**
     * Returns per exam topic of the certification the live questions that can count (no fix, or a current one that is
     * not disputed or excluded) and how many of them hold a scored answer of a closed attempt.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return list<array{topic: string, pool: int, seen: int}>
     */
    public function topicCoverage(User $user, Certification $certification): array
    {
        $result = [];
        $closedValues = $this->closedStatusValues();
        $unscoredValues = array_map(static fn (FixStatus $status): string => $status->value, self::UNSCORED_FIX_STATUSES);
        $topicValues = $this->topicValues($certification);
        $userId = $user->getId();
        $rows = $this->connection->fetchAllAssociative(
            self::COVERAGE_SQL,
            [
                self::PARAM_USER => $userId,
                self::PARAM_CERTIFICATION => $certification->value,
                self::PARAM_CLOSED => $closedValues,
                self::PARAM_TOPICS => $topicValues,
                self::PARAM_UNSCORED_FIXES => $unscoredValues,
            ],
            [
                self::PARAM_CLOSED => ArrayParameterType::STRING,
                self::PARAM_TOPICS => ArrayParameterType::STRING,
                self::PARAM_UNSCORED_FIXES => ArrayParameterType::STRING,
            ],
        );

        foreach ($rows as $row) {
            $result[] = [
                'topic' => DbValue::toString($row['topic']),
                'pool' => DbValue::toInt($row['pool']),
                'seen' => DbValue::toInt($row['seen']),
            ];
        }

        return $result;
    }

    /**
     * Returns the ids of the questions with a scored answer of a closed attempt of the certification, lowest first.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return list<int>
     */
    public function seenQuestionIds(User $user, Certification $certification): array
    {
        $result = [];
        $closedValues = $this->closedStatusValues();
        $userId = $user->getId();
        $ids = $this->connection->fetchFirstColumn(
            self::SEEN_IDS_SQL,
            [
                self::PARAM_USER => $userId,
                self::PARAM_CERTIFICATION => $certification->value,
                self::PARAM_CLOSED => $closedValues,
            ],
            [self::PARAM_CLOSED => ArrayParameterType::STRING],
        );

        foreach ($ids as $id) {
            $result[] = DbValue::toInt($id);
        }

        return $result;
    }

    /**
     * Returns every scored, answered item of a closed attempt in answer order, for the weak-spot, review and readiness
     * rules; an item the user never answered is left out.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return list<AnswerEvent>
     */
    public function answerEvents(User $user, Certification $certification): array
    {
        $result = [];
        $rows = $this->fetchScored(self::ANSWER_EVENT_SQL, $user, $certification);

        foreach ($rows as $row) {
            $questionId = DbValue::toInt($row['question_id']);
            $isCorrect = (1 === DbValue::toInt($row['is_correct']));
            $answeredAt = DbValue::toString($row['answered_at']);
            $topicValue = DbValue::toString($row['topic']);
            $topic = ExamTopic::tryFrom($topicValue);
            $isRetired = (1 === DbValue::toInt($row['is_retired']));
            $result[] = new AnswerEvent($questionId, $isCorrect, $answeredAt, $topic, $isRetired);
        }

        return $result;
    }

    /**
     * Runs a query over the scored items of the user's closed attempts of the certification, on its domains only.
     *
     * @param string $sql
     * @param User $user
     * @param Certification $certification
     *
     * @return list<array<string, mixed>>
     */
    private function fetchScored(string $sql, User $user, Certification $certification): array
    {
        $closedValues = $this->closedStatusValues();
        $topicValues = $this->topicValues($certification);
        $userId = $user->getId();

        return $this->connection->fetchAllAssociative(
            $sql,
            [
                self::PARAM_USER => $userId,
                self::PARAM_CERTIFICATION => $certification->value,
                self::PARAM_TOPICS => $topicValues,
                self::PARAM_CLOSED => $closedValues,
            ],
            [self::PARAM_TOPICS => ArrayParameterType::STRING, self::PARAM_CLOSED => ArrayParameterType::STRING],
        );
    }

    /**
     * Returns the stored values of the certification's domains.
     *
     * @param Certification $certification
     *
     * @return list<string>
     */
    private function topicValues(Certification $certification): array
    {
        $topics = ExamTopic::of($certification);

        return array_map(static fn (ExamTopic $topic): string => $topic->value, $topics);
    }

    /**
     * Returns the stored values of the closed statuses.
     *
     * @return list<string>
     */
    private function closedStatusValues(): array
    {
        return array_map(static fn (AttemptStatus $status): string => $status->value, self::CLOSED_STATUSES);
    }
}
