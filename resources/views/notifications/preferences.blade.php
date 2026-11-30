@extends('layouts.admin')
@section('title', 'Notification preferences')
@section('heading', 'Notification preferences')
@section('content')
<section class="hero"><div><h2>{{ __('Choose useful updates') }}</h2><p>{{ __('Choose which updates you also receive by email.') }}</p></div></section>
<form method="POST" action="{{ route('notifications.preferences.update') }}" class="workspace-section">@csrf @method('PUT')
<div class="table-wrap"><table><thead><tr><th>{{ __('Category') }}</th><th>{{ __('In app') }}</th><th>{{ __('Email') }}</th><th>{{ __('Policy') }}</th></tr></thead><tbody>
@foreach(\App\Enums\NotificationCategory::cases() as $category) @php($preference=$preferences[$category->value])
<tr><td><strong>{{ $category->label() }}</strong></td><td><input type="checkbox" name="preferences[{{ $category->value }}][in_app]" value="1" @checked($preference['in_app_enabled']) @disabled($category->mandatory())></td><td><input type="checkbox" name="preferences[{{ $category->value }}][email]" value="1" @checked($preference['email_enabled']) @disabled($category->mandatory())></td><td>{{ $category->mandatory() ? 'Required account communication' : 'Optional' }}</td></tr>
@if($category->mandatory())<input type="hidden" name="preferences[{{ $category->value }}][in_app]" value="1"><input type="hidden" name="preferences[{{ $category->value }}][email]" value="1">@endif
@endforeach
</tbody></table></div><button class="hm-button-primary">{{ __('Save preferences') }}</button></form>
@endsection
