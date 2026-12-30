/*
 * The scene of «لحّق الطلبات»: the restaurant's wooden counter seen from above, its logo inlaid in the wood. Orders
 * come out on plates with a ring around each that runs out as the order cools.
 *
 * The rules are those of the flat version in play.js: tapped early 3 points, later 2, late 1; an order left to go
 * cold costs a heart; every 5 in a row raise the multiplier (up to ×3); the chili must not be touched.
 */
import {
    CircleGeometry, Color, CylinderGeometry, DirectionalLight, DoubleSide, Group, HemisphereLight, MeshBasicMaterial, PerspectiveCamera,
    PlaneGeometry, RingGeometry, Scene, TorusGeometry, Vector3,
} from 'three';
import { models } from './models.js';
import { clamp, lambert, lerp, mesh, pick, texture } from './stage.js';

const STEPS = 48;

export function counter(stage, { food, gold, heart, bad, cold }) {
    const scene = new Scene();
    scene.background = new Color(0x8a5a34);
    const camera = new PerspectiveCamera(50, 0, 0.1, 80);
    camera.position.set(0, 11, 4.6);
    camera.lookAt(0, 0, 0.35);
    scene.add(new HemisphereLight(0xffffff, 0x8a6a4a, 1.8));
    const lamp = new DirectionalLight(0xfff1d6, 1.6);
    lamp.position.set(-3, 10, 4);
    scene.add(lamp);

    const wood = texture(512, 512, (c, w, h) => {
        c.fillStyle = '#b8824f';
        c.fillRect(0, 0, w, h);
        for (let plank = 0; plank < 4; plank++) {
            c.fillStyle = ['rgba(255, 220, 170, .10)', 'rgba(80, 40, 10, .08)', 'rgba(255, 220, 170, .04)', 'rgba(80, 40, 10, .13)'][plank];
            c.fillRect(0, plank * 128, w, 128);
            c.fillStyle = 'rgba(60, 30, 10, .45)';
            c.fillRect(0, plank * 128, w, 3);
            c.fillRect((plank * 173) % w, plank * 128, 3, 128);
            for (let i = 0; i < 26; i++) {
                c.strokeStyle = `rgba(70, 35, 10, ${0.05 + Math.random() * 0.1})`;
                c.lineWidth = 1 + Math.random() * 1.5;
                const y = plank * 128 + 8 + Math.random() * 112;
                c.beginPath();
                c.moveTo(0, y);
                c.bezierCurveTo(w * 0.3, y + (Math.random() - 0.5) * 14, w * 0.7, y + (Math.random() - 0.5) * 14, w, y);
                c.stroke();
            }
        }
    }, true);
    wood.repeat.set(5, 5);
    const top = mesh(new PlaneGeometry(40, 40), lambert(0xffffff, { map: wood }));
    top.rotation.x = -Math.PI / 2;
    const inlay = mesh(new PlaneGeometry(3.4, 3.4), new MeshBasicMaterial({ map: stage.logoMap, transparent: true, opacity: 0.1, depthWrite: false }), 0, 0.004, 0.3);
    inlay.rotation.x = -Math.PI / 2;
    scene.add(top, inlay);

    // one plate, one unit in radius, scaled to the screen
    const plateGeometry = new CylinderGeometry(1, 0.78, 0.1, 36);
    const rimGeometry = new TorusGeometry(0.98, 0.045, 8, 36).rotateX(Math.PI / 2);
    const wellGeometry = new CircleGeometry(0.74, 30).rotateX(-Math.PI / 2);
    const shadowGeometry = new CircleGeometry(1.12, 30).rotateX(-Math.PI / 2);
    const white = lambert(0xffffff);
    const well = lambert(0xeef0f2);
    const hot = lambert(0x8a1f1f);
    const hotWell = lambert(0x6e1515);
    const shade = new MeshBasicMaterial({ color: 0x000000, transparent: true, opacity: 0.2, depthWrite: false });
    // the ring at every fill from empty to full
    const rings = Array.from({ length: STEPS + 1 }, (_, i) => new RingGeometry(1.16, 1.34, 56, 1, Math.PI / 2, -Math.PI * 2 * Math.max(0.001, i / STEPS)).rotateX(-Math.PI / 2));
    const ringColour = (color) => new MeshBasicMaterial({ color, side: DoubleSide });
    const ringColours = { fresh: ringColour(0x34c759), warm: ringColour(0xffb020), late: ringColour(0xff4d4d), gold: ringColour(0xffd54a) };
    const props = models(scene);
    const origin = new Vector3();
    const ray = new Vector3();
    let orders = [];

    const clear = (order) => {
        order.group.remove(order.food);
        props.give(order.food);
        scene.remove(order.group);
    };
    /** The point of the counter under a point of the screen. */
    const under = (px, py, view) => {
        ray.set((px / view.w) * 2 - 1, 1 - (py / view.h) * 2, 0.5).unproject(camera).sub(camera.position).normalize();
        const t = -camera.position.y / ray.y;

        return [camera.position.x + ray.x * t, camera.position.z + ray.z * t];
    };

    return ({ view, state, add, hurt, heal }) => {
        orders.forEach(clear);
        orders = [];
        let spawnIn = 0.3;
        let heartIn = 18;
        stage.fit(view, camera);
        camera.updateMatrixWorld();
        // a plate is as big on the screen as in the flat game: its size on the counter follows from the screen
        const pixels = () => clamp(view.w * 0.115, 38, 54);
        const perUnit = () => {
            const [ax] = stage.onScreen(camera, 0, 0, 0.35);
            const [bx] = stage.onScreen(camera, 1, 0, 0.35);

            return Math.max(1, bx - ax);
        };
        const radius = () => pixels() / perUnit();
        const multiplier = () => 1 + Math.min(2, Math.floor(state.combo / 5));
        const place = () => {
            const r = pixels();
            const apart = radius() * 2.5;
            for (let attempt = 0; attempt < 14; attempt++) {
                const [x, z] = under(lerp(r + 12, view.w - r - 12, Math.random()), lerp(r * 1.5 + 16, view.h - r - 22, Math.random()), view);
                if (orders.every((o) => Math.hypot(o.x - x, o.z - z) > apart)) {
                    return [x, z];
                }
            }

            return null;
        };
        const serve = (order, x, z) => {
            const group = new Group();
            const isBad = order.kind === 'bad';
            order.ring = isBad ? null : mesh(rings[STEPS], ringColours.fresh, 0, 0.012, 0);
            order.food = props.take(order.char);
            order.food.position.set(0, 0.62, 0);
            order.food.scale.setScalar(1.25);
            group.add(mesh(shadowGeometry, shade, 0.04, 0.006, 0.07), mesh(plateGeometry, isBad ? hot : white, 0, 0.06, 0), mesh(rimGeometry, isBad ? hot : white, 0, 0.11, 0), mesh(wellGeometry, isBad ? hotWell : well, 0, 0.112, 0), order.food);
            if (order.ring) {
                group.add(order.ring);
            }
            group.position.set(x, 0, z);
            scene.add(group);
            orders.push({ ...order, group, x, z, age: 0, gone: 0, turn: Math.random() * 6 });
        };

        return {
            overlay: true,
            multiplier,
            pointer(type, px, py) {
                if (type !== 'down') {
                    return;
                }
                const r = pixels() * 1.18;
                let hit = null;
                for (let i = orders.length - 1; i >= 0 && !hit; i--) {
                    const [sx, sy] = stage.onScreen(camera, orders[i].x, 0.2, orders[i].z);
                    if (!orders[i].gone && Math.hypot(sx - px, sy - py) <= r) {
                        hit = { order: orders[i], sx, sy: sy - 22 };
                    }
                }
                if (!hit) {
                    state.combo = 0;

                    return;
                }
                const { order, sx, sy } = hit;
                order.gone = 0.18;
                if (order.kind === 'bad') {
                    hurt(sx, sy);
                } else if (order.kind === 'heart') {
                    heal(sx, sy);
                } else {
                    const passed = order.age / order.life;
                    const base = order.kind === 'gold' ? 5 : passed < 0.4 ? 3 : passed < 0.7 ? 2 : 1;
                    state.combo += 1;
                    add(base * multiplier(), sx, sy, order.kind);
                }
            },
            key() {},
            update(dt) {
                spawnIn -= dt;
                heartIn -= dt;
                if (spawnIn <= 0 && orders.filter((o) => !o.gone).length < 6) {
                    spawnIn = lerp(0.9, 0.42, state.level) / (1 + state.extra * 0.35);
                    const spot = place();
                    if (spot) {
                        const roll = Math.random();
                        const badChance = lerp(0.1, 0.22, state.level);
                        const life = Math.max(0.8, lerp(2.8, 1.35, state.level) - state.extra * 0.3);
                        if (state.mode === 'score' && state.hearts < 3 && heartIn <= 0) {
                            heartIn = 18;
                            serve({ kind: 'heart', char: heart, life: 1.6 }, ...spot);
                        } else if (roll < badChance) {
                            serve({ kind: 'bad', char: bad, life: life * 0.9 }, ...spot);
                        } else if (roll < badChance + 0.07) {
                            serve({ kind: 'gold', char: gold, life: life * 0.6 }, ...spot);
                        } else {
                            serve({ kind: 'good', char: pick(food), life }, ...spot);
                        }
                    }
                }
                for (let i = orders.length - 1; i >= 0; i--) {
                    const order = orders[i];
                    if (order.gone) {
                        order.gone -= dt;
                        if (order.gone <= 0) {
                            clear(order);
                            orders.splice(i, 1);
                        }
                        continue;
                    }
                    order.age += dt;
                    if (order.age >= order.life) {
                        const [sx, sy] = stage.onScreen(camera, order.x, 0.2, order.z);
                        clear(order);
                        orders.splice(i, 1);
                        if (order.kind === 'good') {
                            hurt(sx, sy - 22, cold);
                        }
                    }
                }
            },
            draw() {
                stage.fit(view, camera);
                const r = radius();
                orders.forEach((order) => {
                    const grow = order.gone ? (order.gone / 0.18) * 1.25 : Math.min(1, order.age * 9);
                    order.group.scale.setScalar(Math.max(0.001, r * grow));
                    order.food.rotation.y = order.turn + state.time * 1.6;
                    if (order.ring) {
                        const left = clamp(1 - order.age / order.life, 0, 1);
                        order.ring.geometry = rings[Math.round(left * STEPS)];
                        order.ring.material = order.kind === 'gold' ? ringColours.gold : left > 0.6 ? ringColours.fresh : left > 0.3 ? ringColours.warm : ringColours.late;
                    }
                });
                stage.renderer.render(scene, camera);
            },
        };
    };
}
