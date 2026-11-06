@extends('checkout.layout')
@section('title', 'Thank you')
@section('content')
<div class="card" style="text-align:center">
    <h1>Thank you!</h1>
    <p>{{ $message ?: 'Your subscription to '.$account->name.' is confirmed.' }}</p>
</div>
@endsection
