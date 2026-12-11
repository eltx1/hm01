<?php

namespace App\Jobs;

use App\Enums\SiteStatus;
use App\Models\Site;
use App\Services\Compliance\AdsTxtVerifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Re-verifies a website's ads.txt right after it becomes active. Activation
 * switches the expected file from the two HMP/HMS activation records to the
 * full production file, so the activation-time check no longer matches and
 * would read as stale until the daily sweep.
 */
final class VerifySiteAdsTxt implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(public readonly string $siteId) {}

    public function handle(AdsTxtVerifier $verifier): void
    {
        $site = Site::withoutGlobalScopes()->whereNull('deleted_at')->find($this->siteId);
        if (! $site || $site->status !== SiteStatus::Active) {
            return;
        }

        try {
            $verifier->verify($site, 'SCHEDULED');
        } catch (Throwable $exception) {
            // The daily supply-chain:check sweep remains the fallback.
            Log::warning('Post-activation ads.txt verification failed.', [
                'site_id' => $site->id,
                'error' => $exception::class,
            ]);
        }
    }
}
