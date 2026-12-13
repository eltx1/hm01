@php($defaultTheme = in_array(auth()->user()?->organization?->type, [\App\Enums\OrganizationType::Publisher, \App\Enums\OrganizationType::Advertiser, \App\Enums\OrganizationType::Partner], true) ? 'light' : 'dark')
<!DOCTYPE html>
<html data-hm-theme="{{ $defaultTheme }}" data-hm-theme-default="{{ $defaultTheme }}" lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow, noarchive, nosnippet">
    <meta name="color-scheme" content="light dark">
    @php($brand = auth()->user()?->organization)
    @php($brandIdentity = app(\App\Support\Branding\BrandIdentityResolver::class)->forWorkspace(auth()->user()))
    @php($isHorusWorkspace = $brand?->type === \App\Enums\OrganizationType::HorusMedia)
    @php($navigationGroups = auth()->check() ? app(\App\Services\ControlPlane\ControlPlaneNavigation::class)->for(auth()->user()) : [])
    @php($mobileTabs = auth()->check() ? app(\App\Services\ControlPlane\ControlPlaneNavigation::class)->mobileTabs(auth()->user()) : [])
    @php($workspaceLabel = match ($brand?->type) {
        \App\Enums\OrganizationType::Publisher => 'Publisher workspace',
        \App\Enums\OrganizationType::Advertiser => 'Advertiser workspace',
        \App\Enums\OrganizationType::Partner => 'Partner workspace',
        default => 'Admin workspace',
    })
    @php($activeNavigationGroup = collect($navigationGroups)->first(fn ($group) => collect($group['items'])->contains(fn ($item) => collect($item['active'])->contains(fn ($pattern) => request()->routeIs($pattern)))))
    @php($activeNavigationItem = collect($activeNavigationGroup['items'] ?? [])->first(fn ($item) => collect($item['active'])->contains(fn ($pattern) => request()->routeIs($pattern))))
    @php($notificationPreview = auth()->check() && auth()->user()->hasPermission('notifications.view_own') ? auth()->user()->horusNotifications()->where('in_app_visible', true)->orderByDesc('created_at')->orderByDesc('id')->limit(5)->get() : collect())
    @php($unreadNotifications = $notificationPreview->whereNull('read_at')->count() + (auth()->check() && auth()->user()->hasPermission('notifications.view_own') ? auth()->user()->horusNotifications()->where('in_app_visible', true)->unread()->whereNotIn('id', $notificationPreview->pluck('id'))->count() : 0))
    <title>{{ __(html_entity_decode(trim($__env->yieldContent('title', 'Dashboard')), ENT_QUOTES)) }} · {{ $brandIdentity->name }}</title>
    <x-brand.favicons />
    <script src="{{ asset('assets/dashboard-theme.js') }}?v={{ substr(hash_file('sha256', public_path('assets/dashboard-theme.js')), 0, 12) }}"></script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body data-workspace-shell="{{ $brand?->type?->value ?? 'HORUS_MEDIA' }}" @class(['hm-whatsapp-enabled' => $brand?->type === \App\Enums\OrganizationType::Publisher, 'has-bottom-nav' => $mobileTabs !== [], 'workspace-command-home' => request()->routeIs('dashboard') && in_array($brand?->type, [\App\Enums\OrganizationType::HorusMedia, \App\Enums\OrganizationType::Publisher], true)]) @if(! $isHorusWorkspace && $brand?->primary_color)style="--hm-tenant-accent: {{ $brand->primary_color }}"@endif>
    <a class="skip-link" href="#main-content">{{ __('Skip to main content') }}</a>
    <div class="admin-shell">
        <aside class="sidebar" id="control-navigation" aria-label="{{ __('Primary navigation') }}">
            <div class="sidebar-header">
                <x-brand.product-lockup context="workspace" variant="emblem" :href="url('/')" class="sidebar-brand" />
                <button class="sidebar-close" type="button" data-nav-close aria-label="{{ __('Close navigation') }}"><x-ui-icon name="close" /></button>
            </div>
            <div class="sidebar-scroll">
                <p class="eyebrow sidebar-workspace">{{ __($workspaceLabel) }}</p>
                <label class="navigation-finder">
                    <span class="sr-only">{{ __('Find a page') }}</span>
                    <x-ui-icon name="search" class="navigation-finder-icon" />
                    <input type="search" placeholder="{{ __('Find a page…') }}" autocomplete="off" data-nav-filter aria-label="{{ __('Find a page in navigation') }}">
                </label>
                <p class="navigation-empty muted" data-nav-empty hidden>{{ __('No matching page.') }}</p>
                <span class="sr-only" role="status" data-nav-filter-status data-label-matches="{{ __(':count matching pages', ['count' => '%count%']) }}" data-label-empty="{{ __('No matching page.') }}"></span>
                <x-control-plane.navigation :groups="$navigationGroups" />
            </div>
            @php($accountInitials = collect(preg_split('/\s+/u', trim((string) auth()->user()->name)) ?: [])->filter()->reject(fn ($word) => str_ends_with($word, '.'))->take(2)->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('') ?: 'H')
            <div class="sidebar-account">
                <div class="sidebar-account-identity">
                    <span class="account-avatar" aria-hidden="true">{{ $accountInitials }}</span>
                    <span class="sidebar-account-copy"><span>{{ auth()->user()->name }}</span><small>{{ auth()->user()->email }}</small></span>
                </div>
                <div class="sidebar-account-actions">
                    <a class="text-link" href="{{ route('account.index') }}"><x-ui-icon name="user" /><span>{{ __('My account') }}</span></a>
                    <form method="POST" action="{{ route('logout') }}">@csrf<button class="text-button" type="submit"><x-ui-icon name="logout" /><span>{{ __('Sign out') }}</span></button></form>
                </div>
            </div>
        </aside>
        <button class="sidebar-scrim" tabindex="-1" type="button" data-nav-close aria-label="{{ __('Close navigation') }}"></button>
        <main id="main-content" tabindex="-1">
            <header class="topbar">
                <button class="mobile-nav-toggle" type="button" data-nav-toggle aria-controls="control-navigation" aria-expanded="false"><x-ui-icon name="menu" /><span class="sr-only">{{ __('Open navigation') }}</span></button>
                <x-brand.product-lockup context="workspace" variant="header" :href="url('/')" :compact="true" class="mobile-product-lockup" />
                <nav class="workspace-context" aria-label="{{ __('Breadcrumb') }}">
                    <span>{{ __($workspaceLabel) }}</span>
                    @if($activeNavigationGroup)<x-ui-icon name="chevron-right" class="workspace-context-separator" /><span>{{ __($activeNavigationGroup['label']) }}</span>@endif
                    @if($activeNavigationItem)<x-ui-icon name="chevron-right" class="workspace-context-separator" /><span aria-current="page">{{ __($activeNavigationItem['label']) }}</span>@endif
                </nav>
                <div class="topbar-actions">
                    <button type="button" class="topbar-search" data-command-open aria-haspopup="dialog" aria-controls="command-palette" title="{{ __('Search (Ctrl+K)') }}" hidden><x-ui-icon name="search" /><span>{{ $isHorusWorkspace ? 'Search pages, publishers, sites…' : __('Search…') }}</span><kbd>Ctrl K</kbd><span class="sr-only">{{ __('Open search') }}</span></button>
                    @if(\App\Http\Middleware\ApplyInterfaceLocale::clientWorkspace(auth()->user()))
                        <form method="POST" action="{{ route('account.language') }}" class="language-switch">@csrf<input type="hidden" name="locale" value="{{ app()->getLocale() === 'ar' ? 'en' : 'ar' }}"><button type="submit" class="topbar-text-button" lang="{{ app()->getLocale() === 'ar' ? 'en' : 'ar' }}" title="{{ __('Language') }}">{{ app()->getLocale() === 'ar' ? 'English' : 'العربية' }}</button></form>
                    @endif
                    <button type="button" class="topbar-icon-button theme-toggle" data-label-to-dark="{{ __('Switch to Dark Mode') }}" data-label-to-light="{{ __('Switch to White Mode') }}" data-label-dark="{{ __('Dark Mode') }}" data-label-light="{{ __('White Mode') }}" data-theme-toggle aria-pressed="false" aria-label="{{ __('Switch to White Mode') }}" title="{{ __('Switch to White Mode') }}" hidden><x-ui-icon name="sun" class="theme-icon-to-light" /><x-ui-icon name="moon" class="theme-icon-to-dark" /><span class="sr-only" data-theme-label>{{ __('White Mode') }}</span></button>
                    @if(auth()->user()->hasPermission('notifications.view_own'))
                    <details class="notification-bell">
                        <summary class="topbar-icon-button" aria-label="{{ __('Notifications') }}" title="{{ __('Notifications') }}"><x-ui-icon name="bell" />@if($unreadNotifications)<span class="notification-count" aria-label="{{ $unreadNotifications }} unread notifications">{{ $unreadNotifications > 99 ? '99+' : $unreadNotifications }}</span>@endif</summary>
                        <div class="notification-popover">
                            <div class="notification-popover-header"><strong>{{ __('Latest notifications') }}</strong>@if($unreadNotifications)<span class="status-badge status-badge-warning">{{ $unreadNotifications > 99 ? '99+' : $unreadNotifications }} unread</span>@endif</div>
                            @forelse($notificationPreview as $item)<a class="notification-preview-item" href="{{ route('notifications.index') }}"><span>{{ $item->title }}</span><small>{{ $item->created_at->diffForHumans() }}</small></a>@empty<p class="muted notification-preview-empty"><x-ui-icon name="bell" />{{ __('No notifications yet.') }}</p>@endforelse
                            <a class="section-anchor" href="{{ route('notifications.index') }}">{{ __('Open Notification Center') }} <x-ui-icon name="arrow-right" /></a>
                        </div>
                    </details>
                    @endif
                </div>
            </header>
            <div class="page-heading">
                <h1>{{ __(html_entity_decode(trim($__env->yieldContent('heading', 'Dashboard')), ENT_QUOTES)) }}</h1>
                @hasSection('heading-actions')<div class="page-heading-actions">@yield('heading-actions')</div>@endif
            </div>
            <x-impersonation-banner />
            @if(session('error'))<div class="notice error" role="alert">{{ session('error') }}</div>@endif
            @if($errors->any())<div class="notice error validation-summary" role="alert" tabindex="-1"><strong>{{ __('Please correct the following:') }}</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
            @yield('content')
        </main>
    </div>
    @if($mobileTabs !== [])
        <nav class="bottom-nav" aria-label="{{ __('Main sections') }}">
            @foreach($mobileTabs as $tab)
                @php($tabActive = collect($tab['active'])->contains(fn ($pattern) => request()->routeIs($pattern)))
                <a href="{{ route($tab['route']) }}" aria-current="{{ $tabActive ? 'page' : 'false' }}"><x-ui-icon :name="$tab['icon']" /><span>{{ __($tab['label']) }}</span></a>
            @endforeach
            <button type="button" data-nav-more aria-controls="control-navigation" aria-expanded="false"><x-ui-icon name="more" /><span>{{ __('More') }}</span></button>
        </nav>
    @endif
    <div class="toast-region" aria-live="polite">
        @if(session('status'))<div class="toast" role="status" data-toast><x-ui-icon name="check-circle" /><div>{{ __((string) session('status')) }}@if(session('operation_reference'))<small>{{ __('Operation reference:') }} {{ str(session('operation_reference'))->limit(80) }}</small>@endif</div><button type="button" class="toast-close" data-toast-close aria-label="{{ __('Dismiss') }}"><x-ui-icon name="close" /></button></div>@endif
    </div>
    <dialog class="command-palette" id="command-palette" aria-label="{{ __('Search') }}" data-label-pages="{{ __('Pages') }}" data-label-empty="{{ __('No matching page, publisher or website.') }}" data-label-hint="{{ __('Type to search.') }}" data-command-palette data-search-url="{{ route('workspace.search') }}">
        <div class="command-palette-search">
            <x-ui-icon name="search" />
            <input type="search" placeholder="{{ $isHorusWorkspace ? 'Search pages, publishers and websites' : __('Search pages and websites') }}" autocomplete="off" spellcheck="false" aria-label="{{ __('Search') }}" aria-controls="command-palette-results" aria-autocomplete="list" role="combobox" aria-expanded="true" data-command-input>
        </div>
        <ul class="command-palette-results" id="command-palette-results" role="listbox" aria-label="{{ __('Results') }}" data-command-results></ul>
        <template data-command-icon="users"><x-ui-icon name="users" /></template>
        <template data-command-icon="globe"><x-ui-icon name="globe" /></template>
        <div class="command-palette-footer" aria-hidden="true"><span><kbd>↑</kbd><kbd>↓</kbd> {{ __('move') }}</span><span><kbd>Enter</kbd> {{ __('open') }}</span><span><kbd>Esc</kbd> {{ __('close') }}</span></div>
    </dialog>
    @if($brand?->type === \App\Enums\OrganizationType::Publisher)
        <x-whatsapp-contact />
    @endif
</body>
</html>
