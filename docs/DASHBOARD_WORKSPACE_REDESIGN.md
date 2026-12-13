# Dashboard workspace design update

The signed-in home uses a navy, data-bearing performance surface, same-page shortcuts, a dedicated operations rail for Admin, and a separately sourced statement balance directly after performance for Publisher. The table and daily trend remain available from the same dashboard, with no simulated figures or extra permissions.

The console uses the approved Horus brand assets and quiet light/dark console tokens. This refresh covers the common authenticated shell, the Admin and Publisher overview pages and shared date controls used by reports. The advertising runtime, access checks, permissions, report joins, report calculations, GAM, currency conversion, contracts, shares and payouts are unchanged.

- Always show the real date range, canonical currency and report state together. Dashboard report links preserve that date range. Show a dash, rather than a zero amount, where the existing services have no data or no finalized statement.
- Show finalized month-to-date reporting separately from the current outstanding balance on statements. A known zero still appears as zero.
- Keep rankings and dates readable in the same table on narrow screens; do not hide financial columns. Open chart data with the keyboard. An isolated imported day has a dot, while unreported days remain gaps.
- Preserve existing permission-built destinations and mobile drawer. Navigation searches ignore diacritics, announce the number of matches and restore open groups after search is cleared.

Relevant reference: [WCAG reflow](https://www.w3.org/WAI/WCAG22/Understanding/reflow), [W3C accessible tables](https://www.w3.org/WAI/tutorials/tables/tips/), and [GOV.UK table design](https://design-system.service.gov.uk/components/table/).

## Local rendering and tests

From a development checkout with Composer dependencies, Node dependencies and PHP SQLite configured:

```sh
npm run build
HORUS_UI_FIXTURES=1 php vendor/bin/phpunit --filter='AdminDashboardTest|AdminHomeServiceTest|PublisherHomeServiceTest|DashboardDesignSystemTest|DashboardLayoutTest|PublisherFinanceExperienceTest|InterfaceLanguageTest|CompactResponsiveInterfaceTest'
python tests/Browser/dashboard-workspace-preview.py
```

The preview requires Python Playwright and Chromium. It accepts an optional `CHROME_BIN` executable and `HORUS_PREVIEW_OUTPUT` directory, and uses only test-generated authenticated Blade HTML and local assets. It exercises 320, 390 and 1440 px, Admin and Publisher, English and Arabic, date inputs and links, local table scroll and chart disclosure. Screenshots and test fixtures contain only synthetic accounts and amounts.
