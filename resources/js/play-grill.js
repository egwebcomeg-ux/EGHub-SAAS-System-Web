/*
 * «برجر شوب»: its rules (grillShop) and its picture (grillFlat), drawn with photographs on the game's own canvas.
 * It has no 3D scene.
 *
 * One order at a time: a ticket lists what goes on the burger after the bottom bun, in order (the patty first, then
 * toppings in an order of the ticket's own). The patty is grilled: put on one of two places of the grill, it goes
 * from raw to just right to overdone to burnt, and is taken off with a tap; a topping is a tap on its tray. The burger
 * is served by itself when its last layer is on.
 *
 * Points: a layer 1, a patty taken just right 3, an order served 2 to 6 by how much of the customer's patience is left;
 * from three orders in a row without a mistake everything counts double. A heart is lost for a raw patty, a burnt
 * one and a customer who waited too long; a wrong topping costs two seconds of the customer's patience. As the round
 * goes on the tickets get longer, the grill hotter and the customers less patient.
 *
 * The round is played in levels: orders served move the cook up (LEVELS), each level with longer tickets, a hotter
 * grill and less patient customers, and a bonus on reaching it. From level 3 a ticket may ask for two burgers: they
 * are built one after the other on the same bun (the first waits beside it), both places of the grill earn their
 * keep, and the order is served, for twice the points, when the second is done.
 *
 * There is always a task on the wall (MISSIONS): so many patties just right in a row, orders without a mistake,
 * orders served while the customer is still happy, cheeseburgers, a double order. Done, it pays a bonus and the next
 * one goes up.
 */

export const TOPPINGS = ['cheese', 'lettuce', 'tomato', 'onion', 'sauce'];
/** The tap targets, in the order the trays stand: the raw patties first. */
export const TRAYS = ['patty', ...TOPPINGS];
export const PLACES = 2;
/** Of a patty's time on the grill: from here it is just right, from here overdone, and here it burns. */
export const RIGHT = 0.45;
export const OVER = 0.78;
export const BURNT = 1.15;
/** Orders served to be on level 2, 3, 4 …; past the list a level takes eight more. */
export const LEVELS = [2, 5, 9, 14, 20, 27];
/** The level from which a ticket may ask for two burgers. */
export const DOUBLES_FROM = 3;
/** The tasks: what counts, how many, what it pays, and the level it shows from. A streak starts again on a mistake. */
export const MISSIONS = [
    { kind: 'perfect', need: 3, pays: 8, from: 1, streak: true },
    { kind: 'clean', need: 3, pays: 8, from: 1, streak: true },
    { kind: 'happy', need: 3, pays: 6, from: 1, streak: false },
    { kind: 'cheese', need: 2, pays: 6, from: 2, streak: false },
    { kind: 'double', need: 1, pays: 10, from: DOUBLES_FROM, streak: false },
];

const lerp = (a, b, t) => a + (b - a) * t;

/**
 * @param state the round's state of play.js (level, extra, mode, hearts, combo)
 * @param where (spot) => [x, y] on the screen, for the floating texts: 'burger', 'ticket', or a place of the grill (0, 1)
 * @param texts { raw, burnt, late, wrong, right, over }
 */
