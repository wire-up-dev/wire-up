@props([
    'points',
    'label',
    'tone' => 'sky',
])

@php
    [$line, $area] = match ($tone) {
        'amber' => ['text-amber-500 dark:text-amber-400', 'text-amber-500/15 dark:text-amber-400/15'],
        'violet' => ['text-violet-500 dark:text-violet-400', 'text-violet-500/15 dark:text-violet-400/15'],
        'emerald' => ['text-emerald-500 dark:text-emerald-400', 'text-emerald-500/15 dark:text-emerald-400/15'],
        default => ['text-sky-500 dark:text-sky-400', 'text-sky-500/15 dark:text-sky-400/15'],
    };
@endphp

<flux:chart
    :value="$points"
    class="absolute inset-x-0 bottom-0 h-10"
    data-sparkline
    aria-label="{{ __(':label, last :count days', ['label' => $label, 'count' => count($points)]) }}"
    role="img"
>
    <flux:chart.svg gutter="0">
        <flux:chart.line field="value" :class="$line" />
        <flux:chart.area field="value" :class="$area" />
        <flux:chart.cursor />
    </flux:chart.svg>
    <flux:chart.tooltip>
        <flux:chart.tooltip.heading field="date" :format="['month' => 'short', 'day' => 'numeric']" />
        <flux:chart.tooltip.value field="value" :label="$label" />
    </flux:chart.tooltip>
</flux:chart>
