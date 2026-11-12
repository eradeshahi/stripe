@extends('checkout.layout')
@section('title', __('Manage your billing'))
@section('content')
<div class="card" style="text-align:center">
    @if ($testMode)<div class="banner">{{ __('Test mode: nothing here is real.') }}</div>@endif
    <h1>{{ __('Manage your billing') }}</h1>
    <p class="muted">{{ __('Open your billing portal for :business to manage your subscription and payment methods.', ['business' => $account->name]) }}</p>
    <form method="post" action="{{ $action }}">
        @csrf
        <button class="btn" type="submit">{{ __('Open portal') }}</button>
    </form>
</div>
@endsection
