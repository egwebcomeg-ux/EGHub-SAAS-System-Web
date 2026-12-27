<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\WaitlistEntry;
use App\Services\Notify\GuestNotifier;
use App\Services\Reservations\Waitlist;
use App\Services\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The waiting list at the door, for the host: who is waiting and for how long, call a party (its page rings), seat it
 * or take it off, add a walk-in by hand, and the link / on-off for the QR at the entrance. Staff tied to a branch only
 * see that branch.
 */
class WaitlistController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $branches = Branch::query()->where('is_active', true)->when($user->branch_id, fn ($q) => $q->whereKey($user->branch_id))
            ->orderBy('sort_order')->get();
        $branch = $branches->firstWhere('id', (int) $request->query('branch')) ?? $branches->first();
        $settings = Settings::all();

        return view('dashboard.waitlist', [
            'branches' => $branches, 'branch' => $branch,
            'entries' => $branch ? Waitlist::open($branch->id)->get() : collect(),
            'doneToday' => $branch ? WaitlistEntry::query()->where('branch_id', $branch->id)->whereIn('status', ['seated', 'left'])
                ->where('created_at', '>=', local_day_start(local_today()))->latest('closed_at')->limit(30)->get() : collect(),
            'enabled' => $settings['waitlist_enabled'] === '1',
            'guestUrl' => tenant()->url('wait'.($branch && $branches->count() > 1 ? '?branch='.$branch->id : '')),
            'brand' => GuestNotifier::senderName(),
            'canSettings' => ! $user->branch_id,
        ]);
    }

    /** A party added by the host (no phone in hand, or the guest asked at the door). */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'branch_id' => ['required', Rule::exists('branches', 'id')->where('tenant_id', tenant()->getTenantKey())],
            'name' => 'required|string|max:100',
            'phone' => 'required|string|max:20',
            'party_size' => 'required|integer|min:1|max:100',
        ]);
        $branch = Branch::query()->findOrFail($data['branch_id']);
        abort_if($request->user()->branch_id && $request->user()->branch_id !== $branch->id, 404);
        $phone = normalize_phone($data['phone']);
        if (! $phone) {
            return back()->withInput()->withErrors(['phone' => __('Enter a valid mobile number.')]);
        }
        Waitlist::join(['phone' => $phone] + $data, $branch, $request->user());

        return redirect()->route('dash.waitlist', ['branch' => $branch->id])->with('ok', __('Added to the waiting list.'));
    }

    public function transition(Request $request, WaitlistEntry $entry): RedirectResponse
    {
        abort_if($request->user()->branch_id && $request->user()->branch_id !== $entry->branch_id, 404);
        $data = $request->validate(['status' => ['required', Rule::in(['called', 'seated', 'left'])]]);
        match ($data['status']) {
            'called' => Waitlist::call($entry),
            'seated' => Waitlist::seat($entry),
            'left' => Waitlist::leave($entry),
        };

        return redirect()->route('dash.waitlist', ['branch' => $entry->branch_id]);
    }

    /** Whether guests can put their own name down from the link (restaurant-wide). */
    public function settings(Request $request): RedirectResponse
    {
        abort_if((bool) $request->user()->branch_id, 403);
        Settings::put(['waitlist_enabled' => $request->boolean('waitlist_enabled') ? '1' : '0']);

        return back()->with('ok', __('Settings saved.'));
    }
}
