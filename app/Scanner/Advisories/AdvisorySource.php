<?php

declare(strict_types=1);

namespace App\Scanner\Advisories;

use App\Scanner\Versions\Ecosystem;

interface AdvisorySource
{
    /**
     * @return iterable<AdvisoryData>
     */
    public function fetch(Ecosystem $ecosystem): iterable;
}
