/*
 * What the three 3D scenes of «العب واكسب» share: one WebGL canvas under the game's own canvas (which keeps the
 * floating texts), pictures drawn in code as textures, and the restaurant's identity (its colour, its logo in a white
 * disc, its name).
 *
 * The look they share too: tone mapping, an environment for the glossy (PBR) materials to reflect, a colour
 * grade and a vignette per scene, and a watchdog that turns the costly parts (reflections, light shafts, full
 * resolution) off on a phone that cannot keep up.
 */
import {
    AdditiveBlending, BoxGeometry, CanvasTexture, Color, DoubleSide, Mesh, MeshBasicMaterial,
    MeshLambertMaterial, MeshStandardMaterial, NeutralToneMapping, PMREMGenerator, RepeatWrapping, SRGBColorSpace, Vector3, WebGLRenderer,
} from 'three';
import { RoomEnvironment } from 'three/examples/jsm/environments/RoomEnvironment.js';

export const FONT = "Cairo, 'Segoe UI', Tahoma, sans-serif";
export const lerp = (a, b, t) => a + (b - a) * t;
export const clamp = (value, min, max) => Math.max(min, Math.min(max, value));
export const between = (a, b) => a + Math.random() * (b - a);
export const pick = (list) => list[Math.floor(Math.random() * list.length)];
export const lambert = (color, options = {}) => new MeshLambertMaterial({ color, ...options });
let surroundings = null;
/** A physically based material: it reflects the stage's environment (paint, metal, glass, glazed things). */
export const standard = (color, options = {}) => new MeshStandardMaterial({ color, roughness: 0.6, metalness: 0, envMap: surroundings, envMapIntensity: 0.8, ...options });
/** Light you can see in the air (a cone under a lamp, a shaft from a window): added on top of what is behind it. */
export const beam = (color, opacity) => new MeshBasicMaterial({ color, transparent: true, opacity, blending: AdditiveBlending, depthWrite: false, side: DoubleSide, toneMapped: false });
/** 0 → 1, eased at both ends. */
export const smooth = (t) => t * t * (3 - 2 * t);
export const mesh = (geometry, material, x = 0, y = 0, z = 0) => {
    const m = new Mesh(geometry, material);
    m.position.set(x, y, z);

    return m;
};
const unitBox = new BoxGeometry(1, 1, 1);
/** A box of a given size at a given place (one shared geometry). */
export const part = (material, x, y, z, sx, sy, sz) => {
    const m = mesh(unitBox, material, x, y, z);
    m.scale.set(sx, sy, sz);

    return m;
};

/** A picture drawn in code, as a texture. */
export function texture(width, height, draw, repeat = false) {
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    draw(canvas.getContext('2d'), width, height);
    const map = new CanvasTexture(canvas);
    map.colorSpace = SRGBColorSpace;
    map.anisotropy = 4;
    if (repeat) {
        map.wrapS = map.wrapT = RepeatWrapping;
    }
    map.userData = { canvas, draw };

    return map;
}

/** A grainy surface as a normal map: heights drawn in grey, turned into slopes. */
export function bumps(size, draw, strength = 2.2) {
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = size;
    const c = canvas.getContext('2d');
    draw(c, size);
    const heights = c.getImageData(0, 0, size, size).data;
    const out = c.createImageData(size, size);
    const at = (x, y) => heights[(((y + size) % size) * size + ((x + size) % size)) * 4] / 255;
    for (let y = 0; y < size; y++) {
        for (let x = 0; x < size; x++) {
            const dx = (at(x - 1, y) - at(x + 1, y)) * strength;
            const dy = (at(x, y - 1) - at(x, y + 1)) * strength;
            const length = Math.hypot(dx, dy, 1);
            const i = (y * size + x) * 4;
            out.data[i] = (dx / length * 0.5 + 0.5) * 255;
            out.data[i + 1] = (dy / length * 0.5 + 0.5) * 255;
            out.data[i + 2] = (1 / length * 0.5 + 0.5) * 255;
            out.data[i + 3] = 255;
        }
    }
    c.putImageData(out, 0, 0);
    const map = new CanvasTexture(canvas);
    map.wrapS = map.wrapT = RepeatWrapping;

    return map;
}

export function fitText(c, text, x, y, maxWidth, size, weight = 800) {
    let px = size;
    do {
        c.font = `${weight} ${px}px ${FONT}`;
        px -= 2;
    } while (c.measureText(text).width > maxWidth && px > 12);
    c.fillText(text, x, y);
}

