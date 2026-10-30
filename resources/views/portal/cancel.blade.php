@extends('checkout.layout')
@section('title', 'Cancel plan')
@section('content')
<div class="card">
    @if ($testMode)<div class="banner">Test mode: nothing here is real.</div>@endif
    @if (session('error'))<div class="error">{{ session('error') }}</div>@endif
    <h1>Cancel your plan</h1>
    <p class="muted">
        @if ($settings['mode'] === 'immediately')Your subscription will end immediately.
        @else Your subscription stays active until {{ $subscription->current_period_end->format('M j, Y') }}.@endif
    </p>
    <form method="post" action="{{ url("/portal/subscriptions/{$subscription->id}/cancel") }}">
        @csrf
        @if ($settings['cancellation_reason']['enabled'] ?? false)
            <label for="feedback">Why are you canceling?</label>
            <select id="feedback" name="feedback">
                <option value="">Choose a reason</option>
                @foreach ($settings['cancellation_reason']['options'] as $option)<option value="{{ $option }}">{{ ucfirst(str_replace('_', ' ', $option)) }}</option>@endforeach
            </select>
        @endif
        <label for="comment">Anything else you want to tell us? (optional)</label>
        <textarea id="comment" name="comment" rows="3" maxlength="5000"></textarea>
        <div class="row">
            <button class="btn danger" type="submit">Cancel plan</button>
            <a class="muted" href="{{ url('/portal') }}">Keep my plan</a>
        </div>
    </form>
</div>
@endsection
