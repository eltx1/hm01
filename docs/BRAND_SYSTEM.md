# Horus Media Brand System

## Status

This document is a binding product-design specification for the Horus Media white-label ad network platform.

The complete platform must use the same approved Horus Media logo, visual language, color system, spacing character, gradients, glass effects, borders, shadows, and premium dark interface style as the main website package supplied by the owner.

The platform must look like one product family with `horusmedia.net`, not like a generic Laravel admin template.

## Official brand assets

Approved source package:

- `HorusMedia.net-Final-Website`
- Official full logo: `assets/images/horusmedia-logo-official.png`
- Main emblem: `assets/images/horusmedia-emblem.png`
- Header emblem: `assets/images/horusmedia-emblem-header.png`
- Hero emblem: `assets/images/horusmedia-emblem-hero.png`
- Social image: `assets/images/horusmedia-social.jpg`
- Favicon: `favicon.png`

The owner-provided logo must be used without redrawing, recoloring, simplifying, stretching, cropping, or replacing it with an unrelated icon.

### Canonical Control Plane assets

Task 28 established the exact owner-controlled binaries from the approved paths on `horusmedia.net` and preserved them byte-for-byte under one repository location:

| Role | Canonical repository path | SHA-256 |
| --- | --- | --- |
| Full official logo | `public/assets/brand/horusmedia-logo-official.png` | `4c239a11a95dcf240fbcf65f7ccf1c3d1ff324d71bd9b2d602f4f6b53457ec07` |
| Primary emblem | `public/assets/brand/horusmedia-emblem.png` | `b0d56cdde7b0c2fb1ece237a08a142030be686ffbdf44cd49c1e76ad504c38c6` |
| Compact header emblem | `public/assets/brand/horusmedia-emblem-header.png` | `5f2ec6f697f1c4113e0c1633fe716c109830ff360ce09477ef6ee6ea174a24bf` |
| Hero emblem | `public/assets/brand/horusmedia-emblem-hero.png` | `b0d56cdde7b0c2fb1ece237a08a142030be686ffbdf44cd49c1e76ad504c38c6` |
| Social image | `public/assets/brand/horusmedia-social.jpg` | `698f30f63d14a62cbc8a319cfc62d9364a999c73e6b4f63d8307814e8a27bf8e` |
| Browser icon | `public/assets/brand/favicon.png` | `8160724053fd4d831a49695b273a880b5b877f62e66a08d9e6cf300417d11aba` |

`App\Support\Branding\OfficialBrandAssets` is the machine-readable manifest for path, dimensions, provenance hash, and cache version. Official asset URLs include a content-derived query version; the Control Plane does not route these images through the ad-serving CDN.

The obsolete zero-byte `public/favicon.ico` placeholder was removed. Every application shell declares the canonical PNG favicon and Apple touch icon explicitly.

## Core palette

```css
--hm-ink: #050816;
--hm-night: #050b1e;
--hm-night-2: #07132e;
--hm-navy: #0a2153;
--hm-royal: #12499d;
--hm-blue: #1c63cf;
--hm-gold: #f1b733;
--hm-gold-highlight: #ffd66b;
--hm-gold-soft: #ffe7a9;
--hm-white: #f6f8ff;
--hm-muted: #9da9c2;
--hm-muted-2: #71809e;
```

## Supporting tokens

```css
--hm-line: rgba(255,255,255,.09);
--hm-line-gold: rgba(241,183,51,.22);
--hm-glass: rgba(8,18,43,.62);
--hm-radius-sm: 12px;
--hm-radius-md: 18px;
--hm-radius-lg: 26px;
--hm-radius-pill: 999px;
--hm-shadow: 0 28px 90px rgba(0,0,0,.38);
--hm-gold-shadow: 0 17px 45px rgba(241,183,51,.15);
```

## Typography

Console interface stack (self-hosted; the CSP allows fonts from `'self'` only):

