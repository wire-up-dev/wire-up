document.addEventListener("livewire:navigate", (event) => {
    if (!/^\/admin(\/|$)/.test(event.detail.url.pathname)) {
        event.preventDefault();
        window.location.assign(event.detail.url.href);
    }
});

document.addEventListener("livewire:navigating", () => {
    document
        .querySelectorAll("[data-flux-tooltip] [popover]")
        .forEach((tooltip) => {
            if (tooltip.matches(":popover-open")) {
                tooltip.hidePopover();
            }
        });

    const pauseTransitions = document.createElement("style");
    pauseTransitions.textContent =
        "*, *::before, *::after { transition: none !important; }";
    document.head.appendChild(pauseTransitions);

    const resumeTransitions = () => {
        requestAnimationFrame(() => {
            requestAnimationFrame(() => pauseTransitions.remove());
        });
    };

    document.addEventListener("livewire:navigated", resumeTransitions, {
        once: true,
    });
    setTimeout(() => pauseTransitions.remove(), 3000);
});

document.addEventListener("livewire:navigated", () => {
    if (window.location.hash !== "#add-new") {
        return;
    }

    history.replaceState(
        history.state,
        "",
        window.location.pathname + window.location.search,
    );
    document.dispatchEvent(
        new CustomEvent("modal-show", { detail: { name: "add-new" } }),
    );
});
