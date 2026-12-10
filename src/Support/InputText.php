<?php

declare(strict_types=1);

namespace App\Support;

use Symfony\Component\HttpFoundation\InputBag;

/**
 * Reads one text field of a query or a posted form without the 400 that InputBag::getString() gives for a list.
 */
final class InputText
{
    /**
     * Returns the field as a string; a field sent as a list or missing reads as empty.
     *
     * @param InputBag<string> $input
     * @param string $field
     *
     * @return string
     */
    public static function of(InputBag $input, string $field): string
    {
        $result = '';
        $fields = $input->all();
        $value = $fields[$field] ?? null;

        if (true === is_scalar($value)) {
            $result = (string)$value;
        }

        return $result;
    }
}
