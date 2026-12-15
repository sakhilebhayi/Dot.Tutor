{{-- Text-like input. Pass id and name; hint/error ids follow the x-td.field convention ({id}-hint, {id}-error). --}}
@props(['name', 'id' => null, 'type' => 'text', 'value' => null, 'hint' => false])
@php
    $id = $id ?? $name;
    $key = str_replace(['[', ']'], ['.', ''], $name);
    $invalid = $errors->has($key);
    $described = trim(($hint ? $id.'-hint ' : '').($invalid ? $id.'-error' : ''));
@endphp
<input type="{{ $type }}" id="{{ $id }}" name="{{ $name }}"
    @if ($type !== 'password' && $type !== 'file') value="{{ old($key, $value) }}" @endif
    @if ($invalid) aria-invalid="true" @endif
    @if ($described !== '') aria-describedby="{{ $described }}" @endif
    {{-- A search box is the Dot search pill (dot-ui .dsr-filter; owner, 2026-12-15: every search box looks like the header's). --}}
    {{ $attributes->class([$type === 'search' ? 'dsr-filter' : 'td-input']) }}>
