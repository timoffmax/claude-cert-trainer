<?php

declare(strict_types=1);

namespace App\Fix;

use App\Enum\Bank;
use App\Enum\Certification;
use App\Enum\CheckFilter;
use App\Enum\ExamTopic;
use App\Enum\FixFilter;
use App\Enum\Relevance;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * Holds the questions browser's filters from the query string, within one certification; an unknown value reads as
 * "any".
 */
final readonly class QuestionFilter
{
    public const string FIELD_BANK = 'bank';

    public const string FIELD_TOPIC = 'topic';

    public const string FIELD_RELEVANCE = 'relevance';

    public const string FIELD_FIX = 'fix';

    public const string FIELD_CHECK = 'check';

    public const string FIELD_SEARCH = 'q';

    public const string FIELD_RETIRED = 'retired';

    public const string FIELD_PAGE = 'page';

    public const int SEARCH_MAX_LENGTH = 200;

    public const int FIRST_PAGE = 1;

    private const string PAGE_PATTERN = '/^[1-9]\d{0,5}$/';

    /**
     * Takes the filters; an empty search matches every question of the certification.
     *
     * @param Certification $certification the only certification whose questions the browser lists
     * @param Bank|null $bank
     * @param ExamTopic|null $topic
     * @param Relevance|null $relevance
     * @param FixFilter|null $fix
     * @param string $search
     * @param bool $includesRetired
     * @param int $page
     * @param CheckFilter|null $check
     */
    public function __construct(
        public Certification $certification,
        public ?Bank $bank,
        public ?ExamTopic $topic,
        public ?Relevance $relevance,
        public ?FixFilter $fix,
        public string $search,
        public bool $includesRetired,
        public int $page,
        public ?CheckFilter $check = null,
    ) {
    }

    /**
     * Reads the filters from the query string; a bank or a topic of another certification reads as "any".
     *
     * @param InputBag<string> $query
     * @param Certification $certification
     *
     * @return self
     */
    public static function fromQuery(InputBag $query, Certification $certification): self
    {
        $bankValue = $query->getString(self::FIELD_BANK);
        $topicValue = $query->getString(self::FIELD_TOPIC);
        $relevanceValue = $query->getString(self::FIELD_RELEVANCE);
        $fixValue = $query->getString(self::FIELD_FIX);
        $checkValue = $query->getString(self::FIELD_CHECK);
        $searchValue = $query->getString(self::FIELD_SEARCH);
        $trimmedSearch = trim($searchValue);
        $search = mb_substr($trimmedSearch, 0, self::SEARCH_MAX_LENGTH);
        $retiredValue = $query->getString(self::FIELD_RETIRED);
        $retired = filter_var($retiredValue, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        $includesRetired = (true === $retired);
        $pageValue = $query->getString(self::FIELD_PAGE);
        $page = self::FIRST_PAGE;
        $namedBank = Bank::tryFrom($bankValue);
        $banks = $certification->banks();
        $isOwnBank = in_array($namedBank, $banks, strict: true);
        $bank = $isOwnBank ? $namedBank : null;
        $topic = ExamTopic::tryOf($topicValue, $certification);
        $relevance = Relevance::tryFrom($relevanceValue);
        $fix = FixFilter::tryFrom($fixValue);
        $check = CheckFilter::tryFrom($checkValue);

        if (1 === preg_match(self::PAGE_PATTERN, $pageValue)) {
            $page = (int)$pageValue;
        }

        return new self(
            $certification,
            $bank,
            $topic,
            $relevance,
            $fix,
            $search,
            $includesRetired,
            $page,
            $check,
        );
    }

    /**
     * Returns the same filters on another page.
     *
     * @param int $page
     *
     * @return self
     */
    public function onPage(int $page): self
    {
        return new self(
            $this->certification,
            $this->bank,
            $this->topic,
            $this->relevance,
            $this->fix,
            $this->search,
            $this->includesRetired,
            $page,
            $this->check,
        );
    }

    /**
     * Returns the query parameters of these filters, for the pager links; empty filters are left out.
     *
     * @return array<string, string|int>
     */
    public function toQuery(): array
    {
        $result = [
            self::FIELD_BANK => $this->bank?->value,
            self::FIELD_TOPIC => $this->topic?->value,
            self::FIELD_RELEVANCE => $this->relevance?->value,
            self::FIELD_FIX => $this->fix?->value,
            self::FIELD_CHECK => $this->check?->value,
            self::FIELD_SEARCH => $this->search,
            self::FIELD_RETIRED => (int)$this->includesRetired,
            self::FIELD_PAGE => $this->page,
        ];

        return array_filter($result, static fn (string|int|null $value): bool => ((null !== $value) && ('' !== $value) && (0 !== $value)));
    }
}
