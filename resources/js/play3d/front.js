/*
 * The scene of «لمّ الطلب»: the pavement in front of the restaurant, and a chef who holds a delivery box over the head,
 * in the restaurant's colour with its logo, to catch what falls.
 *
 * The shop is built, not painted: a three-storey Egyptian front with shuttered windows and balconies, the
 * restaurant's lit sign and striped awning, a glass window and door with the inside behind them (a counter, pendant
 * lamps, the menu boards), closed shops on both sides. It is lit as it is outside, by the phone's clock, like the
 * street of the delivery run: by day the sun throws the shadows of the chef and of what falls on the pavement; from
 * sunset the windows, the sign and a street lamp light it. The pavement is polished and mirrors the scene. Shadows,
 * the mirror and the shafts of light are dropped on a phone that cannot afford them.
 *
 * The rules are those of the flat version in play.js: food 1–3 points, a star 5, the chili costs a heart, ×2 from ten
 * in a row.
 */
import {
    BoxGeometry, CircleGeometry, Color, ConeGeometry, CylinderGeometry, DirectionalLight, Group, HemisphereLight, MeshBasicMaterial,
    PerspectiveCamera, PlaneGeometry, PointLight, Scene, SphereGeometry, TorusGeometry,
} from 'three';
import { Reflector } from 'three/examples/jsm/objects/Reflector.js';
import { mergeGeometries } from 'three/examples/jsm/utils/BufferGeometryUtils.js';
import { models } from './models.js';
import { beam, clamp, fitText, lambert, lerp, mesh, part, smooth, standard, texture } from './stage.js';

const CAMERA_Z = 8.5;
const CAMERA_Y = 4.2;
const LINE_Y = 2.5;
const WALL_Z = -2.6;
/** Many boxes as one mesh: [x, y, z, width, height, depth] each. */
const boxes = (material, list) => mesh(mergeGeometries(list.map(([x, y, z, sx, sy, sz]) => new BoxGeometry(sx, sy, sz).translate(x, y, z))), material);
/** Many upright panes as one mesh: [x, y, z, width, height] each. */
const panes = (material, list) => mesh(mergeGeometries(list.map(([x, y, z, sx, sy]) => new PlaneGeometry(sx, sy).translate(x, y, z))), material);

