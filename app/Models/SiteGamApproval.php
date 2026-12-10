<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SiteGamApproval extends Model
{
    protected $primaryKey = 'site_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    protected $casts = ['review' => 'array', 'inventory' => 'array'];
}
