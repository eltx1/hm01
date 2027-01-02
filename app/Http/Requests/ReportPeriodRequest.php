<?php

namespace App\Http\Requests;

use App\Services\Reporting\PerformanceMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReportPeriodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Route middleware retains workspace and report permissions.
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'from' => $this->input('from') ?: now()->startOfMonth()->toDateString(),
            'to' => $this->input('to') ?: now()->toDateString(),
        ]);
    }

    private function columns(): array
    {
        $daily = $this->routeIs('admin.reporting.index', 'admin.reporting.websites.show',
            'publisher.reporting.index', 'publisher.finance.overview');

        return $daily
            ? PerformanceMetrics::DAILY_DIMENSIONS + PerformanceMetrics::COLUMNS + PerformanceMetrics::DAILY_COLUMNS
            : PerformanceMetrics::COLUMNS;
    }

    public function byWebsite(): bool
    {
        return in_array('website', $this->validated('metrics', []), true);
    }

    public function breakdownDimension(): string
    {
        return match ($this->validated('by')) {
            'country' => 'COUNTRY',
            'device' => 'DEVICE',
            default => 'FORMAT',
        };
    }

    public function breakdownColumns(): array
    {
        // Unfilled is an ad-unit total, not a figure by format, device or country.
        return array_diff_key(PerformanceMetrics::COLUMNS, ['unfilled_impressions' => true]);
    }

    public function breakdownMetrics(): array
    {
        $columns = array_keys($this->breakdownColumns());
        // Old bookmarks may contain only the previously offered, unsupported column.
        return array_values(array_intersect($columns, $this->validated('metrics', $columns))) ?: $columns;
    }

    public function rules(): array
    {
        return [
            ...($this->routeIs('admin.reporting.ad-formats', 'admin.reporting.publishers.ad-formats', 'publisher.reporting.ad-formats')
                ? ['by' => ['nullable', 'string', Rule::in(['format', 'country', 'device'])]] : []),
            'customize' => ['sometimes', 'boolean'],
            'metrics' => [Rule::requiredIf($this->boolean('customize')), 'array', 'min:1', 'max:'.count($this->columns())],
            'metrics.*' => ['required', 'string', 'distinct', Rule::in(array_keys($this->columns()))],
            'export' => ['sometimes', Rule::in(['csv', 'video_csv'])],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', function ($attribute, $value, $fail): void {
                if (is_string($this->input('from')) && is_string($value)
                    && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $this->input('from'))
                    && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
                    try {
                        if (CarbonImmutable::parse($this->input('from'))->diffInDays(CarbonImmutable::parse($value)) > 366) {
                            $fail('Choose a reporting period of up to one year.');
                        }
                    } catch (\Throwable) { /* Date-format validation supplies the error. */ }
                }
            }],
        ];
    }

    public function selectedMetrics(array $totals = []): array
    {
        $defaults = PerformanceMetrics::defaultColumns($totals);
        if (($totals['has_site_ad_exchange'] ?? false) || ($totals['has_app_ad_exchange'] ?? false)) {
            $defaults = [...$defaults, ...array_keys(PerformanceMetrics::DAILY_COLUMNS)];
        }

        // Stable display order; request values can never become SQL columns.
        return array_values(array_intersect(array_keys($this->columns()),
            $this->validated('metrics', $defaults)));
    }
}
