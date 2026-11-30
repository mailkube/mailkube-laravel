<?php

declare(strict_types=1);

namespace Mailkube\Laravel\Tests\Support;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;

/**
 * Laravel's CSRF middleware with its unit-test bypass switched off.
 *
 * The framework's CSRF check waves every request through while the application runs its unit
 * tests, so a test that only puts a route in the `web` group proves nothing about CSRF. Bound in
 * place of the class the `web` group names, this enforces the token exactly as production does.
 *
 * It extends `VerifyCsrfToken` because that class exists on every supported Laravel major: on 12 it
 * is the implementation, on 13 it is a subclass of `PreventRequestForgery`.
 */
final class EnforcedCsrf extends VerifyCsrfToken
{
    /**
     * Report that no unit test is running, so the token is checked.
     */
    protected function runningUnitTests(): bool
    {
        return false;
    }
}
