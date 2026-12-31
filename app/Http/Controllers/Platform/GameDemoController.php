<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Services\Marketing\Games;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * «جرّب لعبة مطعمك» (/try-game): a restaurant owner types the name of the place, picks its colour, its kind and one of
 * the three games of «العب واكسب», and plays that game at once with the name on it, without an account. It is the
 * guest's own game page in its try mode (resources/js/play.js): nothing is sent, nothing is kept and no prize comes
 * out; the name and the colour live in the link only, so a link to a place's game can be sent to its owner. The end of
 * a round invites them to sign up.
 */
class GameDemoController extends Controller
{
    /** The colours offered: EgHub's orange first, then what restaurants mostly pick. */
    public const COLOURS = ['#E8642C', '#C62828', '#2E7D32', '#1565C0', '#6A1B9A', '#F9A825', '#00897B', '#4E342E'];

    public const KINDS = ['restaurant', 'cafe'];

    public const NAME_LENGTH = 30;

    public function __invoke(Request $request): View
    {
        $name = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $request->query('name', '')) ?? ''), 0, self::NAME_LENGTH);
        $colour = strtoupper((string) $request->query('colour', ''));
        $colour = is_hex_color($colour) ? $colour : self::COLOURS[0];
        $kind = in_array($request->query('kind'), self::KINDS, true) ? (string) $request->query('kind') : self::KINDS[0];
        $game = Games::offers((string) $request->query('game')) ? (string) $request->query('game') : 'run';
        [$r, $g, $b] = sscanf($colour, '#%02X%02X%02X');

        return view('landing.game-demo', [
            'name' => $name,
            'colour' => $colour,
            // dark words on a light colour, white on a dark one
            'onColour' => ($r * 299 + $g * 587 + $b * 114) / 1000 > 160 ? '#1B1B1B' : '#FFFFFF',
            'kind' => $kind,
            'game' => $game,
            'games' => Games::names(),
            'ready' => $name !== '',
            'config' => [
                'game' => $game,
                'try' => true,
                'seconds' => Games::RULES[$game]['seconds'],
                'stars' => Games::RULES[$game]['stars'],
                'cafe' => $kind === 'cafe',
                'food' => [],
                'logo' => null,
                'brand' => $name,
            ],
        ]);
    }
}
