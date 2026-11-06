<?php

namespace App\Http\Resources;

use App\Billing\Services\ReportRunService;
use App\Models\ReportRun;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ReportRun */
class ReportRunResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $succeeded = $this->status === ReportRun::SUCCEEDED;
        $signed = $this->resource->signedUrl;

        return [
            'id' => $this->id,
            'object' => 'reporting.report_run',
            'created' => $this->created_at?->getTimestamp(),
            'error' => $this->error,
            'livemode' => $this->livemode,
            'parameters' => (object) $this->parameters,
            'report_type' => $this->report_type,
            'result' => $succeeded ? [
                'id' => 'file_'.substr($this->id, 4),
                'object' => 'file',
                'created' => $this->succeeded_at?->getTimestamp(),
                // The signed url stops working then; every retrieval issues a new one.
                'expires_at' => $signed ? now()->addMinutes(ReportRunService::LINK_MINUTES)->getTimestamp() : null,
                'filename' => $this->filename,
                'purpose' => 'finance_report_run',
                'size' => $this->file_size,
                'title' => $this->filename,
                'type' => 'csv',
                'url' => $signed ? app(ReportRunService::class)->downloadUrl($this->resource) : route('reports.download', ['reportRun' => $this->id]),
            ] : null,
            'status' => $this->status,
            'succeeded_at' => $this->succeeded_at?->getTimestamp(),
        ];
    }
}