export function grillShop({ state, add, hurt, heal, float, tone, texts }, where) {
    const shop = {
        /**
         * The ticket: `layers` and `done` are those of the burger being built, `burgers` all of the ticket's and
         * `index` which one it is on.
         *
         * @type {{layers: string[], done: number, burgers: string[][], index: number, patience: number, total: number, cheese: boolean, number: number}|null}
         */
        order: null,
        /** What is on each place of the grill: null, or how far the patty is (0 → BURNT). */
        places: Array(PLACES).fill(null),
        /** Counts down while a served burger leaves and the next ticket is on its way. */
        leaving: 0,
        served: 0,
        streak: 0,
        /** Counts down after a wrong tap: the scene shakes the burger. */
        wrong: 0,
        /** Counts down after a patty came off just right: the scene flashes. */
        flash: 0,
        level: 1,
        /** Counts down after a level was reached: the scene shows its banner. */
        levelUp: 0,
        /** @type {{kind: string, need: number, have: number, pays: number, streak: boolean}} */
        mission: null,
        /** Counts down after a task was done: the scene shows it ticked. */
        missionDone: 0,
        multiplier: () => (shop.streak >= 3 ? 2 : 1),
        /** 'raw' | 'right' | 'over' for a patty this far along. */
        doneness: (t) => (t < RIGHT ? 'raw' : t < OVER ? 'right' : 'over'),
        next: () => (shop.order && shop.leaving <= 0 ? shop.order.layers[shop.order.done] : null),
    };
    // 0 on level 1 → 1 on level 7: how hard the kitchen is now
    const hard = () => Math.min(1, (shop.level - 1) / 6);
    const cookSeconds = () => lerp(4.4, 2.9, hard()) / (1 + state.extra * 0.2);
    const task = () => {
        const open = MISSIONS.filter((m) => m.from <= shop.level && m.kind !== shop.mission?.kind);
        shop.mission = { ...open[Math.floor(Math.random() * open.length)], have: 0 };
    };
    /** Something a task counts happened. */
    const count = (kind) => {
        if (shop.mission.kind !== kind) {
            return;
        }
        shop.mission.have += 1;
        if (shop.mission.have >= shop.mission.need) {
            add(shop.mission.pays, ...where('mission'), 'gold');
            shop.missionDone = 1.2;
            task();
        }
    };
    /** A mistake: a task that counts in a row starts again. */
    const slip = () => {
        shop.streak = 0;
        if (shop.order) {
            shop.order.clean = false;
        }
        if (shop.mission.streak) {
            shop.mission.have = 0;
        }
    };
    const mistake = (spot, text) => {
        slip();
        shop.wrong = 0.35;
        hurt(...where(spot), text);
    };
    const burger = () => {
        const count = Math.min(TOPPINGS.length, 1 + Math.floor(hard() * 3.2 + Math.random() * 1.2 + state.extra));

        return ['patty', ...[...TOPPINGS].sort(() => Math.random() - 0.5).slice(0, count)];
    };
    const ticket = () => {
        const double = shop.level >= DOUBLES_FROM && Math.random() < 0.3 + hard() * 0.4;
        const burgers = double ? [burger(), burger()] : [burger()];
        const each = (layers) => (lerp(15, 9, hard()) + layers.length * 0.7) / (1 + state.extra * 0.25);
        // the second burger's patty can cook while the first is built: a double gets a little less than twice the time
        const total = burgers.reduce((sum, layers) => sum + each(layers), 0) * (double ? 0.85 : 1);
        shop.order = { layers: burgers[0], done: 0, burgers, index: 0, patience: total, total, cheese: burgers[0].includes('cheese'), number: shop.served + 1, clean: true };
        if (double) {
            float(texts.double, ...where('ticket'), '#FFD54A');
        }
    };
    const layerOn = (points, kind) => {
        shop.order.done += 1;
        state.combo += 1;
        add(points * shop.multiplier(), ...where('burger'), kind);
        if (shop.order.done < shop.order.layers.length) {
            return;
        }
        if (shop.order.cheese) {
            count('cheese');
        }
        if (shop.order.index < shop.order.burgers.length - 1) {
            // the first of two is done: it waits beside the bun, the second starts
            shop.order.index += 1;
            shop.order.layers = shop.order.burgers[shop.order.index];
            shop.order.cheese = shop.order.layers.includes('cheese');
            shop.order.done = 0;
            tone(660, 0.1, 'triangle', 0.06);

            return;
        }
        // the last layer: the top bun goes on and the order is served
        const left = shop.order.patience / shop.order.total;
        shop.streak += 1;
        shop.served += 1;
        add((2 + Math.round(left * 4)) * shop.order.burgers.length * shop.multiplier(), ...where('ticket'), 'gold');
        tone(880, 0.12, 'triangle', 0.07);
        if (shop.order.clean) {
            count('clean');
        }
        if (left > 0.5) {
            count('happy');
        }
        if (shop.order.burgers.length > 1) {
            count('double');
        }
        if (state.mode === 'score' && state.hearts < 3 && shop.served % 4 === 0) {
            heal(...where('ticket'));
        }
        if (shop.served >= (LEVELS[shop.level - 1] ?? LEVELS[LEVELS.length - 1] + (shop.level - LEVELS.length) * 8)) {
            // the next level: a bonus, and the kitchen gets harder
            shop.level += 1;
            shop.levelUp = 1.6;
            add(3 * shop.level, ...where('ticket'), 'gold');
            tone(1040, 0.3, 'triangle', 0.08);
        }
        shop.leaving = 0.7;
    };

    /** A tap on a tray. */
    shop.pick = (kind) => {
        if (!shop.order || shop.leaving > 0) {
            return;
        }
        if (kind === 'patty') {
            const free = shop.places.indexOf(null);
            if (free !== -1) {
                shop.places[free] = 0;
                tone(180, 0.25, 'sawtooth', 0.04);
            }

            return;
        }
        if (shop.next() === kind) {
            layerOn(1, 'good');
        } else {
            // a wrong topping costs the customer's patience, not a heart
            slip();
            state.combo = 0;
            shop.wrong = 0.35;
            shop.order.patience -= 2;
            float(texts.wrong, ...where('burger'), '#FF6B6B');
            tone(140, 0.18, 'square', 0.05);
        }
    };
    /** A tap on a patty on the grill. */
    shop.take = (place) => {
        const t = shop.places[place];
        if (t === null || !shop.order || shop.leaving > 0) {
            return;
        }
        if (shop.next() !== 'patty') {
            // nowhere to put it yet: it stays on the grill
            shop.wrong = 0.2;

            return;
        }
        shop.places[place] = null;
        const how = shop.doneness(t);
        if (how === 'raw') {
            mistake(place, texts.raw);

            return;
        }
        if (how === 'right') {
            shop.flash = 0.4;
            count('perfect');
        } else if (shop.mission.kind === 'perfect') {
            shop.mission.have = 0;
        }
        layerOn(how === 'right' ? 3 : 1, how === 'right' ? 'gold' : 'good');
    };
    shop.update = (dt) => {
        shop.wrong = Math.max(0, shop.wrong - dt);
        shop.flash = Math.max(0, shop.flash - dt);
        shop.levelUp = Math.max(0, shop.levelUp - dt);
        shop.missionDone = Math.max(0, shop.missionDone - dt);
        shop.places.forEach((t, place) => {
            if (t === null) {
                return;
            }
            shop.places[place] = t + dt / cookSeconds();
            if (shop.places[place] >= BURNT) {
                shop.places[place] = null;
                mistake(place, texts.burnt);
            }
        });
        if (shop.leaving > 0) {
            shop.leaving -= dt;
            if (shop.leaving <= 0) {
                ticket();
            }

            return;
        }
        if (!shop.order) {
            ticket();

            return;
        }
        shop.order.patience -= dt;
        if (shop.order.patience <= 0) {
            mistake('ticket', texts.late);
            ticket();
        }
    };

    task();

    return shop;
}

