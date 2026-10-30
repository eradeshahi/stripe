<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\TestClockService;
use App\Billing\Support\Page;
use App\Http\Controllers\Controller;
use App\Http\Resources\TestClockResource;
use App\Models\TestClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TestClocksController extends Controller
{
    public function __construct(private readonly TestClockService $clocks) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(Page::of(TestClock::query(), $request, TestClockResource::class));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'frozen_time' => ['required', 'integer', 'min:0', 'max:4102444800'],
            'name' => ['nullable', 'string', 'max:256'],
        ]);

        $clock = $this->clocks->create($this->time($data['frozen_time']), $data['name'] ?? null);

        return (new TestClockResource($clock))->response()->setStatusCode(200);
    }

    public function show(TestClock $clock): TestClockResource
    {
        return new TestClockResource($clock);
    }

    public function advance(Request $request, TestClock $clock): TestClockResource
    {
        $data = $request->validate(['frozen_time' => ['required', 'integer', 'min:0', 'max:4102444800']]);

        return new TestClockResource($this->clocks->advance($clock, $this->time($data['frozen_time'])));
    }

    public function destroy(TestClock $clock): JsonResponse
    {
        $this->clocks->delete($clock);

        return response()->json(['id' => $clock->id, 'object' => 'test_helpers.test_clock', 'deleted' => true]);
    }

    private function time(int $timestamp): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampUTC($timestamp);
    }
}
