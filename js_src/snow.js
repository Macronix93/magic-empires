(function () {
    const MARGIN = 10;
    const BASE_HEIGHT = 900;
    const FALLBACK_SEED = 0x2F6E2B1;
    const FALLBACK_EPOCH = 1735689600000;
    const MAX_FLAKES = 60;
    const MOBILE_FLAKES = 25;
    const MOBILE_BREAKPOINT = 600;
    const DESKTOP_FPS = 0; // 0 = native vsync
    const MOBILE_FPS = 0;
    const SPRITE_SIZE = 16;

    const BUCKET_COLORS = [
        "rgba(255, 255, 255, 0.28)",
        "rgba(255, 255, 255, 0.48)",
        "rgba(255, 255, 255, 0.68)"
    ];

    function getSessionSnowState() {
        try {
            let seed = parseInt(sessionStorage.getItem("me_snow_seed"), 10);
            let epoch = parseInt(sessionStorage.getItem("me_snow_epoch"), 10);

            if (!Number.isFinite(seed) || !Number.isFinite(epoch)) {
                seed = (Math.random() * 0xFFFFFFFF) >>> 0;
                epoch = Date.now();
                sessionStorage.setItem("me_snow_seed", String(seed));
                sessionStorage.setItem("me_snow_epoch", String(epoch));
            }
            return {seed, epoch};
        } catch (_) {
            return {seed: FALLBACK_SEED, epoch: FALLBACK_EPOCH};
        }
    }

    function mulberry32(seed) {
        let a = seed >>> 0;
        return function () {
            a = (a + 0x6D2B79F5) | 0;
            let t = Math.imul(a ^ (a >>> 15), 1 | a);
            t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
            return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
        };
    }

    function hash01(seed, cycle) {
        let h = (seed ^ Math.imul(cycle | 0, 0x9E3779B1)) >>> 0;
        h = Math.imul(h ^ (h >>> 16), 0x85EBCA6B);
        h = Math.imul(h ^ (h >>> 13), 0xC2B2AE35);
        return ((h ^ (h >>> 16)) >>> 0) / 4294967296;
    }

    function initCssSnow() {
        if (document.getElementById("snow-css-layer")) return;

        if (!document.getElementById("me-snow-css")) {
            const style = document.createElement("style");
            style.id = "me-snow-css";
            style.textContent = `
                #snow-css-layer {
                    position: fixed;
                    inset: 0;
                    width: 100vw;
                    height: 100vh;
                    height: 100lvh;
                    overflow: hidden;
                    pointer-events: none;
                    z-index: 99998;
                    contain: strict;
                }
                
                .me-snow-wrap {
                    position: absolute;
                    top: -16px;
                    left: 0;
                    will-change: transform;
                    animation: me-snow-fall linear infinite;
                }
                
                .me-snow-flake {
                    border-radius: 50%;
                    will-change: transform;
                    animation: me-snow-sway ease-in-out infinite alternate;
                }
                
                @keyframes me-snow-fall {
                    0% {
                        transform: translate3d(0, 0, 0);
                    }
                    100% {
                        transform: translate3d(var(--dx, 0px), calc(100vh + 32px), 0);
                        transform: translate3d(var(--dx, 0px), calc(100lvh + 32px), 0);
                    }
                }
                
                @keyframes me-snow-sway {
                    0% {
                        transform: translate3d(calc(var(--amp, 20px) * -1), 0, 0);
                    }
                    100% {
                        transform: translate3d(var(--amp, 20px), 0, 0);
                    }
                }
            `;
            document.head.appendChild(style);
        }

        const layer = document.createElement("div");
        layer.id = "snow-css-layer";
        layer.setAttribute("aria-hidden", "true");

        const {seed, epoch} = getSessionSnowState();
        const rand = mulberry32(seed);
        const elapsedSec = Math.max(0, (Date.now() - epoch) / 1000);
        const frag = document.createDocumentFragment();

        for (let i = 0; i < MOBILE_FLAKES; i++) {
            const r = rand() * 2.2 + 1;
            const size = +(r * 2.6).toFixed(1);
            const bucketIdx = Math.min(2, Math.floor(rand() * 3));
            const color = BUCKET_COLORS[bucketIdx];

            const speedYPx = (rand() * 1.2 + 0.6) * 60;
            const speedXPx = (rand() * 0.6 - 0.3) * 60;
            const swingSpeed = (rand() * 0.02 + 0.01) * 60;

            const fallDur = BASE_HEIGHT / speedYPx;
            const driftPx = speedXPx * fallDur;
            const swayHalfDur = Math.PI / swingSpeed;
            const ampPx = Math.min(35, 24 / swingSpeed);

            const startX = rand() * 100;
            const yOffset = rand();
            const swayPhase = rand() * Math.PI * 2;

            const fallDelay = -((elapsedSec + yOffset * fallDur) % fallDur);
            const swayCycle = swayHalfDur * 2;
            const swayDelay = -((elapsedSec + (swayPhase / (Math.PI * 2)) * swayCycle) % swayCycle);

            const wrap = document.createElement("div");
            wrap.className = "me-snow-wrap";
            wrap.style.left = startX.toFixed(2) + "%";
            wrap.style.setProperty("--dx", driftPx.toFixed(1) + "px");
            wrap.style.animationDuration = fallDur.toFixed(2) + "s";
            wrap.style.animationDelay = fallDelay.toFixed(2) + "s";

            const flake = document.createElement("div");
            flake.className = "me-snow-flake";
            flake.style.width = size + "px";
            flake.style.height = size + "px";
            flake.style.background = `radial-gradient(circle, ${color} 0%, ${color} 55%, rgba(255, 255, 255, 0) 100%)`;
            flake.style.setProperty("--amp", ampPx.toFixed(1) + "px");
            flake.style.animationDuration = swayHalfDur.toFixed(2) + "s";
            flake.style.animationDelay = swayDelay.toFixed(2) + "s";

            wrap.appendChild(flake);
            frag.appendChild(wrap);
        }

        layer.appendChild(frag);
        document.body.appendChild(layer);
    }

    function initSnow() {
        if (document.getElementById("snow-canvas") || document.getElementById("snow-css-layer")) return;

        const isMobileSnow = window.innerWidth <= MOBILE_BREAKPOINT ||
            (window.matchMedia && window.matchMedia("(pointer: coarse)").matches && window.innerWidth <= 1024);

        if (isMobileSnow) {
            initCssSnow();
            return;
        }

        const canvas = document.createElement("canvas");
        canvas.id = "snow-canvas";
        canvas.style.position = "fixed";
        canvas.style.top = "0";
        canvas.style.left = "0";
        canvas.style.width = "100vw";
        canvas.style.height = "100vh";
        canvas.style.height = "100lvh";
        canvas.style.pointerEvents = "none";
        canvas.style.zIndex = "99998";
        canvas.style.transform = "translateZ(0)";
        document.body.appendChild(canvas);

        const ctx = canvas.getContext("2d");
        if (!ctx) return;

        const sprites = BUCKET_COLORS.map((color) => {
            const sc = document.createElement("canvas");
            sc.width = SPRITE_SIZE;
            sc.height = SPRITE_SIZE;
            const sctx = sc.getContext("2d");

            if (sctx) {
                const half = SPRITE_SIZE / 2;
                const grad = sctx.createRadialGradient(half, half, 0, half, half, half);

                grad.addColorStop(0, color);
                grad.addColorStop(0.55, color);
                grad.addColorStop(1, "rgba(255, 255, 255, 0)");
                sctx.fillStyle = grad;
                sctx.fillRect(0, 0, SPRITE_SIZE, SPRITE_SIZE);
            }
            return sc;
        });

        const measureSize = () => ({
            w: canvas.clientWidth || window.innerWidth,
            h: canvas.clientHeight || window.innerHeight
        });

        let {w: width, h: height} = measureSize();
        canvas.width = width;
        canvas.height = height;

        const {seed, epoch} = getSessionSnowState();
        const rand = mulberry32(seed);
        const buckets = [[], [], []];

        for (let i = 0; i < MAX_FLAKES; i++) {
            const speedYPx = (rand() * 1.2 + 0.6) * 60;
            const speedXPx = (rand() * 0.6 - 0.3) * 60;
            const swingSpeed = (rand() * 0.02 + 0.01) * 60;
            const bucketIdx = Math.min(2, Math.floor(rand() * 3));
            buckets[bucketIdx].push({
                idx: i,
                seed: (rand() * 0xFFFFFFFF) >>> 0,
                y0: rand(),
                r: rand() * 2.2 + 1,
                speedYNorm: speedYPx / BASE_HEIGHT,
                speedXPx: speedXPx,
                swingSpeed: swingSpeed,
                swingPhase: rand() * Math.PI * 2,
                swingAmpPx: 30 / swingSpeed
            });
        }

        function drawFrame(now) {
            const t = Math.max(0, (now - epoch) / 1000);
            const wrapW = width + MARGIN * 2;
            const wrapH = height + MARGIN * 2;
            const count = width <= MOBILE_BREAKPOINT ? MOBILE_FLAKES : MAX_FLAKES;

            ctx.clearRect(0, 0, width, height);

            for (let b = 0; b < buckets.length; b++) {
                const list = buckets[b];
                const sprite = sprites[b];

                for (let i = 0; i < list.length; i++) {
                    const f = list[i];
                    if (f.idx >= count) break;

                    const yProgress = f.y0 + f.speedYNorm * t;
                    const cycle = Math.floor(yProgress);
                    const yFrac = yProgress - cycle;
                    const y = yFrac * wrapH - MARGIN;
                    const tInCycle = yFrac / f.speedYNorm;
                    const xStart = hash01(f.seed, cycle);
                    const dxPx = f.speedXPx * tInCycle + Math.sin(t * f.swingSpeed + f.swingPhase) * f.swingAmpPx;
                    const xFracRaw = xStart + (dxPx / wrapW);
                    const xFrac = ((xFracRaw % 1) + 1) % 1;
                    const x = xFrac * wrapW - MARGIN;
                    const size = f.r * 2.6;
                    const half = size * 0.5;

                    ctx.drawImage(sprite, x - half, y - half, size, size);
                }
            }
        }

        let rafId = null;
        let lastFrameTs = 0;
        let clockOffset = Date.now() - performance.now();

        function loop(ts) {
            if (document.hidden) {
                rafId = null;
                return;
            }

            rafId = requestAnimationFrame(loop);

            const targetFps = width <= MOBILE_BREAKPOINT ? MOBILE_FPS : DESKTOP_FPS;
            if (targetFps > 0) {
                const minDelta = (1000 / targetFps) - 2;
                if (lastFrameTs > 0 && (ts - lastFrameTs) < minDelta) {
                    return;
                }
            }

            lastFrameTs = ts;
            drawFrame(clockOffset + ts);
        }

        function startLoop() {
            clockOffset = Date.now() - performance.now();

            if (rafId === null && !document.hidden) {
                lastFrameTs = 0;
                rafId = requestAnimationFrame(loop);
            }
        }

        let resizeTimer = null;
        window.addEventListener("resize", () => {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(() => {
                const {w: newW, h: newH} = measureSize();

                if (newW === width && Math.abs(newH - height) < 150) {
                    return;
                }

                width = canvas.width = newW;
                height = canvas.height = newH;
                drawFrame(Date.now());
            }, 150);
        });

        document.addEventListener("visibilitychange", () => {
            if (!document.hidden) {
                startLoop();
            }
        });
        window.addEventListener("pageshow", () => {
            startLoop();
        });

        drawFrame(Date.now());
        startLoop();
    }

    if (document.body) {
        initSnow();
    } else {
        document.addEventListener("DOMContentLoaded", initSnow, {once: true});
    }
})();