@extends('checkout.layout')
@section('title', __('Checkout unavailable'))
@section('content')
<div class="card" style="text-align:center">
    <h1>{{ __('This checkout link is no longer available') }}</h1>
    <p>{{ $message }} {{ __('Please return to :name and start again.', ['name' => $account->name]) }}</p>
</div>
@endsection
