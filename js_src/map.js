const formatTimeJS = (s, showSeconds = true) => formatDurationJS(s, {showSeconds, zeroText: "0s"});
const friction = 0.95;
const MAP_DIMENSION = 100;
const MAX_X = MAP_DIMENSION;
const MAX_Y = MAP_DIMENSION
const BASE_TILE_SIZE = 60;
const MAP_POLL_ACTIVE_INTERVAL = 60000;     // 1 minute with activity
const MAP_POLL_IDLE_INTERVAL = 300000;      // 5 minutes with inactivity (30+ Min)
const MAP_IDLE_THRESHOLD = 1800000;         // 30 minutes inactivity boundary
const isWinter = document.documentElement.classList.contains("theme-winter-event");
const STANDARD_COLORS = {
    1: "#576574", // Gebirge
    2: "#0984e3", // Küste
    3: "#166733", // Wald
    4: "#dca34b", // Wüste
    5: "#78a55a"  // Hochland
};
const WINTER_COLORS = {
    1: "#5d738a", // Gebirge
    2: "#1e5b82", // Küste
    3: "#1b4337", // Wald
    4: "#b5a895", // Wüste
    5: "#d0e0eb"  // Hochland
};
const COLORS = isWinter ? WINTER_COLORS : STANDARD_COLORS;
const WINTER_HAT_CONFIG = {
    goblin: {
        x: 0.29,
        y: -0.08,
        size: 0.42
    },
    golem: {
        x: 0.33,
        y: -0.07,
        size: 0.34
    }
};
const IMAGE_SMOOTHING = true;
let canvas, ctx, viewport;
let mapData = [];
let images = {};
let isDragging = false;
let wasDragged = false;
let dragDrawPending = false;
let startX, startY;
let currentTranslateX = 0;
let currentTranslateY = 0;
let zoom = 1.0;
let mapCache = null;
let panAnimationID = null;
let isAutoPanning = false;
let burningKingdoms = [];
let lastAnimFrame = 0;
let velocityX = 0;
let velocityY = 0;
let lastMouseX = 0;
let lastMouseY = 0;
let initialMouseX = 0;
let initialMouseY = 0;
let lastMoveTime = 0;
let momentumID = null;
let selectedX = null;
let selectedY = null;
let currentPath = [];
let initialPinchDistance = null;
let isMobileView = window.innerWidth < 600;
let lastMapInteraction = Date.now();
let mapPollTimeout = null;
let gameConfig = {};
let lastMapSync = Date.now();
let entityTiles = [];
let minTraversalCost = null;
let mapAnimLoopRunning = false;
let fortressPlacementMode = false;
let fortressPreview = null; // { anchorX, anchorY, valid, reason, tiles, rates }

registerAction("cancelFortressPlacement", () => {
    fortressPlacementMode = false;
    fortressPreview = null;

    document.getElementById("fortress-placement-banner")?.remove();

    const popupBox = document.getElementById("field-popup-box");
    if (popupBox) popupBox.style.display = "none";

    const fieldInfo = document.getElementById("field-info");
    if (fieldInfo && gameConfig.usePopup === false) fieldInfo.innerHTML = "";

    const url = new URL(window.location);
    url.searchParams.delete("place_fortress");
    window.history.replaceState({}, '', url);

    draw();
});
registerAction("confirmPlaceFortress", (btn) => {
    const ax = parseInt(btn.dataset.x, 10);
    const ay = parseInt(btn.dataset.y, 10);
    if (!ax || !ay) return;

    showConfirmationDialog(
        `Möchtest du die Baustelle deiner Gildenfestung wirklich im 2×2-Gebiet (${ax}:${ay} – ${ax + 1}:${ay + 1}) errichten?`,
        "Ja, platzieren",
        "Abbrechen",
        () => {
            btn.disabled = true;
            showActionLoader("Platziere Gildenfestung...");
            const formData = new URLSearchParams();
            formData.append("action", "place_fortress");
            formData.append("x", ax);
            formData.append("y", ay);

            fetch("ajax/fortress_actions.php", {
                method: "POST",
                headers: {
                    "X-Requested-With": "XMLHttpRequest",
                    "Content-Type": "application/x-www-form-urlencoded"
                },
                body: formData.toString()
            })
                .then(r => r.json())
                .then(data => {
                    hideActionLoader();

                    if (data.success) {
                        fortressPlacementMode = false;
                        fortressPreview = null;

                        document.getElementById("fortress-placement-banner")?.remove();
                        const url = new URL(window.location);
                        url.searchParams.delete("place_fortress");
                        url.searchParams.set("startx", data.anchor_x);
                        url.searchParams.set("starty", data.anchor_y);
                        window.history.replaceState({}, '', url);

                        showGameSuccess(data.message || "Festungs-Baustelle platziert!");
                        refreshMapDataSilently(false, () => {
                            selectedX = null;
                            selectedY = null;
                            selectField(data.anchor_x, data.anchor_y, false);
                        });
                    } else {
                        btn.disabled = false;
                        showGameError(data.error || "Festung konnte nicht platziert werden.");
                    }
                })
                .catch(err => {
                    hideActionLoader();
                    btn.disabled = false;
                    showGameError("Netzwerkfehler beim Platzieren: " + err);
                });
        }
    );
});
registerAction("jumpToHome", (el, e) => {
    if (e) e.stopPropagation();

    if (gameConfig && gameConfig.currentKingdom) {
        selectedX = null;
        selectedY = null;

        jumpTo(gameConfig.currentKingdom.x, gameConfig.currentKingdom.y);
    }
});
registerAction("closeMapPopup", () => {
    const popupBox = document.getElementById("field-popup-box");
    if (popupBox) {
        popupBox.style.display = "none";

        selectedX = null;
        selectedY = null;
        fortressPreview = null;

        draw();
    }
});
registerAction("openShareCoordsModal", (el) => {
    const x = el.dataset.x;
    const y = el.dataset.y;
    openOverlay(`ajax/share_coords_modal.php?x=${x}&y=${y}`, "Koordinaten teilen", "460px");
});

function registerMapActivity() {
    lastMapInteraction = Date.now();
}

["mousemove", "mousedown", "keydown", "touchstart", "wheel"].forEach(evt => {
    window.addEventListener(evt, registerMapActivity, {passive: true});
});

function renderMapFieldPanel(html, anchorX, anchorY, spanTiles = 1) {
    const usePopup = gameConfig.usePopup !== false;
    const popupBox = document.getElementById("field-popup-box");
    const fieldInfoEl = document.getElementById("field-info");

    if (usePopup) {
        if (fieldInfoEl) fieldInfoEl.style.display = "none";
        if (popupBox) {
            const closeBtnHtml = `<button type="button" class="map-popup-close-btn" data-on-click="closeMapPopup" title="Schließen">&times;</button>`;
            popupBox.innerHTML = closeBtnHtml + html;
            popupBox.style.display = "block";

            const scaledTile = BASE_TILE_SIZE * zoom;
            const boxSize = scaledTile * spanTiles;
            const tileScreenX = (anchorX - 1) * scaledTile + currentTranslateX;
            const tileScreenY = (anchorY - 1) * scaledTile + currentTranslateY;
            const containerWidth = viewport.offsetWidth;
            const containerHeight = viewport.offsetHeight;
            const popupWidth = popupBox.offsetWidth;
            const popupHeight = popupBox.offsetHeight;

            let posX = tileScreenX + (boxSize / 2) - (popupWidth / 2);
            let posY = tileScreenY + boxSize + 8;

            if (posY + popupHeight > containerHeight - 10) {
                posY = tileScreenY - popupHeight - 8;
            }
            if (posY < 10) posY = 10;
            if (posX + popupWidth > containerWidth - 10) {
                posX = containerWidth - popupWidth - 10;
            }
            if (posX < 10) posX = 10;

            popupBox.style.left = posX + "px";
            popupBox.style.top = posY + "px";
        }
    } else {
        if (popupBox) popupBox.style.display = "none";
        if (fieldInfoEl) {
            fieldInfoEl.style.display = "block";
            fieldInfoEl.innerHTML = html;
        }
    }

    if (typeof initAutomaticCountdowns === "function") {
        initAutomaticCountdowns();
    }
    draw();
}

function escapeMapHtml(str) {
    return String(str ?? "")
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#039;");
}

function getFortressAt(x, y) {
    const list = window.fortressesList || [];
    const span = (gameConfig.constants?.FORTRESS_GRID_SIZE || 2) - 1;
    for (let i = 0; i < list.length; i++) {
        const f = list[i];
        if (x >= f.mapx && x <= f.mapx + span && y >= f.mapy && y <= f.mapy + span) {
            return f;
        }
    }
    return null;
}

function normalizeFortressAnchor(x, y) {
    const gridSize = gameConfig.constants?.FORTRESS_GRID_SIZE || 2;
    const maxAnchorX = MAX_X - gridSize + 1;
    const maxAnchorY = MAX_Y - gridSize + 1;
    return {
        x: Math.max(1, Math.min(x, maxAnchorX)),
        y: Math.max(1, Math.min(y, maxAnchorY))
    };
}

function checkFortressPlacementLocal(clickX, clickY) {
    const gridSize = gameConfig.constants?.FORTRESS_GRID_SIZE || 2;
    const tileCount = gridSize * gridSize;
    const anchor = normalizeFortressAnchor(clickX, clickY);
    const ax = anchor.x;
    const ay = anchor.y;

    let valid = true;
    let reason = "";
    const tiles = [];
    let foodSum = 0, woodSum = 0, stoneSum = 0, goldSum = 0;

    for (let dy = 0; dy < gridSize; dy++) {
        for (let dx = 0; dx < gridSize; dx++) {
            const tx = ax + dx;
            const ty = ay + dy;
            const tile = getTileAt(tx, ty);
            const kid = tile ? (tile[3] ?? -1) : -999;
            const fieldtype = tile ? tile[2] : 5;
            const inEventCenter = (tx >= 49 && tx <= 51 && ty >= 49 && ty <= 51);
            const isFree = (tile !== null && kid === -1 && !inEventCenter);

            if (!isFree) {
                valid = false;
                if (!reason) {
                    reason = inEventCenter
                        ? "Im Auge des Sturms kann keine Festung errichtet werden."
                        : "Mindestens eines der 4 Felder ist bereits belegt.";
                }
            }

            const fRate = gameConfig.fieldRates?.[fieldtype];
            if (fRate) {
                foodSum += fRate.food / tileCount;
                woodSum += fRate.wood / tileCount;
                stoneSum += fRate.stone / tileCount;
                goldSum += fRate.gold / tileCount;
            }

            tiles.push({
                x: tx,
                y: ty,
                fieldtype: fieldtype,
                biomeName: fRate?.name || "Unbekannt",
                isFree: isFree
            });
        }
    }

    return {
        anchorX: ax,
        anchorY: ay,
        valid: valid,
        reason: reason,
        tiles: tiles,
        rates: {
            food: Math.round(foodSum),
            wood: Math.round(woodSum),
            stone: Math.round(stoneSum),
            gold: Math.round(goldSum)
        }
    };
}

function hasBurningKingdomInView() {
    if (!burningKingdoms || burningKingdoms.length === 0 || zoom < 0.4) return false;

    const filterPlayers = document.getElementById("filter-players")?.checked ?? true;
    if (!filterPlayers) return false;

    const scaledTile = BASE_TILE_SIZE * zoom;
    const viewW = viewport.offsetWidth;
    const viewH = viewport.offsetHeight;

    for (let i = 0; i < burningKingdoms.length; i++) {
        const tile = burningKingdoms[i];
        const posX = (tile[0] - 1) * scaledTile + currentTranslateX;
        const posY = (tile[1] - 1) * scaledTile + currentTranslateY;

        if (posX + scaledTile >= 0 && posX <= viewW && posY + scaledTile >= 0 && posY <= viewH) {
            return true;
        }
    }
    return false;
}

function createSmartMapImage(filename, onLoadCallback) {
    const img = new Image();
    const defaultPath = `images/icons/${filename}`;
    const winterPath = `images/winter/icons/${filename}`;

    let finished = false;
    const onDone = () => {
        if (!finished) {
            finished = true;
            if (onLoadCallback) onLoadCallback(img);
        }
    };

    img.onload = onDone;

    if (isWinter) {
        img.onerror = () => {
            img.onerror = onDone;
            img.src = defaultPath;
        };

        img.src = winterPath;
    } else {
        img.onerror = onDone;
        img.src = defaultPath;
    }

    return img;
}

function scheduleNextMapPoll() {
    clearTimeout(mapPollTimeout);
    const isIdle = (Date.now() - lastMapInteraction) >= MAP_IDLE_THRESHOLD;
    const interval = isIdle ? MAP_POLL_IDLE_INTERVAL : MAP_POLL_ACTIVE_INTERVAL;

    mapPollTimeout = setTimeout(() => {
        if (!document.hidden) {
            refreshMapDataSilently(false, () => {
                scheduleNextMapPoll();
            });
        } else {
            scheduleNextMapPoll();
        }
    }, interval);
}

