<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Reads decoded file data (JSON or YAML) whose shape is not checked yet.
 */
final class RawData
{
    /**
     * Returns the keys and values of a decoded node; a node that is no array has none.
     *
     * @param mixed $node
     *
     * @return array<mixed>
     */
    public static function fields(mixed $node): array
    {
        $result = [];

        if (true === is_array($node)) {
            $result = $node;
        }

        return $result;
    }
}
