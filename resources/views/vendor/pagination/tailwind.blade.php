@php
    $onFirst = $paginator->onFirstPage();
    $hasMore = $paginator->hasMorePages();
@endphp
@if ($paginator->hasPages())
    <nav role="navigation" aria-label="{{ __('Pagination Navigation') }}" class="kok-pagination">
        <div class="kok-pagination-info" aria-live="polite">
            <p>
                {{ __('Showing') }}
                <span class="kok-pagination-strong">{{ $paginator->firstItem() ?? $paginator->count() }}</span>
                {{ __('to') }}
                <span class="kok-pagination-strong">{{ $paginator->lastItem() ?? $paginator->count() }}</span>
                {{ __('of') }}
                <span class="kok-pagination-strong">{{ $paginator->total() }}</span>
                {{ __('results') }}
            </p>
        </div>

        <div class="kok-pagination-links">
            {{-- Previous Page --}}
            @if ($onFirst)
                <span class="kok-page kok-page-arrow is-disabled" aria-disabled="true" aria-label="{{ __('pagination.previous') }}">
                    <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M12.707 5.293a1 1 0 010 1.414L9.414 10l3.293 3.293a1 1 0 01-1.414 1.414l-4-4a1 1 0 010-1.414l4-4a1 1 0 011.414 0z" clip-rule="evenodd" /></svg>
                </span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="kok-page kok-page-arrow" aria-label="{{ __('pagination.previous') }}">
                    <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M12.707 5.293a1 1 0 010 1.414L9.414 10l3.293 3.293a1 1 0 01-1.414 1.414l-4-4a1 1 0 010-1.414l4-4a1 1 0 011.414 0z" clip-rule="evenodd" /></svg>
                </a>
            @endif

            {{-- Pagination Elements --}}
            @foreach ($elements as $element)
                @if (is_string($element))
                    <span class="kok-page is-ellipsis" aria-disabled="true">{{ $element }}</span>
                @endif

                @if (is_array($element))
                    @foreach ($element as $page => $url)
                        @if ($page == $paginator->currentPage())
                            <span class="kok-page is-active" aria-current="page">{{ $page }}</span>
                        @else
                            <a href="{{ $url }}" class="kok-page" aria-label="{{ __('Go to page :page', ['page' => $page]) }}">{{ $page }}</a>
                        @endif
                    @endforeach
                @endif
            @endforeach

            {{-- Next Page --}}
            @if ($hasMore)
                <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="kok-page kok-page-arrow" aria-label="{{ __('pagination.next') }}">
                    <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M7.293 14.707a1 1 0 010-1.414L10.586 10 7.293 6.707a1 1 0 011.414-1.414l4 4a1 1 0 010 1.414l-4 4a1 1 0 01-1.414 0z" clip-rule="evenodd" /></svg>
                </a>
            @else
                <span class="kok-page kok-page-arrow is-disabled" aria-disabled="true" aria-label="{{ __('pagination.next') }}">
                    <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M7.293 14.707a1 1 0 010-1.414L10.586 10 7.293 6.707a1 1 0 011.414-1.414l4 4a1 1 0 010 1.414l-4 4a1 1 0 01-1.414 0z" clip-rule="evenodd" /></svg>
                </span>
            @endif
        </div>
    </nav>
@endif
