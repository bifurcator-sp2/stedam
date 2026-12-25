@php
    $collapsed = $collapsed ?? false;
@endphp

<ol @class([
    'filament-tree-list',
    'dd-list',
    'hidden' => $collapsed,
])>
    @foreach ($records ?? [] as $record)
        @include('filament.taxonomy-tree.item', [
            'record' => $record,
            'containerKey' => $containerKey,
            'tree' => $tree,
            'title' => $this->getTreeRecordTitle($record),
            'icon' => $this->getTreeRecordIcon($record),
            'description' => $this->getTreeRecordDescription($record),
        ])
    @endforeach
</ol>
