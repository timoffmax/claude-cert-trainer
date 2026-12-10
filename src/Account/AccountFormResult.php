<?php

declare(strict_types=1);

namespace App\Account;

/**
 * The checked registration or password form: the accepted values, or one error per field. It never holds a typed
 * password for the page; only the accepted new password goes on to the hasher.
 */
final readonly class AccountFormResult
{
    /**
     * Holds the result of one form post.
     *
     * @param string|null $password the accepted new password, or null when the form has errors
     * @param string $username the normalised user name of a registration, or an empty string
     * @param array<string, string> $errors one message per field name
     */
    public function __construct(
        public ?string $password,
        public string $username,
        public array $errors,
    ) {
    }
}
