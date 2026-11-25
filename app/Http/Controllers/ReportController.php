<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreReportRequest;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;

class ReportController extends Controller
{
    public function __construct(
        private readonly ReportService $reports,
    ) {}

    public function store(StoreReportRequest $request): JsonResponse
    {
        $report = $this->reports->create(
            $request->user(),
            $request->validated(),
        );

        return response()->json([
            'ok' => true,
            'report' => [
                'id' => $report->id,
                'status' => $report->status,
            ],
        ], 201);
    }
}
