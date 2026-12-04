<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteScanSetting extends Model
{
    protected $fillable = ['site_id', 'enabled', 'frequency', 'next_due_at', 'recipients', 'manifest_source', 'checkout_path'];

    protected $casts = [
        'enabled' => 'boolean',
        'next_due_at' => 'datetime',
        'recipients' => 'array',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
