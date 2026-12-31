<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * @param array<string, int> $counts
 * @return array{int, array<string, mixed>}
 */
function runIdentityMutationReport(array $counts, string $mode = '--accept'): array
{
    $process = new Process([PHP_BINARY, dirname(__DIR__) . '/Quality/mutation-report.php', $mode]);
    $process->setInput(json_encode($counts, JSON_THROW_ON_ERROR));
    $status = $process->run();

    return [$status, json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR)];
}

it('accepts verified detections at exactly ninety percent of all mutations', function (): void {
    [$status, $report] = runIdentityMutationReport([
        'total' => 20, 'assertion_failure' => 16, 'test_error' => 2,
        'survived' => 1, 'uncovered' => 1, 'unverified' => 0,
    ]);

    expect($status)->toBe(0)
        ->and($report['complete'])->toBeTrue()
        ->and($report['passed'])->toBeTrue()
        ->and($report['total'])->toBe(20)
        ->and($report['confirmed'])->toBe(18)
        ->and($report['survived'])->toBe(1)
        ->and($report['uncovered'])->toBe(1);
});

it('keeps unverified results in the denominator and permits only explicit diagnostics', function (): void {
    $incomplete = [
        'total' => 10, 'assertion_failure' => 9, 'test_error' => 0,
        'survived' => 0, 'uncovered' => 0, 'unverified' => 1,
    ];
    [$accepted, $report] = runIdentityMutationReport($incomplete);
    [$diagnostic, $details] = runIdentityMutationReport($incomplete, '--diagnostic');

    expect($accepted)->toBe(1)
        ->and($report['confirmed'])->toBe(9)
        ->and($report['total'])->toBe(10)
        ->and($report['unverified'])->toBe(1)
        ->and($report['complete'])->toBeFalse()
        ->and($report['passed'])->toBeFalse()
        ->and($diagnostic)->toBe(0)
        ->and($details['mode'])->toBe('diagnostic')
        ->and($details['passed'])->toBeFalse();
});

it('rejects a run without any verified worker even in diagnostic mode', function (int $total): void {
    $counts = [
        'total' => $total, 'assertion_failure' => 0, 'test_error' => 0,
        'survived' => 0, 'uncovered' => $total, 'unverified' => 0,
    ];
    [$accepted, $report] = runIdentityMutationReport($counts);
    [$diagnostic] = runIdentityMutationReport($counts, '--diagnostic');

    expect($accepted)->toBe(1)
        ->and($report['complete'])->toBeFalse()
        ->and($report['passed'])->toBeFalse()
        ->and($report['confirmed'])->toBe(0)
        ->and($diagnostic)->toBe(1);
})->with([0, 3]);

it('rejects category totals that do not match the generated inventory', function (): void {
    [$status, $report] = runIdentityMutationReport([
        'total' => 10, 'assertion_failure' => 9, 'test_error' => 0,
        'survived' => 0, 'uncovered' => 0, 'unverified' => 0,
    ]);

    expect($status)->toBe(1)
        ->and($report['complete'])->toBeFalse()
        ->and($report['passed'])->toBeFalse()
        ->and($report['total'])->toBe(10);
});

it('rejects a complete report just below the minimum without rounding it up', function (): void {
    [$status, $report] = runIdentityMutationReport([
        'total' => 10001, 'assertion_failure' => 9000, 'test_error' => 0,
        'survived' => 1, 'uncovered' => 1000, 'unverified' => 0,
    ]);

    expect($status)->toBe(1)
        ->and($report['complete'])->toBeTrue()
        ->and($report['minimum_percent'])->toBe(90)
        ->and($report['passed'])->toBeFalse();
});
