<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use App\Models\User;
use App\Services\Push\FcmClient;
use App\Services\Push\StaffPush;
use App\Services\Push\WebPushClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Stancl\Tenancy\Database\TenantScope;

/**
 * Push notifications on the staff's phones (EgHub restaurant and waiter apps). The app's page calls register() with
 * its FCM token on every load (window.EgHubNative.getPushToken(), resources/js/native-push.js) and unregister() on
 * sign-out. A browser does the same with its Web Push subscription (resources/js/desk-alerts.js: webKey(), registerWeb(),
 * testWeb()). The staff member picks which notifications they want on /notifications/push.
 */
class PushController extends Controller
{
    /** The apps of the EgHub Android family (window.EgHubNative.getInfo().app). */
    public const APPS = ['pos', 'restaurant', 'driver', 'kiosk', 'waiter'];

    /** Phones kept per staff member: a new one beyond this replaces the one not seen the longest. */
    public const MAX_DEVICES = 5;

    /**
     * Saves (or refreshes) this phone's token for the signed-in user. The token is unique everywhere: a phone that
     * was signed in with another account, even of another restaurant, moves to this one.
     */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => 'required|string|min:20|max:4096',
            'app' => ['required', Rule::in(self::APPS)],
            'platform' => ['nullable', Rule::in(['android'])],
            'version' => 'nullable|string|max:30',
            'device' => 'nullable|string|max:120',
        ]);
        $this->keep($request->user(), DeviceToken::hashOf($data['token']), [
            'token' => $data['token'], 'app' => $data['app'], 'platform' => $data['platform'] ?? 'android',
            'app_version' => $data['version'] ?? null, 'device' => isset($data['device']) ? mb_substr(trim($data['device']), 0, 120) : null,
        ]);

        return response()->json(['ok' => true, 'configured' => app(FcmClient::class)->configured()]);
    }

    /** The public key a browser subscribes with. */
    public function webKey(WebPushClient $web): JsonResponse
    {
        return response()->json(['key' => $web->publicKey()]);
    }

    /** Saves (or refreshes) this browser's subscription for the signed-in user. */
    public function registerWeb(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! WebPushClient::accepts((string) $value)) {
                    $fail(__('This browser cannot get notifications.'));
                }
            }],
            'p256dh' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{87}$/'],
            'auth' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{22}$/'],
            'device' => 'nullable|string|max:120',
        ]);
        $this->keep($request->user(), DeviceToken::hashOf($data['endpoint']), [
            'token' => json_encode(['endpoint' => $data['endpoint'], 'p256dh' => $data['p256dh'], 'auth' => $data['auth']], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'app' => 'browser', 'platform' => DeviceToken::WEB, 'app_version' => null, 'device' => $data['device'] ?? null,
        ]);

        return response()->json(['ok' => true]);
    }

    /** A trial notification to this browser only, so the restaurant hears it before a real order does. */
    public function testWeb(Request $request, WebPushClient $web): JsonResponse
    {
        $data = $request->validate(['endpoint' => 'required|string|max:2000']);
        $token = DeviceToken::query()->where('user_id', $request->user()->id)->where('platform', DeviceToken::WEB)
            ->where('token_hash', DeviceToken::hashOf($data['endpoint']))->firstOrFail();
        $outcome = $web->send($token->token, __('EgHub notifications work here'), __('New orders will show like this, even with EgHub closed.'),
            ['url' => route('dash.orders'), 'type' => 'test']);
        if ($outcome === FcmClient::INVALID) {
            $token->delete();
        }

        return response()->json(['ok' => $outcome === FcmClient::SENT], $outcome === FcmClient::SENT ? 200 : 502);
    }

    /**
     * One row per device everywhere: it moves to $user from any other account, and $user keeps the MAX_DEVICES seen last.
     *
     * @param  array<string,?string>  $values
     */
    private function keep(User $user, string $hash, array $values): void
    {
        $token = DeviceToken::query()->withoutGlobalScope(TenantScope::class)->where('token_hash', $hash)->first() ?? new DeviceToken;
        $token->forceFill([
            'tenant_id' => tenant()->getTenantKey(), 'user_id' => $user->id, 'token_hash' => $hash, 'last_seen_at' => now(),
        ] + $values)->save();
        DeviceToken::query()->where('user_id', $user->id)->orderByDesc('last_seen_at')->orderByDesc('id')
            ->skip(self::MAX_DEVICES)->take(100)->get()->each->delete();
    }

    /** This phone stops getting notifications for the signed-in user (signing out of the app). */
    public function unregister(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => 'required|string|max:4096']);
        DeviceToken::query()->where('user_id', $request->user()->id)->where('token_hash', DeviceToken::hashOf($data['token']))->delete();

        return response()->json(['ok' => true]);
    }

    public function settings(Request $request): View
    {
        $user = $request->user();

        return view('dashboard.push', [
            'preferences' => StaffPush::preferences($user),
            'devices' => DeviceToken::query()->where('user_id', $user->id)->orderByDesc('last_seen_at')->get(),
            'configured' => app(FcmClient::class)->configured(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        $events = array_keys(StaffPush::preferences($user)); // only what this user may receive
        $request->validate(['events' => 'nullable|array', 'events.*' => ['string', Rule::in($events)]]);
        $on = (array) $request->input('events', []);
        $user->forceFill(['push_preferences' => collect($events)->mapWithKeys(fn (string $e) => [$e => in_array($e, $on, true)])->all()])->save();

        return back()->with('ok', __('Saved.'));
    }

    public function removeDevice(Request $request, int $device): RedirectResponse
    {
        DeviceToken::query()->where('user_id', $request->user()->id)->whereKey($device)->delete();

        return back()->with('ok', __('The phone was removed.'));
    }
}
