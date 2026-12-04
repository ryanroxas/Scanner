<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteScanSetting extends Model
{
    protected $fillable = ['site_id', 'enabled', 'frequency', 'next_due_at', 'recipients', 'manifest_source', 'checkout_path', 'enabled_checks', 'active_scanning_authorized'];

    protected $casts = [
        'enabled' => 'boolean',
        'next_due_at' => 'datetime',
        'recipients' => 'array',
        'enabled_checks' => 'array',
        'active_scanning_authorized' => 'boolean',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Whether a check key should run for this site. A null/empty profile means
     * "run everything"; otherwise only keys explicitly in the profile run.
     */
    public function runsCheck(string $key): bool
    {
        $enabled = $this->enabled_checks;

        return empty($enabled) || in_array($key, $enabled, true);
    }
}
