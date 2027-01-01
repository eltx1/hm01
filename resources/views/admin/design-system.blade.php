@extends('layouts.admin')
@section('title', 'Design system')
@section('heading', 'Design system')
@section('content')
<p class="muted styleguide-intro">Every console page is built from these parts. Use them as they are; if a screen needs something new, add it here first.</p>

<section class="workspace-section" aria-labelledby="sg-colours">
    <div class="workspace-heading"><h2 id="sg-colours">Colour</h2></div>
    <p class="muted">Neutral surfaces, one blue for interaction, gold only for money and the primary action.</p>
    <div class="styleguide-swatches">
        @foreach([
            ['Page', '--hm-bg-page'], ['Surface', '--ds-surface'], ['Sunken', '--ds-surface-sunken'], ['Border', '--ds-border-strong'],
            ['Text', '--hm-white'], ['Secondary text', '--hm-muted'], ['Interactive', '--ds-accent'], ['Money', '--ds-money'],
            ['Success', '--hm-success'], ['Warning', '--hm-warning'], ['Danger', '--hm-danger'],
        ] as [$name, $token])
            <div class="styleguide-swatch"><i style="background: var({{ $token }})"></i><span>{{ $name }}<code>{{ $token }}</code></span></div>
        @endforeach
    </div>
</section>

<section class="workspace-section" aria-labelledby="sg-type">
    <div class="workspace-heading"><h2 id="sg-type">Type</h2></div>
    <article class="styleguide-type">
        <p class="styleguide-type-row"><span class="page-heading-sample">Page title</span><small>24 / 650</small></p>
        <p class="styleguide-type-row"><span class="h2-sample">Section title</span><small>16 / 600</small></p>
        <p class="styleguide-type-row"><span>Body text in tables and forms</span><small>14 / 400</small></p>
        <p class="styleguide-type-row"><span class="muted">Secondary text and labels</span><small>13 / 500</small></p>
        <p class="styleguide-type-row"><span lang="ar" dir="rtl">أرباحك هذا الشهر</span><small>IBM Plex Sans Arabic</small></p>
    </article>
</section>

<section class="workspace-section" aria-labelledby="sg-kpi">
    <div class="workspace-heading"><h2 id="sg-kpi">Key figures</h2></div>
    <div class="stat-strip">
        <div class="stat"><span class="stat-label">Earnings · last 30 days</span><strong class="stat-value is-money">$1,284.50</strong><span class="stat-foot"><span class="delta delta-up">▲ 12.4%</span> vs previous 30 days</span></div>
        <div class="stat"><span class="stat-label">Impressions</span><strong class="stat-value">668.4K</strong><span class="stat-foot"><span class="delta delta-up">▲ 15.9%</span></span></div>
        <div class="stat"><span class="stat-label">eCPM</span><strong class="stat-value">$1.92</strong><span class="stat-foot"><span class="delta delta-down">▼ 3.1%</span></span></div>
        <div class="stat"><span class="stat-label">Websites serving</span><strong class="stat-value">3 of 4</strong><span class="stat-foot">1 needs attention</span></div>
    </div>
</section>

<section class="workspace-section" aria-labelledby="sg-reporting-days">
    <div class="workspace-heading"><h2 id="sg-reporting-days">Days with data</h2></div>
    <p class="muted">Sample series. Every tile is one day. Missing rows stay recessed. A reported zero still counts.</p>
    <x-reporting-days :series="collect(range(1, 30))->map(fn ($day) => ['earnings_minor' => $day % 7 ? 0 : null, 'estimated' => $day > 26])->all()" target="#sg-kpi" />
</section>

<section class="workspace-section" aria-labelledby="sg-actions">
    <div class="workspace-heading"><h2 id="sg-actions">Actions and status</h2></div>
    <article>
        <div class="button-row">
            <button type="button" class="hm-button-primary">Primary action</button>
            <button type="button" class="hm-button-secondary">Secondary</button>
            <button type="button" class="hm-button-danger">Delete</button>
            <a class="text-link" href="#sg-actions">Text link</a>
        </div>
        <div class="status-row styleguide-badges">
            <x-status-badge status="ACTIVE" />
            <x-status-badge status="PENDING" />
            <x-status-badge status="FAILED" />
            <x-status-badge status="DRAFT" />
            <details class="info-tip"><summary aria-label="More information"><x-ui-icon name="info" /></summary><div>Details that most people do not need live behind this icon instead of in a paragraph.</div></details>
        </div>
    </article>
</section>

<section class="workspace-section" aria-labelledby="sg-tabs">
    <div class="workspace-heading"><h2 id="sg-tabs">Tabs</h2></div>
    <nav class="workspace-tabs" aria-label="Example tabs"><a href="#sg-tabs" aria-current="page">Overview</a><a href="#sg-tabs">Statements</a><a href="#sg-tabs">Payments</a><a href="#sg-tabs">Payment method</a></nav>
</section>

<section class="workspace-section" aria-labelledby="sg-table">
    <div class="workspace-heading"><h2 id="sg-table">Table</h2><a class="section-anchor" href="#sg-table">View all</a></div>
    <div class="table-wrap" role="region" aria-label="Example table" tabindex="0">
        <table>
            <thead><tr><th scope="col">Website</th><th scope="col" class="numeric">Earnings</th><th scope="col" class="numeric">eCPM</th><th scope="col">Status</th></tr></thead>
            <tbody>
                <tr><th scope="row"><a href="#sg-table">news.example</a><span class="table-note">Horus GAM</span></th><td class="money">$712.40</td><td class="money">$2.31</td><td><x-status-badge status="ACTIVE" /></td></tr>
                <tr><th scope="row"><a href="#sg-table">recipes.example</a><span class="table-note">Direct</span></th><td class="money">$170.35</td><td class="money">$1.12</td><td><x-status-badge status="PENDING" /></td></tr>
            </tbody>
        </table>
    </div>
</section>

<section class="split-grid" aria-label="Forms and feedback">
    <article>
        <h2>Form</h2>
        <form class="form-stack" aria-label="Example form">
            <label>Website domain<input class="hm-input" type="text" placeholder="example.com"></label>
            <label>Serving mode<select class="hm-input"><option>Horus GAM</option><option>Direct</option></select></label>
            <div class="button-row"><button type="button" class="hm-button-primary">Save</button><button type="button" class="hm-button-secondary">Cancel</button></div>
        </form>
    </article>
    <article>
        <h2>Feedback</h2>
        <div class="notice" role="note">Something the user should know before continuing.</div>
        <div class="notice error" role="note">Something went wrong and needs a fix.</div>
        <span class="skeleton styleguide-skeleton" aria-hidden="true"></span>
        <span class="skeleton styleguide-skeleton short" aria-hidden="true"></span>
    </article>
</section>

<section class="workspace-section" aria-labelledby="sg-empty">
    <div class="workspace-heading"><h2 id="sg-empty">Empty state</h2></div>
    <x-empty-state title="No websites yet" description="Add your first website to start earning." />
</section>
@endsection
