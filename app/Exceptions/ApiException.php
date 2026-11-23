<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * Domain/API error that always renders as { status, code, message }.
 */
class ApiException extends Exception
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
    ) {
        parent::__construct($message, $httpStatus);
    }

    public function render(): JsonResponse
    {
        return response()->json(
            ApiExceptionRenderer::envelopePayload('error', $this->errorCode, $this->getMessage()),
            $this->httpStatus,
        );
    }
}
