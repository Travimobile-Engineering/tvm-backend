<?php

use App\Exceptions\ApiExceptionRegistrar;
use App\Http\Middleware\AgentAuthMiddleware;
use App\Http\Middleware\BurstGuard;
use App\Http\Middleware\CheckAirlineWalletBalance;
use App\Http\Middleware\CheckIpWhitelist;
use App\Http\Middleware\DecryptIds;
use App\Http\Middleware\Emf\EnsureEmfOfficer;
use App\Http\Middleware\Emf\EnsureEmfPermission;
use App\Http\Middleware\ForceProductionKey;
use App\Http\Middleware\ImpersonationThrottle;
use App\Http\Middleware\LoginAttempt;
use App\Http\Middleware\RateLimitByIp;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TransactionPinMiddleware;
use App\Http\Middleware\TransactionReplayShield;
use App\Http\Middleware\ValidateApiKey;
use App\Http\Middleware\ValidateHeader;
use App\Http\Middleware\VerifyPinChange;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Symfony\Component\HttpFoundation\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        $middleware->append(SecurityHeaders::class);

        $middleware->alias([
            'transaction.pin' => TransactionPinMiddleware::class,
            'agent.auth' => AgentAuthMiddleware::class,
            'validate.header' => ValidateHeader::class,
            'impersonation.throttle' => ImpersonationThrottle::class,
            'verify.pin' => VerifyPinChange::class,
            'login.attempt' => LoginAttempt::class,
            'tx.replay' => TransactionReplayShield::class,
            'burst.guard' => BurstGuard::class,
            'decrypt.ids' => DecryptIds::class,
            'validate.api.key' => ValidateApiKey::class,
            'force.production.key' => ForceProductionKey::class,
            'ip.whitelist' => CheckIpWhitelist::class,
            'ip.ratelimit' => RateLimitByIp::class,
            'airline.check.balance' => CheckAirlineWalletBalance::class,
            'emf.auth' => EnsureEmfOfficer::class,
            'emf.can' => EnsureEmfPermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        ApiExceptionRegistrar::register($exceptions);
    })->create();
