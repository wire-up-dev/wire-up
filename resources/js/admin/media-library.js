export default ($wire) => {
    return {
        lastSelectedIndex: null,
        shiftPressed: false,
        hoverIndex: null,
        optimistic: null,
        pending: 0,
        init() {
            window.addEventListener("keydown", (e) => {
                if (e.key === "Shift") this.shiftPressed = true;
            });
            window.addEventListener("keyup", (e) => {
                if (e.key === "Shift") this.shiftPressed = false;
            });
        },
        picked(id) {
            return (this.optimistic ?? $wire.selectedIds).includes(id);
        },
        async select(id, index, event) {
            this.shiftPressed = event.shiftKey;

            const current = this.optimistic ?? [...$wire.selectedIds];

            if (this.shiftPressed && this.lastSelectedIndex !== null) {
                const ids = this.idsBetween(this.lastSelectedIndex, index);

                this.lastSelectedIndex = index;

                if (ids.length > 0) {
                    await this.sync(this.withRange(current, ids), () =>
                        $wire.selectMediaRange(ids),
                    );
                }

                return;
            }

            this.lastSelectedIndex = index;
            await this.sync(this.toggled(current, id), () =>
                $wire.selectMediaById(id),
            );
        },
        idsBetween(from, to) {
            const start = Math.min(from, to);
            const end = Math.max(from, to);
            const ids = [];

            this.$root.querySelectorAll("[data-media-id]").forEach((el) => {
                const i = parseInt(el.dataset.index);
                const mediaId = parseInt(el.dataset.mediaId);

                if (!isNaN(i) && !isNaN(mediaId) && i >= start && i <= end) {
                    ids.push(mediaId);
                }
            });

            return ids;
        },
        toggled(current, id) {
            if (current.includes(id)) {
                return current.filter((selectedId) => selectedId !== id);
            }

            if ($wire.max === 1) {
                return [id];
            }

            return current.length >= $wire.max ? current : [...current, id];
        },
        withRange(current, ids) {
            if ($wire.max === 1) {
                return this.toggled(current, ids[ids.length - 1]);
            }

            const next = [...current];

            for (const id of ids) {
                if (next.length >= $wire.max) {
                    break;
                }

                if (!next.includes(id)) {
                    next.push(id);
                }
            }

            return next;
        },
        async sync(next, request) {
            this.optimistic = next;
            this.pending++;

            try {
                await request();
            } finally {
                this.pending--;

                if (this.pending === 0) {
                    this.optimistic = null;
                }
            }
        },
        isInRange(index) {
            if (
                !this.shiftPressed ||
                this.lastSelectedIndex === null ||
                this.hoverIndex === null
            )
                return false;
            const start = Math.min(this.lastSelectedIndex, this.hoverIndex);
            const end = Math.max(this.lastSelectedIndex, this.hoverIndex);
            return index >= start && index <= end;
        },
    };
};
