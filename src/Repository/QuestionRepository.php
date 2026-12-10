<?php

declare(strict_types=1);

namespace App\Repository;

use App\Doctrine\DbValue;
use App\Entity\Question;
use App\Entity\QuestionCheck;
use App\Entity\QuestionFix;
use App\Enum\Certification;
use App\Enum\CheckFilter;
use App\Enum\CheckVerdict;
use App\Enum\ExamTopic;
use App\Enum\FixFilter;
use App\Enum\FixStatus;
use App\Enum\Pack;
use App\Enum\TrustBand;
use App\Fix\QuestionFilter;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use LogicException;
use SortDirection;

/**
 * Loads Question rows.
 *
 * @extends ServiceEntityRepository<Question>
 */
final class QuestionRepository extends ServiceEntityRepository
{
    private const string ALIAS = 'q';

    private const string FIX_ALIAS = 'f';

    private const string FIX_JOIN = 'f.question = q';

    private const string NOT_RETIRED = 'q.retiredAt IS NULL';

    private const string ORDER_FIELD = self::ALIAS . '.id';

    private const string PARAM_EXCLUDED = 'excluded';

    private const string NOT_EXCLUDED = 'f.id IS NULL OR f.status <> :' . self::PARAM_EXCLUDED;

    private const string COUNT_SELECT = 'COUNT(q.id)';

    private const string PARAM_BANK = 'bank';

    private const string PARAM_TOPIC = 'topic';

    private const string PARAM_RELEVANCE = 'relevance';

    private const string PARAM_FIX_STATUS = 'fixStatus';

    private const string PARAM_SEARCH = 'search';

    private const string PARAM_IDS = 'ids';

    private const string BY_IDS = 'q.id IN (:' . self::PARAM_IDS . ')';

    private const string BY_BANK = 'q.bank = :' . self::PARAM_BANK;

    private const string BY_TOPIC = 'q.examTopic = :' . self::PARAM_TOPIC;

    private const string PARAM_TOPICS = 'topics';

    private const string BY_TOPICS = 'q.examTopic IN (:' . self::PARAM_TOPICS . ')';

    private const string BY_RELEVANCE = 'q.relevance = :' . self::PARAM_RELEVANCE;

    private const string WITHOUT_FIX = 'f.id IS NULL';

    private const string WITH_FIX = 'f.id IS NOT NULL';

    private const string BY_FIX_STATUS = 'f.status = :' . self::PARAM_FIX_STATUS;

    private const string WITH_STALE_FIX = 'f.id IS NOT NULL AND f.basedOnHash <> q.contentHash';

    private const string CHECK_ALIAS = 'c';

    /** Only a current check joins: a check of another content hash is outdated. */
    private const string CURRENT_CHECK_JOIN = 'c.question = q AND c.contentHash = q.contentHash';

    private const string TRUST_FIELD = self::CHECK_ALIAS . '.trust';

    private const string PARAM_CHECK_VERDICT = 'checkVerdict';

    private const string PARAM_LOW_TRUST = 'lowTrust';

    private const string BY_CHECK_VERDICT = 'c.verdict = :' . self::PARAM_CHECK_VERDICT;

    private const string WITH_LOW_TRUST = 'c.trust < :' . self::PARAM_LOW_TRUST;

    private const string FLAGGED_WITHOUT_FIX = '(c.verdict <> :' . self::PARAM_CHECK_VERDICT . ' OR c.trust < :' . self::PARAM_LOW_TRUST . ') AND f.id IS NULL';

    private const string PARAM_CHECK_CORRECT = 'checkCorrect';

    private const string PARAM_HIGH_TRUST = 'highTrust';

    private const string PARAM_OVERRIDDEN = 'overridden';

    /** No current check, a check that trusts the marked answer, or a current override: a human's answer beats a doubt. */
    private const string NOT_DOUBTED = 'c.id IS NULL OR (c.verdict = :' . self::PARAM_CHECK_CORRECT . ' AND c.trust >= :' . self::PARAM_HIGH_TRUST . ') OR (f.status = :' . self::PARAM_OVERRIDDEN . ' AND f.basedOnHash = q.contentHash)';

    private const string LIKE_ESCAPE = '!';

