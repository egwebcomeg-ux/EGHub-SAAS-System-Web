/*
 * The scene of «لمّ الطلب»: the pavement in front of the restaurant (its name on the sign, its colour on the awning),
 * and a chef who holds a delivery box over the head, in the restaurant's colour with its logo, to catch what falls.
 *
 * The pavement is polished: it mirrors the shop, the chef and what falls (on a phone that can afford it). The window
 * throws warm light and shafts of it across the pavement; the box is glossy.
 *
 * The rules are those of the flat version in play.js: food 1–3 points, a star 5, the chili costs a heart, ×2 from ten
 * in a row.
 */
import {
    BoxGeometry, CircleGeometry, Color, CylinderGeometry, DirectionalLight, Group, HemisphereLight, MeshBasicMaterial,
    PerspectiveCamera, PlaneGeometry, PointLight, Scene, SphereGeometry, TorusGeometry,
} from 'three';
import { Reflector } from 'three/examples/jsm/objects/Reflector.js';
import { models } from './models.js';
import { beam, clamp, fitText, lambert, lerp, mesh, part, standard, texture } from './stage.js';

const CAMERA_Z = 8.5;
const CAMERA_Y = 4.2;
const LINE_Y = 2.5;

export function front(stage, { food, gold, heart, bad }) {
    const { accent, accentCss, onAccent, brand, drawLogo, logoMap } = stage;
    const scene = new Scene();
    scene.background = new Color(0xbfe6f5);
    const camera = new PerspectiveCamera(60, 0, 0.1, 80);
    camera.position.set(0, CAMERA_Y, CAMERA_Z);
    camera.lookAt(0, CAMERA_Y, 0);
    scene.add(new HemisphereLight(0xffffff, 0x9a8f80, 1.9));
    const sun = new DirectionalLight(0xfff2d8, 1.4);
    sun.position.set(-4, 10, 8);
    scene.add(sun);
    const tall = 2 * Math.tan((camera.fov * Math.PI) / 360) * CAMERA_Z;

    // ───────────── the restaurant's front ─────────────
    const wall = stage.branded(1024, 1024, (c, w, h) => {
        c.fillStyle = '#f1e4cc';
        c.fillRect(0, 0, w, h);
        c.strokeStyle = 'rgba(120, 90, 50, .1)';
        c.lineWidth = 2;
        for (let y = 0; y < h; y += 34) {
            c.beginPath();
            c.moveTo(0, y);
            c.lineTo(w, y);
            c.stroke();
            for (let x = ((y / 34) % 2) * 48; x < w; x += 96) {
                c.beginPath();
                c.moveTo(x, y);
                c.lineTo(x, y + 34);
                c.stroke();
            }
        }
        // the dado
        c.fillStyle = '#c9b594';
        c.fillRect(0, h - 150, w, 150);
        c.fillStyle = 'rgba(0, 0, 0, .12)';
        c.fillRect(0, h - 154, w, 6);
        // the sign
        c.fillStyle = 'rgba(0, 0, 0, .18)';
        c.fillRect(282, 222, 468, 150);
        c.fillStyle = accentCss;
        c.fillRect(276, 214, 472, 150);
        drawLogo(c, 348, 289, 54);
        c.fillStyle = onAccent;
        c.textAlign = 'center';
        c.textBaseline = 'middle';
        c.direction = 'rtl';
        fitText(c, brand, 574, 289, 300, 62, 900);
        // the window: warm light, two pendant lamps, the door
        c.fillStyle = '#4a3a2c';
        c.fillRect(256, 470, 512, 404);
        const light = c.createLinearGradient(0, 480, 0, 864);
        light.addColorStop(0, '#ffd98a');
        light.addColorStop(1, '#e89a4a');
        c.fillStyle = light;
        c.fillRect(268, 482, 300, 380);
        c.fillRect(580, 482, 176, 380);
        c.fillStyle = 'rgba(255, 255, 255, .22)';
        c.beginPath();
        c.moveTo(290, 482);
        c.lineTo(380, 482);
        c.lineTo(300, 862);
        c.lineTo(268, 862);
        c.lineTo(268, 560);
        c.fill();
        c.fillStyle = '#4a3a2c';
        [340, 470].forEach((x) => {
            c.fillRect(x, 482, 3, 70);
            c.beginPath();
            c.moveTo(x - 26, 580);
            c.lineTo(x + 29, 580);
            c.lineTo(x + 12, 552);
            c.lineTo(x - 9, 552);
            c.fill();
        });
        c.fillRect(268, 700, 300, 10);
        c.fillStyle = '#6b4a2f';
        c.fillRect(596, 520, 144, 342);
        c.fillStyle = 'rgba(255, 230, 170, .75)';
        c.fillRect(612, 540, 112, 150);
        c.fillStyle = '#e8c15a';
        c.fillRect(612, 716, 10, 34);
        // the little board beside the door
        c.fillStyle = '#2b2b2b';
        c.fillRect(808, 600, 150, 200);
        c.fillStyle = '#fff';
        fitText(c, 'العب واكسب', 883, 660, 130, 30);
        c.drawImage(stage.sprite('🎁'), 843, 690, 80, 80);
    });
    scene.add(mesh(new PlaneGeometry(11.5, 11.5), new MeshBasicMaterial({ map: wall, color: 0x9a948c, toneMapped: false }), 0, 5.75, -2.6));
    const stripes = texture(256, 64, (c, w, h) => {
        for (let i = 0; i < 8; i++) {
            c.fillStyle = i % 2 ? '#ffffff' : accentCss;
            c.fillRect(i * 32, 0, 32, h);
        }
    });
    const awningCloth = lambert(0xa8a39c, { map: stripes });
    const awning = mesh(new BoxGeometry(6.2, 0.1, 1.7), awningCloth, 0, 6.5, -1.85);
    awning.rotation.x = 0.42;
    scene.add(awning, part(awningCloth, 0, 6.03, -1.08, 6.2, 0.3, 0.05));
    const tiles = texture(256, 256, (c, w, h) => {
        c.fillStyle = '#d8cfbd';
        c.fillRect(0, 0, w, h);
        c.fillStyle = '#cdc3ae';
        c.fillRect(0, 0, w / 2, h / 2);
        c.fillRect(w / 2, h / 2, w / 2, h / 2);
        c.strokeStyle = 'rgba(0, 0, 0, .12)';
        c.lineWidth = 3;
        c.strokeRect(0, 0, w / 2, h / 2);
        c.strokeRect(w / 2, h / 2, w / 2, h / 2);
    }, true);
    tiles.repeat.set(8, 5);
    // polished tiles: a little see-through, with the scene mirrored underneath (the mirror is dropped on a slow phone)
    const tileMaterial = standard(0xffffff, { map: tiles, roughness: 0.35, transparent: true, opacity: 0.74 });
    const pavement = mesh(new PlaneGeometry(32, 20), tileMaterial, 0, 0.012, 6);
    pavement.rotation.x = -Math.PI / 2;
    const mirror = new Reflector(new PlaneGeometry(32, 20), { textureWidth: 512, textureHeight: 512, clipBias: 0.003, color: 0xb8b0a2 });
    mirror.rotation.x = -Math.PI / 2;
    mirror.position.set(0, 0, 6);
    scene.add(pavement, mirror);
    // the window's warm light on what is near it, and shafts of it through the air
    const glow = new PointLight(0xffb45e, 9, 11, 1.8);
    glow.position.set(-0.7, 3.1, -1.2);
    scene.add(glow);
    const shafts = new Group();
    [-1.7, -0.6, 0.5].forEach((x, i) => {
        const shaft = mesh(new PlaneGeometry(0.9 + i * 0.2, 6.4).translate(0, -3.2, 0), beam(0xffd08a, 0.04), x, 5.4, -2.4);
        shaft.rotation.x = -0.62;
        shaft.rotation.z = -0.1 + i * 0.07;
        shafts.add(shaft);
    });
    scene.add(shafts);
    [-1, 1].forEach((side) => {
        const pot = new Group();
        pot.add(
            mesh(new CylinderGeometry(0.42, 0.3, 0.7, 14), lambert(accent), 0, 0.35, 0),
            mesh(new SphereGeometry(0.62, 14, 10), lambert(0x3f9e55), 0, 1.15, 0),
            mesh(new SphereGeometry(0.42, 12, 8), lambert(0x4fb565), 0.25, 1.65, 0.1),
            mesh(new SphereGeometry(0.4, 12, 8), lambert(0x358a4a), -0.28, 1.55, -0.05),
        );
        pot.position.set(side * 2.55, 0, -1.7);
        scene.add(pot);
    });

    // ───────────── the chef and the box ─────────────
    const chef = new Group();
    const box = new Group();
    (() => {
        const skin = lambert(0xe3ac7f);
        const white = lambert(0xfafafa);
        const dark = lambert(0x1f2937);
        const colour = standard(accent, { roughness: 0.32, metalness: 0.1, envMapIntensity: 0.35 });
        const shade = standard(accent.clone().multiplyScalar(0.72), { roughness: 0.4, metalness: 0.1, envMapIntensity: 0.35 });
        const eye = new MeshBasicMaterial({ color: 0x1b1b1b });
        const smile = mesh(new TorusGeometry(0.075, 0.016, 6, 12, Math.PI), eye, 0, 1.36, 0.215);
        smile.rotation.z = Math.PI;
        chef.add(
            part(dark, -0.14, 0.34, 0, 0.19, 0.68, 0.22), part(dark, 0.14, 0.34, 0, 0.19, 0.68, 0.22),
            part(white, -0.14, 0.06, 0.06, 0.21, 0.12, 0.36), part(white, 0.14, 0.06, 0.06, 0.21, 0.12, 0.36),
            part(white, 0, 0.98, 0, 0.62, 0.66, 0.34), part(colour, 0, 0.9, 0.18, 0.5, 0.62, 0.04),
            mesh(new SphereGeometry(0.23, 18, 14), skin, 0, 1.44, 0),
            mesh(new SphereGeometry(0.03, 8, 6), eye, -0.085, 1.48, 0.205), mesh(new SphereGeometry(0.03, 8, 6), eye, 0.085, 1.48, 0.205),
            smile,
            // the tall hat
            mesh(new CylinderGeometry(0.2, 0.2, 0.26, 16), white, 0, 1.72, 0), mesh(new SphereGeometry(0.25, 16, 10), white, 0, 1.9, 0),
            // the arms, up to the box
            part(white, -0.42, 1.66, 0, 0.13, 1.1, 0.15), part(white, 0.42, 1.66, 0, 0.13, 1.1, 0.15),
            mesh(new SphereGeometry(0.09, 10, 8), skin, -0.42, 2.22, 0), mesh(new SphereGeometry(0.09, 10, 8), skin, 0.42, 2.22, 0),
        );
        // an open delivery box, one unit wide (stretched to the screen): the floor, four walls, a white rim, the logo
        box.add(
            part(shade, 0, 0.03, 0, 1, 0.06, 0.9), part(colour, 0, 0.3, 0.45, 1, 0.6, 0.05), part(shade, 0, 0.3, -0.45, 1, 0.6, 0.05),
            part(colour, -0.5, 0.3, 0, 0.03, 0.6, 0.9), part(colour, 0.5, 0.3, 0, 0.03, 0.6, 0.9),
            part(white, 0, 0.61, 0.45, 1.04, 0.05, 0.09), part(white, 0, 0.61, -0.45, 1.04, 0.05, 0.09),
            part(white, -0.5, 0.61, 0, 0.045, 0.05, 0.9), part(white, 0.5, 0.61, 0, 0.045, 0.05, 0.9),
        );
        box.position.y = LINE_Y - 0.62;
    })();
    const badge = mesh(new PlaneGeometry(0.44, 0.44), new MeshBasicMaterial({ map: logoMap, transparent: true, toneMapped: false }), 0, LINE_Y - 0.32, 0.482);
    const catcher = new Group();
    catcher.add(chef, box, badge);
    // scaled so the raised hands reach the bottom of the box
    chef.scale.setScalar((LINE_Y - 0.62) / 2.24);
    scene.add(catcher);
    const shadow = mesh(new CircleGeometry(0.7, 20), new MeshBasicMaterial({ color: 0x000000, transparent: true, opacity: 0.22, depthWrite: false }), 0, 0.02, 0);
    shadow.rotation.x = -Math.PI / 2;
    scene.add(shadow);
    const props = models(scene);
    // a soft light disc behind each thing that falls, so it reads against the shop
    const haloGeometry = new CircleGeometry(0.78, 24);
    const haloMaterial = new MeshBasicMaterial({ color: 0xffffff, transparent: true, opacity: 0.2, depthWrite: false, toneMapped: false });
    const halos = [];
    let items = [];

    return ({ ctx, view, state, add, hurt, heal }) => {
        items.forEach((item) => props.give(item.object));
        items = [];
        let x = 0;
        let target = 0;
        let spawnIn = 0.4;
        let heartIn = 22;
        let bounce = 0;
        let lean = 0;
        // half of what the screen shows of the scene at the catching distance; the play area is at most 8.4 wide
        const seen = () => (tall / 2) * (view.w / Math.max(1, view.h));
        const half = () => Math.min(4.2, seen());
        const width = () => clamp(half() * 0.56, 1.3, 2.1);
        const size = () => clamp(half() * 0.36, 0.85, 1.1);

        return {
            overlay: true,
            multiplier: () => (state.combo >= 10 ? 2 : 1),
            pointer(type, px) {
                target = ((px / Math.max(1, view.w)) * 2 - 1) * seen();
            },
            key(code) {
                target += (code === 'ArrowLeft' ? -1 : code === 'ArrowRight' ? 1 : 0) * half() * 0.32;
            },
            update(dt) {
                const reach = half() - width() / 2;
                target = clamp(target, -reach, reach);
                const before = x;
                x += (target - x) * Math.min(1, dt * 22);
                lean = lerp(lean, clamp((x - before) / Math.max(dt, 0.001) / 14, -1, 1), Math.min(1, dt * 10));
                bounce = Math.max(0, bounce - dt * 4);
                spawnIn -= dt;
                heartIn -= dt;
                const s = size();
                if (spawnIn <= 0) {
                    spawnIn = lerp(0.62, 0.3, state.level) / (1 + state.extra * 0.4);
                    const roll = Math.random();
                    const badChance = Math.min(0.55, lerp(0.16, 0.42, state.level) + state.extra * 0.1);
                    let item;
                    if (state.mode === 'score' && state.hearts < 3 && heartIn <= 0) {
                        heartIn = 22;
                        item = { kind: 'heart', char: heart };
                    } else if (roll < badChance) {
                        item = { kind: 'bad', char: bad };
                    } else if (roll < badChance + 0.07) {
                        item = { kind: 'gold', char: gold, points: 5 };
                    } else {
                        const index = Math.floor(Math.random() * food.length);
                        item = { kind: 'good', char: food[index], points: 1 + (index % 3) };
                    }
                    items.push({
                        ...item, object: props.take(item.char), x: lerp(-half() + s / 2, half() - s / 2, Math.random()), y: CAMERA_Y + tall / 2 + s,
                        spin: (Math.random() - 0.5) * 5, turn: Math.random() * 6,
                        speed: tall * (lerp(0.32, 1.02, state.level) + state.extra * 0.35) * lerp(0.9, 1.12, Math.random()),
                    });
                }
                for (let i = items.length - 1; i >= 0; i--) {
                    const item = items[i];
                    item.y -= item.speed * dt;
                    item.turn += item.spin * dt;
                    const caught = item.y - s * 0.35 <= LINE_Y + 0.1 && item.y >= LINE_Y - 0.45 && Math.abs(item.x - x) < width() / 2 + s * 0.2;
                    if (caught) {
                        const [sx, sy] = stage.onScreen(camera, item.x, LINE_Y + 0.7, 0);
                        props.give(item.object);
                        items.splice(i, 1);
                        bounce = 1;
                        if (item.kind === 'bad') {
                            hurt(sx, sy);
                        } else if (item.kind === 'heart') {
                            heal(sx, sy);
                        } else {
                            state.combo += 1;
                            add(item.points * (state.combo >= 10 ? 2 : 1), sx, sy, item.kind);
                        }
                    } else if (item.y < 0.3) {
                        props.give(item.object);
                        items.splice(i, 1);
                        if (item.kind === 'good' || item.kind === 'gold') {
                            state.combo = 0;
                        }
                    }
                }
            },
            draw() {
                stage.fit(view, camera);
                stage.frame();
                stage.grade('saturate(1.12) contrast(1.05)', 1);
                if (mirror.visible !== stage.quality.high) {
                    mirror.visible = shafts.visible = stage.quality.high;
                    tileMaterial.transparent = stage.quality.high;
                    tileMaterial.opacity = stage.quality.high ? 0.74 : 1;
                    tileMaterial.needsUpdate = true;
                }
                glow.intensity = 9 + Math.sin(state.time * 7) * 0.7 + Math.sin(state.time * 13) * 0.5;
                const s = size();
                while (halos.length < items.length) {
                    const halo = mesh(haloGeometry, haloMaterial);
                    scene.add(halo);
                    halos.push(halo);
                }
                halos.forEach((halo, i) => {
                    halo.visible = i < items.length;
                    if (halo.visible) {
                        halo.position.set(items[i].x, items[i].y, -0.5);
                        halo.scale.setScalar(s);
                    }
                });
                items.forEach((item) => {
                    item.object.position.set(item.x, item.y, 0);
                    item.object.rotation.set(0, item.turn, Math.sin(item.turn * 0.7) * 0.3);
                    item.object.scale.setScalar(s);
                });
                catcher.position.set(x, -bounce * 0.12, 0);
                catcher.rotation.z = -lean * 0.14;
                box.scale.set(width(), 1 - bounce * 0.12, 1);
                shadow.position.x = x;
                stage.renderer.render(scene, camera);
                stage.vignette(ctx, view, 0.3);
            },
        };
    };
}
