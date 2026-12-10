const savedOverlayPositions = new Map();

registerAction("openOverlay", (el, e) => {
    if (e) e.stopPropagation();

    const url = el.dataset.url;
    const title = el.dataset.title || "";
    const width = el.dataset.width || null;

    openOverlay(url, title, width, false, el);
});
registerAction("closeOverlay", (el) => {
    closeOverlay(el);
});
registerAction("mapJump", (el, e) => {
    if (e) e.stopPropagation();

    const x = el.dataset.x;
    const y = el.dataset.y;

    if (typeof redirectToMap === "function") {
        redirectToMap(x, y);
    }
});

function clearOverlayLoader(modal) {
    if (!modal) return;

    if (modal._loaderTimer) {
        clearTimeout(modal._loaderTimer);
        modal._loaderTimer = null;
    }

    modal.querySelector(".overlay-loader")?.remove();

    const body = modal.querySelector(".overlay-body, #overlay-content-body");
    if (body) {
        body.style.pointerEvents = "";
    }
}

function getModalFocusableElements(modal) {
    if (!modal) return [];

    const selector = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), ' +
        'select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

    return Array.from(modal.querySelectorAll(selector)).filter(el => {
        if (el.disabled) return false;
        if (el.getAttribute("tabindex") === "-1" || el.classList.contains("overlay-close-btn")) return false;

        const rect = el.getBoundingClientRect();

        if (rect.width === 0 && rect.height === 0) return false;
        const style = window.getComputedStyle(el);

        return style.display !== "none" && style.visibility !== "hidden" && style.opacity !== '0';
    });
}

function getTopmostOpenModal() {
    const modals = Array.from(document.querySelectorAll('.overlay-modal'));
    const openModals = modals.filter(m => {
        const style = window.getComputedStyle(m);
        return style.display !== "none" && style.visibility !== "hidden";
    });

    return openModals.length > 0 ? openModals[openModals.length - 1] : null;
}

function setModalInitialFocus(modal) {
    if (!modal) return;

    modal.setAttribute("tabindex", "-1");
    modal.style.outline = "none";

    const isTouch = window.innerWidth <= 600 || ('ontouchstart' in window || navigator.maxTouchPoints > 0);
    const currentUrl = modal.dataset.currentUrl || "";
    const isSendTroopsModal = currentUrl.includes("send_troops.php") || modal.querySelector("#send-troops-form") !== null;
    const isAutoFocusEnabled = document.cookie.includes("me_autofocus_troops=1");

    if (!isTouch && isSendTroopsModal && isAutoFocusEnabled) {
        const firstTroopInput = modal.querySelector(".js-unit-input:not([disabled])");

        if (firstTroopInput && firstTroopInput.offsetParent !== null) {
            firstTroopInput.focus();
            firstTroopInput.select();
            return;
        }
    }

    modal.focus();
}

function getScriptPath(urlStr) {
    if (!urlStr) return "";

    try {
        const u = new URL(urlStr, window.location.origin);

        return u.pathname;
    } catch (e) {
        return urlStr.split("?")[0];
    }
}

function normalizeUrl(urlStr) {
    if (!urlStr) return "";

    try {
        const u = new URL(urlStr, window.location.href);

        return u.pathname + u.search;
    } catch (e) {
        return urlStr;
    }
}

function applyOverlayStyles(modal = null) {
    const modals = modal ? [modal] : Array.from(document.querySelectorAll('.overlay-modal'));

    modals.forEach(m => {
        if (!m || m.style.display === "none") return;

        m.style.top = "50px";
    });
}

