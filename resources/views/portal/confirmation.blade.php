@extends('checkout.layout')
@section('title', __('Done'))
@section('content')
<div class="card">
    @if ($testMode)<div class="banner">{{ __('Test mode: nothing here is real.') }}</div>@endif
    <h1>{{ $account->name }}</h1>
    <p>{{ $message }}</p>
    <a class="btn secondary" href="{{ url('/portal') }}">{{ __('Back to your account') }}</a>
</div>
@endsection
