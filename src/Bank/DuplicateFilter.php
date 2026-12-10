<?php

declare(strict_types=1);

namespace App\Bank;

use App\Enum\Pack;

/**
 * Leaves out the questions whose normalised text an earlier pack (or, in the private pack, an earlier
 * folder) holds for the same certification, and chains the pack's input hash to those packs, so that a change there imports this pack again.
 */
final readonly class DuplicateFilter
{
    private const string HASH_ALGORITHM = 'sha256';

    private const string HASH_SEPARATOR = ' ';

    /** The one folder that every question of a public pack shares, so that a public pack never filters itself. */
    private const string PUBLIC_FOLDER = '';

    /** Separates the certification from the normalised text in a text key. */
    private const string KEY_SEPARATOR = ' ';

    /**
     * Takes the normaliser that the duplicate texts are compared with.
     *
     * @param TextNormalizer $normalizer
     */
    public function __construct(
        private TextNormalizer $normalizer,
    ) {
    }

    /**
     * Returns the pack without the earlier packs' texts when the pack asks for it (the import and the check validator
     * use this one rule), else the pack as it is.
     *
     * @param PackContents $contents
     * @param array<string, true> $earlierTexts text key => true
     * @param list<string> $earlierHashes
     *
     * @return PackContents
     */
    public function withoutEarlier(PackContents $contents, array $earlierTexts, array $earlierHashes): PackContents
    {
        $result = $contents;

        if ($contents->pack->skipsEarlierDuplicates()) {
            $earlierHash = $this->earlierHash($earlierHashes);
            $result = $this->filter($contents, $earlierTexts, $earlierHash);
        }

        return $result;
    }

    /**
     * Returns the text keys (certification and normalised text) of the pack's questions.
     *
     * @param PackContents $contents
     *
     * @return array<string, true>
     */
    public function texts(PackContents $contents): array
    {
        $result = [];

        foreach ($contents->questions as $question) {
            $text = $this->textKey($question);
            $result[$text] = true;
        }

        return $result;
    }

    /**
     * Returns the key that two questions share when they have the same normalised text in the same certification.
     *
     * @param SourceQuestion $question
     *
     * @return string
     */
    private function textKey(SourceQuestion $question): string
    {
        $text = $this->normalizer->normalize($question->text);
        $certification = $question->assignment->topic->certification();
        $separator = self::KEY_SEPARATOR;

        return "{$certification->value}{$separator}{$text}";
    }

    /**
     * Returns one hash of the input hashes of the earlier packs, in order.
     *
     * @param list<string> $earlierHashes
     *
     * @return string
     */
    private function earlierHash(array $earlierHashes): string
    {
        $listing = implode(self::HASH_SEPARATOR, $earlierHashes);

        return hash(self::HASH_ALGORITHM, $listing);
    }

    /**
     * Returns the pack without the questions of the earlier texts or of an earlier private folder, with the count of
     * those left out.
     *
     * @param PackContents $contents
     * @param array<string, true> $earlierTexts text key => true
     * @param string $earlierHash
     *
     * @return PackContents
     */
    private function filter(PackContents $contents, array $earlierTexts, string $earlierHash): PackContents
    {
        $kept = [];
        $duplicateCount = 0;
        $folderOfText = [];

        foreach ($contents->questions as $question) {
            $text = $this->textKey($question);
            $folder = $this->folder($contents->pack, $question);
            $firstFolder = $folderOfText[$text] ?? $folder;
            $isDuplicate = (isset($earlierTexts[$text]) || ($firstFolder !== $folder));
            $duplicateCount += (int)$isDuplicate;
            $folderOfText[$text] = $firstFolder;

            if (false === $isDuplicate) {
                $kept[] = $question;
            }
        }

        $separator = self::HASH_SEPARATOR;
        $chained = "{$contents->filesHash}{$separator}{$earlierHash}";
        $filesHash = hash(self::HASH_ALGORITHM, $chained);

        return new PackContents(
            $contents->pack,
            $contents->version,
            $filesHash,
            $kept,
            $contents->outOfScopeCount,
            $contents->invalidCount,
            $duplicateCount,
            $contents->docLinks,
            $contents->checks,
            $contents->skippedFolders,
        );
    }

    /**
     * Returns the private folder that the question comes from (its id prefix); one shared value for a public pack.
     *
     * @param Pack $pack
     * @param SourceQuestion $question
     *
     * @return string
     */
    private function folder(Pack $pack, SourceQuestion $question): string
    {
        $result = self::PUBLIC_FOLDER;

        if (Pack::Private === $pack) {
            $folder = strstr($question->sourceId, PackReader::ID_SEPARATOR, before_needle: true);
            $result = (false === $folder) ? self::PUBLIC_FOLDER : $folder;
        }

        return $result;
    }
}