const RED = '#d4102c';
/** The photographs (public/img/games/grill): the kitchen with an empty grill, and a cut-out for each thing that moves. */
const ART = '/img/games/grill/';
const PICTURES = ['plate', 'patty-raw', 'patty-right', 'patty-burnt', 'bun', 'cheese', 'lettuce', 'tomato', 'onion', 'sauce'];
/** The size of the kitchen's picture: everything below is measured on it. */
const PLATE = [1288, 2386];
/** The part of the picture's height a screen must show: the trays' names are the lowest thing needed. */
const NEEDED = 0.86;
const PLACE_AT = [[232, 932], [470, 932]];
const BUN_AT = [936, 940];
/** The task's line, on the tiles between the sign and the counter. */
const MISSION_Y = 664;
/** The trays, in the order of TRAYS: [left, top, right, bottom] of the tap, and the middle of the name under it. */
const TRAY_AT = [
    [[60, 1200, 440, 1496], [240, 1530]], [[464, 1200, 820, 1496], [644, 1530]], [[850, 1200, 1224, 1496], [1050, 1530]],
    [[0, 1580, 414, 1940], [196, 1986]], [[444, 1580, 840, 1940], [644, 1986]], [[874, 1580, 1288, 1940], [1104, 1986]],
];
/** How big a layer lies on the bun (of its own picture), and how much it lifts the next one. */
const ON_BUN = { patty: [0.98, 12], cheese: [0.98, 5], lettuce: [0.8, 8], tomato: [0.68, 7], onion: [0.8, 5], sauce: [0.76, 4] };

