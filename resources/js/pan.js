// Ported from Pan (https://github.com/panphp/pan). MIT License, Copyright (c) Nuno Maduro.

let queue = [];
let queueTimeout;
let impressed = [];
let hovered = [];
let clicked = [];
let counted = null;

const enabled = () =>
    document.querySelector('meta[name="wire-stats"]') !== null &&
    !navigator.webdriver;

const commit = () => {
    window.clearTimeout(queueTimeout);

    if (queue.length === 0) {
        return;
    }

    const events = queue.slice();
    queue = [];

    navigator.sendBeacon(
        "/pan/events",
        new Blob([JSON.stringify({ path: location.pathname, events })], {
            type: "application/json",
        }),
    );
};

const queueCommit = () => {
    window.clearTimeout(queueTimeout);
    queueTimeout = window.setTimeout(commit, 1000);
};

const detectImpressions = () => {
    document.querySelectorAll("[data-pan]").forEach((element) => {
        if (
            element.checkVisibility !== undefined &&
            !element.checkVisibility()
        ) {
            return;
        }

        const name = element.getAttribute("data-pan");

        if (!name || impressed.includes(name)) {
            return;
        }

        impressed.push(name);
        queue.push({ type: "impression", name });
    });

    queueCommit();
};

const send = (event, type) => {
    if (counted !== document.body) {
        return;
    }

    const element =
        event.target instanceof Element
            ? event.target.closest("[data-pan]")
            : null;
    const name = element?.getAttribute("data-pan");

    if (!name) {
        return;
    }

    const seen = type === "hover" ? hovered : clicked;

    if (seen.includes(name)) {
        return;
    }

    seen.push(name);
    queue.push({ type, name });
    queueCommit();
};

const begin = () => {
    if (counted === document.body) {
        return;
    }

    commit();
    counted = null;
    impressed = [];
    hovered = [];
    clicked = [];

    if (!enabled()) {
        return;
    }

    counted = document.body;
    queue.push({ type: "view", name: "page" });
    detectImpressions();
};

const whenVisible = () => {
    if (document.visibilityState === "visible") {
        begin();

        return;
    }

    const onVisible = () => {
        if (document.visibilityState === "visible") {
            document.removeEventListener("visibilitychange", onVisible);
            begin();
        }
    };

    document.addEventListener("visibilitychange", onVisible);
};

new MutationObserver(() => {
    if (counted !== document.body) {
        return;
    }

    impressed = impressed.filter(
        (name) =>
            document.querySelector(`[data-pan="${CSS.escape(name)}"]`) !== null,
    );
    hovered = hovered.filter((name) => impressed.includes(name));
    clicked = clicked.filter((name) => impressed.includes(name));
    detectImpressions();
}).observe(document.documentElement, {
    childList: true,
    subtree: true,
    attributes: true,
    attributeFilter: ["data-pan", "class", "style", "hidden"],
});

document.addEventListener("click", (event) => send(event, "click"));
document.addEventListener("mouseover", (event) => send(event, "hover"));
document.addEventListener("livewire:navigated", whenVisible);
window.addEventListener("pagehide", commit);

whenVisible();
