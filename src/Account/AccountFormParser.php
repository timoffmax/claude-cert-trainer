<?php

declare(strict_types=1);

namespace App\Account;

use App\Entity\User;
use App\Repository\UserRepository;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Checks the posted registration and password forms against the account rules, with one error per field.
 */
final readonly class AccountFormParser
{
    public const string FIELD_USERNAME = 'username';

    public const string FIELD_PASSWORD = 'password';

    public const string FIELD_PASSWORD_REPEAT = 'password_repeat';

    public const string FIELD_CURRENT_PASSWORD = 'current_password';

    public const string ERROR_TAKEN = 'This user name is taken. Choose another one.';

    private const string ERROR_CURRENT = 'The current password is wrong.';

    private const string ERROR_SAME = 'Choose a new password, not the current one.';

    /**
     * Takes the rules, the user repository for taken names and the hasher for the current password.
     *
     * @param AccountRules $accountRules
     * @param UserRepository $userRepository
     * @param UserPasswordHasherInterface $passwordHasher
     */
    public function __construct(
        private AccountRules $accountRules,
        private UserRepository $userRepository,
        private UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    /**
     * Checks a registration: a valid user name that no account has, and a valid password typed twice.
     *
     * @param InputBag<string> $input
     *
     * @return AccountFormResult
     */
    public function parseRegistration(InputBag $input): AccountFormResult
    {
        $typedUsername = $input->getString(self::FIELD_USERNAME);
        $username = $this->accountRules->normalizeUsername($typedUsername);
        $password = $input->getString(self::FIELD_PASSWORD);
        $repeat = $input->getString(self::FIELD_PASSWORD_REPEAT);
        $errors = [];
        $errors[self::FIELD_USERNAME] = $this->usernameError($username);
        $errors[self::FIELD_PASSWORD] = $this->accountRules->passwordProblem($password);
        $errors[self::FIELD_PASSWORD_REPEAT] = $this->accountRules->repeatProblem($password, $repeat);

        return $this->result($password, $username, $errors);
    }

    /**
     * Checks a password change of the user: the right current password, and a valid new one, typed twice, that is
     * not the current one.
     *
     * @param InputBag<string> $input
     * @param User $user
     *
     * @return AccountFormResult
     */
    public function parsePasswordChange(InputBag $input, User $user): AccountFormResult
    {
        $current = $input->getString(self::FIELD_CURRENT_PASSWORD);
        $password = $input->getString(self::FIELD_PASSWORD);
        $repeat = $input->getString(self::FIELD_PASSWORD_REPEAT);
        $isCurrentValid = $this->passwordHasher->isPasswordValid($user, $current);
        $errors = [];
        $errors[self::FIELD_CURRENT_PASSWORD] = match ($isCurrentValid) {
            true => null,
            false => self::ERROR_CURRENT,
        };
        $errors[self::FIELD_PASSWORD] = $this->newPasswordError($password, $current, $isCurrentValid);
        $errors[self::FIELD_PASSWORD_REPEAT] = $this->accountRules->repeatProblem($password, $repeat);

        return $this->result($password, '', $errors);
    }

    /**
     * Returns the error of the normalised user name: a broken rule, or a name that an account already has.
     *
     * @param string $username
     *
     * @return string|null
     */
    private function usernameError(string $username): ?string
    {
        $result = $this->accountRules->usernameProblem($username);

        if (null === $result) {
            $existing = $this->userRepository->findByUsername($username);
            $result = match (null === $existing) {
                true => null,
                false => self::ERROR_TAKEN,
            };
        }

        return $result;
    }

    /**
     * Returns the error of the new password: a broken rule, or the current password again.
     *
     * @param string $password
     * @param string $current
     * @param bool $isCurrentValid
     *
     * @return string|null
     */
    private function newPasswordError(string $password, string $current, bool $isCurrentValid): ?string
    {
        $result = $this->accountRules->passwordProblem($password);
        $isSame = $isCurrentValid && ($password === $current);

        if ((null === $result) && $isSame) {
            $result = self::ERROR_SAME;
        }

        return $result;
    }

    /**
     * Builds the result: the password when no field has an error, else the errors.
     *
     * @param string $password
     * @param string $username
     * @param array<string, string|null> $errors
     *
     * @return AccountFormResult
     */
    private function result(string $password, string $username, array $errors): AccountFormResult
    {
        $fieldErrors = array_filter($errors, 'is_string');
        $acceptedPassword = match ([] === $fieldErrors) {
            true => $password,
            false => null,
        };

        return new AccountFormResult($acceptedPassword, $username, $fieldErrors);
    }
}
