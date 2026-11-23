<?php

namespace App\Http\Controllers;

use App\Http\Requests\Contact\InitiateContactRequest;
use App\Services\ContactReferenceService;
use Illuminate\Http\JsonResponse;

class ContactController extends Controller
{
    public function __construct(
        private readonly ContactReferenceService $contacts,
    ) {}

    public function initiate(InitiateContactRequest $request): JsonResponse
    {
        $result = $this->contacts->initiate(
            $request->user(),
            (int) $request->validated('provider_id'),
        );

        return response()->json($result, 201);
    }
}
