<?php

use App\Services\Sites\NotYetActiveSiteDefaults;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Draft, pending-verification and pending-review websites move to
     * HORUS_DIRECT and the new starting share. Active websites are untouched.
     */
    public function up(): void
    {
        app(NotYetActiveSiteDefaults::class)->apply();
    }

    public function down(): void
    {
        // Data change only; serving-mode history and audit rows record it.
    }
};