```css
font-family: "Inter Variable", "IBM Plex Sans Arabic", ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
```

- Inter (variable) for Latin text and all figures; IBM Plex Sans Arabic only
  for Arabic glyphs (its faces carry an Arabic `unicode-range`, so English
  pages never download it).
- Scale: 12 / 13 / 14 (body) / 16 (section) / 20–24 (page title) / 26 (key figures).
- Weights: 400 body, 500 labels, 600 headings and figures.
- Figures use tabular numbers so columns line up.
- Labels are sentence case. No uppercase "kicker" labels above headings and no
  letter-spacing on Arabic text.

## Main visual language

The **public website** keeps the cinematic identity: deep navy, royal-blue
glows, restrained gold lighting, glass panels and large rounded cards.

The **console** (approved by the owner, 30 Nov 2026) is a working tool and is
deliberately quieter:

- Flat surfaces from a navy-tinted neutral scale; no glows, gradients, glass or
  decorative grids.
- Roughly 85% neutral, 10% interactive blue, 5% gold.
- One interactive colour (blue) for links, selection, focus, active navigation
  and tabs.
- Gold only for money (earnings, balances, commission) and the primary action.
- Warning is orange so it is never confused with gold money.
- Data first: every home page opens with real figures, not navigation cards.
- Short copy: one sentence where needed; definitions live behind a "How to
  read…" disclosure or an info tip. Legal and payment rules keep their substance.

## Platform shell

### Desktop

- Sticky sidebar (248px) with one icon per destination; the active item uses
  the blue tint, never gold.
- Sticky top bar: breadcrumb, global search (`Ctrl+K` / `⌘K` / `/`), language
  switch for client workspaces, theme toggle and notifications.
- Page heading with optional actions on the same row; no hero banners.
- Confirmations appear as toasts; errors stay inline.

### Mobile

- No page-level horizontal overflow from 320px.
- Client workspaces get a bottom tab bar (Home, Reports, Websites, Payments,
  More); staff keep the drawer.
- Tables scroll inside their card; key figures use two columns.

## Logo usage

Use the official assets as follows:

- Login and onboarding: full official logo.
- Desktop sidebar: emblem plus Horus Media text.
- Collapsed sidebar: emblem only.
- Mobile header: header emblem.
- Browser icon and PWA: supplied favicon and icons.
- Reports and statements: full logo on first page; compact emblem on following pages.
- Email templates: full logo with dark-background-safe spacing.

Reusable rendering lives in `resources/views/components/brand/`:

- `<x-brand.full-logo>` for guest authentication, onboarding, email, and first-page financial identity;
- `<x-brand.emblem>` and `<x-brand.header-emblem>` for official Horus surfaces;
- `<x-brand.product-lockup>` for the authenticated shell and deterministic tenant precedence;
- `<x-brand.favicons>` for document-head references;
- `<x-brand.document-header>` for Horus-issued printable financial documents.

Every image component preserves intrinsic dimensions and `object-fit: contain`, supplies meaningful alternative text, and renders an accessible text fallback if its binary is unavailable.

### White-label precedence

Brand selection is deterministic and resolved only from the current authenticated user:

1. Public authentication, public Publisher application, and Horus staff workspaces always use official Horus Media assets.
2. An authenticated Publisher or Advertiser workspace uses its own Organization logo only when that organization explicitly configured a logo and the file exists.
3. A tenant without a usable custom logo receives the official Horus emblem with the tenant workspace name and `Powered by Horus Media` descriptor.
4. No route, component, or view accepts another tenant identifier as branding input; organization-scoped pages cannot leak another tenant logo.

This precedence does not change Organization upload, validation, storage, or audit behavior.

Minimum clear space around the emblem should equal at least 12% of its displayed width.

Do not:

