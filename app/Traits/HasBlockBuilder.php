<?php

declare(strict_types=1);

namespace App\Traits;

use App\Enums\BlockType;
use App\Models\Page;
use App\Models\Record;
use App\Services\BlockSources;
use Flux\Flux;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;

trait HasBlockBuilder
{
    /**
     * @var array<int|string, array{id: string, type: string, position: int, content: array<string, mixed>}>
     */
    public array $blocks = [];

    /**
     * @var array<string, array{block: array{id: string, type: string, position: int, content: array<string, mixed>}, index: int}>
     */
    #[Locked]
    public array $removedBlocks = [];

    public ?int $insertPosition = null;

    /**
     * @var list<string>
     */
    public array $openAfterSave = [];

    #[Locked]
    public string $loadedVersion = '';

    public bool $changedElsewhere = false;

    abstract protected function contentModel(): Page|Record;

    #[On('assistant-finished')]
    public function checkForChanges(): void
    {
        $this->changedElsewhere = $this->changedSinceLoaded();
    }

    public function updated(string $name): void
    {
        if (preg_match('/^blocks\.[^.]+\.content\.(ctaPrimary|ctaSecondary)\.link\.type$/', $name) === 1) {
            $path = Str::after($name, 'blocks.');
            data_set($this->blocks, Str::beforeLast($path, '.type').'.value', '');
        }

    }

    public function openBlockPicker(?int $position = null): void
    {
        $this->insertPosition = $position;

        Flux::modal('block-picker')->show();

        $this->dispatch('block-picker-opened');
    }

    public function addBlock(string $type): void
    {
        $blockType = BlockType::tryFrom($type);

        if ($blockType === null) {
            return;
        }

        $id = 'new-'.Str::uuid()->toString();
        $content = $blockType->defaultContent();

        $blocks = array_values($this->blocks);
        $position = $this->insertPosition ?? count($blocks);

        array_splice($blocks, $position, 0, [[
            'id' => $id,
            'type' => $blockType->value,
            'position' => $position,
            'content' => $content,
        ]]);

        $this->blocks = collect($blocks)
            ->mapWithKeys(fn (array $block, int $index): array => [
                $block['id'] => array_merge($block, ['position' => $index]),
            ])
            ->all();

        $this->insertPosition = null;

        Flux::modal('block-picker')->close();

        if (($firstItemId = data_get($content, 'items.0.id')) !== null) {
            $this->dispatch('open-block-item', id: $firstItemId);
        }
    }

    #[On('block-item-media-updated')]
    public function syncBlockItemMedia(string $blockId, string $itemId, string $field, mixed $value): void
    {
        if (! isset($this->blocks[$blockId]['content']['items'])) {
            return;
        }

        foreach ($this->blocks[$blockId]['content']['items'] as $index => $item) {
            if (($item['id'] ?? null) === $itemId) {
                $this->blocks[$blockId]['content']['items'][$index][$field] = $value;

                return;
            }
        }
    }

