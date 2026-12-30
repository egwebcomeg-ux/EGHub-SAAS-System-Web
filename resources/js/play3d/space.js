/*
 * The scene of «غزو الفراخ»: space, a planet in the restaurant's colour, and its ship (its colour, its logo on the
 * body) shooting at waves of chickens. The ship is painted metal that reflects, its engine lights what is near it, a
 * chicken shot flashes, a far sun throws shafts of light across the sky. Only the drawing is here: the rules are in play-invaders.js, shared with the
 * flat fallback in play.js.
 */
import {
    BufferGeometry, Color, ConeGeometry, CylinderGeometry, DirectionalLight, DoubleSide, Float32BufferAttribute, Group,
    HemisphereLight, InstancedMesh, MeshBasicMaterial, Object3D, PerspectiveCamera, PlaneGeometry, PointLight, Points,
    PointsMaterial, RingGeometry, Scene, SphereGeometry,
} from 'three';
import { FIELD, invaders } from '../play-invaders.js';
import { models } from './models.js';
import { beam, lambert, mesh, part, standard } from './stage.js';

const FOV = 40;
const DISTANCE = FIELD / 2 / Math.tan((FOV * Math.PI) / 360);

export function space(stage, { food, gold, heart, tone }) {
    const { accent, logoMap } = stage;
    const scene = new Scene();
    scene.background = new Color(0x0a0f2c);
    const camera = new PerspectiveCamera(FOV, 0, 0.1, 120);
    camera.position.set(0, FIELD / 2, DISTANCE);
    camera.lookAt(0, FIELD / 2, 0);
    scene.add(new HemisphereLight(0xffffff, 0x404a7a, 1.9));
    const sun = new DirectionalLight(0xfff4e0, 1.6);
    sun.position.set(-4, 8, 10);
    scene.add(sun);

    // ───────────── the sky: two sheets of stars falling past, a planet with a ring, a small moon ─────────────
    const sheets = [0, 1].map((n) => {
        const places = [];
        for (let i = 0; i < 170; i++) {
            places.push((Math.random() - 0.5) * 30, Math.random() * 22, -6 - Math.random() * 26);
        }
        const geometry = new BufferGeometry();
        geometry.setAttribute('position', new Float32BufferAttribute(places, 3));
        const sheet = new Points(geometry, new PointsMaterial({ color: n ? 0xbfd0ff : 0xffffff, size: n ? 0.09 : 0.14, sizeAttenuation: true }));
        sheet.position.y = n * 22 - 5;
        scene.add(sheet);

        return sheet;
    });
    const planet = new Group();
    const ring = mesh(new RingGeometry(3.5, 4.6, 48), new MeshBasicMaterial({ color: 0xffffff, transparent: true, opacity: 0.22, side: DoubleSide }));
    ring.rotation.x = 1.25;
    planet.add(mesh(new SphereGeometry(2.7, 28, 20), lambert(accent.clone().multiplyScalar(0.7))), ring);
    planet.position.set(-5.2, 11.2, -24);
    planet.rotation.z = 0.35;
    scene.add(planet, mesh(new SphereGeometry(0.8, 18, 14), lambert(0xcfd5e6), 4.2, 2.6, -18));
    // a far sun in the corner and its shafts of light across the sky
    const rays = new Group();
    for (let i = 0; i < 6; i++) {
        const ray = mesh(new PlaneGeometry(0.5 + (i % 3) * 0.45, 22).translate(0, -11, 0), beam(0xbcd4ff, 0.025 + (i % 2) * 0.015));
        ray.rotation.z = -0.95 + i * 0.2;
        rays.add(ray);
    }
    rays.add(mesh(new SphereGeometry(1.1, 20, 14), new MeshBasicMaterial({ color: 0xfff4d0, toneMapped: false })));
    rays.position.set(5.6, 11.6, -7);
    scene.add(rays);

    // ───────────── the ship ─────────────
    const ship = new Group();
    const flame = mesh(new ConeGeometry(0.13, 0.5, 10).rotateX(Math.PI).translate(0, -0.25, 0), new MeshBasicMaterial({ color: 0xffc23c }), 0, -0.36, 0);
    (() => {
        const colour = standard(accent, { metalness: 0.5, roughness: 0.3, envMapIntensity: 0.45 });
        const white = standard(0xf6f6f6, { metalness: 0.4, roughness: 0.32, envMapIntensity: 0.45 });
        const dark = standard(accent.clone().multiplyScalar(0.6), { metalness: 0.6, roughness: 0.4 });
        [-1, 1].forEach((side) => {
            const wing = part(white, side * 0.38, -0.12, -0.02, 0.6, 0.16, 0.07);
            wing.rotation.z = side * -0.5;
            ship.add(wing, part(colour, side * 0.62, -0.3, -0.02, 0.1, 0.34, 0.09), part(dark, side * 0.24, -0.32, 0, 0.12, 0.2, 0.12));
        });
        ship.add(
            mesh(new CylinderGeometry(0.17, 0.25, 0.74, 16), colour),
            mesh(new ConeGeometry(0.17, 0.36, 16), white, 0, 0.55, 0),
            mesh(new SphereGeometry(0.12, 14, 10), lambert(0x7fd6ff, { emissive: 0x2a7fb0 }), 0, 0.2, 0.14),
            mesh(new PlaneGeometry(0.27, 0.27), new MeshBasicMaterial({ map: logoMap, transparent: true }), 0, -0.13, 0.25),
            flame,
        );
        ship.children[ship.children.length - 3].scale.set(1, 1.6, 0.7);
        ship.scale.setScalar(1.05);
    })();
    scene.add(ship);
    // the engine lights what is near the ship; a chicken shot is a flash of light
    const engine = new PointLight(0xffa040, 3, 7, 2);
    engine.position.set(0, -0.7, 0.6);
    ship.add(engine);
    const flash = new PointLight(0xfff2c8, 0, 10, 2);
    scene.add(flash);

    // ───────────── chickens, eggs, shots, feathers ─────────────
    const makeChicken = (tough) => {
        const group = new Group();
        const feathers = lambert(tough ? 0xc98a4b : 0xffffff);
        const red = lambert(0xe0262b, { emissive: 0x5a0808 });
        const orange = lambert(0xff9a1f);
        const black = new MeshBasicMaterial({ color: 0x111111 });
        const body = mesh(new SphereGeometry(0.34, 16, 12), feathers);
        body.scale.set(1, 0.95, 0.9);
        const beak = mesh(new ConeGeometry(0.07, 0.17, 10).rotateX(Math.PI / 2), orange, 0, 0.3, 0.33);
        const tail = mesh(new SphereGeometry(0.14, 10, 8), feathers, 0, 0.14, -0.3);
        const wings = [-1, 1].map((side) => {
            const shoulder = new Group();
            const wing = mesh(new SphereGeometry(0.2, 12, 8), feathers, side * 0.2, 0, 0);
            wing.scale.set(1.3, 0.45, 0.9);
            shoulder.position.set(side * 0.26, 0.04, 0);
            shoulder.add(wing);

            return shoulder;
        });
        group.add(
            body, mesh(new SphereGeometry(0.21, 14, 10), feathers, 0, 0.36, 0.12), beak, tail, ...wings,
            mesh(new SphereGeometry(0.075, 8, 6), red, 0, 0.58, 0.08), mesh(new SphereGeometry(0.065, 8, 6), red, 0, 0.55, 0.19), mesh(new SphereGeometry(0.06, 8, 6), red, 0, 0.56, -0.03),
            mesh(new SphereGeometry(0.05, 8, 6), red, 0, 0.21, 0.3),
            mesh(new SphereGeometry(0.036, 8, 6), black, -0.09, 0.41, 0.3), mesh(new SphereGeometry(0.036, 8, 6), black, 0.09, 0.41, 0.3),
            mesh(new CylinderGeometry(0.02, 0.02, 0.16, 6), orange, -0.12, -0.38, 0.04), mesh(new CylinderGeometry(0.02, 0.02, 0.16, 6), orange, 0.12, -0.38, 0.04),
        );
        if (tough) {
            // the tough one wears a helmet
            group.add(mesh(new SphereGeometry(0.235, 14, 8, 0, Math.PI * 2, 0, Math.PI / 2), lambert(0x4a5568), 0, 0.4, 0.1));
            group.scale.setScalar(1.12);
        }
        group.userData = { wings, tough, base: tough ? 1.12 : 1 };

        return group;
    };
    const eggGeometry = new SphereGeometry(0.17, 12, 10).scale(1, 1.28, 1);
    const eggMaterial = lambert(0xfff6e3, { emissive: 0x4a4030 });
    const shotGeometry = new CylinderGeometry(0.05, 0.05, 0.46, 8);
    const shotMaterial = new MeshBasicMaterial({ color: 0xfff3a0 });
    // all the feathers are one batch
    const plume = new InstancedMesh(new SphereGeometry(0.09, 6, 4).scale(1, 0.35, 0.7), new MeshBasicMaterial({ color: 0xffffff }), 56);
    plume.frustumCulled = false;
    scene.add(plume);
    const dummy = new Object3D();
    const feathers = Array.from({ length: 56 }, () => ({ x: 0, y: 0, vx: 0, vy: 0, life: 0, spin: 0, turn: 0 }));
    let nextFeather = 0;
    const props = models(scene);
    const pools = { chicken: [], tough: [], egg: [], shot: [] };
    const live = new Map();
    const builders = {
        chicken: () => makeChicken(false), tough: () => makeChicken(true), egg: () => mesh(eggGeometry, eggMaterial), shot: () => mesh(shotGeometry, shotMaterial),
    };
    const release = (entry) => {
        if (entry.pool) {
            scene.remove(entry.object);
            pools[entry.pool].push(entry.object);
        } else {
            props.give(entry.object);
        }
    };
    /** The object of a thing of the game, made (or taken back from its pool) the first time it is seen. */
    const objectOf = (thing, pool, seen) => {
        seen.add(thing.id);
        if (!live.has(thing.id)) {
            const object = pool ? (pools[pool].pop() ?? builders[pool]()) : props.take(thing.char);
            if (pool) {
                scene.add(object);
            }
            live.set(thing.id, { object, pool });
        }

        return live.get(thing.id).object;
    };

    return (api) => {
        const { view, state } = api;
        live.forEach(release);
        live.clear();
        feathers.forEach((f) => { f.life = 0; });
        flash.intensity = 0;
        const burst = new Set();
        const game = invaders({
            ...api, tone, food, gold, heart,
            seen: () => (FIELD / 2) * (view.w / Math.max(1, view.h)),
            at: (x, y) => stage.onScreen(camera, x, y, 0),
        });
        stage.fit(view, camera);
        camera.updateMatrixWorld();

        return {
            overlay: true,
            pointer(type, px) {
                game.steer((px / Math.max(1, view.w)) * 2 - 1);
            },
            key(code) {
                game.nudge(code === 'ArrowLeft' ? -1 : code === 'ArrowRight' ? 1 : 0);
            },
            update(dt) {
                game.update(dt);
                sheets.forEach((sheet, n) => {
                    sheet.position.y -= dt * (n ? 1.4 : 2.4);
                    if (sheet.position.y < -27) {
                        sheet.position.y += 44;
                    }
                });
                planet.rotation.y += dt * 0.05;
                feathers.forEach((f, i) => {
                    if (f.life > 0) {
                        f.life -= dt;
                        f.vy -= 6 * dt;
                        f.x += f.vx * dt;
                        f.y += f.vy * dt;
                        f.turn += f.spin * dt;
                    }
                    dummy.position.set(f.x, f.y, 0.2);
                    dummy.rotation.set(0, 0, f.turn);
                    dummy.scale.setScalar(f.life > 0 ? 1 : 0.0001);
                    dummy.updateMatrix();
                    plume.setMatrixAt(i, dummy.matrix);
                });
                plume.instanceMatrix.needsUpdate = true;
                flash.intensity *= Math.max(0, 1 - dt * 9);
                rays.rotation.z = Math.sin(state.time * 0.25) * 0.05;
                rays.visible = stage.quality.high;
                engine.intensity = 2.4 + Math.random() * 1.4;
            },
            draw() {
                stage.fit(view, camera);
                stage.frame();
                stage.grade('saturate(1.18) contrast(1.07)', 1.05);
                const seen = new Set();
                game.chickens.forEach((chicken) => {
                    const object = objectOf(chicken, chicken.tough ? 'tough' : 'chicken', seen);
                    object.position.set(chicken.x, chicken.y, 0);
                    object.rotation.set(0.15, Math.sin(chicken.flap * 0.2) * 0.25, 0);
                    object.scale.setScalar(object.userData.base * (chicken.hit > 0 ? 1.18 : 1));
                    object.userData.wings.forEach((wing, i) => {
                        wing.rotation.z = (i ? 1 : -1) * (0.15 + Math.sin(chicken.flap) * 0.55);
                    });
                });
                game.eggs.forEach((egg) => {
                    const object = objectOf(egg, 'egg', seen);
                    object.position.set(egg.x, egg.y, 0);
                    object.rotation.z = Math.sin(egg.turn) * 0.4;
                });
                game.shots.forEach((shot) => objectOf(shot, 'shot', seen).position.set(shot.x, shot.y, 0));
                game.drops.forEach((drop) => {
                    const object = objectOf(drop, null, seen);
                    object.position.set(drop.x, drop.y, 0);
                    object.rotation.y = drop.turn;
                    object.scale.setScalar(0.72);
                });
                // a cloud of feathers where a chicken was shot
                game.bursts.forEach((b) => {
                    if (!burst.has(b.id)) {
                        burst.add(b.id);
                        flash.position.set(b.x, b.y, 1.2);
                        flash.intensity = 30;
                        for (let i = 0; i < 7; i++) {
                            const f = feathers[nextFeather = (nextFeather + 1) % feathers.length];
                            const angle = Math.random() * Math.PI * 2;
                            f.x = b.x;
                            f.y = b.y;
                            f.vx = Math.cos(angle) * (1.5 + Math.random() * 2.5);
                            f.vy = Math.sin(angle) * (1.5 + Math.random() * 2.5) + 1.5;
                            f.spin = (Math.random() - 0.5) * 14;
                            f.life = 0.5;
                        }
                    }
                });
                live.forEach((entry, id) => {
                    if (!seen.has(id)) {
                        release(entry);
                        live.delete(id);
                    }
                });
                ship.position.set(game.ship.x, game.ship.y, 0);
                ship.rotation.set(0, game.ship.lean * 0.7, -game.ship.lean * 0.22);
                ship.visible = game.ship.safe <= 0 || Math.floor(game.ship.safe * 12) % 2 === 0;
                flame.scale.set(1, 0.7 + Math.random() * 0.6, 1);
                stage.renderer.render(scene, camera);
                stage.vignette(api.ctx, view, 0.5);
            },
        };
    };
}
