/*
 * The desert of «قافلة الوادي», made for a dates shop: a camel carrying two wooden crates with the shop's logo runs a
 * sand trail through a palm farm. Everything is built in code: the camel is one smooth surface drawn along its spine,
 * the palms have feathered fronds and hanging bunches of dates, the dunes roll by behind them.
 *
 * Dates (2 points) fill the crates: a full load is a bonus. A golden date (5 points) doubles every point for six
 * seconds; a jar of water fills the energy of the sprint. Stones, sand heaps and palm logs are jumped; a boulder and
 * a prickly pear have to be steered around. 2 points a second on the trail, like «جري الدليفري», whose road, gestures
 * and sprint these are.
 *
 * A full load ends a level, and the trail goes on into the next one (LEVELS). Level 2 is an oasis: pools and reeds
 * beside the trail, and only the big Medjool dates count; a red Zaghloul one costs two of the load and the combo.
 * Level 3 runs between dunes in a light sandstorm, for dates stuffed with nuts; level 4 is the road of the caravans,
 * faster, for honey and nuts; level 5 is the market, where a gift box takes two of each of the shop's goods. A round is
 * too short for all five: the next one starts in the place the last one reached (`from`, `reached`).
 *
 * The light is one clear morning for the whole round: nothing is mirrored on the trail and no light moves over it.
 */
import {
    BackSide, BoxGeometry, BufferGeometry, CatmullRomCurve3, CircleGeometry, Color, ConeGeometry, CylinderGeometry,
    DirectionalLight, DoubleSide, Float32BufferAttribute, Fog, Group, HemisphereLight, IcosahedronGeometry,
    InstancedMesh, LatheGeometry, Mesh, MeshBasicMaterial, Object3D, PerspectiveCamera, PlaneGeometry, Scene,
    SphereGeometry, Sprite, SpriteMaterial, SRGBColorSpace, Texture, TorusGeometry, TubeGeometry, Vector2, Vector3,
} from 'three';
import { mergeGeometries, mergeVertices } from 'three/examples/jsm/utils/BufferGeometryUtils.js';
import { goods, scenery } from './caravan-places.js';
import { models } from './models.js';
import { FONT, between, bumps, clamp, fitText, lambert, lerp, mesh, part, pick, smooth, standard, texture } from './stage.js';

const TRAIL_W = 6.6;
const TRAIL_L = 150;
const TILE = 10;
const LANES = [-1.6, 0, 1.6];
const SPAWN_Z = -78;
const JUMP = 0.66;
/** The dunes repeat themselves after this many metres, so one piece of land can roll for ever. */
const LAND = 75;
/**
 * The levels in their order, each a customer's order: the name of the place (a text), how much is a full load and of what
 * (`goods`, the shop's own products), how many of each when there are several (`each`), how fast the camel goes there
 * (`pace`), how many of the palms of each row and of the plants stand there (0 to 1), and what is beside the trail.
 */
const LEVELS = [
    { name: 'farm', need: 12, goods: ['dates'] },
    { name: 'oasis', need: 12, goods: ['medjool'], water: true },
    { name: 'dunes', need: 12, goods: ['almond', 'cashew', 'walnut'], each: 4, storm: true, dunes: true, palms: [0, 0, 0.15], tufts: 0.12 },
    { name: 'road', need: 10, goods: ['honey', 'nuts'], each: 5, pace: 1.1, tents: true, palms: [0.12, 0, 0.5], tufts: 0.5 },
    { name: 'market', need: 10, goods: ['medjool', 'almond', 'honey', 'nuts', 'chocolate'], each: 2, stalls: true, palms: [0, 0, 0.75], tufts: 0 },
];
/** The shop's products, cut out of its own photographs (public/img/games/caravan). */
const ART = '/img/games/caravan/';
/** What stands in for a product while its photograph has not arrived: one of the things built in code. */
const STAND_IN = { dates: 'dates', medjool: 'medjool', almond: 'stuffed', cashew: 'stuffed', walnut: 'stuffed', honey: 'honey', nuts: 'nuts', chocolate: 'chocolate' };
/** The bonus of a full load, and of the gift box that ends the last level. */
const LOAD_BONUS = 10;
const BOX_BONUS = 30;
const DOUBLE = 6;

/**
 * A smooth body along a spine in the plane x = 0: each section is [z, y, half width, half height], and the surface runs
 * through all of them.
 */
function loft(sections, steps = 48, around = 16) {
    const spine = new CatmullRomCurve3(sections.map(([z, y]) => new Vector3(0, y, z)), false, 'catmullrom', 0.5);
    const sizes = new CatmullRomCurve3(sections.map(([, , rx, ry]) => new Vector3(rx, ry, 0)), false, 'catmullrom', 0.5);
    const positions = [];
    const uvs = [];
    const index = [];
    for (let i = 0; i <= steps; i++) {
        const t = i / steps;
        const p = spine.getPoint(t);
        const size = sizes.getPoint(t);
        const along = spine.getTangent(t);
        for (let j = 0; j <= around; j++) {
            const a = (j / around) * Math.PI * 2 - Math.PI / 2;
            const side = Math.cos(a) * Math.max(0.005, size.x);
            const up = Math.sin(a) * Math.max(0.005, size.y);
            positions.push(side, p.y - along.z * up, p.z + along.y * up);
            uvs.push(j / around, t);
            if (i < steps && j < around) {
                const k = i * (around + 1) + j;
                index.push(k, k + around + 1, k + 1, k + 1, k + around + 1, k + around + 2);
            }
        }
    }
    const geometry = new BufferGeometry();
    geometry.setAttribute('position', new Float32BufferAttribute(positions, 3));
    geometry.setAttribute('uv', new Float32BufferAttribute(uvs, 2));
    geometry.setIndex(index);
    geometry.computeVertexNormals();

    return geometry;
}

/** A stone: a ball pushed in and out, faceted like broken rock. */
function stone(seed, detail = 2) {
    const geometry = mergeVertices(new IcosahedronGeometry(1, detail).deleteAttribute('uv').deleteAttribute('normal'));
    const at = geometry.attributes.position;
    const v = new Vector3();
    for (let i = 0; i < at.count; i++) {
        v.fromBufferAttribute(at, i);
        const push = 1 + 0.2 * Math.sin(v.x * 3.1 + seed) * Math.cos(v.z * 2.7 + seed * 2) + 0.12 * Math.sin(v.y * 6 + seed * 3) + 0.07 * Math.cos(v.x * 9 + v.z * 7 + seed);
        v.multiplyScalar(push);
        at.setXYZ(i, v.x, Math.max(-0.35, v.y), v.z);
    }
    const faceted = geometry.toNonIndexed();
    faceted.computeVertexNormals();

    return faceted;
}

