@php
    /** @var \Illuminate\Database\Eloquent\Model $record */
    $recordKey = $tree->getRecordKey($record);
    $children = $record->relationLoaded('children') ? $record->children : collect();
    $hasChildren = (int) ($record->children_count ?? 0) > 0 || $children->isNotEmpty();
    $collapsed = $this->getNodeCollapsedState($record);
    $actions = $tree->getActions();
@endphp

<li class="filament-tree-row dd-item"
    data-id="{{ $recordKey }}"
    wire:key="taxonomy-tree-node-{{ $recordKey }}"
>
    <div wire:loading.remove.delay
        wire:target="{{ implode(',', \SolutionForest\FilamentTree\Components\Tree::LOADING_TARGETS) }}"
        class="dd-handle"
    >
        <button type="button">
            <x-heroicon-m-ellipsis-vertical/>
            <x-heroicon-m-ellipsis-vertical/>
        </button>

        <div class="dd-content dd-nodrag">
            <x-filament-tree::tree.item-display
                :record="$record"
                :title="$title"
                :icon="$icon"
                :description="$description"
            />

            @if ($hasChildren)
                <div class="dd-item-btns">
                    <button
                        type="button"
                        class="{{ $collapsed ? '' : 'hidden' }}"
                        wire:click.stop="toggleNode({{ $recordKey }})"
                        aria-label="Раскрыть"
                    >
                        <x-heroicon-o-chevron-down />
                    </button>
                    <button
                        type="button"
                        class="{{ $collapsed ? 'hidden' : '' }}"
                        wire:click.stop="toggleNode({{ $recordKey }})"
                        aria-label="Свернуть"
                    >
                        <x-heroicon-o-chevron-up />
                    </button>
                </div>
            @endif
        </div>

        @if (count($actions))
            <div class="fi-tree-actions-ctn dd-nodrag ml-auto">
                <x-filament-tree::actions :actions="$actions" :record="$record" />
            </div>
        @endif
    </div>

    @if ($hasChildren)
        @if ($children->isNotEmpty())
            @include('filament.taxonomy-tree.list', [
                'records' => $children,
                'containerKey' => $containerKey,
                'tree' => $tree,
                'collapsed' => $collapsed,
            ])
        @else
            {{-- Пустой список нужен, чтобы CSS пакета показал кнопку
                 раскрытия: .dd-item:not(:has(.dd-list)) скрывает .dd-item-btns. --}}
            <ol class="filament-tree-list dd-list hidden"></ol>
        @endif
    @endif

    <div class="loading-indicator"
         wire:loading.class.remove.delay="hidden"
         wire:target="{{ implode(',', \SolutionForest\FilamentTree\Components\Tree::LOADING_TARGETS) }}"
    ></div>
</li>
