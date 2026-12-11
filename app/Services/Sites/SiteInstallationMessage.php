<?php

namespace App\Services\Sites;

use App\Enums\PlacementStatus;
use App\Models\Placement;
use App\Models\Site;
use App\Services\Inventory\PlacementPresetCatalog;
use App\Support\Branding\BrandIdentityResolver;
use Illuminate\Support\Collection;

/**
 * One ready-to-send English message with every code a publisher installs for a website:
 * the permanent loader, then each active placement that needs its own DIV.
 */
final class SiteInstallationMessage
{
    private const RULE = '━━━━━━━━━━━━━━';

    public function __construct(private PlacementPresetCatalog $presets, private BrandIdentityResolver $brands) {}

    /** @return array{text:string,codes:int,automatic:int} */
    public function forSite(Site $site): array
    {
        $active = $site->placements()->with('adFormat')->where('status', PlacementStatus::Active->value)->get();
        $responsive = $active->filter(fn (Placement $p) => data_get($p->metadata, 'responsive_bundle') === 'v1')
            ->sortBy(fn (Placement $p) => (int) data_get($p->metadata, 'responsive_bundle_index'))->values();
        $video = $active->filter(fn (Placement $p) => data_get($p->metadata, 'placement_preset') === 'video_floating')
            ->reject(fn (Placement $p) => $responsive->contains($p))->sortBy('created_at')->values();
        $rest = $active->reject(fn (Placement $p) => $responsive->contains($p) || $video->contains($p));
        $automatic = $rest->filter(fn (Placement $p) => $this->autoMounted($p))->sortBy('sort_order')->values();
        $manual = $rest->reject(fn (Placement $p) => $this->autoMounted($p))->sortBy(['sort_order', 'created_at'])->values();

        $domain = $site->primary_domain;
        $name = trim((string) $site->display_name);
        $others = $site->domains()->where('domain', '!=', $domain)->orderBy('domain')->pluck('domain')->all();
        $lines = [
            'Hello,',
            '',
            'Here are the '.$this->brand().' ad codes for your website '.$domain.', ready to install.',
            '',
        ];
        if ($name !== '' && strcasecmp($name, $domain) !== 0) {
            $lines[] = 'Website: '.$name;
        }
        $lines[] = 'Domain: '.$domain;
        if ($others !== []) {
            $lines[] = 'Also authorized: '.implode(', ', $others);
        }
        $section = 0;
        $this->section($lines, ++$section, 'Site loader for '.$domain.' (Horus Loader) — install once', [
            'Place it inside the <head> tag of your site-wide template so it loads on every page. This code never changes when new ads are enabled.',
        ], [['label' => null, 'code' => $site->installationCode()]]);

        if ($responsive->isNotEmpty()) {
            $this->section($lines, ++$section, 'Responsive Display ads ('.$this->count($responsive->count()).')', [
                'Place each code inside the <body> where you want the ad to appear, for example above the article, between paragraphs, at the end of the article or in the sidebar.',
                'Use each code only once per page. You can install some or all of them. Each ad adapts to the screen size automatically.',
            ], $responsive->map(fn (Placement $p) => ['label' => 'Responsive Display '.data_get($p->metadata, 'responsive_bundle_index'), 'code' => $p->installationCode()])->all());
        }

        if ($video->isNotEmpty()) {
            $this->section($lines, ++$section, 'Video ad (Inline → Floating)', [
                'Place it inside the page content where the video should start, ideally after the first paragraph or right below the headline.',
                'The video starts in place. Once the visitor scrolls past it, it moves to the lower corner of the screen as a floating player.',
            ], $video->values()->map(fn (Placement $p, int $i) => ['label' => $video->count() > 1 ? 'Video '.($i + 1) : 'Video', 'code' => $p->installationCode()])->all());
        }

        if ($manual->isNotEmpty()) {
            $this->section($lines, ++$section, 'Other ad codes ('.$this->count($manual->count()).')', [
                'Place each code inside the <body> where the ad should appear, once per page.',
            ], $manual->map(fn (Placement $p) => ['label' => $p->name, 'code' => $p->installationCode()])->all());
        }

        if ($automatic->isNotEmpty()) {
            $lines[] = '';
            $lines[] = self::RULE;
            $lines[] = 'Ads that run automatically through the loader (no extra code needed):';
            foreach ($automatic as $placement) {
                $lines[] = '• '.$this->label($placement);
            }
        }

        $codes = $responsive->count() + $video->count() + $manual->count();
        $lines[] = '';
        $lines[] = self::RULE;
        if ($codes === 0 && $automatic->isEmpty()) {
            $lines[] = 'There are no active ad codes for this website yet. We will send them as soon as they are enabled, and the loader will not need any change.';
            $lines[] = '';
        }
        $lines[] = 'Important notes:';
        $lines[] = '• These codes are issued for '.$domain.' only. Do not use them on any other website.';
        $lines[] = '• Add the loader only once per page, and do not place any code inside an iframe.';
        $lines[] = '• Copy the codes exactly as they are, without changes.';
        $lines[] = '• Ads start appearing right after installation, subject to ad availability.';
        $lines[] = '';
        $lines[] = 'Best regards,';
        $lines[] = $this->brand().' Team';

        return ['text' => implode("\n", $lines), 'codes' => $codes, 'automatic' => $automatic->count()];
    }

    /** @param list<array{label:?string,code:string}> $codes */
    private function section(array &$lines, int $number, string $title, array $notes, array $codes): void
    {
        array_push($lines, '', self::RULE, $number.') '.$title, ...$notes);
        foreach ($codes as $code) {
            $lines[] = '';
            if ($code['label'] !== null) {
                $lines[] = '▪ '.$code['label'];
            }
            $lines[] = $code['code'];
        }
    }

    private function autoMounted(Placement $placement): bool
    {
        $settings = array_replace_recursive((array) ($placement->adFormat?->defaults ?? []), (array) ($placement->format_settings ?? []));

        return ($settings['autoMount'] ?? false) === true;
    }

    private function label(Placement $placement): string
    {
        $preset = (string) data_get($placement->metadata, 'placement_preset', '');

        return $this->presets->choices()[$preset]['label'] ?? $placement->name;
    }

    private function count(int $count): string
    {
        return $count === 1 ? '1 code' : $count.' codes';
    }

    private function brand(): string
    {
        return $this->brands->official()->name;
    }
}
