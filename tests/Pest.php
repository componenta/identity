<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

// The UUID API must either return its result or throw its documented exception.
// Check this in ordinary tests as well as controlled clock and entropy scenarios.
pest()->in('Unit', 'Controlled')
    ->beforeEach(function (): void {
        $source = realpath(getenv('IDENTITY_TEST_SOURCE') ?: __DIR__ . '/../src');
        $previous = set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$previous, $source): bool {
            if (dirname($file) === $source && in_array(basename($file), ['Uuid.php', 'UuidFactory.php'], true)) {
                Assert::fail(sprintf('Unexpected PHP diagnostic in %s on line %d: %s', basename($file), $line, $message));
            }

            return $previous !== null && $previous($level, $message, $file, $line);
        });
    })
    ->afterEach(function (): void {
        restore_error_handler();
    });
