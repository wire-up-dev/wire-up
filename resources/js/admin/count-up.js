const DURATION = 700;

const parse = (text) => {
    const match = /-?\d[\d,]*(?:\.(\d+))?/.exec(text);

    if (!match) {
        return null;
    }

    const parts = {
        prefix: text.slice(0, match.index),
        number: Number(match[0].replaceAll(",", "")),
        decimals: match[1]?.length ?? 0,
        grouped: match[0].includes(","),
        suffix: text.slice(match.index + match[0].length),
    };

    return format(parts, parts.number) === text ? parts : null;
};

const format = (parts, value) => {
    const number = new Intl.NumberFormat("en-US", {
        minimumFractionDigits: parts.decimals,
        maximumFractionDigits: parts.decimals,
        useGrouping:
            parts.grouped || Math.abs(value) >= 1000 ? "always" : false,
    }).format(value);

    return `${parts.prefix}${number}${parts.suffix}`;
};

export default () => ({
    frame: 0,
    shown: "",
    observer: null,

    init() {
        this.animate(0, this.$el.textContent.trim());

        this.observer = new MutationObserver(() => {
            const text = this.$el.textContent.trim();

            if (text !== this.shown) {
                this.animate(parse(this.shown)?.number ?? 0, text);
            }
        });

        this.observer.observe(this.$el, {
            characterData: true,
            childList: true,
            subtree: true,
        });
    },

    animate(from, text) {
        cancelAnimationFrame(this.frame);

        const parts = parse(text);

        if (
            !parts ||
            parts.number === from ||
            matchMedia("(prefers-reduced-motion: reduce)").matches
        ) {
            this.show(text);

            return;
        }

        const started = performance.now();

        const step = (now) => {
            const progress = Math.min(1, (now - started) / DURATION);
            const eased = 1 - (1 - progress) ** 3;

            this.show(
                progress < 1
                    ? format(parts, from + (parts.number - from) * eased)
                    : text,
            );

            if (progress < 1) {
                this.frame = requestAnimationFrame(step);
            }
        };

        this.show(format(parts, from));
        this.frame = requestAnimationFrame(step);
    },

    show(text) {
        this.shown = text;

        if (this.$el.textContent !== text) {
            this.$el.textContent = text;
        }
    },

    destroy() {
        cancelAnimationFrame(this.frame);
        this.observer?.disconnect();
    },
});