function showMapSyncSpinner(show) {
    const spinner = document.getElementById("map-sync-indicator");
    if (spinner) {
        spinner.style.display = show ? "block" : "none";
    }
}

function buildBiomeMapCache() {
    const grid = {};
    mapData.forEach(t => {
        if (!grid[t[0]]) grid[t[0]] = {};
        grid[t[0]][t[1]] = t[2];
    });

    const getB = (x, y, self) => (grid[x] && grid[x][y] !== undefined) ? grid[x][y] : self;

    mapCache = {1: [], 2: [], 3: [], 4: []};

    mapData.forEach(tile => {
        const [x, y, fieldtype] = tile;
        if (fieldtype === 5) return;

        const n = getB(x, y - 1, fieldtype) === fieldtype;
        const s = getB(x, y + 1, fieldtype) === fieldtype;
        const w = getB(x - 1, y, fieldtype) === fieldtype;
        const o = getB(x + 1, y, fieldtype) === fieldtype;

        const nw = getB(x - 1, y - 1, fieldtype) === fieldtype;
        const no = getB(x + 1, y - 1, fieldtype) === fieldtype;
        const sw = getB(x - 1, y + 1, fieldtype) === fieldtype;
        const so = getB(x + 1, y + 1, fieldtype) === fieldtype;

        const rTL = !n && !w;
        const rTR = !n && !o;
        const rBR = !s && !o;
        const rBL = !s && !w;

        const inTL = n && w && !nw;
        const inTR = n && o && !no;
        const inBR = s && o && !so;
        const inBL = s && w && !sw;

        mapCache[fieldtype].push({
            x: x,
            y: y,
            corners: [rTL, rTR, rBR, rBL],
            edges: [!n, !s, !w, !o],
            inners: [inTL, inTR, inBR, inBL]
        });
    });
}

function runMapAnimationLoop(time) {
    if (!burningKingdoms || burningKingdoms.length === 0) {
        mapAnimLoopRunning = false;
        return;
    }

    if (!document.hidden && hasBurningKingdomInView()) {
        if (time - lastAnimFrame >= 40) {
            draw();
        }
    }

    requestAnimationFrame(runMapAnimationLoop);
}

function ensureMapAnimationLoop() {
    if (!mapAnimLoopRunning && burningKingdoms.length > 0) {
        mapAnimLoopRunning = true;
        requestAnimationFrame(runMapAnimationLoop);
    }
}

function rebuildMapIndices() {
    burningKingdoms = [];
    entityTiles = [];

    for (let i = 0; i < mapData.length; i++) {
        const t = mapData[i];
        const kid = t[3] ?? -1;

        if (kid !== -1 || (t[16] || 0) > 0 || !!t[12]) {
            entityTiles.push(t);

            if (kid > 0 && t[5]) {
                burningKingdoms.push(t);
            }
        }
    }

    ensureMapAnimationLoop();
}

function getTileAt(x, y) {
    if (x < 1 || x > MAX_X || y < 1 || y > MAX_Y) return null;

    const direct = mapData[(y - 1) * MAX_X + (x - 1)];
    if (direct && direct[0] === x && direct[1] === y) return direct;

    return mapData.find(t => t[0] === x && t[1] === y) || null;
}

document.addEventListener("DOMContentLoaded", () => {
    viewport = document.getElementById("map-viewport");
    canvas = document.getElementById("map-canvas");
    if (!canvas) return;
    ctx = canvas.getContext("2d", {alpha: false});

    const iconSources = {
        house: 'icon_house.png',
        town: 'icon_town.png',
        tower2: 'icon_tower2.png',
        castle: 'icon_castle.png',
        bigCastle: 'icon_big_castle.png',
        gems: 'icon_gems.png',
        fire: 'icon_fire.png',
        monster1: 'icon_goblin.png',        // Level 1-3
        monster2: 'icon_golem_small.png',   // Level 4-7
        monster3: 'icon_dragon_small.png',  // Level 8-10
        ruin: 'icon_ruins.png',
        mine: 'icon_mine.png',
        gift: 'icon_gift.png',
        fortressSite: 'icon_fortress_site.png',
        fortress: 'icon_fortress.png'
    };
    if (isWinter) {
        iconSources.winterHat = 'icon_winter_hat.png';
    }

    let loadedCount = 0;
    const totalIcons = Object.keys(iconSources).length;

    for (let key in iconSources) {
        images[key] = createSmartMapImage(iconSources[key], () => {
            if (++loadedCount === totalIcons) startMap();
        });
    }

    function startMap() {
        const mapCont = document.getElementById("map-container");

        gameConfig = JSON.parse(mapCont.dataset.config);
        const usePopup = gameConfig.usePopup !== false;
        fortressPlacementMode = Boolean(gameConfig.fortressPlacementMode);
        selectedX = parseInt(mapCont.dataset.startX) || 1;
        selectedY = parseInt(mapCont.dataset.startY) || 1;

        if (window.innerWidth < 600) {
            zoom = 0.5;
        } else {
            zoom = 1.0;
        }

        const savedZoom = sessionStorage.getItem("last_map_zoom");
        if (savedZoom !== null) {
            const parsed = parseFloat(savedZoom);

            if (!isNaN(parsed) && parsed >= 0.15 && parsed <= 2.0) {
                zoom = parsed;
            }

            sessionStorage.removeItem("last_map_zoom");
        }

        const urlParams = new URLSearchParams(window.location.search);
        const hasCoordsParam = urlParams.has("startx") && urlParams.has("starty");

        fetch("ajax/map_full_load.php", {headers: {"X-Requested-With": "XMLHttpRequest"}})
            .then(r => r.json())
            .then(data => {
                mapData = data.map_data;
                window.activeEventInfo = data.event_info;
                window.fortressesList = data.fortresses || [];
                mapCache = null;
                rebuildMapIndices();

                if (gameConfig.useAutoTiling) {
                    buildBiomeMapCache();
                }

                resizeCanvas();
                centerMapOn(selectedX, selectedY, true);

                document.getElementById("map-loader").style.display = "none";

                if (!fortressPlacementMode && (!usePopup || hasCoordsParam)) {
                    selectField(selectedX, selectedY, true);

                    if (window.innerWidth <= 1392 && !usePopup) {
                        const statusMsg = document.querySelector(".big-box-content > .info-box");
                        const legend = document.getElementById("map-container");

                        const targetElement = statusMsg || legend;
                        const yOffset = targetElement === statusMsg ? -60 : -20;

                        if (targetElement) {
                            const y = targetElement.getBoundingClientRect().top + window.pageYOffset + yOffset;

                            window.scrollTo({top: y, behavior: "smooth"});
                        }
                    }
                } else {
                    draw();
                }
            });
    }

    // Events
    document.addEventListener("click", (e) => {
        const btn = e.target.closest('[data-url*="send_troops.php"]');

        if (btn) {
            sessionStorage.setItem("last_map_zoom", zoom.toString());
        }

        const mapContainer = document.getElementById("map-container");
        const popupBox = document.getElementById("field-popup-box");

        if (!popupBox || popupBox.style.display === "none") return;

        const isKingdomNav = e.target.closest(
            ".mobile-kingdom-display, .mobile-kingdom-dropdown, .mobile-nav-arrow, .kingdom-switch-container, select[name='choosekingdom'], #nav-right-menu, .right-container"
        );
        if (isKingdomNav) {
            return;
        }

        if (mapContainer && !mapContainer.contains(e.target) && !e.target.closest(".overlay-modal, #info-box-overlay")) {
            popupBox.style.display = "none";

            selectedX = null;
            selectedY = null;

            draw();
        }
    });

    window.addEventListener("resize", resizeCanvas);
    viewport.addEventListener("wheel", handleWheel, {passive: false});
    viewport.addEventListener("mousedown", dragStart);
    window.addEventListener("mousemove", dragMove);
    window.addEventListener("mouseup", dragEnd);
    viewport.addEventListener("touchstart", (e) => {
        if (e.touches.length === 1) {
            dragStart(e.touches[0]);
        } else if (e.touches.length === 2) {
            cancelAnimationFrame(momentumID);

            initialPinchDistance = Math.hypot(
                e.touches[0].pageX - e.touches[1].pageX,
                e.touches[0].pageY - e.touches[1].pageY
            );
        }
    }, {passive: false});

    window.addEventListener("touchmove", (e) => {
        if (e.touches.length === 1 && isDragging) {
            if (e.cancelable) e.preventDefault();

            dragMove(e.touches[0]);
        } else if (e.touches.length === 2) {
            if (e.cancelable) e.preventDefault();
            if (isAutoPanning) return;

            const currentDist = Math.hypot(
                e.touches[0].pageX - e.touches[1].pageX,
                e.touches[0].pageY - e.touches[1].pageY
            );

            if (initialPinchDistance !== null) {
                const factor = currentDist / initialPinchDistance;
                const rect = canvas.getBoundingClientRect();

                const centerX = (e.touches[0].clientX + e.touches[1].clientX) / 2;
                const centerY = (e.touches[0].clientY + e.touches[1].clientY) / 2;

                applyZoomAt(zoom * factor, centerX - rect.left, centerY - rect.top);
                initialPinchDistance = currentDist;
            }
        }
    }, {passive: false});

    window.addEventListener("touchend", () => {
        isDragging = false;
        initialPinchDistance = null;
        if (wasDragged && Date.now() - lastMoveTime < 100) {
            applyMomentum();
        }
    });

    const searchForm = document.getElementById("update-map");
    if (searchForm) {
        searchForm.addEventListener("submit", (e) => {
            e.preventDefault();
            jumpTo(parseInt(document.getElementById('startx').value), parseInt(document.getElementById('starty').value));
        });
    }

    const pathToggle = document.getElementById("show-path-toggle");
    if (pathToggle) {
        pathToggle.addEventListener("change", () => {
            document.cookie = "me_map_show_path=" + (pathToggle.checked ? "1" : "0") + "; path=/; max-age=31536000; SameSite=Lax";
            draw();
        });
    }

    ["startx", "starty"].forEach(id => {
        const input = document.getElementById(id);
        if (input) {
            input.addEventListener('input', function () {
                let val = this.value.replace(/\D/g, '');

                if (val.length > 1 && val.startsWith('0')) {
                    val = val.replace(/^0+/, '');
                }

                if (val !== '') {
                    let num = parseInt(val);
                    if (num > MAP_DIMENSION) val = '100';
                    if (num < 1 && val.length >= 1) val = '1';
                }

                this.value = val;
            });

            input.addEventListener('keydown', function (e) {
                const allowedKeys = ['Backspace', 'Delete', 'Tab', 'ArrowLeft', 'ArrowRight', 'Enter'];

                if (!allowedKeys.includes(e.key) && !/^\d$/.test(e.key)) {
                    e.preventDefault();
                }
            });
        }
    });

    const filterIds = ["filter-players", "filter-resources", "filter-monsters", "filter-ruins", "filter-mines",
        "filter-fortresses"];
    filterIds.forEach(id => {
        const el = document.getElementById(id);
        if (el) {
            el.addEventListener("change", () => {
                draw();
            });
        }
    });

    scheduleNextMapPoll();

    document.addEventListener("visibilitychange", () => {
        if (!document.hidden && (Date.now() - lastMapSync >= 30000)) {
            refreshMapDataSilently(false);
        }
    });
});

function applyZoomAt(newZoom, mouseX, mouseY) {
    cancelAnimationFrame(momentumID);
    velocityX = 0;
    velocityY = 0;

    if (isAutoPanning) {
        cancelAnimationFrame(panAnimationID);
        isAutoPanning = false;
    }

    const oldZoom = zoom;
    zoom = Math.max(0.15, Math.min(2.0, newZoom));

    if (oldZoom !== zoom) {
        const worldX = (mouseX - currentTranslateX) / oldZoom;
        const worldY = (mouseY - currentTranslateY) / oldZoom;

        currentTranslateX = mouseX - (worldX * zoom);
        currentTranslateY = mouseY - (worldY * zoom);

        clampMapPosition();
        draw();
    }
}

function resizeCanvas() {
    const ratio = window.devicePixelRatio || 1;
    const newWidth = viewport.offsetWidth;
    const newHeight = viewport.offsetHeight;

    const currentIsMobile = window.innerWidth < 600;
    if (currentIsMobile !== isMobileView) {
        isMobileView = currentIsMobile;
        zoom = isMobileView ? 0.5 : 1.0;

        if (selectedX && selectedY) {
            centerMapOn(selectedX, selectedY, true);
        }
    }

    canvas.width = newWidth * ratio;
    canvas.height = newHeight * ratio;
    canvas.style.width = newWidth + "px";
    canvas.style.height = newHeight + "px";

    ctx.scale(ratio, ratio);
    ctx.imageSmoothingEnabled = IMAGE_SMOOTHING;

    clampMapPosition();
    draw();
}

