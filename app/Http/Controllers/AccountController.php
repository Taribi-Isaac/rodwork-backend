<?php

namespace App\Http\Controllers;

use App\Http\Requests\Account\CloseAccountRequest;
use App\Services\AccountClosureService;
use Illuminate\Http\JsonResponse;

class AccountController extends Controller
{
    public function __construct(
        private readonly AccountClosureService $closure,
    ) {}

    public function close(CloseAccountRequest $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $reason = $request->validated('reason') ?? null;

        $this->closure->close($user, is_string($reason) ? $reason : null);

        return response()->json(['success' => true]);
    }
}
