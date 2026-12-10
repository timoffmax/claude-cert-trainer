<?php

declare(strict_types=1);

// Fail when the line coverage of a PHPUnit clover report is below a minimum.
//   php tools/coverage-check.php CLOVER_FILE MIN_PERCENT    exit 0 when covered, 1 when below, 2 on a bad input

const EXIT_OK = 0;
const EXIT_BELOW = 1;
const EXIT_BAD_INPUT = 2;
const ARGUMENT_COUNT = 3;
const PERCENT = 100;
const PROJECT_METRICS = '/coverage/project/metrics';
const STATEMENTS = 'statements';
const COVERED_STATEMENTS = 'coveredstatements';
const VERDICT_OK = 'ok';
const VERDICT_FAILED = 'FAILED';

/**
 * Read the covered and the total statement counts from the project metrics of a clover report.
 *
 * @param string $cloverFile the clover XML file
 *
 * @return array{covered: int, total: int}|null null when the file has no project metrics
 */
function readLineCounts(string $cloverFile): ?array
{
    $result = null;
    $xml = false;

    if (true === is_file($cloverFile)) {
        $xml = simplexml_load_file($cloverFile);
    }

    $metrics = false;

    if (false !== $xml) {
        $metrics = $xml->xpath(PROJECT_METRICS);
    }

    $hasMetrics = ((false !== $metrics) && (null !== $metrics) && ([] !== $metrics));

    if (true === $hasMetrics) {
        $projectMetrics = $metrics[0];
        $result = [
            'covered' => (int)$projectMetrics[COVERED_STATEMENTS],
            'total' => (int)$projectMetrics[STATEMENTS],
        ];
    }

    return $result;
}

/**
 * Compute the line coverage in percent; a report without statements counts as fully covered.
 *
 * @param array{covered: int, total: int} $counts the covered and the total statement counts
 *
 * @return float the line coverage in percent
 */
function linePercent(array $counts): float
{
    $result = (float)PERCENT;

    if (0 < $counts['total']) {
        $result = (PERCENT * $counts['covered']) / $counts['total'];
    }

    return $result;
}

/**
 * Check the report against the minimum and print the result.
 *
 * @param list<string> $arguments the command line arguments, the script name first
 *
 * @return int the exit status
 */
function run(array $arguments): int
{
    $result = EXIT_BAD_INPUT;
    $hasArguments = ((ARGUMENT_COUNT === count($arguments)) && (true === is_numeric($arguments[2])));
    $counts = null;

    if (true === $hasArguments) {
        $counts = readLineCounts($arguments[1]);
    }

    if (null === $counts) {
        fwrite(STDERR, "usage: php tools/coverage-check.php CLOVER_FILE MIN_PERCENT (a clover report with project metrics)\n");
    }

    if (null !== $counts) {
        $minimum = (float)$arguments[2];
        $percent = linePercent($counts);
        $isCovered = ($percent >= $minimum);
        $result = (true === $isCovered) ? EXIT_OK : EXIT_BELOW;
        $verdict = (true === $isCovered) ? VERDICT_OK : VERDICT_FAILED;
        $line = sprintf('Line coverage %.2f%% (%d of %d lines), minimum %.2f%%: %s', $percent, $counts['covered'], $counts['total'], $minimum, $verdict);
        fwrite(STDOUT, "{$line}\n");
    }

    return $result;
}

$arguments = $argv ?? [];
$status = run($arguments);

exit($status);