function drawAutoTiles(scaledTile) {
    const viewW = viewport.offsetWidth;
    const viewH = viewport.offsetHeight;

    ctx.fillStyle = COLORS[5];
    ctx.fillRect(0, 0, viewW, viewH);

    const size = scaledTile + 0.4;
    const useCurves = zoom > 0.2;
    const r = Math.max(2, Math.round(scaledTile * gameConfig.autoTilingRadius));
    const pad = Math.round(scaledTile * gameConfig.autoTilingPadding);

    [2, 4, 3, 1].forEach(type => {
        const tiles = mapCache[type];
        if (!tiles) return;

        ctx.fillStyle = COLORS[type];
        ctx.beginPath();

        let hasVisibleInnerCorners = false;

        for (let i = 0; i < tiles.length; i++) {
            const tile = tiles[i];
            const posX = (tile.x - 1) * scaledTile + currentTranslateX;
            const posY = (tile.y - 1) * scaledTile + currentTranslateY;

            if (posX + scaledTile < 0 || posX > viewW || posY + scaledTile < 0 || posY > viewH) continue;

            if (useCurves) {
                const [cTL, cTR, cBR, cBL] = tile.corners;
                const [edgeN, edgeS, edgeW, edgeO] = tile.edges;
                const [inTL, inTR, inBR, inBL] = tile.inners;

                const x = posX + (edgeW ? pad : 0);
                const y = posY + (edgeN ? pad : 0);
                const w = size - (edgeW ? pad : 0) - (edgeO ? pad : 0);
                const h = size - (edgeN ? pad : 0) - (edgeS ? pad : 0);

                if (cTL || cTR || cBR || cBL) {
                    ctx.roundRect(x, y, w, h, [
                        cTL ? r : 0,
                        cTR ? r : 0,
                        cBR ? r : 0,
                        cBL ? r : 0
                    ]);
                } else {
                    ctx.rect(x, y, w, h);
                }

                if (inTL || inTR || inBR || inBL) {
                    hasVisibleInnerCorners = true;
                }
            } else {
                ctx.rect(posX, posY, size, size);
            }
        }
        ctx.fill();

        if (useCurves && hasVisibleInnerCorners) {
            ctx.fillStyle = COLORS[5];
            ctx.beginPath();

            for (let i = 0; i < tiles.length; i++) {
                const tile = tiles[i];
                const [inTL, inTR, inBR, inBL] = tile.inners;
                if (!inTL && !inTR && !inBR && !inBL) continue;

                const posX = (tile.x - 1) * scaledTile + currentTranslateX;
                const posY = (tile.y - 1) * scaledTile + currentTranslateY;
                if (posX + scaledTile < 0 || posX > viewW || posY + scaledTile < 0 || posY > viewH) continue;

                if (inTL) {
                    ctx.moveTo(posX, posY);
                    ctx.arc(posX, posY, pad, 0, 0.5 * Math.PI, false);
                    ctx.closePath();
                }
                if (inTR) {
                    ctx.moveTo(posX + size, posY);
                    ctx.arc(posX + size, posY, pad, 0.5 * Math.PI, Math.PI, false);
                    ctx.closePath();
                }
                if (inBR) {
                    ctx.moveTo(posX + size, posY + size);
                    ctx.arc(posX + size, posY + size, pad, Math.PI, 1.5 * Math.PI, false);
                    ctx.closePath();
                }
                if (inBL) {
                    ctx.moveTo(posX, posY + size);
                    ctx.arc(posX, posY + size, pad, 1.5 * Math.PI, 2 * Math.PI, false);
                    ctx.closePath();
                }
            }
            ctx.fill();
        }
    });
}

function drawNormal(scaledTile) {
    const viewW = viewport.offsetWidth;
    const viewH = viewport.offsetHeight;

    ctx.fillStyle = "#1a120b";
    ctx.fillRect(0, 0, viewW, viewH);

    for (let type in mapCache) {
        ctx.fillStyle = COLORS[type];
        ctx.beginPath();

        mapCache[type].forEach(tile => {
            const [x, y] = tile;
            const posX = (x - 1) * scaledTile + currentTranslateX;
            const posY = (y - 1) * scaledTile + currentTranslateY;
            if (posX + scaledTile >= 0 && posX <= viewW && posY + scaledTile >= 0 && posY <= viewH) {
                ctx.rect(posX, posY, scaledTile + 0.4, scaledTile + 0.4);
            }
        });

        ctx.fill();
    }
}


