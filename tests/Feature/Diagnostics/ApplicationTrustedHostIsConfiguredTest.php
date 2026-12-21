<?php

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Support\Facades\Route;
use Laravel\Doctor\Diagnostics\ApplicationTrustedHostIsConfigured;
use Laravel\Doctor\Results\Status;

function enableTrustedHosts(array|callable|null $hosts = null, bool $subdomains = true, string $middleware = TrustHosts::class): void
{
    if (! is_null($hosts)) {
        TrustHosts::at($hosts, $subdomains);
    }

    app(HttpKernel::class)->prependMiddleware($middleware);
}

function addPasswordResetRoute(): void
{
    Route::get('/reset/{token}', fn () => '')->name('password.reset');
    Route::getRoutes()->refreshNameLookups();
}

beforeEach(function (): void {
    TrustHosts::flushState();

    $kernel = app(HttpKernel::class);
    $kernel->setGlobalMiddleware(array_values(array_filter(
        $kernel->getGlobalMiddleware(),
        fn (mixed $middleware): bool => ! (is_string($middleware) && is_a($middleware, TrustHosts::class, true)),
    )));

    $this->app->detectEnvironment(fn (): string => 'production');
    config(['auth.providers.users.model' => TrustedHostPlainUser::class]);
});

it('skips outside production because trusted hosts are not enforced there', function (): void {
    $this->app->detectEnvironment(fn (): string => 'local');
    addPasswordResetRoute();

    $result = (new ApplicationTrustedHostIsConfigured)->check();

    expect($result->status)->toBe(Status::Skip)
        ->and($result->summary)->toBe('Trusted hosts are only enforced in production.');
});

it('skips when no password reset, email verification, or signed routes exist', function (): void {
    $result = (new ApplicationTrustedHostIsConfigured)->check();

    expect($result->status)->toBe(Status::Skip)
        ->and($result->summary)->toBe('No password reset, email verification, or signed routes were found.');
});

it('does not treat the default password broker config as password reset usage', function (): void {
    expect(config('auth.passwords.users'))->not->toBeNull();

    expect((new ApplicationTrustedHostIsConfigured)->check()->status)->toBe(Status::Skip);
});

it('warns when a password reset route exists without trusted hosts', function (): void {
    addPasswordResetRoute();

    $result = (new ApplicationTrustedHostIsConfigured)->check();

    expect($result->status)->toBe(Status::Warn)
        ->and($result->summary)->toBe('Trusted hosts are not configured while using password reset, email verification, or signed URLs.')
        ->and($result->links[0]->url)->toBe('https://laravel.com/docs/requests#configuring-trusted-hosts');
});

it('warns when the user model implements MustVerifyEmail', function (): void {
    config(['auth.providers.users.model' => TrustedHostVerifiedUser::class]);

    expect((new ApplicationTrustedHostIsConfigured)->check()->status)->toBe(Status::Warn);
});

it('warns when a route uses signed middleware', function (string $middleware): void {
    Route::get('/signed', fn () => '')->middleware($middleware);

    expect((new ApplicationTrustedHostIsConfigured)->check()->status)->toBe(Status::Warn);
})->with([
    'alias' => 'signed',
    'relative alias' => 'signed:relative',
    'class' => ValidateSignature::class,
    'subclass' => TrustedHostCustomValidateSignature::class,
]);

it('passes when trusted hosts are configured', function (array|Closure $hosts): void {
    addPasswordResetRoute();
    enableTrustedHosts($hosts);

    $result = (new ApplicationTrustedHostIsConfigured)->check();

    expect($result->status)->toBe(Status::Pass)
        ->and($result->summary)->toBe('Trusted hosts are configured.');
})->with([
    'array' => [['example.com']],
    'callable' => [fn () => fn () => ['example.com', 'another.com']],
]);

it('passes when the middleware is enabled and falls back to the app url', function (): void {
    addPasswordResetRoute();
    config(['app.url' => 'https://example.com']);
    enableTrustedHosts();

    expect((new ApplicationTrustedHostIsConfigured)->check()->status)->toBe(Status::Pass);
});

it('passes when a subclass of the trust hosts middleware is registered', function (): void {
    addPasswordResetRoute();
    enableTrustedHosts(['example.com'], middleware: TrustedHostCustomTrustHosts::class);

    expect((new ApplicationTrustedHostIsConfigured)->check()->status)->toBe(Status::Pass);
});

it('warns when hosts are set but the middleware is not registered', function (): void {
    addPasswordResetRoute();
    TrustHosts::at(['example.com']);

    expect((new ApplicationTrustedHostIsConfigured)->check()->status)->toBe(Status::Warn);
});

it('warns when the middleware is enabled but no host pattern resolves', function (): void {
    addPasswordResetRoute();
    config(['app.url' => '']);
    enableTrustedHosts();

    expect((new ApplicationTrustedHostIsConfigured)->check()->status)->toBe(Status::Warn);
});

class TrustedHostCustomTrustHosts extends TrustHosts {}

class TrustedHostCustomValidateSignature extends ValidateSignature {}

class TrustedHostPlainUser extends Authenticatable {}

class TrustedHostVerifiedUser extends Authenticatable implements MustVerifyEmail
{
    use Illuminate\Auth\MustVerifyEmail;
}