/** Creates the canvas and the renderer once. Throws when the phone has no WebGL. */
export function createStage({ canvas: host, colors, logo, brand, cafe, sprite }) {
    const canvas = document.createElement('canvas');
    canvas.style.cssText = 'position:absolute;left:0;flex:none;pointer-events:none';
    host.style.position = 'relative';
    host.style.zIndex = '1';
    host.parentNode.insertBefore(canvas, host);
    let renderer;
    try {
        renderer = new WebGLRenderer({ canvas, antialias: true, powerPreference: 'high-performance' });
    } catch (error) {
        canvas.remove();
        throw error;
    }

    // the neutral curve keeps a brand's colour what it is
    renderer.toneMapping = NeutralToneMapping;
    renderer.toneMappingExposure = 1;
    const pmrem = new PMREMGenerator(renderer);
    const env = pmrem.fromScene(new RoomEnvironment(), 0.04).texture;
    pmrem.dispose();
    surroundings = env;
    // starts at full quality; a phone that stays under about 30 pictures a second loses the costly parts
    // (play_quality = high in the browser's storage keeps them on whatever the speed: for looking at the full picture)
    const quality = { high: true, kept: false, frames: 0, spent: 0, last: 0 };
    try {
        quality.kept = localStorage.getItem('play_quality') === 'high';
    } catch {
        // private mode
    }
    let grade = '';

    const accent = new Color(colors.accent);
    const accentCss = `#${accent.getHexString()}`;
    const onAccent = accent.r * 0.299 + accent.g * 0.587 + accent.b * 0.114 > 0.62 ? '#1b1b1b' : '#ffffff';
    const size = { w: 0, h: 0, top: -1 };
    const point = new Vector3();
    const late = [];

    /** The logo in a white disc (the brand's first letter when there is no logo). */
    const drawLogo = (c, x, y, r) => {
        c.fillStyle = '#fff';
        c.beginPath();
        c.arc(x, y, r, 0, Math.PI * 2);
        c.fill();
        if (logo?.complete && logo.naturalWidth) {
            c.save();
            c.beginPath();
            c.arc(x, y, r * 0.9, 0, Math.PI * 2);
            c.clip();
            const scale = Math.min((r * 1.7) / logo.naturalWidth, (r * 1.7) / logo.naturalHeight);
            c.drawImage(logo, x - (logo.naturalWidth * scale) / 2, y - (logo.naturalHeight * scale) / 2, logo.naturalWidth * scale, logo.naturalHeight * scale);
            c.restore();
        } else {
            c.fillStyle = accentCss;
            c.textAlign = 'center';
            c.textBaseline = 'middle';
            c.font = `900 ${r * 1.2}px ${FONT}`;
            c.fillText([...brand.trim()][0] || '★', x, y + r * 0.06);
        }
    };
    const redraw = () => late.forEach((map) => {
        const c = map.userData.canvas.getContext('2d');
        c.clearRect(0, 0, map.userData.canvas.width, map.userData.canvas.height);
        map.userData.draw(c, map.userData.canvas.width, map.userData.canvas.height);
        map.needsUpdate = true;
    });
    // the Arabic font and the logo may arrive after a picture was first drawn
    document.fonts?.load?.(`800 40px ${FONT}`, 'العب واكسب').then(redraw).catch(() => {});
    logo?.addEventListener?.('load', redraw);
    /** A picture with the brand's name or logo in it: drawn again when the font or the logo arrives. */
    const branded = (width, height, draw, repeat = false) => {
        const map = texture(width, height, draw, repeat);
        late.push(map);

        return map;
    };

    return {
        renderer, accent, accentCss, onAccent, brand, logo, cafe, sprite, size, drawLogo, branded, env, quality,
        /** Once a picture: times it, and after a slow second and a half gives up the costly parts for good. */
        frame() {
            const now = performance.now();
            const took = now - quality.last;
            quality.last = now;
            if (!quality.high || quality.kept || took > 400) {
                return;
            }
            quality.frames += 1;
            // the first pictures of a scene compile its shaders: not counted
            if (quality.frames > 20) {
                quality.spent += took;
                if (quality.frames === 65) {
                    if (quality.spent / 45 > 34) {
                        quality.high = false;
                        size.w = 0;
                    }
                    quality.frames = 20;
                    quality.spent = 0;
                }
            }
        },
        /** The scene's colour grade (a CSS filter on the 3D canvas) and its exposure. */
        grade(filter, exposure = 1) {
            renderer.toneMappingExposure = exposure;
            if (filter !== grade) {
                grade = filter;
                canvas.style.filter = filter;
            }
        },
        /** Darkens the corners, on the game's own canvas (over the 3D picture, under the floating texts). */
        vignette(ctx, view, strength) {
            const shade = ctx.createRadialGradient(view.w / 2, view.h / 2, Math.min(view.w, view.h) * 0.45, view.w / 2, view.h / 2, Math.hypot(view.w, view.h) * 0.6);
            shade.addColorStop(0, 'rgba(0, 0, 0, 0)');
            shade.addColorStop(1, `rgba(0, 0, 0, ${strength})`);
            ctx.fillStyle = shade;
            ctx.fillRect(0, 0, view.w, view.h);
        },
        logoMap: branded(128, 128, (c, w) => drawLogo(c, w / 2, w / 2, w / 2 - 4)),
        /** Sizes the canvas to the game's and the camera to the screen (fov: a function of the aspect, optional). */
        fit(view, camera, fov = null) {
            if (view.w !== size.w || view.h !== size.h || size.top !== host.offsetTop) {
                size.w = view.w;
                size.h = view.h;
                size.top = host.offsetTop;
                canvas.style.top = `${size.top}px`;
                canvas.style.width = `${view.w}px`;
                canvas.style.height = `${view.h}px`;
                renderer.setPixelRatio(Math.min(quality.high ? 2 : 1.25, window.devicePixelRatio || 1));
                renderer.setSize(view.w, view.h, false);
            }
            const aspect = view.w / Math.max(1, view.h);
            if (camera.aspect !== aspect) {
                camera.aspect = aspect;
                if (fov) {
                    camera.fov = fov(aspect);
                }
                camera.updateProjectionMatrix();
            }
        },
        /** Where a point of the scene is on the screen, in the game canvas's own pixels. */
        onScreen(camera, x, y, z) {
            point.set(x, y, z).project(camera);

            return [((point.x + 1) / 2) * size.w, ((1 - point.y) / 2) * size.h];
        },
    };
}
