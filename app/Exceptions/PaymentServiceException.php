<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * Sanitized payment-gateway failure. Raw upstream detail is logged only.
 */
class PaymentServiceException extends Exception
{
    public const CODE = 'PAYMENT_SERVICE_UNAVAILABLE';

    public const CLIENT_MESSAGE = 'Payment service temporarily unavailable. Please try again.';

    public function __construct(string $message = self::CLIENT_MESSAGE)
    {
        parent::__construct($message, 503);
    }

    public function render(): JsonResponse
    {
        return response()->json(
            ApiExceptionRenderer::envelopePayload('error', self::CODE, self::CLIENT_MESSAGE),
            503,
        );
    }
}
