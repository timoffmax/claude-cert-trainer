<?php

declare(strict_types=1);

// Check that the app trusts each host: TRUSTED_HOSTS is split like Kernel::boot and matched by Request::getHost.
//   php deploy/check-trusted-hosts.php TRUSTED_HOSTS HOST...    exit 0 when all are trusted, 1 when not, 2 on a bad input

use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__) . '/vendor/autoload.php';

const TRUSTED_EXIT_OK = 0;
const TRUSTED_EXIT_REFUSED = 1;
const TRUSTED_EXIT_BAD_INPUT = 2;
// The positions in $argv: the script name, TRUSTED_HOSTS, then at least one host.
const TRUSTED_HOSTS_ARGUMENT = 1;
const TRUSTED_FIRST_HOST_ARGUMENT = 2;
const TRUSTED_MIN_ARGUMENTS = TRUSTED_FIRST_HOST_ARGUMENT + 1;
const TRUSTED_USAGE = 'usage: php deploy/check-trusted-hosts.php TRUSTED_HOSTS HOST...';
// The split of Kernel::boot: commas outside {} quantifiers, with the spaces around them.
const TRUSTED_SPLIT_PATTERN = '/\s*+,\s*+(?![^{]*})/';
// The regular expression that Request::setTrustedHosts makes of each part.
const TRUSTED_PATTERN_FORMAT = '{%s}i';
// Kernel::boot sets no trusted hosts for a falsy value, so the app then answers every host.
const TRUSTED_FALSY_VALUES = ['', '0'];
const TRUSTED_EMPTY_PATTERN = '';
const TRUSTED_MATCHED = 1;
/** A failed probe with a warning is a compile error (syntax, delimiter, modifier), unless the warning is about JIT. */
const TRUSTED_JIT_WARNING = 'JIT';
const TRUSTED_NO_WARNING = '';
/** A host under the reserved .invalid domain: a pattern that matches it trusts names nobody listed. */
const TRUSTED_CANARY_HOST = 'untrusted.invalid';
const TRUSTED_HOST_HEADER = 'HTTP_HOST';

/**
 * Check the hosts against TRUSTED_HOSTS and print the first problem.
 *
 * @param list<string> $arguments the command line arguments, the script name first
 *
 * @return int the exit status
 */
function checkTrustedHosts(array $arguments): int
{
    $result = TRUSTED_EXIT_BAD_INPUT;
    $message = TRUSTED_USAGE;
    $hasArguments = (TRUSTED_MIN_ARGUMENTS <= count($arguments));
    $trustedHosts = $arguments[TRUSTED_HOSTS_ARGUMENT] ?? '';
    $hosts = array_slice($arguments, TRUSTED_FIRST_HOST_ARGUMENT);
    $patterns = null;

    if (true === $hasArguments) {
        $message = falsyTrustedHostsError($trustedHosts);
    }

    if ((true === $hasArguments) && (null === $message)) {
        $patterns = trustedHostPatterns($trustedHosts);
        $message = "TRUSTED_HOSTS='{$trustedHosts}' cannot be split into patterns";
    }

    if (null !== $patterns) {
        $message = trustedPatternsError($trustedHosts, $patterns);
    }

    if ((null !== $patterns) && (null === $message)) {
        Request::setTrustedHosts($patterns);
        $message = untrustedHostError($trustedHosts, $hosts);
        $result = (null === $message) ? TRUSTED_EXIT_OK : TRUSTED_EXIT_REFUSED;
    }

    if (null !== $message) {
        fwrite(STDERR, "{$message}\n");
    }

    return $result;
}

/** The message for a falsy TRUSTED_HOSTS, with which the app trusts every host, or null for any other value. */
function falsyTrustedHostsError(string $trustedHosts): ?string
{
    $result = null;
    $isFalsy = in_array($trustedHosts, TRUSTED_FALSY_VALUES, strict: true);

    if (true === $isFalsy) {
        $result = "TRUSTED_HOSTS='{$trustedHosts}' is falsy, so the app would answer every host: list the trusted hosts there";
    }

    return $result;
}

/**
 * Split TRUSTED_HOSTS into its patterns like Kernel::boot.
 *
 * @return list<string>|null null when the split fails
 */
