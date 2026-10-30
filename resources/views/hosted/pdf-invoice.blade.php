<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #1f2933; }
        table { border-collapse: collapse; } .meta td { vertical-align: top; padding-bottom: 16px; }
        .lines th, .lines td { padding: 6px 0; border-bottom: 1px solid #ccc; } .totals td { padding: 4px 0; }
        .totals { margin-top: 12px; } .strong td { font-weight: bold; border-top: 1px solid #999; } .footer { margin-top: 20px; color: #555; }
    </style>
</head>
<body>
@if ($testMode)<p><strong>TEST MODE</strong></p>@endif
<h2>Invoice</h2>
<p>Status: {{ strtoupper($invoice->status->value) }}</p>
@if ($invoice->customer && $invoice->customer->taxIds->isNotEmpty())
    <p>@foreach ($invoice->customer->taxIds as $taxId){{ strtoupper(str_replace('_', ' ', $taxId->type)) }}: {{ $taxId->value }}<br>@endforeach</p>
@endif
@include('hosted._body')
</body>
</html>
