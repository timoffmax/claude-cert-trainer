<?php

declare(strict_types=1);

namespace App\Roadmap;

use App\Enum\Certification;
use App\Enum\RoadmapAccess;
use App\Enum\StageKind;
use App\Support\RawData;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads and checks the roadmap file of a certification (roadmaps/<code>.yml); it never connects to a link.
 */
final readonly class RoadmapLoader
{
    private const string KEY_CERTIFICATION = 'certification';

    private const string KEY_STAGES = 'stages';

    private const string KEY_KEY = 'key';

    private const string KEY_TITLE = 'title';

    private const string KEY_KIND = 'kind';

    private const string KEY_OPTIONAL = 'optional';

    private const string KEY_ITEMS = 'items';

    private const string KEY_URL = 'url';

    private const string KEY_ACCESS = 'access';

    private const string KEY_MINUTES = 'minutes';

    private const string KEY_SUMMARY = 'summary';

    private const array FILE_KEYS = [self::KEY_CERTIFICATION, self::KEY_STAGES];

    private const array STAGE_KEYS = [self::KEY_KEY, self::KEY_TITLE, self::KEY_KIND, self::KEY_OPTIONAL, self::KEY_ITEMS];

    private const array ITEM_KEYS = [self::KEY_KEY, self::KEY_TITLE, self::KEY_URL, self::KEY_ACCESS, self::KEY_MINUTES, self::KEY_SUMMARY];

    private const int PRACTICE_STAGE_COUNT = 1;

    /**
     * Takes the folder of the roadmap files.
     *
     * @param string $roadmapsDir
     */
    public function __construct(
        #[Autowire(param: 'app.roadmaps_dir')]
        private string $roadmapsDir,
    ) {
    }

    /**
     * Returns the checked roadmap of the certification; fails when its file is missing or breaks a rule.
     *
     * @param Certification $certification
     *
     * @return Roadmap
     */
    public function load(Certification $certification): Roadmap
    {
        $fileName = $certification->roadmapFile();
        $file = "{$this->roadmapsDir}/{$fileName}";
        $fields = $this->document($file);
        $this->checkKeys($fields, self::FILE_KEYS, $file);
        $code = $fields[self::KEY_CERTIFICATION] ?? null;

        if ($certification->value !== $code) {
            throw new InvalidRoadmapException("{$file}: \"certification\" must be \"{$certification->value}\".");
        }

        $stages = [];
        $nodes = $this->nodes($fields, self::KEY_STAGES, $file);

        foreach ($nodes as $index => $node) {
            $stages[] = $this->stage($node, "{$file}, stage {$index}");
        }

        $this->checkStages($stages, $file);

        return new Roadmap($certification, $stages);
    }

    /**
     * Returns the parsed fields of the file; fails when it is missing or no YAML.
     *
     * @param string $file
     *
     * @return array<mixed>
     */
    private function document(string $file): array
    {
        if (false === is_file($file)) {
            throw new InvalidRoadmapException("{$file} is missing.");
        }

        try {
            $document = Yaml::parseFile($file);
        } catch (ParseException $exception) {
            throw new InvalidRoadmapException("{$file} is no valid YAML: {$exception->getMessage()}", previous: $exception);
        }

        return RawData::fields($document);
    }

    /**
     * Fails when the node has a key the format does not know.
     *
     * @param array<mixed> $fields
     * @param list<string> $knownKeys
     * @param string $where
     *
     * @return void
     */
    private function checkKeys(array $fields, array $knownKeys, string $where): void
    {
        $unknownKeys = array_diff(array_keys($fields), $knownKeys);

        if ([] !== $unknownKeys) {
            $names = implode(', ', $unknownKeys);

            throw new InvalidRoadmapException("{$where}: unknown key {$names}.");
        }
    }

    /**
     * Returns the list under the key; fails when it is missing, empty or no list.
     *
     * @param array<mixed> $fields
     * @param string $key
     * @param string $where
     *
     * @return list<mixed>
     */
    private function nodes(array $fields, string $key, string $where): array
    {
        $nodes = $fields[$key] ?? null;
        $isList = (is_array($nodes) && array_is_list($nodes) && ([] !== $nodes));

        if (false === $isList) {
            throw new InvalidRoadmapException("{$where}: \"{$key}\" must be a list with at least one entry.");
        }

        return $nodes;
    }

    /**
     * Returns one checked stage.
     *
     * @param mixed $node
     * @param string $position
     *
     * @return RoadmapStage
     */
    private function stage(mixed $node, string $position): RoadmapStage
    {
        $fields = RawData::fields($node);
        $key = $this->key($fields, $position);
        $where = "{$position} \"{$key}\"";
        $this->checkKeys($fields, self::STAGE_KEYS, $where);
        $title = $this->text($fields, self::KEY_TITLE, RoadmapRules::TITLE_MAX_LENGTH, $where);
        $kind = $this->kind($fields, $where);
        $isOptional = $this->isOptional($fields, $where);
        $items = $this->items($fields, $kind, $where);

        return new RoadmapStage($key, $title, $kind, $isOptional, $items);
    }

    /**
     * Returns the key of a stage or an item; fails when it is missing, too long or has another character.
     *
     * @param array<mixed> $fields
     * @param string $where
     *
     * @return string
     */
    private function key(array $fields, string $where): string
    {
        $value = $fields[self::KEY_KEY] ?? null;
        $key = is_string($value) ? $value : '';
        $isValid = (1 === preg_match(RoadmapRules::KEY_PATTERN, $key));
        $isValid = $isValid && (RoadmapRules::KEY_MAX_LENGTH >= strlen($key));

        if (false === $isValid) {
            $maxLength = RoadmapRules::KEY_MAX_LENGTH;

            throw new InvalidRoadmapException("{$where}: \"key\" needs 1-{$maxLength} lower-case letters, digits or hyphens.");
        }

        return $key;
    }

    /**
     * Returns a text of the node; fails when it is missing, empty or longer than the limit.
     *
     * @param array<mixed> $fields
     * @param string $key
     * @param int $maxLength
     * @param string $where
     *
     * @return string
     */
    private function text(array $fields, string $key, int $maxLength, string $where): string
    {
        $value = $fields[$key] ?? null;
        $text = is_string($value) ? trim($value) : '';
        $isValid = (('' !== $text) && ($maxLength >= mb_strlen($text)));

        if (false === $isValid) {
            throw new InvalidRoadmapException("{$where}: \"{$key}\" must be a text of 1-{$maxLength} characters.");
        }

        return $text;
    }

    /**
     * Returns the kind of the stage, linked items when the file names none; fails on an unknown kind.
     *
     * @param array<mixed> $fields
     * @param string $where
     *
     * @return StageKind
     */
    private function kind(array $fields, string $where): StageKind
    {
        $value = $fields[self::KEY_KIND] ?? StageKind::Items->value;
        $kind = is_string($value) ? StageKind::tryFrom($value) : null;

        if (null === $kind) {
            throw new InvalidRoadmapException("{$where}: \"kind\" is unknown.");
        }

        return $kind;
    }

    /**
     * Tells whether the stage is optional, which it is not when the file does not say so; fails on another value
     * than true or false.
     *
     * @param array<mixed> $fields
     * @param string $where
     *
     * @return bool
     */
    private function isOptional(array $fields, string $where): bool
    {
        $value = $fields[self::KEY_OPTIONAL] ?? false;

        if (false === is_bool($value)) {
            throw new InvalidRoadmapException("{$where}: \"optional\" must be true or false.");
        }

        return $value;
    }

    /**
     * Returns the checked items of a stage; the practice stage must have none, every other stage at least one.
     *
     * @param array<mixed> $fields
     * @param StageKind $kind
     * @param string $where
     *
     * @return list<RoadmapItem>
     */
    private function items(array $fields, StageKind $kind, string $where): array
    {
        $result = [];
        $isPractice = (StageKind::Practice === $kind);
        $hasItems = array_key_exists(self::KEY_ITEMS, $fields);

        if ($isPractice && $hasItems) {
            throw new InvalidRoadmapException("{$where}: a practice stage has no \"items\".");
        }

        $nodes = $isPractice ? [] : $this->nodes($fields, self::KEY_ITEMS, $where);

        foreach ($nodes as $index => $node) {
            $result[] = $this->item($node, "{$where}, item {$index}");
        }

        return $result;
    }

    /**
     * Returns one checked item.
     *
     * @param mixed $node
     * @param string $position
     *
     * @return RoadmapItem
     */
    private function item(mixed $node, string $position): RoadmapItem
    {
        $fields = RawData::fields($node);
        $key = $this->key($fields, $position);
        $where = "{$position} \"{$key}\"";
        $this->checkKeys($fields, self::ITEM_KEYS, $where);
        $title = $this->text($fields, self::KEY_TITLE, RoadmapRules::TITLE_MAX_LENGTH, $where);
        $url = $this->url($fields, $where);
        $access = $this->access($fields, $where);
        $minutes = $this->minutes($fields, $where);
        $hasSummary = array_key_exists(self::KEY_SUMMARY, $fields);
        $summary = $hasSummary ? $this->text($fields, self::KEY_SUMMARY, RoadmapRules::SUMMARY_MAX_LENGTH, $where) : null;

        return new RoadmapItem($key, $title, $url, $access, $minutes, $summary);
    }

    /**
     * Returns the link of an item; fails unless it is a plain https link to a host of RoadmapRules::LINK_HOSTS.
     *
     * @param array<mixed> $fields
     * @param string $where
     *
     * @return string
     */
    private function url(array $fields, string $where): string
    {
        $value = $fields[self::KEY_URL] ?? null;
        $url = is_string($value) ? $value : '';
        $isPlain = (1 === preg_match(RoadmapRules::URL_PATTERN, $url));
        $host = parse_url($url, PHP_URL_HOST);
        $isAllowedHost = in_array($host, RoadmapRules::LINK_HOSTS, strict: true);

        if ((false === $isPlain) || (false === $isAllowedHost)) {
            $hosts = implode(', ', RoadmapRules::LINK_HOSTS);

            throw new InvalidRoadmapException("{$where}: \"url\" must be an https link without credentials, port, query or anchor on one of {$hosts}.");
        }

        return $url;
    }

    /**
     * Returns who can open the item; fails on an unknown value.
     *
     * @param array<mixed> $fields
     * @param string $where
     *
     * @return RoadmapAccess
     */
    private function access(array $fields, string $where): RoadmapAccess
    {
        $value = $fields[self::KEY_ACCESS] ?? null;
        $access = is_string($value) ? RoadmapAccess::tryFrom($value) : null;

        if (null === $access) {
            throw new InvalidRoadmapException("{$where}: \"access\" must be \"public\" or \"partner\".");
        }

        return $access;
    }

    /**
     * Returns the duration of an item, or null when the file states none; fails unless it is a whole number in range.
     *
     * @param array<mixed> $fields
     * @param string $where
     *
     * @return int|null
     */
    private function minutes(array $fields, string $where): ?int
    {
        $value = $fields[self::KEY_MINUTES] ?? null;
        $hasMinutes = array_key_exists(self::KEY_MINUTES, $fields);
        $isInRange = (is_int($value) && (RoadmapRules::MIN_MINUTES <= $value) && (RoadmapRules::MAX_MINUTES >= $value));

        if ($hasMinutes && (false === $isInRange)) {
            $min = RoadmapRules::MIN_MINUTES;
            $max = RoadmapRules::MAX_MINUTES;

            throw new InvalidRoadmapException("{$where}: \"minutes\" must be a whole number from {$min} to {$max}.");
        }

        return is_int($value) ? $value : null;
    }

    /**
     * Fails when two stages or two items share a key, or when the file does not have exactly one practice stage.
     *
     * @param list<RoadmapStage> $stages
     * @param string $file
     *
     * @return void
     */
    private function checkStages(array $stages, string $file): void
    {
        $stageKeys = array_column($stages, 'key');
        $itemKeys = [];
        $itemUrls = [];
        $practiceCount = 0;

        foreach ($stages as $stage) {
            $stageItemKeys = $stage->itemKeys();
            $stageItemUrls = $stage->itemUrls();
            $itemKeys = [...$itemKeys, ...$stageItemKeys];
            $itemUrls = [...$itemUrls, ...$stageItemUrls];
            $practiceCount += $stage->isPractice() ? 1 : 0;
        }

        $this->checkUnique($stageKeys, "{$file}: stage key");
        $this->checkUnique($itemKeys, "{$file}: item key");
        $this->checkUnique($itemUrls, "{$file}: item url");

        if (self::PRACTICE_STAGE_COUNT !== $practiceCount) {
            throw new InvalidRoadmapException("{$file}: exactly one stage must have the kind \"practice\".");
        }
    }

    /**
     * Fails when a key is in the list twice.
     *
     * @param list<string> $keys
     * @param string $where
     *
     * @return void
     */
    private function checkUnique(array $keys, string $where): void
    {
        $counts = array_count_values($keys);
        $repeated = array_keys(array_filter($counts, static fn (int $count): bool => 1 < $count));

        if ([] !== $repeated) {
            $names = implode(', ', $repeated);

            throw new InvalidRoadmapException("{$where} {$names} is used twice.");
        }
    }
}
