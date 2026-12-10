<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_gam_approvals', function (Blueprint $table) {
            $table->foreignUlid('site_id')->primary()->constrained()->cascadeOnDelete();
            $table->foreignUlid('gam_connection_id')->constrained();
            $table->foreignUlid('actor_id')->constrained('users');
            $table->string('network_code');
            $table->string('domain');
            $table->string('status');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->text('error')->nullable();
            $table->json('review');
            $table->json('inventory')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_attempt_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_gam_approvals');
    }
};
