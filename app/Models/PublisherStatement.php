<?php

namespace App\Models;

use App\Enums\PublisherInvoiceStatus;
use App\Enums\PublisherStatementStatus;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PublisherStatement extends Model
{
    use BelongsToOrganization, HasUlids;

    protected $fillable = [
        'organization_id', 'publisher_id', 'financial_period_id', 'statement_number',
        'status', 'currency', 'opening_balance_minor', 'gross_revenue_minor',
        'deductions_minor', 'net_revenue_minor', 'publisher_earnings_minor',
        'affiliate_earnings_minor', 'paid_minor', 'balance_due_minor', 'carry_forward_minor',
        'payment_threshold_minor', 'revenue_rule_version_id', 'line_items',
        'snapshot', 'snapshot_hash', 'finalized_at', 'finalized_by',
        'publisher_invoice_number', 'publisher_invoice_path',
        'publisher_invoice_uploaded_at', 'publisher_invoice_uploaded_by',
        'publisher_invoice_status', 'publisher_invoice_reviewed_at',
        'publisher_invoice_reviewed_by', 'publisher_invoice_review_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => PublisherStatementStatus::class,
            'publisher_invoice_status' => PublisherInvoiceStatus::class,
            'affiliate_earnings_minor' => 'integer',
            'line_items' => 'array', 'snapshot' => 'array',
            'finalized_at' => 'datetime', 'publisher_invoice_uploaded_at' => 'datetime',
            'publisher_invoice_reviewed_at' => 'datetime',
        ];
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(Publisher::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(FinancialPeriod::class, 'financial_period_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PublisherPayment::class);
    }

    public function affiliateSourceCommissions(): HasMany
    {
        return $this->hasMany(PublisherAffiliateCommission::class, 'source_publisher_statement_id');
    }

    public function invoiceRequired(): bool
    {
        return $this->publisher_invoice_status !== PublisherInvoiceStatus::NotRequired;
    }

    public function monthlyCredits(): int
    {
        return (int) $this->publisher_earnings_minor + (int) $this->affiliate_earnings_minor;
    }

    public function isMonthlyBalance(): bool
    {
        return (int) $this->opening_balance_minor === 0 && (int) $this->carry_forward_minor === 0
            && (int) $this->paid_minor >= 0
            && $this->monthlyCredits() === (int) $this->paid_minor + (int) $this->balance_due_minor;
    }

    public function hasPayableBalance(): bool
    {
        return $this->finalized_at !== null
            && $this->isMonthlyBalance()
            && (int) $this->balance_due_minor > 0
            && (int) $this->balance_due_minor + (int) $this->paid_minor >= (int) $this->payment_threshold_minor
            && ! in_array($this->status, [
                PublisherStatementStatus::Draft, PublisherStatementStatus::Paid,
                PublisherStatementStatus::BelowThreshold, PublisherStatementStatus::CarriedForward,
            ], true);
    }

    public function canUploadInvoice(): bool
    {
        return $this->hasPayableBalance()
            && in_array($this->publisher_invoice_status, [PublisherInvoiceStatus::Required, PublisherInvoiceStatus::Rejected], true);
    }

    public function scopeOutstandingBalances(Builder $query): Builder
    {
        return $query->whereNotNull('finalized_at')
            ->whereNotIn('status', [PublisherStatementStatus::Draft->value, PublisherStatementStatus::Paid->value])
            ->where('balance_due_minor', '>', 0);
    }
}
