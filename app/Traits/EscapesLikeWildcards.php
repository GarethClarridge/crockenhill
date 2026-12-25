<?php

declare(strict_types=1);

namespace App\Traits;

trait EscapesLikeWildcards
{
    /** Emoji and the like, which a utf8mb3 column cannot hold or be compared with. */
    private const string BEYOND_UTF8MB3 = '/[\x{10000}-\x{10FFFF}]/u';

    /**
     * Most of the older tables are utf8mb3. Say so when every searched column can hold emoji.
     */
    protected function escapeLike(string $value, bool $columnsHoldEmoji = false): string
    {
        return addcslashes($columnsHoldEmoji ? $value : $this->comparableText($value), '\\%_');
    }

    /**
     * Emoji become U+FFFD, which matches nothing: MySQL raises an error when it compares them
     * with a utf8mb3 column.
     */
    protected function comparableText(string $value): string
    {
        return preg_replace(self::BEYOND_UTF8MB3, "\u{FFFD}", $value) ?? $value;
    }
}
