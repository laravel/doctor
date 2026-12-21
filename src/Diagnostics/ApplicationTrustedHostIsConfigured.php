<?php

namespace Laravel\Doctor\Diagnostics;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;
use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\EnvironmentMode;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Link;
use Laravel\Doctor\Results\Message;
use Throwable;

class ApplicationTrustedHostIsConfigured extends Diagnostic
{
    public string $name = 'Trusted host is configured';

    public string $group = 'security';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, string|Message>
     */
    protected function messages(): array
    {
        return [
            'configured' => 'Trusted hosts are configured.',
            'not-production' => 'Trusted hosts are only enforced in production.',
            'not-required' => 'No password reset, email verification, or signed routes were found.',
            'not-configured' => Message::make(
                summary: 'Trusted hosts are not configured while using password reset, email verification, or signed URLs.',
                remediation: 'Make sure your web server only accepts your application\'s hostnames, or call $middleware->trustHosts() in bootstrap/app.php.',
            )->link(Link::docs('requests', 'configuring-trusted-hosts')),
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        // TrustHosts is a no-op outside production, so there is nothing to enforce locally.
        if (! EnvironmentMode::current()->isProduction()) {
            return $this->skip('not-production');
        }

        if (! $this->usesPasswordReset() && ! $this->usesEmailVerification() && ! $this->usesSignedRoutes()) {
            return $this->skip('not-required');
        }

        if ($this->trustedHostsAreConfigured()) {
            return $this->pass('configured');
        }

        // Most hosts filter the Host header at the web server, which we cannot see, so this is a warning.
        return $this->warn('not-configured');
    }

    /**
     * Determine if the TrustHosts middleware is registered with at least one host pattern.
     */
    private function trustedHostsAreConfigured(): bool
    {
        try {
            $kernel = app(HttpKernel::class);

            if (! method_exists($kernel, 'getGlobalMiddleware')) {
                return false;
            }

            foreach ($kernel->getGlobalMiddleware() as $middleware) {
                if (is_string($middleware) && is_a($middleware, TrustHosts::class, true)) {
                    return array_filter(app($middleware)->hosts()) !== [];
                }
            }
        } catch (Throwable) {
            //
        }

        return false;
    }

    /**
     * Determine if the application registers a password reset route.
     */
    private function usesPasswordReset(): bool
    {
        return RouteFacade::has('password.reset');
    }

    /**
     * Determine if the user model opts in to email verification.
     */
    private function usesEmailVerification(): bool
    {
        $model = config('auth.providers.users.model');

        return is_string($model) && is_subclass_of($model, MustVerifyEmail::class);
    }

    /**
     * Determine if any route validates URL signatures.
     */
    private function usesSignedRoutes(): bool
    {
        return collect(RouteFacade::getRoutes()->getRoutes())->contains(
            fn (Route $route): bool => collect($route->gatherMiddleware())->contains(
                fn (mixed $middleware): bool => is_string($middleware) && (
                    Str::before($middleware, ':') === 'signed'
                    || is_a(Str::before($middleware, ':'), ValidateSignature::class, true)
                ),
            ),
        );
    }
}
