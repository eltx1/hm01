<?php

namespace App\Models;

use App\Enums\ReconciliationStatus;
use App\Enums\ReportGranularity;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReconciliationRun extends Model
{
    use BelongsToOrganization, HasUlids;

    protected $fillable = [
        'organization_id', 'report_source_connection_id', 'report_import_job_id',
        'period_start', 'period_end', 'granularity', 'status', 'source_totals',
        'stored_totals', 'differences', 'discrepancy_basis_points', 'warnings',
        'error_message', 'started_at', 'completed_at', 'created_by',
        'remediation_note', 'remediated_at', 'remediated_by',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'datetime', 'period_end' => 'datetime',
            'granularity' => ReportGranularity::class, 'status' => ReconciliationStatus::class,
            'source_totals' => 'array', 'stored_totals' => 'array',
            'differences' => 'array', 'warnings' => 'array',
            'started_at' => 'datetime', 'completed_at' => 'datetime',
            'remediated_at' => 'datetime',
        ];
    }

    /**
     * Legacy MATCHED runs could have no monetary comparison at all. Classify
     * them as warnings for aggregate counts, filters and open-period checks
     * without changing recorded history. Keep in sync with ReconciliationEvidence.
     */
    public function scopeReviewStatusIn(Builder $query, array $statuses): Builder
    {
        $matched = in_array(ReconciliationStatus::Matched->value, $statuses, true);
        $warning = in_array(ReconciliationStatus::Warning->value, $statuses, true);
        if ($matched === $warning) {
            return $query->whereIn('status', $statuses);
        }

        $verified = static function (Builder $comparison): void {
            $grammar = $comparison->getQuery()->getGrammar();
            $comparison->whereNotNull('differences->gross_revenue_minor->difference');
            foreach (['source', 'stored'] as $side) {
                $total = $side.'_totals->gross_revenue_minor';
                $recorded = 'differences->gross_revenue_minor->'.$side;
                // Compare canonical integer strings. A blank reference must
                // never equal a recorded zero by implicit numeric conversion.
                $comparison->whereNotNull($total)->whereNotNull($recorded)
                    ->whereRaw('cast('.$grammar->wrap($total).' as char) = cast('.$grammar->wrap($recorded).' as char)');
            }
        };

        return $query->where(function (Builder $filter) use ($statuses, $matched, $verified): void {
            $filter->whereIn('status', array_diff($statuses, [ReconciliationStatus::Matched->value]))
                ->orWhere(function (Builder $run) use ($matched, $verified): void {
                    $run->where('status', ReconciliationStatus::Matched->value);
                    $matched ? $run->where($verified) : $run->whereNot($verified);
                });
        });
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(ReportSourceConnection::class, 'report_source_connection_id');
    }

    public function import(): BelongsTo
    {
        return $this->belongsTo(ReportImportJob::class, 'report_import_job_id');
    }

    public function remediator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'remediated_by');
    }
}
