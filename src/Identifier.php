<?php

declare(strict_types=1);

namespace Componenta\Identity;

/**
 * Checks the byte-level input accepted for identifier lookup.
 */
final class Identifier
{
    private function __construct() {}

    public static function isValid(string $identity): bool
    {
        return $identity !== ''
            && strlen($identity) <= 320
            && trim($identity) === $identity
            && preg_match('/[\x00-\x1F\x7F]/', $identity) !== 1;
    }
}
