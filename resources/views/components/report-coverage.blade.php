@props(['coverage' => [], 'channel' => 'Main', 'pageScoped' => false])
@if(($coverage['expected_count'] ?? 0) > 0)
<aside class="report-reconciliation" aria-label="{{ $channel }} website reporting coverage">
    <h3>{{ __($coverage['missing_count'] > 0 ? ($coverage['reported_count'] > 0 ? ':channel website reporting is partial' : ':channel website reporting is awaiting data') : ':channel website reporting has imported data', ['channel' => __($channel)]) }}</h3>
    <p>{{ __($pageScoped ? ':reported of :expected active website GAM sources on this page have imported data for their latest selected reporting day. Intraday results may still change.' : ':reported of :expected active website GAM sources have imported data for their latest selected reporting day. Intraday results may still change.', ['reported' => $coverage['reported_count'], 'expected' => $coverage['expected_count']]) }}</p>
    @if($coverage['missing_count'] > 0)
    <p>{{ __('Totals reflect only the data received. Missing website data does not mean zero earnings.') }}</p>
    <ul>@foreach($coverage['pending_sites'] as $pending)<li>{{ $pending['label'] }} · {{ $pending['date'] }} ({{ $pending['timezone'] }}) · {{ __($pending['state'] === 'not_started' ? 'Reporting day has not started in this timezone' : 'Awaiting imported data') }}@if(isset($pending['diagnostic'])) <span class="muted">· {{ __($pending['diagnostic']) }}</span>@endif</li>@endforeach</ul>
    @endif
    <p class="muted">{{ __('Coverage checks the latest selected day for each source, not every day in the period.') }}</p>
</aside>
@endif
