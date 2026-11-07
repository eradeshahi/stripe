<?php

namespace App\Http\Controllers;

use App\Billing\Exceptions\BillingException;
use App\Models\ApiKey;
use App\Models\ReportRun;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The file behind a report run's result.url. Reached with the signed link (valid an hour) or with an API key of
 * the run's account and mode. This route has no billing context, so the run is looked up unscoped.
 */
class ReportDownloadController extends Controller
{
    public function __invoke(Request $request, string $reportRun): StreamedResponse
    {
        $run = ReportRun::withoutGlobalScopes()->find($reportRun)
            ?? throw BillingException::missing("No such report run: ':id'", replace: ['id' => $reportRun]);

        $request->query->has('signature') ? $this->checkSignature($request) : $this->checkKey($request, $run);

        $disk = Storage::disk('reports');

        if ($run->status !== ReportRun::SUCCEEDED || ! $run->file_path || ! $disk->exists($run->file_path)) {
            throw BillingException::missing('This report run has no file.');
        }

        return $disk->download($run->file_path, $run->filename, ['Content-Type' => 'text/csv; charset=utf-8', 'Cache-Control' => 'private, no-store']);
    }

    private function checkSignature(Request $request): void
    {
        if (! $request->hasValidSignature()) {
            throw new BillingException('This download link is invalid or has expired. Retrieve the report run again for a new one.', status: 403, errorCode: 'invalid_signature');
        }
    }

    private function checkKey(Request $request, ReportRun $run): void
    {
        $token = $request->bearerToken() ?? ($request->getUser() ?: null);

        if (! $token) {
            throw BillingException::unauthenticated('Send an API key ("Authorization: Bearer sk_test_...") or use the signed url of the report run.', 'api_key_missing');
        }

        $key = preg_match('/^(sk|rk)_(test|live)_[A-Za-z0-9]{16,}$/', $token) ? ApiKey::findByToken($token) : null;

        if (! $key || ! $key->isUsable()) {
            throw BillingException::unauthenticated('Invalid API Key provided.');
        }

        if ($key->account_id !== $run->account_id || (bool) $key->livemode !== (bool) $run->livemode || ! $key->allows('report_runs', 'read')) {
            throw BillingException::forbidden('This API key cannot download that report run.');
        }
    }
}
