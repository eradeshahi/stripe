@if (count($choices) > 1)
    <fieldset class="choices"><legend>{{ __('Choose how you want to pay.') }}</legend>
        @foreach ($choices as $choice)
            <label><input type="radio" name="gateway" value="{{ $choice->gatewayId() }}" @checked($loop->first) required> {{ $choice->label() }}</label>
        @endforeach
    </fieldset>
@endif