function initOverlayDrag(modal) {
    const dragItem = modal.querySelector(".overlay-header");
    if (!dragItem || dragItem.dataset.dragInit === "true") return;
    dragItem.dataset.dragInit = "true";

    let xOffset = 0;
    let yOffset = 0;
    let initialX, initialY;
    let isDragging = false;

    function setTranslate(x, y) {
        modal.style.transform = `translate(${x}px, ${y}px) translateX(-50%)`;
    }

    function clampOffsets(x, y) {
        const rect = modal.getBoundingClientRect();
        const winW = window.innerWidth;
        const winH = window.innerHeight;
        const halfWidth = rect.width / 2;
        const maxX = Math.max(0, (winW / 2) - halfWidth);
        const minX = -maxX;
        const minY = -parseInt(window.getComputedStyle(modal).top || "50", 10);
        const maxY = Math.max(minY, winH - rect.height - 20);

        return {
            x: Math.min(Math.max(x, minX), maxX),
            y: Math.min(Math.max(y, minY), maxY)
        };
    }

    function applyPosition(x, y) {
        const clamped = clampOffsets(x, y);
        xOffset = clamped.x;
        yOffset = clamped.y;
        setTranslate(xOffset, yOffset);
    }

    function drag(e) {
        if (!isDragging) return;
        if (e.cancelable) e.preventDefault();

        const clientX = e.type === "touchmove" ? e.touches[0].clientX : e.clientX;
        const clientY = e.type === "touchmove" ? e.touches[0].clientY : e.clientY;
        const x = clientX - initialX;
        const y = clientY - initialY;

        applyPosition(x, y);
    }

    function detachListeners() {
        document.removeEventListener("mousemove", drag);
        document.removeEventListener("mouseup", dragEnd);
        document.removeEventListener("touchmove", drag);
        document.removeEventListener("touchend", dragEnd);
        document.removeEventListener("touchcancel", dragEnd);
    }

    function dragEnd() {
        if (isDragging && modal.id) {
            savedOverlayPositions.set(modal.id, {x: xOffset, y: yOffset});
        }
        isDragging = false;
        detachListeners();
    }

    function dragStart(e) {
        if (e.target.closest(".overlay-close-btn")) return;
        if (e.target !== dragItem && !dragItem.contains(e.target)) return;
        if (window.getSelection) window.getSelection().removeAllRanges();
        if (e.cancelable) e.preventDefault();

        isDragging = true;
        const isTouch = e.type === "touchstart";
        const clientX = isTouch ? e.touches[0].clientX : e.clientX;
        const clientY = isTouch ? e.touches[0].clientY : e.clientY;
        initialX = clientX - xOffset;
        initialY = clientY - yOffset;

        if (isTouch) {
            document.addEventListener("touchmove", drag, {passive: false});
            document.addEventListener("touchend", dragEnd);
            document.addEventListener("touchcancel", dragEnd);
        } else {
            document.addEventListener("mousemove", drag);
            document.addEventListener("mouseup", dragEnd);
        }
    }

    dragItem.addEventListener("mousedown", dragStart);
    dragItem.addEventListener("touchstart", dragStart, {passive: false});
    modal._cleanupDrag = dragEnd;
    modal._restoreSavedPosition = () => {
        const saved = modal.id ? savedOverlayPositions.get(modal.id) : null;
        if (saved) {
            applyPosition(saved.x, saved.y);
        } else {
            applyPosition(0, 0);
        }
    };
    modal._clampPosition = () => applyPosition(xOffset, yOffset);
}

