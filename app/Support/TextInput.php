<?php

namespace App\Support;

/** Text from a request, trimmed: a list or nothing at all counts as empty (#7428). */
final class TextInput
{
    public static function of(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
