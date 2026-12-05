<?php

declare(strict_types=1);

namespace App\Scanner\Checks\Accessibility;

use App\Scanner\Checks\Support\HtmlPageCheck;
use App\Scanner\FindingData;
use App\Scanner\Severity;
use App\Scanner\SiteTarget;

class FormLabelCheck extends HtmlPageCheck
{
    public function key(): string
    {
        return 'a11y_form_labels';
    }

    public function run(SiteTarget $target): array
    {
        // Form controls a screen reader can't name: no aria-label/-labelledby,
        // no title, and no id to be the target of a <label for>. Buttons,
        // submits and hidden fields don't need a visible label.
        $unlabeled = $this->document($this->fetch($target))->count(
            "//input[not(@type) or (@type!='hidden' and @type!='submit' and @type!='button' and @type!='reset' and @type!='image')]"
            ."[not(@aria-label)][not(@aria-labelledby)][not(@title)][not(@id)]"
        );

        if ($unlabeled === 0) {
            return [];
        }

        return [new FindingData(
            $this->key(),
            Severity::Low,
            "{$unlabeled} form field".($unlabeled === 1 ? '' : 's').' with no accessible label',
            ['count' => $unlabeled],
            'form_labels',
        )];
    }
}