function openOverlay(url, title = "", width = null, forceNew = false, sourceElement = null, isReload = false) {
    if (typeof window.closeMobileMenus === "function") {
        window.closeMobileMenus();
    } else {
        document.querySelectorAll('.mobile-side-nav').forEach(m => m.classList.remove('open'));
        document.querySelectorAll('.mobile-trigger').forEach(t => t.classList.remove('open'));
        if (typeof toggleMobileElements === "function") toggleMobileElements(false);
    }

    const openModals = Array.from(document.querySelectorAll('.overlay-modal')).filter(m => m.style.display !== "none");
    const targetUrlNorm = normalizeUrl(url);
    const isAlreadyOpenAnywhere = openModals.some(m => normalizeUrl(m.dataset.currentUrl) === targetUrlNorm);
    if (isAlreadyOpenAnywhere && !forceNew && !isReload) {
        return;
    }

    const sourceModal = sourceElement ? sourceElement.closest('.overlay-modal') : null;
    let targetModal = null;
    let isAlreadyOpen = false;

    if (openModals.length === 0 || !sourceModal) {
        document.querySelectorAll('.stacked-overlay').forEach(m => destroySingleOverlay(m));
        targetModal = document.getElementById("onpage-overlay");
        isAlreadyOpen = (targetModal && targetModal.style.display === "grid");
    } else {
        const currentUrl = sourceModal.dataset.currentUrl || "";
        const isSameScript = (getScriptPath(currentUrl) === getScriptPath(url));

        if (isSameScript && !forceNew) {
            targetModal = sourceModal;

            isAlreadyOpen = true;
        } else {
            isAlreadyOpen = false;

            const depth = openModals.length;

            targetModal = document.createElement("div");
            targetModal.className = "overlay-modal stacked-overlay";
            targetModal.id = `overlay-modal-stack-${depth}`;
            targetModal.style.display = "none";
            targetModal.style.zIndex = (1000001 + (depth * 10)).toString();
            targetModal.innerHTML = `
                <div class="overlay-header">
                    <span class="overlay-title" id="overlay-title-stack-${depth}"></span>
                    <button type="button" class="overlay-close-btn" data-on-click="closeOverlay" tabindex="-1">&times;</button>
                </div>
                <div class="overlay-body" id="overlay-content-body-stack-${depth}"></div>
            `;

            document.body.appendChild(targetModal);
            targetModal.querySelectorAll('[data-on-click]').forEach(bindActions);

            initOverlayDrag(targetModal);
        }
    }

    if (!targetModal) return;

    if (targetModal._abortController) {
        targetModal._abortController.abort();
    }
    clearOverlayLoader(targetModal);

    const controller = new AbortController();
    targetModal._abortController = controller;
    const signal = controller.signal;

    const content = targetModal.querySelector(".overlay-body, #overlay-content-body");
    const overlayTitle = targetModal.querySelector(".overlay-title, #overlay-title");

    targetModal.dataset.currentUrl = url;

    let loaderShown = false;

    if (isAlreadyOpen && content) {
        content.style.pointerEvents = "none";
        targetModal._loaderTimer = setTimeout(() => {
            if (signal.aborted || targetModal._abortController !== controller) return;
            loaderShown = true;

            content.style.minHeight = Math.max(content.offsetHeight, 100) + "px";
            content.style.transition = "opacity 0.15s ease";
            content.style.opacity = "0.25";

            if (!targetModal.querySelector(".overlay-loader")) {
                const header = targetModal.querySelector(".overlay-header");
                const headerHeight = header ? header.offsetHeight : 0;
                const loader = document.createElement("div");

                loader.className = "overlay-loader";
                loader.style.top = headerHeight + "px";
                loader.innerHTML = `<div class="loading-spinner"></div><div class="loader-text" style="font-size: 16px;">Lade...</div>`;
                targetModal.appendChild(loader);

                requestAnimationFrame(() => {
                    loader.style.opacity = "1";
                });
            }
        }, 250);
    }

    fetch(url, {
        headers: {"X-Requested-With": "XMLHttpRequest"},
        cache: "no-store",
        signal: signal
    })
        .then(response => {
            if (signal.aborted || targetModal._abortController !== controller) return;

            const isJson = response.headers.get("content-type")?.includes("application/json");
            if (isJson) {
                return response.json().then(data => {
                    if (signal.aborted || targetModal._abortController !== controller) return;
                    clearOverlayLoader(targetModal);
                    closeOverlay(targetModal);
                    if (data.error) {
                        showGameMessage(data.error, "error");
                    }
                });
            }

            return response.text().then(html => {
                if (signal.aborted || targetModal._abortController !== controller) return;
                clearOverlayLoader(targetModal);

                const parser = new DOMParser();
                const doc = parser.parseFromString(html, "text/html");

                let customWidth = width;
                let customTitle = title;

                const titleData = doc.getElementById("modal-title-data");

                if (titleData) {
                    if (titleData.dataset.title) customTitle = titleData.dataset.title;
                    if (titleData.dataset.width) customWidth = titleData.dataset.width;
                    titleData.remove();
                }

                if (customTitle?.trim() && overlayTitle) {
                    overlayTitle.innerText = customTitle;
                }

                targetModal.style.maxWidth = customWidth || "";

                const closeWrap = document.createElement("div");
                closeWrap.style.textAlign = "center";
                closeWrap.style.marginTop = "20px";
                closeWrap.innerHTML = '<button type="button" data-on-click="closeOverlay">Schließen</button>';
                doc.body.appendChild(closeWrap);

                if (content) {
                    content.style.transition = "none";
                    content.style.opacity = (isAlreadyOpen && loaderShown) ? "0" : "1";
                    content.innerHTML = doc.body.innerHTML;
                    content.style.minHeight = "";
                    content.scrollTop = 0;

                    content.querySelectorAll('[data-on-click], [data-on-submit], [data-on-change], [data-on-input]').forEach(bindActions);
                }

                if (!isAlreadyOpen) {
                    document.body.classList.add("modal-open");
                    if (typeof hideGlobalPopup === "function") {
                        hideGlobalPopup();
                    } else {
                        document.querySelectorAll('.popupbox').forEach(box => box.style.display = "none");
                    }

                    targetModal.style.opacity = "0.01";
                    targetModal.style.display = "grid";
                    applyOverlayStyles(targetModal);
                    targetModal._restoreSavedPosition?.();

                    requestAnimationFrame(() => {
                        if (signal.aborted || targetModal._abortController !== controller) return;
                        requestAnimationFrame(() => {
                            if (signal.aborted || targetModal._abortController !== controller) return;
                            targetModal.style.opacity = "1";
                        });
                    });
                } else {
                    targetModal._clampPosition?.();
                }

                setTimeout(() => {
                    setModalInitialFocus(targetModal);
                }, 50);

                if (isAlreadyOpen && loaderShown && content) {
                    setTimeout(() => {
                        if (signal.aborted || targetModal._abortController !== controller) return;
                        content.style.transition = "opacity 0.15s ease";
                        content.style.opacity = "1";
                    }, 20);
                }
            });
        })
        .catch(err => {
            if (err.name === "AbortError" || targetModal._abortController !== controller) {
                return;
            }

            clearOverlayLoader(targetModal);
            showGameError("Overlay Fehler:" + err);

            if (content) {
                content.innerHTML = '<div class="info-box event-error" style="margin: 10px;"><span>Fehler beim Laden.</span></div>';
                content.style.opacity = "1";
            }
        });
}

