<?php

namespace App\Services\Sites;

use App\Enums\PlacementStatus;
use App\Models\Placement;
use App\Models\Site;
use App\Services\Inventory\PlacementPresetCatalog;
use App\Support\Branding\BrandIdentityResolver;
use Illuminate\Support\Collection;

/**
 * One ready-to-send message with every code a publisher installs for a website:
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

        $lines = [
            'مرحبًا،',
            '',
            'إليك أكواد '.$this->brand().' الخاصة بموقع '.$site->primary_domain.'، جاهزة للتركيب.',
        ];
        $section = 0;
        $this->section($lines, ++$section, 'كود الربط (Horus Loader) — مرة واحدة فقط', [
            'ضعه داخل وسم <head> في القالب الرئيسي للموقع حتى يظهر في جميع الصفحات. هذا الكود ثابت ولا يتغير عند تفعيل إعلانات جديدة.',
        ], [['label' => null, 'code' => $site->installationCode()]]);

        if ($responsive->isNotEmpty()) {
            $this->section($lines, ++$section, 'إعلانات Responsive Display ('.$this->count($responsive->count()).')', [
                'ضع كل كود داخل <body> في المكان الذي تريد ظهور الإعلان فيه، مثل أعلى المقال أو بين الفقرات أو نهاية المقال أو الشريط الجانبي.',
                'استخدم كل كود مرة واحدة فقط في الصفحة، ويمكنك تركيب بعضها أو جميعها. يتكيّف الإعلان تلقائيًا مع مقاس الشاشة.',
            ], $responsive->map(fn (Placement $p) => ['label' => 'Responsive Display '.data_get($p->metadata, 'responsive_bundle_index'), 'code' => $p->installationCode()])->all());
        }

        if ($video->isNotEmpty()) {
            $this->section($lines, ++$section, 'إعلان الفيديو (Inline → Floating)', [
                'ضعه داخل محتوى الصفحة حيث تريد أن يبدأ الفيديو، ويفضَّل بعد أول فقرة في المقال أو أسفل العنوان مباشرة.',
                'يبدأ الفيديو في مكانه، وعندما يتجاوزه الزائر بالتمرير ينتقل إلى أسفل الشاشة كفيديو عائم.',
            ], $video->values()->map(fn (Placement $p, int $i) => ['label' => $video->count() > 1 ? 'Video '.($i + 1) : 'Video', 'code' => $p->installationCode()])->all());
        }

        if ($manual->isNotEmpty()) {
            $this->section($lines, ++$section, 'أكواد إعلانات أخرى ('.$this->count($manual->count()).')', [
                'ضع كل كود داخل <body> في المكان المخصص له، مرة واحدة فقط في الصفحة.',
            ], $manual->map(fn (Placement $p) => ['label' => $p->name, 'code' => $p->installationCode()])->all());
        }

        if ($automatic->isNotEmpty()) {
            $lines[] = '';
            $lines[] = self::RULE;
            $lines[] = 'إعلانات تعمل تلقائيًا عبر كود الربط (لا تحتاج أي كود إضافي):';
            foreach ($automatic as $placement) {
                $lines[] = '• '.$this->label($placement);
            }
        }

        $codes = $responsive->count() + $video->count() + $manual->count();
        $lines[] = '';
        $lines[] = self::RULE;
        if ($codes === 0 && $automatic->isEmpty()) {
            $lines[] = 'لا توجد أكواد إعلانات مفعّلة لهذا الموقع حاليًا، وسنرسلها لك فور تفعيلها دون أي تغيير في كود الربط.';
            $lines[] = '';
        }
        $lines[] = 'ملاحظات مهمة:';
        $lines[] = '• لا تكرر كود الربط في نفس الصفحة، ولا تضع الأكواد داخل iframe.';
        $lines[] = '• انسخ الأكواد كما هي دون تعديل.';
        $lines[] = '• تبدأ الإعلانات في الظهور بعد التركيب مباشرة حسب توفر الإعلانات.';
        $lines[] = '';
        $lines[] = 'مع تحياتنا،';
        $lines[] = 'فريق '.$this->brand();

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
        return match (true) {
            $count === 1 => 'كود واحد',
            $count === 2 => 'كودان',
            $count <= 10 => $count.' أكواد',
            default => $count.' كودًا',
        };
    }

    private function brand(): string
    {
        return $this->brands->official()->name;
    }
}
