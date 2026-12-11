{{-- Previous / next links for a simplePaginate() result: @include('admin.partials.pager', ['rows' => $rows]) --}}
<div class="pager">
    <span>@if ($rows->previousPageUrl())<a href="{{ $rows->previousPageUrl() }}">← Newer</a>@endif</span>
    <span class="muted small">Page {{ $rows->currentPage() }}</span>
    <span>@if ($rows->hasMorePages())<a href="{{ $rows->nextPageUrl() }}">Older →</a>@endif</span>
</div>
