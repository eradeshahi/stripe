<?php

namespace App\Http\Controllers\Api\V1;

use App\Billing\Exceptions\BillingException;
use App\Billing\Services\CreditNoteService;
use App\Billing\Support\Expand;
use App\Billing\Support\Page;
use App\Http\Controllers\Api\V1\Concerns\ParsesInvoiceInput;
use App\Http\Controllers\Api\V1\Concerns\RejectsUnknownParameters;
use App\Http\Controllers\Controller;
use App\Http\Resources\CreditNoteLineResource;
use App\Http\Resources\CreditNoteResource;
use App\Http\Rules\Metadata;
use App\Http\Rules\TenantExists;
use App\Models\CreditNote;
use App\Models\Invoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CreditNotesController extends Controller
{
    use ParsesInvoiceInput, RejectsUnknownParameters;

    private const EXPANDABLE = ['customer', 'invoice'];

    private const FIELDS = [
        'invoice', 'amount', 'lines', 'reason', 'memo', 'metadata', 'effective_at', 'credit_amount', 'refund_amount',
        'refund_reference', 'refunds', 'out_of_band_amount',
    ];

    public function __construct(private readonly CreditNoteService $notes) {}

    public function index(Request $request): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE, list: true);

        $query = CreditNote::query()
            ->with(Expand::relations($request))
            ->when($request->query('invoice'), fn ($q, $id) => $q->where('invoice_id', $id))
            ->when($request->query('customer'), fn ($q, $id) => $q->where('customer_id', $id));

        return response()->json(Page::of($query, $request, CreditNoteResource::class));
    }

    public function show(Request $request, string $note): JsonResponse
    {
        Expand::parse($request, self::EXPANDABLE);

        return $this->respond($this->find($note)->load(Expand::relations($request)));
    }

    public function store(Request $request): JsonResponse
    {
        $this->rejectUnknown($request, [...self::FIELDS, 'email_type']);
        $data = $this->input($request);

        return $this->respond($this->notes->create($this->invoice($data), $data));
    }

    public function preview(Request $request): JsonResponse
    {
        $data = $this->input($request);

        return $this->respond($this->notes->preview($this->invoice($data), $data));
    }

    public function previewLines(Request $request): JsonResponse
    {
        $data = $this->input($request);
        $note = $this->notes->preview($this->invoice($data), $data);

        return response()->json([
            'object' => 'list',
            'data' => CreditNoteLineResource::collection($note->lines)->resolve($request),
            'has_more' => false,
            'url' => '/v1/credit_notes/preview/lines',
        ]);
    }

    public function update(Request $request, string $note): JsonResponse
    {
        $this->rejectUnknown($request, ['memo', 'metadata']);
        $data = $request->validate(['memo' => ['nullable', 'string', 'max:5000'], 'metadata' => ['nullable', new Metadata]]);

        return $this->respond($this->notes->update($this->find($note), array_intersect_key($data, $request->all())));
    }

    public function void(string $note): JsonResponse
    {
        return $this->respond($this->notes->void($this->find($note)));
    }

    public function lines(Request $request, string $note): JsonResponse
    {
        $note = $this->find($note);

        return response()->json(Page::of($note->lines()->getQuery(), $request, CreditNoteLineResource::class, "/v1/credit_notes/{$note->id}/lines"));
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        $input = $request->isMethod('GET') ? $request->query() : $request->all();
        unset($input['expand']);

        $data = validator($input, [
            'invoice' => ['required', 'string', new TenantExists(Invoice::class)],
            'amount' => ['nullable', 'integer', 'min:1', 'max:999999999999'],
            'lines' => ['nullable', 'array', 'max:250'],
            'lines.*.type' => ['nullable', Rule::in(['invoice_line_item', 'custom_line_item'])],
            'lines.*.invoice_line_item' => ['nullable', 'string'],
            'lines.*.quantity' => ['nullable', 'integer', 'min:1'],
            'lines.*.amount' => ['nullable', 'integer', 'between:-999999999999,999999999999'],
            'lines.*.description' => ['nullable', 'string', 'max:5000'],
            'lines.*.unit_amount' => ['nullable', 'integer', 'min:0'],
            'lines.*.tax_rates' => ['nullable', 'array', 'max:10'],
            'lines.*.tax_rates.*' => ['string'],
            'reason' => ['nullable', Rule::in(['duplicate', 'fraudulent', 'order_change', 'product_unsatisfactory'])],
            'memo' => ['nullable', 'string', 'max:5000'],
            'metadata' => ['nullable', new Metadata],
            'effective_at' => ['nullable', 'integer'],
            'credit_amount' => ['nullable', 'integer', 'min:0'],
            'refund_amount' => ['nullable', 'integer', 'min:0'],
            'refund_reference' => ['nullable', 'string', 'max:255'],
            'refunds' => ['nullable', 'array', 'max:10'],
            'refunds.*.amount_refunded' => ['required', 'integer', 'min:1'],
            'refunds.*.refund' => ['required', 'string', 'max:255'],
            'out_of_band_amount' => ['nullable', 'integer', 'min:0'],
            'email_type' => ['nullable', Rule::in(['credit_note', 'none'])],
        ])->validate();

        $data = $this->timestamps($data, ['effective_at']);

        if (isset($data['metadata'])) {
            $data['metadata'] = Metadata::normalize($data['metadata']);
        }

        return array_filter($data, fn ($value) => $value !== null);
    }

    /** @param  array<string, mixed>  $data */
    private function invoice(array $data): Invoice
    {
        return Invoice::query()->findOrFail($data['invoice']);
    }

    private function find(string $id): CreditNote
    {
        return CreditNote::query()->find($id) ?? throw BillingException::missing("No such credit note: ':id'", replace: ['id' => $id]);
    }

    private function respond(CreditNote $note): JsonResponse
    {
        return CreditNoteResource::make($note)->response()->setStatusCode(200);
    }
}
