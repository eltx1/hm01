@props(['title', 'description' => null])

<section {{ $attributes->class('empty-state') }} aria-label="{{ __($title) }}">
    <h3>{{ __($title) }}</h3>
    @if($description)<p>{{ __($description) }}</p>@endif
    @if(trim((string) $slot) !== '')<div>{{ $slot }}</div>@endif
</section>
