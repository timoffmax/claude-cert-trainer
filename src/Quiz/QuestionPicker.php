<?php

declare(strict_types=1);

namespace App\Quiz;

use App\Bank\PackReader;
use App\Enum\Bank;
use App\Enum\Certification;
use App\Enum\ExamTopic;
use App\Enum\Pack;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * Picks the questions of an attempt and shuffles their answers; pure and seeded, so one seed gives one pick.
 */
final readonly class QuestionPicker
{
    /** The exam domain weights are percentages. */
    private const int WEIGHT_TOTAL = 100;

    /** A private stable key splits into bank, folder and id. */
    private const int PRIVATE_KEY_PARTS = 3;

    private const int FOLDER_PART = 1;

    private const int ID_PART = 2;

    private const string NO_PART = '';

    /**
     * Returns the picked questions in the order the attempt shows them; fewer when the pool is smaller.
     *
     * @param PickRequest $request
     *
     * @return list<PickedQuestion>
     */
    public function pick(PickRequest $request): array
    {
        $result = [];
        $engine = new Xoshiro256StarStar($request->seed);
        $randomizer = new Randomizer($engine);
        $candidates = $this->withoutDuplicates($request->candidates);
        $seenIds = array_fill_keys($request->seenQuestionIds, value: true);
        $seen = $this->withSeenCopies($request->candidates, $candidates, $seenIds);

        $chosen = match ($request->isWeighted) {
            true => $this->pickWeighted($candidates, $request, $seen, $randomizer),
            false => $this->pickFrom($candidates, $request->length, $request->prefersUnseen, $seen, $randomizer),
        };

        $shuffled = $randomizer->shuffleArray($chosen);

        foreach ($shuffled as $candidate) {
            $result[] = $this->toPicked($candidate, $randomizer);
        }

        return $result;
    }

    /**
     * Returns how many places each domain of the certification gets in a weighted pick of that length, by domain
     * value: the length times the weight, rounded by largest remainder.
     *
     * @param int $length
     * @param Certification $certification
     *
     * @return array<string, int>
     */
    public function domainQuotas(int $length, Certification $certification): array
    {
        $result = [];
        $remainders = [];
        $topics = ExamTopic::of($certification);

        foreach ($topics as $topic) {
            $weighted = $length * $topic->weight();
            $result[$topic->value] = intdiv($weighted, self::WEIGHT_TOTAL);
            $remainders[$topic->value] = $weighted % self::WEIGHT_TOTAL;
        }

        arsort($remainders, SORT_NUMERIC);
        $openPlaces = $length - array_sum($result);
        $extraTopics = array_slice(array_keys($remainders), 0, $openPlaces);

        foreach ($extraTopics as $topicValue) {
            $result[$topicValue] = ($result[$topicValue] ?? 0) + 1;
        }

        return $result;
    }

    /**
     * Sorts the pool by id and keeps a normalised text only in the first bank of pack order that holds it, and in
     * the private bank only the copy of the earliest folder, then the lowest id; other repeats inside one public bank stay.
     *
     * @param list<PickCandidate> $candidates
     *
     * @return list<PickCandidate>
     */
    public function withoutDuplicates(array $candidates): array
    {
        $result = [];
        $sorted = $candidates;
        $byId = $this->compareIds(...);
        usort($sorted, $byId);
        $firstBanks = $this->firstBanks($sorted);
        $firstPrivateKeys = $this->firstPrivateKeys($sorted);

        foreach ($sorted as $candidate) {
            $firstBank = $firstBanks[$candidate->textKey] ?? null;
            $firstPrivateKey = $firstPrivateKeys[$candidate->textKey] ?? $candidate->stableKey;
            $isInFirstBank = ((null === $firstBank) || ($firstBank === $candidate->bank));
            $isFirstCopy = ((Bank::Private !== $candidate->bank) || ($firstPrivateKey === $candidate->stableKey));

            if ($isInFirstBank && $isFirstCopy) {
                $result[] = $candidate;
            }
        }

        return $result;
    }

    /**
     * Returns, per normalised text, the earliest bank in pack order that holds it.
     *
     * @param list<PickCandidate> $candidates
     *
     * @return array<string, Bank>
     */
    private function firstBanks(array $candidates): array
    {
        $result = [];
        $packOrder = $this->bankPackOrder();

        foreach ($candidates as $candidate) {
            $known = $result[$candidate->textKey] ?? null;
            $isEarlier = ((null === $known) || ($packOrder[$candidate->bank->value] < $packOrder[$known->value]));

            if ($isEarlier) {
                $result[$candidate->textKey] = $candidate->bank;
            }
        }

        return $result;
    }

    /**
     * Returns the position of each bank in the import order of the packs (Pack case order), keyed by bank value.
     *
     * @return array<string, int>
     */
    private function bankPackOrder(): array
    {
        $result = [];
        $packs = Pack::cases();

        foreach ($packs as $pack) {
            $bank = $pack->bank();
            $result[$bank->value] ??= count($result);
        }

        return $result;
    }

    /**
     * Orders two candidates by question id.
     *
     * @param PickCandidate $left
     * @param PickCandidate $right
     *
     * @return int
     */
    private function compareIds(PickCandidate $left, PickCandidate $right): int
    {
        return ($left->questionId <=> $right->questionId);
    }

    /**
     * Returns, per normalised text, the private copy of the earliest folder (then the lowest id), so that one copy stays.
     *
     * @param list<PickCandidate> $candidates
     *
     * @return array<string, string>
     */
    private function firstPrivateKeys(array $candidates): array
    {
        $result = [];

        foreach ($candidates as $candidate) {
            $known = $result[$candidate->textKey] ?? null;
            $isEarlier = ((null === $known) || (0 > $this->comparePrivateKeys($candidate->stableKey, $known)));

            if ((Bank::Private === $candidate->bank) && $isEarlier) {
                $result[$candidate->textKey] = $candidate->stableKey;
            }
        }

        return $result;
    }

    /**
     * Orders two private stable keys (private:<folder>:<id>) by folder name (byte order, like the import), then by id in natural order (byte order on a tie).
     *
     * @param string $left
     * @param string $right
     *
     * @return int
     */
    private function comparePrivateKeys(string $left, string $right): int
    {
        $leftParts = explode(PackReader::ID_SEPARATOR, $left, self::PRIVATE_KEY_PARTS);
        $rightParts = explode(PackReader::ID_SEPARATOR, $right, self::PRIVATE_KEY_PARTS);
        $leftFolder = $leftParts[self::FOLDER_PART] ?? self::NO_PART;
        $rightFolder = $rightParts[self::FOLDER_PART] ?? self::NO_PART;
        $leftId = $leftParts[self::ID_PART] ?? self::NO_PART;
        $rightId = $rightParts[self::ID_PART] ?? self::NO_PART;
        $byFolder = strcmp($leftFolder, $rightFolder);
        $byId = strnatcmp($leftId, $rightId);
        $byIdBytes = strcmp($leftId, $rightId);

        return match (true) {
            (0 !== $byFolder) => $byFolder,
            (0 !== $byId) => $byId,
            default => $byIdBytes,
        };
    }

    /**
     * Counts a kept question as seen when the user answered a dropped copy of its text, so unseen-first stays true.
     *
     * @param list<PickCandidate> $pool
     * @param list<PickCandidate> $kept
     * @param array<int, true> $seen
     *
     * @return array<int, true>
     */
    private function withSeenCopies(array $pool, array $kept, array $seen): array
    {
        $result = $seen;
        $seenTexts = [];
        $keptIds = [];

        foreach ($kept as $candidate) {
            $keptIds[$candidate->questionId] = true;
        }

        foreach ($pool as $candidate) {
            $isDroppedAndSeen = (isset($seen[$candidate->questionId]) && (false === isset($keptIds[$candidate->questionId])));

            if ($isDroppedAndSeen) {
                $seenTexts[$candidate->textKey] = true;
            }
        }

        foreach ($kept as $candidate) {
            if (isset($seenTexts[$candidate->textKey])) {
                $result[$candidate->questionId] = true;
            }
        }

        return $result;
    }

    /**
     * Takes each domain's quota from that domain, in its own order; a domain with too few questions leaves its open
     * places to the questions that are left of the other domains.
     *
     * @param list<PickCandidate> $candidates
     * @param PickRequest $request
     * @param array<int, true> $seen
     * @param Randomizer $randomizer
     *
     * @return list<PickCandidate>
     */
    private function pickWeighted(array $candidates, PickRequest $request, array $seen, Randomizer $randomizer): array
    {
        $result = [];
        $leftover = [];
        $quotas = $this->domainQuotas($request->length, $request->certification);
        $byTopic = $this->byTopic($candidates, $request->certification);

        foreach ($quotas as $topicValue => $quota) {
            $ordered = $this->ordered($byTopic[$topicValue], $request->prefersUnseen, $seen, $randomizer);
            $taken = array_slice($ordered, 0, $quota);
            $rest = array_slice($ordered, $quota);
            array_push($result, ...$taken);
            array_push($leftover, ...$rest);
        }

        $openPlaces = $request->length - count($result);
        $fill = $this->pickFrom($leftover, $openPlaces, $request->prefersUnseen, $seen, $randomizer);

        return array_merge($result, $fill);
    }

    /**
     * Returns the candidates of each domain of the certification, by domain value; a domain without candidates has an
     * empty list.
     *
     * @param list<PickCandidate> $candidates
     * @param Certification $certification
     *
     * @return array<string, list<PickCandidate>>
     */
    private function byTopic(array $candidates, Certification $certification): array
    {
        $result = [];
        $topics = ExamTopic::of($certification);

        foreach ($topics as $topic) {
            $result[$topic->value] = [];
        }

        foreach ($candidates as $candidate) {
            $result[$candidate->examTopic->value][] = $candidate;
        }

        return $result;
    }

    /**
     * Shuffles the pool; with unseen-first, the shuffled unseen questions come before the shuffled seen ones.
     *
     * @param list<PickCandidate> $candidates
     * @param bool $prefersUnseen
     * @param array<int, true> $seen
     * @param Randomizer $randomizer
     *
     * @return list<PickCandidate>
     */
    private function ordered(array $candidates, bool $prefersUnseen, array $seen, Randomizer $randomizer): array
    {
        return match ($prefersUnseen) {
            true => $this->unseenFirst($candidates, $seen, $randomizer),
            false => $randomizer->shuffleArray($candidates),
        };
    }

    /**
     * Shuffles the unseen and the seen questions apart and puts the unseen ones first.
     *
     * @param list<PickCandidate> $candidates
     * @param array<int, true> $seen
     * @param Randomizer $randomizer
     *
     * @return list<PickCandidate>
     */
    private function unseenFirst(array $candidates, array $seen, Randomizer $randomizer): array
    {
        $unseen = [];
        $alreadySeen = [];

        foreach ($candidates as $candidate) {
            if (isset($seen[$candidate->questionId])) {
                $alreadySeen[] = $candidate;
            }

            if (false === isset($seen[$candidate->questionId])) {
                $unseen[] = $candidate;
            }
        }

        $unseenShuffled = $randomizer->shuffleArray($unseen);
        $seenShuffled = $randomizer->shuffleArray($alreadySeen);

        return array_merge($unseenShuffled, $seenShuffled);
    }

    /**
     * Takes up to that many questions from the pool, unseen ones first when asked.
     *
     * @param list<PickCandidate> $candidates
     * @param int $count
     * @param bool $prefersUnseen
     * @param array<int, true> $seen
     * @param Randomizer $randomizer
     *
     * @return list<PickCandidate>
     */
    private function pickFrom(
        array $candidates,
        int $count,
        bool $prefersUnseen,
        array $seen,
        Randomizer $randomizer,
    ): array {
        $ordered = $this->ordered($candidates, $prefersUnseen, $seen, $randomizer);

        return array_slice($ordered, 0, $count);
    }

    /**
     * Fixes the shown answer order: shuffled, unless the bank keeps the source order for this question.
     *
     * @param PickCandidate $candidate
     * @param Randomizer $randomizer
     *
     * @return PickedQuestion
     */
    private function toPicked(PickCandidate $candidate, Randomizer $randomizer): PickedQuestion
    {
        $answerOrder = $candidate->answerKeys;

        if ($candidate->shuffleAnswers) {
            $answerOrder = $randomizer->shuffleArray($candidate->answerKeys);
        }

        return new PickedQuestion($candidate->questionId, $answerOrder);
    }
}
