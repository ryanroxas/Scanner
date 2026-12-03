<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Store extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'primary_url', 'owner_email'];

    public function settings(): HasOne
    {
        return $this->hasOne(StoreScanSetting::class);
    }

    public function scans(): HasMany
    {
        return $this->hasMany(Scan::class);
    }
}
