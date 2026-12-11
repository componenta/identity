<?php

declare(strict_types=1);

use Componenta\Identity\Identifier;

it('validates lookup identifiers in bytes', function (string $identity, bool $valid): void {
    expect(Identifier::isValid($identity))->toBe($valid);
})->with([
    'mixed case and interior space' => ['Alice Smith@example.test', true],
    '320 bytes of UTF-8' => [str_repeat("\xC3\xA9", 160), true],
    '321 bytes of UTF-8' => [str_repeat("\xC3\xA9", 160) . 'a', false],
    'non-ASCII space at the boundary' => ["\xC2\xA0Alice", true],
    'non-UTF-8 byte' => ["Alice\xFF", true],
    'empty' => ['', false],
    'leading space' => [' Alice', false],
    'trailing space' => ['Alice ', false],
    'embedded NUL' => ["Alice\0Smith", false],
    'embedded line break' => ["Alice\nSmith", false],
    'embedded DEL' => ["Alice\x7FSmith", false],
]);
