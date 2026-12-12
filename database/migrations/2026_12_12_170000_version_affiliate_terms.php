<?php

use App\Services\Reporting\PublisherAffiliateService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliate_terms', function (Blueprint $table): void {
            $table->string('subject', 32); // Publisher ULID or DEFAULT
            $table->date('effective_on');
            $table->unsignedInteger('rate_bp')->nullable();
            $table->ulid('referrer_id')->nullable()->index();
            $table->date('joined_on')->nullable();
            $table->primary(['subject', 'effective_on']);
        });
        DB::table('affiliate_terms')->insert(['subject' => 'DEFAULT', 'effective_on' => '1000-01-01',
            'rate_bp' => app(PublisherAffiliateService::class)->defaultRateBp()]);

        // Keep a leading source index for the MySQL FK before dropping the old unique key.
        Schema::table('publisher_affiliate_commissions', function (Blueprint $table): void {
            $table->unique(['source_publisher_statement_id', 'referrer_publisher_id', 'commission_rate_bp'], 'affiliate_statement_rate_unique');
        });
        Schema::table('publisher_affiliate_commissions', fn (Blueprint $table) => $table->dropUnique('pub_aff_source_stmt_unique'));
    }

    public function down(): void
    {
        // Fail safely if a statement already has multiple legitimate allocations.
        Schema::table('publisher_affiliate_commissions', fn (Blueprint $table) => $table->unique('source_publisher_statement_id', 'pub_aff_source_stmt_unique'));
        Schema::table('publisher_affiliate_commissions', fn (Blueprint $table) => $table->dropUnique('affiliate_statement_rate_unique'));
        Schema::dropIfExists('affiliate_terms');
    }
};