    /**
     * @param  array<int, int|string>  $value
     */
    #[On('block-records-updated')]
    public function syncBlockRecords(string $blockId, array $value): void
    {
        if (! isset($this->blocks[$blockId])) {
            return;
        }

        $ids = [];

        foreach ($value as $id) {
            $id = (string) $id;

            if (! in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        $this->blocks[$blockId]['content']['recordIds'] = $ids;
    }

    public function addContactBuiltin(string $id, string $key): void
    {
        if (! isset($this->blocks[$id]) || ! in_array($key, ['name', 'email', 'phone', 'subject', 'message'], true)) {
            return;
        }

        $order = $this->blocks[$id]['content']['fieldOrder'] ?? [];

        if (in_array($key, $order, true)) {
            return;
        }

        $order[] = $key;
        $this->blocks[$id]['content']['fieldOrder'] = $order;

        $this->blocks[$id]['content']['fields'][$key] ??= ['required' => false, 'label' => [], 'placeholder' => [], 'column' => 'left'];
    }

    public function addContactField(string $id): void
    {
        if (! isset($this->blocks[$id])) {
            return;
        }

        $fieldId = (string) Str::uuid();

        $this->blocks[$id]['content']['customFields'][] = [
            'id' => $fieldId,
            'label' => [],
            'type' => 'text',
            'required' => false,
            'options' => '',
            'column' => 'left',
        ];

        $this->blocks[$id]['content']['fieldOrder'][] = $fieldId;
        $this->dispatch('open-block-item', id: $fieldId);
    }

    public function removeContactField(string $id, string $token): void
    {
        if (! isset($this->blocks[$id])) {
            return;
        }

        $this->blocks[$id]['content']['fieldOrder'] = array_values(array_filter(
            $this->blocks[$id]['content']['fieldOrder'] ?? [],
            fn (string $orderToken): bool => $orderToken !== $token,
        ));

        $this->blocks[$id]['content']['customFields'] = array_values(array_filter(
            $this->blocks[$id]['content']['customFields'] ?? [],
            fn (array $field): bool => ($field['id'] ?? null) !== $token,
        ));
    }

    #[Renderless]
    public function reorderContactFields(string $itemId, int $position): void
    {
        $parts = explode('::', $itemId, 2);

        if (count($parts) !== 2) {
            return;
        }

        [$blockId, $token] = $parts;
        $order = $this->blocks[$blockId]['content']['fieldOrder'] ?? null;

        if (! is_array($order)) {
            return;
        }

        $from = array_search($token, $order, true);

        if ($from === false) {
            return;
        }

        array_splice($order, $from, 1);
        array_splice($order, $position, 0, [$token]);

        $this->blocks[$blockId]['content']['fieldOrder'] = array_values($order);
    }

    public function reorderBlocks(string $id, int $position): void
    {
        $ids = array_map(strval(...), array_keys($this->blocks));

        $from = array_search($id, $ids, true);

        if ($from === false) {
            return;
        }

        array_splice($ids, $from, 1);
        array_splice($ids, $position, 0, [$id]);

        $this->blocks = collect($ids)
            ->mapWithKeys(fn (string $blockId, int $index): array => [
                $blockId => array_merge($this->blocks[$blockId], ['position' => $index]),
            ])
            ->all();
    }

    #[On('block-source-selected')]
    public function addBlockFromSource(int $blockId): void
    {
        $source = resolve(BlockSources::class)->copyable($blockId);

        if ($source === null) {
            return;
        }

        $blocks = array_values($this->blocks);
        $position = min($this->insertPosition ?? count($blocks), count($blocks));

        $copy = $this->withBlockDefaults([[
            'id' => 'new-'.Str::uuid()->toString(),
            'type' => $source->type->value,
            'position' => $position,
            'content' => $this->duplicatedContent($source->content ?? []),
        ]]);

        array_splice($blocks, $position, 0, $copy);

        $this->blocks = collect($blocks)
            ->mapWithKeys(fn (array $block, int $index): array => [
                $block['id'] => array_merge($block, ['position' => $index]),
            ])
            ->all();

        $this->insertPosition = null;

        Flux::modal('block-picker')->close();
    }

    public function duplicateBlock(string $id): void
    {
        if (! isset($this->blocks[$id])) {
            return;
        }

        $blocks = array_values($this->blocks);
        $position = 0;

        foreach ($blocks as $index => $block) {
            if ((string) $block['id'] === $id) {
                $position = $index;

                break;
            }
        }

        $source = $blocks[$position];

        array_splice($blocks, $position + 1, 0, [[
            'id' => 'new-'.Str::uuid()->toString(),
            'type' => $source['type'],
            'position' => $position + 1,
            'content' => $this->duplicatedContent($source['content']),
        ]]);

        $this->blocks = collect($blocks)
            ->mapWithKeys(fn (array $block, int $index): array => [
                $block['id'] => array_merge($block, ['position' => $index]),
            ])
            ->all();
    }

    public function removeBlock(string $id): void
    {
        $blocks = array_values($this->blocks);
        $index = array_search($id, array_map(fn (array $block): string => (string) $block['id'], $blocks), true);

        if ($index === false) {
            return;
        }

        $removed = $blocks[$index];
        $this->removedBlocks[$id] = ['block' => $removed, 'index' => $index];

        array_splice($blocks, $index, 1);
        $this->blocks = $this->renumberedBlocks($blocks);

        Flux::toast(
            __(':name removed.', ['name' => BlockType::tryFrom($removed['type'])?->label() ?? __('Block')]),
            action: ['label' => __('Undo'), 'event' => 'undo-remove-block', 'params' => ['id' => $id]],
        );
    }

    #[On('undo-remove-block')]
    public function undoRemoveBlock(string $id): void
    {
        $removed = $this->removedBlocks[$id] ?? null;

        if ($removed === null) {
            return;
        }

        unset($this->removedBlocks[$id]);

        $blocks = array_values($this->blocks);
        array_splice($blocks, min($removed['index'], count($blocks)), 0, [$removed['block']]);
        $this->blocks = $this->renumberedBlocks($blocks);
    }

    public function addBlockItem(string $id): void
    {
        $item = BlockType::tryFrom($this->blocks[$id]['type'] ?? '')?->defaultItem();

        if ($item === null) {
            return;
        }

        $maxItems = BlockType::from($this->blocks[$id]['type'])->maxItems();

        if ($maxItems !== null && count($this->blocks[$id]['content']['items'] ?? []) >= $maxItems) {
            return;
        }

        $this->blocks[$id]['content']['items'][] = $item;
        $this->dispatch('open-block-item', id: $item['id']);
    }

    public function removeBlockItem(string $id, int $index): void
    {
        if (! isset($this->blocks[$id]['content']['items'][$index])) {
            return;
        }

        unset($this->blocks[$id]['content']['items'][$index]);

        $this->blocks[$id]['content']['items'] = array_values($this->blocks[$id]['content']['items']);
    }

    #[Renderless]
    public function reorderBlockItems(string $itemId, int $position): void
    {
        foreach ($this->blocks as $blockId => $block) {
            $items = $block['content']['items'] ?? null;

            if (! is_array($items)) {
                continue;
            }

            $from = collect($items)->search(fn (array $item): bool => ($item['id'] ?? null) === $itemId);

            if ($from === false) {
                continue;
            }

            $moved = $items[$from];
            array_splice($items, $from, 1);
            array_splice($items, $position, 0, [$moved]);

            $this->blocks[$blockId]['content']['items'] = array_values($items);

            return;
        }
    }

    /**
     * @param  array<int|string, array{id: string, type: string, position: int, content: array<string, mixed>}>  $blocks
     * @return array<int|string, array{id: string, type: string, position: int, content: array<string, mixed>}>
     */
    protected function withBlockDefaults(array $blocks): array
    {
        return collect($blocks)
            ->map(function (array $block): array {
                $type = BlockType::tryFrom($block['type']);

                if ($type !== null) {
                    $block['content'] = array_replace_recursive($type->defaultContent(), $block['content']);
                }

                if (is_array($block['content']['items'] ?? null)) {
                    $block['content']['items'] = array_map(function (array $item): array {
                        if (empty($item['id'])) {
                            $item['id'] = (string) Str::uuid();
                        }

                        return $item;
                    }, $block['content']['items']);
                }

                return $block;
            })
            ->all();
    }

    protected function rememberLoadedVersion(): void
    {
        $this->loadedVersion = $this->contentVersion();
        $this->changedElsewhere = false;
    }

    protected function stopIfChangedElsewhere(): bool
    {
        if (! $this->changedSinceLoaded()) {
            return false;
        }

        $this->changedElsewhere = true;
        Flux::modal('content-changed')->show();

        return true;
    }

    protected function reloadSavedBlocks(Page|Record $model): void
    {
        $this->removedBlocks = [];
        $before = array_values($this->blocks);
        $this->blocks = $this->withBlockDefaults($model->refresh()->getBlocksArray());

        $this->openAfterSave = collect(array_values($this->blocks))
            ->reject(fn (array $block, int $position): bool => is_numeric($before[$position]['id'] ?? null))
            ->map(fn (array $block): string => $block['id'])
            ->values()
            ->all();
    }

    protected function normalizeBlockAnchors(): void
    {
        $seen = [];

        foreach ($this->blocks as $id => $block) {
            if (BlockType::tryFrom($block['type'])?->hasAnchor() !== true) {
                continue;
            }

            $anchor = Str::slug((string) data_get($block, 'content.anchor', ''));

            if ($anchor !== '' && in_array($anchor, $seen, true)) {
                $suffix = 2;

                while (in_array("{$anchor}-{$suffix}", $seen, true)) {
                    $suffix++;
                }

                $anchor = "{$anchor}-{$suffix}";
            }

            if ($anchor !== '') {
                $seen[] = $anchor;
            }

            $this->blocks[$id]['content']['anchor'] = $anchor;
        }
    }

    /**
     * @param  list<array{id: string, type: string, position: int, content: array<string, mixed>}>  $blocks
     * @return array<string, array{id: string, type: string, position: int, content: array<string, mixed>}>
     */
    private function renumberedBlocks(array $blocks): array
    {
        $renumbered = [];

        foreach ($blocks as $index => $block) {
            $renumbered[$block['id']] = array_merge($block, ['position' => $index]);
        }

        return $renumbered;
    }

    private function changedSinceLoaded(): bool
    {
        return $this->contentVersion() !== $this->loadedVersion;
    }

    private function contentVersion(): string
    {
        $model = $this->contentModel();

        return hash('xxh128', (string) json_encode([
            Arr::except((array) $model->newQuery()->whereKey($model->getKey())->toBase()->first(), ['stock', 'updated_at']),
            $model->blocks()->orderBy('id')->toBase()->get(['id', 'type', 'content']),
            $model->translations()->toBase()->get(['key', 'locale', 'body']),
        ]));
    }

    /**
     * @param  array<array-key, mixed>  $content
     * @return array<array-key, mixed>
     */
    private function duplicatedContent(array $content): array
    {
        $replacements = [];

        return $this->withRemappedReferences($this->withFreshItemIds($content, $replacements), $replacements);
    }

    /**
     * @param  array<array-key, mixed>  $content
     * @param  array<string, string>  $replacements
     * @return array<array-key, mixed>
     */
    private function withFreshItemIds(array $content, array &$replacements): array
    {
        $fresh = [];

        foreach ($content as $key => $value) {
            if (! is_array($value)) {
                $fresh[$key] = $value;

                continue;
            }

            if (is_string($value['id'] ?? null)) {
                $replacements[$value['id']] = (string) Str::uuid();
                $value['id'] = $replacements[$value['id']];
            }

            $fresh[$key] = $this->withFreshItemIds($value, $replacements);
        }

        return $fresh;
    }

    /**
     * @param  array<array-key, mixed>  $content
     * @param  array<string, string>  $replacements
     * @return array<array-key, mixed>
     */
    private function withRemappedReferences(array $content, array $replacements): array
    {
        $remapped = [];

        foreach ($content as $key => $value) {
            $remapped[$key] = match (true) {
                is_array($value) => $this->withRemappedReferences($value, $replacements),
                is_string($value) => $replacements[$value] ?? $value,
                default => $value,
            };
        }

        return $remapped;
    }
}
