<?php

namespace App\Services\Reporting;

use App\Models\Publisher;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Daily facts have no reliable intraday split. Admin edits start on the next report date. */
final class AffiliateTerms
{
    private array $versions = [];

    public static function lock(): void
    {
        // Serialize graph edits before checking ancestry, including concurrent opposite moves.
        DB::table('affiliate_terms')->where('subject', 'DEFAULT')->where('effective_on', '1000-01-01')
            ->lockForUpdate()->firstOrFail();
    }

    public static function scheduleDefault(int $rate): void
    {
        DB::table('affiliate_terms')->updateOrInsert(
            ['subject' => 'DEFAULT', 'effective_on' => today()->addDay()->toDateString()],
            ['rate_bp' => $rate],
        );
    }

    private static function snapshot(Publisher $publisher): array
    {
        return [
            'rate_bp' => $publisher->affiliate_commission_override_bp,
            'referrer_id' => $publisher->referred_by_publisher_id,
            'joined_on' => $publisher->referred_at?->toDateString(),
        ];
    }

    /** Caller holds the graph lock and publisher row lock inside the audit transaction. */
    public static function edit(Publisher $publisher, ?string $parent, User $actor, array $changes = []): void
    {
        $before = self::snapshot($publisher);
        $old = $before + ['referral_code' => $publisher->referral_code];
        $effective = today()->addDay();
        if ($parent !== $publisher->referred_by_publisher_id) {
            $seen = [$publisher->id => true];
            $cursor = $parent;
            while ($cursor !== null) {
                $node = Publisher::withoutGlobalScope('organization')->find($cursor);
                if (! $node || isset($seen[$node->id])) {
                    throw ValidationException::withMessages(['referred_by_publisher_id' => 'Invalid referrer or referral cycle.']);
                }
                $seen[$node->id] = true;
                $cursor = $node->referred_by_publisher_id;
            }
            $changes['referred_by_publisher_id'] = $parent;
            $changes['referred_at'] = $parent ? $effective : null;
        }

        $publisher->fill($changes);
        if (! $publisher->isDirty()) {
            return;
        }
        $publisher->save();
        $after = self::snapshot($publisher);
        if ($before !== $after) {
            DB::table('affiliate_terms')->insertOrIgnore(['subject' => $publisher->id, 'effective_on' => '1000-01-01'] + $before);
            DB::table('affiliate_terms')->updateOrInsert(
                ['subject' => $publisher->id, 'effective_on' => $effective->toDateString()], $after,
            );
        }
        app(AuditRecorder::class)->record('publisher_affiliate.publisher.updated', $publisher->organization_id,
            $actor, $publisher, $old, $after + ['referral_code' => $publisher->referral_code, 'effective_on' => $effective->toDateString()]);
    }

    /** Publishers without admin edits retain their original signup date and override. */
    public function __construct(iterable $publishers)
    {
        $subjects = ['DEFAULT'];
        foreach ($publishers as $publisher) {
            $subjects[] = $publisher->id;
            $this->versions[$publisher->id]['1000-01-01'] = self::snapshot($publisher);
            if ($publisher->referred_by_publisher_id) {
                $subjects[] = $publisher->referred_by_publisher_id;
            }
        }
        $rows = DB::table('affiliate_terms')->whereIn('subject', array_unique($subjects))->orderBy('effective_on')->get();
        $parents = $rows->pluck('referrer_id')->filter()->unique()->diff($subjects);
        $history = $rows->concat(DB::table('affiliate_terms')->whereIn('subject', $parents)->orderBy('effective_on')->get());
        foreach ($history as $row) {
            $this->versions[$row->subject][$row->effective_on] = (array) $row;
        }
        $missing = array_diff(array_merge($subjects, $parents->all()), array_keys($this->versions));
        foreach (Publisher::withoutGlobalScopes()->whereIn('id', $missing)->get() as $parent) {
            $this->versions[$parent->id]['1000-01-01'] = self::snapshot($parent);
        }
    }

    private function at(string $id, string $date): array
    {
        foreach (array_reverse($this->versions[$id] ?? [], true) as $start => $version) {
            if ($start <= $date) {
                return $version;
            }
        }

        return [];
    }

    public function rate(string $id, string $date): int
    {
        return (int) ($this->at($id, $date)['rate_bp'] ?? $this->at('DEFAULT', $date)['rate_bp']);
    }

    public function referrer(string $id, string $date): ?string
    {
        $terms = $this->at($id, $date);
        $parent = $terms['referrer_id'] ?? null;

        return $parent && $parent !== $id && ($terms['joined_on'] ?? '') <= $date ? $parent : null;
    }
}
