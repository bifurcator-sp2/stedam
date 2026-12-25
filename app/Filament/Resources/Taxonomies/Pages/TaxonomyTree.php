<?php

namespace App\Filament\Resources\Taxonomies\Pages;

use App\Infrastructure\Blocks\TestGenerator\Support\GeneratorOptions;
use App\Filament\Resources\Taxonomies\TaxonomyResource;
use App\Models\Taxonomy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;
use SolutionForest\FilamentTree\Actions\DeleteAction;
use SolutionForest\FilamentTree\Actions\EditAction;
use SolutionForest\FilamentTree\Components\Tree;
use SolutionForest\FilamentTree\Resources\Pages\TreePage;

class TaxonomyTree extends TreePage
{
    protected static string $resource = TaxonomyResource::class;

    protected static int $maxDepth = 10;

    public ?int $rootId = null;

    /**
     * ID узлов, чьи непосредственные дети уже загружены в дерево.
     *
     * Заполняется лениво: при открытии страницы — только корень (первый
     * уровень потомков), дальше — при раскрытии конкретного узла.
     *
     * @var list<int>
     */
    public array $loadedParentIds = [];

    /**
     * ID развёрнутых узлов (их список детей показывается).
     *
     * @var list<int>
     */
    public array $expandedNodeIds = [];

    public function mount(int $root): void
    {
        abort_unless(
            Taxonomy::where('id', $root)->where('parent_id', -1)->exists(),
            404
        );

        $this->rootId = $root;

        // На открытии страницы показываем корень и первый уровень потомков.
        // Остальные ветки догружаются при раскрытии конкретного узла.
        $this->loadedParentIds = [$root];
        $this->expandedNodeIds = [$root];
    }

    protected function makeTree(): Tree
    {
        // Свой view нужен для ленивой загрузки: пакетный item.blade.php
        // рендерит детей только из предзагруженной связи children.
        return parent::makeTree()->view('filament.taxonomy-tree.tree');
    }

    // ────────────────────────────────────────────────────────────────────
    // ЛЕНИВАЯ ЗАГРУЗКА
    // ────────────────────────────────────────────────────────────────────
    //
    // Загружаем не всё поддерево, а только корень + детей тех узлов, которые
    // уже раскрывались. При открытии страницы это корень и один первый
    // уровень потомков. При раскрытии узла в $loadedParentIds добавляется
    // его ID — следующий запрос забирает только его непосредственных детей.

    protected function getTreeQuery(): Builder
    {
        if ($this->rootId === null) {
            return Taxonomy::query()->whereRaw('1 = 0');
        }

        $parentIds = array_values(array_unique([
            (int) $this->rootId,
            ...array_map('intval', $this->loadedParentIds),
        ]));

        return Taxonomy::query()
            ->withCount('children')
            ->with(['translations'])
            ->where(function (Builder $query) use ($parentIds): void {
                $query->where('id', $this->rootId)
                    ->orWhereIn('parent_id', $parentIds);
            })
            ->orderBy('order')
            ->orderBy('id');
    }

    /**
     * Пакет по умолчанию добавляет with('children') ко всем записям — это
     * загрузило бы детей всех узлов сразу и убило ленивость. Дети берутся
     * из уже загруженного набора записей в getRecords().
     */
    protected function getWithRelationQuery(): Builder
    {
        return $this->getTreeQuery();
    }

    /**
     * Собирает из плоского набора записей связи children для уже загруженных
     * родителей. Не загруженные узлы получают пустую коллекцию — это важно
     * для item.blade.php: там по relationLoaded/children_count решается,
     * рисовать ли кнопку раскрытия и список детей.
     */
    #[On('refreshTree')]
    public function getRecords(): ?Collection
    {
        $records = parent::getRecords();

        if ($records === null) {
            return null;
        }

        $childrenByParent = $records->groupBy('parent_id');

        foreach ($records as $record) {
            $record->setRelation(
                'children',
                $childrenByParent->get($record->getKey(), new Collection()),
            );
        }

        return $records;
    }

    /**
     * Действия edit/delete должны находить запись даже вне текущего
     * загруженного окна — иначе открытие модалки формы может ломаться.
     */
    protected function resolveTreeRecord(?string $key): ?Model
    {
        if ($key === null) {
            return null;
        }

        return Taxonomy::query()->find($key);
    }

