<div
    x-data="dropUpload"
    x-on:dragover.window="over($event)"
    x-on:dragleave.window="leave($event)"
    x-on:drop.window="drop($event)"
    x-on:dragend.window="active = false"
>
    <div
        x-show="active"
        x-cloak
        x-transition.opacity
        class="pointer-events-none fixed inset-0 z-50 flex items-center justify-center bg-white/60 p-6 backdrop-blur-sm dark:bg-zinc-900/60"
        data-drop-upload
    >
        <div class="border-brand flex w-full max-w-md flex-col items-center rounded-2xl border-2 border-dashed bg-white px-8 py-12 text-center shadow-lg dark:bg-zinc-800">
            <flux:icon name="arrow-up-tray" class="text-brand size-8" />
            <flux:heading size="lg" class="mt-4">{{ __('Drop to upload') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Files go to the media library.') }}</flux:text>
        </div>
    </div>
</div>
