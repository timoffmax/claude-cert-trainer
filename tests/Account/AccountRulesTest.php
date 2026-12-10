<?php

declare(strict_types=1);

namespace App\Tests\Account;

use App\Account\AccountRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccountRulesTest extends TestCase
{
    public function testUserNameIsTrimmedAndLowerCase(): void
    {
        self::assertSame('max.mustermann', new AccountRules()->normalizeUsername("  Max.MUSTERMANN \n"));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function usernames(): iterable
    {
        yield 'shortest' => ['abc', true];
        yield 'longest' => [str_repeat('a', 32), true];
        yield 'every allowed sign' => ['a.b_c-9', true];
        yield 'too short' => ['ab', false];
        yield 'too long' => [str_repeat('a', 33), false];
        yield 'upper case (not normalised)' => ['Admin', false];
        yield 'space' => ['a b c', false];
        yield 'at sign' => ['me@example', false];
        yield 'non-ascii letter' => ['jürgen', false];
        yield 'line end' => ["admin\n", false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('usernames')]
    public function testUserNameRule(string $username, bool $isValid): void
    {
        $problem = new AccountRules()->usernameProblem($username);

        self::assertSame($isValid, null === $problem);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function passwords(): iterable
    {
        yield '11 characters' => [str_repeat('a', 11), 'The password needs at least 12 characters.'];
        yield '12 characters' => [str_repeat('a', 12), null];
        yield '12 multibyte characters' => [str_repeat('ä', 12), null];
        yield '11 multibyte characters' => [str_repeat('ä', 11), 'The password needs at least 12 characters.'];
        yield 'spaces count' => [str_repeat(' ', 12), null];
        yield '4096 bytes' => [str_repeat('a', 4096), null];
        yield '4097 bytes' => [str_repeat('a', 4097), 'The password can have at most 4096 bytes.'];
        yield '2049 two-byte characters' => [str_repeat('ä', 2049), 'The password can have at most 4096 bytes.'];
    }

    #[DataProvider('passwords')]
    public function testPasswordRule(string $password, ?string $problem): void
    {
        self::assertSame($problem, new AccountRules()->passwordProblem($password));
    }

    public function testRepeatMustBeTheSame(): void
    {
        $rules = new AccountRules();

        self::assertNull($rules->repeatProblem('same password', 'same password'));
        self::assertSame('The two passwords differ.', $rules->repeatProblem('same password', 'same password '));
    }
}
