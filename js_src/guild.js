registerAction("inviteToGuildDialog", (el) => {
    const userId = el.dataset.userid;
    const userName = el.dataset.username;

    showConfirmationDialog(
        `Möchtest du ${userName} wirklich in deine Gilde einladen?`,
        "Einladen",
        "Abbrechen",
        () => {
            executeGuildAction("invite", userId);
        }
    );
});
registerAction("fillProjectMax", (el) => {
    const targetId = el.dataset.target;
    const input = document.getElementById(targetId);
    if (!input || input.disabled) return;

    const maxVal = parseInt(el.dataset.max) || 0;
    input.value = maxVal > 0 ? maxVal : "";
});
registerAction("acceptGuildInvite", (el) => {
    const inviteId = el.dataset.id;
    const msgId = el.closest('[id^="msg-"]')?.id.replace('msg-', '') || '';

    postGuildAction({action: "accept_invite", invite_id: inviteId, msg_id: msgId})
        .then(() => {
            window.location.href = "guild.php";
        });
});
registerAction("declineGuildInvite", (el) => {
    const inviteId = el.dataset.id;
    const msgId = el.closest('[id^="msg-"]')?.id.replace('msg-', '') || '';

    postGuildAction({action: "decline_invite", invite_id: inviteId, msg_id: msgId})
        .then(() => {
            window.location.href = "guild.php";
        });
});
registerAction("confirmKickMember", (el) => {
    const uid = el.dataset.userid;
    const name = el.dataset.username;

    showConfirmationDialog(
        `Soll ${name} wirklich aus der Gilde entfernt werden?`,
        "Ja, Kicken",
        "Abbrechen",
        () => {
            executeGuildAction("kick", uid);
        }
    );
});
registerAction("changeMemberRank", (el) => {
    const uid = el.dataset.userid;
    const rankId = el.value;
    const rankName = el.options[el.selectedIndex].text;
    showConfirmationDialog(
        `Möchtest du den Rang dieses Mitglieds wirklich auf "${rankName}" ändern?`,
        "Ja, Ändern",
        "Abbrechen",
        () => {
            postGuildAction({action: "set_rank", target_id: uid, rank_id: rankId})
                .then(data => {
                    if (data.success) {
                        location.reload();
                    } else {
                        hideActionLoader();
                        showGameError(data.error);
                    }
                });
        }
    );
});
registerAction("openGuildInfo", (el, e) => {
    if (e) e.stopPropagation();

    const guildId = el.dataset.id;

    openOverlay(`ajax/guild_info.php?id=${guildId}`, "Gilden-Information", null, false, el);
});
registerAction("confirmLeaveGuild", (el) => {
    const cooldown = el.dataset.cooldown;
    showConfirmationDialog(
        `Möchtest du die Gilde wirklich verlassen? Falls du der Leader bist, wird die Führung automatisch übertragen.
        \nHinweis: Du kannst nach dem Austritt erst in ${cooldown} wieder einer neuen Gilde beitreten.`,
        "Ja, Austreten",
        "Abbrechen",
        () => {
            postGuildAction({action: "leave"})
                .then(data => {
                    if (data.success) {
                        location.reload();
                    } else {
                        hideActionLoader();
                        showGameError(data.error);
                    }
                });
        }
    );
});
registerAction("joinGuild", (el) => {
    const guildId = el.dataset.id;
    const guildName = el.dataset.name;

    showConfirmationDialog(
        `Möchtest du der Gilde "${guildName}" wirklich beitreten?`,
        "Ja, Beitreten",
        "Abbrechen",
        () => {
            executeGuildAction("join", guildId);
        }
    );
});
registerAction("confirmCancelInvite", (el) => {
    const inviteId = el.dataset.id;
    const name = el.dataset.name;
    showConfirmationDialog(
        `Soll die Einladung für ${name} wirklich zurückgezogen werden?`,
        "Ja, Zurückziehen",
        "Abbrechen",
        () => {
            postGuildAction({action: "cancel_invite", invite_id: inviteId})
                .then(data => {
                    if (data.success) {
                        location.reload();
                    } else {
                        hideActionLoader();
                        showGameError(data.error);
                    }
                });
        }
    );
});
registerAction("switchGuildTab", (el) => {
    if (el.classList.contains("tab-disabled")) return;

    const tabName = el.dataset.tab;
    document.cookie = "me_guild_tab=" + tabName + "; path=/; max-age=31536000; SameSite=Lax";

    document.querySelectorAll('.js-guild-tab').forEach(tab => {
        tab.style.display = "none";
    });

    const mainTabBar = el.closest(".tab");
    if (mainTabBar) {
        mainTabBar.querySelectorAll(".tablinks").forEach(btn => {
            btn.classList.remove("active");
        });
    }

    const targetTab = document.getElementById("guild_tab_" + tabName);
    if (targetTab) {
        targetTab.style.display = "block";
        el.classList.add("active");

        if (tabName === "chat") {
            const guildTabBadge = document.getElementById("badge-guild-tab");
            if (guildTabBadge) guildTabBadge.style.display = "none";

            document.querySelectorAll(".js-badge-guild").forEach(b => b.style.display = "none");

            fetch("ajax/chat_update.php", {
                method: "POST",
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: "type=guild&mark_all_read=1"
            }).then(r => r.json())
                .catch(err => {
                    if (!isPageUnloading) {
                        showGameError("Fehler beim Aktualisieren des Gilden-Chats:" + err);
                    }
                });

            setTimeout(() => {
                if (document.getElementById("new-message-line")) {
                    if (typeof scrollToLatestMessage === "function") {
                        scrollToLatestMessage();
                    }
                } else if (typeof scrollDown === "function") {
                    scrollDown(true);
                }
            }, 60);
        }
    }

    const url = new URL(window.location);
    url.searchParams.set("tab", tabName);

    if (tabName !== "fortress") {
        url.searchParams.delete("fsub");
    }

    window.history.replaceState({}, '', url);
});
registerAction("confirmCancelProject", (el) => {
    const donated = parseInt(el.dataset.donated) || 0;

    let msg;
    if (donated > 0) {
        msg = "⚠️ ACHTUNG: Für dieses Projekt wurde bereits von Mitgliedern gespendet!\n\nWenn du als Gilden-Leader jetzt abbrichst, gibt es KEINEN Refund für die eingezahlten Ressourcen! Bist du absolut sicher?";
    } else {
        msg = "Möchtest du das aktuelle Gilden-Projekt wirklich abbrechen?";
    }

    showConfirmationDialog(
        msg,
        "Ja, abbrechen",
        "Nein",
        () => {
            const form = el.closest("form");

            if (form) {
                form.submit();
            }
        }
    );
});
registerAction("toggleCreateInviteOnly", (el) => {
    const input = document.getElementById("g_min_score_create");
    if (input) {
        input.disabled = el.checked;
        if (el.checked) input.value = "0";
    }
});
registerAction("toggleSettingsInviteOnly", (el) => {
    const input = document.getElementById("g_min_score_settings");
    if (input) {
        input.disabled = el.checked;
        if (el.checked) input.value = "0";
    }
});
registerAction("switchFortressSubTab", (el) => {
    if (el.classList.contains("tab-disabled")) return;
    const subtab = el.dataset.subtab;
    document.querySelectorAll(".js-fortress-subtab").forEach(box => {
        box.style.display = "none";
    });
    document.querySelectorAll("#fortress-subtabs .tablinks").forEach(btn => {
        btn.classList.remove("active");
    });
    const target = document.getElementById("fortress_sub_" + subtab);
    if (target) target.style.display = "block";
    el.classList.add("active");

    const url = new URL(window.location);
    url.searchParams.set("tab", "fortress");
    url.searchParams.set("fsub", subtab);
    window.history.replaceState({}, '', url);
});
registerAction("confirmRecallFortressTroops", (el) => {
    const kingdomId = parseInt(el.dataset.kingdomid, 10) || 0;
    const kName = el.dataset.kname || "";
    const msg = kingdomId > 0
        ? `Möchtest du deine Truppen aus „${kName}“ wirklich aus der Gildenfestung zurückrufen?`
        : "Möchtest du alle deine stationierten Truppen aus der Gildenfestung zurückrufen? Sie kehren jeweils in ihr Ursprungskönigreich zurück.";

    showConfirmationDialog(msg, "Ja, heimrufen", "Abbrechen", () => {
        postFortressAction({action: "recall_troops", kingdom_id: kingdomId});
    });
});
registerAction("confirmKickFortressTroops", (el) => {
    const targetUid = el.dataset.userid;
    const targetName = el.dataset.username || "diesen Spieler";
    showConfirmationDialog(
        `Möchtest du alle stationierten Truppen von ${targetName} wirklich aus der Gildenfestung entlassen? Die Einheiten treten sofort den Heimweg an.`,
        "Ja, rauskicken",
        "Abbrechen",
        () => {
            postFortressAction({action: "kick_troops", target_user_id: targetUid});
        }
    );
});
registerAction("fillFortressTrainMax", (el) => {
    const input = document.getElementById(el.dataset.target);
    if (!input || input.disabled) return;
    const form = input.closest("form");
    const upgSelect = form?.querySelector("select[name='upgrade_to']");
    const isUpgrade = Boolean(upgSelect && upgSelect.value !== "");
    const maxVal = isUpgrade
        ? Math.min(parseInt(el.dataset.owned, 10) || 0, parseInt(el.dataset.dynlimit, 10) || 0)
        : (parseInt(el.dataset.max, 10) || 0);
    input.value = maxVal > 0 ? maxVal : "";
});
registerAction("confirmCancelFortress", (el) => {
    const refund = parseInt(el.dataset.refund, 10) || 0;
    const cooldown = el.dataset.cooldown || "24 Std.";
    const refundTxt = refund > 0
        ? `Es werden ${refund}% der bezahlten Spezialerze zurück in die Schatzkammer erstattet.`
        : "Es erfolgt keine Erstattung der Spezialerze.";
    showConfirmationDialog(
        `Möchtest du den Bau der Gildenfestung wirklich abbrechen?\n\nAlle stationierten und anmarschierenden Truppen 
        kehren heim. ${refundTxt}\nSperrfrist für einen Neubau: ${cooldown}.`,
        "Ja, Bau abbrechen",
        "Nein",
        () => {
            postFortressAction({action: "cancel_fortress"});
        }
    );
});
registerAction("confirmDemolishFortress", (el) => {
    const cooldown = el.dataset.cooldown || "48 Std.";
    showConfirmationDialog(
        `ACHTUNG: Willst du die gesamte Gildenfestung unwiderruflich abreißen?\n\nAlle Gebäude, Forschungen, 
        Vorräte und Festungs-Truppen gehen verloren (kein Refund). Stationierte Spieler-Truppen kehren heim. Sperrfrist: ${cooldown}.`,
        "Unwiderruflich abreißen",
        "Abbrechen",
        (confirmWord) => {
            if ((confirmWord || "").trim() !== "ABREISSEN") {
                showGameError("Bestätigungswort falsch! Bitte exakt 'ABREISSEN' eingeben.");
                return;
            }
            postFortressAction({action: "demolish_fortress", confirm_word: confirmWord.trim()});
        },
        {
            label: "Tippe zur Bestätigung ABREISSEN ein:",
            placeholder: "ABREISSEN",
            required: true
        }
    );
});
registerAction("confirmCancelFortressMarch", (el) => {
    const eid = el.dataset.id;
    showConfirmationDialog(
        "Möchtest du diesen Festungs-Marsch wirklich abbrechen? Die Truppen kehren dann sofort zur Festung zurück.",
        "Ja, abbrechen",
        "Nein",
        () => {
            postFortressAction({action: "cancel_march", event_id: eid});
        }
    );
});

