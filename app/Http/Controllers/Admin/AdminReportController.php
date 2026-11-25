<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ResolveReportRequest;
use App\Models\Report;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminReportController extends Controller
{
    public function __construct(
        private readonly ReportService $reports,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $list = $this->reports->listPending($request->user());

        return response()->json([
            'data' => $list,
        ]);
    }

    public function resolve(ResolveReportRequest $request, Report $report): JsonResponse
    {
        $updated = $this->reports->resolve(
            $request->user(),
            $report,
            $request->validated(),
        );

        return response()->json([
            'report' => $this->reports->adminPayload($updated),
        ]);
    }
}
