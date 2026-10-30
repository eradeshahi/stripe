@extends('checkout.layout')
@section('title', 'Link expired')
@section('content')
<div class="card" style="text-align:center">
    <h1>{{ $title ?? 'This link is no longer valid' }}</h1>
    <p>{{ $message }}</p>
</div>
@endsection