function postFortressAction(data) {
    showActionLoader("Bitte warten...");
    const formData = new URLSearchParams();
    for (const [key, val] of Object.entries(data)) {
        formData.append(key, String(val));
    }
    fetch("ajax/fortress_actions.php", {
        method: "POST",
        headers: {
            "Content-Type": "application/x-www-form-urlencoded",
            "X-Requested-With": "XMLHttpRequest"
        },
        body: formData.toString()
    })
        .then(r => r.json())
        .then(res => {
            if (res.success) {
                window.location.href = "guild.php?tab=fortress";
            } else {
                hideActionLoader();
                showGameError(res.error || "Aktion fehlgeschlagen.");
            }
        })
        .catch(err => {
            hideActionLoader();
            showGameError("Netzwerkfehler: " + err);
        });
}

function postGuildAction(data) {
    const activeModal = (typeof getActiveModalBody === "function")
        ? getActiveModalBody()?.closest(".overlay-modal")
        : null;
    showActionLoader("Bitte warten...", activeModal);

    const formData = new URLSearchParams();

    for (const [key, val] of Object.entries(data)) {
        formData.append(key, val);
    }

    return fetch("ajax/guild_actions.php", {
        method: "POST",
        headers: {
            "Content-Type": "application/x-www-form-urlencoded",
            "X-Requested-With": "XMLHttpRequest"
        },
        body: formData.toString()
    })
        .then(r => r.json())
        .catch(err => {
            hideActionLoader();
            showGameError("Netzwerkfehler: " + err);
            throw err;
        });
}