function draw() {
    if (!mapData.length) return;

    lastAnimFrame = performance.now();

    if (!mapCache) {
        if (gameConfig.useAutoTiling) {
            buildBiomeMapCache();
        } else {
            mapCache = {1: [], 2: [], 3: [], 4: [], 5: []};
            mapData.forEach(tile => {
                if (mapCache[tile[2]]) mapCache[tile[2]].push(tile);
            });
        }
    }

    const scaledTile = BASE_TILE_SIZE * zoom;
    const totalMapSize = MAP_DIMENSION * scaledTile;
    const viewW = viewport.offsetWidth;
    const viewH = viewport.offsetHeight;

    if (gameConfig.useAutoTiling) {
        drawAutoTiles(scaledTile);
    } else {
        drawNormal(scaledTile);
    }

    if (zoom > 0.15) {
        ctx.strokeStyle = "rgba(0,0,0,0.1)";
        ctx.lineWidth = 1;
        ctx.beginPath();

        const startCol = Math.max(0, Math.floor(-currentTranslateX / scaledTile));
        const endCol = Math.min(MAP_DIMENSION, Math.ceil((viewW - currentTranslateX) / scaledTile));
        const startRow = Math.max(0, Math.floor(-currentTranslateY / scaledTile));
        const endRow = Math.min(MAP_DIMENSION, Math.ceil((viewH - currentTranslateY) / scaledTile));

        const minX = Math.max(0, currentTranslateX);
        const maxX = Math.min(viewW, currentTranslateX + totalMapSize);
        const minY = Math.max(0, currentTranslateY);
        const maxY = Math.min(viewH, currentTranslateY + totalMapSize);

        for (let c = startCol; c <= endCol; c++) {
            const px = c * scaledTile + currentTranslateX;
            ctx.moveTo(px, minY);
            ctx.lineTo(px, maxY);
        }
        for (let r = startRow; r <= endRow; r++) {
            const py = r * scaledTile + currentTranslateY;
            ctx.moveTo(minX, py);
            ctx.lineTo(maxX, py);
        }
        ctx.stroke();
    }

    const showIcons = zoom > 0.1;

    if (showIcons) {
        const filterPlayers = document.getElementById("filter-players").checked;
        const filterResources = document.getElementById("filter-resources").checked;
        const filterMonsters = document.getElementById("filter-monsters").checked;
        const filterRuins = document.getElementById("filter-ruins").checked;
        const filterMines = document.getElementById("filter-mines")?.checked;
        const filterFortresses = document.getElementById("filter-fortresses")?.checked ?? true;

        if (filterFortresses && window.fortressesList && window.fortressesList.length > 0) {
            const gridSize = gameConfig.constants?.FORTRESS_GRID_SIZE || 2;
            const fSize = scaledTile * gridSize;
            const myGid = gameConfig.currentKingdom?.guildId || -1;

            window.fortressesList.forEach(f => {
                const fPosX = (f.mapx - 1) * scaledTile + currentTranslateX;
                const fPosY = (f.mapy - 1) * scaledTile + currentTranslateY;
                if (fPosX + fSize < 0 || fPosX > viewW || fPosY + fSize < 0 || fPosY > viewH) return;

                const isOwnGuild = (myGid > 0 && f.guild_id === myGid);
                const isEnemyGuild = (myGid > 0 && f.guild_id !== myGid);

                if (isOwnGuild) {
                    ctx.fillStyle = "rgba(0, 123, 255, 0.30)";
                    ctx.strokeStyle = "#007bff";
                    ctx.lineWidth = 2;
                    ctx.fillRect(fPosX, fPosY, fSize, fSize);
                    ctx.strokeRect(fPosX + 1, fPosY + 1, fSize - 2, fSize - 2);
                } else if (isEnemyGuild) {
                    ctx.fillStyle = "rgba(220, 53, 69, 0.30)";
                    ctx.strokeStyle = "#dc3545";
                    ctx.lineWidth = 2;
                    ctx.fillRect(fPosX, fPosY, fSize, fSize);
                    ctx.strokeRect(fPosX + 1, fPosY + 1, fSize - 2, fSize - 2);
                } else {
                    ctx.lineWidth = 1;
                    ctx.strokeRect(fPosX + 1, fPosY + 1, fSize - 2, fSize - 2);
                }


                const primaryImg = f.is_built ? images.fortress : images.fortressSite;
                const fallbackImg = f.is_built ? images.bigCastle : images.ruin;
                const drawImg = (primaryImg && primaryImg.complete && primaryImg.naturalWidth > 0) ? primaryImg : fallbackImg;
                if (drawImg && drawImg.complete && drawImg.naturalWidth > 0) {
                    const iconScale = 0.65;
                    const iconPad = (1 - iconScale) / 2;
                    ctx.drawImage(drawImg, fPosX + fSize * iconPad, fPosY + fSize * iconPad, fSize * iconScale, fSize * iconScale);
                }

                if (!f.is_built && zoom >= 0.4) {
                    const pct = f.work_total > 0 ? Math.min(1, f.work_done / f.work_total) : 0;
                    const barPad = fSize * 0.1;
                    const barW = fSize - (barPad * 2);
                    const barH = Math.max(4, Math.round(scaledTile * 0.12));
                    const barX = fPosX + barPad;
                    const barY = fPosY + fSize - barH - Math.max(3, Math.round(scaledTile * 0.08));

                    ctx.fillStyle = "rgba(0, 0, 0, 0.75)";
                    ctx.fillRect(barX, barY, barW, barH);
                    ctx.fillStyle = "#2ecc71";
                    ctx.fillRect(barX, barY, barW * pct, barH);
                    ctx.strokeStyle = "#a57c00";
                    ctx.lineWidth = 1;
                    ctx.strokeRect(barX, barY, barW, barH);
                }
            });
        }

        entityTiles.forEach(tile => {
            const [x, y, , kid = -1, level = 0, isBurning = false, monsterLevel = 0, , , ,
                owner_id = 0, , myTroopIcon = "", enemyGuildId = -1, , mineInfo = null, giftDay = 0] = tile;

            if (kid === -1 && giftDay === 0 && !myTroopIcon) return;

            const posX = (x - 1) * scaledTile + currentTranslateX;
            const posY = (y - 1) * scaledTile + currentTranslateY;

            if (posX + scaledTile < 0 || posX > viewW || posY + scaledTile < 0 || posY > viewH) return;

            if (giftDay > 0) {
                ctx.drawImage(images.gift, posX + scaledTile * 0.15, posY + scaledTile * 0.15, scaledTile * 0.7, scaledTile * 0.7);

                if (scaledTile >= 12) {
                    const badgeW = Math.round(scaledTile * 0.34);
                    const badgeH = Math.round(scaledTile * 0.26);
                    const bX = posX + scaledTile - badgeW - (scaledTile * 0.04);
                    const bY = posY + (scaledTile * 0.04);

                    ctx.fillStyle = "rgba(0, 0, 0, 0.85)";
                    ctx.strokeStyle = "#d4af37";
                    ctx.lineWidth = Math.max(0.5, zoom);
                    ctx.fillRect(bX, bY, badgeW, badgeH);
                    ctx.strokeRect(bX, bY, badgeW, badgeH);

                    const fontSize = badgeH * 0.72;
                    ctx.fillStyle = "#d4af37";
                    ctx.font = `bold ${fontSize.toFixed(1)}px "Roboto Mono", monospace`;
                    ctx.textAlign = "center";
                    ctx.textBaseline = "middle";
                    ctx.fillText(giftDay, bX + (badgeW / 2), bY + (badgeH / 2) + (fontSize * 0.05));
                }
            }

            if (kid > 0 && !filterPlayers) return;
            if (kid === -2 && !filterResources) return;
            if (kid === -3 && !filterMonsters) return;
            if (kid === -4 && !filterRuins) return;
            if (kid === -5 && !filterMines) return;
            if (kid === -7) return;

            if (kid === -999) {
                ctx.fillStyle = "rgba(230, 0, 0, 0.1)";
                ctx.fillRect(posX, posY, scaledTile, scaledTile);

                const isEventActive = window.activeEventInfo && window.activeEventInfo.is_active;
                if (!isEventActive) {
                    ctx.strokeStyle = "rgb(230, 0, 0)";
                    ctx.lineWidth = 2;
                    ctx.beginPath();
                    if (x === 49) {
                        ctx.moveTo(posX, posY);
                        ctx.lineTo(posX, posY + scaledTile);
                    }
                    if (x === 51) {
                        ctx.moveTo(posX + scaledTile, posY);
                        ctx.lineTo(posX + scaledTile, posY + scaledTile);
                    }
                    if (y === 49) {
                        ctx.moveTo(posX, posY);
                        ctx.lineTo(posX + scaledTile, posY);
                    }
                    if (y === 51) {
                        ctx.moveTo(posX, posY + scaledTile);
                        ctx.lineTo(posX + scaledTile, posY + scaledTile);
                    }
                    ctx.stroke();
                }
                return;
            }

            if (kid === -2) {
                ctx.drawImage(images.gems, posX + scaledTile * 0.2, posY + scaledTile * 0.2, scaledTile * 0.6, scaledTile * 0.6);
            } else if (kid === -3) {
                let mIcon = images.monster1;
                if (monsterLevel >= 8) mIcon = images.monster3;
                else if (monsterLevel >= 4) mIcon = images.monster2;

                ctx.drawImage(mIcon, posX + scaledTile * 0.1, posY + scaledTile * 0.1, scaledTile * 0.8, scaledTile * 0.8);

                if (isWinter && images.winterHat && images.winterHat.complete && images.winterHat.naturalWidth !== 0 && monsterLevel < 8) {
                    const cfg = (monsterLevel < 4) ? WINTER_HAT_CONFIG.goblin : WINTER_HAT_CONFIG.golem;
                    const hatSize = scaledTile * cfg.size;
                    const hatX = posX + (scaledTile * cfg.x);
                    const hatY = posY + (scaledTile * cfg.y);

                    ctx.drawImage(images.winterHat, hatX, hatY, hatSize, hatSize);
                }
            } else if (kid === -4) {
                ctx.drawImage(images.ruin, posX + scaledTile * 0.1, posY + scaledTile * 0.1, scaledTile * 0.8, scaledTile * 0.8);
            } else if (kid === -5) {
                const mInfo = mineInfo || {};
                const hasMyMiners = (mInfo.my_troops > 0);
                const isAllyMine = (gameConfig.currentKingdom.guildId > 0 && enemyGuildId === gameConfig.currentKingdom.guildId);

                if (hasMyMiners) {
                    ctx.fillStyle = "rgba(11, 218, 81, 0.4)";
                    ctx.strokeStyle = "#0BDA51";
                    ctx.lineWidth = 1;
                    ctx.fillRect(posX, posY, scaledTile, scaledTile);
                    ctx.strokeRect(posX, posY, scaledTile, scaledTile);
                } else if (isAllyMine) {
                    ctx.fillStyle = "rgba(0, 123, 255, 0.4)";
                    ctx.strokeStyle = "#007bff";
                    ctx.lineWidth = 1;
                    ctx.fillRect(posX, posY, scaledTile, scaledTile);
                    ctx.strokeRect(posX, posY, scaledTile, scaledTile);
                }

                ctx.drawImage(images.mine, posX + scaledTile * 0.1, posY + scaledTile * 0.1, scaledTile * 0.8, scaledTile * 0.8);
            } else if (kid > 0) {
                const isOwn = (owner_id === gameConfig.currentKingdom.ownerId);
                const isAlly = (gameConfig.currentKingdom.guildId > 0 && enemyGuildId === gameConfig.currentKingdom.guildId);
                const isEnemyGuild = (gameConfig.currentKingdom.guildId > 0 && enemyGuildId !== -1 && enemyGuildId !== gameConfig.currentKingdom.guildId);

                if (isOwn) {
                    ctx.fillStyle = "rgba(11, 218, 81, 0.4)";
                    ctx.strokeStyle = "#0BDA51";
                    ctx.lineWidth = 1;
                    ctx.fillRect(posX, posY, scaledTile, scaledTile);
                    ctx.strokeRect(posX, posY, scaledTile, scaledTile);
                } else if (isAlly) {
                    ctx.fillStyle = "rgba(0, 123, 255, 0.4)";
                    ctx.strokeStyle = "#007bff";
                    ctx.lineWidth = 1;
                    ctx.fillRect(posX, posY, scaledTile, scaledTile);
                    ctx.strokeRect(posX, posY, scaledTile, scaledTile);
                } else if (isEnemyGuild) {
                    ctx.fillStyle = "rgba(220, 53, 69, 0.4)";
                    ctx.strokeStyle = "#dc3545";
                    ctx.lineWidth = 1;
                    ctx.fillRect(posX, posY, scaledTile, scaledTile);
                    ctx.strokeRect(posX, posY, scaledTile, scaledTile);
                }

                let img = images.house;
                if (level === 10) img = images.bigCastle;
                else if (level >= 8) img = images.castle;
                else if (level >= 6) img = images.tower2;
                else if (level >= 3) img = images.town;

                ctx.drawImage(img, posX, posY, scaledTile, scaledTile);

                if (isBurning) {
                    const animTime = (zoom >= 0.4) ? (performance.now() * 0.004) : 0;
                    const tilePhase = (x * 7 + y * 13);

                    const swayTop = Math.sin(animTime * 1.6 + tilePhase) * (scaledTile * 0.04);
                    const heightFlickerTop = 1.0 + Math.sin(animTime * 3.0 + tilePhase) * 0.06;
                    const sizeTop = scaledTile * 0.58;

                    ctx.drawImage(
                        images.fire,
                        posX + scaledTile * 0.32 + swayTop,
                        posY - scaledTile * 0.08 - (sizeTop * (heightFlickerTop - 1.0)),
                        sizeTop,
                        sizeTop * heightFlickerTop
                    );

                    const swayLeft = Math.cos(animTime * 1.9 + tilePhase + 1.2) * (scaledTile * 0.035);
                    const heightFlickerLeft = 1.0 + Math.cos(animTime * 2.7 + tilePhase) * 0.05;
                    const sizeLeft = scaledTile * 0.45;

                    ctx.drawImage(
                        images.fire,
                        posX + scaledTile * 0.02 + swayLeft,
                        posY + scaledTile * 0.4 - (sizeLeft * (heightFlickerLeft - 1.0)),
                        sizeLeft,
                        sizeLeft * heightFlickerLeft
                    );

                    const swayRight = Math.sin(animTime * 2.2 + tilePhase + 2.5) * (scaledTile * 0.03);
                    const sizeRight = scaledTile * 0.3;

                    ctx.drawImage(
                        images.fire,
                        posX + scaledTile * 0.66 + swayRight,
                        posY + scaledTile * 0.6,
                        sizeRight,
                        sizeRight
                    );
                }
            }

            if (myTroopIcon) {
                const miniIconSize = scaledTile * 0.45;
                const padding = 2;
                const miniX = posX + scaledTile - miniIconSize - padding;
                const miniY = posY + scaledTile - miniIconSize - padding;

                ctx.fillStyle = "rgba(0, 0, 0, 0.6)";
                ctx.fillRect(miniX - 1, miniY - 1, miniIconSize + 2, miniIconSize + 2);

                if (!images[myTroopIcon]) {
                    images[myTroopIcon] = createSmartMapImage(`${myTroopIcon}.png`, () => draw());
                }

                if (images[myTroopIcon].complete && images[myTroopIcon].naturalWidth !== 0) {
                    ctx.drawImage(images[myTroopIcon], miniX, miniY, miniIconSize, miniIconSize);
                }
            }
        });

        if (window.activeEventInfo && window.activeEventInfo.is_active) {
            const ev = window.activeEventInfo;
            const scaledTile = BASE_TILE_SIZE * zoom;
            const bossPosX = (49 - 1) * scaledTile + currentTranslateX;
            const bossPosY = (49 - 1) * scaledTile + currentTranslateY;
            const bossSize = scaledTile * 3;

            if (!window.eventMonsterImage) {
                window.eventMonsterImage = createSmartMapImage(`${ev.monster_icon}.png`, () => draw());
            }

            if (window.eventMonsterImage.complete) {
                ctx.drawImage(window.eventMonsterImage, bossPosX, bossPosY, bossSize, bossSize);
            }
        }
    }

    if (fortressPlacementMode && fortressPreview) {
        const gridSize = gameConfig.constants?.FORTRESS_GRID_SIZE || 2;
        const pSize = scaledTile * gridSize;
        const pPosX = (fortressPreview.anchorX - 1) * scaledTile + currentTranslateX;
        const pPosY = (fortressPreview.anchorY - 1) * scaledTile + currentTranslateY;

        if (fortressPreview.valid) {
            ctx.fillStyle = "rgba(11, 218, 81, 0.25)";
            ctx.fillRect(pPosX, pPosY, pSize, pSize);
            ctx.strokeStyle = "#0BDA51";
        } else {
            ctx.fillStyle = "rgba(230, 0, 0, 0.18)";
            ctx.fillRect(pPosX, pPosY, pSize, pSize);
            ctx.fillStyle = "rgba(230, 0, 0, 0.35)";

            fortressPreview.tiles.forEach(t => {
                if (!t.isFree) {
                    ctx.fillRect(
                        (t.x - 1) * scaledTile + currentTranslateX,
                        (t.y - 1) * scaledTile + currentTranslateY,
                        scaledTile,
                        scaledTile
                    );
                }
            });
            ctx.strokeStyle = "rgb(230, 0, 0)";
        }

        ctx.lineWidth = 2;
        ctx.strokeRect(pPosX + 1, pPosY + 1, pSize - 2, pSize - 2);
    } else if (selectedX && selectedY) {
        const isEventSelection = (selectedX >= 49 && selectedX <= 51 && selectedY >= 49 && selectedY <= 51);
        const selectedFortress = getFortressAt(selectedX, selectedY);
        const selLineWidth = zoom >= 0.75 ? 3 : (zoom >= 0.4 ? 2 : 1);
        const offset = (selLineWidth - 1) / 2;
        const sizeDiff = selLineWidth - 1;

        ctx.strokeStyle = "#f62222";
        ctx.lineWidth = selLineWidth;

        if (isEventSelection) {
            const sPosX = (49 - 1) * scaledTile + currentTranslateX;
            const sPosY = (49 - 1) * scaledTile + currentTranslateY;
            const sSize = scaledTile * 3;
            ctx.strokeRect(sPosX + offset, sPosY + offset, sSize - sizeDiff, sSize - sizeDiff);
        } else if (selectedFortress) {
            const gridSize = gameConfig.constants?.FORTRESS_GRID_SIZE || 2;
            const sPosX = (selectedFortress.mapx - 1) * scaledTile + currentTranslateX;
            const sPosY = (selectedFortress.mapy - 1) * scaledTile + currentTranslateY;
            const sSize = scaledTile * gridSize;
            ctx.strokeRect(sPosX + offset, sPosY + offset, sSize - sizeDiff, sSize - sizeDiff);
        } else {
            const sPosX = (selectedX - 1) * scaledTile + currentTranslateX;
            const sPosY = (selectedY - 1) * scaledTile + currentTranslateY;
            ctx.strokeRect(sPosX + offset, sPosY + offset, scaledTile - sizeDiff, scaledTile - sizeDiff);
        }
    }

    if (currentPath.length > 0 && document.getElementById("show-path-toggle")?.checked) {
        drawPath(scaledTile);
    }

    updateCenterCoords();
}

function clampMapPosition() {
    const scaledSize = BASE_TILE_SIZE * zoom * MAP_DIMENSION;
    const minX = viewport.offsetWidth - scaledSize;
    const minY = viewport.offsetHeight - scaledSize;

    if (scaledSize < viewport.offsetWidth) {
        currentTranslateX = (viewport.offsetWidth - scaledSize) / 2;
    } else {
        currentTranslateX = Math.min(0, Math.max(currentTranslateX, minX));
    }

    if (scaledSize < viewport.offsetHeight) {
        currentTranslateY = (viewport.offsetHeight - scaledSize) / 2;
    } else {
        currentTranslateY = Math.min(0, Math.max(currentTranslateY, minY));
    }
}

function applyMomentum() {
    velocityX *= friction;
    velocityY *= friction;
    currentTranslateX += velocityX;
    currentTranslateY += velocityY;

    clampMapPosition();
    draw();

    if (Math.abs(velocityX) > 0.1 || Math.abs(velocityY) > 0.1) {
        momentumID = requestAnimationFrame(applyMomentum);
    }
}

function dragStart(e) {
    if (e.button !== undefined && e.button !== 0) return;
    if (e.cancelable) e.preventDefault();

    if (isAutoPanning) {
        cancelAnimationFrame(panAnimationID);
        isAutoPanning = false;
    }

    cancelAnimationFrame(momentumID);
    cancelAnimationFrame(panAnimationID);

    isDragging = true;
    wasDragged = false;

    initialMouseX = e.pageX;
    initialMouseY = e.pageY;

    startX = e.pageX - currentTranslateX;
    startY = e.pageY - currentTranslateY;
    lastMouseX = e.pageX;
    lastMouseY = e.pageY;
    lastMoveTime = Date.now();
}

