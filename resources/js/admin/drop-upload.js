const MEDIA_GALLERY = {
    target: "media-gallery",
    type: null,
    max: 50,
    media: null,
};

export default () => ({
    active: false,

    accepts(event) {
        return (
            Array.from(event.dataTransfer?.types ?? []).includes("Files") &&
            !event.defaultPrevented &&
            !document.querySelector("dialog[open]") &&
            !(
                event.target instanceof Element &&
                event.target.closest(
                    'input[type="file"], [contenteditable="true"], [data-flux-file-upload]',
                )
            )
        );
    },

    over(event) {
        this.active = this.accepts(event);

        if (this.active) {
            event.preventDefault();
            event.dataTransfer.dropEffect = "copy";
        }
    },

    leave(event) {
        if (event.relatedTarget === null) {
            this.active = false;
        }
    },

    drop(event) {
        this.active = false;

        if (!this.accepts(event) || event.dataTransfer.files.length === 0) {
            return;
        }

        event.preventDefault();

        const files = Array.from(event.dataTransfer.files);

        Livewire.dispatch("select-media", MEDIA_GALLERY);
        window.dispatchEvent(
            new CustomEvent("media-library-upload", { detail: { files } }),
        );
    },
});
