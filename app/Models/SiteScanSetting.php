<?php

declare(strict_types=1);

namespace App\Models;

use App\Scanner\Checks\ScanTemplate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteScanSetting extends Model
{
    protected $fillable = ['site_id', 'enabled', 'frequency', 'next_due_at', 'recipients', 'manifest_source', 'checkout_path', 'enabled_checks', 'active_scanning_authorized', 'scan_template'];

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
     * The check keys that run for this site. A preset template resolves to its
     * catalog-backed list; 'custom' (or legacy null) uses enabled_checks, where
     * null/empty means "run everything".
     *
     * @return string[]|null  null = every check
     */
    public function effectiveCheckKeys(): ?array
    {
        if (! ScanTemplate::isCustom($this->scan_template)) {
            return ScanTemplate::checksFor($this->scan_template);
        }

        return empty($this->enabled_checks) ? null : $this->enabled_checks;
    }

    /** Whether a check key should run for this site. */
    public function runsCheck(string $key): bool
    {
        $keys = $this->effectiveCheckKeys();

        return $keys === null || in_array($key, $keys, true);
    }
}