const executeGuildAction = (action, targetId) => {
    const payload = {action: action};
    if (action === "join") payload.guild_id = targetId;
    else payload.target_id = targetId;

    postGuildAction(payload)
        .then(data => {
            if (data.success) {
                if (action === "invite") {
                    const contentBody = getActiveModalBody();

                    if (contentBody && contentBody.offsetParent !== null) {
                        hideActionLoader();
                        showGameSuccess("Einladung wurde erfolgreich verschickt!");
                    } else {
                        location.reload();
                    }
                } else {
                    location.reload();
                }
            } else {
                hideActionLoader();
                showGameError(data.error);
            }
        })
        .catch(() => {
        });
};

document.addEventListener("input", (e) => {
    if (e.target.classList.contains('js-numeric-input')) {
        e.target.value = e.target.value.replace(/[^0-9]/g, '');

        if (e.target.value.length > 1 && e.target.value.startsWith('0')) {
            e.target.value = e.target.value.replace(/^0+/, '');
        }
    }

    if (e.target.classList.contains('js-project-res-input')) {
        let val = parseInt(e.target.value.replace(/[^0-9]/g, '')) || 0;
        const needed = parseInt(e.target.dataset.needed) || 0;
        const stock = parseInt(e.target.dataset.stock) || 0;
        const maxAllowed = Math.min(needed, stock);

        if (val > maxAllowed) {
            val = maxAllowed;
        }

        e.target.value = val > 0 ? val : "";
    }
});

