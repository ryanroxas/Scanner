<?php

declare(strict_types=1);

namespace App\Models;

use App\Scanner\Code\RepoSpec;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Site extends Model
{
    use HasFactory;

    /** DNS label the verification TXT record lives under. */
    public const VERIFICATION_PREFIX = '_rx-scanner';

    protected $fillable = ['name', 'primary_url', 'owner_email', 'repo_url', 'repo_branch', 'repo_username', 'repo_token'];

    protected $hidden = ['repo_token'];

    protected $casts = [
        'verified_at' => 'datetime',
        'repo_token' => 'encrypted',
    ];

    protected static function booted(): void
    {
        static::creating(function (Site $site): void {
            if (empty($site->verification_token)) {
                $site->verification_token = Str::random(40);
            }
        });
    }

    public function settings(): HasOne
    {
        return $this->hasOne(SiteScanSetting::class);
    }

    public function scans(): HasMany
    {
        return $this->hasMany(Scan::class);
    }

    /** Registrable host for the site, without a leading www. */
    public function host(): string
    {
        $host = (string) parse_url($this->primary_url, PHP_URL_HOST);

        return (string) Str::of($host)->lower()->after('://')->ltrim('.')->replaceFirst('www.', '');
    }

    /** Fully-qualified DNS name the verification TXT record must live at. */
    public function verificationName(): string
    {
        return self::VERIFICATION_PREFIX.'.'.$this->host();
    }

    /** The exact TXT value the site owner must publish. */
    public function expectedTxtValue(): string
    {
        return 'rx-verify='.$this->verification_token;
    }

    /** Source repository to scan, or null when none is configured. */
    public function repoSpec(): ?RepoSpec
    {
        if (blank($this->repo_url)) {
            return null;
        }

        return new RepoSpec(
            url: $this->repo_url,
            branch: filled($this->repo_branch) ? $this->repo_branch : null,
            username: filled($this->repo_username) ? $this->repo_username : 'x-access-token',
            token: filled($this->repo_token) ? $this->repo_token : null,
        );
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    public function scopeVerified(Builder $query): Builder
    {
        return $query->whereNotNull('verified_at');
    }
}
