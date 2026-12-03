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

    protected $fillable = ['store_id', 'trigger', 'status', 'started_at', 'finished_at', 'summary_counts', 'error', 'reported_at'];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'reported_at' => 'datetime',
        'summary_counts' => 'array',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function findings(): HasMany
    {
        return $this->hasMany(Finding::class);
    }
}
