<?php

namespace App\Http\Controllers;

use App\Http\Requests\Account\CancelClosureRequest;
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
        $reason = (string) $request->validated('reason');

        $result = $this->closure->requestClosure($user, $reason);

        return response()->json($result);
    }

    public function cancelClosure(CancelClosureRequest $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $this->closure->cancelClosure($user);

        return response()->json(['success' => true]);
    }
}