function dragMove(e) {
    if (!isDragging) return;

    if (!wasDragged) {
        const moveX = Math.abs(e.pageX - initialMouseX);
        const moveY = Math.abs(e.pageY - initialMouseY);

        if (moveX <= 6 && moveY <= 6) return;

        wasDragged = true;
        fortressPreview = null;

        startX = e.pageX - currentTranslateX;
        startY = e.pageY - currentTranslateY;
        lastMouseX = e.pageX;
        lastMouseY = e.pageY;

        const popupBox = document.getElementById("field-popup-box");
        if (popupBox && popupBox.style.display !== "none") {
            popupBox.style.display = "none";

            selectedX = null;
            selectedY = null;
        }
    }

    velocityX = e.pageX - lastMouseX;
    velocityY = e.pageY - lastMouseY;

    currentTranslateX = e.pageX - startX;
    currentTranslateY = e.pageY - startY;
    lastMouseX = e.pageX;
    lastMouseY = e.pageY;
    lastMoveTime = Date.now();

    clampMapPosition();

    if (!dragDrawPending) {
        dragDrawPending = true;

        requestAnimationFrame(() => {
            draw();

            dragDrawPending = false;
        });
    }
}

function dragEnd(e) {
    if (!isDragging) return;

    isDragging = false;

    if (wasDragged) {
        if (Date.now() - lastMoveTime < 100) applyMomentum();
    } else {
        const rect = canvas.getBoundingClientRect();
        const mouseX = e.pageX - rect.left - window.scrollX;
        const mouseY = e.pageY - rect.top - window.scrollY;

        const tx = Math.floor((mouseX - currentTranslateX) / (BASE_TILE_SIZE * zoom)) + 1;
        const ty = Math.floor((mouseY - currentTranslateY) / (BASE_TILE_SIZE * zoom)) + 1;

        if (tx >= 1 && tx <= MAX_X && ty >= 1 && ty <= MAX_Y) selectField(tx, ty);
    }
}

function handleWheel(e) {
    e.preventDefault();

    const delta = e.deltaY > 0 ? -0.1 : 0.1;
    const rect = canvas.getBoundingClientRect();
    applyZoomAt(zoom + delta, e.clientX - rect.left, e.clientY - rect.top);
}

