<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RequestOtpRequest;
use App\Http\Requests\Auth\VerifyOtpRequest;
use App\Services\OtpService;
use Illuminate\Http\JsonResponse;

class OtpController extends Controller
{
    public function __construct(
        private readonly OtpService $otpService,
    ) {}

    public function request(RequestOtpRequest $request): JsonResponse
    {
        $result = $this->otpService->request($request->validated('phone'));

        return response()->json($result);
    }

    public function verify(VerifyOtpRequest $request): JsonResponse
    {
        $result = $this->otpService->verify(
            $request->validated('phone'),
            $request->validated('code'),
        );

        return response()->json($result);
    }
}
