@props(['available' => false, 'hasEstimates' => false, 'coverage' => []])
@if(!$available)
{{ __('Awaiting imported data') }}
@elseif($hasEstimates)
{{ __('Includes estimates · Awaiting finalization') }}
@else
{{ __('Finalized imported rows') }}
@endif
@if($available && ($coverage['expected_count'] ?? 0) > 0 && ($coverage['missing_count'] ?? 0) > 0)
 · {{ __('Partial source coverage') }}
@endif
