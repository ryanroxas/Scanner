<?php

declare(strict_types=1);

namespace App\Models;

use App\Scanner\Severity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Finding extends Model
{
    use HasFactory;

    protected $fillable = [
        'scan_id', 'store_id', 'check_key', 'severity', 'title',
        'detail', 'advisory_id', 'fingerprint', 'first_seen_at', 'resolved_at',
    ];

    protected $casts = [
        'severity' => Severity::class,
        'detail' => 'array',
        'first_seen_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function scan(): BelongsTo
    {
        return $this->belongsTo(Scan::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function advisory(): BelongsTo
    {
        return $this->belongsTo(Advisory::class);
    }
}
