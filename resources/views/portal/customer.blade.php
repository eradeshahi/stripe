@extends('checkout.layout')
@section('title', __('Your details'))
@section('content')
@php
    $address = old('address', $customer->address ?? []);
    $shipping = old('shipping', $customer->shipping ?? []);
    $shippingAddress = $shipping['address'] ?? [];
    $addressFields = ['line1' => __('Address line 1'), 'line2' => __('Address line 2'), 'city' => __('City'), 'state' => __('State / region'), 'postal_code' => __('Postal code'), 'country' => __('Country (2 letters)')];
@endphp
<div class="card">
    @if ($testMode)<div class="banner">{{ __('Test mode: nothing here is real.') }}</div>@endif
    @if (session('error'))<div class="error">{{ session('error') }}</div>@endif
    @if ($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
    <h1>{{ __('Your details') }}</h1>
    <form method="post" action="{{ url('/portal/customer') }}">
        @csrf
        @if (in_array('name', $fields))
            <label for="name">{{ __('Name') }}</label>
            <input id="name" name="name" maxlength="256" value="{{ old('name', $customer->name) }}">
        @endif
        @if (in_array('email', $fields))
            <label for="email">{{ __('Email') }}</label>
            <input id="email" name="email" type="email" maxlength="512" required value="{{ old('email', $customer->email) }}">
        @endif
        @if (in_array('phone', $fields))
            <label for="phone">{{ __('Phone') }}</label>
            <input id="phone" name="phone" maxlength="20" value="{{ old('phone', $customer->phone) }}">
        @endif
        @if (in_array('address', $fields))
            <h2>{{ __('Billing address') }}</h2>
            @foreach ($addressFields as $key => $label)
                <label for="address_{{ $key }}">{{ $label }}</label>
                <input id="address_{{ $key }}" name="address[{{ $key }}]" value="{{ $address[$key] ?? '' }}">
            @endforeach
        @endif
        @if (in_array('shipping', $fields))
            <h2>{{ __('Shipping') }}</h2>
            <label for="shipping_name">{{ __('Recipient name') }}</label>
            <input id="shipping_name" name="shipping[name]" maxlength="256" value="{{ $shipping['name'] ?? '' }}">
            <label for="shipping_phone">{{ __('Recipient phone') }}</label>
            <input id="shipping_phone" name="shipping[phone]" maxlength="20" value="{{ $shipping['phone'] ?? '' }}">
            @foreach ($addressFields as $key => $label)
                <label for="shipping_address_{{ $key }}">{{ $label }}</label>
                <input id="shipping_address_{{ $key }}" name="shipping[address][{{ $key }}]" value="{{ $shippingAddress[$key] ?? '' }}">
            @endforeach
        @endif
        @if (in_array('tax_id', $fields))
            <h2>{{ __('Tax IDs') }}</h2>
            @foreach ($customer->taxIds as $taxId)
                <label style="display:flex;gap:8px;align-items:center">
                    <input type="checkbox" name="remove_tax_ids[]" value="{{ $taxId->id }}" style="width:auto">
                    <span>{{ __('Remove :type :value', ['type' => $taxId->type, 'value' => $taxId->value]) }}</span>
                </label>
            @endforeach
            <label for="tax_id_type">{{ __('Add a tax ID (type, e.g. eu_vat)') }}</label>
            <input id="tax_id_type" name="tax_id[type]" maxlength="40">
            <label for="tax_id_value">{{ __('Number') }}</label>
            <input id="tax_id_value" name="tax_id[value]" maxlength="255">
        @endif
        <div class="row">
            <button class="btn" type="submit">{{ __('Save') }}</button>
            <a class="muted" href="{{ url('/portal') }}">{{ __('Back') }}</a>
        </div>
    </form>
</div>
@endsection
