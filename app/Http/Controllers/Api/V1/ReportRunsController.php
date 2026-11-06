<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Reports\ReportTypes;
use App\Billing\Services\ReportRunService;
use App\Billing\Support\Page;
use App\Billing\Support\Timestamp;
use App\Http\Controllers\Controller;
use App\Http\Resources\ReportRunResource;
use App\Models\ReportRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReportRunsController extends Controller
{
    public function __construct(private readonly ReportRunService $runs) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(Page::of(ReportRun::query(), $request, ReportRunResource::class));
    }

    public function show(ReportRun $reportRun): ReportRunResource
    {
        return new ReportRunResource($reportRun);
    }

    /** Runs in the queue, so the response is usually still pending: poll the run or wait for reporting.report_run.succeeded. */
    public function store(Request $request): JsonResponse
    {
        $type = $request->input('report_type');
        $timestamp = fn ($attribute, $value, $fail) => Timestamp::isValid($value) || $fail('Invalid timestamp.');

        $data = $request->validate([
            'report_type' => ['required', 'string', Rule::in(ReportTypes::ids())],
            'parameters' => ['nullable', 'array'],
            'parameters.interval_start' => ['nullable', 'integer', 'min:0', $timestamp],
            'parameters.interval_end' => ['nullable', 'integer', 'min:1', $timestamp],
            'parameters.currency' => ['nullable', 'string', 'alpha', 'size:3'],
            'parameters.columns' => ['nullable', 'array', 'max:50'],
            'parameters.columns.*' => ['string', is_string($type) && ReportTypes::exists($type) ? Rule::in(ReportTypes::columns($type)) : 'string'],
        ]);

        $run = $this->runs->create($data['report_type'], $request->input('parameters') ?? []);

        return (new ReportRunResource($run->refresh()))->response()->setStatusCode(200);
    }
}
