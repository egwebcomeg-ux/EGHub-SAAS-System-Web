/*
 * The small 3D things of «العب واكسب», built from simple shapes: the food of a restaurant and of a café, the star, the
 * chili and the heart. Each is keyed by the emoji the flat games draw for it, about one unit across, standing on y = 0
 * around its own middle.
 */
import {
    ConeGeometry, CylinderGeometry, ExtrudeGeometry, Group, Shape, SphereGeometry, TorusGeometry,
} from 'three';
import { lambert, mesh, part, standard } from './stage.js';

const glow = (color, strength = 0.22) => lambert(color, { emissive: color, emissiveIntensity: strength });
/** Grilled or glazed: it catches the light, and still reads against a dark background. */
const glazed = (color, roughness = 0.42) => standard(color, { roughness, envMapIntensity: 0.55, emissive: color, emissiveIntensity: 0.16 });
const tilt = (object, x = 0, y = 0, z = 0) => {
    object.rotation.set(x, y, z);

    return object;
};
const squash = (object, x, y, z) => {
    object.scale.set(x, y, z);

    return object;
};
const extruded = (shape, depth) => new ExtrudeGeometry(shape, { depth, bevelEnabled: true, bevelThickness: 0.04, bevelSize: 0.04, bevelSegments: 2 }).translate(0, 0, -depth / 2);

