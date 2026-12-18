<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * A form of the restaurant dashboard or the admin is carried out once. The page gives every form it sends a one-time
 * key (`_once`, partials/submit-once.blade.php); the same key coming again (a double tap, the back button and the
 * same press, a page sent again after the network dropped) is refused and nothing is saved a second time. The key is
 * free again when nothing was saved: the request failed, was sent back with errors, or answered with a file.
 * Requests without a key (scripts, the apps, tests) pass as before.
 */
class SubmitOnce
{
    public const FIELD = '_once';

    public function handle(Request $request, Closure $next): Response
    {
        // a form field, or a field of the JSON a screen sends itself (the POS: a top-up, a refund, a cash movement)
        $source = $request->isJson() ? $request->json() : $request->request;
        $once = $request->isMethodSafe() ? null : $source->get(self::FIELD);
        // never reaches a controller: some of them save every field they were sent
        $source->remove(self::FIELD);
        if (! is_string($once) || $once === '' || strlen($once) > 64) {
            return $next($request);
        }

        $key = 'submit-once:'.sha1($request->getHost().'|'.($request->user()?->getAuthIdentifier() ?? $request->ip()).'|'.$once);
        if (! Cache::add($key, 1, now()->addDay())) {
            $message = __('This was already sent, nothing was saved a second time. Open the page again to send a new one.');
            if ($request->expectsJson()) {
                abort(409, $message);
            }

            return back()->withErrors(['once' => $message]);
        }

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            Cache::forget($key);

            throw $e;
        }
        if ($this->nothingSaved($request, $response)) {
            Cache::forget($key);
        }

        return $response;
    }

    /** A server error, a form sent back with its errors, or a file download: the same form may be sent again. */
    private function nothingSaved(Request $request, Response $response): bool
    {
        if ($response->getStatusCode() >= 400 || $response instanceof BinaryFileResponse || $response instanceof StreamedResponse
            || str_contains((string) $response->headers->get('Content-Disposition'), 'attachment')) {
            return true;
        }

        return $request->hasSession() && in_array('errors', (array) $request->session()->get('_flash.new', []), true);
    }
}
