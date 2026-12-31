/*
 * «العب واكسب» in 3D (three.js): one file fetched after the page, with a scene for each game but the burger shop. The
 * rules and the scoring are those of the flat games in play.js, which stay as the fallback when this file does not
 * arrive or the phone has no WebGL.
 */
import { caravan } from './caravan.js';
import { front } from './front.js';
import { space } from './space.js';
import { createStage } from './stage.js';
import { street } from './street.js';

const SCENES = { invade: space, run: street, catch: front, caravan };
const built = {};
let stage = null;

/** One round of a game: the same shape as the games in play.js ({ pointer, key, update, draw }). */
export function round(game, api, options) {
    if (!SCENES[game]) {
        // a game that is drawn flat only (the burger shop, with photographs)
        return null;
    }
    stage ??= createStage(options);
    built[game] ??= SCENES[game](stage, options);

    return built[game](api);
}
