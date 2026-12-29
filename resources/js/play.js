/*
 * «العب واكسب» — the restaurant's game page (resources/views/menu/play.blade.php, Menu\GameController).
 *
 * One small engine (canvas, 3 hearts, a timer, points, sounds made in code) and three skill games on it:
 *   catch — drag a basket under what falls;  run — three lanes, swipe to dodge and jump;  tap — tap orders before
 *   they go cold.
 * Everything is drawn in code (emoji for the food, the restaurant's colours from the page's theme), so a restaurant
 * needs no artwork. The browser only reports the score: the server keeps the round's start, cuts a score that is too
 * high for the time played, and decides the prize.
 */

const root = document.querySelector('[data-play]');
if (root) {
    start(root);
}

function start(root) {
    const cfg = JSON.parse(root.dataset.config);
    const T = cfg.texts;
    const $ = (selector) => document.querySelector(selector);
    const intro = $('[data-play-intro]');
    const result = $('[data-play-result]');
    const stage = $('[data-play-stage]');
    const canvas = $('[data-play-canvas]');
    const form = $('[data-play-form]');
    const errorBox = $('[data-play-error]');
    const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
    const store = {
        get(key) {
            try { return localStorage.getItem(key); } catch { return null; }
        },
        set(key, value) {
            try { localStorage.setItem(key, value); } catch { /* private mode: the game still works */ }
        },
    };
    let guest = null;
    let busy = false;

    const device = (() => {
        let id = store.get('play_device');
        if (!/^[a-f0-9-]{36}$/.test(id || '')) {
            id = crypto.randomUUID ? crypto.randomUUID() : 'xxxxxxxx-xxxx-4xxx-8xxx-xxxxxxxxxxxx'.replace(/x/g, () => Math.floor(Math.random() * 16).toString(16));
            store.set('play_device', id);
        }
        return id;
    })();

    if (form) {
        form.elements.name.value = store.get('play_name') || '';
        form.elements.phone.value = store.get('play_phone') || '';
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            guest = { name: form.elements.name.value.trim(), phone: form.elements.phone.value.trim(), consent: form.elements.consent.checked };
            begin();
        });
    }
    if (cfg.try) {
        // the owner's try link: a round with no name, nothing sent and nothing won
        guest = {};
        $('[data-play-try] [data-play-start]')?.addEventListener('click', begin);
    }
    $('[data-play-again]')?.addEventListener('click', begin);
    $('[data-play-code]')?.addEventListener('click', (event) => {
        const button = event.currentTarget;
        navigator.clipboard?.writeText(button.dataset.code).then(() => {
            button.textContent = T.copied;
            setTimeout(() => { button.textContent = button.dataset.code; }, 1200);
        }).catch(() => {});
    });

    function showError(message) {
        if (errorBox) {
            errorBox.textContent = message;
            errorBox.hidden = !message;
        }
        const note = $('[data-play-note]');
        if (note && !result.hidden) {
            note.textContent = message;
            note.hidden = !message;
        }
    }

    async function post(url, body) {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
            body: JSON.stringify(body),
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            throw new Error(data.errors ? Object.values(data.errors)[0][0] : (data.message || T.failed));
        }
        return data;
    }

    /** A round: ask the server for it (prize or board), play, send the score, show what came back. */
    async function begin() {
        if (busy || !guest) {
            return;
        }
        busy = true;
        showError('');
        audio.unlock();
        if (cfg.try) {
            const points = await play('prize');
            stage.hidden = true;
            busy = false;
            show({ score: points, stars: cfg.stars.filter((from) => points >= from).length, tried: true }, points);
            return;
        }
        let round;
        try {
            round = await post(cfg.startUrl, { ...guest, device });
        } catch (error) {
            busy = false;
            showError(error instanceof TypeError ? T.failed : error.message);
            return;
        }
        store.set('play_name', guest.name);
        store.set('play_phone', guest.phone);
        const score = await play(round.mode);
        let outcome = null;
        for (let attempt = 0; attempt < 3 && !outcome; attempt++) {
            try {
                outcome = await post(cfg.finishUrl.replace('__TOKEN__', round.token), { score });
            } catch {
                await new Promise((resolve) => setTimeout(resolve, 1500));
            }
        }
        stage.hidden = true;
        busy = false;
        show(outcome, score);
    }

    function show(outcome, score) {
        intro.hidden = true;
        result.hidden = false;
        window.scrollTo(0, 0);
        const note = $('[data-play-note]');
        const prizeBox = $('[data-play-prize]');
        const rank = $('[data-play-rank]');
        $('[data-play-score]').textContent = outcome ? outcome.score : score;
        document.querySelectorAll('[data-play-stars] .play-star').forEach((star, i) => star.classList.toggle('on', !!outcome && i < outcome.stars));
        prizeBox.hidden = true;
        note.hidden = true;
        rank.hidden = true;
        if (!outcome) {
            note.textContent = T.failed;
            note.hidden = false;
            return;
        }
        if (outcome.rank) {
            rank.textContent = T.rank.replace('__R__', outcome.rank);
            rank.hidden = false;
        }
        if (outcome.prize) {
            prizeBox.hidden = false;
            $('[data-play-prize-head]').textContent = outcome.prize.win ? `🎉 ${T.won}` : '';
            $('[data-play-prize-label]').textContent = outcome.prize.win ? outcome.prize.label : `${outcome.prize.label} 🙂`;
            const codeBox = $('[data-play-code-box]');
            codeBox.hidden = !outcome.prize.win;
            if (outcome.prize.win) {
                const code = $('[data-play-code]');
                code.textContent = outcome.prize.code;
                code.dataset.code = outcome.prize.code;
                $('[data-play-until]').textContent = outcome.prize.until ? T.until.replace('__D__', outcome.prize.until) : '';
                $('[data-play-use]').href = outcome.prize.url;
                audio.win();
            }
        } else if (outcome.tried) {
            note.textContent = T.tried;
            note.hidden = false;
        } else {
            note.textContent = T.scoreOnly + (outcome.next ? ` ${T.next.replace('__D__', outcome.next)}` : '');
            note.hidden = false;
        }
        const board = $('[data-play-board]');
        if (outcome.board?.length) {
            board.hidden = false;
            $('[data-play-board-list]').replaceChildren(...outcome.board.map((row, i) => {
                const li = document.createElement('li');
                li.className = 'flex items-center gap-3 py-2';
                [['w-6 shrink-0 text-center font-black', i + 1], ['min-w-0 flex-1 truncate font-bold', row.name], ['shrink-0 font-black tabular-nums', row.score]].forEach(([cls, text]) => {
                    const span = document.createElement('span');
                    span.className = cls;
                    span.textContent = text;
                    li.append(span);
                });
                return li;
            }));
        }
    }

    // ───────────────────────────── sound (made in code, no files) ─────────────────────────────
    const audio = {
        ctx: null,
        muted: store.get('play_mute') === '1',
        unlock() {
            if (!this.ctx) {
                const Ctx = window.AudioContext || window.webkitAudioContext;
                this.ctx = Ctx ? new Ctx() : null;
            }
            this.ctx?.resume?.();
        },
        tone(frequency, seconds = 0.09, type = 'sine', volume = 0.09, delay = 0) {
            if (this.muted || !this.ctx) {
                return;
            }
            const at = this.ctx.currentTime + delay;
            const oscillator = this.ctx.createOscillator();
            const gain = this.ctx.createGain();
            oscillator.type = type;
            oscillator.frequency.setValueAtTime(frequency, at);
            gain.gain.setValueAtTime(volume, at);
            gain.gain.exponentialRampToValueAtTime(0.0001, at + seconds);
            oscillator.connect(gain).connect(this.ctx.destination);
            oscillator.start(at);
            oscillator.stop(at + seconds + 0.02);
        },
        good(step = 0) { this.tone(520 + Math.min(step, 12) * 30, 0.08, 'triangle'); },
        gold() { this.tone(880, 0.09, 'triangle'); this.tone(1320, 0.12, 'triangle', 0.08, 0.07); },
        bad() { this.tone(150, 0.22, 'sawtooth', 0.1); },
        tick() { this.tone(660, 0.07, 'square', 0.05); },
        go() { this.tone(990, 0.2, 'square', 0.06); },
        win() { [523, 659, 784, 1047].forEach((f, i) => this.tone(f, 0.16, 'triangle', 0.09, i * 0.11)); },
    };
    const muteButton = $('[data-play-mute]');
    const paintMute = () => { muteButton.textContent = audio.muted ? '🔇' : '🔊'; };
    paintMute();
    muteButton.addEventListener('click', () => {
        audio.muted = !audio.muted;
        store.set('play_mute', audio.muted ? '1' : '0');
        paintMute();
    });

    // ───────────────────────────── the engine ─────────────────────────────
    const FOOD = cfg.cafe ? ['☕', '🥐', '🍩', '🧁', '🍪'] : ['🍔', '🍕', '🍟', '🌯', '🍗'];
    const GOLD = '⭐';
    const BAD = '🌶️';
    const HEART = '❤️';
    const lerp = (a, b, t) => a + (b - a) * t;
    const clamp = (value, min, max) => Math.max(min, Math.min(max, value));
    const pick = (list) => list[Math.floor(Math.random() * list.length)];
    const style = getComputedStyle(document.documentElement);
    const colors = {
        accent: style.getPropertyValue('--menu-accent').trim() || '#F26522',
        accentText: style.getPropertyValue('--menu-accent-text').trim() || '#fff',
        back: style.getPropertyValue('--menu-secondary').trim() || '#0A2540',
    };
    const logo = cfg.logo ? Object.assign(new Image(), { src: cfg.logo }) : null;
    const sprites = new Map();

    /** An emoji as a small picture drawn once: much faster than text on every frame, and the same size everywhere. */
    function sprite(char) {
        if (!sprites.has(char)) {
            const size = 128;
            const picture = document.createElement('canvas');
            picture.width = picture.height = size;
            const c = picture.getContext('2d');
            c.font = `${size * 0.78}px "Apple Color Emoji", "Segoe UI Emoji", "Noto Color Emoji", sans-serif`;
            c.textAlign = 'center';
            c.textBaseline = 'middle';
            c.fillText(char, size / 2, size / 2 + size * 0.04);
            sprites.set(char, picture);
        }
        return sprites.get(char);
    }

    /** A filled rounded box (a plain one on the few old phones without roundRect). */
    function rounded(ctx, x, y, w, h, radii) {
        ctx.beginPath();
        ctx.roundRect ? ctx.roundRect(x, y, w, h, radii) : ctx.rect(x, y, w, h);
        ctx.fill();
    }

    /** Plays one round and resolves with its score. */
    function play(mode) {
        return new Promise((resolve) => {
            const ctx = canvas.getContext('2d');
            const hud = {
                score: $('[data-play-hud-score]'), combo: $('[data-play-hud-combo]'), mode: $('[data-play-hud-mode]'),
                hearts: $('[data-play-hud-hearts]'), time: $('[data-play-hud-time]'), count: $('[data-play-count]'),
            };
            stage.hidden = false;
            hud.mode.textContent = mode === 'prize' ? T.prizeRound : T.scoreRound;
            const view = { w: 0, h: 0 };
            const resize = () => {
                const ratio = Math.min(2, window.devicePixelRatio || 1);
                const box = canvas.getBoundingClientRect();
                view.w = box.width;
                view.h = box.height;
                canvas.width = Math.round(box.width * ratio);
                canvas.height = Math.round(box.height * ratio);
                ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
                // "+3" reads left to right even on an Arabic page (sizing the canvas resets this)
                ctx.direction = 'ltr';
            };
            resize();
            const state = {
                mode, score: 0, hearts: 3, combo: 0, time: 0, over: false,
                // 0 → 1 over the prize round (or the first 45 seconds of a board round): how hard the game is now
                get level() { return Math.min(1, this.time / (mode === 'prize' ? cfg.seconds : 45)); },
                // keeps growing after that in a board round, so it always ends
                get extra() { return mode === 'prize' ? 0 : Math.max(0, (this.time - 45) / 60); },
            };
            const floats = [];
            const api = {
                ctx, view, state, colors, logo,
                draw(char, x, y, size, rotation = 0, alpha = 1) {
                    ctx.save();
                    ctx.globalAlpha = alpha;
                    ctx.translate(x, y);
                    if (rotation) {
                        ctx.rotate(rotation);
                    }
                    ctx.drawImage(sprite(char), -size / 2, -size / 2, size, size);
                    ctx.restore();
                },
                float(text, x, y, color = '#fff') {
                    floats.push({ text, x, y, color, life: 0.8 });
                },
                add(points, x, y, kind = 'good') {
                    state.score += points;
                    if (x !== undefined) {
                        api.float(`+${points}`, x, y, kind === 'gold' ? '#FFD54A' : '#fff');
                        kind === 'gold' ? audio.gold() : audio.good(state.combo);
                    }
                },
                hurt(x, y, text = T.ouch) {
                    state.hearts -= 1;
                    state.combo = 0;
                    api.float(text, x, y, '#FF6B6B');
                    audio.bad();
                    navigator.vibrate?.(120);
                    flash = 0.25;
                },
                heal(x, y) {
                    state.hearts = Math.min(3, state.hearts + 1);
                    api.float(HEART, x, y);
                    audio.gold();
                },
            };
            let flash = 0;
            const game = GAMES[cfg.game](api);
            const point = (event) => {
                const box = canvas.getBoundingClientRect();
                return [event.clientX - box.left, event.clientY - box.top];
            };
            const onDown = (event) => { event.preventDefault(); running && game.pointer('down', ...point(event)); };
            const onMove = (event) => { running && game.pointer('move', ...point(event)); };
            const onUp = (event) => { running && game.pointer('up', ...point(event)); };
            const onKey = (event) => {
                if (running && ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'Space'].includes(event.code)) {
                    event.preventDefault();
                    game.key(event.code);
                }
            };
            canvas.addEventListener('pointerdown', onDown);
            canvas.addEventListener('pointermove', onMove);
            canvas.addEventListener('pointerup', onUp);
            window.addEventListener('keydown', onKey);
            window.addEventListener('resize', resize);
            let running = false;
            let last = 0;
            let shownSecond = -1;

            const paintHud = () => {
                hud.score.textContent = state.score;
                hud.hearts.textContent = HEART.repeat(Math.max(0, state.hearts)) + '🤍'.repeat(Math.max(0, 3 - state.hearts));
                const second = mode === 'prize' ? Math.max(0, Math.ceil(cfg.seconds - state.time)) : Math.floor(state.time);
                if (second !== shownSecond) {
                    shownSecond = second;
                    hud.time.textContent = second;
                    if (mode === 'prize' && second <= 5 && second > 0 && running) {
                        audio.tick();
                    }
                }
                const multiplier = game.multiplier?.() ?? 1;
                hud.combo.hidden = multiplier < 2;
                hud.combo.textContent = `${T.combo} ×${multiplier}`;
            };

            const frame = (now) => {
                const dt = Math.min(0.05, (now - last) / 1000 || 0);
                last = now;
                if (running) {
                    state.time += dt;
                    game.update(dt);
                    if (state.hearts <= 0 || (mode === 'prize' && state.time >= cfg.seconds)) {
                        state.over = true;
                    }
                }
                ctx.fillStyle = colors.back;
                ctx.fillRect(0, 0, view.w, view.h);
                game.draw();
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                for (let i = floats.length - 1; i >= 0; i--) {
                    const f = floats[i];
                    f.life -= dt;
                    f.y -= 46 * dt;
                    if (f.life <= 0) {
                        floats.splice(i, 1);
                        continue;
                    }
                    ctx.globalAlpha = Math.min(1, f.life * 2.5);
                    if (f.text === HEART) {
                        api.draw(HEART, f.x, f.y, 30);
                    } else {
                        ctx.font = '900 22px Cairo, sans-serif';
                        ctx.fillStyle = f.color;
                        ctx.fillText(f.text, f.x, f.y);
                    }
                    ctx.globalAlpha = 1;
                }
                if (flash > 0) {
                    flash -= dt;
                    ctx.fillStyle = `rgba(255, 60, 60, ${Math.max(0, flash) * 1.2})`;
                    ctx.fillRect(0, 0, view.w, view.h);
                }
                paintHud();
                if (state.over) {
                    finish();
                    return;
                }
                requestAnimationFrame(frame);
            };

            const finish = () => {
                running = false;
                canvas.removeEventListener('pointerdown', onDown);
                canvas.removeEventListener('pointermove', onMove);
                canvas.removeEventListener('pointerup', onUp);
                window.removeEventListener('keydown', onKey);
                window.removeEventListener('resize', resize);
                hud.count.textContent = T.sending;
                hud.count.style.fontSize = '1.5rem';
                hud.count.hidden = false;
                setTimeout(() => {
                    hud.count.hidden = true;
                    hud.count.style.fontSize = '';
                    resolve(state.score);
                }, 500);
            };

            // 3 · 2 · 1 · go
            let count = 3;
            const countdown = () => {
                hud.count.hidden = false;
                hud.count.textContent = count > 0 ? count : T.go;
                count > 0 ? audio.tick() : audio.go();
                if (count-- > 0) {
                    setTimeout(countdown, 700);
                } else {
                    setTimeout(() => { hud.count.hidden = true; }, 450);
                    running = true;
                }
            };
            paintHud();
            last = performance.now();
            requestAnimationFrame(frame);
            countdown();
        });
    }

    // ───────────────────────────── the games ─────────────────────────────
    const GAMES = {
        /** Catch the order: a basket under what falls. Food 1–3 points, a star 5, the chili costs a heart. */
        catch({ ctx, view, state, colors, logo, draw, add, hurt, heal }) {
            const items = [];
            let x = view.w / 2;
            let target = x;
            let spawnIn = 0.4;
            let heartIn = 22;
            const basket = () => clamp(view.w * 0.27, 84, 132);
            const size = () => clamp(view.w * 0.13, 44, 62);
            const lineY = () => view.h - Math.max(70, view.h * 0.13);

            return {
                multiplier: () => (state.combo >= 10 ? 2 : 1),
                pointer(type, px) {
                    target = px;
                },
                key(code) {
                    target = clamp(target + (code === 'ArrowLeft' ? -1 : code === 'ArrowRight' ? 1 : 0) * view.w * 0.16, 0, view.w);
                },
                update(dt) {
                    const half = basket() / 2;
                    target = clamp(target, half, view.w - half);
                    x += (target - x) * Math.min(1, dt * 22);
                    spawnIn -= dt;
                    heartIn -= dt;
                    if (spawnIn <= 0) {
                        spawnIn = lerp(0.62, 0.3, state.level) / (1 + state.extra * 0.4);
                        const roll = Math.random();
                        const badChance = Math.min(0.55, lerp(0.16, 0.42, state.level) + state.extra * 0.1);
                        let item;
                        if (state.mode === 'score' && state.hearts < 3 && heartIn <= 0) {
                            heartIn = 22;
                            item = { kind: 'heart', char: HEART };
                        } else if (roll < badChance) {
                            item = { kind: 'bad', char: BAD };
                        } else if (roll < badChance + 0.07) {
                            item = { kind: 'gold', char: GOLD, points: 5 };
                        } else {
                            const index = Math.floor(Math.random() * FOOD.length);
                            item = { kind: 'good', char: FOOD[index], points: 1 + (index % 3) };
                        }
                        const s = size();
                        items.push({
                            ...item, x: lerp(s, view.w - s, Math.random()), y: -s, spin: (Math.random() - 0.5) * 3, rotation: 0,
                            speed: view.h * (lerp(0.32, 1.02, state.level) + state.extra * 0.35) * lerp(0.9, 1.12, Math.random()),
                        });
                    }
                    const y = lineY();
                    const s = size();
                    for (let i = items.length - 1; i >= 0; i--) {
                        const item = items[i];
                        item.y += item.speed * dt;
                        item.rotation += item.spin * dt;
                        const caught = item.y + s * 0.35 >= y - 8 && item.y <= y + 22 && Math.abs(item.x - x) < half + s * 0.2;
                        if (caught) {
                            items.splice(i, 1);
                            if (item.kind === 'bad') {
                                hurt(item.x, y - 30);
                            } else if (item.kind === 'heart') {
                                heal(item.x, y - 30);
                            } else {
                                state.combo += 1;
                                add(item.points * (state.combo >= 10 ? 2 : 1), item.x, y - 30, item.kind);
                            }
                        } else if (item.y > view.h + s) {
                            items.splice(i, 1);
                            if (item.kind === 'good' || item.kind === 'gold') {
                                state.combo = 0;
                            }
                        }
                    }
                },
                draw() {
                    const s = size();
                    items.forEach((item) => draw(item.char, item.x, item.y, s, item.rotation));
                    // the basket: the restaurant's colour, its logo in the middle
                    const w = basket();
                    const h = w * 0.44;
                    const y = lineY();
                    ctx.fillStyle = 'rgba(0, 0, 0, .25)';
                    ctx.beginPath();
                    ctx.ellipse(x, y + h + 6, w * 0.5, 7, 0, 0, Math.PI * 2);
                    ctx.fill();
                    ctx.fillStyle = colors.accent;
                    rounded(ctx, x - w / 2, y, w, h, [8, 8, h * 0.55, h * 0.55]);
                    ctx.fillStyle = 'rgba(255, 255, 255, .92)';
                    rounded(ctx, x - w / 2 - 5, y - 6, w + 10, 13, 7);
                    if (logo?.complete && logo.naturalWidth) {
                        const r = h * 0.3;
                        ctx.fillStyle = '#fff';
                        ctx.beginPath();
                        ctx.arc(x, y + h * 0.56, r + 3, 0, Math.PI * 2);
                        ctx.fill();
                        ctx.save();
                        ctx.beginPath();
                        ctx.arc(x, y + h * 0.56, r, 0, Math.PI * 2);
                        ctx.clip();
                        const scale = Math.min((r * 2) / logo.naturalWidth, (r * 2) / logo.naturalHeight);
                        ctx.drawImage(logo, x - (logo.naturalWidth * scale) / 2, y + h * 0.56 - (logo.naturalHeight * scale) / 2, logo.naturalWidth * scale, logo.naturalHeight * scale);
                        ctx.restore();
                    }
                },
            };
        },

        /**
         * Delivery run: a delivery runner on a three-lane road coming at the player. Swipe sideways to change lane,
         * up to jump a cone or a hole; a car has to be dodged. 2 points a second on the road, food 2, a star 5.
         */
        run({ ctx, view, state, colors, logo, draw, add, hurt, heal }) {
            const things = [];
            const scenery = [];
            let lane = 1;
            let px = 0;
            let jump = 0;
            let safe = 0;
            let rowIn = 0.8;
            let sceneIn = 0;
            let road = 0;
            let travelled = 0;
            let lastBlocked = 0;
            let heartIn = 15;
            let gesture = null;
            const JUMP = 0.62;
            const horizon = () => view.h * 0.2;
            const feet = () => view.h * 0.8;
            const depth = (z) => Math.pow(Math.max(0, z), 1.7);
            const roadHalf = (z) => lerp(view.w * 0.07, Math.min(view.w * 0.47, 250), depth(z));
            const yAt = (z) => lerp(horizon(), feet(), depth(z));
            const xAt = (l, z) => view.w / 2 + (l - 1) * roadHalf(z) * 0.66;
            const sizeAt = (z) => clamp(view.w * 0.2, 60, 92) * lerp(0.2, 1, depth(z));
            const speed = () => lerp(0.55, 1.02, state.level) + state.extra * 0.3;
            const height = () => (jump > 0 ? Math.sin((Math.PI * (JUMP - jump)) / JUMP) * view.h * 0.13 : 0);
            const move = (by) => {
                lane = clamp(lane + by, 0, 2);
            };
            const hop = () => {
                if (jump <= 0) {
                    jump = JUMP;
                    audio.tone(420, 0.12, 'sine', 0.06);
                }
            };
            const disc = (x, y, r) => {
                ctx.beginPath();
                ctx.arc(x, y, r, 0, Math.PI * 2);
                ctx.fill();
            };
            /**
             * The runner seen from behind, drawn on a 100 × 120 grid with the feet at 0: a cap and a delivery box in
             * the restaurant's colour, its logo on the box. The legs and arms swing while running and tuck in the air.
             */
            const runner = (x, ground, size, inAir) => {
                const stride = inAir ? 0 : Math.sin(state.time * 15);
                const bob = inAir ? 0 : Math.abs(Math.cos(state.time * 15)) * 3;
                ctx.save();
                ctx.translate(x, ground);
                ctx.scale(size / 110, size / 110);
                ctx.translate(0, -bob);
                [-1, 1].forEach((side) => {
                    const lift = inAir ? 13 : Math.max(0, side * stride) * 15;
                    ctx.fillStyle = '#1F2937';
                    rounded(ctx, side * 11 - 7, -42, 14, 36 - lift, 6);
                    ctx.fillStyle = '#fff';
                    rounded(ctx, side * 11 - 8, -11 - lift, 16, 11, 5);
                });
                [-1, 1].forEach((side) => {
                    const reach = inAir ? -10 : -side * stride * 8;
                    ctx.fillStyle = '#F4F4F5';
                    rounded(ctx, side * 28 - 6, -82 + reach, 12, 30, 6);
                    ctx.fillStyle = '#E3AC7F';
                    disc(side * 28, -50 + reach, 6.5);
                });
                ctx.fillStyle = '#F4F4F5';
                rounded(ctx, -23, -88, 46, 50, 13);
                ctx.fillStyle = 'rgba(0, 0, 0, .25)';
                rounded(ctx, -20, -83, 44, 46, 8);
                ctx.fillStyle = colors.accent;
                rounded(ctx, -22, -86, 44, 46, 8);
                ctx.fillStyle = 'rgba(0, 0, 0, .18)';
                ctx.fillRect(-22, -75, 44, 3);
                ctx.fillStyle = '#fff';
                disc(0, -57, 12);
                if (logo?.complete && logo.naturalWidth) {
                    ctx.save();
                    ctx.beginPath();
                    ctx.arc(0, -57, 10, 0, Math.PI * 2);
                    ctx.clip();
                    const scale = Math.min(20 / logo.naturalWidth, 20 / logo.naturalHeight);
                    ctx.drawImage(logo, (-logo.naturalWidth * scale) / 2, -57 - (logo.naturalHeight * scale) / 2, logo.naturalWidth * scale, logo.naturalHeight * scale);
                    ctx.restore();
                }
                ctx.fillStyle = '#E3AC7F';
                disc(0, -101, 14);
                ctx.fillStyle = '#3B2A20';
                rounded(ctx, -13, -100, 26, 9, [0, 0, 8, 8]);
                ctx.fillStyle = colors.accent;
                ctx.beginPath();
                ctx.arc(0, -102, 15, Math.PI, 0);
                ctx.fill();
                rounded(ctx, -15, -104, 30, 6, 3);
                ctx.restore();
            };

            return {
                pointer(type, x, y) {
                    if (type === 'down') {
                        gesture = { x, y, done: false };
                    } else if (gesture && !gesture.done) {
                        const dx = x - gesture.x;
                        const dy = y - gesture.y;
                        if (Math.abs(dx) > 26 && Math.abs(dx) > Math.abs(dy)) {
                            gesture.done = true;
                            move(dx > 0 ? 1 : -1);
                        } else if (dy < -26) {
                            gesture.done = true;
                            hop();
                        } else if (type === 'up') {
                            // a tap: the side of the screen picks the lane, the middle jumps
                            x < view.w / 3 ? move(-1) : x > (view.w * 2) / 3 ? move(1) : hop();
                        }
                    }
                    if (type === 'up') {
                        gesture = null;
                    }
                },
                key(code) {
                    code === 'ArrowLeft' ? move(-1) : code === 'ArrowRight' ? move(1) : hop();
                },
                update(dt) {
                    const v = speed();
                    px += (lane - px) * Math.min(1, dt * 16);
                    jump = Math.max(0, jump - dt);
                    safe = Math.max(0, safe - dt);
                    road = (road + v * dt) % 0.25;
                    travelled += dt * 2;
                    if (travelled >= 1) {
                        travelled -= 1;
                        add(1);
                    }
                    rowIn -= dt;
                    sceneIn -= dt;
                    heartIn -= dt;
                    if (sceneIn <= 0) {
                        sceneIn = 0.35 / v;
                        scenery.push({ side: Math.random() < 0.5 ? -1 : 1, z: 0, char: pick(['🌴', '🌳', '🏠', '🏪', '🌴']) });
                    }
                    if (rowIn <= 0) {
                        rowIn = lerp(0.95, 0.56, state.level) / (1 + state.extra * 0.25);
                        // never three lanes closed, and after two closed lanes the next row closes one at most
                        const blocked = lastBlocked < 2 && Math.random() < lerp(0.15, 0.5, state.level) ? 2 : 1;
                        lastBlocked = blocked;
                        const lanes = [0, 1, 2].sort(() => Math.random() - 0.5);
                        lanes.forEach((l, i) => {
                            if (i < blocked) {
                                const roll = Math.random();
                                things.push(roll < 0.4 ? { kind: 'car', char: pick(['🚗', '🚕', '🚌']), lane: l, z: 0 } : { kind: 'low', char: roll < 0.75 ? '🚧' : '🕳️', lane: l, z: 0 });
                            } else if (state.mode === 'score' && state.hearts < 3 && heartIn <= 0) {
                                heartIn = 15;
                                things.push({ kind: 'heart', char: HEART, lane: l, z: 0 });
                            } else if (Math.random() < 0.6) {
                                const gold = Math.random() < 0.1;
                                things.push({ kind: gold ? 'gold' : 'good', char: gold ? GOLD : pick(FOOD), points: gold ? 5 : 2, lane: l, z: 0 });
                            }
                        });
                    }
                    for (let i = scenery.length - 1; i >= 0; i--) {
                        scenery[i].z += v * dt;
                        if (scenery[i].z > 1.25) {
                            scenery.splice(i, 1);
                        }
                    }
                    for (let i = things.length - 1; i >= 0; i--) {
                        const thing = things[i];
                        thing.z += v * dt;
                        if (thing.z > 1.3) {
                            things.splice(i, 1);
                            continue;
                        }
                        if (thing.z < 0.93 || thing.z > 1.06 || thing.lane !== lane || thing.hit) {
                            continue;
                        }
                        const y = feet() - 70;
                        if (thing.kind === 'good' || thing.kind === 'gold') {
                            things.splice(i, 1);
                            state.combo += 1;
                            add(thing.points, xAt(lane, 1), y, thing.kind);
                        } else if (thing.kind === 'heart') {
                            things.splice(i, 1);
                            heal(xAt(lane, 1), y);
                        } else if (safe <= 0 && (thing.kind === 'car' || height() < view.h * 0.045)) {
                            thing.hit = true;
                            safe = 1.2;
                            hurt(xAt(lane, 1), y);
                        }
                    }
                },
                draw() {
                    const w = view.w;
                    const top = horizon();
                    // the sky is the page colour; the ground a shade lighter; the road dark
                    ctx.fillStyle = 'rgba(255, 255, 255, .07)';
                    ctx.fillRect(0, top, w, view.h - top);
                    ctx.fillStyle = '#2B303B';
                    ctx.beginPath();
                    ctx.moveTo(w / 2 - roadHalf(0), top);
                    ctx.lineTo(w / 2 + roadHalf(0), top);
                    ctx.lineTo(w / 2 + roadHalf(1.25), yAt(1.25));
                    ctx.lineTo(w / 2 - roadHalf(1.25), yAt(1.25));
                    ctx.fill();
                    // lane dashes running toward the player
                    ctx.strokeStyle = 'rgba(255, 255, 255, .55)';
                    for (let z = road; z < 1.25; z += 0.25) {
                        const z2 = z + 0.1;
                        [-1, 1].forEach((side) => {
                            ctx.lineWidth = Math.max(1, 5 * depth(z2));
                            ctx.beginPath();
                            ctx.moveTo(w / 2 + side * roadHalf(z) * 0.33, yAt(z));
                            ctx.lineTo(w / 2 + side * roadHalf(z2) * 0.33, yAt(z2));
                            ctx.stroke();
                        });
                    }
                    scenery.forEach((s) => draw(s.char, w / 2 + s.side * (roadHalf(s.z) + sizeAt(s.z) * 0.8), yAt(s.z) - sizeAt(s.z) * 0.45, sizeAt(s.z) * 1.3));
                    const player = () => {
                        const size = sizeAt(1) * 1.15;
                        const x = w / 2 + (px - 1) * roadHalf(1) * 0.66;
                        const up = height();
                        ctx.fillStyle = 'rgba(0, 0, 0, .3)';
                        ctx.beginPath();
                        ctx.ellipse(x, feet() + 4, size * 0.4 * (1 - up / (view.h * 0.3)), 8, 0, 0, Math.PI * 2);
                        ctx.fill();
                        if (safe <= 0 || Math.floor(safe * 12) % 2 === 0) {
                            runner(x, feet() - up, size * 1.25, up > 0);
                        }
                    };
                    let drawn = false;
                    [...things].sort((a, b) => a.z - b.z).forEach((thing) => {
                        if (!drawn && thing.z > 1) {
                            player();
                            drawn = true;
                        }
                        const size = sizeAt(thing.z) * (thing.kind === 'car' ? 1.15 : thing.kind === 'low' ? 0.9 : 0.75);
                        const lift = thing.kind === 'low' ? 0.38 : thing.kind === 'car' ? 0.42 : 0.7;
                        draw(thing.char, xAt(thing.lane, thing.z), yAt(thing.z) - size * lift, size, 0, thing.hit ? 0.4 : 1);
                    });
                    if (!drawn) {
                        player();
                    }
                },
            };
        },

        /**
         * Serve it hot: orders pop up with a ring that runs out. Tapped early 3 points, later 2, late 1; left to go
         * cold it costs a heart. Every 5 in a row raise the multiplier (up to ×3). The chili must not be touched.
         */
        tap({ ctx, view, state, colors, draw, add, hurt, heal }) {
            const orders = [];
            let spawnIn = 0.3;
            let heartIn = 18;
            const radius = () => clamp(view.w * 0.115, 38, 54);
            const multiplier = () => 1 + Math.min(2, Math.floor(state.combo / 5));
            const place = () => {
                const r = radius();
                for (let attempt = 0; attempt < 14; attempt++) {
                    const x = lerp(r + 10, view.w - r - 10, Math.random());
                    const y = lerp(r + 14, view.h - r - 20, Math.random());
                    if (orders.every((o) => Math.hypot(o.x - x, o.y - y) > r * 2.3)) {
                        return [x, y];
                    }
                }
                return null;
            };

            return {
                multiplier,
                pointer(type, x, y) {
                    if (type !== 'down') {
                        return;
                    }
                    const r = radius() * 1.18;
                    let index = -1;
                    for (let i = orders.length - 1; i >= 0 && index < 0; i--) {
                        if (!orders[i].gone && Math.hypot(orders[i].x - x, orders[i].y - y) <= r) {
                            index = i;
                        }
                    }
                    if (index < 0) {
                        state.combo = 0;
                        return;
                    }
                    const order = orders[index];
                    order.gone = 0.18;
                    if (order.kind === 'bad') {
                        hurt(order.x, order.y - 20);
                    } else if (order.kind === 'heart') {
                        heal(order.x, order.y - 20);
                    } else {
                        const part = order.age / order.life;
                        const base = order.kind === 'gold' ? 5 : part < 0.4 ? 3 : part < 0.7 ? 2 : 1;
                        state.combo += 1;
                        add(base * multiplier(), order.x, order.y - 20, order.kind);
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
                            let order;
                            if (state.mode === 'score' && state.hearts < 3 && heartIn <= 0) {
                                heartIn = 18;
                                order = { kind: 'heart', char: HEART, life: 1.6 };
                            } else if (roll < badChance) {
                                order = { kind: 'bad', char: BAD, life: life * 0.9 };
                            } else if (roll < badChance + 0.07) {
                                order = { kind: 'gold', char: GOLD, life: life * 0.6 };
                            } else {
                                order = { kind: 'good', char: pick(FOOD), life };
                            }
                            orders.push({ ...order, x: spot[0], y: spot[1], age: 0, gone: 0 });
                        }
                    }
                    for (let i = orders.length - 1; i >= 0; i--) {
                        const order = orders[i];
                        if (order.gone) {
                            order.gone -= dt;
                            if (order.gone <= 0) {
                                orders.splice(i, 1);
                            }
                            continue;
                        }
                        order.age += dt;
                        if (order.age >= order.life) {
                            orders.splice(i, 1);
                            if (order.kind === 'good') {
                                hurt(order.x, order.y - 20, T.cold);
                            }
                        }
                    }
                },
                draw() {
                    const r = radius();
                    orders.forEach((order) => {
                        const grow = order.gone ? 1 + (0.18 - order.gone) * 2.5 : Math.min(1, order.age * 9);
                        const alpha = order.gone ? order.gone / 0.18 : 1;
                        const left = 1 - order.age / order.life;
                        ctx.save();
                        ctx.globalAlpha = alpha;
                        ctx.fillStyle = order.kind === 'bad' ? '#7A1C1C' : '#fff';
                        ctx.beginPath();
                        ctx.arc(order.x, order.y, r * grow, 0, Math.PI * 2);
                        ctx.fill();
                        if (order.kind !== 'bad' && !order.gone) {
                            // the ring: how long before the order goes cold
                            ctx.lineWidth = 6;
                            ctx.lineCap = 'round';
                            ctx.strokeStyle = order.kind === 'gold' ? '#FFD54A' : left > 0.6 ? '#34C759' : left > 0.3 ? '#FFB020' : '#FF4D4D';
                            ctx.beginPath();
                            ctx.arc(order.x, order.y, r + 7, -Math.PI / 2, -Math.PI / 2 + Math.PI * 2 * left);
                            ctx.stroke();
                        }
                        ctx.restore();
                        draw(order.char, order.x, order.y, r * 1.35 * grow, 0, alpha);
                    });
                },
            };
        },
    };
}
