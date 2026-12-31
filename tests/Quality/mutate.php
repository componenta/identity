<?php

declare(strict_types=1);

use Pest\Kernel;
use Pest\Mutate\Contracts\MutationTestRunner;
use Pest\Mutate\Event\Events\TestSuite\FinishMutationSuite;
use Pest\Mutate\Event\Events\TestSuite\FinishMutationSuiteSubscriber;
use Pest\Mutate\Event\Events\TestSuite\StartMutationGeneration;
use Pest\Mutate\Event\Events\TestSuite\StartMutationGenerationSubscriber;
use Pest\Mutate\Event\Facade;
use Pest\Mutate\Plugins\Mutate;
use Pest\Mutate\Support\MutationTestResult;
use Pest\Mutate\Support\StreamWrapper;
use Pest\Support\Container;
use Pest\TestSuite;
use PHPUnit\TestRunner\TestResult\Facade as TestResult;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
if (filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOL)) {
    throw new RuntimeException('Disable CLI OPcache for mutation testing.');
}
require $root . '/vendor/autoload.php';
$_SERVER['COLLISION_PRINTER'] = 'DefaultPrinter';
$GLOBALS['_composer_bin_dir'] = $root . '/vendor/bin';
$arguments = $_SERVER['argv'];
$mode = in_array('--diagnostic', $arguments, true) ? '--diagnostic' : '--accept';
$arguments = array_values(array_diff($arguments, ['--diagnostic']));
$_SERVER['argv'] = $arguments;
$verification = null;
$source = getenv(Mutate::ENV_MUTATION_TESTING);
$replacement = getenv(Mutate::ENV_MUTATION_FILE);
$isWorker = $source !== false;
$directory = getenv('IDENTITY_MUTATION_WORKERS');
if (!$isWorker && in_array('--mutate', $arguments, true)) {
    // An interrupted run must not leave the previous run's verdict in place.
    $reportPath = __DIR__ . '/mutation-report.json';
    if (is_file($reportPath) && !unlink($reportPath)) {
        throw new RuntimeException('Cannot clear the previous mutation report.');
    }
    $directory = sys_get_temp_dir() . '/identity-mutation-' . bin2hex(random_bytes(8));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Cannot create worker report directory.');
    }
    putenv('IDENTITY_MUTATION_WORKERS=' . $directory);
    $_SERVER['IDENTITY_MUTATION_WORKERS'] = $_ENV['IDENTITY_MUTATION_WORKERS'] = $directory;
    register_shutdown_function(static function () use ($directory): void {
        foreach (glob($directory . '/*.json') as $file) {
            unlink($file);
        }
        rmdir($directory);
    });
}

if ($isWorker) {
    // Mutate 4.0.1 passes literal quoted selectors. Use the entire small
    // deterministic suite instead: no empty filtered runs or lost datasets.
    // Keep --bail to stop after the first observed test failure.
    $arguments = array_values(array_filter(
        $arguments,
        static fn (string $argument): bool => !str_starts_with($argument, '--filter='),
    ));
    $_SERVER['argv'] = $arguments;
    register_shutdown_function(static function (): void {
        if (class_exists(StreamWrapper::class, false)) {
            StreamWrapper::disable();
        }
    });
}

