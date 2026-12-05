<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Seo;

use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class SeoCanonicalCheck extends AbstractSeoCheck
{
    public function key(): string
    {
        return 'seo_canonical';
    }

    public function run(SiteTarget $target): array
    {
        $canonical = $this->document($this->fetch($target))->linkRel('canonical');

        if ($canonical === null) {
            return [new FindingData($this->key(), Severity::Low, 'No canonical URL declared', ['url' => $target->url], 'missing')];
        }

        if (! preg_match('#^https?://#i', $canonical)) {
            return [new FindingData($this->key(), Severity::Info, 'Canonical URL is not an absolute URL', ['canonical' => $canonical], 'relative')];
        }

        return [];
    }
}