    /** The search escapes LIKE's wildcards with LIKE_ESCAPE, so that "%" and "_" match themselves. */
    private const string BY_SEARCH = '(q.text LIKE :' . self::PARAM_SEARCH . " ESCAPE '" . self::LIKE_ESCAPE . "' OR q.stableKey LIKE :" . self::PARAM_SEARCH . " ESCAPE '" . self::LIKE_ESCAPE . "')";

    private const string LIKE_ANY = '%';

    private const array LIKE_SPECIALS = ['!', '%', '_'];

    /**
     * Binds the repository to its entity.
     *
     * @param ManagerRegistry $registry
     */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Question::class);
    }

    /**
     * Returns every row of the pack's bank, retired ones included, keyed by stable key.
     *
     * @param Pack $pack
     *
     * @return array<string, Question>
     */
    public function findByPackKeyed(Pack $pack): array
    {
        $result = [];
        $bank = $pack->bank();
        $questions = $this->findBy(['bank' => $bank]);

        foreach ($questions as $question) {
            $stableKey = $question->getStableKey();
            $result[$stableKey] = $question;
        }

        return $result;
    }

    /**
     * Returns the questions with the given stable keys, retired ones included, keyed by stable key.
     *
     * @param list<string> $stableKeys
     *
     * @return array<string, Question>
     */
    public function findByStableKeysKeyed(array $stableKeys): array
    {
        $result = [];
        $questions = [];

        if ([] !== $stableKeys) {
            $questions = $this->findBy(['stableKey' => $stableKeys]);
        }

        foreach ($questions as $question) {
            $stableKey = $question->getStableKey();
            $result[$stableKey] = $question;
        }

        return $result;
    }

    /**
     * Returns one page of the questions browser, by id; with a check filter, the lowest trust comes first.
     *
     * @param QuestionFilter $filter
     * @param int $pageSize
     *
     * @return list<Question>
     */
    public function findBrowserPage(QuestionFilter $filter, int $pageSize): array
    {
        $builder = $this->browserQuery($filter);
        $firstResult = ($filter->page - 1) * $pageSize;

        if (null !== $filter->check) {
            $builder->addOrderBy(self::TRUST_FIELD, SortDirection::Ascending);
        }

        $builder->addOrderBy(self::ORDER_FIELD, SortDirection::Ascending);
        $builder->setFirstResult($firstResult);
        $builder->setMaxResults($pageSize);

        return $builder->getQuery()->getResult();
    }

    /**
     * Counts the questions the browser's filters match, on every page.
     *
     * @param QuestionFilter $filter
     *
     * @return int
     */
    public function countBrowser(QuestionFilter $filter): int
    {
        $builder = $this->browserQuery($filter);
        $builder->select(self::COUNT_SELECT);
        $count = $builder->getQuery()->getSingleScalarResult();

        return (int)$count;
    }

    /**
     * Returns the certification's live questions a quiz may draw from, by id; an excluded question never comes back,
     * and a question the answer check doubts only when the pool keeps the doubted ones.
     *
     * @param bool $skipsDoubted leave out a current check with another verdict than correct or a trust below high
     * @param Certification $certification
     * @param list<ExamTopic> $topics the only exam domains; every domain of the certification when empty
     *
     * @return list<Question>
     */
    public function findPool(bool $skipsDoubted, Certification $certification, array $topics = []): array
    {
        $topicValues = $this->poolTopicValues($certification, $topics);
        $builder = $this->createQueryBuilder(self::ALIAS);
        $builder->leftJoin(QuestionFix::class, self::FIX_ALIAS, Join::ON, self::FIX_JOIN);
        $builder->andWhere(self::NOT_RETIRED);
        $builder->andWhere(self::NOT_EXCLUDED);
        $builder->setParameter(self::PARAM_EXCLUDED, FixStatus::Excluded->value);
        $builder->andWhere(self::BY_TOPICS);
        $builder->setParameter(self::PARAM_TOPICS, $topicValues);
        $builder->orderBy(self::ORDER_FIELD, SortDirection::Ascending);

        if ($skipsDoubted) {
            $this->leaveOutDoubted($builder);
        }

        return $builder->getQuery()->getResult();
    }

    /**
     * Returns those of the given ids whose question is live and may still be asked (no excluded fix), lowest first.
     *
     * @param list<int> $questionIds
     *
     * @return list<int>
     */
    public function findAskableIds(array $questionIds): array
    {
        $result = [];
        $ids = [];

        if ([] !== $questionIds) {
            $builder = $this->createQueryBuilder(self::ALIAS);
            $builder->select(self::ORDER_FIELD);
            $builder->leftJoin(QuestionFix::class, self::FIX_ALIAS, Join::ON, self::FIX_JOIN);
            $builder->andWhere(self::NOT_RETIRED);
            $builder->andWhere(self::NOT_EXCLUDED);
            $builder->andWhere(self::BY_IDS);
            $builder->setParameter(self::PARAM_EXCLUDED, FixStatus::Excluded->value);
            $builder->setParameter(self::PARAM_IDS, $questionIds);
            $builder->orderBy(self::ORDER_FIELD, SortDirection::Ascending);
            $ids = $builder->getQuery()->getSingleColumnResult();
        }

        foreach ($ids as $id) {
            $result[] = DbValue::toInt($id);
        }

        return $result;
    }

    /**
     * Returns the live questions with the given ids that a quiz may still ask (no excluded fix), keyed by id.
     *
     * @param list<int> $questionIds
     *
     * @return array<int, Question>
     */
    public function findAskableByIds(array $questionIds): array
    {
        $result = [];
        $questions = [];

        if ([] !== $questionIds) {
            $builder = $this->createQueryBuilder(self::ALIAS);
            $builder->leftJoin(QuestionFix::class, self::FIX_ALIAS, Join::ON, self::FIX_JOIN);
            $builder->andWhere(self::NOT_RETIRED);
            $builder->andWhere(self::NOT_EXCLUDED);
            $builder->andWhere(self::BY_IDS);
            $builder->setParameter(self::PARAM_EXCLUDED, FixStatus::Excluded->value);
            $builder->setParameter(self::PARAM_IDS, $questionIds);
            $builder->orderBy(self::ORDER_FIELD, SortDirection::Ascending);
            $questions = $builder->getQuery()->getResult();
        }

        foreach ($questions as $question) {
            $questionId = (int)$question->getId();
            $result[$questionId] = $question;
        }

        return $result;
    }

    /**
     * Builds the browser's query over the questions of the filter's certification and their fixes from the filters.
     *
     * @param QuestionFilter $filter
     *
     * @return QueryBuilder
     */
    private function browserQuery(QuestionFilter $filter): QueryBuilder
    {
        $result = $this->createQueryBuilder(self::ALIAS);
        $certificationTopics = ExamTopic::of($filter->certification);
        $topicValues = $this->topicValues($certificationTopics);
        $result->leftJoin(QuestionFix::class, self::FIX_ALIAS, Join::ON, self::FIX_JOIN);
        $result->andWhere(self::BY_TOPICS)->setParameter(self::PARAM_TOPICS, $topicValues);

        if (false === $filter->includesRetired) {
            $result->andWhere(self::NOT_RETIRED);
        }

        if (null !== $filter->bank) {
            $result->andWhere(self::BY_BANK)->setParameter(self::PARAM_BANK, $filter->bank->value);
        }

        if (null !== $filter->topic) {
            $result->andWhere(self::BY_TOPIC)->setParameter(self::PARAM_TOPIC, $filter->topic->value);
        }

        if (null !== $filter->relevance) {
            $result->andWhere(self::BY_RELEVANCE)->setParameter(self::PARAM_RELEVANCE, $filter->relevance->value);
        }

        if (null !== $filter->fix) {
            $this->filterByFix($result, $filter->fix);
        }

        if (null !== $filter->check) {
            $this->filterByCheck($result, $filter->check);
        }

        if ('' !== $filter->search) {
            $pattern = $this->likePattern($filter->search);
            $result->andWhere(self::BY_SEARCH)->setParameter(self::PARAM_SEARCH, $pattern);
        }

        return $result;
    }

    /**
     * Returns the stored values of the exam topics.
     *
     * @param list<ExamTopic> $topics
     *
     * @return list<string>
     */
    private function topicValues(array $topics): array
    {
        return array_map(static fn (ExamTopic $topic): string => $topic->value, $topics);
    }

    /**
     * Adds the fix filter: no fix, any fix, one status, or a stale fix.
     *
     * @param QueryBuilder $builder
     * @param FixFilter $fix
     *
     * @return void
     */
    private function filterByFix(QueryBuilder $builder, FixFilter $fix): void
    {
        $status = $fix->status();
        $condition = match ($fix) {
            FixFilter::None => self::WITHOUT_FIX,
            FixFilter::Any => self::WITH_FIX,
            FixFilter::Stale => self::WITH_STALE_FIX,
            FixFilter::Disputed, FixFilter::Overridden, FixFilter::Excluded => self::BY_FIX_STATUS,
        };
        $builder->andWhere($condition);

        if (null !== $status) {
            $builder->setParameter(self::PARAM_FIX_STATUS, $status->value);
        }
    }

    /**
     * Joins the current answer checks and adds the check filter: a verdict, a low trust, or either without a fix.
     *
     * @param QueryBuilder $builder
     * @param CheckFilter $check
     *
     * @return void
     */
    private function filterByCheck(QueryBuilder $builder, CheckFilter $check): void
    {
        $condition = match ($check) {
            CheckFilter::Wrong, CheckFilter::Unsure => self::BY_CHECK_VERDICT,
            CheckFilter::LowTrust => self::WITH_LOW_TRUST,
            CheckFilter::Open => self::FLAGGED_WITHOUT_FIX,
        };
        $parameters = $this->checkParameters($check);
        $builder->innerJoin(QuestionCheck::class, self::CHECK_ALIAS, Join::ON, self::CURRENT_CHECK_JOIN);
        $builder->andWhere($condition);

        foreach ($parameters as $name => $value) {
            $builder->setParameter($name, $value);
        }
    }

    /**
     * Returns the parameters of the check filter's condition; "open" compares against the correct verdict.
     *
     * @param CheckFilter $check
     *
     * @return array<string, string|int>
     */
    private function checkParameters(CheckFilter $check): array
    {
        $verdict = $check->verdict() ?? CheckVerdict::Correct;
        $verdictParameter = [self::PARAM_CHECK_VERDICT => $verdict->value];
        $trustParameter = [self::PARAM_LOW_TRUST => TrustBand::MEDIUM_FROM];

        return match ($check) {
            CheckFilter::Wrong, CheckFilter::Unsure => $verdictParameter,
            CheckFilter::LowTrust => $trustParameter,
            CheckFilter::Open => $verdictParameter + $trustParameter,
        };
    }

    /**
     * Returns the LIKE pattern that finds the search text anywhere, with its wildcards escaped.
     *
     * @param string $search
     *
     * @return string
     */
    private function likePattern(string $search): string
    {
        $escapes = array_map(static fn (string $special): string => self::LIKE_ESCAPE . $special, self::LIKE_SPECIALS);
        $escaped = str_replace(self::LIKE_SPECIALS, $escapes, $search);

        return self::LIKE_ANY . $escaped . self::LIKE_ANY;
    }

    /**
     * Returns the values of the domains a pool takes: the given ones, else every domain of the certification; a
     * domain of another certification is a caller's mistake.
     *
     * @param Certification $certification
     * @param list<ExamTopic> $topics
     *
     * @return list<string>
     */
    private function poolTopicValues(Certification $certification, array $topics): array
    {
        $poolTopics = $topics;

        if ([] === $poolTopics) {
            $poolTopics = ExamTopic::of($certification);
        }

        foreach ($poolTopics as $topic) {
            if ($certification !== $topic->certification()) {
                throw new LogicException("The exam topic \"{$topic->value}\" is not a domain of {$certification->code()}.");
            }
        }

        return $this->topicValues($poolTopics);
    }

    /**
     * Joins the current answer checks to a query that joins the fixes, and keeps only the questions no check doubts.
     *
     * @param QueryBuilder $builder
     *
     * @return void
     */
    private function leaveOutDoubted(QueryBuilder $builder): void
    {
        $builder->leftJoin(QuestionCheck::class, self::CHECK_ALIAS, Join::ON, self::CURRENT_CHECK_JOIN);
        $builder->andWhere(self::NOT_DOUBTED);
        $builder->setParameter(self::PARAM_CHECK_CORRECT, CheckVerdict::Correct->value);
        $builder->setParameter(self::PARAM_HIGH_TRUST, TrustBand::HIGH_FROM);
        $builder->setParameter(self::PARAM_OVERRIDDEN, FixStatus::Overridden->value);
    }
}
