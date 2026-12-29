<?php

namespace App\Support;

/** LIKE patterns with the person's text matched literally (G5): `%`, `_` and `\` are escaped. */
final class Like
{
    /** MariaDB's default LIKE escape character is `\`. */
    public static function escape(string $text): string
    {
        return addcslashes($text, '%_\\');
    }
}