function trustedHostPatterns(string $trustedHosts): ?array
{
    $result = null;
    $parts = preg_split(TRUSTED_SPLIT_PATTERN, $trustedHosts);

    if (false !== $parts) {
        $result = $parts;
    }

    return $result;
}

/**
 * The first problem of the patterns as a message, or null when each of them is usable.
 *
 * @param list<string> $patterns the split TRUSTED_HOSTS
 */
function trustedPatternsError(string $trustedHosts, array $patterns): ?string
{
    $result = null;

    foreach ($patterns as $pattern) {
        $error = trustedPatternProblem($trustedHosts, $pattern);

        if ((null === $result) && (null !== $error)) {
            $result = $error;
        }
    }

    return $result;
}

/** The message for an empty, invalid or unverifiable pattern, or one that trusts names nobody listed, or null when usable. */
function trustedPatternProblem(string $trustedHosts, string $pattern): ?string
{
    $result = "TRUSTED_HOSTS='{$trustedHosts}' holds an empty pattern (from ',,' or a comma at an end), which matches every host";

    if (TRUSTED_EMPTY_PATTERN !== $pattern) {
        $result = trustedPatternError($trustedHosts, $pattern);
    }

    return $result;
}

/** The message for a pattern that PCRE cannot compile or run, or that trusts names nobody listed (a reserved canary), or null. */
function trustedPatternError(string $trustedHosts, string $pattern): ?string
{
    $result = null;
    $regexp = sprintf(TRUSTED_PATTERN_FORMAT, $pattern);
    error_clear_last();
    $compiled = @preg_match($regexp, '');
    $probeErrorMessage = preg_last_error_msg();
    $probeWarning = error_get_last();
    $warningText = $probeWarning['message'] ?? TRUSTED_NO_WARNING;
    $isJitWarning = str_contains($warningText, TRUSTED_JIT_WARNING);
    $isCompileError = ((false === $compiled) && (TRUSTED_NO_WARNING !== $warningText) && (false === $isJitWarning));
    $canaryMatched = @preg_match($regexp, TRUSTED_CANARY_HOST);
    $canary = TRUSTED_CANARY_HOST;

    if (TRUSTED_MATCHED === $canaryMatched) {
        $result = "TRUSTED_HOSTS='{$trustedHosts}': the pattern '{$pattern}' matches {$canary}, a reserved name no client uses, so it trusts names nobody listed";
    }

    if ((false !== $compiled) && (false === $canaryMatched)) {
        $error = preg_last_error_msg();
        $result = "TRUSTED_HOSTS='{$trustedHosts}': the pattern '{$pattern}' could not be checked against {$canary} ({$error})";
    }

    if (true === $isCompileError) {
        $error = $warningText;
        $result = "TRUSTED_HOSTS='{$trustedHosts}': the pattern '{$pattern}' is no valid PCRE ({$error})";
    }

    if ((false === $compiled) && (false === $isCompileError)) {
        $result = "TRUSTED_HOSTS='{$trustedHosts}': the pattern '{$pattern}' could not be checked ({$probeErrorMessage})";
    }

    return $result;
}

/**
 * The message for the first host that the app refuses, or null when it answers them all.
 *
 * @param list<string> $hosts the host names and addresses to check
 */
function untrustedHostError(string $trustedHosts, array $hosts): ?string
{
    $result = null;

    foreach ($hosts as $host) {
        $isTrusted = isTrustedHost($host);

        if ((null === $result) && (false === $isTrusted)) {
            $result = "TRUSTED_HOSTS='{$trustedHosts}' does not match {$host}, so the app would answer it 400: add it there";
        }
    }

    return $result;
}

/** Whether the app, with these trusted host patterns, answers a request for the host. */
function isTrustedHost(string $host): bool
{
    $result = true;
    $request = new Request(server: [TRUSTED_HOST_HEADER => $host]);

    try {
        $request->getHost();
    } catch (SuspiciousOperationException) {
        $result = false;
    }

    return $result;
}

$arguments = $argv ?? [];
$status = checkTrustedHosts($arguments);

exit($status);
