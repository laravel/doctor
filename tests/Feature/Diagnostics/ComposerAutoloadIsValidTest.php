<?php

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Laravel\Doctor\Diagnostics\ComposerAutoloadIsValid;
use Laravel\Doctor\Results\DiagnosticResult;

function doctor_composer_autoload_base_path(): string
{
    $basePath = sys_get_temp_dir().'/laravel-doctor-composer-autoload-'.str_replace('.', '', uniqid('', true));

    mkdir($basePath, 0775, true);

    return $basePath;
}

it('checks Composer autoload validity with a strict dry run', function (): void {
    $basePath = doctor_composer_autoload_base_path();
    mkdir($basePath.'/vendor');
    file_put_contents($basePath.'/composer.json', '{}');
    file_put_contents($basePath.'/vendor/autoload.php', '<?php');

    $this->app->setBasePath($basePath);

    Process::fake([
        '*' => Process::result(
            output: 'Class App\\Foo located in ./app/Bar.php does not comply with psr-4 autoloading standard.',
            exitCode: 1,
        ),
    ]);

    $result = (new ComposerAutoloadIsValid)->check();

    Process::assertRan(fn (PendingProcess $process): bool => $process->command === [
        'composer',
        'dump-autoload',
        '--dry-run',
        '--optimize',
        '--strict-psr',
        '--strict-ambiguous',
        '--no-interaction',
    ] && $process->path === $basePath);

    expect($result->status->value)->toBe('fail')
        ->and($result->details)->toContain('does not comply with psr-4')
        ->and($result->confirmation)->toBe('Regenerate Composer autoload files using `composer dump-autoload`?')
        ->and($result->remediation)->toBe('Regenerate Composer autoload files with `composer dump-autoload`.');
});

function doctor_composer_autoload_fake_result(int $exitCode, string ...$lines): void
{
    $basePath = doctor_composer_autoload_base_path();
    mkdir($basePath.'/vendor');
    file_put_contents($basePath.'/composer.json', '{}');
    file_put_contents($basePath.'/vendor/autoload.php', '<?php');

    app()->setBasePath($basePath);

    Process::fake([
        '*' => Process::result(errorOutput: implode("\n", $lines), exitCode: $exitCode),
    ]);
}

it('passes when only classes built into PHP are ambiguous', function (): void {
    doctor_composer_autoload_fake_result(2,
        'Warning: Ambiguous class resolution, "Stringable" was found in both "a.php" and "b.php", the first will be used.',
        'Warning: Ambiguous class resolution, "ValueError" was found 3x: in "a.php", "b.php" and "c.php", the first will be used.',
    );

    expect((new ComposerAutoloadIsValid)->check()->status->value)->toBe('pass');
});

it('fails when a class that is not built into PHP is ambiguous', function (): void {
    doctor_composer_autoload_fake_result(2,
        'Warning: Ambiguous class resolution, "Stringable" was found in both "a.php" and "b.php", the first will be used.',
        'Warning: Ambiguous class resolution, "App\Models\Invoice" was found in both "a.php" and "b.php", the first will be used.',
    );

    $result = (new ComposerAutoloadIsValid)->check();

    expect($result->status->value)->toBe('fail')
        ->and($result->details)->toContain('App\Models\Invoice');
});

it('fails when the ambiguous classes cannot be determined', function (): void {
    doctor_composer_autoload_fake_result(2, 'Something went wrong.');

    expect((new ComposerAutoloadIsValid)->check()->status->value)->toBe('fail');
});

it('fails on PSR-4 violations when only classes built into PHP are ambiguous', function (): void {
    doctor_composer_autoload_fake_result(1,
        'Warning: Ambiguous class resolution, "Stringable" was found in both "a.php" and "b.php", the first will be used.',
        'Class App\Foo located in ./app/Bar.php does not comply with psr-4 autoloading standard.',
    );

    expect((new ComposerAutoloadIsValid)->check()->status->value)->toBe('fail');
});

it('fixes autoload files when only classes built into PHP are ambiguous', function (): void {
    doctor_composer_autoload_fake_result(2,
        'Warning: Ambiguous class resolution, "Stringable" was found in both "a.php" and "b.php", the first will be used.',
    );

    $fix = (new ComposerAutoloadIsValid)->fix(DiagnosticResult::fail('autoload'));

    expect($fix->status->value)->toBe('pass');
});

it('regenerates Composer autoload files when fixed', function (): void {
    $basePath = doctor_composer_autoload_base_path();
    file_put_contents($basePath.'/composer.json', '{}');

    $this->app->setBasePath($basePath);

    Process::fake([
        '*' => Process::result(output: 'Generated autoload files'),
    ]);

    $fix = (new ComposerAutoloadIsValid)->fix(DiagnosticResult::fail('autoload'));

    Process::assertRan(fn (PendingProcess $process): bool => $process->command === [
        'composer',
        'dump-autoload',
        '--optimize',
        '--strict-psr',
        '--strict-ambiguous',
        '--no-interaction',
    ] && $process->path === $basePath);

    expect($fix->status->value)->toBe('pass');
});
