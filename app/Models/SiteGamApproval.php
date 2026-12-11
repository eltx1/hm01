<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteGamApproval extends Model
{
    protected $primaryKey = 'site_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    protected $casts = ['review' => 'array', 'inventory' => 'array', 'progress' => 'array', 'next_attempt_at' => 'datetime', 'urls_confirmed_at' => 'datetime'];

    public function urlsConfirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'urls_confirmed_by');
    }

    public function isWorking(): bool
    {
        return in_array($this->status, ['QUEUED', 'RUNNING'], true);
    }
}
