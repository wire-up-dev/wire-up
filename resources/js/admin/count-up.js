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

    init() {
        const text = this.$el.textContent.trim();
        const parts = parse(text);

        if (
            !parts ||
            parts.number === 0 ||
            matchMedia("(prefers-reduced-motion: reduce)").matches
        ) {
            return;
        }

        const started = performance.now();

        const step = (now) => {
            const progress = Math.min(1, (now - started) / DURATION);
            const eased = 1 - (1 - progress) ** 3;

            this.$el.textContent =
                progress < 1 ? format(parts, parts.number * eased) : text;

            if (progress < 1) {
                this.frame = requestAnimationFrame(step);
            }
        };

        this.$el.textContent = format(parts, 0);
        this.frame = requestAnimationFrame(step);
    },

    destroy() {
        cancelAnimationFrame(this.frame);
    },
});