- Add a white box behind the transparent PNG.
- Change gold to yellow.
- Change navy to black-only.
- Distort the emblem.
- Add an unrelated bird icon.
- Replace the wordmark with generic text when the official full logo is appropriate.

## Component rules

All components live in `resources/css/design-system.css` and are shown on
`/admin/design-system`. Screens never carry their own colours.

### Surfaces

- Cards: 12px radius, 1px border, flat background, no hover lift.
- Key figures: one joined strip (`.stat-strip`) with a label, value, change
  badge (`<x-delta>`) and one line of context.

### Buttons

- Primary: solid gold `#f1b733` with dark ink, 8px radius, no glow. One per view.
- Secondary: surface background with a neutral border.
- Danger: red tint. Destructive actions are never gold.

### Inputs

- Labels always visible; 8px radius; blue focus ring; errors in red.

### Tables

- Sentence-case headers, tabular figures, money aligned to the end.
- Rows link with blue text; status uses `<x-status-badge>`.

### Charts

- `<x-earnings-chart>`: area chart with hover and keyboard read-out; days
  without data are gaps, never zeros; money series in gold.
- Charts stay left-to-right in Arabic pages.

## Required platform pages using this system

- Login and password reset.
- Horus Media administrator dashboard.
- Publisher dashboard.
- Advertiser dashboard.
- Publisher onboarding.
- Site management.
- GAM connection management.
- Inventory and placements.
- Prebid configuration.
- Native demand connectors.
- Direct campaigns.
- Reports and reconciliation.
- Revenue shares and statements.
- Payments.
- Support.
- System settings.
- Error and maintenance pages.

## Implementation rule

Create one reusable theme layer. Do not copy inconsistent colors into individual screens.

Preferred structure:

```text
resources/css/brand-tokens.css
resources/css/components.css
resources/css/app.css
resources/views/components/brand/
resources/views/layouts/
public/assets/brand/
```

The implemented shared layer is:

```text
app/Support/Branding/OfficialBrandAssets.php
app/Support/Branding/BrandIdentityResolver.php
resources/css/brand-tokens.css
resources/css/components.css
resources/css/app.css
resources/css/design-system.css
resources/views/components/brand/
resources/views/components/ui-icon.blade.php
resources/views/emails/layouts/horus.blade.php
public/assets/brand/
```

### Console design layer

`resources/css/design-system.css` is imported last by `resources/js/app.js` and
is the single source of truth for the console. It redefines the `--hm-*` base
tokens and the semantic `--ds-*` tokens for dark and light, so older layers
inherit the same palette.

- Tokens (dark): page `#070b16`, surface `#0c1222`, raised `#111a2e`, border
  `#1c2740` / `#2b3854`, text `#e8ecf5` / `#a3aec4` / `#7c88a2`, interactive
  `#5b8def`, money `#f1b733`.
- Tokens (light): page `#f6f7fa`, surface `#ffffff`, border `#e3e7ef` /
  `#cfd6e3`, text `#0f1729` / `#46526b` / `#66718a`, interactive `#2459d6`,
  money ink `#8a5a00`.
- Icons: one stroke family in `<x-ui-icon>` (24px grid, 1.7 stroke). No emoji.
- Labels: stored codes are shown with `str($code)->label()` /
  `App\Support\DisplayLabel`, never `headline()`.

Every future UI task must read this file before implementation.

## Themes and language

- Staff workspaces open in dark; publisher, advertiser and partner workspaces
  open in light (`data-hm-theme-default`). A saved choice always wins and
  storage failures never block navigation.
- Client workspaces can switch the console to Arabic (`users.locale`). Arabic
  pages render `dir="rtl"`; layout uses logical properties; numbers, money and
  codes stay left-to-right. Staff workspaces always stay in English.
- Translations live in `lang/ar.json`. A test fails if a translatable literal
  on a publisher page has no Arabic entry.
- Public marketing pages, ad creatives and embedded ad runtimes do not load
  the dashboard theme or language layer.
