@if($errors->has($field))
    <ul class="hc-meeting-field-errors" id="meeting-error-{{ $field }}">
        @foreach($errors->get($field) as $message)
            <li>{{ $message }}</li>
        @endforeach
    </ul>
@endif
