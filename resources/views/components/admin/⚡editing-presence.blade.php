<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

return new class extends Component
{
    private const array ROUTES = ['admin.pages-edit', 'admin.records-edit', 'admin.users-edit', 'admin.categories-edit'];

    private const int FRESH_SECONDS = 45;

    #[Locked]
    public string $channel = '';

    public function mount(): void
    {
        $this->channel = $this->channel ?: $this->currentEditScreen();
        $this->beat();
    }

    public function beat(): void
    {
        $entries = $this->entries();
        $entries[(int) auth()->id()] = now()->getTimestamp();

        $this->store($entries);
    }

    public function leave(): void
    {
        $entries = $this->entries();
        unset($entries[(int) auth()->id()]);

        $this->store($entries);
    }

    /**
     * @return Collection<int, User>
     */
    #[Computed]
    public function others(): Collection
    {
        $ids = array_keys(array_diff_key($this->entries(), [(int) auth()->id() => true]));

        return User::query()->visibleToViewer()->whereKey($ids)->orderBy('name')->get();
    }

    private function currentEditScreen(): string
    {
        $route = request()->route();

        if ($route === null || ! in_array($route->getName(), self::ROUTES, true)) {
            return '';
        }

        $parameters = $route->parameters();
        $subject = end($parameters);

        return 'presence:'.$route->getName().':'.($subject instanceof Model ? $subject->getKey() : $subject);
    }

    /**
     * @return array<int, int>
     */
    private function entries(): array
    {
        /** @var array<int, int> $entries */
        $entries = $this->channel === '' ? [] : Cache::get($this->channel, []);
        $cutoff = now()->getTimestamp() - self::FRESH_SECONDS;

        return array_filter($entries, fn (int $seenAt): bool => $seenAt >= $cutoff);
    }

    /**
     * @param  array<int, int>  $entries
     */
    private function store(array $entries): void
    {
        if ($this->channel !== '') {
            Cache::put($this->channel, $entries, now()->addSeconds(90));
        }
    }
};
?>

<div
    class="me-3 flex items-center"
    @if ($channel !== '')
        wire:poll.20s.visible="beat"
        x-on:livewire:navigating.window="$wire.leave()"
        x-on:pagehide.window="$wire.leave()"
        data-editing-presence
    @endif
>
    @if ($this->others->isNotEmpty())
        <div
            class="flex items-center gap-1"
            role="group"
            aria-label="{{
                $this->others->count() === 1
                ? __(':name is also editing', ['name' => $this->others->first()->name])
                : __(':count others are also editing', ['count' => $this->others->count()])
            }}"
        >
            @foreach ($this->others->take(3) as $other)
                <flux:avatar
                    size="xs"
                    circle
                    :src="$other->photo_url"
                    :initials="$other->initials"
                    :alt="$other->name"
                    :tooltip="__(':name is also editing', ['name' => $other->name])"
                    wire:key="editor-{{ $other->id }}"
                />
            @endforeach

            @if ($this->others->count() > 3)
                <flux:avatar
                    size="xs"
                    circle
                    :initials="'+'.($this->others->count() - 3)"
                    :tooltip="$this->others->skip(3)->pluck('name')->join(', ')"
                />
            @endif
        </div>
    @endif
</div>
