<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\QuoteService;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\HandlesCatalogRequests;
use App\Http\Controllers\Api\V1\Concerns\ParsesSubscriptionInput;
use App\Http\Controllers\Controller;
use App\Http\Resources\QuoteLineItemResource;
use App\Http\Resources\QuoteResource;
use App\Models\Quote;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class QuotesController extends Controller
{
    use HandlesCatalogRequests, ParsesSubscriptionInput;

    private const EXPANDABLE = ['line_items', 'customer', 'subscription', 'invoice'];

    private const STATUSES = ['draft', 'open', 'accepted', 'canceled'];

    public function __construct(private readonly QuoteService $quotes) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        $status = Page::filter($request, 'status');

        if ($status !== null && ! in_array($status, self::STATUSES, true)) {
            throw BillingException::invalid('Invalid status filter.', 'status');
        }

        $query = Quote::query()
            ->with(array_diff(Expand::relations($request), ['lineItems']))
            ->when(Expand::has($request, 'line_items'), fn ($q) => $q->with('lineItems'))
            ->when(Page::filter($request, 'customer'), fn ($q, $id) => $q->where('customer_id', $id))
            ->when($status, fn ($q, $status) => $q->where('status', $status));

        return response()->json(Page::of($query, $request, QuoteResource::class));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->respond($this->mutate($request, self::EXPANDABLE, fn () => $this->quotes->create($this->input($request))));
    }

    public function show(Request $request, Quote $quote): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE);

        return $this->respond($this->quotes->refresh($quote));
    }

    public function update(Request $request, Quote $quote): JsonResponse
    {
        return $this->respond($this->mutate($request, self::EXPANDABLE, fn () => $this->quotes->update($quote, $this->input($request))));
    }

    public function finalize(Request $request, Quote $quote): JsonResponse
    {
        return $this->respond($this->mutate($request, self::EXPANDABLE, fn () => $this->quotes->finalize($quote, $this->input($request))));
    }

    public function accept(Request $request, Quote $quote): JsonResponse
    {
        return $this->respond($this->mutate($request, self::EXPANDABLE, fn () => $this->quotes->accept($quote)));
    }

    public function cancel(Request $request, Quote $quote): JsonResponse
    {
        return $this->respond($this->mutate($request, self::EXPANDABLE, fn () => $this->quotes->cancel($quote)));
    }

    public function lineItems(Request $request, Quote $quote): JsonResponse
    {
        Expand::parse($request, ['price'], list: true);
        $items = $quote->lineItems()->with(Expand::has($request, 'price') ? ['price'] : [])->get();

        return response()->json([
            'object' => 'list',
            'data' => QuoteLineItemResource::collection($items)->resolve($request),
            'has_more' => false,
            'url' => "/v1/quotes/{$quote->id}/line_items",
        ]);
    }

    /** What the first invoice will bill: recurring lines count as zero while a trial or effective_date defers them. */
    public function computedUpfrontLineItems(Request $request, Quote $quote): JsonResponse
    {
        Expand::parse($request, [], list: true);

        return response()->json([
            'object' => 'list',
            'data' => array_map(fn (array $line) => ['object' => 'item'] + $line, $quote->computed['upfront']['lines'] ?? []),
            'has_more' => false,
            'url' => "/v1/quotes/{$quote->id}/computed_upfront_line_items",
        ]);
    }

    public function pdf(Quote $quote): Response
    {
        if (! $quote->number) {
            throw new BillingException('Only finalized quotes have a PDF.', errorCode: 'quote_not_finalized');
        }

        $quote->load(['lineItems', 'customer']);
        $pdf = Pdf::loadView('hosted.pdf-quote', ['quote' => $quote, 'account' => $quote->account, 'testMode' => ! $quote->livemode])->output();

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"quote-{$quote->number}.pdf\""]);
    }

    private function respond(Quote $quote): JsonResponse
    {
        return QuoteResource::make($quote)->response()->setStatusCode(200);
    }
}
