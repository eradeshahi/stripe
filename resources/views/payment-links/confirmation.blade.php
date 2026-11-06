@extends('checkout.layout')
@section('title', __('Thank you'))
@section('content')
<div class="card" style="text-align:center">
    <h1>{{ __('Thank you!') }}</h1>
    <p>{{ $message ?: __('Your subscription to :name is confirmed.', ['name' => $account->name]) }}</p>
</div>
@endsection
