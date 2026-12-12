<?php

declare(strict_types=1);

namespace Vaulter\Documents\Http\Support;

use Illuminate\Support\Str;
use Packman\Attributes\Internal;

#[Internal]
final class JsonDocumentContent
{
    /**
     * Only undo Laravel's TrimStrings and ConvertEmptyStringsToNull. A host
     * that replaced a value, removed a key or moved a row owns the new tree.
     */
    public static function matches(mixed $input, mixed $raw): bool
    {
        if ($input === $raw) {
            return true;
        }

        if (is_string($raw)) {
            // Avoid running Laravel's Unicode pattern for every padded ASCII cell.
            $trimmed = preg_match('/[\x80-\xff]/', $raw) === 0
                ? trim($raw, " \t\n\r\0\v\f")
                : Str::trim($raw);

            return $input === $trimmed || ($input === null && $trimmed === '');
        }

        if (!is_array($input) || !is_array($raw) || array_keys($input) !== array_keys($raw)) {
            return false;
        }

        foreach ($input as $key => $value) {
            if (!self::matches($value, $raw[$key])) {
                return false;
            }
        }

        return true;
    }
}
