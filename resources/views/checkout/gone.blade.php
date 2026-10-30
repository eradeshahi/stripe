@extends('checkout.layout')
@section('title', 'Checkout unavailable')
@section('content')
<div class="card" style="text-align:center">
    <h1>This checkout link is no longer available</h1>
    <p>{{ $message }} Please return to {{ $account->name }} and start again.</p>
</div>
@endsection
