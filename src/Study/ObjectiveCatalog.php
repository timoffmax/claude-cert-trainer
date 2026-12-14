<?php

declare(strict_types=1);

namespace App\Study;

use App\Entity\Question;
use App\Entity\QuestionFix;
use App\Entity\User;
use App\Enum\AttemptMode;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Repository\QuestionFixRepository;
use App\Repository\QuestionRepository;
use App\Repository\StatsRepository;
use App\Stats\Accuracy;

/**
 * Lists the categories of the selected certification per domain (a name two domains share is one row in each) with
 * the user's coverage, accuracy and doc links, and finds one row's questions for a practice.
 */
final readonly class ObjectiveCatalog
{
    private const string KEY_SEPARATOR = "\0";

    /** The line breaks a name may hold; a browser posts each one of a form value as CRLF. */
    private const array LINE_BREAKS = ["\r\n", "\r"];

    private const string LINE_BREAK = "\n";

    /**
     * Takes the repositories of the questions, their fixes and the user's scored answers.
     *
     * @param QuestionRepository $questionRepository
     * @param QuestionFixRepository $questionFixRepository
     * @param StatsRepository $statsRepository
     */
    public function __construct(
        private QuestionRepository $questionRepository,
        private QuestionFixRepository $questionFixRepository,
        private StatsRepository $statsRepository,
    ) {
    }

    /**
     * Returns the domains of the certification that hold a live question, in the order of the exam guide.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return list<ObjectiveDomain>
     */
    public function domains(User $user, Certification $certification): array
    {
        $result = [];
        $questions = $this->questionRepository->findPool(skipsDoubted: false, certification: $certification);
        $questionIds = $this->idsOf($questions);
        $fixes = $this->questionFixRepository->findByQuestionIds($questionIds);
        $docUrls = $this->docUrls($questions, $fixes);
        $scorable = $this->scorableIds($questions, $fixes);
        $seenIds = $this->statsRepository->seenQuestionIds($user, $certification);
        $seen = array_flip($seenIds);
        $accuracies = $this->accuracies($user, $certification);
        $groups = $this->groups($questions);
        $topics = $certification->topics();

        foreach ($topics as $topic) {
            $categories = $groups[$topic->value] ?? [];
            $rows = $this->rows($topic, $categories, $docUrls, $scorable, $seen, $accuracies);

            if ([] !== $rows) {
                $result[] = new ObjectiveDomain($topic, $rows);
            }
        }

        return $result;
    }

    /**
     * Returns the questions of the named category of the domain that a training run may ask, keyed by id; none for an
     * unknown name.
     *
     * @param ExamTopic $topic a domain of the selected certification
     * @param string $name
     *
     * @return array<int, Question>
     */
    public function practiceQuestions(ExamTopic $topic, string $name): array
    {
        $result = [];
        $skipsDoubted = AttemptMode::Training->skipsDoubtedByDefault();
        $certification = $topic->certification();
        $topics = [$topic];
        $questions = $this->questionRepository->findPool(
            skipsDoubted: $skipsDoubted,
            certification: $certification,
            topics: $topics,
        );
        $wantedName = $this->comparableName($name);

        foreach ($questions as $question) {
            $category = $question->getCategory();
            $categoryName = $this->comparableName($category);

            if ($wantedName === $categoryName) {
                $questionId = (int)$question->getId();
                $result[$questionId] = $question;
            }
        }

        return $result;
    }

    /**
     * Returns the name with each line break as LF, so that a posted name matches the stored one.
     *
     * @param string $name
     *
     * @return string
     */
    private function comparableName(string $name): string
    {
        return str_replace(self::LINE_BREAKS, self::LINE_BREAK, $name);
    }

    /**
     * Returns the usable documentation link of each question by id: the fix's link before the bank's, as the feedback
     * page shows it.
     *
     * @param list<Question> $questions
     * @param array<int, QuestionFix> $fixes by question id
     *
     * @return array<int, string>
     */
    private function docUrls(array $questions, array $fixes): array
    {
        $result = [];

        foreach ($questions as $question) {
            $questionId = (int)$question->getId();
            $fix = $fixes[$questionId] ?? null;
            $fixDocUrl = $fix?->getDocUrl();
            $url = $fixDocUrl ?? $question->getDocUrl();
            $isUsable = ((null !== $url) && (1 === preg_match(QuestionFix::DOC_URL_PATTERN, $url)));

            if ($isUsable) {
                $result[$questionId] = $url;
            }
        }

        return $result;
    }

    /**
     * Returns the ids of the questions in their order.
     *
     * @param list<Question> $questions
     *
     * @return list<int>
     */
    private function idsOf(array $questions): array
    {
        $result = [];

        foreach ($questions as $question) {
            $result[] = (int)$question->getId();
        }

        return $result;
    }

    /**
     * Returns the ids of the questions an answer can count for, as keys: no fix, or a current override; the coverage
     * of the stats page counts the same ones.
     *
     * @param list<Question> $questions
     * @param array<int, QuestionFix> $fixes by question id
     *
     * @return array<int, true>
     */
    private function scorableIds(array $questions, array $fixes): array
    {
        $result = [];

        foreach ($questions as $question) {
            $questionId = (int)$question->getId();
            $fix = $fixes[$questionId] ?? null;
            $isScorable = ((null === $fix) || $fix->replacesBankAnswers());

            if ($isScorable) {
                $result[$questionId] = true;
            }
        }

        return $result;
    }

    /**
     * Returns the user's scored answers by domain and category key.
     *
     * @param User $user
     * @param Certification $certification
     *
     * @return array<string, Accuracy>
     */
    private function accuracies(User $user, Certification $certification): array
    {
        $result = [];
        $rows = $this->statsRepository->topicCategoryTotals($user, $certification);

        foreach ($rows as $row) {
            $key = $this->key($row['topic'], $row['category']);
            $result[$key] = new Accuracy($row['total'], $row['correct']);
        }

        return $result;
    }

    /**
     * Returns the key of one category of one domain.
     *
     * @param string $topicValue
     * @param string $category
     *
     * @return string
     */
    private function key(string $topicValue, string $category): string
    {
        $separator = self::KEY_SEPARATOR;

        return "{$topicValue}{$separator}{$category}";
    }

    /**
     * Groups the questions by domain value and category name.
     *
     * @param list<Question> $questions
     *
     * @return array<string, array<array-key, non-empty-list<Question>>> a numeric name reads back as an int key
     */
    private function groups(array $questions): array
    {
        $result = [];

        foreach ($questions as $question) {
            $topic = $question->getExamTopic();
            $category = $question->getCategory();
            $result[$topic->value][$category][] = $question;
        }

        return $result;
    }

    /**
     * Returns the rows of one domain's categories in natural order of their names ("1.2" before "1.10").
     *
     * @param ExamTopic $topic
     * @param array<array-key, non-empty-list<Question>> $categories
     * @param array<int, string> $docUrls
     * @param array<int, true> $scorable the ids of the questions an answer can count for, as keys
     * @param array<int, int> $seen the seen question ids as keys
     * @param array<string, Accuracy> $accuracies
     *
     * @return list<ObjectiveRow>
     */
    private function rows(
        ExamTopic $topic,
        array $categories,
        array $docUrls,
        array $scorable,
        array $seen,
        array $accuracies,
    ): array {
        $result = [];
        $compareNames = $this->compareNames(...);
        uksort($categories, $compareNames);

        foreach ($categories as $questions) {
            $firstQuestion = $questions[0];
            $categoryName = $firstQuestion->getCategory();
            $questionIds = $this->idsOf($questions);
            $questionIdKeys = array_flip($questionIds);
            $scorableIds = array_intersect_key($questionIdKeys, $scorable);
            $seenIds = array_intersect_key($scorableIds, $seen);
            $key = $this->key($topic->value, $categoryName);
            $accuracy = $accuracies[$key] ?? new Accuracy();
            $docLinks = $this->docLinks($questionIds, $docUrls);
            $questionCount = count($scorableIds);
            $seenCount = count($seenIds);
            $result[] = new ObjectiveRow($topic, $categoryName, $questionCount, $seenCount, $accuracy, $docLinks);
        }

        return $result;
    }

    /**
     * Orders two category names naturally; a numeric name comes as an int key.
     *
     * @param int|string $left
     * @param int|string $right
     *
     * @return int
     */
    private function compareNames(int|string $left, int|string $right): int
    {
        $leftName = (string)$left;
        $rightName = (string)$right;

        return strnatcmp($leftName, $rightName);
    }

    /**
     * Returns the documentation links of the questions, most cited first, then by URL.
     *
     * @param list<int> $questionIds
     * @param array<int, string> $docUrls
     *
     * @return list<DocLinkCount>
     */
    private function docLinks(array $questionIds, array $docUrls): array
    {
        $links = [];

        foreach ($questionIds as $questionId) {
            $url = $docUrls[$questionId] ?? null;

            if (null !== $url) {
                $count = $links[$url]->questionCount ?? 0;
                $links[$url] = new DocLinkCount($url, $count + 1);
            }
        }

        $result = array_values($links);
        $compareLinks = $this->compareLinks(...);
        usort($result, $compareLinks);

        return $result;
    }

    /**
     * Orders two links: the more cited first, then by URL.
     *
     * @param DocLinkCount $left
     * @param DocLinkCount $right
     *
     * @return int
     */
    private function compareLinks(DocLinkCount $left, DocLinkCount $right): int
    {
        $result = $right->questionCount <=> $left->questionCount;

        if (0 === $result) {
            $result = strcmp($left->url, $right->url);
        }

        return $result;
    }
}
