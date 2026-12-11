@props(['icon', 'heading', 'text' => null])

@php
    $traces = ['M10 40 H46', 'M134 40 H170', 'M90 10 V22', 'M90 58 V70', 'M24 16 H40 L52 28', 'M156 64 H140 L128 52', 'M24 64 H38 L50 52', 'M156 16 H142 L130 28'];
    $vias = [[10, 40], [170, 40], [90, 10], [90, 70], [24, 16], [156, 64], [24, 64], [156, 16]];
    $delays = ['[animation-delay:0ms]', '[animation-delay:450ms]', '[animation-delay:900ms]', '[animation-delay:1350ms]'];
@endphp

<div {{ $attributes->class('flex flex-col items-center px-6 py-14 text-center') }} data-empty-state>
    <div class="relative mb-5 h-20 w-44">
        <svg viewBox="0 0 180 80" class="size-full text-zinc-300 dark:text-zinc-600" aria-hidden="true">
            <g fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                @foreach ($traces as $trace)
                    <path d="{{ $trace }}" />
                @endforeach
            </g>
            <g fill="currentColor">
                @foreach ($vias as [$cx, $cy])
                    <circle cx="{{ $cx }}" cy="{{ $cy }}" r="2.5" />
                @endforeach
            </g>
            <g class="text-brand" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round">
                @foreach (array_slice($traces, 0, 4) as $index => $trace)
                    <path
                        d="{{ $trace }}"
                        pathLength="100"
                        stroke-dasharray="18 82"
                        @class(['animate-circuit-pulse opacity-0 motion-reduce:hidden', $delays[$index]])
                    />
                @endforeach
            </g>
            <rect
                x="46"
                y="22"
                width="88"
                height="36"
                rx="8"
                class="fill-white stroke-zinc-300 dark:fill-zinc-800 dark:stroke-zinc-600"
                stroke-width="1.5"
            />
        </svg>
        <div class="text-brand absolute inset-0 flex items-center justify-center">
            <flux:icon :name="$icon" class="size-6" />
        </div>
    </div>
    <flux:heading size="lg">{{ $heading }}</flux:heading>
    @if ($text)
        <flux:text variant="subtle" class="mt-1 max-w-sm">{{ $text }}</flux:text>
    @endif
    @if ($slot->isNotEmpty())
        <div class="mt-5">{{ $slot }}</div>
    @endif
</div>
