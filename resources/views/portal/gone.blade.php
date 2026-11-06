@extends('checkout.layout')
@section('title', __('Link expired'))
@section('content')
<div class="card" style="text-align:center">
    <h1>{{ $title ?? __('This link is no longer valid') }}</h1>
    <p>{{ $message }}</p>
</div>
@endsection
