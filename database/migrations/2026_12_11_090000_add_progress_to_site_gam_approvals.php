<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_gam_approvals', function (Blueprint $table) {
            $table->json('progress')->nullable()->after('inventory');
            $table->timestamp('urls_confirmed_at')->nullable()->after('progress');
            $table->foreignUlid('urls_confirmed_by')->nullable()->after('urls_confirmed_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('site_gam_approvals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('urls_confirmed_by');
            $table->dropColumn(['progress', 'urls_confirmed_at']);
        });
    }
};