function destroySingleOverlay(modal) {
    if (!modal) return;

    modal._cleanupDrag?.();
    clearOverlayLoader(modal);

    if (modal._abortController) {
        modal._abortController.abort();
        modal._abortController = null;
    }

    if (typeof hideGlobalPopup === "function") {
        hideGlobalPopup();
    }

    const body = modal.querySelector(".overlay-body, #overlay-content-body");
    if (body) {
        body.scrollTop = 0;
    }

    if (modal.id === "onpage-overlay") {
        modal.style.display = "none";
        modal.style.maxWidth = "";
        modal.dataset.currentUrl = "";
    } else {
        modal.remove();
    }
}

function closeAllOverlays() {
    document.querySelectorAll('.stacked-overlay').forEach(m => destroySingleOverlay(m));

    const baseModal = document.getElementById("onpage-overlay");
    if (baseModal) {
        destroySingleOverlay(baseModal);
    }

    document.body.classList.remove("modal-open");
}

function closeOverlay(targetEl = null) {
    let modalToClose = null;
    if (targetEl && targetEl.nodeType) {
        modalToClose = targetEl.closest(".overlay-modal");
    }

    if (!modalToClose) {
        const openModals = Array.from(document.querySelectorAll('.overlay-modal')).filter(m => m.style.display !== "none");
        if (openModals.length > 0) {
            modalToClose = openModals[openModals.length - 1];
        }
    }

    if (!modalToClose) return;

    if (modalToClose.id === "onpage-overlay") {
        closeAllOverlays();
        return;
    }

    const openModals = Array.from(document.querySelectorAll('.overlay-modal')).filter(m => m.style.display !== "none");
    const idx = openModals.indexOf(modalToClose);
    if (idx !== -1) {
        const modalsToClose = openModals.slice(idx);
        modalsToClose.forEach(m => destroySingleOverlay(m));
    } else {
        destroySingleOverlay(modalToClose);
    }

    const remainingOpen = Array.from(document.querySelectorAll('.overlay-modal')).filter(m => m.style.display !== "none");
    if (remainingOpen.length === 0) {
        document.body.classList.remove("modal-open");
    }
}

