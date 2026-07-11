<?php

declare(strict_types=1);

namespace App\Scanner\Versions;

enum Ecosystem: string
{
    case Composer = 'composer';
    case Npm = 'npm';

    public function osvName(): string
    {
        return match ($this) {
            self::Composer => 'Packagist',
            self::Npm => 'npm',
        };
    }

    public static function fromOsvName(string $osvName): ?self
    {
        return match ($osvName) {
            'Packagist' => self::Composer,
            'npm' => self::Npm,
            default => null,
        };
    }
}
