registerAction("switchTechtreeTab", (el) => {
    const tabName = el.dataset.tab;

    document.querySelectorAll(".tablinks").forEach(tab => tab.classList.remove("active"));
    document.querySelectorAll(".js-techtree-tab").forEach(content => content.style.display = "none");

    el.classList.add("active");
    const target = document.getElementById("techtree_" + tabName);
    if (target) {
        target.style.display = "block";
    }

    const url = new URL(window.location);
    url.searchParams.set("tab", tabName);
    window.history.replaceState({}, "", url);
});

document.addEventListener("DOMContentLoaded", () => {
    const urlParams = new URLSearchParams(window.location.search);
    const activeTab = urlParams.get("tab") || "kingdom";

    const tabBtn = document.querySelector(`[data-on-click="switchTechtreeTab"][data-tab="${activeTab}"]`);
    if (tabBtn && !tabBtn.classList.contains("active")) {
        tabBtn.click();
    }
});