@if ($paginator->hasPages())
    <nav role="navigation" aria-label="ترقيم الصفحات" class="kok-pagination" wire:loading.class="opacity-60">
        <div class="kok-pagination-info" aria-live="polite">
            عرض <span class="kok-pagination-strong">{{ $paginator->firstItem() }}</span>–<span class="kok-pagination-strong">{{ $paginator->lastItem() }}</span>
            من أصل <span class="kok-pagination-strong">{{ $paginator->total() }}</span> نتيجة
        </div>
        <div class="kok-pagination-links" aria-label="صفحات النتائج">
            @if ($paginator->onFirstPage())
                <span class="kok-page kok-page-arrow is-disabled" aria-disabled="true" aria-label="الصفحة السابقة">›</span>
            @else
                <button type="button" class="kok-page kok-page-arrow" wire:click="previousPage('{{ $paginator->getPageName() }}')" wire:loading.attr="disabled" aria-label="الصفحة السابقة">›</button>
            @endif
            @foreach ($elements as $element)
                @if (is_string($element))
                    <span class="kok-page is-ellipsis" aria-hidden="true">{{ $element }}</span>
                @else
                    @foreach ($element as $page => $url)
                        @if ($page == $paginator->currentPage())
                            <span class="kok-page is-active" aria-current="page">{{ $page }}</span>
                        @else
                            <button type="button" class="kok-page" wire:key="paginator-{{ $paginator->getPageName() }}-{{ $page }}" wire:click="gotoPage({{ $page }}, '{{ $paginator->getPageName() }}')" wire:loading.attr="disabled" aria-label="الانتقال إلى الصفحة {{ $page }}">{{ $page }}</button>
                        @endif
                    @endforeach
                @endif
            @endforeach
            @if ($paginator->hasMorePages())
                <button type="button" class="kok-page kok-page-arrow" wire:click="nextPage('{{ $paginator->getPageName() }}')" wire:loading.attr="disabled" aria-label="الصفحة التالية">‹</button>
            @else
                <span class="kok-page kok-page-arrow is-disabled" aria-disabled="true" aria-label="الصفحة التالية">‹</span>
            @endif
        </div>
    </nav>
@endif