function selectField(x, y, shouldCenter = false) {
    if (fortressPlacementMode) {
        const preview = checkFortressPlacementLocal(x, y);
        const pCosts = gameConfig.fortressPlaceCosts || {};
        const costBadges = [];
        if (pCosts.coal > 0) costBadges.push(`<span><img src="images/icons/icon_coal.png" class="ressource-icons" alt=""> ${Number(pCosts.coal).toLocaleString("de-DE")}</span>`);
        if (pCosts.iron > 0) costBadges.push(`<span><img src="images/icons/icon_iron.png" class="ressource-icons" alt=""> ${Number(pCosts.iron).toLocaleString("de-DE")}</span>`);
        if (pCosts.sapphire > 0) costBadges.push(`<span><img src="images/icons/icon_sapphire.png" class="ressource-icons" alt=""> ${Number(pCosts.sapphire).toLocaleString("de-DE")}</span>`);
        if (pCosts.diamond > 0) costBadges.push(`<span><img src="images/icons/icon_diamond.png" class="ressource-icons" alt=""> ${Number(pCosts.diamond).toLocaleString("de-DE")}</span>`);
        const costRowHtml = costBadges.length > 0
            ? `<tr><td class="td-mapinfo"><b>Baukosten</b></td><td><div style="display: flex; flex-wrap: wrap; gap: 10px;">${costBadges.join("")}</div></td></tr>`
            : "";

        fortressPreview = preview;
        selectedX = preview.anchorX;
        selectedY = preview.anchorY;
        currentPath = [];
        draw();

        if (shouldCenter) centerMapOn(preview.anchorX + 0.5, preview.anchorY + 0.5);

        const endX = preview.anchorX + 1;
        const endY = preview.anchorY + 1;
        const biomeCounts = new Map();
        preview.tiles.forEach(t => {
            const name = t.biomeName || "Unbekannt";
            biomeCounts.set(name, (biomeCounts.get(name) || 0) + 1);
        });
        const biomesList = Array.from(biomeCounts.entries())
            .sort((a, b) => b[1] - a[1])
            .map(([name, count]) => (count > 1 ? `${count}× ` : "") + escapeMapHtml(name))
            .join(", ");
        const statusHtml = preview.valid
            ? `<span class="passed"><b>Bauplatz verfügbar</b></span>`
            : `<span class="error"><b>Nicht möglich:</b> ${escapeMapHtml(preview.reason)}</span>`;

        const actionHtml = preview.valid
            ? `<button type="button" data-on-click="confirmPlaceFortress" data-x="${preview.anchorX}" data-y="${preview.anchorY}">Baustelle hier platzieren</button>`
            : `<button type="button" disabled>Platzieren nicht möglich</button>`;

        const html = `
        <div class="title-border">Festungs-Standort (2×2)</div>
        <table class="table" style="margin-top: 20px; max-width: 500px; text-align: left;">
            <tr><td class="td-mapinfo"><b>Gebiet</b></td><td>${preview.anchorX}:${preview.anchorY} – ${endX}:${endY}</td></tr>
            <tr><td class="td-mapinfo"><b>Status</b></td><td>${statusHtml}</td></tr>
            <tr><td class="td-mapinfo"><b>Feldtypen</b></td><td style="white-space: normal !important; font-size: 14px !important;">${biomesList}</td></tr>
            <tr>
                <td class="td-mapinfo"><b>Basiserträge / Std.</b></td>
                <td>
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 4px 12px;">
                        <span><img src="images/icons/icon_meat.png" class="ressource-icons" alt=""> +${preview.rates.food.toLocaleString("de-DE")}</span>
                        <span><img src="images/icons/icon_wood.png" class="ressource-icons" alt=""> +${preview.rates.wood.toLocaleString("de-DE")}</span>
                        <span><img src="images/icons/icon_stone.png" class="ressource-icons" alt=""> +${preview.rates.stone.toLocaleString("de-DE")}</span>
                        <span><img src="images/icons/icon_gold.png" class="ressource-icons" alt=""> +${preview.rates.gold.toLocaleString("de-DE")}</span>
                    </div>
                </td>
            </tr>
            ${costRowHtml}
            <tr>
                <td colspan="2" class="td-mapinfo" style="text-align: center;">
                    <div style="display: flex; gap: 8px; justify-content: center; flex-wrap: wrap;">
                        ${actionHtml}
                        <button type="button" data-on-click="cancelFortressPlacement">Abbrechen</button>
                    </div>
                </td>
            </tr>
        </table>`;

        renderMapFieldPanel(html, preview.anchorX, preview.anchorY, 2);
        return;
    }

    if (x === selectedX && y === selectedY && !shouldCenter) return;

    selectedX = x;
    selectedY = y;

    const url = new URL(window.location);
    url.searchParams.set("startx", x);
    url.searchParams.set("starty", y);
    window.history.replaceState({}, '', url);

    draw();

    if (shouldCenter) centerMapOn(x, y);

    const tile = getTileAt(x, y);
    if (!tile) return;

    const [tx, ty, fieldtype, kid = -1, level = 0, , m_lvl = 0, owner = "", kname = "",
        score = 0, ownerId = 0, expiresAt = 0, , enemyGuildId = -1, hasOutgoing = false] = tile;
    const BIOME_NAMES = {1: "Gebirge", 2: "Küste", 3: "Wald", 4: "Wüste", 5: "Hochland"};
    const fieldName = BIOME_NAMES[fieldtype] || "Unbekannt";

    const pathResult = calculatePathLocal(gameConfig.currentKingdom.x, gameConfig.currentKingdom.y, tx, ty);
    currentPath = pathResult.path;

    let baseTravelTime = pathResult.totalTime * gameConfig.currentKingdom.marchMultiplier;
    const nowTime = Math.floor(Date.now() / 1000);

    let isCommandLimitReached = gameConfig.currentKingdom.commandsFull;
    let cmdLimitMsg = `Befehlslimit erreicht (${gameConfig.currentKingdom.occupiedCommands}/${gameConfig.currentKingdom.maxCommands})`;

    let btnDisabled = "";
    if (hasOutgoing) {
        btnDisabled = "disabled title='Truppen bereits unterwegs'";
    } else if (isCommandLimitReached) {
        btnDisabled = `disabled title='${cmdLimitMsg}'`;
    }

    let html = "";
    const coordsRowHtml = `
    <tr>
        <td class="td-mapinfo"><b>Koordinaten</b></td>
        <td>
            <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                <span>${tx}:${ty}</span>
                <img src="images/icons/icon_share.png"
                        data-on-click="openShareCoordsModal" 
                        data-x="${tx}" 
                        data-y="${ty}" 
                        alt="Teilen"
                        style="cursor: pointer;"
                        class="ressource-icons">
            </div>
        </td>
    </tr>`;

    const giftDay = tile[16] || 0;
    if (giftDay > 0) {
        const travelGift = Math.round(baseTravelTime * (gameConfig.constants.ADVENT_TRAVEL_BOOST || 0.025));

        html += `<div class="title-border">Advents-Geschenk (Tag ${giftDay})</div>`;
        html += `<table class="table" style="margin-top: 20px; max-width: 500px; text-align: left;">`;
        html += `${coordsRowHtml}`;
        html += `<tr><td class="td-mapinfo"><b>Belohnung</b></td><td>Rohstoffe, ${giftDay} ${giftDay === 1 ? "Münze" : "Münzen"}<br>& Truppen-Chance</td></tr>`;
        html += `<tr><td class="td-mapinfo"><b>Ankunftszeit</b></td><td>${formatTimeJS(travelGift)} <small style="color: #0BDA51;">(Eilbote)</small></td></tr>`;
        html += `<tr><td colspan="2" class="td-mapinfo" style="text-align: center;">`;

        if (isCommandLimitReached) {
            html += `<small class="error">${cmdLimitMsg}</small>`;
        } else {
            html += `<button data-on-click="openOverlay" data-url="ajax/send_troops.php?x=${tx}&y=${ty}&mode=gift&day=${giftDay}" ${btnDisabled}>Geschenk bergen</button>`;
        }

        html += `</td></tr></table>`;
    } else if (kid === -1) {
        // --- EMPTY FIELD
        html += `<div class="title-border">${fieldName}</div>`;
        html += `<table class="table" style="margin-top: 20px; max-width: 500px; text-align: left;">`;
        html += `${coordsRowHtml}`;
        html += `<tr><td class="td-mapinfo"><b>Ankunftszeit</b></td><td>${formatTimeJS(Math.round(baseTravelTime))}</td></tr>`;
        html += `<tr><td colspan="2" class="td-mapinfo" style="text-align: center;">`;

        if (isCommandLimitReached) {
            html += `<small class="error">${cmdLimitMsg}</small>`;
        } else if (gameConfig.settleStatus && gameConfig.settleStatus.limitReached) {
            if (gameConfig.settleStatus.canResearchImperium) {
                html += `<small class="error">Gründungslimit erreicht! Imperium forschen.</small>`;
            } else {
                html += `<small class="error">Gründungslimit erreicht!</small>`;
            }
        } else if (gameConfig.currentKingdom.troops[gameConfig.constants.SOLDIER_SETTLER] > 0) {
            html += `<button data-on-click="openOverlay" data-url="ajax/send_troops.php?x=${tx}&y=${ty}&cat=3" ${btnDisabled}>Gründen</button>`;
        } else {
            html += `<small class="error">Gründungskarren benötigt!</small>`;
        }

        html += `</td></tr></table>`;
    } else if (kid === -2) {
        // --- RESOURCE TILE
        const arrivalScout = Math.round(baseTravelTime * gameConfig.constants.MONSTER_CAMP_SCOUT_BOOST);
        const lifetime = expiresAt - nowTime;
        const arrivalNormal = Math.round(baseTravelTime);
        const isTooSlow = arrivalNormal > lifetime;

        const timeColorStyle = isTooSlow ? "style='color: #ff4d4d;'" : "";

        html += `<div class="title-border">Verlassenes Vorratslager</div>`;
        html += `<table class="table" style="margin-top: 20px; max-width: 500px; text-align: left;">`;
        html += `${coordsRowHtml}`;
        html += `<tr><td class="td-mapinfo"><b>Ankunftszeit</b></td><td>${formatTimeJS(Math.round(baseTravelTime))}<br><small>(Spionage: ${formatTimeJS(arrivalScout)})</small></td></tr>`;
        html += `<tr><td class="td-mapinfo"><b>Restzeit</b></td><td><span ${timeColorStyle}>${formatTimeJS(lifetime, false)}</span></td></tr>`;
        html += `<tr><td colspan="2" class="td-mapinfo" style="text-align: center;">`;

        const canPlunder = gameConfig.currentKingdom.troops[gameConfig.constants.SOLDIER_RAIDER] > 0;
        const canSpy = gameConfig.currentKingdom.troops[gameConfig.constants.SOLDIER_SCOUT] > 0;

        if (isCommandLimitReached) {
            html += `<small class="error">${cmdLimitMsg}</small>`;
        } else if (canPlunder || canSpy) {
            const mode = canPlunder ? "plunder" : "spy";
            const label = canPlunder ? "Plündern" : "Spionieren";

            html += `<button data-on-click="openOverlay" data-url="ajax/send_troops.php?x=${tx}&y=${ty}&mode=${mode}" ${btnDisabled}>${label}</button>`;
        } else {
            html += `<small class="error">Räuber oder Späher benötigt!</small>`;
        }

        html += `</td></tr></table>`;
    } else if (kid === -3) {
        // --- MONSTER CAMP
        const travelMonster = baseTravelTime * gameConfig.constants.MONSTER_CAMP_TRAVEL_BOOST;
        const arrivalScout = baseTravelTime * gameConfig.constants.MONSTER_CAMP_SCOUT_BOOST;
        const lifetime = expiresAt - nowTime;
        const isTooSlow = travelMonster > lifetime;

        const troops = gameConfig.currentKingdom.troops || {};
        const scoutId = gameConfig.constants.SOLDIER_SCOUT;
        const scoutCount = parseInt(troops[scoutId]) || 0;

        let hasCombatUnits = false;
        for (let sId in troops) {
            if (parseInt(sId) !== scoutId && parseInt(troops[sId]) > 0) {
                hasCombatUnits = true;
                break;
            }
        }

        const timeColorStyle = isTooSlow ? "style='color: #ff4d4d;'" : "";

        html += `<div class="title-border">Monstercamp (Stufe ${m_lvl})</div>`;
        html += `<table class="table" style="margin-top: 20px; max-width: 500px; text-align: left;">`;
        html += `${coordsRowHtml}`;
        html += `<tr><td class="td-mapinfo"><b>Ankunftszeit</b></td><td>${formatTimeJS(Math.round(travelMonster))}<br><small>(Spionage: ${formatTimeJS(Math.round(arrivalScout))})</small></td></tr>`;
        html += `<tr><td class="td-mapinfo"><b>Restzeit</b></td><td><span ${timeColorStyle}>${formatTimeJS(lifetime, false)}</span></td></tr>`;
        html += `<tr><td colspan="2" class="td-mapinfo" style="text-align: center;">`;

        let btnHtml;
        if (!hasOutgoing && isCommandLimitReached) {
            btnHtml = `<small class="error">${cmdLimitMsg}</small>`;
        } else if (!hasCombatUnits && scoutCount === 0) {
            btnHtml = `<small class="error">Keine Truppen verfügbar</small>`;
        } else {
            let actionBtnText = "Camp angreifen";
            let actionUrl = `ajax/send_troops.php?x=${tx}&y=${ty}`;

            if (!hasCombatUnits && scoutCount > 0) {
                actionBtnText = "Camp spionieren";
            }

            btnHtml = `<button data-on-click="openOverlay" data-url="${actionUrl}" ${btnDisabled}>${actionBtnText}</button>`;
        }

        html += `${btnHtml}</td></tr></table>`;
    } else if (kid === -4) {
        // --- ABANDONED KINGDOM ---
        const travelTime = Math.round(baseTravelTime * gameConfig.constants.MONSTER_CAMP_TRAVEL_BOOST);
        const arrivalScout = Math.round(baseTravelTime * gameConfig.constants.MONSTER_CAMP_SCOUT_BOOST);
        const lifetime = expiresAt - nowTime;

        html += `<div class="title-border">Ruinen von ${kname}</div>`;
        html += `<table class="table" style="margin-top: 20px; max-width: 500px; text-align: left;">`;
        html += `${coordsRowHtml}`;
        html += `<tr><td class="td-mapinfo"><b>Ehemalige Stufe</b></td><td>Dorfzentrum Stufe ${level}</td></tr>`;
        html += `<tr><td class="td-mapinfo"><b>Ankunftszeit</b></td><td>${formatTimeJS(travelTime)}<br><small>(Spionage: ${formatTimeJS(arrivalScout)})</small></td></tr>`;
        html += `<tr><td class="td-mapinfo"><b>Verfällt in</b></td><td>${formatTimeJS(lifetime, false)}</td></tr>`;
        html += `<tr><td colspan="2" class="td-mapinfo" style="text-align: center;">`;

        if (isCommandLimitReached) {
            html += `<small class="error">${cmdLimitMsg}</small>`;
        } else {
            html += `<button data-on-click="openOverlay" data-url="ajax/send_troops.php?x=${tx}&y=${ty}" ${btnDisabled}>Ruine stürmen</button>`;
        }

        html += `</td></tr></table>`;
    } else if (kid === -5) {
        // --- MINE ---
        const mineLvl = level;
        const myGid = gameConfig.currentKingdom.guildId;
        const isMyGuild = (myGid > 0 && enemyGuildId === myGid);
        const isMineFree = (ownerId === 0 && enemyGuildId === -1);

        const mInfo = tile[15] || {};
        const wDone = mInfo.w_done || 0;
        const wTotal = mInfo.w_total || 1;
        const curTroops = mInfo.cur_troops || 0;
        const maxTroops = mInfo.max_troops || gameConfig.constants.MINE_CAPACITY || 100;
        const myTroops = mInfo.my_troops || 0;
        const estSeconds = mInfo.est_seconds || 0;

        const isFriendly = (isMineFree || isMyGuild || myTroops > 0);

        const percent = Math.min(100, Math.floor((wDone / wTotal) * 100));
        const arrivalScout = Math.round(baseTravelTime * gameConfig.constants.MONSTER_CAMP_SCOUT_BOOST);
        const travelMine = Math.round(baseTravelTime * (gameConfig.constants.MINE_TRAVEL_BOOST || 0.3));

        const lifetime = expiresAt - nowTime;
        const isTooSlow = travelMine > lifetime;
        const timeColorStyle = isTooSlow ? "style='color: #ff4d4d;'" : "";

        let timerRow = "";
        if (estSeconds > 0) {
            timerRow = `<span class="js-countdown" data-seconds="${estSeconds}">-</span>`;
        }

        html += `<div class="title-border">Erzmine (Stufe ${mineLvl})</div>`;
        html += `<table class="table" style="margin-top: 20px; max-width: 500px; text-align: left;">`;
        html += `${coordsRowHtml}`;

        if (curTroops > 0) {
            if (isMyGuild && myTroops === 0) {
                html += `<tr><td class="td-mapinfo"><b>Status</b></td><td><span style="color: #3498db;">Gilden-Abbau</span> <small>(${owner})</small></td></tr>`;
            }

            if (isFriendly) {
                html += `<tr><td class="td-mapinfo"><b>Belegung</b></td><td>${curTroops} / ${maxTroops} Einheiten</td></tr>`;
            }
        }

        const showProgress = (myTroops > 0 || (isMyGuild && curTroops > 0));
        if (showProgress) {
            html += `<tr><td class="td-mapinfo"><b>Abbau-Fortschritt</b></td><td>
                        <div class="map-mine-progression">
                            <span>${percent}%</span>
                            ${timerRow}
                        </div>
                        <div class="tick-progress-bg">
                            <div class="tick-progress-fill" style="width: ${percent}%;"></div>
                        </div>
                     </td></tr>`;
        }

        html += `<tr><td class="td-mapinfo"><b>Ankunftszeit</b></td><td>${formatTimeJS(travelMine)}<br><small>(Spionage: ${formatTimeJS(arrivalScout)})</small></td></tr>`;
        html += `<tr><td class="td-mapinfo"><b>Restzeit</b></td><td><span ${timeColorStyle}>${formatTimeJS(lifetime, false)}</span></td></tr>`;

        const troops = gameConfig.currentKingdom.troops || {};
        const scoutId = gameConfig.constants.SOLDIER_SCOUT;
        const scoutCount = parseInt(troops[scoutId]) || 0;
        let otherTroopsCount = 0;

        for (let sId in troops) {
            const idNum = parseInt(sId);
            if (idNum >= 0 && idNum <= 8) {
                otherTroopsCount += (parseInt(troops[sId]) || 0);
            }
        }

        let buttons = [];

        if (!hasOutgoing && isCommandLimitReached) {
            buttons.push(`<small class="error">${cmdLimitMsg}</small>`);
        } else if (scoutCount === 0 && otherTroopsCount === 0) {
            buttons.push(`<small class="error">Truppen zum Abbauen benötigt</small>`);
        } else {
            const isFull = (curTroops >= maxTroops && isFriendly);

            let actionBtnText;
            let actionUrl = `ajax/send_troops.php?x=${tx}&y=${ty}`;

            if (scoutCount > 0 && otherTroopsCount === 0) {
                actionBtnText = "Spionieren";
                actionUrl += `&mode=spy`;
            } else if (myTroops > 0 || isMyGuild) {
                actionBtnText = "Helfen";
            } else {
                actionBtnText = "Abbauen";
            }

            let mineBtnDisabled = btnDisabled;
            let mineBtnTitle = "";

            if (isFull) {
                mineBtnDisabled = "disabled";
                mineBtnTitle = "title='Die Mine ist vollständig besetzt'";
            }

            buttons.push(`<button type="button" data-on-click="openOverlay" data-url="${actionUrl}" ${mineBtnDisabled} ${mineBtnTitle}>${isFull ? "Mine ist voll" : actionBtnText}</button>`);
        }

        const isGuildOrOwnMine = (isMyGuild || myTroops > 0);
        if (isGuildOrOwnMine && curTroops > 0) {
            buttons.push(`<button type="button" data-on-click="openOverlay" data-url="ajax/mine_details.php?x=${tx}&y=${ty}" data-title="Minen-Besatzung">Minen-Besatzung</button>`);
        }

        const btnContainer = `<div style="display: flex; gap: 8px; justify-content: center; align-items: center; flex-wrap: wrap;">${buttons.join("")}</div>`;
        html += `<tr><td colspan="2" class="td-mapinfo" style="text-align: center;">${btnContainer}</td></tr></table>`;
    } else if (kid === -7) {
        // --- GUILD FORTRESS ---
        const f = getFortressAt(tx, ty);
        if (!f) return;

        const myGid = gameConfig.currentKingdom.guildId;
        const isMyGuild = (myGid > 0 && f.guild_id === myGid);
        const endX = f.mapx + 1;
        const endY = f.mapy + 1;
        const percent = f.work_total > 0 ? Math.min(100, Math.floor((f.work_done / f.work_total) * 100)) : 0;
        const fPath = calculatePathLocal(gameConfig.currentKingdom.x, gameConfig.currentKingdom.y, f.mapx, f.mapy);
        currentPath = fPath.path;
        const travelFortress = Math.round(fPath.totalTime * gameConfig.currentKingdom.marchMultiplier * (gameConfig.constants.FORTRESS_TRAVEL_BOOST || 0.25));

        const anchorTile = getTileAt(f.mapx, f.mapy);
        const hasOutgoingToFortress = Boolean(anchorTile && anchorTile[14]);
        let fortBtnDisabled = "";
        if (hasOutgoingToFortress) {
            fortBtnDisabled = "disabled title='Truppen bereits unterwegs'";
        } else if (isCommandLimitReached) {
            fortBtnDisabled = `disabled title='${cmdLimitMsg}'`;
        }

        const titleText = f.is_built
            ? escapeMapHtml(f.name)
            : `Festungs-Baustelle`;
        const guildLink = `<span style="cursor: pointer;" data-on-click="openGuildInfo" data-id="${f.guild_id}"><b style="color: var(--link-color);">[${escapeMapHtml(f.guild_tag)}]</b> ${escapeMapHtml(f.guild_name)}</span>`;

        html += `<div class="title-border">${titleText}</div>`;
        html += `<table class="table" style="margin-top: 20px; max-width: 500px; text-align: left;">`;
        html += `
        <tr>
            <td class="td-mapinfo"><b>Gebiet</b></td>
            <td>
                <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                    <span>${f.mapx}:${f.mapy} – ${endX}:${endY}</span>
                    <img src="images/icons/icon_share.png" data-on-click="openShareCoordsModal" data-x="${f.mapx}" data-y="${f.mapy}" alt="Teilen" style="cursor: pointer;" class="ressource-icons">
                </div>
            </td>
        </tr>`;
        html += `<tr><td class="td-mapinfo"><b>Gilde</b></td><td>${guildLink}</td></tr>`;

        if (!f.is_built) {
            let timerRow = "";
            if (isMyGuild) {
                timerRow = f.est_seconds > 0
                    ? `<span class="js-countdown" data-seconds="${f.est_seconds}" data-no-reload="true">-</span>`
                    : `<small style="opacity: 0.7;">Keine Bauarbeiter</small>`;
            }
            html += `
            <tr>
                <td class="td-mapinfo"><b>Baufortschritt</b></td>
                <td>
                    <div class="map-mine-progression">
                        <span>${percent}%</span>
                        ${timerRow}
                    </div>
                    <div class="tick-progress-bg">
                        <div class="tick-progress-fill" style="width: ${percent}%;"></div>
                    </div>
                </td>
            </tr>`;
        }

        if (isMyGuild) {
            html += `<tr><td class="td-mapinfo"><b>Garnison</b></td><td>${f.cur_troops.toLocaleString("de-DE")} / ${f.max_troops.toLocaleString("de-DE")} Einheiten</td></tr>`;
            html += `<tr><td class="td-mapinfo"><b>Ankunftszeit</b></td><td>${formatTimeJS(travelFortress)}</td></tr>`;

            const troops = gameConfig.currentKingdom.troops || {};
            let normalTroopsCount = 0;
            for (let sId in troops) {
                const idNum = parseInt(sId, 10);
                if (idNum >= 0 && idNum <= 8) {
                    normalTroopsCount += (parseInt(troops[sId], 10) || 0);
                }
            }

            const buttons = [];
            if (!hasOutgoingToFortress && isCommandLimitReached) {
                buttons.push(`<small class="error">${cmdLimitMsg}</small>`);
            } else if (normalTroopsCount <= 0) {
                buttons.push(`<small class="error">Normale Truppen benötigt</small>`);
            } else {
                const isFull = (f.cur_troops >= f.max_troops);
                const btnLabel = isFull
                    ? "Festung ist voll"
                    : (f.is_built ? "Truppen stationieren" : "Zum Bau entsenden");
                const dis = isFull ? "disabled" : fortBtnDisabled;
                buttons.push(`<button type="button" data-on-click="openOverlay" data-url="ajax/send_troops.php?x=${f.mapx}&y=${f.mapy}" ${dis}>${btnLabel}</button>`);
            }
            buttons.push(`<button type="button" data-on-click="navigate" data-url="guild.php?tab=fortress">Zur Festung</button>`);

            html += `<tr><td colspan="2" class="td-mapinfo" style="text-align: center;"><div style="display: flex; gap: 8px; justify-content: center; align-items: center; flex-wrap: wrap;">${buttons.join("")}</div></td></tr>`;
        } else if (gameConfig.myFortress && gameConfig.myFortress.canManage) {
            const mf = gameConfig.myFortress;
            const f2fPath = calculatePathLocal(mf.x, mf.y, f.mapx, f.mapy);
            currentPath = f2fPath.path;
            const baseF2f = f2fPath.totalTime * mf.marchMultiplier;
            const atkTime = Math.round(baseF2f * (mf.attackBoost || 1.0));
            const spyTime = Math.round(baseF2f * (mf.scoutBoost || 0.5));
            const alreadyMarching = Array.isArray(mf.activeTargetIds) && mf.activeTargetIds.includes(f.id);

            html += `<tr><td class="td-mapinfo"><b>Ab Festung</b></td><td>${formatTimeJS(atkTime)}<br><small>(Spionage: ${formatTimeJS(spyTime)})</small></td></tr>`;
            html += `<tr><td colspan="2" class="td-mapinfo" style="text-align: center;">`;
            if (alreadyMarching) {
                html += `<button type="button" disabled title="Marsch läuft bereits">Truppen unterwegs</button>`;
            } else if (mf.commandsFull) {
                html += `<small class="error">Festungs-Befehlslimit erreicht (${mf.occupiedCommands}/${mf.maxCommands})</small>`;
            } else if (!mf.hasTroops) {
                html += `<small class="error">Keine Truppen in eurer Gildenfestung</small>`;
            } else {
                html += `<button type="button" data-on-click="openOverlay" data-url="ajax/fortress_send_troops.php?target_id=${f.id}">Aus Festung angreifen / spionieren</button>`;
            }
            html += `</td></tr>`;
        }

        html += `</table>`;
    } else if (kid === -999) {
        // --- EVENT CENTER
        const isEventActive = window.activeEventInfo && window.activeEventInfo.is_active;

        if (isEventActive) {
            const eventData = window.activeEventInfo;
            const typeLabel = (window.activeEventInfo.type === "BOSS_HP") ? "Weltenboss" : "Großer Angriff";
            const timeLeft = eventData.end_time - Math.floor(Date.now() / 1000);
            const disabled = eventData.current_hp <= 0 && (window.activeEventInfo.type === "BOSS_HP") ? "disabled" : "";

            html += `<div class="title-border">${typeLabel}</div>`;
            html += `<table class="table" style="margin-top: 20px; max-width: 500px; text-align: left;">`;
            html += `${coordsRowHtml}`;
            html += `<tr><td class="td-mapinfo"><b>Endet in</b></td><td><span class="js-countdown" data-seconds="${timeLeft}">-</span></td></tr>`;

            if (eventData.type === "BOSS_HP") {
                let hpRawPercent = eventData.total_hp > 0 ? (eventData.current_hp / eventData.total_hp) * 100 : 0;
                let hpDisplayText, barWidth;

                if (eventData.current_hp > 0 && hpRawPercent < 0.1) {
                    hpDisplayText = "< 0.1";
                    barWidth = 0.5;
                } else {
                    hpDisplayText = Math.round(hpRawPercent * 10) / 10;
                    barWidth = hpDisplayText;
                }

                const formattedHp = typeof formatNumJS === "function" ? formatNumJS(eventData.current_hp) : eventData.current_hp;

                html += `<tr><td class="td-mapinfo"><b>Status</b></td><td>`;

                if (eventData.current_hp > 0) {
                    html += `<div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 5px;">
                                <span style="display: inline-flex; align-items: center; gap: 5px;">
                                    <img src="images/icons/icon_health.png" class="ressource-icons" alt="HP" style="margin: 0; width: 16px; height: 16px;"> 
                                    <span>${formattedHp} / ${formatNumJS(eventData.total_hp)}</span>
                                </span>
                                <span>${hpDisplayText}%</span>
                            </div>
                            <div style="width: 100%; height: 12px; background: #333; border: 1px solid var(--border-gold); border-radius: 3px; overflow: hidden;">
                                <div style="width: ${barWidth}%; height: 100%; background: linear-gradient(90deg, #a62121, #ff4d4d);"></div>
                            </div>`;
                } else {
                    html += `<span class="passed">BESIEGT</span>`;
                }

                html += `</td></tr>`;
            }

            html += `<tr><td class="td-mapinfo"><b>Ankunftszeit</b></td><td>${formatTimeJS(eventData.attack_duration)}</td></tr>`;
            html += `<tr><td colspan="2" class="td-mapinfo" style="text-align: center;">`;

            if (isCommandLimitReached) {
                html += `<small class="error">${cmdLimitMsg}</small>`;
            } else {
                html += `<a href="events.php"><button ${disabled}>In die Schlacht!</button></a>`;
            }

            html += `<p style='font-size: 13px; margin-top: 10px;'><i>Hinweis: Truppen kehren von Welt-Events immer ohne Verluste heim.</i></p></td></tr></table>`;
        } else {
            html += `<div class="title-border">Das Auge des Sturms</div>`;
            html += `<table class="table" style="margin-top: 20px; max-width: 500px;">`;
            html += `<tr><td class="td-mapinfo"><b>Status</b></td><td>Versiegelt</td></tr>`;
            html += `<tr><td colspan="2" style="text-align: center; padding: 15px;">`;
            html += `<i>Truppen können diesen Bereich aktuell nicht betreten.</i>`;
            html += `</td></tr></table>`;
        }
    } else {
        // --- PLAYER KINGDOM
        const scoreIcon = `<img src="images/icons/icon_score.png" class="ressource-icons" alt="">`;
        const ownerDisplay = `<a href="#" data-on-click="openOverlay" data-url="ajax/userinfo.php?userid=${ownerId}" data-title="Spieler-Info">${owner}</a>`;

        html += `<div class="title-border">Königreich-Info (${fieldName})</div>`;
        html += `<table class="table" style="margin-top: 20px; max-width: 500px; text-align: left;">`;
        html += `${coordsRowHtml}`;
        html += `<tr><td class="td-mapinfo"><b>Königreich</b></td><td>${kname}</td></tr>`;

        if (ownerId !== gameConfig.currentKingdom.ownerId) {
            html += `<tr><td class="td-mapinfo"><b>Besitzer</b></td><td>${ownerDisplay} ${scoreIcon} ${score.toLocaleString()}</td></tr>`;
        }

        if (kid !== gameConfig.currentKingdom.id) {
            const arrivalNormal = Math.round(baseTravelTime);
            const arrivalScout = Math.round(baseTravelTime * gameConfig.constants.PLAYER_KINGDOM_SCOUT_BOOST);
            const gSupLvl = gameConfig.currentKingdom.guildSupportSpeedLvl || 0;
            const gSupFactor = Math.max(0.1, 1.0 - (gSupLvl * gameConfig.constants.GUILD_BONUS_SUPPORT_SPEED_PER_LVL));
            const arrivalSupport = Math.round(baseTravelTime * gameConfig.constants.GUILD_SUPPORT_TRAVEL_BOOST * gSupFactor);
            let timeDisplay;

            const targetGuildId = enemyGuildId;
            const myGuildId = gameConfig.currentKingdom.guildId;
            const isAlly = (myGuildId > 0 && myGuildId === targetGuildId && ownerId !== gameConfig.currentKingdom.ownerId);

            if (isAlly) {
                timeDisplay = `${formatTimeJS(arrivalSupport)}<br><small style="color: #3498db;">(Gilden-Bonus)</small>`;
            } else {
                timeDisplay = formatTimeJS(arrivalNormal);

                if (ownerId !== gameConfig.currentKingdom.ownerId) {
                    timeDisplay += `<br><small>(Spionage: ${formatTimeJS(arrivalScout)})</small>`;
                }
            }

            html += `<tr><td class="td-mapinfo"><b>Ankunftszeit</b></td><td>${timeDisplay}</td></tr>`;

            let btnText = "Angreifen";
            if (ownerId === gameConfig.currentKingdom.ownerId) {
                btnText = "Stationieren";
            } else if (isAlly) {
                btnText = "Unterstützen";
            }

            html += `<tr><td colspan="2" class="td-mapinfo" style="text-align: center;">`;

            if (isCommandLimitReached) {
                html += `<small class="error">${cmdLimitMsg}</small>`;
            } else {
                html += `<button data-on-click="openOverlay" data-url="ajax/send_troops.php?x=${tx}&y=${ty}" ${btnDisabled}>${btnText}</button>`;

            }
            html += `</td></tr>`;
        }

        html += `</table>`;
    }

    const selectedF = (kid === -7) ? getFortressAt(tx, ty) : null;
    renderMapFieldPanel(
        html,
        selectedF ? selectedF.mapx : tx,
        selectedF ? selectedF.mapy : ty,
        selectedF ? (gameConfig.constants?.FORTRESS_GRID_SIZE || 2) : 1
    );
}

