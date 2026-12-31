<?php

declare(strict_types=1);

const MINIMUM_PERCENT = 90;

$mode = match ($argv[1] ?? null) {
    '--accept' => 'accept',
    '--diagnostic' => 'diagnostic',
    default => throw new InvalidArgumentException('Choose --accept or --diagnostic.'),
};
$counts = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$fields = ['total', 'assertion_failure', 'test_error', 'survived', 'uncovered', 'unverified'];
if (!is_array($counts) || count($counts) !== count($fields)) {
    throw new InvalidArgumentException('Expected a mutation inventory and five outcome counts.');
}
foreach ($fields as $field) {
    if (!is_int($counts[$field] ?? null) || $counts[$field] < 0) {
        throw new InvalidArgumentException("Invalid count for $field.");
    }
}

$total = $counts['total'];
$confirmed = $counts['assertion_failure'] + $counts['test_error'];
$observed = $confirmed + $counts['survived'];
$complete = $observed > 0
    && $counts['unverified'] === 0
    && $observed + $counts['uncovered'] === $total;
$passed = $complete && $confirmed * 100 >= $total * MINIMUM_PERCENT;

echo json_encode([
    'mode' => $mode,
    'complete' => $complete,
    'passed' => $passed,
    'confirmed' => $confirmed,
    'minimum_percent' => MINIMUM_PERCENT,
    ...$counts,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;

exit($passed || ($mode === 'diagnostic' && $observed > 0) ? 0 : 1);
