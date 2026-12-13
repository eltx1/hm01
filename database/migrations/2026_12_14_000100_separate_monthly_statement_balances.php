<?php

use App\Models\PublisherStatement;
use App\Services\Audit\AuditRecorder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Only restate the live collection fields. Keep the issued snapshots,
    // hashes, earnings, period totals, settlement evidence and IDs intact.
    public function up(): void
    {
        DB::transaction(function (): void {
            $groups = DB::table('publisher_statements')
                ->where(fn ($q) => $q->where('opening_balance_minor', '!=', 0)
                    ->orWhere('carry_forward_minor', '!=', 0)->orWhere('status', 'CARRIED_FORWARD'))
                ->distinct()->orderBy('organization_id')->orderBy('publisher_id')->orderBy('currency')
                ->get(['organization_id', 'publisher_id', 'currency']);

            foreach ($groups as $group) {
                $statements = PublisherStatement::withoutGlobalScopes()
                    ->where('publisher_statements.organization_id', $group->organization_id)
                    ->where('publisher_statements.publisher_id', $group->publisher_id)
                    ->where('publisher_statements.currency', $group->currency)
                    ->join('financial_periods as fp', 'fp.id', '=', 'publisher_statements.financial_period_id')
                    ->orderBy('fp.period_key')->orderBy('publisher_statements.id')
                    ->lockForUpdate()->get(['publisher_statements.*', 'fp.period_key as month_key',
                        'fp.currency as period_currency', 'fp.status as period_status']);

                $previous = 0;
                $previousMonth = null;
                $before = $after = 0;
                $changes = [];
                foreach ($statements as $row) {
                    $opening = (int) $row->opening_balance_minor;
                    $outgoing = (int) $row->carry_forward_minor;
                    $status = $row->getRawOriginal('status');
                    $due = (int) $row->balance_due_minor;
                    $touched = $opening !== 0 || $outgoing !== 0 || $status === 'CARRIED_FORWARD';
                    if (! $touched && ($status === 'DRAFT' || ! $row->finalized_at)) {
                        continue;
                    }

                    if ($opening !== $previous || $row->month_key === $previousMonth || $opening < 0 || $outgoing < 0) {
                        throw new RuntimeException('Monthly carry does not match the preceding statement. Reconcile before continuing.');
                    }
                    $previous = $outgoing;
                    $previousMonth = $row->month_key;
                    // Under the old rule, each forwarded amount was counted
                    // only at its destination (or on the last statement).
                    $before += $due - $outgoing;
                    if (! $touched) {
                        $after += $due;

                        continue;
                    }

                    $credits = (int) $row->publisher_earnings_minor + (int) $row->affiliate_earnings_minor;
                    if (! $row->finalized_at || $row->period_status !== 'CLOSED' || $row->period_currency !== $row->currency
                        || ! in_array($status, ['BELOW_THRESHOLD', 'CARRIED_FORWARD', 'PENDING_INVOICE'], true)
                        || $credits < 0 || $due !== $credits + $opening
                        || ($status === 'PENDING_INVOICE' ? $outgoing !== 0 : $outgoing !== $due)
                        || (int) $row->paid_minor !== 0 || $row->publisher_invoice_number !== null
                        || $row->publisher_invoice_path !== null || $row->publisher_invoice_uploaded_at !== null
                        || ! in_array($row->getRawOriginal('publisher_invoice_status'), ['NOT_REQUIRED', 'REQUIRED'], true)
                        || DB::table('publisher_payments')->where('publisher_statement_id', $row->id)->lockForUpdate()->first(['id'])) {
                        throw new RuntimeException('Prior settlement, invoice or inconsistent statement requires manual reconciliation. No balances changed.');
                    }
                    $after += $credits;
                    $newStatus = $credits === 0 ? 'FINALIZED' :
                        ($credits < (int) $row->payment_threshold_minor ? 'BELOW_THRESHOLD' : 'PENDING_INVOICE');
                    $changes[] = [$row, [
                        'opening_balance_minor' => 0, 'carry_forward_minor' => 0,
                        'balance_due_minor' => $credits, 'status' => $newStatus,
                        'publisher_invoice_status' => $newStatus === 'PENDING_INVOICE' ? 'REQUIRED' : 'NOT_REQUIRED',
                    ]];
                }
                if ($before + $previous !== $after) {
                    throw new RuntimeException('Independent statements must preserve the publisher total in each currency.');
                }
                foreach ($changes as [$row, $new]) {
                    $old = array_intersect_key($row->getRawOriginal(), $new);
                    DB::table('publisher_statements')->where('id', $row->id)
                        ->where('organization_id', $row->organization_id)->where('publisher_id', $row->publisher_id)
                        ->update($new + ['updated_at' => now()]);
                    app(AuditRecorder::class)->record('finance.statement.month_isolated', $row->organization_id, null,
                        $row, $old, $new, ['period' => $row->month_key, 'currency' => $row->currency,
                            'issued_snapshot_hash' => $row->snapshot_hash, 'settlements_changed' => false]);
                }
            }
        });
    }

    public function down(): void
    {
        // Never reintroduce duplicate balances or undo a later payment on rollback.
    }
};
