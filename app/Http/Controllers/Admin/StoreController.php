<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Models\Store;
use App\Scanner\Scheduling\ScanStoreJob;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class StoreController
{
    public function index(): View
    {
        return view('admin.stores.index', [
            'stores' => Store::with('settings')->withCount('scans')->latest()->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.stores.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'primary_url' => ['required', 'url', 'max:255'],
            'frequency' => ['nullable', 'in:daily,weekly,monthly'],
        ]);

        $store = Store::create([
            'name' => $data['name'],
            'primary_url' => $data['primary_url'],
        ]);

        $store->settings()->create([
            'enabled' => true,
            'frequency' => $data['frequency'] ?? 'weekly',
            'next_due_at' => now(),
        ]);

        return redirect()->route('admin.stores.index')->with('status', "Added {$store->name}.");
    }

    public function scan(Store $store): RedirectResponse
    {
        ScanStoreJob::dispatch($store, 'on_demand');

        return redirect()->route('admin.scans.index')->with('status', "Queued a scan for {$store->name}.");
    }

    public function destroy(Store $store): RedirectResponse
    {
        $name = $store->name;
        $store->delete(); // scans, findings and settings cascade at the DB level

        return redirect()
            ->route('admin.stores.index')
            ->with('status', "Deleted {$name} and all of its scans.");
    }
}