export function front(stage, { food, gold, heart, bad }) {
    const { accent, accentCss, onAccent, brand, drawLogo, logoMap } = stage;
    stage.renderer.shadowMap.enabled = true;
    const scene = new Scene();
    const sky = new Color(0xbfe6f5);
    scene.background = sky;
    const camera = new PerspectiveCamera(60, 0, 0.1, 80);
    camera.position.set(0, CAMERA_Y, CAMERA_Z);
    camera.lookAt(0, CAMERA_Y, 0);
    const air = new HemisphereLight(0xffffff, 0x9a8f80, 1.9);
    const sun = new DirectionalLight(0xfff2d8, 1.5);
    sun.position.set(-7, 9, 5);
    sun.shadow.mapSize.set(1024, 1024);
    Object.assign(sun.shadow.camera, { left: -8, right: 8, top: 9, bottom: -5, near: 1, far: 34 });
    sun.shadow.camera.updateProjectionMatrix();
    sun.shadow.bias = -0.0006;
    sun.shadow.normalBias = 0.03;
    scene.add(air, sun);
    const tall = 2 * Math.tan((camera.fov * Math.PI) / 360) * CAMERA_Z;
    const shade = (object, cast = true, receive = true) => {
        object.traverse((child) => {
            child.castShadow = cast;
            child.receiveShadow = receive;
        });

        return object;
    };

    // ───────────── the floors above the shop ─────────────
    const plaster = texture(512, 512, (c, w, h) => {
        c.fillStyle = '#cdbb9c';
        c.fillRect(0, 0, w, h);
        for (let i = 0; i < 1400; i++) {
            c.fillStyle = `rgba(${Math.random() < 0.5 ? '90, 70, 40' : '255, 245, 220'}, ${0.03 + Math.random() * 0.05})`;
            c.fillRect(Math.random() * w, Math.random() * h, 2 + Math.random() * 5, 2 + Math.random() * 3);
        }
        // a string course under each floor, and the streaks the rain leaves under it
        c.fillStyle = 'rgba(70, 50, 25, .22)';
        c.fillRect(0, h - 26, w, 10);
        c.fillStyle = 'rgba(255, 250, 235, .35)';
        c.fillRect(0, h - 36, w, 10);
        for (let x = 0; x < w; x += 37) {
            c.fillStyle = `rgba(70, 50, 25, ${0.03 + Math.random() * 0.05})`;
            c.fillRect(x + Math.random() * 20, 0, 3 + Math.random() * 5, 60 + Math.random() * 120);
        }
    }, true);
    plaster.repeat.set(6, 2.7);
    // kept a shade down, so what falls reads against it
    scene.add(shade(mesh(new PlaneGeometry(26, 9), lambert(0xb9b1a4, { map: plaster }), 0, 9.1, WALL_Z), false));
    const louvres = texture(64, 256, (c, w, h) => {
        c.fillStyle = '#2f6b4a';
        c.fillRect(0, 0, w, h);
        for (let y = 6; y < h; y += 12) {
            c.fillStyle = 'rgba(0, 0, 0, .32)';
            c.fillRect(5, y, w - 10, 5);
            c.fillStyle = 'rgba(255, 255, 255, .14)';
            c.fillRect(5, y + 5, w - 10, 2);
        }
        c.strokeStyle = 'rgba(0, 0, 0, .35)';
        c.lineWidth = 4;
        c.strokeRect(2, 2, w - 4, h - 4);
    });
    const frames = [];
    const shutters = [];
    const dark = [];
    const lit = [];
    const iron = [];
    [6.3, 9.6].forEach((y, floor) => [-7.5, -4.5, -1.5, 1.5, 4.5, 7.5].forEach((x, i) => {
        frames.push([x, y, WALL_Z + 0.05, 1.5, 2.1, 0.1], [x, y - 1.1, WALL_Z + 0.16, 1.8, 0.1, 0.32]);
        shutters.push([x - 0.98, y, WALL_Z + 0.09, 0.44, 1.96, 0.06], [x + 0.98, y, WALL_Z + 0.09, 0.44, 1.96, 0.06]);
        ((i * 3 + floor * 2) % 5 < 2 ? lit : dark).push([x, y, WALL_Z + 0.105, 1.26, 1.86]);
        if (floor === 0 && Math.abs(x) < 2) {
            // a balcony: the slab, the rail and its bars
            iron.push([x, y - 1.2, WALL_Z + 0.55, 2.4, 0.14, 1.1], [x, y - 0.25, WALL_Z + 1.06, 2.4, 0.06, 0.06]);
            for (let bar = -1.14; bar <= 1.15; bar += 0.19) {
                iron.push([x + bar, y - 0.7, WALL_Z + 1.06, 0.035, 0.9, 0.035]);
            }
            [-1.18, 1.18].forEach((side) => iron.push([x + side, y - 0.25, WALL_Z + 0.55, 0.06, 0.06, 1.06], [x + side, y - 0.7, WALL_Z + 0.55, 0.035, 0.9, 0.035]));
        }
    }));
    // an air conditioner and its pipe
    frames.push([3.1, 5.5, WALL_Z + 0.22, 0.95, 0.62, 0.42], [3.5, 4.95, WALL_Z + 0.04, 0.05, 0.6, 0.05]);
    const litGlass = new MeshBasicMaterial({ color: 0x22313f });
    scene.add(
        shade(boxes(lambert(0xe6dcc8), frames)), shade(boxes(lambert(0xffffff, { map: louvres }), shutters)), shade(boxes(lambert(0x2a2d33), iron)),
        panes(standard(0x22313f, { roughness: 0.12, envMapIntensity: 0.22 }), dark), panes(litGlass, lit),
    );

    // ───────────── the shops on both sides: closed, their shutters down ─────────────
    const neighbour = (words, colours) => stage.branded(1024, 384, (c, w, h) => {
        c.fillStyle = '#b3a892';
        c.fillRect(0, 0, w, h);
        [0, 1].forEach((i) => {
            const x = 24 + i * 500;
            c.fillStyle = colours[i];
            c.fillRect(x, 14, 476, 84);
            c.fillStyle = '#fff';
            c.textAlign = 'center';
            c.textBaseline = 'middle';
            c.direction = 'rtl';
            fitText(c, words[i], x + 238, 58, 420, 54, 900);
            c.fillStyle = '#8f949a';
            c.fillRect(x + 12, 112, 452, 262);
            for (let y = 116; y < 372; y += 11) {
                c.fillStyle = 'rgba(0, 0, 0, .2)';
                c.fillRect(x + 12, y, 452, 4);
                c.fillStyle = 'rgba(255, 255, 255, .16)';
                c.fillRect(x + 12, y + 4, 452, 2);
            }
            c.fillStyle = '#5d6166';
            c.fillRect(x + 216, 350, 44, 16);
        });
        c.fillStyle = 'rgba(0, 0, 0, .14)';
        c.fillRect(0, h - 10, w, 10);
    });
    scene.add(
        shade(mesh(new PlaneGeometry(9.8, 3.7), lambert(0xb5aea4, { map: neighbour(['موبايلات', 'بقالة'], ['#5b4a8a', '#2f7d5b']) }), -8.1, 1.85, WALL_Z), false),
        shade(mesh(new PlaneGeometry(9.8, 3.7), lambert(0xb5aea4, { map: neighbour(['صيدلية', 'مكتبة'], ['#2c6e9b', '#9b5a2c']) }), 8.1, 1.85, WALL_Z), false),
        shade(mesh(new PlaneGeometry(26, 1), lambert(0xa89f90), 0, 4.15, WALL_Z - 0.02), false),
    );

    // ───────────── the restaurant: what is inside, seen through the glass ─────────────
    const inside = stage.branded(1024, 512, (c, w, h) => {
        const warm = c.createLinearGradient(0, 0, 0, h);
        warm.addColorStop(0, '#f8dfa8');
        warm.addColorStop(1, '#dca25c');
        c.fillStyle = warm;
        c.fillRect(0, 0, w, h);
        // three menu boards
        [70, 380, 690].forEach((x) => {
            c.fillStyle = '#26221f';
            c.fillRect(x, 44, 264, 168);
            c.fillStyle = accentCss;
            c.fillRect(x + 16, 58, 150, 20);
            for (let row = 0; row < 5; row++) {
                c.fillStyle = 'rgba(240, 232, 214, .85)';
                c.fillRect(x + 16, 94 + row * 22, 120 + ((row * 37 + x) % 60), 8);
                c.fillStyle = '#ffd54a';
                c.fillRect(x + 208, 94 + row * 22, 38, 8);
            }
        });
        // a shelf of jars and cups, the logo, the wood below
        c.fillStyle = '#6b4a2f';
        c.fillRect(0, 318, w, 12);
        ['#c0392b', '#f1c40f', '#ecf0f1', '#27ae60', '#e67e22', '#ecf0f1', '#8e44ad', '#f1c40f', '#c0392b', '#ecf0f1'].forEach((color, i) => {
            c.fillStyle = color;
            c.fillRect(60 + i * 96 + (i % 2) * 14, 318 - 34 - (i % 3) * 10, 34, 34 + (i % 3) * 10);
        });
        drawLogo(c, w / 2, 262, 44);
        c.fillStyle = '#5a3d28';
        c.fillRect(0, 372, w, h - 372);
        c.fillStyle = 'rgba(0, 0, 0, .18)';
        for (let x = 0; x < w; x += 64) {
            c.fillRect(x, 372, 3, h - 372);
        }
    });
    const insideWall = new MeshBasicMaterial({ map: inside });
    const bulbs = new MeshBasicMaterial({ color: 0xfff0c8 });
    const wood = standard(0x6b4a2f, { roughness: 0.55 });
    const pendants = [];
    const cords = [];
    [-2.25, -1.15, -0.05, 1.5].forEach((x) => {
        pendants.push(mesh(new ConeGeometry(0.24, 0.24, 14, 1, true), lambert(accent), x, 2.72, -3.7), mesh(new SphereGeometry(0.085, 10, 8), bulbs, x, 2.62, -3.7));
        cords.push([x, 3.2, -3.7, 0.02, 0.75, 0.02]);
    });
    scene.add(
        mesh(new PlaneGeometry(6.4, 3.7), insideWall, 0, 1.85, -5.4),
        boxes(lambert(0x3a2c22), [[-3.2, 1.85, -4, 0.1, 3.7, 2.9], [3.2, 1.85, -4, 0.1, 3.7, 2.9], [0, 3.72, -4, 6.4, 0.1, 2.9], [0, -0.04, -4, 6.4, 0.1, 2.9], ...cords]),
        boxes(wood, [[-1.25, 0.5, -4.5, 3.3, 1, 0.7], [1.9, 0.5, -4.7, 1.4, 1, 0.5]]),
        boxes(standard(0xe9e2d4, { roughness: 0.25 }), [[-1.25, 1.03, -4.5, 3.44, 0.06, 0.84], [1.9, 1.03, -4.7, 1.5, 0.06, 0.6]]),
        boxes(standard(0x23262b, { roughness: 0.35, metalness: 0.5 }), [[-0.2, 1.24, -4.5, 0.42, 0.36, 0.36], [-2.3, 1.3, -4.5, 0.5, 0.5, 0.4]]),
        ...pendants,
    );

    // ───────────── the restaurant's front: stone, glass, the door, the sign, the awning ─────────────
    const stone = standard(0x6f6558, { roughness: 0.85 });
    const metal = standard(0x23262b, { roughness: 0.38, metalness: 0.65 });
    const glass = standard(0x9fc4d4, { transparent: true, opacity: 0.2, roughness: 0.04, envMapIntensity: 1.3, depthWrite: false });
    const tinted = standard(accent.clone().multiplyScalar(0.55), { roughness: 0.42, envMapIntensity: 0.4 });
    const board = stage.branded(300, 400, (c, w, h) => {
        c.fillStyle = '#2b2b2b';
        c.fillRect(0, 0, w, h);
        c.strokeStyle = '#8a6a3a';
        c.lineWidth = 14;
        c.strokeRect(7, 7, w - 14, h - 14);
        c.fillStyle = '#fff';
        c.textAlign = 'center';
        c.textBaseline = 'middle';
        c.direction = 'rtl';
        fitText(c, 'العب واكسب', w / 2, 120, 240, 54);
        c.drawImage(stage.sprite('🎁'), w / 2 - 75, 190, 150, 150);
    });
    const sign = stage.branded(1024, 150, (c, w, h) => {
        c.fillStyle = accentCss;
        c.fillRect(0, 0, w, h);
        c.globalAlpha = 0.35;
        c.strokeStyle = onAccent;
        c.lineWidth = 4;
        c.strokeRect(10, 10, w - 20, h - 20);
        c.globalAlpha = 1;
        drawLogo(c, w - 96, h / 2, 54);
        c.fillStyle = onAccent;
        c.textAlign = 'center';
        c.textBaseline = 'middle';
        c.direction = 'rtl';
        fitText(c, brand, w / 2 - 50, h / 2 + 4, w - 320, 84, 900);
    });
    const face = WALL_Z + 0.12;
    scene.add(
        // the piers, the lintel, the wall beside the door, the step
        shade(boxes(stone, [
            [-3.05, 1.85, WALL_Z + 0.1, 0.3, 3.7, 0.34], [3.05, 1.85, WALL_Z + 0.1, 0.3, 3.7, 0.34], [0.75, 1.85, WALL_Z + 0.08, 0.3, 3.7, 0.3],
            [0, 3.55, WALL_Z + 0.1, 6.4, 0.3, 0.34], [2.55, 1.85, WALL_Z + 0.02, 0.7, 3.7, 0.2], [1.55, 0.04, WALL_Z + 0.45, 1.5, 0.08, 0.7],
        ])),
        // under the window, in the restaurant's colour; the foot of the door
        shade(boxes(tinted, [[-1.15, 0.38, WALL_Z + 0.08, 3.5, 0.76, 0.26], [1.55, 0.2, face, 1.2, 0.3, 0.05]])),
        // the frames of the window and of the door, and its handle
        shade(boxes(metal, [
            [-1.15, 0.79, face, 3.5, 0.07, 0.1], [-1.15, 3.37, face, 3.5, 0.07, 0.1], [-2.87, 2.08, face, 0.07, 2.6, 0.1], [0.57, 2.08, face, 0.07, 2.6, 0.1],
            [-1.15, 2.08, face, 0.05, 2.6, 0.08],
            [0.93, 1.7, face, 0.07, 3.4, 0.1], [2.17, 1.7, face, 0.07, 3.4, 0.1], [1.55, 2.6, face, 1.3, 0.07, 0.1], [1.55, 3.37, face, 1.3, 0.07, 0.1],
            [1.12, 1.3, face + 0.1, 0.04, 0.8, 0.04], [1.12, 1.66, face + 0.05, 0.04, 0.04, 0.1], [1.12, 0.94, face + 0.05, 0.04, 0.04, 0.1],
        ])),
        panes(glass, [[-1.15, 2.08, face, 3.44, 2.56], [1.55, 1.48, face, 1.2, 2.2], [1.55, 2.98, face, 1.2, 0.7]]),
        mesh(new PlaneGeometry(0.7, 0.7), new MeshBasicMaterial({ map: logoMap, transparent: true, opacity: 0.9, toneMapped: false }), -2.1, 1.75, face + 0.012),
        mesh(new PlaneGeometry(0.56, 0.75), new MeshBasicMaterial({ map: board, toneMapped: false, color: 0xd8d8d8 }), 2.57, 1.75, WALL_Z + 0.13),
        // the sign: a board, its lit face, three lamps over it
        shade(boxes(lambert(0x2b2420), [[0, 4.2, WALL_Z + 0.13, 6.5, 1.06, 0.24], ...[-2.1, 0, 2.1].map((x) => [x, 4.86, WALL_Z + 0.36, 0.04, 0.04, 0.7])])),
        mesh(new PlaneGeometry(6.3, 0.92), new MeshBasicMaterial({ map: sign, toneMapped: false }), 0, 4.2, WALL_Z + 0.26),
        ...[-2.1, 0, 2.1].map((x) => mesh(new SphereGeometry(0.07, 10, 8), bulbs, x, 4.82, WALL_Z + 0.72)),
    );
    const stripes = texture(256, 64, (c, w, h) => {
        for (let i = 0; i < 8; i++) {
            c.fillStyle = i % 2 ? '#ffffff' : accentCss;
            c.fillRect(i * 32, 0, 32, h);
        }
    });
    const awningCloth = lambert(0xd0cbc4, { map: stripes });
    const awning = mesh(new BoxGeometry(6.5, 0.06, 1.65), awningCloth, 0, 3.32, -1.86);
    awning.rotation.x = 0.4;
    scene.add(shade(awning), shade(part(awningCloth, 0, 2.9, -1.1, 6.5, 0.28, 0.04)), boxes(metal, [[-3.2, 3.3, -1.85, 0.04, 0.04, 1.6], [3.2, 3.3, -1.85, 0.04, 0.04, 1.6]]));

    // ───────────── the pavement ─────────────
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
    const tileMaterial = standard(0xffffff, { map: tiles, roughness: 0.4, transparent: true, opacity: 0.8 });
    const pavement = mesh(new PlaneGeometry(32, 20), tileMaterial, 0, 0.012, 7.4);
    pavement.rotation.x = -Math.PI / 2;
    pavement.receiveShadow = true;
    const mirror = new Reflector(new PlaneGeometry(32, 20), { textureWidth: 512, textureHeight: 512, clipBias: 0.003, color: 0xa8a094 });
    mirror.rotation.x = -Math.PI / 2;
    mirror.position.set(0, 0, 7.4);
    scene.add(pavement, mirror);
    // the light of the shop on what is near it, shafts of it through the air, and a street lamp behind the camera
    const glow = new PointLight(0xffb45e, 9, 11, 1.8);
    glow.position.set(-0.9, 2.3, -1.6);
    const lamp = new PointLight(0xffe2b0, 0, 30, 1.5);
    lamp.position.set(2.5, 8, 6);
    scene.add(glow, lamp);
    const shaftMaterial = beam(0xffd08a, 0.04);
    const shafts = new Group();
    [-2.3, -1.2, -0.1].forEach((x, i) => {
        const shaft = mesh(new PlaneGeometry(0.9 + i * 0.15, 4.4).translate(0, -2.2, 0), shaftMaterial, x, 3.3, WALL_Z + 0.2);
        shaft.rotation.x = -0.95;
        shaft.rotation.z = -0.1 + i * 0.07;
        shafts.add(shaft);
    });
    scene.add(shafts);
    [-1, 1].forEach((side) => {
        const pot = new Group();
        pot.add(
            mesh(new CylinderGeometry(0.36, 0.26, 0.6, 14), standard(accent, { roughness: 0.5 }), 0, 0.3, 0),
            mesh(new SphereGeometry(0.5, 14, 10), lambert(0x3f9e55), 0, 0.95, 0),
            mesh(new SphereGeometry(0.34, 12, 8), lambert(0x4fb565), 0.2, 1.36, 0.08),
            mesh(new SphereGeometry(0.32, 12, 8), lambert(0x358a4a), -0.22, 1.28, -0.04),
        );
        pot.position.set(side * 2.62, 0, -1.75);
        scene.add(shade(pot));
    });
    const DAY = { sky: new Color(0xbfe6f5), sun: new Color(0xfff2d8), glass: new Color(0x22313f) };
    const NIGHT = { sky: new Color(0x1b2550), sun: new Color(0x9db4ff), glass: new Color(0xffd98a) };
    /** 0 by day → 1 from the blue hour on: the sun goes, the shop, the windows and the street lamp take over. */
    const dusk = (n) => {
        sky.lerpColors(DAY.sky, NIGHT.sky, n);
        air.intensity = lerp(1.9, 0.5, n);
        sun.intensity = lerp(1.5, 0.14, n);
        sun.color.lerpColors(DAY.sun, NIGHT.sun, n);
        glow.userData.base = lerp(5, 15, n);
        lamp.intensity = n * 20;
        litGlass.color.lerpColors(DAY.glass, NIGHT.glass, n);
        insideWall.color.setScalar(lerp(0.78, 1, n));
        bulbs.color.setScalar(lerp(0.7, 1, n));
        shaftMaterial.opacity = lerp(0.012, 0.05, n);
        tileMaterial.envMapIntensity = lerp(0.8, 0.2, n);
        tileMaterial.color.setScalar(lerp(1, 0.62, n));
        stage.grade(`saturate(${(1.1 - n * 0.04).toFixed(2)}) contrast(1.04)`, lerp(1, 1.08, n));
    };

    // ───────────── the chef and the box ─────────────
    const chef = new Group();
    const box = new Group();
    (() => {
        const skin = lambert(0xe3ac7f);
        const white = lambert(0xfafafa);
        const dark = lambert(0x1f2937);
        const colour = standard(accent, { roughness: 0.32, metalness: 0.1, envMapIntensity: 0.35 });
        const deep = standard(accent.clone().multiplyScalar(0.72), { roughness: 0.4, metalness: 0.1, envMapIntensity: 0.35 });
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
            part(deep, 0, 0.03, 0, 1, 0.06, 0.9), part(colour, 0, 0.3, 0.45, 1, 0.6, 0.05), part(deep, 0, 0.3, -0.45, 1, 0.6, 0.05),
            part(colour, -0.5, 0.3, 0, 0.03, 0.6, 0.9), part(colour, 0.5, 0.3, 0, 0.03, 0.6, 0.9),
            part(white, 0, 0.61, 0.45, 1.04, 0.05, 0.09), part(white, 0, 0.61, -0.45, 1.04, 0.05, 0.09),
            part(white, -0.5, 0.61, 0, 0.045, 0.05, 0.9), part(white, 0.5, 0.61, 0, 0.045, 0.05, 0.9),
        );
        box.position.y = LINE_Y - 0.62;
    })();
    const badge = mesh(new PlaneGeometry(0.44, 0.44), new MeshBasicMaterial({ map: logoMap, transparent: true, toneMapped: false }), 0, LINE_Y - 0.32, 0.482);
    const catcher = new Group();
    catcher.add(shade(chef, true, false), shade(box, true, false), badge);
    // scaled so the raised hands reach the bottom of the box
    chef.scale.setScalar((LINE_Y - 0.62) / 2.24);
    scene.add(catcher);
    const shadow = mesh(new CircleGeometry(0.7, 20), new MeshBasicMaterial({ color: 0x000000, transparent: true, opacity: 0.22, depthWrite: false }), 0, 0.02, 0);
    shadow.rotation.x = -Math.PI / 2;
    scene.add(shadow);
    const props = models(scene);
    // a soft light disc behind each thing that falls, so it reads against the shop
    const haloGeometry = new CircleGeometry(0.78, 24);
    const haloMaterial = new MeshBasicMaterial({ color: 0xffffff, transparent: true, opacity: 0.09, depthWrite: false, toneMapped: false });
    const halos = [];
    let items = [];

    return ({ ctx, view, state, add, hurt, heal }) => {
        items.forEach((item) => props.give(item.object));
        items = [];
        // lit as it is outside, by the phone's clock: it turns between 16:30 and 18:30, and back between 5:00 and 6:30
        const clock = new Date();
        const hour = clock.getHours() + clock.getMinutes() / 60;
        dusk(hour < 12 ? 1 - smooth(clamp((hour - 5) / 1.5, 0, 1)) : smooth(clamp((hour - 16.5) / 2, 0, 1)));
        let costly = null;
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
                        ...item, object: shade(props.take(item.char), true, false), x: lerp(-half() + s / 2, half() - s / 2, Math.random()), y: CAMERA_Y + tall / 2 + s,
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
                if (costly !== stage.quality.high) {
                    costly = stage.quality.high;
                    mirror.visible = shafts.visible = sun.castShadow = costly;
                    // the round shadow under the chef stands in for the real one
                    shadow.visible = !costly;
                    tileMaterial.transparent = costly;
                    tileMaterial.opacity = costly ? 0.8 : 1;
                    tileMaterial.needsUpdate = true;
                }
                glow.intensity = glow.userData.base * (1 + Math.sin(state.time * 7) * 0.05 + Math.sin(state.time * 13) * 0.035);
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
