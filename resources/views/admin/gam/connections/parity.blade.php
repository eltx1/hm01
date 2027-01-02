@extends('layouts.admin')
@section('title', 'Network comparison')
@section('heading', 'REST and SOAP comparison')
@section('content')
<article>
    <a href="{{ route('admin.gam.connections.show', $connection) }}">{{ $connection->name }}</a>
    <h2 role="status">{{ $result['status'] }}</h2>
    <p>SOAP remains authoritative. No earnings were imported or adjusted.</p>
    @isset($result['rows'])
        <p>{{ $result['day'] }} · {{ $result['zone'] }} · {{ $result['matched'] }} of {{ count($result['rows']) }} sources match across all seven metrics.</p>
        <p>Requests, responses, impressions, clicks, revenue in USD micros, viewable and measurable impressions. Differences show SOAP / REST. Missing rows are not zeros. SUBMICRO means the seven values agree at CSV precision and in cents, but the original REST decimal has finer precision. It is excluded from exact matches.</p>
        <div class="table-wrap"><table><thead><tr><th>Website</th><th>Source</th><th>Ad unit</th><th>Status</th><th>Differences</th></tr></thead>
        <tbody>
        @foreach($result['rows'] as $row)
            <tr><td>{{ $row['site'] }}</td><td>{{ $row['source'] }}</td><td>{{ $row['unit'] }}</td><td>{{ $row['status'] }}</td><td>{{ $row['details'] }}
                @if(!empty($row['evidence']))
                    <details><summary>View seven values</summary><p>{{ $row['evidence'] }}</p></details>
                @endif
            </td></tr>
        @endforeach
        </tbody></table></div>
    @endisset
</article>
@endsection
