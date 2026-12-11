const MEDIA_GALLERY = {
    target: "media-gallery",
    type: null,
    max: 50,
    media: null,
};

export default (shortcuts) => ({
    shortcuts,
    pending: null,
    timer: null,

    typing(target) {
        return (
            target instanceof HTMLElement &&
            (target.isContentEditable ||
                ["INPUT", "TEXTAREA", "SELECT"].includes(target.tagName))
        );
    },

    handle(event) {
        if (
            event.metaKey ||
            event.ctrlKey ||
            event.altKey ||
            event.defaultPrevented ||
            this.typing(event.target) ||
            document.querySelector("dialog[open]")
        ) {
            this.reset();

            return;
        }

        const first = this.pending;

        if (first !== null) {
            this.reset();

            const chord = this.shortcuts.find(
                (shortcut) =>
                    shortcut.keys[0] === first &&
                    shortcut.keys[1] === event.key,
            );

            if (chord) {
                event.preventDefault();
                this.run(chord);
            }

            return;
        }

        if (
            this.shortcuts.some(
                (shortcut) =>
                    shortcut.keys.length === 2 &&
                    shortcut.keys[0] === event.key,
            )
        ) {
            this.pending = event.key;
            this.timer = setTimeout(() => this.reset(), 1000);

            return;
        }

        const single = this.shortcuts.find(
            (shortcut) =>
                shortcut.keys.length === 1 && shortcut.keys[0] === event.key,
        );

        if (single) {
            event.preventDefault();
            this.run(single);
        }
    },

    reset() {
        clearTimeout(this.timer);
        this.pending = null;
    },

    run(shortcut) {
        if (shortcut.url) {
            Livewire.navigate(shortcut.url);

            return;
        }

        if (shortcut.action === "media") {
            Livewire.dispatch("select-media", MEDIA_GALLERY);
        } else if (shortcut.action === "add-new") {
            if (document.querySelector('dialog[data-modal="add-new"]')) {
                this.$flux.modal("add-new").show();
            }
        } else {
            this.$flux.modal(shortcut.action).show();
        }
    },
});
