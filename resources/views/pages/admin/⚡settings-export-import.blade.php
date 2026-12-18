<?php

declare(strict_types=1);

use App\Jobs\RunSiteImport;
use App\Services\SiteImporter;
use App\Services\TransferService;
use App\Services\UploadLimit;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\File;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

return new class extends Component
{
    use WithFileUploads;

    public bool $withSecrets = false;

    public ?TemporaryUploadedFile $bundle = null;

    #[Validate(['nullable', 'string', 'max:1024'], message: ['serverPath.max' => 'The path is too long.'])]
    public string $serverPath = '';

    /**
     * @var array{manifest: array<string, mixed>, problems: array<int, string>, tables: array<string, int>, media: array{expected: int, present: int, missing: array<int, string>}, accounts: bool, imported: bool}|null
     */
    #[Locked]
    public ?array $inspection = null;

    #[Locked]
    public ?string $inspectedPath = null;

    public function updatedBundle(): void
    {
        $this->forgetInspection();
    }

    public function updatedServerPath(): void
    {
        $this->forgetInspection();
    }

    public function maxUploadKilobytes(): int
    {
        return UploadLimit::cappedKilobytes(UploadLimit::VIDEO_MAX_KILOBYTES);
    }

    /**
     * @return array{status: string, bundle: ?string, step: ?string, output: ?string, at: ?CarbonImmutable}
     */
    public function state(): array
    {
        return resolve(TransferService::class)->state();
    }

    public function refreshState(): void
    {
        $this->forgetInspection();
    }

    public function maySeeSecrets(): bool
    {
        return (bool) auth()->user()?->role?->bypass;
    }

    public function inspect(SiteImporter $importer): void
    {
        $this->authorize('settings.edit');

        $path = $this->resolveBundlePath();

        if ($path === null) {
            return;
        }

        try {
            $this->inspection = $importer->inspect($path, keepPrivateSettings: ! $this->maySeeSecrets());
            $this->inspectedPath = $path;
        } catch (Throwable $exception) {
            $this->forgetInspection();

            Flux::toast($exception->getMessage(), variant: 'danger');
        }
    }

    public function discardInspection(): void
    {
        $this->forgetInspection();
        $this->bundle = null;
    }

    public function bundleOrigin(): ?string
    {
        $exportedAt = $this->inspection['manifest']['exported_at'] ?? null;

        if (! is_string($exportedAt)) {
            return null;
        }

        $exported = rescue(fn (): CarbonImmutable => CarbonImmutable::parse($exportedAt), report: false);

        if (! $exported instanceof CarbonImmutable) {
            return null;
        }

        $version = $this->inspection['manifest']['app_version'] ?? null;

        return is_string($version) && $version !== ''
            ? __('Exported :time from Wire Up :version', ['time' => $exported->diffForHumans(), 'version' => $version])
            : __('Exported :time', ['time' => $exported->diffForHumans()]);
    }

    public function startImport(): void
    {
        $this->authorize('settings.edit');

        $transfers = resolve(TransferService::class);

        if ($transfers->importing()) {
            Flux::toast(__('An import is already running.'), variant: 'warning');

            return;
        }

        $path = $this->inspectedPath;

        if ($this->inspection === null || $this->inspection['problems'] !== [] || $path === null || ! File::isFile($path)) {
            $this->forgetInspection();
            Flux::modal('confirm-import')->close();
            Flux::toast(__('Check the bundle again before importing it.'), variant: 'warning');

            return;
        }

        $stored = $this->stageBundle($path);

        $transfers->markPending(basename($stored));

        dispatch(new RunSiteImport($stored, auth()->id(), deleteBundle: true));

        $this->forgetInspection();
        $this->bundle = null;

        Flux::modal('confirm-import')->close();
    }

    public function dismissState(): void
    {
        $this->authorize('settings.edit');

        resolve(TransferService::class)->clearState();
    }

    public function render(): View
    {
        return $this->view()
            ->title(__('Export / Import'))
            ->layout('layouts::admin');
    }

    private function forgetInspection(): void
    {
        $this->inspection = null;
        $this->inspectedPath = null;
    }

    private function resolveBundlePath(): ?string
    {
        if ($this->bundle instanceof TemporaryUploadedFile) {
            $this->validate(['bundle' => ['file', 'mimes:zip', 'max:'.$this->maxUploadKilobytes()]], [
                'bundle.file' => __('Choose a .zip bundle.'),
                'bundle.mimes' => __('Choose a .zip bundle.'),
                'bundle.max' => __('The bundle is larger than this server accepts. Copy it onto the server and give its path instead.'),
            ]);

            return $this->bundle->getRealPath();
        }

        $given = mb_trim($this->serverPath);

        if ($given === '') {
            Flux::toast(__('Upload a bundle or give a path to one on the server.'), variant: 'warning');

            return null;
        }

        $path = str_starts_with($given, '/') ? $given : base_path($given);

        if (! File::isFile($path)) {
            Flux::toast(__('No bundle found at that path.'), variant: 'danger');

            return null;
        }

        return $path;
    }

    private function stageBundle(string $path): string
    {
        $directory = config()->string('wireup.transfer_path');
        File::ensureDirectoryExists($directory);

        $staged = $directory.'/import-'.now()->format('Y-m-d-His').'.zip';

        File::copy($path, $staged);

        if ($this->bundle instanceof TemporaryUploadedFile) {
            $this->bundle->delete();
        }

        return $staged;
    }
};
?>

