<?php

declare(strict_types=1);

namespace App\Scanner\Code;

interface TrivyScanner
{
    /**
     * Scan the workspace; the result (or failure) is shared by every caller for that workspace.
     *
     * @throws TrivyException
     */
    public function scan(RepoWorkspace $ws): TrivyReport;
}
