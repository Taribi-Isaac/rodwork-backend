<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * Domain/API error that always renders as { status, code, message } (+ optional extras).
 */
class ApiException extends Exception
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        public readonly array $extra = [],
    ) {
        parent::__construct($message, $httpStatus);
    }

    public function render(): JsonResponse
    {
        return response()->json(
            array_merge(
                ApiExceptionRenderer::envelopePayload('error', $this->errorCode, $this->getMessage()),
                $this->extra,
            ),
            $this->httpStatus,
        );
    }
}
