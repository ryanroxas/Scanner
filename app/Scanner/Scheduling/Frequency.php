<?php

declare(strict_types=1);

namespace App\Scanner\Scheduling;

use Carbon\CarbonInterface;

enum Frequency: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';
    case Monthly = 'monthly';

    public function next(CarbonInterface $from): CarbonInterface
    {
        return match ($this) {
            self::Daily => $from->copy()->addDay(),
            self::Weekly => $from->copy()->addWeek(),
            self::Monthly => $from->copy()->addMonth(),
        };
    }

    public static function fromString(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Weekly;
    }
}
