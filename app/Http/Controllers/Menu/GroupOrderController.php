<?php

namespace App\Http\Controllers\Menu;

use App\Http\Controllers\Controller;
use App\Models\GroupOrder;
use App\Models\GroupOrderMember;
use App\Services\Marketing\SavedCarts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Group orders on the menu (resources/js/menu.js): a guest starts one and shares its link; each friend sends their
 * own lines with their name; the guest who started it (the only phone with the host key) reads them, takes them into
 * their cart and sends one order through the normal checkout, so prices and rules are the order's own. Only item ids,
 * options, quantities and notes are kept, never amounts. Never page-cached.
 */
class GroupOrderController extends Controller
{
    /** A guest starts a group: the link for friends and the key their own phone keeps. */
    public function start(Request $request): JsonResponse
    {
        abort_unless(GroupOrder::enabled(), 404);
        $data = $request->validate(['name' => 'nullable|string|max:60']);
        $group = GroupOrder::query()->create([
            'token' => random_token(12), 'host_key' => random_token(16), 'host_name' => trim((string) ($data['name'] ?? '')),
        ]);

        return response()->json([
            'token' => $group->token, 'host_key' => $group->host_key, 'url' => route('menu.show', ['group' => $group->token]),
        ], 201, AccountController::HEADERS);
    }

    /** Who started the group and whether it still takes lines; with the host key, everyone's lines. */
    public function show(Request $request, string $token): JsonResponse
    {
        $group = $this->group($token);
        $host = hash_equals($group->host_key, (string) $request->query('key', ''));

        return response()->json([
            'open' => $group->isOpen(),
            'host' => $group->host_name,
            'members' => $host ? $group->members()->orderBy('id')->get()->map(fn (GroupOrderMember $m) => [
                'id' => $m->id, 'name' => $m->name, 'lines' => array_values((array) $m->lines), 'taken' => $m->taken_at !== null,
            ])->all() : null,
        ], 200, AccountController::HEADERS);
    }

    /** A friend sends (or replaces) their lines; once the host took them they can no longer change. */
    public function join(Request $request, string $token): JsonResponse
    {
        $group = $this->group($token);
        $data = $request->validate([
            'key' => ['required', 'regex:/^[a-f0-9]{32}$/'],
            'name' => 'required|string|max:60',
            'items' => 'required|array|min:1|max:'.SavedCarts::MAX_LINES,
        ], [], ['name' => __('Your name')]);
        if (! $group->isOpen()) {
            return response()->json(['message' => __('This group order is closed.')], 422);
        }
        $lines = SavedCarts::clean(array_values($data['items']));
        $member = $group->members()->where('member_key', $data['key'])->first();
        if ($lines === [] || ($member === null && $group->members()->count() >= GroupOrder::MAX_MEMBERS)) {
            return response()->json(['message' => __('Your order could not be added to the group.')], 422);
        }
        if ($member?->taken_at !== null) {
            return response()->json(['message' => __(':name already took your order. Ask them to change it.', ['name' => $group->host_name ?: __('The host')])], 422);
        }
        $member ??= new GroupOrderMember(['group_order_id' => $group->id, 'member_key' => $data['key']]);
        $member->fill(['name' => trim($data['name']), 'lines' => $lines])->save();

        return response()->json(['ok' => true], 200, AccountController::HEADERS);
    }

    /** The host took these friends' lines into their cart. */
    public function taken(Request $request, string $token): JsonResponse
    {
        $group = $this->hosted($request, $token);
        $ids = array_map('intval', (array) $request->input('ids', []));
        $group->members()->whereIn('id', $ids)->whereNull('taken_at')->update(['taken_at' => now()]);

        return response()->json(['ok' => true], 200, AccountController::HEADERS);
    }

    /** The host sent the order (or gave the group up): no more lines. */
    public function close(Request $request, string $token): JsonResponse
    {
        $group = $this->hosted($request, $token);
        if ($group->closed_at === null) {
            $group->update(['closed_at' => now()]);
        }

        return response()->json(['ok' => true], 200, AccountController::HEADERS);
    }

    /** This restaurant's group behind the link. */
    private function group(string $token): GroupOrder
    {
        abort_unless(GroupOrder::enabled(), 404);

        return GroupOrder::query()->where('token', $token)->firstOrFail();
    }

    private function hosted(Request $request, string $token): GroupOrder
    {
        $group = $this->group($token);
        abort_unless(hash_equals($group->host_key, (string) $request->input('key', '')), 403);

        return $group;
    }
}
