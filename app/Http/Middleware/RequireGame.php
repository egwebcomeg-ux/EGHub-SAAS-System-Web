<?php

namespace App\Http\Middleware;

use App\Services\Entitlements;
use App\Services\Marketing\Games;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The page of «العب واكسب»: a plan that has the games, or a restaurant a game was made for (Games::gifted). */
class RequireGame
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Games::allowed()) {
            return $next($request);
        }

        $rights = Entitlements::current();
        $feature = $rights->allows('customers') ? 'loyalty_stamps' : 'customers';
        $message = $rights->upgradeMessage($feature);

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        return response()->view('dashboard.locked', ['feature' => $feature, 'message' => $message, 'salesPlan' => Entitlements::salesOnlyPlanFor($feature)], 403);
    }
}
