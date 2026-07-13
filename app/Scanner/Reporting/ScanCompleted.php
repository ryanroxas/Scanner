<?php

declare(strict_types=1);

namespace App\Scanner\Reporting;

use App\Models\Scan;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ScanCompleted
{
    use Dispatchable, SerializesModels;

    public function __construct(public Scan $scan) {}
}