const MAKE = {
    '🍔'(g) {
        const bun = glow(0xe0a04a);
        g.add(
            mesh(new CylinderGeometry(0.44, 0.4, 0.16, 20), bun, 0, -0.26, 0),
            mesh(new CylinderGeometry(0.47, 0.47, 0.05, 20), glow(0x4caf50), 0, -0.15, 0),
            mesh(new CylinderGeometry(0.45, 0.45, 0.13, 20), glow(0x6b3a1e), 0, -0.06, 0),
            tilt(part(glow(0xffc93c), 0, 0.02, 0, 0.74, 0.03, 0.74), 0, Math.PI / 4, 0),
            mesh(new CylinderGeometry(0.46, 0.46, 0.05, 20), glow(0xd9412b), 0, 0.06, 0),
            squash(mesh(new SphereGeometry(0.45, 20, 10, 0, Math.PI * 2, 0, Math.PI / 2), bun, 0, 0.09, 0), 1, 0.72, 1),
        );
        [[0.15, 0.1], [-0.18, 0.05], [0.02, -0.2], [-0.05, 0.22], [0.25, -0.12]].forEach(([x, z]) => g.add(squash(mesh(new SphereGeometry(0.03, 6, 4), lambert(0xfff3d6), x, 0.4 - (x * x + z * z) * 0.9, z), 1, 0.5, 1.6)));
    },
    '🍕'(g) {
        const slice = new Group();
        // a wedge lying flat with its crust toward −z, then stood up to face the camera, crust on top
        slice.add(
            mesh(new CylinderGeometry(0.95, 0.95, 0.07, 10, 1, false, Math.PI - 0.42, 0.84), glow(0xf6c445), 0, 0, 0.5),
            mesh(new CylinderGeometry(0.99, 0.99, 0.13, 10, 1, true, Math.PI - 0.42, 0.84), glow(0xc98a3a), 0, 0, 0.5),
        );
        [[0, 0.72], [0.2, 0.5], [-0.14, 0.42], [0.02, 0.22]].forEach(([x, from]) => slice.add(mesh(new CylinderGeometry(0.09, 0.09, 0.03, 10), glow(0xc0392b), x, 0.045, 0.5 - from)));
        g.add(tilt(slice, Math.PI / 2 - 0.25, 0, 0));
    },
    '🍟'(g) {
        g.add(mesh(new CylinderGeometry(0.36, 0.26, 0.52, 4, 1), glow(0xd92b2b), 0, -0.2, 0));
        g.children[0].rotation.y = Math.PI / 4;
        g.children[0].scale.z = 0.6;
        for (let i = 0; i < 7; i++) {
            g.add(tilt(part(glow(0xffd04a), -0.24 + i * 0.08, 0.2 + (i % 3) * 0.06, (i % 2 ? 0.05 : -0.05), 0.07, 0.5, 0.07), 0, 0, (i - 3) * 0.07));
        }
    },
    '🌯'(g) {
        const wrap = new Group();
        wrap.add(
            mesh(new CylinderGeometry(0.22, 0.17, 0.9, 14), glow(0xe8cf9a), 0, 0, 0),
            mesh(new CylinderGeometry(0.2, 0.175, 0.46, 14), lambert(0xd9dde2), 0, -0.24, 0),
            mesh(new SphereGeometry(0.19, 12, 8), glow(0x4caf50), 0, 0.44, 0),
            mesh(new SphereGeometry(0.09, 8, 6), glow(0xd9412b), 0.08, 0.52, 0.06),
            mesh(new SphereGeometry(0.09, 8, 6), glow(0x8a5a2b), -0.09, 0.52, -0.03),
        );
        g.add(tilt(wrap, 0, 0, 0.45));
    },
    '🍗'(g) {
        const leg = new Group();
        leg.add(
            squash(mesh(new SphereGeometry(0.34, 16, 12), glow(0xb9692a), 0, 0.16, 0), 1, 1.25, 1),
            mesh(new CylinderGeometry(0.06, 0.07, 0.42, 10), lambert(0xfff6e6), 0, -0.36, 0),
            mesh(new SphereGeometry(0.085, 8, 6), lambert(0xfff6e6), -0.06, -0.58, 0),
            mesh(new SphereGeometry(0.085, 8, 6), lambert(0xfff6e6), 0.06, -0.58, 0),
        );
        g.add(tilt(leg, 0, 0, -0.5));
    },
    // kofta on a skewer: three fingers of grilled mince with the marks of the grill, a little parsley
    '🍢'(g) {
        const skewer = new Group();
        const meat = glazed(0x7a4424);
        const mark = lambert(0x2e1a0e);
        skewer.add(
            mesh(new CylinderGeometry(0.022, 0.022, 1.24, 8), standard(0xd9dde2, { roughness: 0.25, metalness: 0.9 }), 0, 0, 0),
            mesh(new TorusGeometry(0.06, 0.018, 6, 12), standard(0xd9dde2, { roughness: 0.25, metalness: 0.9 }), 0, 0.66, 0),
        );
        [-0.34, -0.02, 0.3].forEach((y, i) => {
            const finger = squash(mesh(new SphereGeometry(0.15, 14, 10), meat, 0, y, 0), 1 + (i % 2) * 0.08, 1.05, 1);
            skewer.add(finger);
            [-0.07, 0, 0.07].forEach((at) => skewer.add(tilt(mesh(new TorusGeometry(0.152, 0.012, 5, 14), mark, 0, y + at, 0), Math.PI / 2 + 0.25, 0, 0)));
        });
        skewer.add(squash(mesh(new SphereGeometry(0.06, 8, 6), glow(0x3f9e55), 0.1, -0.5, 0.1), 1.4, 0.5, 1), squash(mesh(new SphereGeometry(0.05, 8, 6), glow(0x4fb565), -0.11, 0.12, 0.11), 1.3, 0.5, 1));
        g.add(tilt(skewer, 0, 0, -0.62));
    },
    // hawawshi: a half and a quarter of baladi bread, toasted, the spiced mince showing at the cut
    '🥙'(g) {
        const bread = glazed(0xc98f45, 0.6);
        const toast = lambert(0x8a5a26);
        const mince = glazed(0x5e2f18, 0.5);
        const piece = (arc) => {
            const wedge = new Group();
            wedge.add(
                mesh(new CylinderGeometry(0.5, 0.5, 0.055, 22, 1, false, 0, arc), bread, 0, 0.075, 0),
                mesh(new CylinderGeometry(0.47, 0.47, 0.1, 22, 1, false, 0, arc), mince, 0, 0, 0),
                mesh(new CylinderGeometry(0.5, 0.5, 0.055, 22, 1, false, 0, arc), bread, 0, -0.075, 0),
            );
            for (let i = 0; i < 5; i++) {
                const angle = arc * (0.15 + i * 0.17);
                const r = 0.16 + (i % 3) * 0.11;
                wedge.add(mesh(new CylinderGeometry(0.05 + (i % 2) * 0.02, 0.05, 0.012, 8), toast, Math.sin(angle) * r, 0.105, Math.cos(angle) * r));
            }

            return wedge;
        };
        const half = tilt(piece(Math.PI), Math.PI / 2 - 0.3, 0, Math.PI / 2);
        half.position.set(-0.08, -0.08, 0);
        const quarter = tilt(piece(Math.PI / 2), Math.PI / 2 - 0.55, 0.5, Math.PI / 2 + 0.5);
        quarter.position.set(0.16, 0.02, 0.2);
        g.add(half, quarter);
    },
    // sausage: two grilled links, bent, tied at the ends
    '🌭'(g) {
        const skin = glazed(0x9a3a22, 0.3);
        const tie = lambert(0x5a1f12);
        const mark = lambert(0x3a140c);
        const link = (x, y, turn) => {
            const one = new Group();
            one.add(mesh(new TorusGeometry(0.42, 0.105, 10, 20, 1.7), skin, 0, -0.42, 0));
            [0, 1.7].forEach((angle) => one.add(
                mesh(new SphereGeometry(0.105, 10, 8), skin, Math.cos(angle) * 0.42, Math.sin(angle) * 0.42 - 0.42, 0),
                mesh(new SphereGeometry(0.04, 6, 5), tie, Math.cos(angle + (angle ? 0.3 : -0.3)) * 0.42, Math.sin(angle + (angle ? 0.3 : -0.3)) * 0.42 - 0.42, 0),
            ));
            [0.45, 0.85, 1.25].forEach((angle) => one.add(tilt(mesh(new TorusGeometry(0.108, 0.01, 5, 12), mark, Math.cos(angle) * 0.42, Math.sin(angle) * 0.42 - 0.42, 0), Math.PI / 2, 0, angle)));
            one.position.set(x, y, 0);
            one.rotation.z = turn;

            return one;
        };
        g.add(link(-0.2, 0.14, 0.55), link(-0.06, -0.12, 0.72));
    },
    '☕'(g) {
        g.add(
            mesh(new CylinderGeometry(0.36, 0.27, 0.56, 20), lambert(0xffffff), 0, 0, 0),
            mesh(new CylinderGeometry(0.335, 0.335, 0.02, 20), glow(0x5a3418), 0, 0.275, 0),
            tilt(mesh(new TorusGeometry(0.17, 0.045, 8, 16, Math.PI), lambert(0xffffff), 0.33, 0, 0), 0, 0, -Math.PI / 2),
            mesh(new CylinderGeometry(0.5, 0.42, 0.05, 20), lambert(0xf1f1f1), 0, -0.31, 0),
        );
    },
    '🥐'(g) {
        const gold = glow(0xd9993f);
        const roll = new Group();
        [-2, -1, 0, 1, 2].forEach((i) => {
            const angle = i * 0.42;
            const bump = mesh(new SphereGeometry(0.24 - Math.abs(i) * 0.045, 12, 8), gold, Math.sin(angle) * 0.42, Math.cos(angle) * 0.42 - 0.3, 0);
            bump.scale.set(1, 1.15, 1);
            bump.rotation.z = -angle;
            roll.add(bump);
        });
        g.add(roll);
    },
    '🍩'(g) {
        const donut = new Group();
        donut.add(
            mesh(new TorusGeometry(0.3, 0.17, 12, 24), glow(0xd9a05b), 0, 0, 0),
            squash(mesh(new TorusGeometry(0.3, 0.175, 10, 24), glow(0xff7fb0), 0, 0, 0.045), 1, 1, 0.75),
        );
        [0xffffff, 0x4fc3f7, 0xffd54a, 0x8bc34a, 0xffffff, 0x4fc3f7, 0xffd54a].forEach((color, i) => {
            const angle = (i / 7) * Math.PI * 2;
            donut.add(tilt(part(lambert(color), Math.cos(angle) * 0.3, Math.sin(angle) * 0.3, 0.17, 0.09, 0.03, 0.03), 0, 0, angle * 2.3));
        });
        g.add(tilt(donut, -0.5, 0, 0));
    },
    '🧁'(g) {
        g.add(
            mesh(new CylinderGeometry(0.34, 0.24, 0.36, 12), glow(0x4fc3f7), 0, -0.3, 0),
            mesh(new SphereGeometry(0.36, 16, 10), glow(0xfff1e0), 0, -0.06, 0),
            mesh(new SphereGeometry(0.27, 16, 10), glow(0xfff1e0), 0, 0.2, 0),
            mesh(new SphereGeometry(0.16, 12, 8), glow(0xfff1e0), 0, 0.4, 0),
            mesh(new SphereGeometry(0.09, 10, 8), glow(0xd92b2b, 0.4), 0, 0.55, 0),
        );
    },
    '🍪'(g) {
        const cookie = new Group();
        cookie.add(mesh(new CylinderGeometry(0.46, 0.46, 0.12, 20), glow(0xd9a05b), 0, 0, 0));
        [[0.2, 0.1], [-0.18, 0.2], [0.02, -0.22], [-0.24, -0.1], [0.28, -0.18], [0, 0.02]].forEach(([x, z]) => cookie.add(mesh(new SphereGeometry(0.07, 8, 6), lambert(0x4a2a14), x, 0.06, z)));
        g.add(tilt(cookie, 1.1, 0, 0));
    },
    '⭐'(g) {
        const shape = new Shape();
        for (let i = 0; i < 10; i++) {
            const r = i % 2 ? 0.22 : 0.5;
            const angle = (i / 10) * Math.PI * 2 + Math.PI / 2;
            i ? shape.lineTo(Math.cos(angle) * r, Math.sin(angle) * r) : shape.moveTo(Math.cos(angle) * r, Math.sin(angle) * r);
        }
        shape.closePath();
        g.add(mesh(extruded(shape, 0.14), lambert(0xffd23c, { emissive: 0xffa800, emissiveIntensity: 0.7 })));
    },
    '🌶️'(g) {
        const red = lambert(0xe01e1e, { emissive: 0x8a0a0a, emissiveIntensity: 0.6 });
        const chili = new Group();
        chili.add(
            mesh(new SphereGeometry(0.17, 12, 8), red, 0, 0.26, 0),
            tilt(mesh(new ConeGeometry(0.17, 0.62, 12), red, 0, -0.04, 0), Math.PI, 0, 0),
            tilt(mesh(new ConeGeometry(0.09, 0.3, 10), red, 0.05, -0.42, 0), Math.PI, 0, 0.35),
            mesh(new CylinderGeometry(0.1, 0.17, 0.08, 10), glow(0x2e9e4a), 0, 0.42, 0),
            tilt(mesh(new CylinderGeometry(0.035, 0.035, 0.22, 8), glow(0x2e9e4a), 0.04, 0.54, 0), 0, 0, -0.4),
        );
        g.add(tilt(chili, 0, 0, 0.6));
    },
    '❤️'(g) {
        const shape = new Shape();
        shape.moveTo(0, -0.42);
        shape.bezierCurveTo(-0.62, 0, -0.5, 0.5, -0.24, 0.46);
        shape.bezierCurveTo(-0.1, 0.46, 0, 0.36, 0, 0.26);
        shape.bezierCurveTo(0, 0.36, 0.1, 0.46, 0.24, 0.46);
        shape.bezierCurveTo(0.5, 0.5, 0.62, 0, 0, -0.42);
        g.add(mesh(extruded(shape, 0.2), lambert(0xff3b5c, { emissive: 0xc2143a, emissiveIntensity: 0.6 })));
    },
};

/** The model of an emoji the games use (a plain ball for one that has none). */
export function model(char) {
    const group = new Group();
    if (MAKE[char]) {
        MAKE[char](group);
    } else {
        group.add(mesh(new SphereGeometry(0.4, 14, 10), glow(0xffc93c)));
    }

    return group;
}

/** A pool of models by emoji, so a round does not keep building them. */
export function models(scene) {
    const pool = {};

    return {
        take(char) {
            const object = pool[char]?.pop() ?? model(char);
            object.userData.char = char;
            object.visible = true;
            object.rotation.set(0, 0, 0);
            object.scale.setScalar(1);
            scene.add(object);

            return object;
        },
        give(object) {
            scene.remove(object);
            (pool[object.userData.char] ??= []).push(object);
        },
    };
}
