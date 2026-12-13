<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // The existing per-organization key allows multiple NULL organizations.
        // Never guess which historical reports, statements or payments to merge.
        if (DB::table('financial_periods')->whereNull('organization_id')
            ->select('period_key', 'currency')->groupBy('period_key', 'currency')
            ->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Duplicate global financial periods require reconciliation before migration.');
        }

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('CREATE UNIQUE INDEX financial_periods_global_unique ON financial_periods (period_key, currency) WHERE organization_id IS NULL');

            return;
        }

        // RTRIM makes the CHAR expression independent of MariaDB padding modes.
        DB::statement('ALTER TABLE financial_periods
            ADD COLUMN global_period_marker TINYINT GENERATED ALWAYS AS (CASE WHEN RTRIM(organization_id) IS NULL THEN 1 ELSE NULL END) VIRTUAL,
            ADD UNIQUE INDEX financial_periods_global_unique (period_key, currency, global_period_marker)');
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP INDEX financial_periods_global_unique');

            return;
        }

        DB::statement('ALTER TABLE financial_periods
            DROP INDEX financial_periods_global_unique, DROP COLUMN global_period_marker');
    }
};
