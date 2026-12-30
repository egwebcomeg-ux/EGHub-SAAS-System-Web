/*
 * «العب واكسب» in 3D (three.js): one file fetched after the page, with a scene for each of the three games. The
 * rules and the scoring are those of the flat games in play.js, which stay as the fallback when this file does not
 * arrive or the phone has no WebGL.
 */
import { counter } from './counter.js';
import { space } from './space.js';
import { createStage } from './stage.js';
import { street } from './street.js';

const SCENES = { invade: space, run: street, tap: counter };
const built = {};
let stage = null;

/** One round of a game: the same shape as the games in play.js ({ pointer, key, update, draw }). */
export function round(game, api, options) {
    stage ??= createStage(options);
    built[game] ??= SCENES[game](stage, options);

    return built[game](api);
}
