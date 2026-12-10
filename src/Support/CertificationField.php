<?php

declare(strict_types=1);

namespace App\Support;

use App\Enum\Certification;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * Reads the certification a form was rendered for. It is a stale-tab check only: a run or a write always uses the
 * certification of the signed-in user.
 */
final class CertificationField
{
    public const string MESSAGE_STALE = 'The certification changed. Check the page and start again.';

    private const string NOT_POSTED = '';

    /**
     * Tells whether the form names another certification than the selected one; a form without the field is not stale.
     *
     * @param InputBag<string> $input
     * @param Certification $selected
     *
     * @return bool
     */
    public static function isStale(InputBag $input, Certification $selected): bool
    {
        $posted = InputText::of($input, Certification::FIELD);

        return (self::NOT_POSTED !== $posted) && ($selected->value !== $posted);
    }
}
