/*
 * «غزو الفراخ» — the rules of the chicken shooter of «العب واكسب», with nothing drawn here: the 3D scene
 * (play3d/space.js) and the flat fallback in play.js both draw what this keeps.
 *
 * The field is 10 units tall and as wide as the screen lets it be (8 at most), y going up. The restaurant's ship is
 * at the bottom: it follows the finger and fires by itself. Chickens fly in waves and sway in formation; each one
 * shot is 1 point (a tough one takes two shots and is 2), and may drop food (1), a star (5) or, in a board round,
 * a heart. Their eggs cost a heart.
 */
const clamp = (value, min, max) => Math.max(min, Math.min(max, value));
const lerp = (a, b, t) => a + (b - a) * t;
const pick = (list) => list[Math.floor(Math.random() * list.length)];

export const FIELD = 10;
const SPACING = 1.02;

/**
 * @param seen half of the field's width the screen shows, in units
 * @param at   where a point of the field is on the screen: (x, y) => [px, py]
 */
export function invaders({ state, add, hurt, heal, tone, food, gold, heart, seen, at }) {
    const ship = { x: 0, y: 1.3, target: 0, lean: 0, safe: 0 };
    const shots = [];
    const chickens = [];
    const eggs = [];
    const drops = [];
    const bursts = [];
    let serial = 0;
    let wave = 0;
    let cols = 4;
    let sway = 0;
    let fireIn = 0.5;
    let eggIn = 1.6;
    let waveIn = 0.1;
    let heartIn = 18;
    const half = () => Math.min(4, seen());

    const launch = () => {
        wave += 1;
        cols = clamp(Math.floor((half() * 2 - 0.6) / SPACING), 3, 7);
        const rows = Math.min(4, 2 + Math.ceil(wave / 2));
        const middle = (cols - 1) / 2;
        for (let r = 0; r < rows; r++) {
            for (let c = 0; c < cols; c++) {
                // a full block, then a chequered one, then an arrow head, and round again
                const keep = wave % 3 === 1 || (wave % 3 === 2 ? (r + c) % 2 === 0 : Math.abs(c - middle) <= rows - 1 - r + (cols % 2 ? 0 : 0.5));
                if (keep) {
                    const tough = wave >= 3 && r < Math.floor(wave / 3);
                    chickens.push({
                        id: ++serial, hx: (c - middle) * SPACING, hy: -r * 0.95, hp: tough ? 2 : 1, tough, x: 0, y: FIELD + 2,
                        enter: 0.8 + r * 0.12 + c * 0.05, side: c < middle ? -1 : 1, flap: Math.random() * 6, hit: 0,
                    });
                }
            }
        }
    };
    const kill = (chicken) => {
        chickens.splice(chickens.indexOf(chicken), 1);
        bursts.push({ id: ++serial, x: chicken.x, y: chicken.y, life: 0.45 });
        state.combo += 1;
        add(chicken.tough ? 2 : 1, ...at(chicken.x, chicken.y), 'good');
        const roll = Math.random();
        if (state.mode === 'score' && state.hearts < 3 && heartIn <= 0) {
            heartIn = 18;
            drops.push({ id: ++serial, kind: 'heart', char: heart, x: chicken.x, y: chicken.y, turn: 0 });
        } else if (roll < 0.07) {
            drops.push({ id: ++serial, kind: 'gold', char: gold, points: 5, x: chicken.x, y: chicken.y, turn: 0 });
        } else if (roll < 0.5) {
            drops.push({ id: ++serial, kind: 'good', char: pick(food), points: 1, x: chicken.x, y: chicken.y, turn: 0 });
        }
    };

    return {
        ship, shots, chickens, eggs, drops, bursts, half,
        /** The finger: −1 at the left edge of the screen, 1 at the right. */
        steer(side) {
            ship.target = side * seen();
        },
        nudge(by) {
            ship.target += by * half() * 0.3;
        },
        update(dt) {
            sway += dt;
            heartIn -= dt;
            const reach = half() - 0.45;
            ship.target = clamp(ship.target, -reach, reach);
            const before = ship.x;
            ship.x += (ship.target - ship.x) * Math.min(1, dt * 18);
            ship.lean = lerp(ship.lean, clamp((ship.x - before) / Math.max(dt, 0.001) / 10, -1, 1), Math.min(1, dt * 10));
            ship.safe = Math.max(0, ship.safe - dt);

            // the formation sways from side to side and bobs; a new chicken flies in from above and from its side
            const room = Math.max(0, half() - (cols * SPACING) / 2 - 0.1);
            const cx = Math.sin(sway * 0.9) * room;
            const cy = 8.5 + Math.sin(sway * 1.3) * 0.22;
            chickens.forEach((chicken) => {
                chicken.enter = Math.max(0, chicken.enter - dt);
                chicken.hit = Math.max(0, chicken.hit - dt);
                chicken.flap += dt * 11;
                chicken.x = cx + chicken.hx + chicken.side * chicken.enter * chicken.enter * 3;
                chicken.y = cy + chicken.hy + chicken.enter * chicken.enter * 7;
            });
            if (!chickens.length) {
                waveIn -= dt;
                if (waveIn <= 0) {
                    waveIn = 0.35;
                    launch();
                }
            }

            fireIn -= dt;
            if (fireIn <= 0) {
                fireIn = lerp(0.27, 0.2, state.level);
                shots.push({ id: ++serial, x: ship.x, y: ship.y + 0.6 });
                tone(1250, 0.03, 'square', 0.012);
            }
            for (let i = shots.length - 1; i >= 0; i--) {
                const shot = shots[i];
                shot.y += 15 * dt;
                const struck = chickens.find((chicken) => chicken.enter < 0.25 && Math.hypot(chicken.x - shot.x, chicken.y - shot.y) < 0.5);
                if (struck) {
                    shots.splice(i, 1);
                    struck.hp -= 1;
                    struck.hit = 0.12;
                    if (struck.hp <= 0) {
                        kill(struck);
                    }
                } else if (shot.y > FIELD + 0.4) {
                    shots.splice(i, 1);
                }
            }

            eggIn -= dt;
            const ready = chickens.filter((chicken) => chicken.enter === 0);
            if (eggIn <= 0 && ready.length) {
                eggIn = lerp(1.15, 0.5, state.level) / (1 + state.extra * 0.4);
                // one egg in three comes from the chicken right above the ship
                const from = Math.random() < 0.35 ? ready.reduce((a, b) => (Math.abs(b.x - ship.x) < Math.abs(a.x - ship.x) ? b : a)) : pick(ready);
                eggs.push({ id: ++serial, x: from.x, y: from.y - 0.4, speed: lerp(3.2, 5.6, state.level) + state.extra, turn: Math.random() * 6 });
            }
            for (let i = eggs.length - 1; i >= 0; i--) {
                const egg = eggs[i];
                egg.y -= egg.speed * dt;
                egg.turn += dt * 5;
                if (ship.safe <= 0 && Math.hypot(egg.x - ship.x, egg.y - ship.y) < 0.52) {
                    eggs.splice(i, 1);
                    ship.safe = 1.2;
                    state.combo = 0;
                    hurt(...at(ship.x, ship.y + 0.9));
                } else if (egg.y < -0.4) {
                    eggs.splice(i, 1);
                }
            }

            for (let i = drops.length - 1; i >= 0; i--) {
                const drop = drops[i];
                drop.y -= 3.4 * dt;
                drop.turn += dt * 3;
                if (Math.hypot(drop.x - ship.x, drop.y - ship.y) < 0.75) {
                    drops.splice(i, 1);
                    drop.kind === 'heart' ? heal(...at(ship.x, ship.y + 0.9)) : add(drop.points, ...at(ship.x, ship.y + 0.9), drop.kind);
                } else if (drop.y < -0.6) {
                    drops.splice(i, 1);
                }
            }
            for (let i = bursts.length - 1; i >= 0; i--) {
                bursts[i].life -= dt;
                if (bursts[i].life <= 0) {
                    bursts.splice(i, 1);
                }
            }
        },
    };
}
