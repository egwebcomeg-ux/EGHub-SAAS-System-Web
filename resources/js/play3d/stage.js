/*
 * What the three 3D scenes of «العب واكسب» share: one WebGL canvas under the game's own canvas (which keeps the
 * floating texts), pictures drawn in code as textures, and the restaurant's identity (its colour, its logo in a white
 * disc, its name).
 */
import {
    BoxGeometry, CanvasTexture, Color, Mesh, MeshLambertMaterial, RepeatWrapping, SRGBColorSpace, Vector3, WebGLRenderer,
} from 'three';

export const FONT = "Cairo, 'Segoe UI', Tahoma, sans-serif";
export const lerp = (a, b, t) => a + (b - a) * t;
export const clamp = (value, min, max) => Math.max(min, Math.min(max, value));
export const between = (a, b) => a + Math.random() * (b - a);
export const pick = (list) => list[Math.floor(Math.random() * list.length)];
export const lambert = (color, options = {}) => new MeshLambertMaterial({ color, ...options });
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
        renderer, accent, accentCss, onAccent, brand, cafe, sprite, size, drawLogo, branded,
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
                renderer.setPixelRatio(Math.min(2, window.devicePixelRatio || 1));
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