$kernel = Kernel::boot(TestSuite::getInstance($root, 'tests'), new ArgvInput($arguments), new ConsoleOutput(ConsoleOutput::VERBOSITY_NORMAL, false));
if ($isWorker) {
    if ($directory === false || $replacement === false || !is_dir($directory)) {
        throw new RuntimeException('Missing mutation worker metadata.');
    }
    // Check the substituted file before executing tests. A worker that
    // never reaches the result recorder must not count as a detected fault.
    $hash = hash_file('sha256', $source);
    if ($hash === false || $hash !== hash_file('sha256', $replacement)) {
        throw new RuntimeException('Requested source replacement was not installed.');
    }
} elseif ($directory !== false && in_array('--mutate', $arguments, true)) {
    // Use the identical deterministic suite for every worker, including
    // declarations for which line coverage cannot select a test.
    $command = [PHP_BINARY, '-d', 'opcache.enable_cli=0', __FILE__, '--configuration=' . $root . '/phpunit.mutation.xml'];
    Facade::instance()->registerSubscribers(new class($root, $directory, $command) implements StartMutationGenerationSubscriber {
        /** @param list<string> $command */
        public function __construct(private readonly string $root, private readonly string $directory, private readonly array $command) {}

        public function notify(StartMutationGeneration $event): void
        {
            // Pest uses argv[0] directly as an executable. This adapter is a
            // PHP script, so explicitly include the interpreter and settings.
            $command = $this->command;
            Container::getInstance()->get(MutationTestRunner::class)->setOriginalArguments($command);

            // Verify the actual worker path with a behavior-preserving
            // substitution and the same literal quoted filter as Pest.
            $source = $this->root . '/src/UuidFactory.php';
            $replacement = $this->directory . '/control.php';
            $original = file_get_contents($source);
            if (!is_string($original) || file_put_contents($replacement, $original . "\n// Mutation worker control.\n") === false) {
                throw new RuntimeException('Cannot prepare mutation worker control.');
            }
            try {
                $process = new Process([...$command, '--bail', '--filter="matches the RFC A.3 random UUID vector"'], $this->root, [
                    Mutate::ENV_MUTATION_TESTING => $source,
                    Mutate::ENV_MUTATION_FILE => $replacement,
                    'XDEBUG_MODE' => 'off',
                ], timeout: 30);
                $process->mustRun();
                $key = hash('sha256', $source . "\0" . $replacement);
                $record = json_decode(file_get_contents($this->directory . '/' . $key . '.json'), true, flags: JSON_THROW_ON_ERROR);
                if ($record['status'] !== 0 || $record['tests'] < 1 || $record['failures'] || $record['errors'] || $record['skipped'] || $record['issues']) {
                    throw new RuntimeException('Behavior-preserving mutation control did not pass.');
                }
                unlink($this->directory . '/' . $key . '.json');
                fwrite(STDERR, "\nMutation worker control passed (" . $record['tests'] . " actual tests).\n");
            } finally {
                unlink($replacement);
            }

            // Coverage has already been collected by the parent.
            putenv('XDEBUG_MODE=off');
            $_SERVER['XDEBUG_MODE'] = $_ENV['XDEBUG_MODE'] = 'off';
        }
    }, $verification = new class($directory, $mode, $command) implements FinishMutationSuiteSubscriber {
        // A missing finish event must never be treated as a verified run.
        public int $exitCode = 1;

        /** @param list<string> $command */
        public function __construct(private readonly string $directory, private readonly string $mode, private readonly array $command) {}

        public function notify(FinishMutationSuite $event): void
        {
            $counts = ['assertion_failure' => 0, 'test_error' => 0, 'survived' => 0, 'uncovered' => 0, 'unverified' => 0];
            $unverified = [];
            $additional = 0;
            foreach ($event->mutationSuite->repository->all() as $collection) {
                foreach ($collection->tests() as $test) {
                    $mutation = $test->mutation;
                    $outcome = $test->result();
                    $key = hash('sha256', $mutation->file->getRealPath() . "\0" . $mutation->modifiedSourcePath);
                    $path = $this->directory . '/' . $key . '.json';
                    $status = null;
                    if ($outcome === MutationTestResult::Uncovered) {
                        // Xdebug cannot attribute enum cases and constants to tests.
                        // Execute the real substitution before assigning an outcome.
                        ++$additional;
                        $worker = new Process([...$this->command, '--bail'], dirname(__DIR__, 2), [
                            Mutate::ENV_MUTATION_TESTING => $mutation->file->getRealPath(),
                            Mutate::ENV_MUTATION_FILE => $mutation->modifiedSourcePath,
                            'XDEBUG_MODE' => 'off',
                        ], timeout: 30);
                        try {
                            $status = $worker->run();
                            $outcome = match ($status) {
                                0 => MutationTestResult::Untested,
                                1, 2 => MutationTestResult::Tested,
                                default => MutationTestResult::None,
                            };
                        } catch (ProcessTimedOutException) {
                            $outcome = MutationTestResult::Timeout;
                        }
                    }
                    $record = is_file($path) ? json_decode(file_get_contents($path), true) : null;
                    $category = 'unverified';
                    if (is_array($record)
                        && is_int($record['tests'] ?? null) && $record['tests'] > 0
                        && is_int($record['failures'] ?? null) && $record['failures'] >= 0
                        && is_int($record['errors'] ?? null) && $record['errors'] >= 0
                        && ($record['skipped'] ?? null) === false
                        && ($record['issues'] ?? null) === false
                        && is_int($record['status'] ?? null)
                        && ($status === null || $record['status'] === $status)
                    ) {
                        if ($outcome === MutationTestResult::Tested && in_array($record['status'], [1, 2], true)) {
                            if ($record['failures'] > 0 && $record['errors'] === 0) {
                                $category = 'assertion_failure';
                            } elseif ($record['errors'] > 0) {
                                $category = 'test_error';
                            }
                        } elseif ($outcome === MutationTestResult::Untested && $record['status'] === 0 && $record['failures'] === 0 && $record['errors'] === 0) {
                            $category = 'survived';
                        }
                    }
                    ++$counts[$category];
                    if ($category === 'unverified') {
                        $unverified[] = [
                            'id' => $test->getId(),
                            'file' => $mutation->file->getFilename(),
                            'line' => $mutation->startLine,
                            'operator' => $mutation->mutator,
                            'result' => $outcome->value,
                            'record' => $record,
                        ];
                    }
                }
            }
            fwrite(STDERR, "\nAdditional full-suite workers for uncovered mutations: " . $additional . "\n");
            fwrite(STDERR, "Verified mutation worker outcomes: " . json_encode($counts, JSON_THROW_ON_ERROR) . "\n");
            if ($unverified !== []) {
                // These results are not kills. Some mutations cause a fatal
                // error before the runner can record an outcome. Keep them
                // separate instead of manufacturing a higher mutation score.
                foreach ($unverified as $entry) {
                    fwrite(STDERR, 'UNVERIFIED: ' . json_encode($entry, JSON_THROW_ON_ERROR) . "\n");
                }
                fwrite(STDERR, "Full mutation report is incomplete; Pest's raw score is diagnostic only. Unverified outcomes are NOT confirmed kills.\n");
            }

            $command = new Process([PHP_BINARY, __DIR__ . '/mutation-report.php', $this->mode]);
            $command->setInput(json_encode(['total' => $event->mutationSuite->repository->total(), ...$counts], JSON_THROW_ON_ERROR));
            $status = $command->run();
            $summary = $command->getOutput();
            if ($summary === '') {
                throw new RuntimeException('No verified mutation summary. ' . $command->getErrorOutput());
            }
            $report = json_decode($summary, true, flags: JSON_THROW_ON_ERROR);
            $report['initially_uncovered'] = $additional;
            $summary = json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
            if (file_put_contents(__DIR__ . '/mutation-report.json', $summary) !== strlen($summary)) {
                throw new RuntimeException('Cannot save verified mutation summary.');
            }
            fwrite(STDERR, $summary);
            $this->exitCode = $status;
        }
    });
}

$status = $kernel->handle($arguments, $arguments);
if ($isWorker) {
    $result = TestResult::result();
    $record = [
        'status' => $status,
        'tests' => $result->numberOfTestsRun(),
        'failures' => $result->numberOfTestFailedEvents(),
        'errors' => $result->numberOfTestErroredEvents(),
        'skipped' => $result->hasSkippedTests() || $result->hasTestSuiteSkippedEvents(),
        'issues' => $result->hasIssues(),
    ];
    $key = hash('sha256', $source . "\0" . $replacement);
    if (file_put_contents($directory . '/' . $key . '.json', json_encode($record, JSON_THROW_ON_ERROR)) === false) {
        throw new RuntimeException('Cannot record mutation test execution.');
    }
}
exit($status !== 0 ? $status : ($verification->exitCode ?? 0));
