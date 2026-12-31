/*
 * What the later levels of «قافلة الوادي» are made of: the goods of a dates shop (dates stuffed with nuts, a bowl of
 * nuts, a jar of honey, a date in chocolate), and what stands beside the trail (dunes the wind has built, the tents of
 * the caravans, the stalls of a market). Built in code like the rest of the desert (caravan.js).
 */
import {
    BufferGeometry, CircleGeometry, Color, CylinderGeometry, DoubleSide, Float32BufferAttribute, Group, LatheGeometry,
    CatmullRomCurve3, PlaneGeometry, SphereGeometry, TubeGeometry, Vector2, Vector3, BoxGeometry, ConeGeometry,
} from 'three';
import { mergeGeometries } from 'three/examples/jsm/utils/BufferGeometryUtils.js';
import { between, clamp, lambert, mesh, part, pick, smooth, standard, texture } from './stage.js';

/** A sheet through the points at(u, v), u and v from 0 to 1: cloth, sand. */
function sheet(nu, nv, at) {
    const positions = [];
    const uvs = [];
    const index = [];
    for (let j = 0; j <= nv; j++) {
        for (let i = 0; i <= nu; i++) {
            positions.push(...at(i / nu, j / nv));
            uvs.push(i / nu, 1 - j / nv);
            if (i < nu && j < nv) {
                const k = j * (nu + 1) + i;
                index.push(k, k + nu + 1, k + 1, k + 1, k + nu + 1, k + nu + 2);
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

/** A geometry with its colour in its corners, so that things of many colours are drawn as one. */
function tinted(geometry, color) {
    const flat = geometry.index ? geometry.toNonIndexed() : geometry;
    flat.deleteAttribute('uv');
    const { r, g, b } = new Color(color);
    const colors = new Float32Array(flat.attributes.position.count * 3);
    for (let i = 0; i < colors.length; i += 3) {
        colors.set([r, g, b], i);
    }
    flat.setAttribute('color', new Float32BufferAttribute(colors, 3));

    return flat;
}

const ALMOND = 0xa4622c;
const PISTACHIO = 0x9fb45a;
const SHELL = 0xe2cda2;
const WALNUT = 0xb98650;

/** The goods, as functions that build one of each: they join the things on the trail in caravan.js. */
export function goods(stage, { date, medjool, drawPlate }) {
    const nut = new SphereGeometry(1, 12, 8);
    const cream = standard(0xf3e2bd, { roughness: 0.6, envMapIntensity: 0.5 });
    const skins = [ALMOND, PISTACHIO].map((color) => standard(color, { roughness: 0.5, envMapIntensity: 0.6 }));
    const olive = standard(0xffffff, { vertexColors: true, roughness: 0.55, envMapIntensity: 0.6 });

    const bowl = new LatheGeometry([[0, -0.3], [0.2, -0.3], [0.24, -0.26], [0.4, -0.1], [0.47, 0.06], [0.44, 0.07], [0.36, -0.06], [0, -0.1]].map(([x, y]) => new Vector2(x, y)), 26);
    const handful = [tinted(bowl, 0x7a4722)];
    for (let i = 0; i < 46; i++) {
        const a = i * 2.4;
        const r = 0.4 * Math.sqrt(i / 46);
        const y = 0.06 + 0.2 * (1 - (r / 0.42) ** 2);
        const kind = i % 3;
        const one = kind === 2
            ? new SphereGeometry(0.088, 9, 7).scale(1, 0.9, 1.12)
            : new SphereGeometry(1, 9, 6).scale(0.052, 0.038, 0.094);
        one.rotateX(between(-0.5, 0.5)).rotateY(Math.random() * 6.3).translate(Math.cos(a) * r, y, Math.sin(a) * r);
        handful.push(tinted(one, [ALMOND, i % 2 ? PISTACHIO : SHELL, WALNUT][kind]));
    }
    const bowlful = mergeGeometries(handful);

    const honeySkin = standard(0xb35400, { roughness: 0.12, envMapIntensity: 0.75, emissive: 0x3a1500 });
    const lidSkin = standard(0xd9a63a, { metalness: 0.8, roughness: 0.28, envMapIntensity: 1.2 });
    const labelMap = stage.branded(256, 160, (c, w, h) => {
        c.fillStyle = '#fffaf0';
        c.fillRect(0, 0, w, h);
        c.strokeStyle = '#c98a2a';
        c.lineWidth = 6;
        c.strokeRect(6, 6, w - 12, h - 12);
        drawPlate(c, w / 2, h / 2, w - 34, h - 30);
    });
    const label = lambert(0xffffff, { map: labelMap });
    const jarGeometry = new LatheGeometry([[0, -0.42], [0.26, -0.42], [0.31, -0.37], [0.32, -0.1], [0.32, 0.16], [0.28, 0.24], [0.23, 0.27], [0, 0.27]].map(([x, y]) => new Vector2(x, y)), 30);
    const labels = [0, Math.PI].map((turn) => new CylinderGeometry(0.326, 0.326, 0.38, 14, 1, true, turn - 0.85, 1.7));

    const cocoa = standard(0x2c140a, { roughness: 0.22, envMapIntensity: 1.1 });
    const foil = standard(0xe0b04a, { metalness: 0.75, roughness: 0.35, envMapIntensity: 1.2, side: DoubleSide });
    const cup = sheet(48, 1, (u, v) => {
        const a = u * Math.PI * 2;
        const r = (v ? 0.27 : 0.4) + (Math.round(u * 48) % 2 ? 0.016 : -0.016);

        return [Math.cos(a) * r * 1.2, v ? -0.24 : -0.02, Math.sin(a) * r];
    });
    // the white chocolate poured over it to and fro
    const drizzle = new TubeGeometry(new CatmullRomCurve3(Array.from({ length: 23 }, (_, i) => {
        const x = -0.29 + (i / 22) * 0.58;
        const z = [0, 0.17, 0, -0.17][i % 4];
        const round = 0.245 * Math.sqrt(Math.max(0.05, 1 - (x / 0.47) ** 2));

        return new Vector3(x, 0.03 + Math.sqrt(Math.max(0, round ** 2 - z ** 2)), z);
    })), 90, 0.017, 5);

    return {
        stuffed() {
            const group = new Group();
            [[-0.23, 0, 0.28, 0], [0.24, 0.05, -0.3, Math.PI]].forEach(([x, y, lean, turn], i) => {
                const one = date(medjool, x, y, 0, 0, lean, 1.75);
                one.rotation.y = turn;
                // the nut shows on both sides, whichever way it has turned
                [1, -1].forEach((face) => {
                    const slit = mesh(nut, cream, 0, 0, face * 0.112);
                    slit.scale.set(0.066, 0.2, 0.05);
                    const heart = mesh(nut, skins[(i + (face < 0 ? 1 : 0)) % 2], 0, 0.01, face * 0.146);
                    heart.scale.set(0.047, 0.125, 0.04);
                    one.add(slit, heart);
                });
                group.add(one);
            });

            return group;
        },
        nuts() {
            const group = new Group();
            const full = mesh(bowlful, olive);
            full.rotation.x = 0.35;
            group.add(full);

            return group;
        },
        honey() {
            const group = new Group();
            group.add(mesh(jarGeometry, honeySkin), mesh(new CylinderGeometry(0.265, 0.265, 0.13, 28), lidSkin, 0, 0.33, 0), ...labels.map((one) => mesh(one, label, 0, -0.1, 0)));

            return group;
        },
        chocolate() {
            const group = new Group();
            const one = date(cocoa, 0, 0.03, 0, 0, Math.PI / 2, 1.6);
            one.children[1].visible = false;
            const all = new Group();
            all.add(one, mesh(cup, foil), mesh(drizzle, cream));
            all.rotation.x = 0.5;
            all.scale.setScalar(1.15);
            group.add(all);

            return group;
        },
    };
}

/**
 * What stands beside the trail in the later places. `along(name, count, space, build)` sets a row of things that comes
 * over the horizon in the places that ask for it by that name.
 */
export function scenery({ stage, along, shadowed, sand, land, timber, drawPlate, restingCamel }) {
    // ───────────── dunes close by: a long back, a crest and a steep face ─────────────
    const duneShapes = [1, 2, 3].map((seed) => {
        const [w, l, tall] = [7, 13, 1.7 + seed * 0.3];
        const geometry = sheet(34, 40, (u, v) => {
            const across = u * 2 - 1;
            const down = v * 2 - 1;
            const crest = 0.18 + 0.16 * Math.sin(down * 3 + seed);
            const rise = across < crest ? smooth(clamp((across + 1) / (crest + 1), 0, 1)) : smooth(clamp(1 - (across - crest) / (0.92 - crest), 0, 1)) ** 1.25;
            const body = Math.max(0, 1 - down * down) ** 1.1 * (0.86 + 0.14 * Math.sin(down * 5 + seed * 2));

            return [(across * w) / 2, tall * rise * body - 0.1, (down * l) / 2];
        });
        // the grain of the land under it
        const uv = geometry.attributes.uv;
        for (let i = 0; i < uv.count; i++) {
            uv.setXY(i, (uv.getX(i) * w) / land.w, (uv.getY(i) * l) / land.l);
        }

        return geometry;
    });
    along('dunes', 14, 8, (side, i) => {
        const dune = new Group();
        dune.add(mesh(duneShapes[i % 3], sand));
        // the steep face looks away from the trail on one side and to it on the other
        dune.rotation.y = side > 0 ? 0 : Math.PI + 0.12;

        return [dune, 7.7 + (i % 3) * 0.5];
    });

    // ───────────── tents of goat hair, with their carpets and ropes ─────────────
    const hairMap = texture(256, 256, (c, w, h) => {
        c.fillStyle = '#3b2a20';
        c.fillRect(0, 0, w, h);
        [[24, 16, '#d9c39a'], [46, 6, '#8e2f22'], [104, 20, '#d9c39a'], [112, 5, '#8e2f22'], [178, 16, '#d9c39a'], [200, 6, '#8e2f22']].forEach(([y, tall, color]) => {
            c.fillStyle = color;
            c.fillRect(0, y, w, tall);
        });
        for (let i = 0; i < 2600; i++) {
            c.fillStyle = Math.random() < 0.5 ? 'rgba(255,240,210,.09)' : 'rgba(0,0,0,.2)';
            c.fillRect(Math.random() * w, Math.random() * h, 7, 1);
        }
    });
    const hair = lambert(0xffffff, { map: hairMap, side: DoubleSide });
    const rug = texture(256, 160, (c, w, h) => {
        c.fillStyle = '#8f2a22';
        c.fillRect(0, 0, w, h);
        c.strokeStyle = '#e6c88f';
        c.lineWidth = 7;
        c.strokeRect(12, 12, w - 24, h - 24);
        for (let i = 0; i < 4; i++) {
            const x = 50 + i * 52;
            [['#e6c88f', 30], ['#24425a', 21], ['#d98a3a', 10]].forEach(([color, r]) => {
                c.fillStyle = color;
                c.beginPath();
                c.moveTo(x, h / 2 - r * 1.4);
                c.lineTo(x + r * 0.8, h / 2);
                c.lineTo(x, h / 2 + r * 1.4);
                c.lineTo(x - r * 0.8, h / 2);
                c.fill();
            });
        }
    });
    const roof = (x, v) => {
        const peak = 2.0 + 0.2 * Math.cos((x / 1.55) * Math.PI * 2);

        return v < 0.5 ? peak - (0.5 - v) * 2 * 1.05 + 0.28 * Math.sin(v * 2 * Math.PI) * -0.5 : peak - (v - 0.5) * 2 * 0.42 - 0.1 * Math.sin((v - 0.5) * 2 * Math.PI);
    };
    const HALF = 2.35;
    const DEEP = 1.7;
    const tentCloth = mergeGeometries([
        sheet(24, 12, (u, v) => [(u * 2 - 1) * HALF, roof((u * 2 - 1) * HALF, v), (v * 2 - 1) * DEEP]),
        sheet(24, 2, (u, v) => [(u * 2 - 1) * HALF, roof((u * 2 - 1) * HALF, 0) * (1 - v), -DEEP - 0.12 * v]),
        ...[-1, 1].map((end) => sheet(8, 3, (u, v) => [end * (HALF + 0.12 * v), roof(HALF, u * 0.72) * (1 - v), (u * 0.72 * 2 - 1) * DEEP])),
    ]);
    const sticks = mergeGeometries([
        ...[-1.55, 0, 1.55].map((x) => new CylinderGeometry(0.045, 0.05, 2.25, 6).translate(x, 1.1, 0)),
        ...[-HALF + 0.05, -0.8, 0.8, HALF - 0.05].map((x) => new CylinderGeometry(0.035, 0.04, 1.75, 6).translate(x, 0.82, DEEP - 0.05)),
    ]);
    const ropes = mergeGeometries([-HALF, -0.8, 0.8, HALF].map((x) => new TubeGeometry(new CatmullRomCurve3([new Vector3(x, 1.68, DEEP), new Vector3(x * 1.04, 0.9, DEEP + 0.55), new Vector3(x * 1.08, 0, DEEP + 1.2)]), 5, 0.016, 4)));
    const cushions = mergeGeometries([[-1.5, 0xb5432c], [-0.75, 0x2f5a72], [0.75, 0xd9962f], [1.5, 0xb5432c]].map(([x, color]) => tinted(new SphereGeometry(1, 10, 8).scale(0.32, 0.2, 0.2).translate(x, 0.24, -1.2), color)));
    const mixed = lambert(0xffffff, { vertexColors: true });
    const ropeSkin = lambert(0xcdb487);
    along('tents', 8, 14, (side, i) => {
        const tent = new Group();
        const carpet = mesh(new PlaneGeometry(3.6, 2.2).rotateX(-Math.PI / 2), lambert(0xffffff, { map: rug }), 0, 0.05, 0.1);
        tent.add(mesh(tentCloth, hair), mesh(sticks, timber), mesh(ropes, ropeSkin), carpet, mesh(cushions, mixed));
        shadowed(tent, 3.2, 2.3);
        tent.rotation.y = -side * 0.75;
        const all = new Group();
        all.add(tent);
        if (i % 4 < 2) {
            // a camel of another caravan at rest beside it
            const other = restingCamel();
            other.position.set(-side * 1.3, 0, 5.6);
            other.rotation.y = side * (i % 4 ? 2.2 : 1.1);
            all.add(shadowed(other, 0.9, 1.4));
        }

        return [all, 8.1];
    });

    // ───────────── the market: stalls under striped awnings ─────────────
    const awnings = [['#2f3f7f', '#fff4dc'], ['#d9822b', '#fff4dc'], ['#a93226', '#fff4dc'], ['#2f7a5a', '#fff4dc']].map(([color, light]) => lambert(0xffffff, {
        side: DoubleSide,
        map: texture(256, 64, (c, w, h) => {
            for (let i = 0; i < 10; i++) {
                c.fillStyle = i % 2 ? light : color;
                c.fillRect((i * w) / 10, 0, w / 10 + 1, h);
            }
            for (let i = 0; i < 500; i++) {
                c.fillStyle = 'rgba(70,40,10,.07)';
                c.fillRect(Math.random() * w, Math.random() * h, 2, 9);
            }
        }),
    }));
    const awning = mergeGeometries([
        sheet(20, 6, (u, v) => [(u * 2 - 1) * 1.65, 2.55 - v * 0.55 - 0.1 * Math.sin(v * Math.PI) - 0.05 * Math.sin(u * Math.PI), -0.95 + v * 2.2]),
        // its edge hangs down in scallops
        sheet(60, 1, (u, v) => [(u * 2 - 1) * 1.65, 2.0 - 0.05 * Math.sin(u * Math.PI) - v * (0.13 + 0.12 * Math.abs(Math.sin(u * Math.PI * 10))), 1.25 + v * 0.02]),
    ]);
    const heap = (x, y, z, r, colors, size, long = 1.4) => {
        const parts = [tinted(new CylinderGeometry(r, r * 0.78, 0.24, 14).translate(x, y + 0.12, z), 0x9a6a38), tinted(new CylinderGeometry(r * 1.06, r * 1.06, 0.05, 14).translate(x, y + 0.23, z), 0xc79a5c), tinted(new SphereGeometry(r * 0.94, 12, 5, 0, Math.PI * 2, 0, Math.PI / 2).scale(1, 0.55, 1).translate(x, y + 0.22, z), colors[0])];
        for (let i = 0; i < 26; i++) {
            const out = Math.sqrt(i / 26) * r * 0.9;
            const up = r * 0.55 * Math.sqrt(1 - (out / r) ** 2);
            parts.push(tinted(new SphereGeometry(size, 6, 4).scale(1, 0.85, long).rotateY(Math.random() * 6.3).translate(x + Math.cos(i * 2.4) * out, y + 0.24 + up, z + Math.sin(i * 2.4) * out), pick(colors)));
        }

        return parts;
    };
    const sack = (x, z, color) => [
        tinted(new LatheGeometry([[0, 0], [0.24, 0], [0.31, 0.14], [0.28, 0.4], [0.3, 0.5], [0.25, 0.48]].map(([px, py]) => new Vector2(px, py)), 14).translate(x, 0, z), 0xc9ab78),
        tinted(new ConeGeometry(0.26, 0.3, 16).translate(x, 0.6, z), color),
    ];
    const honeyJars = (x, y, z) => [0, 1, 2, 3, 4].flatMap((i) => {
        const [px, pz] = [x + (i % 3) * 0.2 - 0.2 + (i > 2 ? 0.1 : 0), z - (i > 2 ? 0.17 : 0)];

        return [tinted(new CylinderGeometry(0.085, 0.085, 0.2, 10).translate(px, y + 0.1 + (i > 2 ? 0.06 : 0), pz), 0xd88a18), tinted(new CylinderGeometry(0.075, 0.075, 0.05, 10).translate(px, y + 0.225 + (i > 2 ? 0.06 : 0), pz), 0xf0dfb8)];
    });
    const BROWN = [0x5a2a10, 0x7a3d15, 0x451d0b];
    const wares = [
        () => [...heap(-1.05, 0.86, 0.55, 0.36, BROWN, 0.07), ...heap(-0.2, 0.86, 0.55, 0.36, [0x8a4716, 0xa85c1f, 0x7a3d15], 0.07), ...honeyJars(0.85, 0.86, 0.6), ...sack(-0.9, 1.35, 0xd9a02c), ...sack(-0.15, 1.45, 0xa5341f)],
        () => [...heap(-0.95, 0.86, 0.55, 0.38, [ALMOND, 0x8f5324], 0.055, 1.7), ...heap(0, 0.86, 0.55, 0.38, [PISTACHIO, SHELL], 0.055, 1.5), ...heap(0.95, 0.86, 0.55, 0.38, [WALNUT, 0xa87542], 0.075, 1.1), ...sack(1.05, 1.4, 0xe0c07a)],
        () => [...honeyJars(-1, 0.86, 0.6), ...heap(0, 0.86, 0.55, 0.4, BROWN, 0.075), ...honeyJars(1, 0.86, 0.6), ...sack(0.3, 1.45, 0x7f9c48), ...sack(1.0, 1.35, 0xd9a02c)],
    ].map((build) => mergeGeometries([
        ...build(),
        // the counter, its cloth and the posts
        tinted(new BoxGeometry(3.05, 0.8, 0.85).translate(0, 0.42, 0.55), 0x8f6236),
        tinted(new BoxGeometry(3.15, 0.06, 0.98).translate(0, 0.83, 0.55), 0xb98a54),
        ...[-1.05, -0.35, 0.35, 1.05].map((x) => tinted(new BoxGeometry(0.04, 0.78, 0.02).translate(x, 0.42, 0.98), 0x6a4422)),
        ...[[-1.55, -0.9, 2.55], [1.55, -0.9, 2.55], [-1.55, 1.2, 2.02], [1.55, 1.2, 2.02]].map(([x, z, tall]) => tinted(new CylinderGeometry(0.05, 0.06, tall, 7).translate(x, tall / 2, z), 0x7d5530)),
        tinted(new BoxGeometry(3.1, 1.9, 0.05).translate(0, 0.95, -0.92), 0xa98257),
        tinted(new BoxGeometry(2.8, 0.05, 0.3).translate(0, 1.45, -0.76), 0x7d5530),
        ...[-1, -0.5, 0, 0.5, 1].map((x, i) => tinted(new CylinderGeometry(0.11, 0.09, 0.26, 10).translate(x * 1.1, 1.6, -0.76), [0xd88a18, 0xb9683a, 0x2f5a72][i % 3])),
    ]));
    const signMap = stage.branded(384, 128, (c, w, h) => {
        c.fillStyle = '#7d5530';
        c.fillRect(0, 0, w, h);
        c.fillStyle = '#fffaf0';
        c.fillRect(8, 8, w - 16, h - 16);
        drawPlate(c, w / 2, h / 2, w - 30, h - 24);
    });
    along('stalls', 30, 3.8, (side, i) => {
        const stall = new Group();
        const row = Math.floor(i / 2) + (side > 0 ? 0 : 2);
        stall.add(mesh(wares[row % 3], mixed), mesh(awning, awnings[row % 4]));
        if (row % 4 === 1) {
            // the shop's own
            const sign = mesh(new PlaneGeometry(1.9, 0.63), lambert(0xffffff, { map: signMap }), 0, 2.75, 0.3);
            stall.add(sign, part(timber, 0, 2.75, 0.26, 1.98, 0.7, 0.05), part(timber, -0.8, 2.45, 0.26, 0.06, 0.5, 0.06), part(timber, 0.8, 2.45, 0.26, 0.06, 0.5, 0.06));
        }
        shadowed(stall, 2.4, 1.9);
        stall.rotation.y = -side * 1.1;

        return [stall, 6.7];
    });

    // little flags over the way in the market
    const flags = [];
    const string = new CatmullRomCurve3([-4.9, -2.4, 0, 2.4, 4.9].map((x) => new Vector3(x, 4.35 + (x / 4.9) ** 2 * 1.0, 0)));
    for (let i = 0; i < 20; i++) {
        const p = string.getPoint((i + 0.5) / 20);
        const flag = new CircleGeometry(0.24, 3, -Math.PI / 2).scale(0.85, 1, 1).translate(p.x, p.y - 0.2, 0);
        flags.push(tinted(flag, [0xd9822b, 0xfff4dc, 0x2f3f7f, 0xa93226][i % 4]));
    }
    flags.push(tinted(new TubeGeometry(string, 24, 0.018, 4), 0x6a4422), ...[-4.95, 4.95].map((x) => tinted(new CylinderGeometry(0.06, 0.08, 5.4, 7).translate(x, 2.7, 0), 0x7d5530)));
    const bunting = mergeGeometries(flags);
    const flagSkin = lambert(0xffffff, { vertexColors: true, side: DoubleSide });
    along('stalls', 7, 16, () => [mesh(bunting, flagSkin), 0]);
}
