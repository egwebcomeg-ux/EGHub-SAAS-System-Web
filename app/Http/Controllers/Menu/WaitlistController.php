<?php

namespace App\Http\Controllers\Menu;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\WaitlistEntry;
use App\Services\Entitlements;
use App\Services\Menu\MenuCatalog;
use App\Services\Reservations\Waitlist;
use App\Services\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The waiting list at the door: /wait (the QR at the entrance: name, mobile, how many), then /wait/{token}, the
 * party's own page that shows its place in line and rings when staff call it. Never page-cached.
 */
class WaitlistController extends Controller
{
    public function create(Request $request): View
    {
        abort_unless(Waitlist::enabled(), 404);
        $branches = Branch::query()->where('is_active', true)->orderBy('sort_order')->get();
        $branch = $branches->firstWhere('id', (int) $request->query('branch')) ?? MenuCatalog::defaultBranch();

        return view('menu.wait', [
            'settings' => Settings::all(), 'branches' => $branches, 'branch' => $branch,
            'waiting' => Waitlist::open($branch->id)->count(),
            'maxParty' => max(1, (int) Settings::get('reservation_max_party')),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(Waitlist::enabled(), 404);
        $data = $request->validate([
            'branch_id' => 'required|integer',
            'name' => 'required|string|max:100',
            'phone' => 'required|string|max:20',
            'party_size' => 'required|integer|min:1|max:100',
        ], [], ['name' => __('Your name'), 'phone' => __('Mobile number'), 'party_size' => __('Guests')]);
        $branch = Branch::query()->where('is_active', true)->find($data['branch_id']) ?? abort(404);
        $phone = normalize_phone($data['phone']);
        if (! $phone) {
            return back()->withInput()->withErrors(['phone' => __('Enter a valid mobile number.')]);
        }
        $entry = Waitlist::join(['phone' => $phone] + $data, $branch);

        return redirect()->route('menu.wait.show', $entry->token);
    }

    public function show(string $token): View
    {
        $entry = $this->entry($token);

        return view('menu.waiting', ['entry' => $entry->load('branch'), 'state' => Waitlist::state($entry), 'settings' => Settings::all()]);
    }

    /** Polled by the party's page. */
    public function state(string $token): JsonResponse
    {
        return response()->json(Waitlist::state($this->entry($token)), 200, AccountController::HEADERS);
    }

    public function leave(string $token): RedirectResponse
    {
        Waitlist::leave($this->entry($token));

        return back();
    }

    /** A party keeps its page while the restaurant has the feature, even if it stops taking new names. */
    private function entry(string $token): WaitlistEntry
    {
        abort_unless(Entitlements::current()->allows('reservations'), 404);

        return WaitlistEntry::query()->where('token', $token)->firstOrFail();
    }
}
