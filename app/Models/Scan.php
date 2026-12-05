<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Scan extends Model
{
    use HasFactory;

    /** Unambiguous alphabet (no 0/O/1/I/L) for human-readable scan codes. */
    private const PUBLIC_ID_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    protected $fillable = ['site_id', 'trigger', 'status', 'started_at', 'finished_at', 'summary_counts', 'checks_run', 'error', 'reported_at'];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'reported_at' => 'datetime',
        'summary_counts' => 'array',
        'checks_run' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (Scan $scan): void {
            if (empty($scan->public_id)) {
                $scan->public_id = static::freshPublicId();
            }
        });
    }

    /** A random 6-char alphanumeric id, guaranteed unique against existing scans. */
    public static function freshPublicId(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 6; $i++) {
                $code .= self::PUBLIC_ID_ALPHABET[random_int(0, strlen(self::PUBLIC_ID_ALPHABET) - 1)];
            }
        } while (static::where('public_id', $code)->exists());

        return $code;
    }

    /** Route-bind scans by their public id, never the sequential primary key. */
    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function findings(): HasMany
    {
        return $this->hasMany(Finding::class);
    }
}
