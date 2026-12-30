/*
 * The street of «جري الدليفري»: an Egyptian street built in code, no artwork. Apartment blocks with balconies, washing
 * lines, shutters and air conditioners, shop fronts with Arabic signs, hanging signs, palms, minarets, dishes and
 * water tanks on the roofs. The restaurant is in it: its name on some shop fronts, its logo and colour on the hanging
 * signs and on the box the delivery runner carries. Cars, a taxi, a microbus and a tuk-tuk have to be dodged; cones,
 * barriers and open manholes are jumped; a scaffold gate is slid under. A customer waving on the road is a delivery
 * (5 points). What is hit answers: the runner drops into the manhole and climbs out, cones and barriers fly off, a
 * car or the gate knocks the runner back.
 *
 * The look: the street is lit as it is outside, by the phone's clock, and stays so for the whole round (day; a warm
 * hour before sunset; after it the blue hour, with the street lamps on, a cone of light under each and two moving
 * lights on the nearest lamps); the road is wet asphalt (a normal map, and the street mirrored in it on a phone that
 * can afford it); cars are painted metal and glass that reflect.
 *
 * The scoring is that of the flat version in play.js: 2 points a second on the road, food 2, a star 5. The sprint
 * button (held, while its energy lasts: 3 seconds, 6 to fill again) makes the road half as fast again and its points
 * double; whatever is hit ends the sprint.
 */
import {
    BoxGeometry, CircleGeometry, ConeGeometry, CylinderGeometry, DirectionalLight, DoubleSide, Fog, Group, HemisphereLight,
    InstancedMesh, MeshBasicMaterial, Object3D, PerspectiveCamera, PlaneGeometry, RingGeometry, Scene, SphereGeometry, Color,
} from 'three';
import { PointLight } from 'three';
import { Reflector } from 'three/examples/jsm/objects/Reflector.js';
import { mergeGeometries } from 'three/examples/jsm/utils/BufferGeometryUtils.js';
import { model, models } from './models.js';
import { beam, between, bumps, clamp, fitText, lambert, lerp, mesh, part, pick, smooth, standard, texture } from './stage.js';

const ROAD_W = 5.4;
const ROAD_L = 136;
const TILE = 8;
const LANES = [-1.5, 0, 1.5];
const SPAWN_Z = -74;
const JUMP = 0.62;
const SLIDE = 0.75;
const FALL = 0.8;

/** Two floors by two flats of an apartment block: plaster or red brick, balconies with washing, shutters, an AC. */
function drawFacade(c, w, h, wall, seed) {
    let s = seed * 7919 + 13;
    const R = () => (s = (s * 9301 + 49297) % 233280) / 233280;
    if (wall === 'brick') {
        c.fillStyle = '#b0563c';
        c.fillRect(0, 0, w, h);
        c.strokeStyle = 'rgba(70,25,15,.35)';
        c.lineWidth = 1;
        for (let y = 0; y < h; y += 8) {
            c.beginPath();
            c.moveTo(0, y);
            c.lineTo(w, y);
            c.stroke();
            for (let x = ((y / 8) % 2) * 8; x < w; x += 16) {
                c.beginPath();
                c.moveTo(x, y);
                c.lineTo(x, y + 8);
                c.stroke();
            }
        }
        c.fillStyle = '#a3a097';
        for (let i = 0; i < 2; i++) {
            c.fillRect(0, i * 128, w, 11);
            c.fillRect(i * 128, 0, 11, h);
        }
    } else {
        c.fillStyle = wall;
        c.fillRect(0, 0, w, h);
        for (let i = 0; i < 50; i++) {
            c.fillStyle = `rgba(90,60,30,${R() * 0.07})`;
            c.fillRect(R() * w, R() * h, 20 + R() * 40, 6 + R() * 20);
        }
        c.fillStyle = 'rgba(0,0,0,.13)';
        for (let i = 0; i < 2; i++) {
            c.fillRect(0, i * 128, w, 4);
        }
    }
    for (let fy = 0; fy < 2; fy++) {
        for (let fx = 0; fx < 2; fx++) {
            const x = fx * 128;
            const y = fy * 128;
            const k = R();
            if (wall === 'brick' && k < 0.3) {
                c.fillStyle = '#2a211c';
                c.fillRect(x + 42, y + 36, 50, 60);
            } else if (k < 0.55) {
                // a balcony, sometimes with a washing line
                c.fillStyle = '#3a2f28';
                c.fillRect(x + 44, y + 26, 44, 80);
                c.fillStyle = '#5c7f8f';
                c.fillRect(x + 48, y + 30, 36, 40);
                c.fillStyle = 'rgba(0,0,0,.28)';
                c.fillRect(x + 14, y + 106, 104, 7);
                c.fillStyle = '#d2c9b6';
                c.fillRect(x + 14, y + 78, 104, 28);
                c.fillStyle = 'rgba(0,0,0,.2)';
                for (let i = 0; i < 9; i++) {
                    c.fillRect(x + 19 + i * 11, y + 81, 3, 23);
                }
                if (R() < 0.65) {
                    const cloths = ['#e04b4b', '#f4f1e8', '#3d7fc4', '#f0c23a', '#49a36b', '#e58ab0'];
                    c.fillStyle = '#444';
                    c.fillRect(x + 14, y + 66, 104, 2);
                    for (let i = 0; i < 4; i++) {
                        c.fillStyle = cloths[Math.floor(R() * 6)];
                        c.fillRect(x + 19 + i * 24, y + 68, 15 + R() * 6, 16 + R() * 15);
                    }
                }
            } else {
                // a window with shutters, sometimes an air conditioner beside it
                c.fillStyle = '#2f2a25';
                c.fillRect(x + 36, y + 30, 56, 66);
                c.fillStyle = R() < 0.5 ? '#2f6b4a' : '#6b4a2f';
                c.fillRect(x + 38, y + 32, 25, 62);
                c.fillRect(x + 65, y + 32, 25, 62);
                c.fillStyle = 'rgba(0,0,0,.25)';
                for (let i = 0; i < 9; i++) {
                    c.fillRect(x + 38, y + 36 + i * 7, 52, 2);
                }
                if (R() < 0.5) {
                    c.fillStyle = '#ecece6';
                    c.fillRect(x + 93, y + 82, 30, 23);
                    c.fillStyle = '#8f9696';
                    c.fillRect(x + 96, y + 86, 24, 14);
                    c.fillStyle = 'rgba(0,0,0,.3)';
                    c.fillRect(x + 93, y + 105, 30, 3);
                }
            }
        }
    }
}

