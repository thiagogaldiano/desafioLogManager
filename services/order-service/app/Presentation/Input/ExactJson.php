<?php

declare(strict_types=1);

namespace App\Presentation\Input;

use JsonException;
use stdClass;

final class ExactJson
{
    public static function decode(string $json): mixed
    {
        // Validate the original document before quoting numeric tokens.
        json_decode($json, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        $prefix = '__number_'.bin2hex(random_bytes(16)).'_';
        $quoted = preg_replace_callback(
            '~"(?:[^"\\\\]|\\\\.)*"(*SKIP)(*F)|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?~s',
            static fn (array $match): string => '"'.$prefix.$match[0].'"',
            $json,
        );
        if ($quoted === null) {
            throw new JsonException('invalid_json');
        }

        return self::restore(json_decode($quoted, flags: JSON_THROW_ON_ERROR), $prefix);
    }

    private static function restore(mixed $value, string $prefix): mixed
    {
        if (is_string($value) && str_starts_with($value, $prefix)) {
            return new JsonNumber(substr($value, strlen($prefix)));
        }
        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::restore($item, $prefix), $value);
        }
        if ($value instanceof stdClass) {
            foreach (get_object_vars($value) as $key => $item) {
                $value->{$key} = self::restore($item, $prefix);
            }
        }

        return $value;
    }

    public static function canonical(mixed $value): string
    {
        if ($value instanceof JsonNumber) {
            return $value->canonical();
        }
        if (is_array($value)) {
            return '['.implode(',', array_map(self::canonical(...), $value)).']';
        }
        if ($value instanceof stdClass) {
            $members = get_object_vars($value);
            ksort($members, SORT_STRING);
            $fields = [];
            foreach ($members as $key => $item) {
                $fields[] = self::canonical((string) $key).':'.self::canonical($item);
            }

            return '{'.implode(',', $fields).'}';
        }

        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
