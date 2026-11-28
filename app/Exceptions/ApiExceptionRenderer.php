<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Single API JSON error envelope: { status, code, message }.
 * Never exposes stack traces or internal paths in production responses.
 */
class ApiExceptionRenderer
{
    public static function render(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*') && ! $request->expectsJson()) {
            return null;
        }

        if ($e instanceof PaymentServiceException) {
            return $e->render();
        }

        if ($e instanceof ApiException) {
            return $e->render();
        }

        if ($e instanceof AuthenticationException) {
            return self::envelope(
                status: 'error',
                code: 'unauthenticated',
                message: 'Authentication required.',
                httpStatus: 401,
            );
        }

        if ($e instanceof AuthorizationException || $e instanceof AccessDeniedHttpException) {
            return self::envelope(
                status: 'error',
                code: 'forbidden',
                message: 'You are not authorised to perform this action.',
                httpStatus: 403,
            );
        }

        if ($e instanceof ValidationException) {
            $first = collect($e->errors())->flatten()->first();
            $message = is_string($first) && $first !== ''
                ? $first
                : ($e->getMessage() ?: 'The given data was invalid.');

            return self::envelope(
                status: 'error',
                code: 'validation_failed',
                message: $message,
                httpStatus: 422,
            );
        }

        if ($e instanceof ModelNotFoundException) {
            return self::envelope(
                status: 'error',
                code: 'not_found',
                message: 'Resource not found.',
                httpStatus: 404,
            );
        }

        $httpStatus = $e instanceof HttpExceptionInterface
            ? $e->getStatusCode()
            : 500;

        $code = match ($httpStatus) {
            404 => 'not_found',
            405 => 'method_not_allowed',
            429 => 'too_many_requests',
            default => $httpStatus >= 500 ? 'server_error' : 'http_error',
        };

        $message = $httpStatus >= 500 && ! config('app.debug')
            ? 'An unexpected error occurred.'
            : (self::safeMessage($e) ?: 'An unexpected error occurred.');

        return self::envelope(
            status: 'error',
            code: $code,
            message: $message,
            httpStatus: $httpStatus,
        );
    }

    /**
     * @return array{status: string, code: string, message: string}
     */
    public static function envelopePayload(string $status, string $code, string $message): array
    {
        return [
            'status' => $status,
            'code' => $code,
            'message' => $message,
        ];
    }

    private static function envelope(
        string $status,
        string $code,
        string $message,
        int $httpStatus,
    ): JsonResponse {
        return response()->json(
            self::envelopePayload($status, $code, $message),
            $httpStatus,
        );
    }

    /**
     * Strip filesystem paths from exception messages before returning to clients.
     */
    private static function safeMessage(Throwable $e): string
    {
        $message = $e->getMessage();

        // Remove absolute paths that may leak internal layout.
        $message = preg_replace('#(/[^\s:]+)+#', '[path]', $message) ?? $message;

        return trim($message);
    }
}