/** Builds the street once (it is kept between rounds) and returns what starts a round on it. */
export function street(stage, { food, gold, heart, tone }) {
    const { accent, accentCss, onAccent, brand, cafe, sprite, drawLogo, logoMap } = stage;
    const scene = new Scene();
    const sky = new Color(0x9ad8f2);
    const SKY = [new Color(0x9ad8f2), new Color(0xe79ab0), new Color(0x2c3f86)];
    scene.background = sky;
    scene.fog = new Fog(sky, 26, 88);
    const camera = new PerspectiveCamera(70, 0, 0.1, 170);
    const air = new HemisphereLight(0xffffff, 0x7d8a76, 1.7);
    const sun = new DirectionalLight(0xfff0cf, 1.7);
    const SUN = [new Color(0xfff0cf), new Color(0xff9a52)];
    sun.position.set(-5, 12, 9);
    scene.add(air, sun);
    // a tall phone sees the whole road: the angle opens as the screen gets narrower
    const fov = (aspect) => clamp((2 * Math.atan(Math.tan(0.34) / aspect) * 180) / Math.PI, 50, 78);

    // ───────────── the road, the pavements, the ground ─────────────
    const roadMap = texture(256, 256, (c, w, h) => {
        c.fillStyle = '#5a5e66';
        c.fillRect(0, 0, w, h);
        for (let i = 0; i < 700; i++) {
            c.fillStyle = Math.random() < 0.5 ? 'rgba(255,255,255,.05)' : 'rgba(0,0,0,.09)';
            c.fillRect(Math.random() * w, Math.random() * h, 2, 2);
        }
        c.fillStyle = '#f3f2ea';
        [0.361, 0.639].forEach((u) => c.fillRect(u * w - 3, 0, 6, 100));
        for (let i = 0; i < 8; i++) {
            c.fillStyle = i % 2 ? '#f2f2ee' : '#16161a';
            c.fillRect(0, i * 32, 10, 32);
            c.fillRect(w - 10, i * 32, 10, 32);
        }
    }, true);
    roadMap.repeat.set(1, ROAD_L / TILE);
    const roadGrain = bumps(256, (c, size) => {
        c.fillStyle = '#808080';
        c.fillRect(0, 0, size, size);
        for (let i = 0; i < 9000; i++) {
            const shade = Math.floor(Math.random() * 255);
            c.fillStyle = `rgb(${shade},${shade},${shade})`;
            c.fillRect(Math.random() * size, Math.random() * size, 1 + Math.random(), 1 + Math.random());
        }
    });
    roadGrain.repeat.copy(roadMap.repeat);
    // wet asphalt: a little see-through, with the street mirrored underneath (the mirror is dropped on a slow phone)
    const roadMaterial = standard(0xffffff, { map: roadMap, normalMap: roadGrain, roughness: 0.6, envMapIntensity: 0.3, transparent: true, opacity: 0.94 });
    roadMaterial.normalScale.set(0.22, 0.22);
    const road = mesh(new PlaneGeometry(ROAD_W, ROAD_L), roadMaterial, 0, 0.012, -ROAD_L / 2 + 14);
    road.rotation.x = -Math.PI / 2;
    const mirror = new Reflector(new PlaneGeometry(ROAD_W, ROAD_L), { textureWidth: 512, textureHeight: 512, clipBias: 0.003, color: 0x6a7078 });
    mirror.rotation.x = -Math.PI / 2;
    mirror.position.set(0, 0, road.position.z);
    scene.add(road, mirror);
    const walkMaterial = lambert(0xe2d8c2);
    [-1, 1].forEach((side) => scene.add(mesh(new BoxGeometry(2.6, 0.22, ROAD_L), walkMaterial, side * (ROAD_W / 2 + 1.3), 0.11, road.position.z)));
    const ground = mesh(new PlaneGeometry(90, ROAD_L), lambert(0x8d8a7c), 0, -0.03, road.position.z);
    ground.rotation.x = -Math.PI / 2;
    scene.add(ground);

    // ───────────── apartment blocks, shop fronts, hanging signs ─────────────
    const WALLS = ['#e3caa0', '#d8b88c', '#ead9ba', '#cfa57a', '#d6a88e', 'brick', '#dcc7a2', 'brick'];
    const wallMaterials = WALLS.map((wall, i) => lambert(0xffffff, { map: texture(256, 256, (c, w, h) => drawFacade(c, w, h, wall, i + 1), true) }));
    const SHOPS = [
        ['سوبر ماركت', '#1f7a3d'], ['صيدلية', '#12845a'], ['قهوة بلدي', '#7a4a1f'], ['عصير قصب', '#3f9a2e'], ['مكوجي', '#2a5ea8'],
        ['موبايلات', '#7a2aa8'], ['بقالة', '#b02a4a'], ['حلاق', '#1d6f8a'], ['مكتبة', '#a8612a'], ['خضار وفاكهة', '#2e8a4f'],
    ];
    const drawShops = (c, w, h, k) => {
        c.fillStyle = '#cbbda3';
        c.fillRect(0, 0, w, h);
        for (let j = 0; j < 2; j++) {
            // the restaurant's own front on two of the five textures
            const own = j === 0 && k % 2 === 0;
            const [name, colour] = own ? [brand, accentCss] : SHOPS[(k * 2 + j) % SHOPS.length];
            const x = j * 256;
            c.fillStyle = colour;
            c.fillRect(x + 8, 6, 240, 52);
            c.fillStyle = own ? onAccent : '#fff';
            c.textAlign = 'center';
            c.textBaseline = 'middle';
            c.direction = 'rtl';
            fitText(c, name, x + 128, 33, 220, 32);
            for (let i = 0; i < 10; i++) {
                c.fillStyle = i % 2 ? '#fff' : colour;
                c.beginPath();
                c.moveTo(x + 8 + i * 24, 58);
                c.lineTo(x + 32 + i * 24, 58);
                c.lineTo(x + 30 + i * 24, 80);
                c.lineTo(x + 6 + i * 24, 80);
                c.fill();
            }
            if (!own && (k + j) % 3 === 0) {
                // closed: a roller shutter
                c.fillStyle = '#8b9096';
                c.fillRect(x + 20, 82, 216, 78);
                c.fillStyle = 'rgba(0,0,0,.22)';
                for (let y = 86; y < 160; y += 7) {
                    c.fillRect(x + 20, y, 216, 2);
                }
            } else {
                c.fillStyle = '#2f3d46';
                c.fillRect(x + 20, 82, 216, 78);
                c.fillStyle = 'rgba(160,210,230,.25)';
                c.fillRect(x + 26, 88, 120, 66);
                c.fillStyle = '#1d262c';
                c.fillRect(x + 160, 88, 70, 72);
                c.fillStyle = '#e8c15a';
                c.fillRect(x + 222, 122, 5, 5);
                const goods = ['#e04b4b', '#f0c23a', '#49a36b', '#f4f1e8'];
                for (let i = 0; i < 7; i++) {
                    c.fillStyle = goods[(i + k) % 4];
                    c.fillRect(x + 32 + i * 16, 128 - (i % 3) * 6, 11, 26 + (i % 3) * 6);
                }
            }
        }
    };
    const shopMaps = [0, 1, 2, 3, 4].map((k) => stage.branded(512, 160, (c, w, h) => drawShops(c, w, h, k)));
    const shopMaterials = shopMaps.map((map) => lambert(0xffffff, { map }));

    /** One of the restaurant's own signs: its logo, a picture, a line or two. */
    const own = (title, lines, icon, filled) => (c, w, h) => {
        const ink = filled ? onAccent : accentCss;
        c.fillStyle = filled ? accentCss : '#ffffff';
        c.fillRect(0, 0, w, h);
        c.strokeStyle = ink;
        c.lineWidth = 8;
        c.strokeRect(10, 10, w - 20, h - 20);
        drawLogo(c, w / 2, 86, 54);
        c.drawImage(sprite(icon), w / 2 - 62, 150, 124, 124);
        c.fillStyle = ink;
        c.textAlign = 'center';
        c.textBaseline = 'middle';
        c.direction = 'rtl';
        fitText(c, title, w / 2, 350, w - 44, 58, 900);
        lines.forEach((line, i) => fitText(c, line, w / 2, 440 + i * 70, w - 50, 42));
        fitText(c, brand, w / 2, 570, w - 50, 36, 900);
    };
    const signMaps = [
        (c, w, h) => {
            c.fillStyle = accentCss;
            c.fillRect(0, 0, w, h);
            drawLogo(c, w / 2, 150, 96);
            c.fillStyle = onAccent;
            c.textAlign = 'center';
            c.textBaseline = 'middle';
            c.direction = 'rtl';
            fitText(c, brand, w / 2, 330, w - 30, 60, 900);
            fitText(c, 'العب واكسب', w / 2, 470, w - 40, 46);
            c.drawImage(sprite('🎁'), w / 2 - 50, 520, 100, 100);
        },
        (c, w, h) => {
            c.fillStyle = '#ffffff';
            c.fillRect(0, 0, w, h);
            c.fillStyle = accentCss;
            c.fillRect(0, 0, w, 26);
            c.fillRect(0, h - 26, w, 26);
            drawLogo(c, w / 2, 140, 90);
            c.strokeStyle = accentCss;
            c.lineWidth = 6;
            c.beginPath();
            c.arc(w / 2, 140, 92, 0, Math.PI * 2);
            c.stroke();
            c.textAlign = 'center';
            c.textBaseline = 'middle';
            c.direction = 'rtl';
            fitText(c, brand, w / 2, 310, w - 30, 56, 900);
            c.fillStyle = '#333';
            fitText(c, 'اطلب أونلاين', w / 2, 400, w - 40, 42);
            c.drawImage(sprite(cafe ? '☕' : '🍔'), w / 2 - 60, 460, 120, 120);
        },
        // until the platform's own advertising is chosen, every hanging sign is the restaurant's
        own('توصيل لحد البيت', ['اطلب دلوقتي'], '🛵', true),
        own('جديد عندنا', ['تعالى جرّب'], cafe ? '🧁' : '🍕', false),
        own('عروض كل يوم', ['على المنيو'], '🏷️', true),
    ].map((draw) => stage.branded(256, 640, draw));
    const signMaterials = signMaps.map((map) => new MeshBasicMaterial({ map, side: DoubleSide, toneMapped: false }));
    const B_SPACE = 12;
    const B_COUNT = 10;
    const B_X = ROAD_W / 2 + 2.6;
    const signGeometry = new PlaneGeometry(1.7, 4.25);
    const shopGeometry = new BoxGeometry(0.5, 3.3, 1).translate(0, 1.65, 0);
    const dishGeometry = new SphereGeometry(0.7, 12, 5, 0, Math.PI * 2, 0, Math.PI / 2.4);
    const dishMaterial = lambert(0xe9e7df, { side: DoubleSide });
    const tankGeometry = new CylinderGeometry(0.55, 0.55, 1.1, 10);
    const tankMaterial = lambert(0x4a6fa8);
    const buildings = [];
    const dress = (b) => {
        const floors = 3 + Math.floor(Math.random() * 6);
        const height = 3.3 + floors * 3.2;
        const length = B_SPACE - between(0.5, 1.8);
        const uv = b.block.geometry.attributes.uv;
        for (let i = 0; i < uv.count; i++) {
            uv.setXY(i, (b.uv[i * 2] * length) / 5.6, (b.uv[i * 2 + 1] * (height - 3.3)) / 6.4);
        }
        uv.needsUpdate = true;
        b.block.scale.set(7, height - 3.3, length);
        b.block.material = pick(wallMaterials);
        b.shop.scale.z = length;
        b.base.scale.z = length;
        b.shop.material = pick(shopMaterials);
        b.sign.visible = Math.random() < 0.8;
        b.sign.material = pick(signMaterials);
        b.sign.position.y = between(5.9, Math.min(8.5, height - 2.4));
        b.dish.position.set(b.side * (B_X + between(1, 4)), height + 0.25, between(-3, 3));
        b.dish.rotation.set(-1.9 + between(-0.2, 0.2), between(-0.6, 0.6), 0);
        b.tank.position.set(b.side * (B_X + between(2, 5.5)), height + 0.55, between(-4, 4));
        b.tank.visible = Math.random() < 0.6;
    };
    [-1, 1].forEach((side) => {
        for (let i = 0; i < B_COUNT; i++) {
            const group = new Group();
            const geometry = new BoxGeometry(1, 1, 1).translate(0, 0.5, 0);
            const b = {
                group, side,
                block: mesh(geometry, wallMaterials[0], side * (B_X + 3.5), 3.3, 0),
                base: mesh(new BoxGeometry(7, 3.3, 1).translate(0, 1.65, 0), walkMaterial, side * (B_X + 3.5), 0, 0),
                shop: mesh(shopGeometry, shopMaterials[0], side * (B_X + 0.05), 0, 0),
                sign: mesh(signGeometry, signMaterials[0], side * (ROAD_W / 2 + 1.65), 6, 3.2),
                dish: mesh(dishGeometry, dishMaterial),
                tank: mesh(tankGeometry, tankMaterial),
                uv: Array.from(geometry.attributes.uv.array),
            };
            group.add(b.block, b.base, b.shop, b.sign, b.dish, b.tank);
            group.position.z = 14 - i * B_SPACE - (side > 0 ? 5 : 0);
            scene.add(group);
            dress(b);
            buildings.push(b);
        }
    });
    // ───────────── minarets far behind, palms on the pavement ─────────────
    const stone = lambert(0xf0e2c2);
    const minarets = [-1, 1].map((side, i) => {
        const group = new Group();
        group.add(
            mesh(new CylinderGeometry(0.9, 1.2, 30, 10), stone, 0, 15, 0), mesh(new CylinderGeometry(1.7, 1.5, 0.5, 12), stone, 0, 21, 0),
            mesh(new CylinderGeometry(1.5, 1.3, 0.5, 12), stone, 0, 27, 0), mesh(new ConeGeometry(1, 4.5, 10), stone, 0, 32.2, 0),
            mesh(new SphereGeometry(0.35, 8, 6), lambert(0xe2a019), 0, 34.8, 0),
        );
        group.position.set(side * 17.5, 0, -40 - i * 110);
        scene.add(group);

        return group;
    });
    const P_COUNT = 9;
    const P_SPACE = 13.3;
    const leaves = (() => {
        const parts = [];
        for (let layer = 0; layer < 2; layer++) {
            for (let i = 0; i < 7; i++) {
                const length = layer ? 1.45 : 2.05;
                const leaf = new ConeGeometry(0.24, length, 4, 1);
                leaf.scale(1, 1, 0.28);
                leaf.translate(0, length / 2, 0);
                leaf.rotateZ(layer ? -0.75 : -1.28);
                leaf.rotateY((i * Math.PI * 2) / 7 + layer * 0.45);
                parts.push(leaf);
            }
        }

        return mergeGeometries(parts).translate(0, 3.5, 0);
    })();
    const trunks = new InstancedMesh(new CylinderGeometry(0.11, 0.17, 3.6, 6).translate(0, 1.8, 0), lambert(0x9a7a52), P_COUNT * 2);
    const crowns = new InstancedMesh(leaves, lambert(0x35b45e), P_COUNT * 2);
    trunks.frustumCulled = crowns.frustumCulled = false;
    scene.add(trunks, crowns);
    const palms = [];
    [-1, 1].forEach((side) => {
        for (let i = 0; i < P_COUNT; i++) {
            palms.push({ x: side * (ROAD_W / 2 + 0.75), z: 10 - i * P_SPACE - (side > 0 ? 6 : 0), turn: Math.random() * 6, scale: between(0.85, 1.15) });
        }
    });
    const dummy = new Object3D();

    // ───────────── street lamps: posts, bulbs and the cone of light under each, all drawn in three batches ─────────────
    const L_COUNT = 7;
    const L_SPACE = 17;
    const post = mergeGeometries([
        new CylinderGeometry(0.055, 0.08, 4.3, 8).translate(0, 2.15, 0),
        new BoxGeometry(1.0, 0.07, 0.07).translate(-0.47, 4.28, 0),
        new BoxGeometry(0.34, 0.08, 0.2).translate(-0.9, 4.22, 0),
    ]);
    const posts = new InstancedMesh(post, standard(0x3a3f47, { metalness: 0.7, roughness: 0.45 }), L_COUNT * 2);
    const bulbMaterial = new MeshBasicMaterial({ color: 0x555555, toneMapped: false });
    const bulbs = new InstancedMesh(new SphereGeometry(0.11, 10, 8), bulbMaterial, L_COUNT * 2);
    const coneMaterial = beam(0xffd9a0, 0);
    const cones = new InstancedMesh(new ConeGeometry(1.25, 4.1, 18, 1, true).translate(0, -2.05, 0), coneMaterial, L_COUNT * 2);
    posts.frustumCulled = bulbs.frustumCulled = cones.frustumCulled = false;
    scene.add(posts, bulbs, cones);
    const lamps = [];
    [-1, 1].forEach((side) => {
        for (let i = 0; i < L_COUNT; i++) {
            lamps.push({ side, z: 6 - i * L_SPACE - (side > 0 ? L_SPACE / 2 : 0) });
        }
    });
    // the two lamps nearest ahead light the road and the runner for real
    const glows = [0, 1].map(() => {
        const light = new PointLight(0xffd09a, 0, 17, 1.8);
        scene.add(light);

        return light;
    });
    const BULB = [new Color(0x555555), new Color(0xfff0c8)];
    let evening = -1;
    /** 0 by day → 1 at night: the sky, the sun, the lamps and the grade follow. */
    const dusk = (to) => {
        const n = Math.round(to * 50) / 50;
        if (n === evening) {
            return;
        }
        evening = n;
        n < 0.5 ? sky.lerpColors(SKY[0], SKY[1], n * 2) : sky.lerpColors(SKY[1], SKY[2], n * 2 - 1);
        scene.fog.color.copy(sky);
        air.intensity = lerp(1.7, 0.8, n);
        sun.intensity = lerp(1.7, 0.3, n);
        sun.color.lerpColors(SUN[0], SUN[1], Math.min(1, n * 2));
        const lit = clamp(n * 2 - 0.5, 0, 1);
        bulbMaterial.color.lerpColors(BULB[0], BULB[1], lit);
        coneMaterial.opacity = stage.quality.high ? lit * 0.07 : 0;
        glows.forEach((light) => { light.intensity = lit * 38; });
        roadMaterial.envMapIntensity = lerp(0.35, 0.08, n);
        stage.grade(`saturate(${(1.08 - n * 0.04).toFixed(2)}) contrast(${(1.03 + n * 0.04).toFixed(2)})`, lerp(1, 1.2, n));
    };
    const scroll = (by) => {
        roadMap.offset.y = (roadMap.offset.y + by / TILE) % 1;
        roadGrain.offset.y = roadMap.offset.y;
        lamps.forEach((lamp, i) => {
            lamp.z += by;
            if (lamp.z > 16) {
                lamp.z -= L_COUNT * L_SPACE;
            }
            const x = lamp.side * (ROAD_W / 2 + 0.42);
            dummy.position.set(x, 0.2, lamp.z);
            dummy.rotation.set(0, lamp.side > 0 ? 0 : Math.PI, 0);
            dummy.scale.setScalar(1);
            dummy.updateMatrix();
            posts.setMatrixAt(i, dummy.matrix);
            dummy.position.set(x - lamp.side * 0.9, 4.36, lamp.z);
            dummy.updateMatrix();
            bulbs.setMatrixAt(i, dummy.matrix);
            cones.setMatrixAt(i, dummy.matrix);
        });
        posts.instanceMatrix.needsUpdate = bulbs.instanceMatrix.needsUpdate = cones.instanceMatrix.needsUpdate = true;
        [...lamps].sort((a, b) => Math.abs(a.z + 7) - Math.abs(b.z + 7)).slice(0, 2).forEach((lamp, i) => glows[i].position.set(lamp.side * (ROAD_W / 2 - 0.5), 4.1, lamp.z));
        buildings.forEach((b) => {
            b.group.position.z += by;
            if (b.group.position.z > 20) {
                b.group.position.z -= B_SPACE * B_COUNT;
                dress(b);
            }
        });
        minarets.forEach((m) => {
            m.position.z += by;
            if (m.position.z > 30) {
                m.position.z -= 220;
            }
        });
        palms.forEach((p, i) => {
            p.z += by;
            if (p.z > 16) {
                p.z -= P_COUNT * P_SPACE;
            }
            dummy.position.set(p.x, 0.2, p.z);
            dummy.rotation.set(0, p.turn, 0);
            dummy.scale.setScalar(p.scale);
            dummy.updateMatrix();
            trunks.setMatrixAt(i, dummy.matrix);
            crowns.setMatrixAt(i, dummy.matrix);
        });
        trunks.instanceMatrix.needsUpdate = crowns.instanceMatrix.needsUpdate = true;
    };

    // ───────────── the delivery runner, seen from behind ─────────────
    const runner = new Group();
    const limbs = (() => {
        const skin = lambert(0xe3ac7f);
        const shirt = lambert(0xf4f4f5);
        const trousers = lambert(0x1f2937);
        const colour = lambert(accent);
        const legs = [-1, 1].map((side) => {
            const hip = new Group();
            hip.position.set(side * 0.13, 0.8, 0);
            hip.add(mesh(new BoxGeometry(0.18, 0.74, 0.2).translate(0, -0.37, 0), trousers), mesh(new BoxGeometry(0.2, 0.12, 0.36).translate(0, -0.74, -0.07), lambert(0xffffff)));
            runner.add(hip);

            return hip;
        });
        const arms = [-1, 1].map((side) => {
            const shoulder = new Group();
            shoulder.position.set(side * 0.34, 1.4, 0);
            shoulder.add(mesh(new BoxGeometry(0.13, 0.52, 0.15).translate(0, -0.26, 0), shirt), mesh(new SphereGeometry(0.085, 10, 8).translate(0, -0.56, 0), skin));
            runner.add(shoulder);

            return shoulder;
        });
        const body = new Group();
        body.add(
            mesh(new BoxGeometry(0.52, 0.64, 0.28), shirt, 0, 1.12, 0),
            // the delivery box on the back, in the restaurant's colour with its logo
            mesh(new BoxGeometry(0.6, 0.6, 0.4), colour, 0, 1.16, 0.32),
            mesh(new BoxGeometry(0.62, 0.05, 0.42), lambert(accent.clone().multiplyScalar(0.72)), 0, 1.36, 0.32),
            mesh(new PlaneGeometry(0.36, 0.36), new MeshBasicMaterial({ map: logoMap, transparent: true }), 0, 1.12, 0.525),
            mesh(new SphereGeometry(0.19, 16, 12), skin, 0, 1.66, 0),
            mesh(new CylinderGeometry(0.195, 0.195, 0.1, 16), lambert(0x3b2a20), 0, 1.63, 0),
            mesh(new SphereGeometry(0.205, 16, 8, 0, Math.PI * 2, 0, Math.PI / 2), colour, 0, 1.68, 0),
            mesh(new BoxGeometry(0.24, 0.03, 0.18), colour, 0, 1.7, -0.25),
        );
        runner.add(body);

        return { legs, arms, body };
    })();
    scene.add(runner);
    const shadow = mesh(new CircleGeometry(0.5, 20), new MeshBasicMaterial({ color: 0x000000, transparent: true, opacity: 0.28, depthWrite: false }), 0, 0.02, 0);
    shadow.rotation.x = -Math.PI / 2;
    scene.add(shadow);

    // ───────────── what is on the road ─────────────
    const wheelGeometry = new CylinderGeometry(0.24, 0.24, 0.16, 12).rotateZ(Math.PI / 2);
    const wheelMaterial = lambert(0x1d1d1d);
    const glass = standard(0x18222c, { metalness: 0.9, roughness: 0.08 });
    const tail = lambert(0xd92b2b, { emissive: 0x5a0808 });
    const wheels = (group, x, zs) => zs.forEach((z) => [-x, x].forEach((wx) => group.add(mesh(wheelGeometry, wheelMaterial, wx, 0.24, z))));
    const stripes = texture(128, 32, (c, w, h) => {
        for (let i = 0; i < 4; i++) {
            c.fillStyle = i % 2 ? '#ffffff' : '#e3202b';
            c.fillRect(i * 32, 0, 32, h);
        }
    });
    const lowSign = texture(256, 84, (c, w, h) => {
        c.fillStyle = '#ffd21f';
        c.fillRect(0, 0, w, h);
        c.fillStyle = '#1b1b1b';
        for (let i = -2; i < 12; i++) {
            c.beginPath();
            c.moveTo(i * 32, h);
            c.lineTo(i * 32 + 16, h);
            c.lineTo(i * 32 + 16 + 20, h - 20);
            c.lineTo(i * 32 + 20, h - 20);
            c.fill();
        }
        c.fillRect(0, 0, w, 8);
        c.textAlign = 'center';
        c.textBaseline = 'middle';
        c.font = '900 44px sans-serif';
        c.fillText('▼  ▼  ▼', w / 2, 36);
    });
    const MAKE = {
        car() {
            const group = new Group();
            const paint = standard(pick([0xc0392b, 0x2a6fb8, 0x8e9399, 0x1f8a55, 0x2b2f36, 0xd9d4c8]), { metalness: 0.55, roughness: 0.3 });
            group.add(
                part(paint, 0, 0.55, 0, 1.3, 0.5, 2.5), part(glass, 0, 1.0, 0.05, 1.12, 0.42, 1.3), part(paint, 0, 1.23, 0.05, 1.16, 0.06, 1.34),
                part(tail, -0.45, 0.62, 1.26, 0.26, 0.14, 0.04), part(tail, 0.45, 0.62, 1.26, 0.26, 0.14, 0.04), part(wheelMaterial, 0, 0.36, 1.27, 1.2, 0.1, 0.06),
            );
            wheels(group, 0.62, [-0.8, 0.8]);

            return group;
        },
        taxi() {
            // a Cairo taxi: white with the black chequered band
            const group = new Group();
            const white = standard(0xf4f4f0, { metalness: 0.35, roughness: 0.35 });
            group.add(
                part(white, 0, 0.55, 0, 1.3, 0.5, 2.5), part(lambert(0x161616), 0, 0.56, 0, 1.32, 0.12, 2.52), part(glass, 0, 1.0, 0.05, 1.12, 0.42, 1.3),
                part(white, 0, 1.23, 0.05, 1.16, 0.06, 1.34), part(lambert(0xf2c21a, { emissive: 0x6a5200 }), 0, 1.34, 0.05, 0.42, 0.14, 0.16),
                part(tail, -0.45, 0.72, 1.26, 0.26, 0.12, 0.04), part(tail, 0.45, 0.72, 1.26, 0.26, 0.12, 0.04),
            );
            wheels(group, 0.62, [-0.8, 0.8]);

            return group;
        },
        bus() {
            // a microbus
            const group = new Group();
            const white = standard(0xf1f1ec, { metalness: 0.35, roughness: 0.38 });
            group.add(
                part(white, 0, 1.0, 0, 1.38, 1.4, 2.9), part(lambert(0x1f6fb5), 0, 0.82, 0, 1.4, 0.16, 2.92), part(glass, 0, 1.32, 0, 1.4, 0.4, 2.5),
                part(glass, 0, 1.3, 1.46, 1.1, 0.42, 0.04), part(tail, -0.52, 0.62, 1.46, 0.2, 0.2, 0.04), part(tail, 0.52, 0.62, 1.46, 0.2, 0.2, 0.04),
            );
            wheels(group, 0.66, [-0.95, 0.95]);

            return group;
        },
        tuk() {
            const group = new Group();
            const black = lambert(0x1b1b1b);
            const yellow = lambert(0xffd21f, { emissive: 0x5a4600 });
            group.add(
                part(black, 0, 0.62, 0, 1.15, 0.7, 1.6), part(yellow, 0, 1.28, 0.12, 1.12, 0.66, 1.2), part(black, 0, 1.66, 0.08, 1.2, 0.1, 1.4),
                part(black, 0, 1.32, 0.73, 0.8, 0.36, 0.04), part(tail, -0.42, 0.7, 0.81, 0.16, 0.1, 0.04), part(tail, 0.42, 0.7, 0.81, 0.16, 0.1, 0.04),
            );
            group.add(mesh(wheelGeometry, wheelMaterial, -0.5, 0.24, 0.45), mesh(wheelGeometry, wheelMaterial, 0.5, 0.24, 0.45), mesh(wheelGeometry, wheelMaterial, 0, 0.24, -0.72));

            return group;
        },
        cones() {
            const group = new Group();
            const orange = lambert(0xff6a13, { emissive: 0x4a1c00 });
            const white = lambert(0xffffff);
            [-0.38, 0.38].forEach((x) => group.add(
                mesh(new ConeGeometry(0.2, 0.62, 12), orange, x, 0.36, 0), mesh(new CylinderGeometry(0.115, 0.15, 0.12, 12), white, x, 0.36, 0),
                part(orange, x, 0.03, 0, 0.46, 0.06, 0.46),
            ));

            return group;
        },
        barrier() {
            const group = new Group();
            const leg = lambert(0x8a8f96);
            group.add(
                mesh(new BoxGeometry(1.35, 0.26, 0.08), new MeshBasicMaterial({ map: stripes }), 0, 0.5, 0),
                part(leg, -0.55, 0.25, 0, 0.07, 0.5, 0.07), part(leg, 0.55, 0.25, 0, 0.07, 0.5, 0.07), part(leg, -0.55, 0.03, 0, 0.1, 0.06, 0.5), part(leg, 0.55, 0.03, 0, 0.1, 0.06, 0.5),
            );

            return group;
        },
        gate() {
            // a scaffold gate across the lane: too low to run under, too high to jump
            const group = new Group();
            const pole = lambert(0x8a8f96);
            group.add(
                part(pole, -0.66, 1.0, 0, 0.08, 2.0, 0.08), part(pole, 0.66, 1.0, 0, 0.08, 2.0, 0.08), part(pole, -0.66, 0.03, 0, 0.14, 0.06, 0.6), part(pole, 0.66, 0.03, 0, 0.14, 0.06, 0.6),
                mesh(new BoxGeometry(1.5, 0.5, 0.1), new MeshBasicMaterial({ map: lowSign }), 0, 1.42, 0),
                part(pole, 0, 1.98, 0, 1.4, 0.08, 0.08),
            );

            return group;
        },
        customer() {
            // someone waiting for the order, waving, a star over the head
            const group = new Group();
            const skin = lambert(0xe3ac7f);
            const shirt = lambert(pick([0x2a6fb8, 0x8e44ad, 0x1f8a55, 0xd35400]));
            const dark = lambert(0x2b2f36);
            const eye = new MeshBasicMaterial({ color: 0x1b1b1b });
            const arm = new Group();
            arm.position.set(0.33, 1.38, 0);
            arm.add(mesh(new BoxGeometry(0.13, 0.55, 0.14).translate(0, 0.27, 0), shirt), mesh(new SphereGeometry(0.085, 10, 8).translate(0, 0.6, 0), skin));
            const star = model('⭐');
            star.position.y = 2.45;
            star.scale.setScalar(0.55);
            group.add(
                part(dark, -0.13, 0.4, 0, 0.18, 0.8, 0.2), part(dark, 0.13, 0.4, 0, 0.18, 0.8, 0.2), part(shirt, 0, 1.12, 0, 0.52, 0.64, 0.28), part(shirt, -0.33, 1.12, 0, 0.13, 0.55, 0.14),
                mesh(new SphereGeometry(0.2, 16, 12), skin, 0, 1.66, 0), mesh(new SphereGeometry(0.205, 16, 8, 0, Math.PI * 2, 0, Math.PI / 2.2), dark, 0, 1.68, -0.02),
                mesh(new SphereGeometry(0.028, 8, 6), eye, -0.075, 1.68, 0.185), mesh(new SphereGeometry(0.028, 8, 6), eye, 0.075, 1.68, 0.185),
                arm, star,
            );
            group.userData = { arm, star };

            return group;
        },
        hole() {
            // an open manhole, its cover beside it
            const group = new Group();
            const dark = mesh(new CircleGeometry(0.52, 24), new MeshBasicMaterial({ color: 0x0c0c0e }), 0, 0.025, 0);
            const rim = mesh(new RingGeometry(0.52, 0.64, 24), lambert(0x8f9499), 0, 0.03, 0);
            const cover = mesh(new CylinderGeometry(0.5, 0.5, 0.06, 20), lambert(0x6c7177), 0.55, 0.22, -0.5);
            dark.rotation.x = rim.rotation.x = -Math.PI / 2;
            cover.rotation.set(0.9, 0, 0.5);
            group.add(dark, rim, cover);

            return group;
        },
    };
    const props = models(scene);
    const DEPTH = { car: 1.55, taxi: 1.55, bus: 1.75, tuk: 1.15, gate: 0.55 };
    const pool = {};
    let things = [];
    const put = (thing) => {
        const key = thing.model ?? thing.char;
        const object = thing.model ? (pool[key]?.pop() ?? MAKE[thing.model]()) : props.take(thing.char);
        object.visible = true;
        object.position.set(LANES[thing.lane], thing.model ? 0 : 1.05, SPAWN_Z);
        object.rotation.set(0, 0, 0);
        if (thing.model) {
            scene.add(object);
        } else {
            object.scale.setScalar(0.95);
        }
        things.push({ ...thing, key, object, z: SPAWN_Z, phase: Math.random() * 6 });
    };
    const drop = (thing) => {
        if (thing.model) {
            scene.remove(thing.object);
            (pool[thing.key] ??= []).push(thing.object);
        } else {
            props.give(thing.object);
        }
    };

    return ({ ctx, view, state, add, hurt, heal, float }) => {
        things.forEach(drop);
        evening = -1;
        const clock = new Date();
        const hour = clock.getHours() + clock.getMinutes() / 60;
        // 0 by day, 1 from the blue hour on: it turns between 16:30 and 18:30, and back between 5:00 and 6:30
        const light = hour < 12 ? 1 - smooth(clamp((hour - 5) / 1.5, 0, 1)) : smooth(clamp((hour - 16.5) / 2, 0, 1));
        // the sprint: the finger holding its button, what is left of its energy, and 0 → 1 as it takes hold
        let sprintBy = null;
        let dashing = false;
        let energy = 1;
        let boost = 0;
        const button = () => ({ x: view.w - 56, y: view.h - 66, r: 34 });
        things = [];
        let lane = 1;
        let x = 0;
        let jump = 0;
        let safe = 0;
        let rowIn = 0.8;
        let travelled = 0;
        let lastBlocked = 0;
        let heartIn = 15;
        let gesture = null;
        let stride = 0;
        let slide = 0;
        // falling into a manhole (the road stops while the runner is in it); knocked back by a car or the gate
        let fall = 0;
        let fallZ = 0;
        let stumble = 0;
        const speed = () => lerp(13, 22, state.level) + state.extra * 6;
        const height = () => (jump > 0 ? Math.sin((Math.PI * (JUMP - jump)) / JUMP) * 1.35 : 0);
        const move = (by) => {
            lane = clamp(lane + by, 0, 2);
        };
        const hop = () => {
            if (jump <= 0 && fall <= 0) {
                jump = JUMP;
                slide = 0;
                tone(420, 0.12, 'sine', 0.06);
            }
        };
        const duck = () => {
            if (slide <= 0 && fall <= 0) {
                slide = SLIDE;
                jump = 0;
                tone(240, 0.14, 'sine', 0.06);
            }
        };
        const row = () => {
            // never three lanes closed, and after two closed lanes the next row closes one at most
            const blocked = lastBlocked < 2 && Math.random() < lerp(0.15, 0.5, state.level) ? 2 : 1;
            lastBlocked = blocked;
            [0, 1, 2].sort(() => Math.random() - 0.5).forEach((l, i) => {
                if (i < blocked) {
                    const roll = Math.random();
                    if (roll < 0.36) {
                        put({ kind: 'car', model: pick(['car', 'car', 'taxi', 'bus', 'tuk']), lane: l });
                    } else if (roll < 0.8 || state.time < 4) {
                        put({ kind: 'low', model: roll < 0.52 ? 'cones' : roll < 0.66 ? 'barrier' : 'hole', lane: l });
                    } else {
                        put({ kind: 'high', model: 'gate', lane: l });
                    }
                } else if (state.mode === 'score' && state.hearts < 3 && heartIn <= 0) {
                    heartIn = 15;
                    put({ kind: 'heart', char: heart, lane: l });
                } else if (Math.random() < 0.6) {
                    const roll = Math.random();
                    // one in ten is worth 5: a star, or a customer waiting for the order
                    put(roll < 0.05 ? { kind: 'gold', model: 'customer', points: 5, lane: l } : roll < 0.1 ? { kind: 'gold', char: gold, points: 5, lane: l } : { kind: 'good', char: pick(food), points: 2, lane: l });
                }
            });
        };

        return {
            overlay: true,
            pointer(type, px, py, id) {
                const b = button();
                if (type === 'down' && sprintBy === null && Math.hypot(px - b.x, py - b.y) < b.r + 12) {
                    sprintBy = id;

                    return;
                }
                if (id === sprintBy) {
                    // the other thumb keeps steering while this one holds the button
                    if (type === 'up') {
                        sprintBy = null;
                    }

                    return;
                }
                if (type === 'down') {
                    gesture = { id, x: px, y: py, done: false };
                } else if (gesture && gesture.id !== id) {
                    return;
                } else if (gesture && !gesture.done) {
                    const dx = px - gesture.x;
                    const dy = py - gesture.y;
                    if (Math.abs(dx) > 26 && Math.abs(dx) > Math.abs(dy)) {
                        gesture.done = true;
                        move(dx > 0 ? 1 : -1);
                    } else if (Math.abs(dy) > 26) {
                        gesture.done = true;
                        dy < 0 ? hop() : duck();
                    } else if (type === 'up') {
                        // a tap: the side of the screen picks the lane, the middle jumps
                        px < view.w / 3 ? move(-1) : px > (view.w * 2) / 3 ? move(1) : hop();
                    }
                }
                if (type === 'up') {
                    gesture = null;
                }
            },
            key(code) {
                code === 'ArrowLeft' ? move(-1) : code === 'ArrowRight' ? move(1) : code === 'ArrowDown' ? duck() : hop();
            },
            /** A finger the phone took away (a call, a gesture of the system). */
            release(id) {
                if (id === sprintBy) {
                    sprintBy = null;
                }
                if (gesture?.id === id) {
                    gesture = null;
                }
            },
            update(dt) {
                if (!dashing && sprintBy !== null && energy > 0.2 && fall <= 0) {
                    dashing = true;
                    tone(620, 0.16, 'triangle', 0.06);
                    float('×2', button().x, button().y - 52, '#FFD54A');
                } else if (dashing && (sprintBy === null || energy <= 0 || fall > 0)) {
                    // out of energy: the button has to be pressed again
                    dashing = false;
                    sprintBy = null;
                }
                energy = clamp(energy + (dashing ? -dt / 3 : dt / 6), 0, 1);
                boost += ((dashing ? 1 : 0) - boost) * Math.min(1, dt * 6);
                const pace = 1 + boost * 0.5;
                // the road stands still while the runner is down the manhole
                const by = fall > FALL * 0.35 ? 0 : speed() * pace * dt;
                fall = Math.max(0, fall - dt);
                slide = Math.max(0, slide - dt);
                stumble = Math.max(0, stumble - dt);
                scroll(by);
                stride += by * 0.62;
                x += (LANES[lane] - x) * Math.min(1, dt * 14);
                jump = Math.max(0, jump - dt);
                safe = Math.max(0, safe - dt);
                travelled += dt * 2 * (1 + boost);
                if (travelled >= 1) {
                    travelled -= 1;
                    add(1);
                }
                // rows come as fast as the road does, so a sprint meets them just as far apart
                rowIn -= dt * pace;
                heartIn -= dt;
                if (rowIn <= 0) {
                    rowIn = lerp(0.95, 0.56, state.level) / (1 + state.extra * 0.25);
                    row();
                }
                const up = height();
                for (let i = things.length - 1; i >= 0; i--) {
                    const thing = things[i];
                    thing.z += by;
                    if (thing.kick) {
                        // knocked off the road
                        thing.kick.y += thing.kick.up * dt;
                        thing.kick.up -= 14 * dt;
                        thing.kick.turn += dt * 9;
                    }
                    if (thing.z > 9) {
                        drop(thing);
                        things.splice(i, 1);
                        continue;
                    }
                    const reach = DEPTH[thing.model] ?? 0.85;
                    if (thing.hit || thing.lane !== lane || thing.z < -reach || thing.z > reach) {
                        continue;
                    }
                    const [sx, sy] = stage.onScreen(camera, LANES[lane], 2.1 + up, 0);
                    if (thing.kind === 'good' || thing.kind === 'gold') {
                        drop(thing);
                        things.splice(i, 1);
                        state.combo += 1;
                        add(thing.points, sx, sy, thing.kind);
                    } else if (thing.kind === 'heart') {
                        drop(thing);
                        things.splice(i, 1);
                        heal(sx, sy);
                    } else if (safe <= 0 && (thing.kind === 'car' || (thing.kind === 'low' && up < 0.45) || (thing.kind === 'high' && slide <= 0))) {
                        thing.hit = true;
                        safe = 1.2;
                        dashing = false;
                        sprintBy = null;
                        hurt(sx, sy);
                        if (thing.model === 'hole') {
                            fall = FALL;
                            fallZ = thing.z;
                            jump = 0;
                            slide = 0;
                        } else if (thing.kind === 'low') {
                            thing.kick = { y: 0, up: 6, turn: 0, side: lane === 0 ? 1 : lane === 2 ? -1 : (Math.random() < 0.5 ? -1 : 1) };
                        } else {
                            stumble = 0.45;
                        }
                    }
                }
            },
            draw() {
                stage.fit(view, camera, fov);
                stage.frame();
                // a sprint opens the view a little
                const wide = fov(camera.aspect) + boost * 7;
                if (Math.abs(camera.fov - wide) > 0.05) {
                    camera.fov = wide;
                    camera.updateProjectionMatrix();
                }
                if (mirror.visible !== stage.quality.high) {
                    // the lamps' cones go with the costly parts
                    evening = -1;
                }
                dusk(light);
                if (mirror.visible !== stage.quality.high) {
                    mirror.visible = stage.quality.high;
                    roadMaterial.transparent = stage.quality.high;
                    roadMaterial.opacity = stage.quality.high ? 0.94 : 1;
                    roadMaterial.needsUpdate = true;
                }
                const up = height();
                // 0 → 1 → 0 through a slide, and through a fall into a manhole
                const low = slide > 0 ? Math.min(1, Math.min(SLIDE - slide, slide) * 7) : 0;
                const down = fall > 0 ? Math.sin((Math.PI * (FALL - fall)) / FALL) : 0;
                const swing = low > 0 || down > 0 ? 0.25 : up > 0 ? 0.55 : Math.sin(stride) * 0.95;
                runner.position.set(x, up - down * 1.7 + (up > 0 || low > 0 ? 0 : Math.abs(Math.cos(stride)) * 0.05), fall > 0 ? fallZ * Math.min(1, down * 2) : 0);
                runner.rotation.z = (LANES[lane] - x) * -0.12;
                // lying back to slide under the gate; thrown back by a car
                runner.rotation.x = low * 1.3 + (stumble > 0 ? (stumble / 0.45) * 0.6 : 0) + (up > 0 ? -0.12 : -0.06) - boost * 0.16;
                runner.scale.setScalar(1 - down * 0.25);
                limbs.legs.forEach((leg, i) => {
                    leg.rotation.x = (i ? 1 : -1) * swing;
                });
                limbs.arms.forEach((arm, i) => {
                    arm.rotation.x = (i ? -1 : 1) * swing * 0.85;
                });
                runner.visible = safe <= 0 || Math.floor(safe * 12) % 2 === 0;
                shadow.position.x = x;
                shadow.scale.setScalar(Math.max(0.01, 1 - up * 0.3 - down));
                things.forEach((thing) => {
                    thing.object.position.z = thing.z;
                    if (thing.kick) {
                        thing.object.position.set(LANES[thing.lane] + thing.kick.side * thing.kick.turn * 0.25, Math.max(0, thing.kick.y), thing.z);
                        thing.object.rotation.set(thing.kick.turn, 0, thing.kick.turn * 0.6);
                    }
                    if (thing.model === 'customer') {
                        thing.object.userData.arm.rotation.z = -0.5 + Math.sin(state.time * 9 + thing.phase) * 0.45;
                        thing.object.userData.star.rotation.y = state.time * 3;
                    }
                    if (!thing.model) {
                        thing.object.position.y = 1.05 + Math.sin(state.time * 4 + thing.phase) * 0.12;
                        thing.object.rotation.y = state.time * 2.4 + thing.phase;
                    }
                });
                camera.position.set(x * 0.62, 3.75, 6.9);
                camera.lookAt(x * 0.42, 1.75, -9.5);
                stage.renderer.render(scene, camera);
                stage.vignette(ctx, view, 0.12 + evening * 0.1);
                // the sprint button: a ring of what is left of its energy
                const b = button();
                ctx.save();
                ctx.globalAlpha = dashing || energy > 0.2 ? 1 : 0.55;
                ctx.fillStyle = dashing ? stage.accentCss : 'rgba(0, 0, 0, .45)';
                ctx.beginPath();
                ctx.arc(b.x, b.y, b.r, 0, Math.PI * 2);
                ctx.fill();
                ctx.lineWidth = 5;
                ctx.strokeStyle = 'rgba(255, 255, 255, .28)';
                ctx.stroke();
                ctx.strokeStyle = '#FFD54A';
                ctx.beginPath();
                ctx.arc(b.x, b.y, b.r, -Math.PI / 2, -Math.PI / 2 + Math.PI * 2 * energy);
                ctx.stroke();
                ctx.font = '28px sans-serif';
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                // for a phone that draws the sign as a plain letter
                ctx.fillStyle = dashing ? stage.onAccent : '#FFD54A';
                ctx.fillText('⚡', b.x, b.y + 2);
                ctx.restore();
            },
        };
    };
}