document.addEventListener("DOMContentLoaded", () => {
    if (window.innerWidth <= 1392) {
        const chatTab = document.getElementById("guild_tab_chat");

        if (chatTab && window.getComputedStyle(chatTab).display !== "none") {
            const chatWrapper = document.getElementById("chat-loading-wrapper") || chatTab;

            setTimeout(() => {
                const yOffset = -20;
                const y = chatWrapper.getBoundingClientRect().top + window.pageYOffset + yOffset;

                window.scrollTo({top: y, behavior: "smooth"});
            }, 250);
        }
    }

    const fmCfgEl = document.getElementById("fortress-market-config");
    if (fmCfgEl) {
        const stocks = JSON.parse(fmCfgEl.dataset.stocks || "{}");
        const maxCap = parseInt(fmCfgEl.dataset.maxCap, 10) || 0;
        const maxRatio = parseFloat(fmCfgEl.dataset.maxRatio) || 10;
        const isDailyFull = fmCfgEl.dataset.dailyFull === "true";

        const sSel = document.getElementById("fm_s");
        const dSel = document.getElementById("fm_d");
        const svInp = document.getElementById("fm_sv");
        const dvInp = document.getElementById("fm_dv");
        const subBtn = document.getElementById("fm_submit");

        const guildOres = JSON.parse(fmCfgEl.dataset.guildOres || "{}");
        const oreFeeCfg = JSON.parse(fmCfgEl.dataset.oreFees || "{}");
        const feeStep = parseInt(fmCfgEl.dataset.feeStep, 10) || 100000;
        const listingMult = parseFloat(fmCfgEl.dataset.listingMult) || 0.5;
        const listingFeeEl = document.getElementById("fm-live-listing-fee");
        const buyerFeeEl = document.getElementById("fm-live-buyer-fee");

        const oreIcons = {
            coal: "images/icons/icon_coal.png",
            iron: "images/icons/icon_iron.png",
            sapphire: "images/icons/icon_sapphire.png",
            diamond: "images/icons/icon_diamond.png"
        };

        const renderOreBadges = (feeObj, checkStock) => {
            let html = "";
            let canAfford = true;
            ["coal", "iron", "sapphire", "diamond"].forEach(ore => {
                const amt = feeObj[ore] || 0;
                if (amt <= 0) return;
                const have = parseInt(guildOres[ore], 10) || 0;
                const missing = checkStock && amt > have;
                if (missing) canAfford = false;
                const valHtml = missing
                    ? `<b class="error">${amt.toLocaleString("de-DE")}</b>`
                    : `<b>${amt.toLocaleString("de-DE")}</b>`;
                html += `<span style="display:inline-flex;align-items:center;gap:3px;white-space:nowrap;"><img src="${oreIcons[ore]}" class="ressource-icons" style="width:16px;height:16px;" alt="">${valHtml}</span>`;
            });
            return {html: html || "-", canAfford};
        };

        const syncDropdowns = () => {
            if (!sSel || !dSel) return;
            Array.from(sSel.options).forEach(o => {
                o.hidden = (o.value === dSel.value);
            });
            Array.from(dSel.options).forEach(o => {
                o.hidden = (o.value === sSel.value);
            });
        };

        const validateFortressMarket = () => {
            if (!svInp || !dvInp || !sSel || !dSel || !subBtn) return;
            const maxS = Math.max(0, Math.min(maxCap, parseInt(stocks[sSel.value], 10) || 0));
            let cleanS = svInp.value.replace(/\D/g, "").replace(/^0+(?=\d)/, "");
            let valS = cleanS !== "" ? Math.min(parseInt(cleanS, 10) || 0, maxS) : 0;
            svInp.value = valS > 0 ? String(valS) : "";

            let cleanD = dvInp.value.replace(/\D/g, "").replace(/^0+(?=\d)/, "");
            let valD = cleanD !== "" ? Math.min(parseInt(cleanD, 10) || 0, maxCap) : 0;
            dvInp.value = valD > 0 ? String(valD) : "";

            let ratioBad = false;
            if (valS > 0 && valD > 0) {
                ratioBad = (valS / valD) > (maxRatio + 0.01) || (valD / valS) > (maxRatio + 0.01);
            }
            svInp.classList.toggle("input-error", ratioBad);
            dvInp.classList.toggle("input-error", ratioBad);

            let canAffordListing = true;
            if (valS > 0 && valD > 0 && sSel.value !== dSel.value) {
                const sCfg = oreFeeCfg[sSel.value] || {};
                const dCfg = oreFeeCfg[dSel.value] || {};
                const buyerFee = {};
                const listingFee = {};
                ["coal", "iron", "sapphire", "diamond"].forEach(ore => {
                    const sRate = parseFloat(sCfg[ore]) || 0;
                    const dRate = parseFloat(dCfg[ore]) || 0;
                    const sF = sRate > 0 ? Math.max(1, Math.ceil((valS / feeStep) * sRate)) : 0;
                    const dF = dRate > 0 ? Math.max(1, Math.ceil((valD / feeStep) * dRate)) : 0;
                    const bF = Math.max(sF, dF);
                    buyerFee[ore] = bF;
                    listingFee[ore] = bF > 0 ? Math.max(1, Math.ceil(bF * listingMult)) : 0;
                });
                const lRes = renderOreBadges(listingFee, true);
                const bRes = renderOreBadges(buyerFee, false);
                canAffordListing = lRes.canAfford;
                if (listingFeeEl) listingFeeEl.innerHTML = lRes.html;
                if (buyerFeeEl) buyerFeeEl.innerHTML = bRes.html;
            } else {
                if (listingFeeEl) listingFeeEl.textContent = "-";
                if (buyerFeeEl) buyerFeeEl.textContent = "-";
            }

            subBtn.disabled = isDailyFull || valS <= 0 || valD <= 0 || sSel.value === dSel.value || ratioBad || !canAffordListing;
        };

        [svInp, dvInp].forEach(el => el?.addEventListener("input", validateFortressMarket));
        [sSel, dSel].forEach(el => el?.addEventListener("change", () => {
            syncDropdowns();
            validateFortressMarket();
        }));
        syncDropdowns();
        validateFortressMarket();
    }
});