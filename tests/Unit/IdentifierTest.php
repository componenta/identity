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

it('rejects exactly the ASCII control bytes inside an identifier even when PCRE is limited', function (): void {
    $jit = ini_set('pcre.jit', '0');
    $limit = ini_set('pcre.backtrack_limit', '0');
    $rejected = [];

    try {
        for ($byte = 0; $byte <= 255; ++$byte) {
            if (!Identifier::isValid('A' . chr($byte) . 'B')) {
                $rejected[] = $byte;
            }
        }
    } finally {
        if ($limit !== false) {
            ini_set('pcre.backtrack_limit', $limit);
        }
        if ($jit !== false) {
            ini_set('pcre.jit', $jit);
        }
    }

    expect($jit)->not->toBeFalse()
        ->and($limit)->not->toBeFalse()
        ->and($rejected)->toBe([...range(0, 31), 127]);
});
