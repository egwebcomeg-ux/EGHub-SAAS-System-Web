/*
 * «العب واكسب» — the restaurant's game page (resources/views/menu/play.blade.php, Menu\GameController).
 *
 * One small engine (canvas, 3 hearts, a timer, points, sounds made in code) and three skill games on it:
 *   invade — a ship shooting at waves of chickens;  run — three lanes: dodge, jump and slide;  catch — a box under
 *   what falls;  grill — a burger station (play-grill.js), offered to the restaurants it was made for.
 * A prize round does not stop when its time is up: its score is kept for the prize and the guest plays on, for the
 * board, until the hearts run out.
 * Each game has a 3D scene (resources/js/play3d, three.js) and a flat one here that is used when the 3D file does not
 * arrive or the phone has no WebGL. Everything is drawn in code in the restaurant's colours, so it needs no artwork.
 * The browser only reports the score: the server keeps the round's start, cuts a score that is too high for the time
 * played, and decides the prize.
 */

import { grillFlat } from './play-grill.js';
import { FIELD, invaders } from './play-invaders.js';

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
    // a held finger (the sprint button) must not open the phone's copy / select menu
    ['contextmenu', 'selectstart'].forEach((type) => stage?.addEventListener(type, (event) => event.preventDefault()));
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
    /** The level the last round reached on this phone, for each shop its own (all shops share one address). */
    const LEVEL_KEY = `play_level:${cfg.game}:${location.pathname}`;
    let guest = null;
    let busy = false;
    // the 3D scenes are a file of their own, fetched after the page (the flat games below cover a failure)
    let scenes = null;
    const scenesReady = import('./play3d/index.js').then((module) => { scenes = module; }).catch(() => {});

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
    result?.addEventListener('click', (event) => {
        const button = event.target.closest('[data-play-code]');
        if (!button) {
            return;
        }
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
        await scenesReady;
        if (cfg.try) {
            const played = await play('prize');
            const points = played.prizeScore ?? played.score;
            stage.hidden = true;
            busy = false;
            show({ score: points, stars: cfg.stars.filter((from) => points >= from).length, tried: true, more: played.score - points }, points);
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
        const send = async (token, score, more = {}) => {
            for (let attempt = 0; attempt < 3; attempt++) {
                try {
                    return await post(cfg.finishUrl.replace('__TOKEN__', token), { score, ...more });
                } catch {
                    await new Promise((resolve) => setTimeout(resolve, 1500));
                }
            }

            return null;
        };
        // when the prize round's time is up its score goes to the server at once, and a board round is opened for
        // what the guest makes after it
        let prize = null;
        let after = null;
        let journey = null;
        const played = await play(round.mode, (points) => {
            prize = send(round.token, points);
            after = prize.then(() => post(cfg.startUrl, { ...guest, device })).catch(() => null);
        }, () => {
            // every level is done: its prize is asked for at once, whatever becomes of the rest of the round
            journey ??= (async () => {
                const token = (await after)?.token ?? round.token;
                for (let attempt = 0; attempt < 3; attempt++) {
                    try {
                        return (await post(cfg.completeUrl.replace('__TOKEN__', token), {})).prize;
                    } catch {
                        await new Promise((resolve) => setTimeout(resolve, 1500));
                    }
                }

                return null;
            })();
        });
        const score = played.prizeScore ?? played.score;
        let outcome;
        if (played.prizeScore === null) {
            outcome = await send(round.token, played.score);
        } else {
            outcome = await prize;
            const board = await after;
            const more = played.score - played.prizeScore;
            const second = board?.mode === 'score' ? await send(board.token, more, { after: round.token }) : null;
            if (outcome) {
                outcome = { ...outcome, more, rank: second?.rank ?? outcome.rank, board: second?.board ?? outcome.board };
            }
        }
        const completed = await journey;
        if (outcome && completed) {
            outcome = { ...outcome, completed };
        }
        stage.hidden = true;
        busy = false;
        show(outcome, score);
    }

    /** A prize's code in its box, how it is used, and the link that uses it. */
    function voucher(box, prize) {
        const find = (name) => box.querySelector(`[data-play-${name}]`);
        find('code-box').hidden = !prize.win;
        if (!prize.win) {
            return;
        }
        find('code').textContent = prize.code;
        find('code').dataset.code = prize.code;
        find('until').textContent = prize.until ? T.until.replace('__D__', prize.until) : '';
        const use = find('use');
        // a prize handed over at the counter has no link
        use.hidden = !prize.url;
        if (prize.url) use.href = prize.url;
        use.textContent = { site: T.useSite, whatsapp: T.useWhatsapp }[prize.via] ?? T.use;
        find('how').textContent = { site: T.howSite, whatsapp: T.howWhatsapp }[prize.via] ?? (prize.shop ? T.shop : T.how);
        audio.win();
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
        const more = $('[data-play-more]');
        more.hidden = !(outcome?.more > 0);
        more.textContent = outcome?.more > 0 ? T.more.replace('__N__', outcome.more) : '';
        prizeBox.hidden = true;
        $('[data-play-completed]')?.remove();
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
            voucher(prizeBox, outcome.prize);
        } else if (outcome.tried) {
            note.textContent = T.tried;
            note.hidden = false;
        } else {
            note.textContent = T.scoreOnly + (outcome.next ? ` ${T.next.replace('__D__', outcome.next)}` : '');
            note.hidden = false;
        }
        if (outcome.completed) {
            // the prize of the last level, over the round's own
            const box = prizeBox.cloneNode(true);
            box.removeAttribute('data-play-prize');
            box.setAttribute('data-play-completed', '');
            box.querySelector('[data-play-prize-head]').textContent = `🏁 ${T.completed}`;
            box.querySelector('[data-play-prize-label]').textContent = outcome.completed.label;
            voucher(box, outcome.completed);
            prizeBox.before(box);
            box.hidden = false;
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
    // what the restaurant picked to be collected, or what goes with its kind of business
    const FOOD = cfg.food?.length ? cfg.food : cfg.cafe ? ['☕', '🥐', '🍩', '🧁', '🍪'] : ['🍔', '🍕', '🍟', '🌯', '🍗'];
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
        if (!sprites.has(char) && char.startsWith('/')) {
            // a photograph (a shop's own products): in its place as soon as it arrives
            const picture = document.createElement('canvas');
            picture.width = picture.height = 192;
            const photo = Object.assign(new Image(), { src: char });
            photo.onload = () => picture.getContext('2d').drawImage(photo, 0, 0, 192, 192);
            sprites.set(char, picture);
        }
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

    /**
     * Plays one round and resolves with its score, and with the score the prize round ended on when the guest played
     * on after it (onPrizeOver is called at that moment).
     */
    function play(mode, onPrizeOver = null, onCompleted = null) {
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
                // the score when the prize round's time ran out (the guest plays on after it), or null
                prizeScore: null,
                // 0 → 1 over the prize round (or the first 45 seconds of a board round): how hard the game is now
                get level() { return this.prizeScore !== null ? 1 : Math.min(1, this.time / (this.mode === 'prize' ? cfg.seconds : 45)); },
                // keeps growing after that, so a round always ends
                get extra() { return this.prizeScore !== null ? (this.time - cfg.seconds) / 60 : this.mode === 'prize' ? 0 : Math.max(0, (this.time - 45) / 60); },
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
            let game = null;
            if (scenes) {
                try {
                    game = scenes.round(cfg.game, api, {
                        canvas, colors, logo, sprite, brand: cfg.brand || '', cafe: cfg.cafe, food: FOOD, gold: GOLD, heart: HEART, bad: BAD,
                        cold: T.cold, tone: (...tune) => audio.tone(...tune), texts: T[cfg.game],
                        // a try may start at any level of the game: ?level=2
                        from: () => (cfg.try ? Number(new URLSearchParams(location.search).get('level')) : Number(store.get(LEVEL_KEY))) || 1,
                        reached: (level) => cfg.try || store.set(LEVEL_KEY, level),
                        finished: () => onCompleted?.(),
                    });
                } catch (error) {
                    // no WebGL on this phone, or the scene could not be built: the flat game
                    console.warn(error);
                    scenes = null;
                }
            }
            game ??= GAMES[cfg.game](api);
            const point = (event) => {
                const box = canvas.getBoundingClientRect();
                return [event.clientX - box.left, event.clientY - box.top];
            };
            const onDown = (event) => { event.preventDefault(); running && game.pointer('down', ...point(event), event.pointerId); };
            const onMove = (event) => { running && game.pointer('move', ...point(event), event.pointerId); };
            const onUp = (event) => { running && game.pointer('up', ...point(event), event.pointerId); };
            const onCancel = (event) => { game.release?.(event.pointerId); };
            const onKey = (event) => {
                if (running && ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Space'].includes(event.code)) {
                    event.preventDefault();
                    game.key(event.code);
                }
            };
            canvas.addEventListener('pointerdown', onDown);
            canvas.addEventListener('pointermove', onMove);
            canvas.addEventListener('pointerup', onUp);
            canvas.addEventListener('pointercancel', onCancel);
            window.addEventListener('keydown', onKey);
            window.addEventListener('resize', resize);
            let running = false;
            let last = 0;
            let shownSecond = -1;

            const paintHud = () => {
                hud.score.textContent = state.score;
                hud.hearts.textContent = HEART.repeat(Math.max(0, state.hearts)) + '🤍'.repeat(Math.max(0, 3 - state.hearts));
                const second = state.mode === 'prize' ? Math.max(0, Math.ceil(cfg.seconds - state.time)) : Math.floor(state.time);
                if (second !== shownSecond) {
                    shownSecond = second;
                    hud.time.textContent = second;
                    if (state.mode === 'prize' && second <= 5 && second > 0 && running) {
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
                    if (state.hearts <= 0) {
                        state.over = true;
                    } else if (state.mode === 'prize' && state.time >= cfg.seconds) {
                        // the prize round's time is up: its score is kept and the guest plays on, for the board
                        state.prizeScore = state.score;
                        state.mode = 'score';
                        hud.mode.textContent = T.scoreRound;
                        onPrizeOver?.(state.score);
                        audio.win();
                        hud.count.textContent = T.playOn;
                        hud.count.style.fontSize = '1.5rem';
                        hud.count.hidden = false;
                        setTimeout(() => {
                            if (running) {
                                hud.count.hidden = true;
                                hud.count.style.fontSize = '';
                            }
                        }, 1700);
                    }
                }
                if (game.overlay) {
                    // the 3D street is drawn on its own canvas underneath: this one only carries the floating texts
                    ctx.clearRect(0, 0, view.w, view.h);
                } else {
                    ctx.fillStyle = colors.back;
                    ctx.fillRect(0, 0, view.w, view.h);
                }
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
                        // words in Arabic end on their left («شربة ميّة!»), «+3» does not
                        ctx.direction = /[\u0600-\u06ff]/.test(f.text) ? 'rtl' : 'ltr';
                        ctx.fillText(f.text, f.x, f.y);
                        ctx.direction = 'ltr';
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
                canvas.removeEventListener('pointercancel', onCancel);
                window.removeEventListener('keydown', onKey);
                window.removeEventListener('resize', resize);
                hud.count.textContent = T.sending;
                hud.count.style.fontSize = '1.5rem';
                hud.count.hidden = false;
                setTimeout(() => {
                    hud.count.hidden = true;
                    hud.count.style.fontSize = '';
                    resolve({ score: state.score, prizeScore: state.prizeScore });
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
    /** What the flat road looks like: the street of the delivery runner, or the desert of the caravan. */
    const STREET = { tall: ['🚗', '🚕', '🚌'], low: ['🚧', '🕳️'], beside: ['🌴', '🌳', '🏠', '🏪', '🌴'], food: FOOD, ground: 'rgba(255, 255, 255, .07)', road: '#2B303B', dash: 'rgba(255, 255, 255, .55)' };
    const DESERT = { tall: ['🌵', '⛰️'], low: ['🪨', '🪵'], beside: ['🌴', '🌴', '🌵'], food: ['dates', 'medjool', 'almond', 'cashew', 'honey', 'nuts'].map((name) => `/img/games/caravan/${name}.webp`), ground: '#E0BC84', road: '#C4965A', dash: 'rgba(110, 68, 28, .4)', rider: '🐪', sky: '#A9D3EA' };
    const GAMES = {
        caravan: (api) => GAMES.run(api, DESERT),
        grill: (api) => grillFlat(api, { tone: (...tune) => audio.tone(...tune), texts: T.grill, font: 'Cairo, sans-serif', brand: cfg.brand || '' }),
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
         * Chicken invasion, flat (the rules are in play-invaders.js): the ship follows the finger and fires by itself.
         */
        invade({ ctx, view, state, draw, add, hurt, heal }) {
            const unit = () => view.h / FIELD;
            const X = (x) => view.w / 2 + x * unit();
            const Y = (y) => view.h - y * unit();
            const game = invaders({
                state, add, hurt, heal, food: FOOD, gold: GOLD, heart: HEART, tone: (...tune) => audio.tone(...tune),
                seen: () => view.w / 2 / unit(), at: (x, y) => [X(x), Y(y)],
            });

            return {
                pointer(type, px) {
                    game.steer((px / Math.max(1, view.w)) * 2 - 1);
                },
                key(code) {
                    game.nudge(code === 'ArrowLeft' ? -1 : code === 'ArrowRight' ? 1 : 0);
                },
                update: game.update,
                draw() {
                    const u = unit();
                    game.chickens.forEach((chicken) => draw('🐔', X(chicken.x), Y(chicken.y) + Math.sin(chicken.flap) * 2, u * (chicken.tough ? 1.1 : 0.92) * (chicken.hit > 0 ? 1.15 : 1)));
                    game.eggs.forEach((egg) => draw('🥚', X(egg.x), Y(egg.y), u * 0.5, Math.sin(egg.turn) * 0.4));
                    game.drops.forEach((drop) => draw(drop.char, X(drop.x), Y(drop.y), u * 0.7));
                    game.bursts.forEach((burst) => draw('💥', X(burst.x), Y(burst.y), u * (1.3 - burst.life), 0, burst.life / 0.45));
                    ctx.fillStyle = '#FFF3A0';
                    game.shots.forEach((shot) => rounded(ctx, X(shot.x) - 3, Y(shot.y) - u * 0.22, 6, u * 0.44, 3));
                    if (game.ship.safe <= 0 || Math.floor(game.ship.safe * 12) % 2 === 0) {
                        // the rocket emoji points up and to the right: turned to point up
                        draw('🚀', X(game.ship.x), Y(game.ship.y), u * 1.15, -Math.PI / 4 + game.ship.lean * 0.2);
                    }
                },
            };
        },

        /**
         * Delivery run: a delivery runner on a three-lane road coming at the player. Swipe sideways to change lane,
         * up to jump a cone or a hole; a car has to be dodged. 2 points a second on the road, food 2, a star 5.
         */
        run({ ctx, view, state, colors, logo, draw, add, hurt, heal }, look = STREET) {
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
                    code === 'ArrowLeft' ? move(-1) : code === 'ArrowRight' ? move(1) : code === 'ArrowDown' ? null : hop();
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
                        scenery.push({ side: Math.random() < 0.5 ? -1 : 1, z: 0, char: pick(look.beside) });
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
                                things.push(roll < 0.4 ? { kind: 'car', char: pick(look.tall), lane: l, z: 0 } : { kind: 'low', char: look.low[roll < 0.75 ? 0 : 1], lane: l, z: 0 });
                            } else if (state.mode === 'score' && state.hearts < 3 && heartIn <= 0) {
                                heartIn = 15;
                                things.push({ kind: 'heart', char: HEART, lane: l, z: 0 });
                            } else if (Math.random() < 0.6) {
                                const gold = Math.random() < 0.1;
                                things.push({ kind: gold ? 'gold' : 'good', char: gold ? GOLD : pick(look.food), points: gold ? 5 : 2, lane: l, z: 0 });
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
                    if (look.sky) {
                        ctx.fillStyle = look.sky;
                        ctx.fillRect(0, 0, view.w, view.h);
                    }
                    ctx.fillStyle = look.ground;
                    ctx.fillRect(0, top, w, view.h - top);
                    ctx.fillStyle = look.road;
                    ctx.beginPath();
                    ctx.moveTo(w / 2 - roadHalf(0), top);
                    ctx.lineTo(w / 2 + roadHalf(0), top);
                    ctx.lineTo(w / 2 + roadHalf(1.25), yAt(1.25));
                    ctx.lineTo(w / 2 - roadHalf(1.25), yAt(1.25));
                    ctx.fill();
                    // lane dashes running toward the player
                    ctx.strokeStyle = look.dash;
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
                            look.rider ? draw(look.rider, x, feet() - up - size * 0.5, size * 1.3) : runner(x, feet() - up, size * 1.25, up > 0);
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
    };
}