function reloadOverlay() {
    const openModals = Array.from(document.querySelectorAll('.overlay-modal')).filter(m => m.style.display !== "none");

    if (openModals.length > 0) {
        const topModal = openModals[openModals.length - 1];
        const url = topModal.dataset.currentUrl;
        const titleEl = topModal.querySelector(".overlay-title, #overlay-title");
        const title = titleEl ? titleEl.innerText : "";

        if (url) {
            openOverlay(url, title, null, false, topModal, true);
        }
    }
}

document.addEventListener("keydown", (e) => {
    const topModal = getTopmostOpenModal();
    if (!topModal) return;

    if (e.key === "Escape") {
        e.preventDefault();
        closeOverlay(topModal);
        return;
    }

    if (e.key === "Tab") {
        const focusables = getModalFocusableElements(topModal);

        if (focusables.length === 0) {
            e.preventDefault();
            topModal.focus();
            return;
        }

        const firstEl = focusables[0];
        const lastEl = focusables[focusables.length - 1];
        const currentActive = document.activeElement;

        if (e.shiftKey) {
            if (currentActive === firstEl || !topModal.contains(currentActive)) {
                e.preventDefault();
                lastEl.focus();
            }
        } else {
            if (currentActive === lastEl || !topModal.contains(currentActive)) {
                e.preventDefault();
                firstEl.focus();
            }
        }
    }
});

document.addEventListener("touchstart", (e) => {
    const closeBtn = e.target.closest('.overlay-close-btn, [data-on-click="closeOverlay"]');

    if (closeBtn) {
        e.preventDefault();
        e.stopPropagation();
        closeOverlay(closeBtn);
    }
}, {passive: false});

document.addEventListener("DOMContentLoaded", () => {
    const baseOverlay = document.getElementById("onpage-overlay");

    if (baseOverlay) {
        initOverlayDrag(baseOverlay);
    }

    applyOverlayStyles();
});

window.addEventListener("resize", () => {
    applyOverlayStyles();
});

function redirectToMap(x, y) {
    const isOnMapPage = window.location.pathname.includes("map.php");

    if (isOnMapPage) {
        if (typeof closeAllOverlays === "function") {
            closeAllOverlays();
        } else if (typeof closeOverlay === "function") {
            closeOverlay();
        }

        if (typeof jumpToCoordinates === "function") {
            jumpToCoordinates(x, y);
        } else {
            window.location.href = "map.php?startx=" + x + "&starty=" + y;
        }
    } else {
        window.location.href = "map.php?startx=" + x + "&starty=" + y;
    }
}

window.openOverlay = openOverlay;
window.closeOverlay = closeOverlay;
window.closeAllOverlays = closeAllOverlays;
window.reloadOverlay = reloadOverlay;