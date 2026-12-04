<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Scanner\Reporting\DashboardData;
use Illuminate\View\View;

class DashboardController
{
    public function index(): View
    {
        return view('admin.dashboard', DashboardData::build());
    }
}