    public function getNodeCollapsedState(?Model $record = null): bool
    {
        if ($record === null) {
            return true;
        }

        return ! in_array((int) $record->getKey(), $this->expandedNodeIds, true);
    }

    /**
     * Раскрыть/свернуть узел. При первом раскрытии подгружает только его
     * непосредственных детей; повторное раскрытие уже загруженных детей
     * дополнительных запросов не делает.
     */
    public function toggleNode(int $id): void
    {
        if ($this->rootId === null) {
            return;
        }

        $node = Taxonomy::query()->find($id);

        if ($node === null) {
            return;
        }

        // Не даём раскрыть узел, который не относится к загруженному окну
        // (защита от манипуляции публичным состоянием Livewire).
        if ($id !== (int) $this->rootId
            && ! in_array((int) $node->parent_id, $this->loadedParentIds, true)
        ) {
            return;
        }

        if (in_array($id, $this->expandedNodeIds, true)) {
            $this->expandedNodeIds = array_values(array_diff($this->expandedNodeIds, [$id]));
        } else {
            if (! in_array($id, $this->loadedParentIds, true)) {
                $this->loadedParentIds[] = $id;
            }

            if (! in_array($id, $this->expandedNodeIds, true)) {
                $this->expandedNodeIds[] = $id;
            }
        }

        // Сбрасываем кеш набора записей, чтобы следующий рендер перезапросил
        // детей только что раскрытого узла.
        $this->records = null;
    }

    // ────────────────────────────────────────────────────────────────────
    // МЕТКИ РЕЗОЛВЕРОВ
    // ────────────────────────────────────────────────────────────────────
    //
    // Пакет рендерит заголовок узла через свой blade — точечно
    // переопределить формат в этом файле нельзя без override view пакета.
    //
    // Что делаем: добавляем резолвер в breadcrumb страницы. Это даёт
    // контекст «в какой ветке нахожусь», но не показывает резолверы
    // соседних узлов.
    //
    // ВАЖНО: метод должен быть public — в Filament Page он public.

    public function getBreadcrumbs(): array
    {
        $breadcrumbs = parent::getBreadcrumbs();

        if ($this->rootId !== null) {
            $root = Taxonomy::find($this->rootId);
            if ($root !== null) {
                $resolver = $this->resolveForNode($root);
                if ($resolver !== null) {
                    $label = app(GeneratorOptions::class)->labels()[$resolver] ?? $resolver;
                    $breadcrumbs[] = $label;
                }
            }
        }

        return $breadcrumbs;
    }

    /**
     * Резолвер для узла: свой, иначе — унаследованный от ближайшего предка.
     * Кешируется на время запроса.
     */
    private function resolveForNode(Taxonomy $node): ?string
    {
        /** @var array<int, string|null> $cache */
        static $cache = [];

        if (array_key_exists($node->id, $cache)) {
            return $cache[$node->id];
        }

        if (is_string($node->test_resolver) && $node->test_resolver !== '') {
            return $cache[$node->id] = $node->test_resolver;
        }

        $current = $node->parent_id;
        $guard   = 0;

        while ($current !== null && $current >= 0 && $guard++ < 64) {
            $parent = Taxonomy::find($current);
            if ($parent === null) {
                break;
            }
            if (is_string($parent->test_resolver) && $parent->test_resolver !== '') {
                return $cache[$node->id] = $parent->test_resolver;
            }
            $current = $parent->parent_id;
        }

        return $cache[$node->id] = null;
    }

    // ────────────────────────────────────────────────────────────────────
    // ДЕЙСТВИЯ (без изменений)
    // ────────────────────────────────────────────────────────────────────

    protected function getTreeActions(): array
    {
        $actions = parent::getTreeActions();

        foreach ($actions as $action) {
            if (in_array($action->getName(), ['edit', 'delete'], true)) {
                $action->authorize(fn (?Model $record = null) => $record !== null);
            }
        }

        return $actions;
    }

    protected function configureEditAction(EditAction $action): EditAction
    {
        return parent::configureEditAction($action)
            ->authorize(fn (?Model $record = null) => $record !== null);
    }

    protected function configureDeleteAction(DeleteAction $action): DeleteAction
    {
        return parent::configureDeleteAction($action)
            ->authorize(fn (?Model $record = null) => $record !== null);
    }
}
