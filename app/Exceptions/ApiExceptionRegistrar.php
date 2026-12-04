<?php

namespace App\Exceptions;

use App\Support\Npis\NpisResponseFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Registers the API exception renderers so bootstrap/app.php stays declarative.
 */
final class ApiExceptionRegistrar
{
    public static function register(Exceptions $exceptions): void
    {
        $exceptions->renderable(static fn (NpisApiException $e, Request $request) => self::npisApi($e, $request));
        $exceptions->renderable(static fn (ValidationException $e, Request $request) => self::validation($e, $request));
        $exceptions->renderable(static fn (AuthenticationException $e, Request $request) => self::authentication($e, $request));
        $exceptions->renderable(static fn (ThrottleRequestsException $e, Request $request) => self::throttled($e, $request));
        $exceptions->renderable(static fn (AuthorizationException $e, Request $request) => self::authorization($e, $request));
        $exceptions->renderable(static fn (MethodNotAllowedHttpException $e, Request $request) => self::methodNotAllowed($e, $request));
        $exceptions->renderable(static fn (ModelNotFoundException $e, Request $request) => self::modelNotFound($e, $request));
        $exceptions->renderable(static fn (NotFoundHttpException $e, Request $request) => self::notFound($e, $request));
        $exceptions->reportable(static fn (Throwable $e) => self::report($e));
        $exceptions->renderable(static fn (NotFoundHttpException $e, Request $request) => self::fallbackNotFound($e, $request));
        $exceptions->shouldRenderJsonWhen(static fn (Request $request) => self::shouldRenderJson($request));
    }

    private static function npisApi(NpisApiException $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/v1/*')) {
            return null;
        }

        return self::error($request, $e->status, $e->errorCode, $e->getMessage(), $e->details, $e->retryAfterSeconds);
    }

    private static function validation(ValidationException $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/v1/*')) {
            return null;
        }

        return self::error($request, 422, 'VALIDATION_FAILED', 'Some details need attention.', ['fields' => $e->errors()]);
    }

    private static function authentication(AuthenticationException $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/v1/*')) {
            return null;
        }

        return self::error($request, 401, 'UNAUTHENTICATED', 'Authentication is required.');
    }

    private static function throttled(ThrottleRequestsException $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/v1/*')) {
            return null;
        }

        return self::error($request, 429, 'RATE_LIMITED', 'Too many requests. Try again shortly.', [], (int) ($e->getHeaders()['Retry-After'] ?? 60));
    }

    private static function authorization(AuthorizationException $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/v1/*')) {
            return null;
        }

        return self::error($request, 403, 'FORBIDDEN', 'Your role does not have access to this action.');
    }

    private static function methodNotAllowed(MethodNotAllowedHttpException $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/v1/*')) {
            return null;
        }

        return self::error($request, 405, 'METHOD_NOT_ALLOWED', 'This method is not supported for this endpoint.');
    }

    /**
     * @param  ModelNotFoundException<Model>  $e
     */
    private static function modelNotFound(ModelNotFoundException $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/v1/*')) {
            return null;
        }

        return self::error($request, 404, 'NOT_FOUND', 'Resource not found.');
    }

    private static function notFound(NotFoundHttpException $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/v1/*')) {
            return null;
        }

        return self::error($request, 404, 'NOT_FOUND', 'Resource not found.');
    }

    /**
     * Render a JSON 404 for JSON callers, otherwise let the framework handle it.
     */
    private static function fallbackNotFound(NotFoundHttpException $e, Request $request): JsonResponse
    {
        if ($request->json()) {
            return response()->json(['message' => 'Resource was not Found'], 404);
        }

        throw $e;
    }

    private static function report(Throwable $e): void
    {
        if (! app()->isProduction()) {
            return;
        }

        Log::channel('slack')->error($e->getMessage(), [
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'code' => $e->getCode(),
            'url' => request()->fullUrl(),
            'input' => request()->all(),
        ]);
    }

    private static function shouldRenderJson(Request $request): bool
    {
        return $request->is('api/*') || $request->expectsJson();
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private static function error(Request $request, int $status, string $code, string $message, array $details = [], ?int $retryAfter = null): JsonResponse
    {
        return app(NpisResponseFactory::class)->apiError($request, $status, $code, $message, $details, $retryAfter);
    }
}