<x-admin.settings-layout>
    <div class="grid items-start gap-10 md:grid-cols-5">
        <div class="space-y-10 md:col-span-3">
            @php($state = $this->state())

            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Export this site') }}</flux:heading>
                    <flux:subheading>{{ __('Pages, records, media, menus and design in one file you can move to another install.') }}</flux:subheading>
                </div>

                @if ($this->maySeeSecrets())
                    <flux:switch
                        wire:model.live="withSecrets"
                        :label="__('Include secrets, accounts and history')"
                        :description="__('For moving this site. The file then holds passwords and personal data, so keep it private.')"
                        align="left"
                    />
                @endif

                @can('settings.edit')
                    <flux:button
                        :href="route('admin.settings-export-download', $withSecrets && $this->maySeeSecrets() ? ['secrets' => 1] : [])"
                        variant="primary"
                        icon="arrow-down-tray"
                    >
                        {{ __('Download bundle') }}</flux:button>
                @endcan
            </div>

            <flux:separator variant="subtle" />

            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Import a site') }}</flux:heading>
                    <flux:subheading>{{ __('Replaces everything on this site. Accounts and the inbox are replaced only when the bundle carries them.') }}</flux:subheading>
                </div>

                @if (in_array($state['status'], ['pending', 'running'], true))
                    @php($steps = [__('Reading the bundle'), __('Replacing site content')])
                    @php($currentStep = array_search($state['step'], $steps, true))
                    <div wire:poll.3s="refreshState">
                        <flux:callout icon="arrow-path" variant="secondary">
                            <flux:callout.heading>
                                {{ __('Importing :bundle…', ['bundle' => (string) $state['bundle']]) }}</flux:callout.heading>
                            <flux:callout.text>
                                @if ($currentStep === false)
                                    {{ $state['step'] ?? __('Waiting for the scheduler to start the import. This takes up to a minute.') }}
                                @else
                                    <ol class="mt-1 grid gap-1.5">
                                        @foreach ($steps as $index => $step)
                                            @php($stepState = $index < $currentStep ? 'done' : ($index === $currentStep ? 'current' : 'waiting'))
                                            <li
                                                class="flex items-center gap-2"
                                                data-step-state="{{ $stepState }}"
                                                @if ($stepState === 'current') aria-current="step" @endif
                                            >
                                                @if ($stepState === 'done')
                                                    <flux:icon.check-circle variant="mini" class="text-emerald-500" />
                                                @elseif ($stepState === 'current')
                                                    <flux:icon.arrow-path
                                                        variant="mini"
                                                        class="animate-spin text-zinc-400"
                                                    />
                                                @else
                                                    <flux:icon.clock variant="mini" class="text-zinc-400" />
                                                @endif
                                                <span @class(['font-medium text-zinc-800 dark:text-white' => $stepState === 'current'])>{{ $step }}</span>
                                            </li>
                                        @endforeach
                                    </ol>
                                @endif
                            </flux:callout.text>
                        </flux:callout>
                    </div>
                @elseif ($state['status'] === 'finished')
                    <flux:callout icon="check-circle" variant="success">
                        <flux:callout.heading>
                            {{ __('Imported :bundle', ['bundle' => (string) $state['bundle']]) }}</flux:callout.heading>
                        <flux:callout.text>
                            {{ $state['output'] }}
                            <div class="mt-2">
                                {{ __('If images do not load, run "php artisan storage:link" on this server.') }}
                            </div>
                            @can('settings.edit')
                                <div class="mt-3">
                                    <flux:button size="sm" variant="ghost" wire:click="dismissState">
                                        {{ __('Dismiss') }}</flux:button>
                                </div>
                            @endcan
                        </flux:callout.text>
                    </flux:callout>
                @elseif ($state['status'] === 'failed' || $state['status'] === 'stalled')
                    <flux:callout icon="exclamation-triangle" variant="danger">
                        <flux:callout.heading>
                            {{
                                $state['status'] === 'stalled'
                                ? __('The import stopped responding. Is the scheduler’s cron entry running?')
                                : __('Importing :bundle failed', ['bundle' => (string) $state['bundle']])
                            }}</flux:callout.heading>
                        <flux:callout.text>
                            @if ($state['output'] !== null && $state['output'] !== '')
                                <pre class="mt-3 max-h-64 overflow-auto rounded-lg bg-zinc-900 p-3 text-xs text-zinc-100">{{ $state['output'] }}</pre>
                            @endif
                            @can('settings.edit')
                                <div class="mt-3">
                                    <flux:button size="sm" variant="ghost" wire:click="dismissState">
                                        {{ __('Dismiss') }}</flux:button>
                                </div>
                            @endcan
                        </flux:callout.text>
                    </flux:callout>
                @endif

                @if (! in_array($state['status'], ['pending', 'running'], true) && auth()->user()?->can('settings.edit'))
                    @if ($inspection === null)
                        <div
                            x-data="{ progress: null }"
                            x-on:livewire-upload-start="progress = 0"
                            x-on:livewire-upload-progress="progress = $event.detail.progress"
                            x-on:livewire-upload-finish="progress = null"
                            x-on:livewire-upload-error="progress = null"
                            x-on:livewire-upload-cancel="progress = null"
                        >
                            <flux:field>
                                <flux:label>{{ __('Bundle file') }}</flux:label>
                                <flux:input type="file" wire:model="bundle" accept=".zip,application/zip" />
                                <flux:description>
                                    {{ __('Up to :size MB. For anything larger, copy the file onto the server and use the path below.', ['size' => number_format($this->maxUploadKilobytes() / 1024, 0)]) }}</flux:description>
                                <div
                                    x-show="progress !== null"
                                    x-cloak
                                    class="h-1.5 overflow-hidden rounded-full bg-zinc-100 dark:bg-white/10"
                                    role="progressbar"
                                    aria-label="{{ __('Upload progress') }}"
                                    x-bind:aria-valuenow="progress ?? 0"
                                    aria-valuemin="0"
                                    aria-valuemax="100"
                                    data-upload-progress
                                >
                                    <div
                                        class="h-full rounded-full bg-sky-500 transition-[width]"
                                        x-bind:style="{ width: (progress ?? 0) + '%' }"
                                    ></div>
                                </div>
                                <flux:error name="bundle" />
                            </flux:field>
                        </div>

                        <flux:field>
                            <flux:label>{{ __('Or a path on the server') }}</flux:label>
                            <flux:input wire:model.lazy="serverPath" placeholder="storage/app/transfers/site.zip" />
                            <flux:error name="serverPath" />
                        </flux:field>

                        <flux:button wire:click="inspect" icon="magnifying-glass" variant="filled">
                            {{ __('Check bundle') }}</flux:button>
                    @else
                        @php($bundleOrigin = $this->bundleOrigin())
                        <div
                            class="space-y-4 rounded-lg border border-zinc-200 p-4 dark:border-white/10"
                            data-inspection
                        >
                            <div class="flex items-start gap-3">
                                <div class="min-w-0 flex-1">
                                    <flux:heading>{{ __('Bundle contents') }}</flux:heading>
                                    @if ($bundleOrigin !== null)
                                        <flux:text size="sm">{{ $bundleOrigin }}</flux:text>
                                    @endif
                                </div>
                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    icon="x-mark"
                                    wire:click="discardInspection"
                                    :aria-label="__('Check another bundle')"
                                />
                            </div>

                            @if ($inspection['problems'] !== [])
                                <div class="grid gap-1">
                                    @foreach ($inspection['problems'] as $problem)
                                        <flux:text class="text-red-600 dark:text-red-400">{{ $problem }}</flux:text>
                                    @endforeach
                                </div>
                            @else
                                <div class="grid gap-1 sm:grid-cols-2">
                                    @foreach ($inspection['tables'] as $table => $count)
                                        @if ($count > 0)
                                            <flux:text class="tabular-nums">{{ $count }} {{ str($table)->replace('_', ' ') }}</flux:text>
                                        @endif
                                    @endforeach
                                    <flux:text class="tabular-nums">
                                        {{ $inspection['media']['present'] }} {{ __('media files') }}</flux:text>
                                </div>

                                <flux:modal.trigger name="confirm-import">
                                    <flux:button variant="danger" icon="arrow-up-tray">
                                        {{ __('Replace this site') }}</flux:button>
                                </flux:modal.trigger>
                            @endif
                        </div>
                    @endif
                @endif
            </div>
        </div>
    </div>

    <flux:modal name="confirm-import" class="md:w-96">
        <div class="space-y-6">
            <flux:heading size="lg">{{ __('Replace this site?') }}</flux:heading>
            <flux:text>{{ __('Every page, record, media item and setting is deleted and rebuilt from the bundle. This cannot be undone.') }}</flux:text>
            @if ($inspection['accounts'] ?? false)
                <flux:text data-accounts-warning>{{ __('Every account is replaced too, so you will be signed out. Sign in again with your account from the bundle.') }}</flux:text>
            @endif
            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button wire:click="startImport" variant="danger">{{ __('Replace site') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</x-admin.settings-layout>

@script
    <script>
        $wire.interceptRequest(({ onError }) => {
            onError(({ response, preventDefault }) => {
                if (response.status === 419) {
                    preventDefault();
                    window.location.reload();
                }
            });
        });
    </script>
@endscript

@section('header-content')
    <flux:breadcrumbs class="hidden md:flex">
        <flux:breadcrumbs.item href="{{ route('admin.settings-general') }}" wire:navigate>
            {{ __('Settings') }}
        </flux:breadcrumbs.item>
        <flux:breadcrumbs.item> {{ __('Export / Import') }} </flux:breadcrumbs.item>
    </flux:breadcrumbs>
    <flux:dropdown class="md:hidden">
        <flux:navbar.item icon-trailing="chevron-down">{{ __('Export / Import') }}</flux:navbar.item>

        <flux:navmenu>
            <flux:navmenu.item href="{{ route('admin.settings-general') }}" wire:navigate>
                {{ __('Settings') }}</flux:navmenu.item>
        </flux:navmenu>
    </flux:dropdown>
@endsection
