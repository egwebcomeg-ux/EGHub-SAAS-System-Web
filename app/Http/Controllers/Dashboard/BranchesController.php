<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Services\Entitlements;
use App\Support\MapsLink;
use App\Support\OpeningHours;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class BranchesController extends Controller
{
    public function index(): View
    {
        return view('dashboard.branches', [
            'branches' => Branch::query()->withCount('tables')->orderBy('sort_order')->orderBy('id')->get(),
            'canAdd' => Entitlements::current()->canAdd('branches'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $rights = Entitlements::current();
        if (! $rights->canAdd('branches')) {
            return back()->withErrors(['limit' => $rights->upgradeMessage('branches')]);
        }
        $data = $this->validated($request);
        $base = Str::slug($data['name_en'] ?? '') ?: 'branch';
        $slug = $base;
        for ($i = 2; Branch::query()->where('slug', $slug)->exists(); $i++) {
            $slug = "$base-$i";
        }
        Branch::query()->create($data + ['slug' => $slug, 'sort_order' => (int) Branch::query()->max('sort_order') + 1]);

        return back()->with('ok', __('Branch added.'));
    }

    public function update(Request $request, Branch $branch): RedirectResponse
    {
        $data = $this->validated($request);
        $data['is_active'] = $request->boolean('is_active');
        if (! $data['is_active'] && Branch::query()->where('is_active', true)->whereKeyNot($branch->id)->doesntExist()) {
            return back()->withErrors(['branch' => __('Keep at least one active branch.')]);
        }
        $branch->update($data);

        return back()->with('ok', __('Branch saved.'));
    }

    /** @return array<string,mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:80',
            'name_en' => 'nullable|string|max:80',
            'address' => 'nullable|string|max:200',
            'phone' => 'nullable|string|max:20',
            'whatsapp' => 'nullable|string|max:20',
            'working_hours' => 'nullable|string|max:100',
            // read with the opening time of the working hours: closed from it until the branch opens again
            'last_order_at' => ['nullable', 'date_format:H:i', function (string $attribute, mixed $value, Closure $fail) use ($request) {
                if (OpeningHours::window($request->input('working_hours')) === null) {
                    $fail(__('Write the working hours in a form we can read (e.g. 12 PM – 2 AM) so online orders know when to open again.'));
                }
            }],
            'maps_url' => 'nullable|url|max:300',
            'lat' => 'nullable|numeric|between:-90,90|required_with:lng',
            'lng' => 'nullable|numeric|between:-180,180|required_with:lat',
        ]);
        // the coordinates feed "nearest branch" on the menu; a Google Maps link with them fills empty fields
        $point = ($data['lat'] ?? null) !== null ? ['lat' => (float) $data['lat'], 'lng' => (float) $data['lng']] : MapsLink::coordinates($data['maps_url'] ?? null);
        unset($data['lat'], $data['lng']);

        $last = $data['last_order_at'] ?? null;
        unset($data['last_order_at']);

        return array_map(fn ($v) => $v ?? '', $data) + ['whatsapp' => null, 'maps_url' => null, 'lat' => $point['lat'] ?? null, 'lng' => $point['lng'] ?? null,
            'last_order_at' => $last];
    }
}