function drawPath(scaledTile) {
    ctx.strokeStyle = "rgba(246, 34, 34, 0.7)";
    ctx.setLineDash([5, 5]);
    ctx.lineWidth = Math.max(2, 4 * zoom);
    ctx.beginPath();

    currentPath.forEach((p, index) => {
        const px = (p.x - 0.5) * scaledTile + currentTranslateX;
        const py = (p.y - 0.5) * scaledTile + currentTranslateY;
        if (index === 0) ctx.moveTo(px, py);
        else ctx.lineTo(px, py);
    });

    ctx.stroke();
    ctx.setLineDash([]);
}

function centerMapOn(x, y, immediate = false, onComplete = null) {
    const scaledTile = BASE_TILE_SIZE * zoom;
    const scaledSize = scaledTile * MAP_DIMENSION;

    let targetTX = (viewport.offsetWidth / 2) - (x - 0.5) * scaledTile;
    let targetTY = (viewport.offsetHeight / 2) - (y - 0.5) * scaledTile;

    const minX = viewport.offsetWidth - scaledSize;
    const minY = viewport.offsetHeight - scaledSize;

    if (scaledSize < viewport.offsetWidth) {
        targetTX = (viewport.offsetWidth - scaledSize) / 2;
    } else {
        targetTX = Math.min(0, Math.max(targetTX, minX));
    }

    if (scaledSize < viewport.offsetHeight) {
        targetTY = (viewport.offsetHeight - scaledSize) / 2;
    } else {
        targetTY = Math.min(0, Math.max(targetTY, minY));
    }

    if (immediate) {
        cancelAnimationFrame(panAnimationID);

        currentTranslateX = targetTX;
        currentTranslateY = targetTY;

        clampMapPosition();
        draw();

        isAutoPanning = false;

        if (onComplete) onComplete();
        return;
    }

    isAutoPanning = true;

    const animate = () => {
        const dx = targetTX - currentTranslateX;
        const dy = targetTY - currentTranslateY;

        if (Math.abs(dx) < 0.6 && Math.abs(dy) < 0.6) {
            currentTranslateX = targetTX;
            currentTranslateY = targetTY;

            clampMapPosition();
            draw();

            isAutoPanning = false;

            if (onComplete) onComplete();
            return;
        }

        currentTranslateX += dx * 0.22;
        currentTranslateY += dy * 0.22;

        clampMapPosition();
        draw();

        panAnimationID = requestAnimationFrame(animate);
    };

    cancelAnimationFrame(panAnimationID);

    panAnimationID = requestAnimationFrame(animate);
}

