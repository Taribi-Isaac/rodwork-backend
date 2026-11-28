<?php

namespace App\Http\Controllers;

use App\Http\Requests\User\UpdateFcmTokenRequest;
use Illuminate\Http\JsonResponse;

class FcmTokenController extends Controller
{
    public function store(UpdateFcmTokenRequest $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $token = (string) $request->validated('token');

        $user->forceFill(['fcm_token' => $token])->save();

        return response()->json(['success' => true]);
    }
}