/**
 * The game drawn with photographs, the look the restaurant asked for: the kitchen is one picture, and the patty on
 * the grill, the layers on the bun, the ticket, the sign and the trays' names are drawn over it.
 *
 * @param api the round's api of play.js (ctx, view, state, logo, add, hurt, heal, float)
 */
export function grillFlat(api, { tone, texts, font, brand }) {
    const { ctx, view, state, logo } = api;
    const art = Object.fromEntries(PICTURES.map((name) => [name, Object.assign(new Image(), { src: `${ART}${name}.webp` })]));
    const ready = (name) => art[name].complete && art[name].naturalWidth > 0;
    // the picture fills the width of a phone; a wider screen shows it whole in height, in the middle
    const fit = () => {
        const scale = Math.min(view.w / PLATE[0], view.h / (PLATE[1] * NEEDED));

        return { scale, left: (view.w - PLATE[0] * scale) / 2 };
    };
    let at = fit();
    const X = (x) => at.left + x * at.scale;
    const Y = (y) => y * at.scale;
    const where = (spot) => (spot === 'burger' ? [X(BUN_AT[0]), Y(BUN_AT[1] - 190)] : spot === 'ticket' ? [X(PLATE[0] / 2), Y(370)] : spot === 'mission' ? [X(PLATE[0] / 2), Y(MISSION_Y - 70)] : [X(PLACE_AT[spot][0]), Y(PLACE_AT[spot][1] - 170)]);
    const shop = grillShop({ ...api, tone, texts }, where);
    const box = (x, y, w, h, r) => {
        ctx.beginPath();
        ctx.roundRect ? ctx.roundRect(x, y, w, h, r) : ctx.rect(x, y, w, h);
        ctx.fill();
    };
    /** A cut-out with its middle at a point of the kitchen's picture. */
    const put = (name, x, y, size = 1, alpha = 1) => {
        if (!ready(name)) {
            return;
        }
        const w = art[name].naturalWidth * size * at.scale;
        const h = art[name].naturalHeight * size * at.scale;
        ctx.globalAlpha = alpha;
        ctx.drawImage(art[name], X(x) - w / 2, Y(y) - h / 2, w, h);
        ctx.globalAlpha = 1;
    };
    let shown = 0;
    let drop = 0;
    let ticketNumber = '';

    return {
        multiplier: shop.multiplier,
        pointer(type, px, py) {
            if (type !== 'down') {
                return;
            }
            const x = (px - at.left) / at.scale;
            const y = py / at.scale;
            const place = PLACE_AT.findIndex(([cx, cy], i) => shop.places[i] !== null && Math.hypot(x - cx, y - cy) < 135);
            if (place !== -1) {
                shop.take(place);

                return;
            }
            const tray = TRAY_AT.findIndex(([[l, t, r, b]]) => x >= l && x <= r && y >= t && y <= b + 110);
            if (tray !== -1) {
                shop.pick(TRAYS[tray]);
            }
        },
        key() {},
        update(dt) {
            shop.update(dt);
            drop = Math.max(0, drop - dt * 6);
        },
        draw() {
            at = fit();
            const s = at.scale;
            const order = shop.order;
            ctx.save();
            ctx.fillStyle = '#0c0c0e';
            ctx.fillRect(0, 0, view.w, view.h);
            if (ready('plate')) {
                ctx.drawImage(art.plate, at.left, 0, PLATE[0] * s, PLATE[1] * s);
            }
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            // the sign: the restaurant's own name on the red band, its logo in a white disc
            ctx.fillStyle = RED;
            ctx.fillRect(X(0), Y(272), PLATE[0] * s, 292 * s);
            ctx.fillStyle = 'rgba(0, 0, 0, .28)';
            ctx.fillRect(X(0), Y(558), PLATE[0] * s, 6 * s);
            const hasLogo = logo?.complete && logo.naturalWidth > 0;
            if (hasLogo) {
                ctx.fillStyle = '#fff';
                ctx.beginPath();
                ctx.arc(X(150), Y(450), 92 * s, 0, Math.PI * 2);
                ctx.fill();
                ctx.save();
                ctx.beginPath();
                ctx.arc(X(150), Y(450), 82 * s, 0, Math.PI * 2);
                ctx.clip();
                const side = Math.min((156 * s) / logo.naturalWidth, (156 * s) / logo.naturalHeight);
                ctx.drawImage(logo, X(150) - (logo.naturalWidth * side) / 2, Y(450) - (logo.naturalHeight * side) / 2, logo.naturalWidth * side, logo.naturalHeight * side);
                ctx.restore();
            }
            ctx.fillStyle = '#fff';
            ctx.direction = 'rtl';
            let size = 118 * s;
            const room = (hasLogo ? 930 : 1160) * s;
            do {
                ctx.font = `900 ${size}px ${font}`;
                size -= 4 * s;
            } while (ctx.measureText(brand).width > room && size > 30 * s);
            ctx.fillText(brand, X(hasLogo ? 760 : 644), Y(456));

            // the task, on the tiles under the sign: what counts, how far it is, what it pays
            const mission = shop.mission;
            const done = shop.missionDone > 0;
            ctx.font = `800 ${40 * s}px ${font}`;
            const line = done ? texts.missionDone : `${texts.mission}: ${texts.missions[mission.kind].replace(':n', mission.need)}`;
            const tally = done ? '' : `\u2066${mission.have} / ${mission.need}\u2069`;
            const wide = ctx.measureText(line).width + (tally ? 190 * s : 60 * s) + 150 * s;
            ctx.fillStyle = done ? '#1f9d55' : 'rgba(12, 12, 14, .82)';
            box(X(644) - wide / 2, Y(MISSION_Y - 44), wide, 88 * s, 44 * s);
            ctx.fillStyle = '#fff';
            ctx.textAlign = 'right';
            ctx.fillText(line, X(644) + wide / 2 - 44 * s, Y(MISSION_Y + 3));
            ctx.textAlign = 'left';
            if (tally) {
                ctx.fillStyle = '#FFD54A';
                ctx.fillText(tally, X(644) - wide / 2 + 150 * s, Y(MISSION_Y + 3));
            }
            ctx.fillStyle = done ? '#fff' : '#FFD54A';
            ctx.font = `900 ${36 * s}px ${font}`;
            ctx.fillText(done ? '✓' : `⁦+${mission.pays}⁩`, X(644) - wide / 2 + 40 * s, Y(MISSION_Y + 3));
            ctx.textAlign = 'center';

            // the grill: the coals breathe, and each patty goes from raw to just right to burnt
            const cooking = shop.places.filter((t) => t !== null).length;
            ctx.globalCompositeOperation = 'lighter';
            ctx.fillStyle = `rgba(255, 96, 32, ${(0.05 + cooking * 0.035 + Math.sin(state.time * 3.1) * 0.025).toFixed(3)})`;
            ctx.fillRect(X(86), Y(846), 520 * s, 250 * s);
            ctx.globalCompositeOperation = 'source-over';
            shop.places.forEach((t, place) => {
                if (t === null) {
                    return;
                }
                const [x, y] = PLACE_AT[place];
                ctx.shadowColor = 'rgba(0, 0, 0, .55)';
                ctx.shadowBlur = 16 * s;
                ctx.shadowOffsetY = 8 * s;
                put(t < RIGHT ? 'patty-raw' : 'patty-right', x, y, 0.98);
                ctx.shadowColor = 'transparent';
                if (t < RIGHT) {
                    put('patty-right', x, y, 0.98, Math.min(1, (t / RIGHT) ** 1.6));
                } else if (t >= OVER) {
                    put('patty-burnt', x, y, 0.98, Math.min(1, (t - OVER) / (BURNT - OVER)));
                }
                // smoke from it, thicker as it cooks
                for (let i = 0; i < 6; i++) {
                    const life = (state.time * (0.45 + i * 0.07) + i * 0.31 + place * 0.5) % 1;
                    ctx.fillStyle = `rgba(255, 255, 255, ${(Math.min(1, t * 1.6) * 0.1 * (1 - life)).toFixed(3)})`;
                    ctx.beginPath();
                    ctx.arc(X(x + Math.sin(i * 2.3 + life * 4) * 46), Y(y - 60 - life * 230), (26 + life * 58) * s, 0, Math.PI * 2);
                    ctx.fill();
                }
                // the ring: where it is just right in green, and how far it is
                const angle = (part) => -Math.PI / 2 + Math.PI * 2 * (part / BURNT);
                const r = 128 * s;
                ctx.lineCap = 'round';
                ctx.lineWidth = 12 * s;
                ctx.strokeStyle = 'rgba(255, 255, 255, .28)';
                ctx.beginPath();
                ctx.arc(X(x), Y(y), r, 0, Math.PI * 2);
                ctx.stroke();
                ctx.strokeStyle = '#3ddc84';
                ctx.beginPath();
                ctx.arc(X(x), Y(y), r, angle(RIGHT), angle(OVER));
                ctx.stroke();
                ctx.strokeStyle = t < RIGHT ? '#fff' : t < OVER ? '#3ddc84' : RED;
                ctx.lineWidth = 9 * s;
                ctx.beginPath();
                ctx.moveTo(X(x) + Math.cos(angle(t)) * (r - 20 * s), Y(y) + Math.sin(angle(t)) * (r - 20 * s));
                ctx.lineTo(X(x) + Math.cos(angle(t)) * (r + 16 * s), Y(y) + Math.sin(angle(t)) * (r + 16 * s));
                ctx.stroke();
                ctx.lineCap = 'butt';
            });

            // the burger: what is on the bun so far, each layer with its shadow; served, it lifts off
            if (order) {
                if (`${order.number}-${order.index}` !== ticketNumber) {
                    ticketNumber = `${order.number}-${order.index}`;
                    shown = 0;
                }
                // the first burger of a double order, done, beside the bun
                if (order.index > 0) {
                    let up = 0;
                    put('bun', 1118, 1046, 0.58);
                    order.burgers[0].forEach((kind) => {
                        up += ON_BUN[kind][1] * 0.58;
                        put(kind === 'patty' ? 'patty-right' : kind, 1118, 1046 - up, ON_BUN[kind][0] * 0.58);
                    });
                    put('bun', 1118, 1046 - up - 15, 0.6);
                }
                const done = order.done === order.layers.length;
                const count = order.done + (done ? 1 : 0);
                if (count > shown) {
                    shown = count;
                    drop = 1;
                }
                const leaving = shop.leaving > 0 ? 1 - shop.leaving / 0.7 : 0;
                const shake = shop.wrong > 0 ? Math.sin(state.time * 70) * 9 : 0;
                let lift = 0;
                ctx.globalAlpha = 1 - leaving;
                [...order.layers.slice(0, order.done), ...(done ? ['top'] : [])].forEach((kind, i) => {
                    const [scale, tall] = kind === 'top' ? [1.03, 0] : ON_BUN[kind];
                    lift += kind === 'top' ? 26 : tall;
                    const landing = i === count - 1 ? drop : 0;
                    ctx.shadowColor = 'rgba(0, 0, 0, .5)';
                    ctx.shadowBlur = (12 + landing * 20) * s;
                    ctx.shadowOffsetY = (6 + landing * 26) * s;
                    put(kind === 'top' ? 'bun' : kind === 'patty' ? 'patty-right' : kind, BUN_AT[0] + shake + leaving * 60, BUN_AT[1] - lift - landing * 70 - leaving * leaving * 520, scale * (1 + landing * 0.12), (1 - leaving) * (1 - landing * 0.3));
                });
                ctx.shadowColor = 'transparent';
                ctx.globalAlpha = 1;
            }

            // the names of the trays, over the picture's own; the next one wanted in red
            TRAY_AT.forEach(([, [x, y]], i) => {
                const kind = TRAYS[i];
                const wanted = shop.next() === kind && (kind !== 'patty' || shop.places.every((t) => t === null));
                ctx.font = `800 ${44 * s}px ${font}`;
                const w = Math.max(176 * s, ctx.measureText(texts[kind]).width + 70 * s);
                ctx.fillStyle = wanted ? RED : '#17181b';
                box(X(x) - w / 2, Y(y) - 40 * s, w, 80 * s, 40 * s);
                ctx.fillStyle = '#fff';
                ctx.fillText(texts[kind], X(x), Y(y) + 3 * s);
            });

            // the ticket, where the picture has its card: the order's name, its layers right to left, the patience
            ctx.fillStyle = '#fff';
            box(X(64), Y(32), 1160 * s, 296 * s, 44 * s);
            if (shop.leaving > 0) {
                // served: a tick until the next ticket comes
                ctx.strokeStyle = '#3ddc84';
                ctx.lineWidth = 22 * s;
                ctx.lineCap = 'round';
                ctx.lineJoin = 'round';
                ctx.beginPath();
                ctx.moveTo(X(584), Y(182));
                ctx.lineTo(X(626), Y(226));
                ctx.lineTo(X(712), Y(134));
                ctx.stroke();
            }
            if (order && shop.leaving <= 0) {
                ctx.fillStyle = '#141416';
                ctx.font = `900 ${50 * s}px ${font}`;
                // numbers read left to right inside the Arabic line
                const which = order.burgers.length > 1 ? `   ⁦${order.index + 1} / ${order.burgers.length}⁩` : '';
                ctx.fillText(`${order.cheese ? texts.cheeseburger : texts.burger}  #${order.number}${which}`, X(644), Y(88));
                // the level, on the card's other corner
                ctx.fillStyle = '#17181b';
                ctx.font = `800 ${34 * s}px ${font}`;
                const tag = texts.level.replace(':n', shop.level);
                const tagWide = ctx.measureText(tag).width + 50 * s;
                box(X(1196) - tagWide, Y(56), tagWide, 64 * s, 32 * s);
                ctx.fillStyle = '#fff';
                ctx.fillText(tag, X(1196) - tagWide / 2, Y(90));
                ctx.fillStyle = '#141416';
                ctx.font = `900 ${50 * s}px ${font}`;
                if (order.burgers.length > 1) {
                    // a double order: a red tag on the card's corner
                    ctx.fillStyle = RED;
                    box(X(92), Y(56), 132 * s, 64 * s, 32 * s);
                    ctx.fillStyle = '#fff';
                    ctx.font = `900 ${40 * s}px ${font}`;
                    ctx.fillText('⁦×2⁩', X(158), Y(90));
                    ctx.fillStyle = '#141416';
                }
                const step = Math.min(150, 1000 / order.layers.length);
                order.layers.forEach((kind, i) => {
                    const x = 644 + ((order.layers.length - 1) / 2 - i) * step;
                    if (i === order.done) {
                        ctx.fillStyle = RED;
                        ctx.beginPath();
                        ctx.arc(X(x), Y(190), 62 * s, 0, Math.PI * 2);
                        ctx.fill();
                    }
                    put(kind === 'patty' ? 'patty-right' : kind, x, 190, kind === 'lettuce' || kind === 'tomato' ? 0.3 : 0.36, i < order.done ? 0.25 : 1);
                });
                const left = Math.max(0, Math.min(1, order.patience / order.total));
                ctx.fillStyle = '#e6e6ea';
                box(X(108), Y(276), 1072 * s, 16 * s, 8 * s);
                ctx.fillStyle = left > 0.5 ? '#3ddc84' : left > 0.25 ? '#f5a623' : RED;
                box(X(108 + 1072 * (1 - left)), Y(276), 1072 * left * s, 16 * s, 8 * s);
                // the customer is about to leave: the edges pulse red
                if (left < 0.3) {
                    const edge = ctx.createRadialGradient(view.w / 2, view.h / 2, Math.min(view.w, view.h) * 0.42, view.w / 2, view.h / 2, Math.hypot(view.w, view.h) * 0.6);
                    edge.addColorStop(0, 'rgba(212, 16, 44, 0)');
                    edge.addColorStop(1, `rgba(212, 16, 44, ${(0.2 + Math.sin(state.time * 9) * 0.12).toFixed(3)})`);
                    ctx.fillStyle = edge;
                    ctx.fillRect(0, 0, view.w, view.h);
                }
            }
            // a level reached: its banner across the counter
            if (shop.levelUp > 0) {
                const show = Math.min(1, shop.levelUp * 3, (1.6 - shop.levelUp) * 6);
                ctx.globalAlpha = show;
                ctx.fillStyle = RED;
                ctx.fillRect(0, Y(1060), view.w, 220 * s);
                ctx.fillStyle = '#fff';
                ctx.font = `900 ${120 * s}px ${font}`;
                ctx.fillText(texts.level.replace(':n', shop.level), view.w / 2, Y(1176));
                ctx.globalAlpha = 1;
            }
            // a patty taken just right: a white flash
            if (shop.flash > 0) {
                ctx.fillStyle = `rgba(255, 244, 220, ${(shop.flash * 0.45).toFixed(3)})`;
                ctx.fillRect(0, 0, view.w, view.h);
            }
            ctx.restore();
        },
    };
}