function updateCenterCoords() {
    const coordXEl = document.getElementById("coord-x");
    const coordYEl = document.getElementById("coord-y");
    if (!coordXEl || !coordYEl || !mapData.length) return;

    const scaledTile = BASE_TILE_SIZE * zoom;
    const centerX = viewport.offsetWidth / 2;
    const centerY = viewport.offsetHeight / 2;
    const tx = Math.floor((centerX - currentTranslateX) / scaledTile) + 1;
    const ty = Math.floor((centerY - currentTranslateY) / scaledTile) + 1;

    if (tx >= 1 && tx <= MAX_X && ty >= 1 && ty <= MAX_Y) {
        coordXEl.textContent = tx;
        coordYEl.textContent = ty;
    }
}

function updateMapCommandDisplay() {
    if (!gameConfig || !gameConfig.currentKingdom) return;

    const countEl = document.getElementById("map-commands-count");
    const wrapEl = document.getElementById("map-commands-display");
    const occ = gameConfig.currentKingdom.occupiedCommands || 0;
    const max = gameConfig.currentKingdom.maxCommands || 0;

    if (countEl) countEl.textContent = `${occ}/${max}`;
    if (wrapEl) {
        wrapEl.style.color = (occ >= max) ? "#ff4d4d" : "";
    }
}

function calculatePathLocal(sx, sy, ex, ey) {
    if (sx === ex && sy === ey) {
        return {path: [{x: sx, y: sy}], totalTime: 0};
    }

    if (minTraversalCost === null) {
        const metaVals = Object.values(gameConfig.fieldMeta || {}).map(Number).filter(v => v > 0);
        minTraversalCost = metaVals.length > 0 ? Math.min(...metaVals) : 40;
    }

    const getCost = (x, y) => {
        const tile = getTileAt(x, y);
        const type = tile ? tile[2] : 5;
        return gameConfig.fieldMeta[type] || 100;
    };

    const heap = [];
    const heapPush = (node) => {
        heap.push(node);

        let i = heap.length - 1;

        while (i > 0) {
            const parent = (i - 1) >> 1;

            if (heap[parent].f <= heap[i].f) break;

            const tmp = heap[parent];
            heap[parent] = heap[i];
            heap[i] = tmp;
            i = parent;
        }
    };
    const heapPop = () => {
        const top = heap[0];
        const last = heap.pop();

        if (heap.length > 0) {
            heap[0] = last;
            let i = 0;
            const len = heap.length;

            while (true) {
                const l = (i << 1) + 1;
                const r = l + 1;
                let smallest = i;
                if (l < len && heap[l].f < heap[smallest].f) smallest = l;
                if (r < len && heap[r].f < heap[smallest].f) smallest = r;
                if (smallest === i) break;
                const tmp = heap[i];
                heap[i] = heap[smallest];
                heap[smallest] = tmp;
                i = smallest;
            }
        }
        return top;
    };

    const startKey = sx * 1000 + sy;
    const endKey = ex * 1000 + ey;
    const gScores = new Map([[startKey, 0]]);
    const parents = new Map();
    const closed = new Set();

    heapPush({
        key: startKey,
        x: sx,
        y: sy,
        f: (Math.abs(sx - ex) + Math.abs(sy - ey)) * minTraversalCost
    });

    while (heap.length > 0) {
        const current = heapPop();

        if (current.key === endKey) {
            const path = [];
            let k = endKey;

            while (k !== undefined) {
                path.push({x: Math.floor(k / 1000), y: k % 1000});
                k = parents.get(k);
            }

            return {path: path.reverse(), totalTime: gScores.get(endKey)};
        }

        if (closed.has(current.key)) continue;
        closed.add(current.key);

        const currentG = gScores.get(current.key);
        const cx = current.x;
        const cy = current.y;

        const neighbors = [];
        if (cy < MAX_Y) neighbors.push([cx, cy + 1, current.key + 1]);
        if (cy > 1) neighbors.push([cx, cy - 1, current.key - 1]);
        if (cx < MAX_X) neighbors.push([cx + 1, cy, current.key + 1000]);
        if (cx > 1) neighbors.push([cx - 1, cy, current.key - 1000]);

        for (let i = 0; i < neighbors.length; i++) {
            const [nx, ny, nKey] = neighbors[i];
            if (closed.has(nKey)) continue;

            const gScore = currentG + getCost(nx, ny);
            const prevG = gScores.get(nKey);

            if (prevG === undefined || gScore < prevG) {
                gScores.set(nKey, gScore);
                parents.set(nKey, current.key);
                const h = (Math.abs(nx - ex) + Math.abs(ny - ey)) * minTraversalCost;
                heapPush({key: nKey, x: nx, y: ny, f: gScore + h});
            }
        }
    }

    return {path: [], totalTime: 0};
}

function jumpTo(x, y, immediate = false) {
    x = parseInt(x);
    y = parseInt(y);

    if (x >= 1 && x <= MAX_X && y >= 1 && y <= MAX_Y) {
        document.getElementById("startx").value = x;
        document.getElementById("starty").value = y;

        cancelAnimationFrame(momentumID);
        cancelAnimationFrame(panAnimationID);
        velocityX = 0;
        velocityY = 0;

        if (mapData.length === 0) {
            setTimeout(() => jumpTo(x, y, immediate), 100);
            return;
        }

        centerMapOn(x, y, immediate, () => {
            selectField(x, y, false);
        });
    }
}

function refreshMapDataSilently(closePopup = false, callback = null) {
    lastMapSync = Date.now();
    showMapSyncSpinner(true);

    fetch("ajax/map_full_load.php", {
        headers: {"X-Requested-With": "XMLHttpRequest"}
    })
        .then(r => r.json())
        .then(data => {
            mapData = data.map_data;
            window.activeEventInfo = data.event_info;
            window.fortressesList = data.fortresses || [];
            rebuildMapIndices();
            draw();

            if (selectedX && selectedY) {
                const popupBox = document.getElementById("field-popup-box");
                const wasPopupOpen = !closePopup && popupBox && (popupBox.style.display === "block");
                const x = selectedX, y = selectedY;

                selectedX = null;
                selectedY = null;

                selectField(x, y, false);

                if (!wasPopupOpen && popupBox) {
                    popupBox.style.display = "none";
                }
            }
        })
        .catch(err => showGameError("Stiller Map-Sync fehlgeschlagen:" + err))
        .finally(() => {
            showMapSyncSpinner(false);

            if (callback) callback();
        });
}

(function initMapKeyboardControls() {
    const activeKeys = new Set();
    let wasdAnimationId = null;

    // Normal speed and sprint speed
    const BASE_PAN_SPEED = 10;
    const SHIFT_PAN_SPEED = 28;

    function isInputActive() {
        const active = document.activeElement;
        if (!active) return false;

        const isInputField = active.tagName === "INPUT" ||
            active.tagName === "TEXTAREA" ||
            active.tagName === "SELECT" ||
            active.isContentEditable;
        const isModalOpen = document.body.classList.contains("modal-open") ||
            document.getElementById("info-box-overlay") !== null;

        return isInputField || isModalOpen;
    }

    function wasdLoop() {
        if (activeKeys.size === 0) {
            wasdAnimationId = null;
            return;
        }

        const isShift = activeKeys.has("ShiftLeft") ||
            activeKeys.has("ShiftRight") ||
            activeKeys.has("Shift");
        const speed = isShift ? SHIFT_PAN_SPEED : BASE_PAN_SPEED;

        let dx = 0;
        let dy = 0;

        if (activeKeys.has("KeyW") || activeKeys.has("ArrowUp")) dy += speed;
        if (activeKeys.has("KeyS") || activeKeys.has("ArrowDown")) dy -= speed;
        if (activeKeys.has("KeyA") || activeKeys.has("ArrowLeft")) dx += speed;
        if (activeKeys.has("KeyD") || activeKeys.has("ArrowRight")) dx -= speed;

        if (dx !== 0 || dy !== 0) {
            cancelAnimationFrame(momentumID);
            cancelAnimationFrame(panAnimationID);
            isAutoPanning = false;

            const popupBox = document.getElementById("field-popup-box");
            if (popupBox && popupBox.style.display !== "none") {
                popupBox.style.display = "none";
                selectedX = null;
                selectedY = null;
            }

            currentTranslateX += dx;
            currentTranslateY += dy;
            clampMapPosition();
            draw();
        }

        wasdAnimationId = requestAnimationFrame(wasdLoop);
    }

    window.addEventListener("keydown", (e) => {
        if (isInputActive()) return;

        if (e.code === "Space") {
            e.preventDefault();

            if (!e.repeat && gameConfig && gameConfig.currentKingdom) {
                selectedX = null;
                selectedY = null;

                jumpTo(gameConfig.currentKingdom.x, gameConfig.currentKingdom.y);
            }
            return;
        }

        const monitoredKeys = [
            "KeyW", "KeyA", "KeyS", "KeyD",
            "ArrowUp", "ArrowDown", "ArrowLeft", "ArrowRight",
            "ShiftLeft", "ShiftRight"
        ];

        if (monitoredKeys.includes(e.code) || e.key === "Shift") {
            if (e.code.startsWith("Arrow")) {
                e.preventDefault();
            }

            activeKeys.add(e.code);
            if (e.shiftKey) activeKeys.add("Shift");

            if (!wasdAnimationId) {
                wasdAnimationId = requestAnimationFrame(wasdLoop);
            }
        }
    });

    window.addEventListener("keyup", (e) => {
        activeKeys.delete(e.code);

        if (!e.shiftKey) {
            activeKeys.delete("Shift");
            activeKeys.delete("ShiftLeft");
            activeKeys.delete("ShiftRight");
        }
    });

    window.addEventListener("blur", () => {
        activeKeys.clear();

        if (wasdAnimationId) {
            cancelAnimationFrame(wasdAnimationId);
            wasdAnimationId = null;
        }
    });
})();

window.handleMapKingdomSwitch = function (dataObj) {
    if (!dataObj || !dataObj.kingdom) return;

    const newKingdom = dataObj.kingdom;

    if (gameConfig && gameConfig.currentKingdom) {
        Object.assign(gameConfig.currentKingdom, newKingdom);
        updateMapCommandDisplay();
    }

    if (typeof updateSidebarAndHeaderDOM === "function") {
        updateSidebarAndHeaderDOM(dataObj);
    }

    const overlay = document.getElementById("onpage-overlay");
    const isOverlayOpen = overlay && overlay.style.display !== "none";
    const popupBox = document.getElementById("field-popup-box");
    let keepTarget = false;
    const prevTargetX = selectedX;
    const prevTargetY = selectedY;

    if (prevTargetX !== null && prevTargetY !== null && mapData.length > 0) {
        const currentSelectedTile = getTileAt(prevTargetX, prevTargetY);

        if (currentSelectedTile) {
            keepTarget = true;
        }
    }

    if (keepTarget) {
        const newUrl = new URL(window.location.href);
        newUrl.searchParams.set("startx", prevTargetX);
        newUrl.searchParams.set("starty", prevTargetY);
        window.history.replaceState({}, '', newUrl);

        selectedX = null;
        selectedY = null;

        selectField(prevTargetX, prevTargetY, false);
        draw();
        refreshMapDataSilently(false);
    } else {
        const newUrl = new URL(window.location.href);
        newUrl.searchParams.set("startx", newKingdom.x);
        newUrl.searchParams.set("starty", newKingdom.y);
        window.history.replaceState({}, '', newUrl);

        currentPath = [];
        selectedX = null;
        selectedY = null;

        if (popupBox) popupBox.style.display = "none";

        jumpTo(newKingdom.x, newKingdom.y, true);
        refreshMapDataSilently(false);
    }

    if (isOverlayOpen && typeof window.reloadOverlay === "function") {
        window.reloadOverlay();
    }
};

window.jumpToCoordinates = jumpTo;
window.updateMapCommandDisplay = updateMapCommandDisplay;