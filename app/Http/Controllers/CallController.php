<?php

namespace App\Http\Controllers;

use App\Http\Requests\Call\AuthorizeCallRequest;
use App\Http\Requests\Call\HandoffOutcomeRequest;
use App\Http\Requests\Call\HandoffRequest;
use App\Services\CallAuthorisationService;
use App\Services\CallHandoffService;
use Illuminate\Http\JsonResponse;

class CallController extends Controller
{
    public function __construct(
        private readonly CallAuthorisationService $callAuth,
        private readonly CallHandoffService $handoff,
    ) {}

    public function authorizeCall(AuthorizeCallRequest $request): JsonResponse
    {
        $serviceCategoryId = $request->validated('service_category_id');

        $result = $this->callAuth->authorize(
            $request->user(),
            (int) $request->validated('provider_id'),
            (int) $request->validated('contact_reference_id'),
            $request->validated('client_idempotency_key'),
            (float) $request->validated('customer_lat'),
            (float) $request->validated('customer_lng'),
            $serviceCategoryId !== null ? (int) $serviceCategoryId : null,
        );

        // Deny is HTTP 200 with decision=deny (not 4xx) so clients can show labels.
        return response()->json($result);
    }

    public function handoff(HandoffRequest $request, string $authToken): JsonResponse
    {
        $result = $this->handoff->handoff(
            $request->user(),
            $authToken,
            $request->validated('dialler_handoff_state'),
        );

        return response()->json($result);
    }

    public function handoffOutcome(HandoffOutcomeRequest $request): JsonResponse
    {
        $result = $this->handoff->reportOutcome(
            $request->user(),
            $request->validated('handoff_token'),
            $request->validated('outcome'),
        );

        return response()->json($result);
    }
}
