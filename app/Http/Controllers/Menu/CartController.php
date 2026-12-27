<?php

namespace App\Http\Controllers\Menu;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Services\Customers\GuestAccount;
use App\Services\Marketing\SavedCarts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The cart left on the menu (App\Services\Marketing\SavedCarts): the page of a guest this phone remembers sends its
 * cart when it changes, and the reminder's link asks for the lines to put back. Never page-cached.
 */
class CartController extends Controller
{
    /** Keeps the remembered guest's cart; a phone that remembers nobody is answered the same and nothing is kept. */
    public function store(Request $request): Response
    {
        $customer = GuestAccount::fromRequest($request);
        if ($customer) {
            $branchId = Branch::query()->whereKey((int) $request->input('branch_id', 0))->value('id');
            SavedCarts::keep($customer, array_values((array) $request->input('items', [])), $branchId ? (int) $branchId : null);
        }

        return response()->noContent();
    }

    /** The lines of a reminder link (the link is the key; this restaurant's carts only). */
    public function show(string $token): JsonResponse
    {
        return response()->json(['lines' => SavedCarts::linesOf($token) ?? []], 200, AccountController::HEADERS);
    }
}