/** Builds the desert once (it is kept between rounds) and returns what starts a round in it. */
export function caravan(stage, { heart, tone, texts = {}, from = () => 1, reached = () => {}, finished = () => {} }) {
    const { brand, logo, drawLogo } = stage;
    /** The logo as large as the plate allows: a wide one on a cream plate, any other in its disc. */
    const drawPlate = (c, x, y, w, h) => {
        if (!logo?.complete || logo.naturalWidth < logo.naturalHeight * 1.25) {
            drawLogo(c, x, y, Math.min(w, h) / 2);

            return;
        }
        const scale = Math.min((w * 0.88) / logo.naturalWidth, (h * 0.84) / logo.naturalHeight);
        c.fillStyle = '#fffaf0';
        c.beginPath();
        c.roundRect(x - w / 2, y - h / 2, w, h, h * 0.1);
        c.fill();
        c.drawImage(logo, x - (logo.naturalWidth * scale) / 2, y - (logo.naturalHeight * scale) / 2, logo.naturalWidth * scale, logo.naturalHeight * scale);
    };
    const scene = new Scene();
    const haze = new Color(0xf3dfba);
    scene.fog = new Fog(haze, 34, 112);
    const camera = new PerspectiveCamera(70, 0, 0.1, 260);
    const sun = new DirectionalLight(0xfff1d2, 2.3);
    sun.position.set(-7, 11, 8);
    scene.add(new HemisphereLight(0xfdf6e6, 0xc79a5e, 1.35), sun);
    const fov = (aspect) => clamp((2 * Math.atan(Math.tan(0.34) / aspect) * 180) / Math.PI, 50, 78);

    // ───────────── the sky: blue above, the dust of the desert at the horizon ─────────────
    const skyMap = texture(8, 512, (c, w, h) => {
        const g = c.createLinearGradient(0, 0, 0, h);
        g.addColorStop(0, '#3f8fd0');
        g.addColorStop(0.3, '#7dbce4');
        g.addColorStop(0.44, '#d3e3dd');
        g.addColorStop(0.5, `#${haze.getHexString()}`);
        g.addColorStop(1, `#${haze.getHexString()}`);
        c.fillStyle = g;
        c.fillRect(0, 0, w, h);
    });
    scene.add(new Mesh(new SphereGeometry(200, 24, 32), new MeshBasicMaterial({ map: skyMap, side: BackSide, fog: false, toneMapped: false })));

    // ───────────── the sand: dunes, and the trail the caravans have trodden ─────────────
    const grains = (c, w, h, count, light, dark) => {
        for (let i = 0; i < count; i++) {
            c.fillStyle = Math.random() < 0.5 ? light : dark;
            c.fillRect(Math.random() * w, Math.random() * h, 1.5, 1.5);
        }
    };
    const sandMap = texture(512, 512, (c, w, h) => {
        c.fillStyle = '#dabd90';
        c.fillRect(0, 0, w, h);
        grains(c, w, h, 9000, 'rgba(255,240,205,.28)', 'rgba(120,75,30,.16)');
    }, true);
    sandMap.repeat.set(24, 41);
    // the wind's ripples (whole waves, so the pattern joins itself)
    const ripples = bumps(256, (c, size) => {
        const image = c.createImageData(size, size);
        const u = (Math.PI * 2) / size;
        for (let y = 0; y < size; y++) {
            for (let x = 0; x < size; x++) {
                const bend = Math.sin(x * u) * 1.5 + Math.sin(x * u * 3 + 1) * 0.5 + Math.sin(y * u * 2) * 0.6;
                const value = 128 + Math.sin(y * u * 9 + bend) * 62 + (Math.random() - 0.5) * 34;
                const i = (y * size + x) * 4;
                image.data[i] = image.data[i + 1] = image.data[i + 2] = value;
                image.data[i + 3] = 255;
            }
        }
        c.putImageData(image, 0, 0);
    }, 2.4);
    ripples.repeat.copy(sandMap.repeat);
    const sand = standard(0xffffff, { map: sandMap, normalMap: ripples, roughness: 0.95, envMapIntensity: 0.12 });
    sand.normalScale.set(0.55, 0.55);
    const heightAt = (x, z) => {
        const far = smooth(clamp((Math.abs(x) - 11) / 24, 0, 1));
        const k = (Math.PI * 2) / LAND;

        return far * (4.4 + 2.6 * Math.sin(z * k + x * 0.13) + 1.5 * Math.sin(z * k * 2 - x * 0.21 + 1)) + 0.05 * Math.sin(z * k * 5 + x * 1.3);
    };
    const landGeometry = new PlaneGeometry(130, LAND * 3, 64, 120).rotateX(-Math.PI / 2);
    const land3 = landGeometry.attributes.position;
    for (let i = 0; i < land3.count; i++) {
        const x = land3.getX(i);
        land3.setY(i, heightAt(x, land3.getZ(i)) - (Math.abs(x) < 4.2 ? 0.08 : 0));
    }
    landGeometry.computeVertexNormals();
    const land = mesh(landGeometry, sand);
    scene.add(land);
    // the great dunes at the horizon, which never come nearer
    const farDunes = [[0xe2bd86, -104, 15, 0.045, 0], [0xecd2a4, -122, 23, 0.03, 2]].map(([color, z, tall, wave, seed]) => {
        const geometry = new PlaneGeometry(300, 1, 90, 1);
        const at = geometry.attributes.position;
        for (let i = 0; i < at.count; i++) {
            const x = at.getX(i);
            // a slow side and a steep one, as the wind leaves them
            const saw = Math.sin(x * wave + seed + 0.6 * Math.sin(x * wave + seed));
            at.setY(i, at.getY(i) > 0 ? tall * (0.42 + 0.3 * saw + 0.12 * Math.sin(x * wave * 2.7 + seed)) : -4);
        }

        return mesh(geometry, new MeshBasicMaterial({ color, fog: false }), 0, 0, z);
    });
    scene.add(...farDunes);

    const trailMap = texture(512, 512, (c, w, h) => {
        c.fillStyle = '#c4a378';
        c.fillRect(0, 0, w, h);
        grains(c, w, h, 12000, 'rgba(255,232,190,.25)', 'rgba(95,58,22,.2)');
        // three trodden tracks: the lanes, marked by feet and not by paint
        const lane = (x) => (x / TRAIL_W + 0.5) * w;
        LANES.forEach((x) => {
            const g = c.createLinearGradient(lane(x) - 52, 0, lane(x) + 52, 0);
            g.addColorStop(0, 'rgba(120,76,34,0)');
            g.addColorStop(0.5, 'rgba(120,76,34,.34)');
            g.addColorStop(1, 'rgba(120,76,34,0)');
            c.fillStyle = g;
            c.fillRect(lane(x) - 52, 0, 104, h);
            for (let i = 0; i < 9; i++) {
                const px = lane(x) + (i % 2 ? 1 : -1) * 15 + (Math.random() - 0.5) * 8;
                const py = (i + 0.5) * (h / 9);
                c.fillStyle = 'rgba(88,52,20,.34)';
                c.beginPath();
                c.ellipse(px, py, 8, 5, 0, 0, Math.PI * 2);
                c.fill();
                c.fillStyle = 'rgba(255,234,196,.3)';
                c.beginPath();
                c.ellipse(px, py + 6, 8, 2, 0, 0, Math.PI * 2);
                c.fill();
            }
        });
        // the edges fade into the sand
        c.globalCompositeOperation = 'destination-out';
        [[0, 78], [w, w - 78]].forEach(([from, to]) => {
            const g = c.createLinearGradient(from, 0, to, 0);
            g.addColorStop(0, 'rgba(0,0,0,1)');
            g.addColorStop(1, 'rgba(0,0,0,0)');
            c.fillStyle = g;
            c.fillRect(Math.min(from, to), 0, 78, h);
        });
    }, true);
    trailMap.repeat.set(1, TRAIL_L / TILE);
    const trail = mesh(new PlaneGeometry(TRAIL_W, TRAIL_L), lambert(0xffffff, { map: trailMap, transparent: true, depthWrite: false }), 0, 0.02, -TRAIL_L / 2 + 14);
    trail.rotation.x = -Math.PI / 2;
    trail.renderOrder = 1;
    scene.add(trail);

    const softMap = texture(64, 64, (c, w) => {
        const g = c.createRadialGradient(w / 2, w / 2, 0, w / 2, w / 2, w / 2);
        g.addColorStop(0, 'rgba(255,255,255,1)');
        g.addColorStop(0.55, 'rgba(255,255,255,.7)');
        g.addColorStop(1, 'rgba(255,255,255,0)');
        c.fillStyle = g;
        c.fillRect(0, 0, w, w);
    });
    const shade = new MeshBasicMaterial({ map: softMap, color: 0x4a2c10, transparent: true, opacity: 0.42, depthWrite: false });
    const shadowGeometry = new CircleGeometry(1, 24).rotateX(-Math.PI / 2);
    const shadowed = (group, rx, rz, x = 0.12, z = -0.1) => {
        const blot = mesh(shadowGeometry, shade, x, 0.035, z);
        blot.scale.set(rx, 1, rz);
        blot.renderOrder = 2;
        group.add(blot);

        return group;
    };

    // ───────────── the dates: brown, wrinkled, glossy ─────────────
    const wrinkles = bumps(128, (c, size) => {
        c.fillStyle = '#808080';
        c.fillRect(0, 0, size, size);
        for (let i = 0; i < 70; i++) {
            c.strokeStyle = Math.random() < 0.5 ? 'rgba(255,255,255,.4)' : 'rgba(0,0,0,.45)';
            c.lineWidth = 1 + Math.random() * 2.5;
            const x = Math.random() * size;
            const y = Math.random() * size;
            c.beginPath();
            c.moveTo(x, y);
            c.quadraticCurveTo(x + (Math.random() - 0.5) * 16, y + 14, x + (Math.random() - 0.5) * 12, y + 22 + Math.random() * 26);
            c.stroke();
        }
    }, 2);
    const ripe = standard(0x5a2a10, { normalMap: wrinkles, roughness: 0.3, envMapIntensity: 1.15 });
    const amber = standard(0x8a4716, { normalMap: wrinkles, roughness: 0.28, envMapIntensity: 1.15 });
    const medjool = standard(0x451d0b, { normalMap: wrinkles, roughness: 0.34, envMapIntensity: 1.2 });
    const goldSkin = standard(0xffc02e, { normalMap: wrinkles, metalness: 0.85, roughness: 0.22, envMapIntensity: 1.5, emissive: 0x5c3a00 });
    const cap = lambert(0xc79a55);
    const datePoints = [[0, -0.3], [0.07, -0.285], [0.125, -0.22], [0.15, -0.1], [0.152, 0.04], [0.135, 0.17], [0.09, 0.26], [0, 0.29]].map(([x, y]) => new Vector2(x, y));
    const dateGeometry = new LatheGeometry(datePoints, 18);
    const capGeometry = new CylinderGeometry(0.035, 0.075, 0.05, 8);
    const date = (skin, x, y, z, rx, rz, size = 1) => {
        const one = new Group();
        one.add(mesh(dateGeometry, skin), mesh(capGeometry, cap, 0, 0.29, 0));
        one.position.set(x, y, z);
        one.rotation.set(rx, 0, rz);
        one.scale.setScalar(size);

        return one;
    };

    // ───────────── palms: feathered fronds, a scaled trunk, bunches of dates ─────────────
    const frondMap = texture(128, 512, (c, w, h) => {
        for (let i = 0; i < 62; i++) {
            const y = h - 26 - i * 7.6;
            const reach = (w / 2 - 3) * Math.sin(Math.PI * clamp(0.12 + (i / 62) * 0.86, 0, 1)) ** 0.6;
            [-1, 1].forEach((side) => {
                c.fillStyle = pick(['#4d7a2c', '#5b8a35', '#3f6a26', '#6c9640']);
                c.beginPath();
                c.moveTo(w / 2, y + 3.6);
                c.quadraticCurveTo(w / 2 + side * reach * 0.6, y - 10, w / 2 + side * reach, y - 28);
                c.quadraticCurveTo(w / 2 + side * reach * 0.5, y - 14, w / 2, y - 3);
                c.fill();
            });
        }
        c.fillStyle = '#a8a45a';
        c.fillRect(w / 2 - 2.5, 6, 5, h - 6);
    });
    const frond = (length, width, rise, fall) => {
        const geometry = new PlaneGeometry(width, 1, 2, 7);
        const at = geometry.attributes.position;
        const spine = [[0, 0]];
        for (let i = 1; i <= 7; i++) {
            const angle = rise - fall * ((i - 0.5) / 7);
            spine.push([spine[i - 1][0] + (Math.cos(angle) * length) / 7, spine[i - 1][1] + (Math.sin(angle) * length) / 7]);
        }
        for (let i = 0; i < at.count; i++) {
            const [out, up] = spine[Math.round((at.getY(i) + 0.5) * 7)];
            const side = at.getX(i);
            // the leaflets hang from the rib
            at.setXYZ(i, side, up - Math.abs(side) * 0.42, out);
        }
        geometry.computeVertexNormals();

        return geometry;
    };
    const TRUNK = 4.5;
    const crownGeometry = (() => {
        const parts = [];
        [[9, 2.7, 0.55, 1.75, 0], [9, 2.5, 0.95, 1.7, 0.35], [6, 2.0, 1.3, 1.3, 0.1]].forEach(([count, length, rise, fall, turn]) => {
            for (let i = 0; i < count; i++) {
                parts.push(frond(length, 0.86, rise, fall).rotateY((i * Math.PI * 2) / count + turn));
            }
        });

        return mergeGeometries(parts).translate(0, TRUNK, 0);
    })();
    const bunchGeometry = (() => {
        const parts = [];
        const berry = new SphereGeometry(0.085, 5, 3).scale(1, 1.4, 1);
        for (let b = 0; b < 5; b++) {
            const turn = (b * Math.PI * 2) / 5 + 0.4;
            for (let i = 0; i < 11; i++) {
                const low = Math.random();
                const wide = 0.2 * Math.sin(Math.PI * (0.15 + low * 0.8));
                const a = Math.random() * 6.3;
                parts.push(berry.clone().translate(Math.cos(turn) * 0.52 + Math.cos(a) * wide, TRUNK - 0.22 - low * 0.7, Math.sin(turn) * 0.52 + Math.sin(a) * wide));
            }
        }

        return mergeGeometries(parts);
    })();
    const barkMap = texture(64, 256, (c, w, h) => {
        c.fillStyle = '#8b6a45';
        c.fillRect(0, 0, w, h);
        for (let y = 0; y < 16; y++) {
            for (let x = -1; x < 5; x++) {
                const px = x * 16 + (y % 2) * 8;
                c.fillStyle = pick(['#a07d55', '#96734b', '#7c5c3a']);
                c.beginPath();
                c.moveTo(px, y * 16 + 14);
                c.lineTo(px + 8, y * 16 - 2);
                c.lineTo(px + 16, y * 16 + 14);
                c.fill();
                c.fillStyle = 'rgba(40,22,8,.45)';
                c.fillRect(px, y * 16 + 13, 16, 2);
            }
        }
    }, true);
    barkMap.repeat.set(2, 2);
    const palms = [];
    [[4.9, 7.5], [8.6, 7.5], [12.6, 9.4]].forEach(([x, space], row) => [-1, 1].forEach((side) => {
        for (let i = 0; i < Math.round(LAND * 1.5 / space); i++) {
            const dry = side * (x + between(-0.35, 0.5));
            // in the oasis the palms stand in front of the pools and behind them, never in the water
            const wet = side * ([i % 2 ? 4.5 : 11.2, 10.6, 13.2][row] + between(-0.2, 0.4));
            palms.push({ row, luck: Math.random(), hidden: false, x: dry, dry, wet, z: 12 - i * space - row * 2.3 - (side > 0 ? space / 2 : 0), turn: Math.random() * 6.3, lean: between(-0.06, 0.06), scale: between(0.86, 1.2), loop: Math.round(LAND * 1.5 / space) * space });
        }
    }));
    const batch = (geometry, material, count) => {
        const many = new InstancedMesh(geometry, material, count);
        many.frustumCulled = false;
        scene.add(many);

        return many;
    };
    const palmParts = [
        batch(new CylinderGeometry(0.15, 0.24, TRUNK + 0.1, 9, 1).translate(0, TRUNK / 2, 0), lambert(0xffffff, { map: barkMap }), palms.length),
        batch(crownGeometry, lambert(0xffffff, { map: frondMap, alphaTest: 0.45, side: DoubleSide, emissive: 0x18260a }), palms.length),
        batch(bunchGeometry, standard(0xb4591a, { roughness: 0.4 }), palms.length),
    ];
    const palmShade = batch(shadowGeometry, shade, palms.length);
    palmShade.renderOrder = 2;

    // ───────────── young plants between the palms ─────────────
    const tuftGeometry = mergeGeometries([0, 1, 2, 3, 4, 5, 6].map((i) => frond(0.62, 0.24, 1.25, 1.1).rotateY(i * 0.9)));
    const tufts = Array.from({ length: 70 }, (_, i) => {
        const side = i % 2 ? 1 : -1;
        const dry = side * between(3.7, 11);

        return { luck: Math.random(), hidden: false, x: dry, dry, wet: side * (i % 3 ? between(3.7, 4.7) : between(10.2, 11)), z: 12 - i * (LAND * 1.5 / 70), turn: Math.random() * 6, scale: between(0.7, 1.5), lean: 0, loop: LAND * 1.5 };
    });
    const tuftMesh = batch(tuftGeometry, lambert(0xdff0b0, { map: frondMap, alphaTest: 0.4, side: DoubleSide }), tufts.length);

    // ───────────── the oasis: pools with grass and reeds on their banks ─────────────
    const rows = [];
    /** A row of things beside the trail, left and right in turn, there in the places that ask for them by `name`. */
    const along = (name, count, space, build) => {
        for (let i = 0; i < count; i++) {
            const side = i % 2 ? -1 : 1;
            const [object, away] = build(side, i);
            object.position.set(side * away, 0, 4 - i * space);
            object.visible = false;
            scene.add(object);
            rows.push({ name, object, loop: count * space });
        }
    };
    const POOL = { x: 7.4, w: 2.9, l: 6.6, space: 17, count: 7 };
    const poolMap = texture(256, 512, (c, w, h) => {
        const shape = (size) => {
            c.beginPath();
            for (let i = 0; i <= 80; i++) {
                const a = (i / 80) * Math.PI * 2;
                const r = size * (0.86 + 0.07 * Math.sin(a * 3 + 1) + 0.05 * Math.sin(a * 5));
                c.lineTo(w / 2 + (Math.cos(a) * r * w) / 2, h / 2 + (Math.sin(a) * r * h) / 2);
            }
            c.closePath();
        };
        // the grass thins out into the sand
        for (let i = 0; i < 5200; i++) {
            const a = Math.random() * Math.PI * 2;
            const r = 0.6 + 0.4 * Math.random() ** 1.7;
            c.fillStyle = pick(['#6d8a3a', '#7f9c48', '#5a7830', '#93a959']);
            c.fillRect(w / 2 + (Math.cos(a) * r * w) / 2, h / 2 + (Math.sin(a) * r * h) / 2, 2, 5);
        }
        [[0.86, '#8a6f45'], [0.81, '#6f8f78'], [0.77, '#3f9a9c'], [0.66, '#2f8a94'], [0.5, '#257885']].forEach(([size, color]) => {
            c.fillStyle = color;
            shape(size);
            c.fill();
        });
        shape(0.76);
        c.clip();
        for (let i = 0; i < 90; i++) {
            c.fillStyle = Math.random() < 0.6 ? 'rgba(214,244,240,.2)' : 'rgba(12,64,78,.2)';
            c.beginPath();
            c.ellipse(Math.random() * w, Math.random() * h, 8 + Math.random() * 18, 1.6, 0, 0, Math.PI * 2);
            c.fill();
        }
    });
    const poolGeometry = new PlaneGeometry(POOL.w * 2, POOL.l * 2).rotateX(-Math.PI / 2);
    const poolSkin = lambert(0xffffff, { map: poolMap, transparent: true, depthWrite: false });
    const reedSkin = lambert(0x7f9d45, { side: DoubleSide, emissive: 0x141d06 });
    along('water', POOL.count, POOL.space, (side) => {
        const pool = new Group();
        const water = mesh(poolGeometry, poolSkin, 0, 0.09, 0);
        water.renderOrder = 1;
        const blades = [];
        for (let clump = 0; clump < 11; clump++) {
            // on the far bank and at the ends: the side of the trail stays open, so the water is seen
            const a = between(-0.42, 0.42) * Math.PI;
            for (let blade = 0; blade < 7; blade++) {
                blades.push(frond(between(0.8, 1.5), 0.08, 1.5, between(0.3, 0.9)).rotateY(Math.random() * 6.3).translate(side * Math.cos(a) * POOL.w * 0.78 + between(-0.25, 0.25), 0, Math.sin(a) * POOL.l * 0.8 + between(-0.35, 0.35)));
            }
        }
        pool.add(water, mesh(mergeGeometries(blades), reedSkin));

        return [pool, POOL.x];
    });
    let around = LEVELS[0];
    /** A plant that comes over the horizon: where it stands in this place, or that it is not there at all. */
    const plant = (p) => {
        p.x = around.water ? p.wet : p.dry;
        p.hidden = p.luck > ((p.row === undefined ? around.tufts : around.palms?.[p.row]) ?? 1);
    };
    /** The place the trail runs through now: what comes over the horizon from here on belongs to it. */
    const enter = (place, atOnce = false) => {
        around = place;
        if (atOnce) {
            [...palms, ...tufts].forEach(plant);
            rows.forEach(({ name, object }) => {
                object.visible = Boolean(place[name]);
            });
            storm = place.storm ? 1 : 0;
        }
    };

    // ───────────── the sandstorm: the air thickens, and streaks of sand cross the trail ─────────────
    let storm = 0;
    const air = new MeshBasicMaterial({ color: haze, fog: false, transparent: true, opacity: 0, side: BackSide, depthWrite: false, toneMapped: false });
    const dome = mesh(new SphereGeometry(95, 24, 16), air);
    dome.visible = false;
    scene.add(dome);
    const streakMap = texture(256, 64, (c, w, h) => {
        for (let i = 0; i < 46; i++) {
            const y = h * (0.5 + (Math.random() - 0.5) * 0.8);
            const long = between(60, 190);
            const at = Math.random() * (w - long);
            const g = c.createLinearGradient(at, 0, at + long, 0);
            g.addColorStop(0, 'rgba(255,255,255,0)');
            g.addColorStop(0.5, `rgba(255,255,255,${0.4 * (1 - Math.abs(y / h - 0.5) * 2)})`);
            g.addColorStop(1, 'rgba(255,255,255,0)');
            c.fillStyle = g;
            c.fillRect(at, y, long, 1 + Math.random() * 3);
        }
    });
    const blown = new MeshBasicMaterial({ map: streakMap, color: 0xe9cc97, transparent: true, opacity: 0, depthWrite: false });
    const streaks = Array.from({ length: 22 }, () => {
        const streak = mesh(new PlaneGeometry(between(5, 9), between(0.5, 1.1)), blown, between(-14, 14), between(0.15, 1.5), between(-46, 0));
        streak.userData.fast = between(9, 15);
        streak.renderOrder = 4;
        scene.add(streak);

        return streak;
    });
    const blow = (dt, by) => {
        storm += ((around.storm ? 1 : 0) - storm) * Math.min(1, dt * 0.9);
        scene.fog.near = lerp(34, 20, storm);
        scene.fog.far = lerp(112, 78, storm);
        air.opacity = storm * 0.82;
        dome.visible = storm > 0.02;
        blown.opacity = storm * 0.5;
        streaks.forEach((streak) => {
            streak.visible = storm > 0.02;
            streak.position.x += streak.userData.fast * dt;
            streak.position.z += by;
            if (streak.position.x > 15) {
                streak.position.x = -15;
            }
            if (streak.position.z > 3) {
                streak.position.z -= 48;
            }
        });
    };

    // ───────────── the shop's boards beside the trail ─────────────
    const wood = (c, w, h, base = '#a87443') => {
        c.fillStyle = base;
        c.fillRect(0, 0, w, h);
        for (let i = 0; i < h / 3; i++) {
            c.fillStyle = Math.random() < 0.5 ? 'rgba(70,38,12,.16)' : 'rgba(255,224,170,.13)';
            c.fillRect(0, Math.random() * h, w, 1 + Math.random() * 2);
        }
    };
    const timber = lambert(0x7d5530);
    const boardMap = stage.branded(512, 300, (c, w, h) => {
        wood(c, w, h);
        c.fillStyle = 'rgba(50,26,8,.55)';
        [100, 200].forEach((y) => c.fillRect(0, y, w, 4));
        drawPlate(c, w / 2, 112, w - 60, 190);
        c.fillStyle = '#fff6e0';
        c.textAlign = 'center';
        c.textBaseline = 'middle';
        c.direction = 'rtl';
        fitText(c, brand, w / 2, 254, w - 60, 62, 900);
    });
    const boards = [0, 1, 2].map((i) => {
        const board = new Group();
        const side = i % 2 ? -1 : 1;
        board.add(part(timber, -0.85, 0.85, -0.06, 0.13, 1.7, 0.13), part(timber, 0.85, 0.85, -0.06, 0.13, 1.7, 0.13), part(timber, 0, 1.65, -0.02, 2.3, 1.36, 0.08), mesh(new PlaneGeometry(2.2, 1.28), lambert(0xffffff, { map: boardMap }), 0, 1.65, 0.03));
        shadowed(board, 1.5, 0.5);
        board.rotation.y = -side * 0.35;
        board.position.set(side * 4.3, 0, -18 - i * 34);
        scene.add(board);

        return board;
    });

    // ───────────── rolling it all toward the camel ─────────────
    const dummy = new Object3D();
    let rolled = 0;
    const lay = (list, meshes) => {
        list.forEach((p, i) => {
            dummy.position.set(p.x, heightAt(p.x, p.z - rolled) - 0.05, p.z);
            dummy.rotation.set(0, p.turn, p.lean);
            dummy.scale.setScalar(p.hidden ? 0 : p.scale);
            dummy.updateMatrix();
            meshes.forEach((many) => many.setMatrixAt(i, dummy.matrix));
        });
        meshes.forEach((many) => {
            many.instanceMatrix.needsUpdate = true;
        });
    };
    const roll = (by) => {
        rolled = (rolled + by) % LAND;
        land.position.z = rolled - LAND;
        trailMap.offset.y = (trailMap.offset.y + by / TILE) % 1;
        [palms, tufts].forEach((list) => list.forEach((p) => {
            p.z += by;
            if (p.z > 14) {
                p.z -= p.loop;
                plant(p);
            }
        }));
        rows.forEach(({ name, object, loop }) => {
            object.position.z += by;
            if (object.position.z > 16) {
                object.position.z -= loop;
                object.visible = Boolean(around[name]);
            }
        });
        lay(palms, palmParts);
        lay(tufts, [tuftMesh]);
        palms.forEach((p, i) => {
            dummy.position.set(p.x + 0.5, 0.045, p.z - 0.5);
            dummy.rotation.set(0, 0, 0);
            // the sand rises under the outer rows: their shade is left out
            dummy.scale.set(Math.abs(p.x) < 10 && !p.hidden ? 1.7 * p.scale : 0.001, 1, 1.2 * p.scale);
            dummy.updateMatrix();
            palmShade.setMatrixAt(i, dummy.matrix);
        });
        palmShade.instanceMatrix.needsUpdate = true;
        boards.forEach((board) => {
            board.position.z += by;
            if (board.position.z > 12) {
                board.position.z -= 102;
            }
        });
    };

    // ───────────── the camel, seen from behind ─────────────
    const camel = new Group();
    const body = new Group();
    camel.add(body);
    const coat = bumps(128, (c, size) => {
        c.fillStyle = '#808080';
        c.fillRect(0, 0, size, size);
        for (let i = 0; i < 1500; i++) {
            c.fillStyle = Math.random() < 0.5 ? 'rgba(255,255,255,.3)' : 'rgba(0,0,0,.3)';
            c.fillRect(Math.random() * size, Math.random() * size, 1, 3 + Math.random() * 6);
        }
    }, 1.4);
    coat.repeat.set(4, 6);
    const coatMap = texture(256, 256, (c, w, h) => {
        c.fillStyle = '#e8e0d4';
        c.fillRect(0, 0, w, h);
        for (let i = 0; i < 2600; i++) {
            c.fillStyle = Math.random() < 0.5 ? 'rgba(255,250,238,.4)' : 'rgba(96,66,38,.26)';
            c.fillRect(Math.random() * w, Math.random() * h, 1.5, 5 + Math.random() * 9);
        }
    }, true);
    coatMap.repeat.set(3, 4);
    const fur = standard(0xb8956c, { map: coatMap, normalMap: coat, roughness: 0.95, envMapIntensity: 0.2 });
    const wool = standard(0x86643f, { map: coatMap, normalMap: coat, roughness: 0.95, envMapIntensity: 0.2 });
    const dark = lambert(0x2a180c);
    body.add(
        mesh(loft([
            [0.87, 1.3, 0.01, 0.01], [0.84, 1.29, 0.13, 0.14], [0.75, 1.27, 0.26, 0.28], [0.52, 1.25, 0.36, 0.37], [0.2, 1.28, 0.42, 0.42], [-0.12, 1.3, 0.43, 0.45], [-0.42, 1.25, 0.38, 0.43],
            [-0.68, 1.2, 0.27, 0.34], [-0.92, 1.2, 0.18, 0.24], [-1.12, 1.36, 0.135, 0.18], [-1.22, 1.66, 0.115, 0.145], [-1.25, 1.98, 0.105, 0.125], [-1.33, 2.2, 0.125, 0.135],
            [-1.52, 2.23, 0.125, 0.125], [-1.72, 2.14, 0.09, 0.095], [-1.86, 2.08, 0.075, 0.07], [-1.92, 2.06, 0.02, 0.02],
        ], 80, 20), fur),
        mesh(new SphereGeometry(1, 20, 16).scale(0.3, 0.44, 0.36), wool, 0, 1.6, 0.02),
        // the wool under the neck, the ears, the eyes, a halter
        mesh(loft([[-0.8, 1.0, 0.03, 0.03], [-1.0, 1.06, 0.1, 0.1], [-1.24, 1.34, 0.08, 0.1], [-1.34, 1.7, 0.03, 0.03]], 20, 10), wool),
        ...[-1, 1].flatMap((side) => {
            const ear = mesh(new ConeGeometry(0.045, 0.15, 8).scale(1, 1, 0.6), wool, side * 0.115, 2.36, -1.27);
            ear.rotation.z = -side * 0.55;

            return [ear, mesh(new SphereGeometry(0.028, 10, 8), dark, side * 0.115, 2.27, -1.52)];
        }),
    );
    const halter = lambert(0xb3202a);
    [[-1.7, 2.15, 0.105], [-1.38, 2.2, 0.142]].forEach(([z, y, r]) => {
        const band = mesh(new TorusGeometry(r, 0.014, 6, 20), halter, 0, y, z);
        band.rotation.x = 0.25;
        body.add(band);
    });
    const tail = new Group();
    tail.position.set(0, 1.4, 0.8);
    tail.add(mesh(loft([[-0.06, 0.06, 0.09, 0.07], [0.04, -0.04, 0.06, 0.06], [0.1, -0.22, 0.036, 0.036], [0.1, -0.5, 0.022, 0.022]], 12, 8), fur), mesh(loft([[0.1, -0.44, 0.015, 0.015], [0.11, -0.56, 0.05, 0.05], [0.1, -0.76, 0.01, 0.01]], 10, 8), dark));
    body.add(tail);
    // a woven rug over the hump, with fringes
    const rugMap = texture(256, 256, (c, w, h) => {
        const RED = '#a51f28';
        c.fillStyle = RED;
        c.fillRect(0, 0, w, h);
        const diamonds = (y, size, color) => {
            c.fillStyle = color;
            for (let x = 0; x <= w; x += size * 2) {
                c.beginPath();
                c.moveTo(x, y - size);
                c.lineTo(x + size, y);
                c.lineTo(x, y + size);
                c.lineTo(x - size, y);
                c.fill();
            }
        };
        [[0, 14, '#1d1d28'], [14, 8, '#f3e3bd'], [22, 6, '#e0982b'], [w - 28, 6, '#e0982b'], [w - 22, 8, '#f3e3bd'], [w - 14, 14, '#1d1d28']].forEach(([y, tall, color]) => {
            c.fillStyle = color;
            c.fillRect(0, y, w, tall);
        });
        [[62, 16, '#f3e3bd'], [62, 9, '#1d1d28'], [128, 26, '#1d1d28'], [128, 18, '#e0982b'], [128, 9, '#f3e3bd'], [194, 16, '#f3e3bd'], [194, 9, '#1d1d28']].forEach(([y, size, color]) => diamonds(y, size, color));
        for (let y = 0; y < h; y += 3) {
            c.fillStyle = 'rgba(0,0,0,.1)';
            c.fillRect(0, y, w, 1);
        }
    });
    // how high the rug lies along the back: over the hump, and down on the rump behind it
    const rugTall = (z) => 0.49 + 0.33 * Math.exp(-((z / 0.36) ** 2)) - 1.1 * Math.max(0, z - 0.3);
    const rugGeometry = new PlaneGeometry(1, 1, 24, 14);
    const rugAt = rugGeometry.attributes.position;
    for (let i = 0; i < rugAt.count; i++) {
        const a = rugAt.getX(i) * 3.1;
        const z = rugAt.getY(i) * 0.92;
        rugAt.setXYZ(i, Math.sin(a) * 0.475, 1.28 + Math.cos(a) * rugTall(z), z + 0.02);
    }
    // seen from above the plane has turned over: its faces are drawn on both sides
    rugGeometry.computeVertexNormals();
    body.add(mesh(rugGeometry, lambert(0xffffff, { map: rugMap, side: DoubleSide })));
    // the crates: planks, ropes, a plate with the logo on the end, dates heaped to what has been collected
    const plankMap = texture(256, 192, (c, w, h) => {
        [0, 1, 2].forEach((i) => {
            c.save();
            c.translate(0, i * 64);
            c.beginPath();
            c.rect(0, 0, w, 61);
            c.clip();
            wood(c, w, 64, ['#b98450', '#ad7743', '#c08c58'][i]);
            c.restore();
            c.fillStyle = '#4b2c12';
            c.fillRect(0, i * 64 + 61, w, 3);
            [10, w - 14].forEach((x) => c.fillRect(x, i * 64 + 28, 4, 4));
        });
    });
    const planks = lambert(0xffffff, { map: plankMap });
    const edge = lambert(0x8a5a30);
    const rope = lambert(0xd9c08d);
    const heapGeometry = (() => {
        const parts = [];
        const small = new LatheGeometry(datePoints, 7);
        for (let i = 0; i < 46; i++) {
            const x = between(-0.17, 0.17);
            const z = between(-0.3, 0.3);
            const dome = 0.13 * (1 - (x / 0.2) ** 2) * (1 - (z / 0.36) ** 2);
            parts.push(small.clone().scale(0.3, 0.3, 0.3).rotateX(Math.PI / 2 + between(-0.4, 0.4)).rotateY(Math.random() * 6).translate(x, dome, z));
        }

        return mergeGeometries(parts);
    })();
    const plateMap = stage.branded(512, 330, (c, w, h) => drawPlate(c, w / 2, h / 2, w - 4, h - 4));
    const plate = new MeshBasicMaterial({ map: plateMap, transparent: true, toneMapped: false });
    // the ropes over the rug, from the rim of one crate to the other's
    [-0.18, 0.28].forEach((z) => {
        const over = Array.from({ length: 13 }, (_, i) => (i / 6 - 1) * 1.28).map((a) => new Vector3(Math.sin(a) * 0.5, 1.3 + Math.cos(a) * rugTall(z), z + 0.02));
        body.add(mesh(new TubeGeometry(new CatmullRomCurve3(over), 30, 0.02, 6), rope));
    });
    const heaps = [];
    [-1, 1].forEach((side) => {
        const crate = new Group();
        crate.position.set(side * 0.75, 1.2, 0.08);
        crate.rotation.z = side * 0.05;
        const heap = mesh(heapGeometry, ripe, 0, 0.2, 0);
        heap.scale.x = 1.32;
        heaps.push(heap);
        crate.add(
            mesh(new BoxGeometry(0.56, 0.46, 0.72), planks), heap, mesh(new PlaneGeometry(0.54, 0.348), plate, 0, -0.01, 0.392),
            ...[-0.27, 0.27].flatMap((x) => [-0.35, 0.35].map((z) => part(edge, x, 0, z, 0.05, 0.48, 0.05))),
            ...[-0.28, 0.28].map((x) => part(edge, x, 0.24, 0, 0.03, 0.06, 0.74)), ...[-0.36, 0.36].map((z) => part(edge, 0, 0.24, z, 0.59, 0.06, 0.03)),
        );
        body.add(crate);
    });
    const legs = [[-1, 0.52, 0], [1, 0.52, Math.PI], [-1, -0.5, 0.55], [1, -0.5, Math.PI + 0.55]].map(([side, z, phase]) => {
        const hip = new Group();
        const knee = new Group();
        const back = z > 0;
        hip.position.set(side * 0.21, 1.12, z);
        knee.position.y = -0.52;
        hip.add(mesh(loft(back ? [[0, 0.14, 0.12, 0.16], [0, -0.05, 0.16, 0.22], [0.02, -0.3, 0.1, 0.13], [0, -0.52, 0.075, 0.08]] : [[0, 0.12, 0.1, 0.13], [0, -0.05, 0.125, 0.16], [0, -0.3, 0.085, 0.1], [0, -0.52, 0.08, 0.085]], 18, 12), fur), knee);
        knee.add(mesh(loft([[0, 0.05, 0.075, 0.08], [0, -0.05, 0.075, 0.08], [0, -0.25, 0.05, 0.055], [0, -0.5, 0.055, 0.06]], 14, 10), fur), mesh(new SphereGeometry(1, 14, 8).scale(0.115, 0.065, 0.155), wool, 0, -0.54, -0.04));
        camel.add(hip);

        return { hip, knee, phase };
    });
    camel.scale.setScalar(0.92);
    scene.add(camel);
    const shadow = mesh(shadowGeometry, shade.clone(), 0, 0.04, -0.1);
    shadow.renderOrder = 2;
    scene.add(shadow);

    scenery({ stage, along, shadowed, sand, land: { w: 130, l: LAND * 3 }, timber, drawPlate, restingCamel: () => camel.clone() });

    // ───────────── dust behind the feet ─────────────
    const dust = Array.from({ length: 14 }, () => {
        const puff = mesh(new PlaneGeometry(1, 1), new MeshBasicMaterial({ map: softMap, color: 0xe6c695, transparent: true, opacity: 0, depthWrite: false }));
        puff.renderOrder = 3;
        puff.userData.life = 0;
        scene.add(puff);

        return puff;
    });
    let nextPuff = 0;
    const kickUp = (x, z, size) => {
        const puff = dust[nextPuff];
        nextPuff = (nextPuff + 1) % dust.length;
        puff.userData.life = 1;
        puff.userData.size = size;
        puff.position.set(x + between(-0.2, 0.2), 0.14, z);
    };

    // ───────────── what is on the trail ─────────────
    const rockMap = [0xb08a5e, 0xa27a50, 0xbf9b6d].map((color) => lambert(color));
    const rocks = [1, 4, 7].map((seed) => stone(seed));
    const cactusSkin = standard(0x4f8340, { roughness: 0.6, envMapIntensity: 0.4 });
    const fruit = lambert(0xc8324d);
    const clay = standard(0xb9683a, { roughness: 0.75, envMapIntensity: 0.4 });
    const MAKE = {
        stones() {
            const group = new Group();
            [[-0.32, 0.36], [0.26, 0.44], [0.02, 0.26]].forEach(([x, size], i) => {
                const rock = mesh(rocks[i], rockMap[i], x, size * 0.3, i === 2 ? 0.42 : 0);
                rock.scale.set(size, size * 0.85, size);
                rock.rotation.y = Math.random() * 6;
                group.add(rock);
            });

            return shadowed(group, 0.95, 0.6);
        },
        heap() {
            // sand the wind left across the lane
            const group = new Group();
            group.add(mesh(new SphereGeometry(1, 28, 12, 0, Math.PI * 2, 0, Math.PI / 2).scale(0.82, 0.5, 0.62), heapSand));

            return shadowed(group, 1.05, 0.72);
        },
        log() {
            const group = new Group();
            const trunk = mesh(new CylinderGeometry(0.2, 0.24, 1.5, 12), lambert(0xffffff, { map: barkMap }), 0, 0.24, 0);
            trunk.rotation.z = Math.PI / 2;
            trunk.rotation.y = 0.12;
            const cut = lambert(0xd8b27a);
            group.add(trunk, ...[-1, 1].map((side) => {
                const end = mesh(new CircleGeometry(side < 0 ? 0.24 : 0.2, 14), cut, side * 0.752, 0.24, side * -0.09);
                end.rotation.y = (side * Math.PI) / 2 + 0.12;

                return end;
            }));

            return shadowed(group, 0.95, 0.45);
        },
        boulder() {
            const group = new Group();
            const big = mesh(pick(rocks), pick(rockMap), 0, 0.5, 0);
            big.scale.set(0.72, 1.15, 0.7);
            big.rotation.y = Math.random() * 6;
            const small = mesh(rocks[2], rockMap[1], 0.45, 0.12, 0.5);
            small.scale.setScalar(0.28);
            group.add(big, small);

            return shadowed(group, 1.2, 0.95);
        },
        cactus() {
            // a prickly pear: pads growing out of pads, red fruit on their edges
            const group = new Group();
            const pad = new SphereGeometry(1, 16, 12);
            [[0, 0.42, 0, 0.34, 0.46, 0], [-0.3, 0.98, 0.04, 0.27, 0.36, 0.5], [0.3, 1.02, -0.04, 0.28, 0.38, -0.45], [0.02, 1.22, 0.06, 0.25, 0.34, 0.05], [-0.5, 1.48, 0, 0.2, 0.27, 0.45], [0.46, 1.56, 0.03, 0.2, 0.28, -0.25]].forEach(([x, y, z, w, h, turn], i) => {
                const leaf = mesh(pad, cactusSkin, x, y, z);
                leaf.scale.set(w, h, 0.09);
                leaf.rotation.set(0, (i % 3 - 1) * 0.35, turn);
                group.add(leaf);
                if (i > 2) {
                    [-0.35, 0, 0.35].forEach((a) => {
                        const one = mesh(pad, fruit, x - Math.sin(turn + a) * h, y + Math.cos(turn + a) * h, z);
                        one.scale.set(0.05, 0.075, 0.05);
                        group.add(one);
                    });
                }
            });

            return shadowed(group, 0.8, 0.5);
        },
        dates() {
            const group = new Group();
            group.add(date(ripe, -0.17, 0, 0.02, 0.15, 0.4, 1.12), date(amber, 0.17, 0.03, 0, -0.1, -0.38, 1.12), date(ripe, 0, 0.1, -0.16, 0.2, 0, 1.12));

            return group;
        },
        medjool() {
            // two of them, big and full
            const group = new Group();
            group.add(date(medjool, -0.21, 0, 0, 0.12, 0.3, 1.7), date(medjool, 0.23, 0.04, -0.06, -0.1, -0.32, 1.7));
            group.children.forEach((one) => one.scale.multiply(new Vector3(1.18, 1, 1.18)));

            return group;
        },
        golden() {
            const group = new Group();
            group.add(date(goldSkin, 0, 0, 0, 0, 0.25, 1.75));

            return group;
        },
        jar() {
            // a clay jar of water, as they stand in the shade for whoever passes
            const group = new Group();
            const neck = mesh(new TorusGeometry(0.13, 0.028, 8, 20), clay, 0, 0.42, 0);
            neck.rotation.x = Math.PI / 2;
            const water = mesh(new CircleGeometry(0.12, 18).rotateX(-Math.PI / 2), standard(0x3aa7dc, { roughness: 0.1 }), 0, 0.41, 0);
            const band = mesh(new CylinderGeometry(0.312, 0.312, 0.09, 24, 1, true), lambert(0x2f9bd3), 0, 0.02, 0);
            group.add(mesh(new LatheGeometry([[0, -0.38], [0.13, -0.38], [0.2, -0.28], [0.3, -0.05], [0.305, 0.08], [0.24, 0.24], [0.13, 0.33], [0.12, 0.42]].map(([x, y]) => new Vector2(x, y)), 24), clay), neck, water, band);

            return group;
        },
        ...goods(stage, { date, medjool, drawPlate }),
    };
    const heapMap = texture(256, 256, (c, w, h) => {
        c.fillStyle = '#e6c48b';
        c.fillRect(0, 0, w, h);
        grains(c, w, h, 5000, 'rgba(255,244,214,.35)', 'rgba(120,75,30,.2)');
    }, true);
    const heapSand = standard(0xffffff, { map: heapMap, normalMap: ripples, roughness: 0.95, envMapIntensity: 0.15 });
    const props = models(scene);
    const FLOATING = [...Object.keys(STAND_IN), 'golden', 'jar'];
    // the photographs, and each as a picture that always faces the camera
    const photos = Object.fromEntries([...Object.keys(STAND_IN), 'gift'].map((name) => [name, Object.assign(new Image(), { src: `${ART}${name}.webp` })]));
    const here = (name) => photos[name].complete && photos[name].naturalWidth > 0;
    const skins2d = {};
    const product = (name) => {
        if (!here(name)) {
            return MAKE[STAND_IN[name]]();
        }
        skins2d[name] ??= (() => {
            const map = new Texture(photos[name]);
            map.colorSpace = SRGBColorSpace;
            map.anisotropy = 4;
            map.needsUpdate = true;

            return new SpriteMaterial({ map, alphaTest: 0.05, toneMapped: false, fog: false });
        })();
        const group = new Group();
        const picture = new Sprite(skins2d[name]);
        picture.scale.setScalar(1.85);
        picture.position.y = 0.2;
        group.add(picture);

        return group;
    };
    const DEPTH = { boulder: 1.0, cactus: 0.8 };
    const pool = {};
    let things = [];
    const put = (thing) => {
        const key = thing.model ?? thing.char;
        const object = thing.model ? (pool[key]?.pop() ?? (STAND_IN[thing.model] ? product(thing.model) : MAKE[thing.model]())) : props.take(thing.char);
        const floating = !thing.model || FLOATING.includes(thing.model);
        object.visible = true;
        object.position.set(LANES[thing.lane], floating ? 1.05 : 0, SPAWN_Z);
        object.rotation.set(0, 0, 0);
        if (thing.model) {
            scene.add(object);
        } else {
            object.scale.setScalar(0.95);
        }
        things.push({ ...thing, key, object, floating, z: SPAWN_Z, phase: Math.random() * 6 });
    };
    const drop = (thing) => {
        if (thing.model) {
            scene.remove(thing.object);
            (pool[thing.key] ??= []).push(thing.object);
        } else {
            props.give(thing.object);
        }
    };

    /** A product's photograph in a white circle, as the signs and the order show it. */
    const badge = (c, name, cx, cy, r) => {
        c.fillStyle = '#fffaf0';
        c.beginPath();
        c.arc(cx, cy, r, 0, Math.PI * 2);
        c.fill();
        if (here(name)) {
            c.drawImage(photos[name], cx - r * 0.88, cy - r * 0.88, r * 1.76, r * 1.76);
        }
    };
    /** Words are laid out in their own direction: the page's canvas is left to right, for «+3». */
    const write = (c, text, ...rest) => {
        c.direction = /[\u0600-\u06ff]/.test(text) ? 'rtl' : 'ltr';
        fitText(c, text, ...rest);
        c.direction = 'ltr';
    };

    return ({ ctx, view, state, add, hurt, heal, float }) => {
        things.forEach(drop);
        things = [];
        stage.grade('saturate(1.02) contrast(1.05)', 1);
        let sprintBy = null;
        let dashing = false;
        let energy = 1;
        let boost = 0;
        let lane = 1;
        let x = 0;
        let jump = 0;
        let safe = 0;
        let rowIn = 0.8;
        let travelled = 0;
        let lastBlocked = 0;
        let heartIn = 15;
        let jarIn = 9;
        let goldIn = 11;
        let gesture = null;
        let stride = 0;
        let stumble = 0;
        let puffIn = 0;
        // the load: dates in the crates, crates already full, seconds left of doubled points
        let load = 0;
        let level = clamp(from() - 1, 0, LEVELS.length - 1);
        let place = LEVELS[level];
        // the gift box: how many of each of the goods are in it
        let box = {};
        enter(place, true);
        let shown = 0;
        let double = 0;
        const banner = { text: '', small: '', life: 0, order: null };
        const say = (text, small = '', life = 1.8, order = null) => Object.assign(banner, { text, small, life, order });
        /** The place's order: which products, and how many of each. */
        const order = () => say(texts[place.name] ?? '', `${(texts.level ?? '').replace(':n', level + 1)} · ${texts.order ?? ''}`, 3.4, place);
        let greeted = false;
        const button = () => ({ x: view.w - 56, y: view.h - 66, r: 34 });
        const speed = () => (lerp(12, 20, state.level) + state.extra * 5) * (place.pace ?? 1);
        const height = () => (jump > 0 ? Math.sin((Math.PI * (JUMP - jump)) / JUMP) * 1.3 : 0);
        const times = () => (double > 0 ? 2 : 1);
        const move = (by) => {
            lane = clamp(lane + by, 0, 2);
        };
        const hop = () => {
            if (jump <= 0) {
                jump = JUMP;
                tone(360, 0.13, 'sine', 0.06);
            }
        };
        const missing = () => place.goods.filter((model) => (box[model] ?? 0) < place.each);
        /** Something for the load; for the gift box mostly what it still lacks. */
        const wanted = () => pick(place.each && Math.random() < 0.7 ? missing() : place.goods);
        const lose = (count) => {
            for (let i = 0; i < count && load > 0; i++) {
                load -= 1;
                if (place.each) {
                    box[pick(Object.keys(box).filter((model) => box[model] > 0))] -= 1;
                }
            }
        };
        const row = () => {
            // never three lanes closed, and after two closed lanes the next row closes one at most
            const blocked = state.time < 5 ? 1 : lastBlocked < 2 && Math.random() < lerp(0.12, 0.48, state.level) ? 2 : 1;
            lastBlocked = blocked;
            [0, 1, 2].sort(() => Math.random() - 0.5).forEach((l, i) => {
                if (i < blocked) {
                    Math.random() < lerp(0.3, 0.45, state.level) && state.time > 5
                        ? put({ kind: 'tall', model: pick(['boulder', 'cactus']), lane: l })
                        : put({ kind: 'low', model: pick(['stones', 'heap', 'log']), lane: l });
                } else if (state.mode === 'score' && state.hearts < 3 && heartIn <= 0) {
                    heartIn = 15;
                    put({ kind: 'heart', char: heart, lane: l });
                } else if (goldIn <= 0) {
                    goldIn = between(13, 18);
                    put({ kind: 'gold', model: 'golden', points: 5, lane: l });
                } else if (jarIn <= 0) {
                    jarIn = between(12, 17);
                    put({ kind: 'water', model: 'jar', lane: l });
                } else if (Math.random() < 0.66) {
                    put({ kind: 'good', model: wanted(), points: 2, lane: l });
                }
            });
        };
        /** A full load: the bonus, and the next place on the trail (the last one goes on as long as the camel does). */
        const full = () => {
            load = 0;
            box = {};
            const last = level + 1 >= LEVELS.length;
            add(last ? BOX_BONUS : LOAD_BONUS, view.w / 2, view.h * 0.34, 'gold');
            // the journey is over: the next round sets out from the farm again
            reached(last ? 1 : level + 2);
            if (last) {
                say(texts.box ?? '', `+${BOX_BONUS}`, 3.4, { goods: ['gift'] });
                finished();
                [523, 659, 784].forEach((note) => tone(note, 0.4, 'triangle', 0.04));

                return;
            }
            level += 1;
            place = LEVELS[level];
            enter(place);
            order();
            tone(523, 0.16, 'triangle', 0.06);
            tone(784, 0.3, 'triangle', 0.05);
        };
        const collect = (thing, sx, sy) => {
            if (thing.kind === 'heart') {
                heal(sx, sy);
            } else if (thing.kind === 'water') {
                energy = 1;
                float(texts.water ?? '', sx, sy, '#8fe0ff');
                tone(520, 0.1, 'sine', 0.06);
                tone(780, 0.16, 'sine', 0.05);
            } else {
                state.combo += 1;
                add(thing.points * times(), sx, sy, thing.kind);
                if (thing.kind === 'gold') {
                    double = DOUBLE;
                    say(texts.double ?? '');
                } else if (place.goods.includes(thing.model) && (!place.each || missing().includes(thing.model))) {
                    box[thing.model] = (box[thing.model] ?? 0) + 1;
                    load += 1;
                    if (load >= place.need) {
                        full();
                    }
                }
            }
        };

        return {
            overlay: true,
            multiplier: times,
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
                    } else if (dy < -26) {
                        gesture.done = true;
                        hop();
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
                if (code !== 'ArrowDown') {
                    code === 'ArrowLeft' ? move(-1) : code === 'ArrowRight' ? move(1) : hop();
                }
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
                if (!greeted) {
                    greeted = true;
                    order();
                }
                if (!dashing && sprintBy !== null && energy > 0.2) {
                    dashing = true;
                    tone(620, 0.16, 'triangle', 0.06);
                } else if (dashing && (sprintBy === null || energy <= 0)) {
                    // out of energy: the button has to be pressed again
                    dashing = false;
                    sprintBy = null;
                }
                energy = clamp(energy + (dashing ? -dt / 3 : dt / 6), 0, 1);
                boost += ((dashing ? 1 : 0) - boost) * Math.min(1, dt * 6);
                const pace = 1 + boost * 0.5;
                const by = speed() * pace * dt;
                roll(by);
                blow(dt, by);
                stride += by * 0.5;
                x += (LANES[lane] - x) * Math.min(1, dt * 12);
                const wasUp = jump > 0;
                jump = Math.max(0, jump - dt);
                safe = Math.max(0, safe - dt);
                stumble = Math.max(0, stumble - dt);
                double = Math.max(0, double - dt);
                banner.life = Math.max(0, banner.life - dt);
                if (wasUp && jump <= 0) {
                    [-0.3, 0.3].forEach((side) => kickUp(x + side, 0.4, 1));
                }
                puffIn -= dt * pace;
                if (puffIn <= 0 && jump <= 0) {
                    puffIn = 0.16;
                    kickUp(x, 0.7, 0.55 + boost * 0.4);
                }
                dust.forEach((puff) => {
                    puff.userData.life = Math.max(0, puff.userData.life - dt * 1.9);
                    puff.position.z += by * 0.55;
                    puff.position.y += dt * 0.35;
                });
                travelled += dt * 2 * (1 + boost) * times();
                if (travelled >= 1) {
                    travelled -= 1;
                    add(1);
                }
                rowIn -= dt * pace;
                heartIn -= dt;
                jarIn -= dt;
                goldIn -= dt;
                if (rowIn <= 0) {
                    rowIn = lerp(1.0, 0.6, state.level) / (1 + state.extra * 0.25);
                    row();
                }
                const up = height();
                for (let i = things.length - 1; i >= 0; i--) {
                    const thing = things[i];
                    thing.z += by;
                    if (thing.z > 9) {
                        drop(thing);
                        things.splice(i, 1);
                        continue;
                    }
                    const reach = DEPTH[thing.model] ?? 0.85;
                    if (thing.hit || thing.lane !== lane || thing.z < -reach || thing.z > reach) {
                        continue;
                    }
                    const [sx, sy] = stage.onScreen(camera, LANES[lane], 2.5 + up, 0);
                    if (thing.floating) {
                        drop(thing);
                        things.splice(i, 1);
                        collect(thing, sx, sy);
                    } else if (safe <= 0 && (thing.kind === 'tall' || up < 0.42)) {
                        thing.hit = true;
                        safe = 1.2;
                        stumble = 0.5;
                        dashing = false;
                        sprintBy = null;
                        // some of the load falls off
                        lose(place.each ? 1 : 3);
                        [-0.5, 0, 0.5].forEach((side) => kickUp(x + side, 0, 1.3));
                        hurt(sx, sy);
                    }
                }
            },
            draw() {
                stage.fit(view, camera, fov);
                stage.frame();
                const wide = fov(camera.aspect) + boost * 7;
                if (Math.abs(camera.fov - wide) > 0.05) {
                    camera.fov = wide;
                    camera.updateProjectionMatrix();
                }
                const up = height();
                const trip = stumble > 0 ? Math.sin((Math.PI * (0.5 - stumble)) / 0.5) : 0;
                camel.position.set(x, up, 0);
                camel.rotation.set(up > 0 ? (jump > JUMP / 2 ? 0.13 : -0.1) : -trip * 0.16, (LANES[lane] - x) * -0.16, (LANES[lane] - x) * -0.07);
                // the camel's own gait: both legs of a side go together, and the body rolls over them
                body.rotation.z = up > 0 ? 0 : Math.sin(stride) * 0.05;
                body.position.y = up > 0 ? 0 : Math.abs(Math.cos(stride)) * 0.05 - trip * 0.12;
                tail.rotation.set(up > 0 ? -0.7 : -0.1, 0, Math.sin(stride * 0.7) * 0.4);
                legs.forEach(({ hip, knee, phase }, i) => {
                    const a = stride + phase;
                    hip.rotation.x = up > 0 ? (i < 2 ? -0.55 : 0.6) : Math.sin(a) * 0.6;
                    knee.rotation.x = up > 0 ? (i < 2 ? -0.5 : -1.2) : -Math.max(0, Math.cos(a)) * 0.95;
                });
                camel.visible = safe <= 0 || Math.floor(safe * 12) % 2 === 0;
                shadow.position.x = x + 0.12;
                shadow.scale.set(1.15 * (1 - up * 0.25), 1, 1.35 * (1 - up * 0.25));
                shown += (load / place.need - shown) * 0.15;
                heaps.forEach((heap) => {
                    // there is always a layer of dates to be seen
                    heap.position.y = lerp(0.17, 0.27, shown);
                });
                dust.forEach((puff) => {
                    const { life, size } = puff.userData;
                    puff.visible = life > 0;
                    puff.material.opacity = life * 0.42;
                    puff.scale.setScalar((1.5 - life) * (size ?? 1));
                });
                things.forEach((thing) => {
                    thing.object.position.z = thing.z;
                    if (thing.floating) {
                        thing.object.position.y = 1.05 + Math.sin(state.time * 4 + thing.phase) * 0.1;
                        thing.object.rotation.y = state.time * 2 + thing.phase;
                    }
                });
                camera.position.set(x * 0.62, 3.85, 7.1);
                camera.lookAt(x * 0.42, 1.75, -9.5);
                stage.renderer.render(scene, camera);
                stage.vignette(ctx, view, 0.1);

                ctx.save();
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                // the load: a bar that fills with dates
                const bar = { w: Math.min(190, view.w * 0.46), h: 14, x: 0, y: 18 };
                bar.x = view.w / 2 - bar.w / 2;
                ctx.fillStyle = 'rgba(60, 32, 10, .62)';
                ctx.beginPath();
                ctx.roundRect(bar.x - 4, bar.y - 4, bar.w + 8, bar.h + 8, 11);
                ctx.fill();
                if (shown > 0.03) {
                    ctx.fillStyle = double > 0 ? '#FFD54A' : '#c9722a';
                    ctx.beginPath();
                    ctx.roundRect(bar.x, bar.y, Math.max(bar.h, bar.w * shown), bar.h, 7);
                    ctx.fill();
                }
                ctx.font = `800 12px ${FONT}`;
                ctx.fillStyle = '#fff';
                ctx.fillText(`${load} / ${place.need}`, view.w / 2, bar.y + bar.h / 2 + 1);
                // the order: every product with its photograph, how many are still wanted, and a tick on what is complete
                const gap = Math.min(66, (view.w - 24) / place.goods.length);
                const r = Math.min(26, gap / 2 - 5);
                place.goods.forEach((model, i) => {
                    const cx = view.w / 2 + ((place.goods.length - 1) / 2 - i) * gap;
                    const cy = bar.y + bar.h + 14 + r;
                    const wants = place.each ?? place.need;
                    const has = place.each ? (box[model] ?? 0) : load;
                    const done = Math.min(1, has / wants);
                    badge(ctx, model, cx, cy, r);
                    ctx.lineWidth = 4;
                    ctx.strokeStyle = 'rgba(60, 32, 10, .55)';
                    ctx.beginPath();
                    ctx.arc(cx, cy, r, 0, Math.PI * 2);
                    ctx.stroke();
                    if (done > 0) {
                        ctx.strokeStyle = '#2f9e55';
                        ctx.beginPath();
                        ctx.arc(cx, cy, r, -Math.PI / 2, -Math.PI / 2 + Math.PI * 2 * done);
                        ctx.stroke();
                    }
                    ctx.fillStyle = done >= 1 ? '#2f9e55' : 'rgba(60, 32, 10, .9)';
                    ctx.beginPath();
                    ctx.roundRect(cx - 17, cy + r - 7, 34, 17, 8.5);
                    ctx.fill();
                    ctx.fillStyle = '#fff';
                    ctx.font = `900 12px ${FONT}`;
                    ctx.fillText(done >= 1 ? '✓' : `${has}/${wants}`, cx, cy + r + 2);
                });
                if (banner.life > 0 && banner.text) {
                    ctx.globalAlpha = Math.min(1, banner.life * 3);
                    const y = view.h * (banner.order ? 0.27 : 0.22);
                    ctx.font = `900 26px ${FONT}`;
                    const shown2d = banner.order?.goods ?? [];
                    // more than three go on two rows, so that every name has its place
                    const perRow = shown2d.length > 3 ? 3 : Math.max(1, shown2d.length);
                    const rows = Math.ceil(shown2d.length / perRow);
                    const step = Math.min(112, (view.w - 48) / perRow);
                    const size = shown2d.length === 1 ? 62 : Math.min(rows > 1 ? 34 : 42, step / 2 - 3);
                    const extra = shown2d.length ? rows * (size * 2 + 26) + 4 : 0;
                    const w = Math.min(view.w - 24, Math.max(banner.order ? 300 : 0, ctx.measureText(banner.text).width + 48, shown2d.length ? perRow * step + 24 : 0));
                    const h = banner.small ? 78 : 54;
                    ctx.fillStyle = 'rgba(74, 38, 12, .9)';
                    ctx.beginPath();
                    ctx.roundRect(view.w / 2 - w / 2, y - h / 2, w, h + extra, 16);
                    ctx.fill();
                    shown2d.forEach((model, i) => {
                        const line = Math.floor(i / perRow);
                        const inLine = Math.min(perRow, shown2d.length - line * perRow);
                        const cx = view.w / 2 + ((inLine - 1) / 2 - (i % perRow)) * step;
                        const cy = y + h / 2 + size - 4 + line * (size * 2 + 26);
                        badge(ctx, model, cx, cy, size);
                        ctx.fillStyle = '#fff3d6';
                        const many = banner.order.each ?? banner.order.need;
                        write(ctx, (many ? `${many} × ` : '') + (texts.goods?.[model] ?? ''), cx, cy + size + 13, step - 6, shown2d.length > 1 ? 12 : 15, 800);
                    });
                    ctx.fillStyle = '#fff3d6';
                    write(ctx, banner.text, view.w / 2, y + (banner.small ? 12 : 1), w - 28, 26, 900);
                    if (banner.small) {
                        ctx.fillStyle = '#FFD54A';
                        write(ctx, banner.small, view.w / 2, y - 20, w - 28, 16, 800);
                    }
                    ctx.globalAlpha = 1;
                }
                // the sprint button: a ring of what is left of its energy
                const b = button();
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
                ctx.fillStyle = dashing ? stage.onAccent : '#FFD54A';
                ctx.fillText('⚡', b.x, b.y + 2);
                ctx.restore();
            },
        };
    };
}
