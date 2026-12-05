<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Advisory extends Model
{
    protected $table = 'advisory_cache';

    protected $fillable = [
        'source', 'external_id', 'ecosystem', 'package', 'affected_ranges',
        'fixed_versions', 'severity', 'cvss', 'summary', 'details', 'references', 'synced_at',
    ];

    protected $casts = [
        'affected_ranges' => 'array',
        'fixed_versions' => 'array',
        'references' => 'array',
        'synced_at' => 'datetime',
    ];
}
