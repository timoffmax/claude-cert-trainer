<?php

declare(strict_types=1);

namespace App\Account;

/**
 * The account rules: user names of 3-32 characters of a-z, 0-9, ".", "_" and "-" (stored lower-case), and passwords
 * of at least 12 characters and at most 4096 bytes.
 */
final readonly class AccountRules
{
    public const int USERNAME_MIN_LENGTH = 3;

    public const int USERNAME_MAX_LENGTH = 32;

    public const int PASSWORD_MIN_LENGTH = 12;

    /** The limit of the Symfony password hashers. */
    public const int PASSWORD_MAX_BYTES = 4096;

    private const string USERNAME_PATTERN = '/^[a-z0-9._-]{' . self::USERNAME_MIN_LENGTH . ',' . self::USERNAME_MAX_LENGTH . '}$/D';

    private const string ERROR_USERNAME = 'The user name needs %d to %d characters: letters a-z, digits, ".", "_" or "-".';

    private const string ERROR_PASSWORD_SHORT = 'The password needs at least %d characters.';

    private const string ERROR_PASSWORD_LONG = 'The password can have at most %d bytes.';

    private const string ERROR_REPEAT = 'The two passwords differ.';

    /**
     * Returns the stored form of a user name: trimmed and lower-case, so that names compare case-insensitively.
     *
     * @param string $username
     *
     * @return string
     */
    public function normalizeUsername(string $username): string
    {
        $trimmed = trim($username);

        return strtolower($trimmed);
    }

    /**
     * Returns why the normalised user name cannot be used, or null when it can.
     *
     * @param string $username
     *
     * @return string|null
     */
    public function usernameProblem(string $username): ?string
    {
        $isValid = (1 === preg_match(self::USERNAME_PATTERN, $username));

        return match ($isValid) {
            true => null,
            false => sprintf(self::ERROR_USERNAME, self::USERNAME_MIN_LENGTH, self::USERNAME_MAX_LENGTH),
        };
    }

    /**
     * Returns why the password cannot be used, or null when it can; the spaces count as typed.
     *
     * @param string $password
     *
     * @return string|null
     */
    public function passwordProblem(string $password): ?string
    {
        $length = mb_strlen($password);
        $bytes = strlen($password);

        return match (true) {
            (self::PASSWORD_MIN_LENGTH > $length) => sprintf(self::ERROR_PASSWORD_SHORT, self::PASSWORD_MIN_LENGTH),
            (self::PASSWORD_MAX_BYTES < $bytes) => sprintf(self::ERROR_PASSWORD_LONG, self::PASSWORD_MAX_BYTES),
            default => null,
        };
    }

    /**
     * Returns the error of a repeated password that differs, or null when both are the same.
     *
     * @param string $password
     * @param string $repeat
     *
     * @return string|null
     */
    public function repeatProblem(string $password, string $repeat): ?string
    {
        return match ($password === $repeat) {
            true => null,
            false => self::ERROR_REPEAT,
        };
    }
}
