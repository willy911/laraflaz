import { router, usePage } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, ChevronsLeft, ChevronsRight } from 'lucide-react';
import { useRef, useState } from 'react';

import { cn, formatInteger } from '../../lib/utils.js';
import { useApplyLiveProps } from '../live-props.jsx';
import { Button } from '../ui/button.jsx';

const VERSION_RELOAD_KEY = 'flazpedia.live-pagination.version-reload';

/**
 * Versi aset Inertia untuk header `X-Inertia-Version`. Utamakan dari
 * `usePage().version`; bila tidak ada, fallback ke JSON `data-page` di DOM.
 */
function resolveInertiaVersion(pageVersion) {
    if (pageVersion !== undefined && pageVersion !== null && String(pageVersion) !== '') {
        return String(pageVersion);
    }

    try {
        const raw = document.getElementById('app')?.dataset?.page;

        if (!raw) {
            return '';
        }

        const parsed = JSON.parse(raw);
        const version = parsed?.version;

        return version !== undefined && version !== null ? String(version) : '';
    } catch {
        return '';
    }
}

function readPageFromUrl(url) {
    if (typeof url !== 'string' || url === '') {
        return null;
    }

    const queryIndex = url.indexOf('?');

    if (queryIndex === -1) {
        return null;
    }

    try {
        const search = url.slice(queryIndex + 1).split('#')[0];
        const raw = new URLSearchParams(search).get('page');

        if (raw === null || raw === '') {
            return null;
        }

        const page = Number.parseInt(raw, 10);

        return Number.isFinite(page) && page > 0 ? page : null;
    } catch {
        return null;
    }
}

function isPreviousLinkLabel(label) {
    const rawLabel = String(label ?? '');

    return (
        /prev/i.test(rawLabel) ||
        /sebelumnya/i.test(rawLabel) ||
        rawLabel.includes('&laquo;') ||
        rawLabel.includes('«')
    );
}

function isNextLinkLabel(label) {
    const rawLabel = String(label ?? '');

    return (
        /next/i.test(rawLabel) ||
        /berikutnya/i.test(rawLabel) ||
        /selanjutnya/i.test(rawLabel) ||
        rawLabel.includes('&raquo;') ||
        rawLabel.includes('»')
    );
}

function resolvePageNumber(link, { isPrevious = false, isNext = false, currentPage = 1 } = {}) {
    const fromUrl = readPageFromUrl(link?.url);

    if (fromUrl !== null) {
        return fromUrl;
    }

    const label = String(link?.label ?? '')
        .replace(/<[^>]*>/g, '')
        .trim();

    if (/^\d+$/.test(label)) {
        const page = Number.parseInt(label, 10);

        if (Number.isFinite(page) && page > 0) {
            return page;
        }
    }

    const current = Number.parseInt(String(currentPage ?? 1), 10) || 1;

    if (isPrevious && current > 1) {
        return current - 1;
    }

    if (isNext) {
        return current + 1;
    }

    return null;
}

function buildPageNumbers(pageCount, currentPage) {
    if (pageCount <= 7) {
        return Array.from({ length: pageCount }, (_, index) => index + 1);
    }

    const pages = [1];
    const start = Math.max(2, currentPage - 1);
    const end = Math.min(pageCount - 1, currentPage + 1);

    if (start > 2) {
        pages.push('...');
    }

    for (let page = start; page <= end; page += 1) {
        pages.push(page);
    }

    if (end < pageCount - 1) {
        pages.push('...');
    }

    pages.push(pageCount);

    return pages;
}

export function DataTablePagination({ table, tableData, serverPaginated, onPageChange, onLoadingChange }) {
    const page = usePage();
    const applyLiveProps = useApplyLiveProps();
    const [pageLoading, setPageLoading] = useState(false);
    const loadingRef = useRef(false);
    const reloadAttemptedRef = useRef(false);
    const pageVersionRef = useRef(page?.version);

    pageVersionRef.current = page?.version;

    const goToPage = async (linkUrl) => {
        if (typeof linkUrl !== 'string' || linkUrl === '' || loadingRef.current) {
            return;
        }

        if (typeof applyLiveProps !== 'function') {
            router.get(
                linkUrl,
                {},
                {
                    preserveState: true,
                    preserveScroll: true,
                    preserveUrl: true,
                    replace: true,
                },
            );

            return;
        }

        const version = resolveInertiaVersion(pageVersionRef.current);
        const headers = {
            Accept: 'text/html, application/xhtml+xml',
            'X-Inertia': 'true',
            'X-Inertia-Version': version,
            'X-Requested-With': 'XMLHttpRequest',
        };

        loadingRef.current = true;
        setPageLoading(true);
        onLoadingChange?.(true);

        try {
            const response = await fetch(linkUrl, {
                method: 'GET',
                headers,
                credentials: 'same-origin',
            });

            if (response.status === 409) {
                // Versi aset berubah: Inertia meminta reload penuh; lakukan sekali saja.
                if (!reloadAttemptedRef.current) {
                    reloadAttemptedRef.current = true;

                    let alreadyTried = false;

                    try {
                        const stored = window.sessionStorage.getItem(VERSION_RELOAD_KEY);

                        if (stored !== null && stored === version) {
                            alreadyTried = true;
                        } else {
                            window.sessionStorage.setItem(VERSION_RELOAD_KEY, version);
                        }
                    } catch {
                        // sessionStorage tidak tersedia: cukup guard per-mount.
                    }

                    if (!alreadyTried) {
                        window.location.reload();
                    }
                }

                return;
            }

            if (!response.ok) {
                return;
            }

            let data = null;

            try {
                data = await response.json();
            } catch {
                return;
            }

            if (!data || typeof data !== 'object' || !data.props || typeof data.props !== 'object') {
                return;
            }

            applyLiveProps(data.props);
            reloadAttemptedRef.current = false;
        } catch {
            // Gagal jaringan: biarkan data lama tanpa crash.
        } finally {
            loadingRef.current = false;
            setPageLoading(false);
            onLoadingChange?.(false);
        }
    };

    const selectedCount = Object.keys(table.getState().rowSelection ?? {}).length;
    const isServer =
        serverPaginated !== undefined
            ? Boolean(serverPaginated)
            : Boolean(
                  tableData &&
                      !Array.isArray(tableData) &&
                      (Array.isArray(tableData.links) || tableData.current_page !== undefined),
              );

    if (isServer) {
        const from = tableData?.from;
        const to = tableData?.to;
        const total = tableData?.total ?? table.getRowCount?.() ?? 0;
        const hasFromTo = from !== null && from !== undefined && to !== null && to !== undefined;
        const infoText = hasFromTo
            ? `Menampilkan ${formatInteger(from)} sampai ${formatInteger(to)} dari ${formatInteger(total)} data`
            : `Total ${formatInteger(total)} data`;
        const links = Array.isArray(tableData?.links) ? tableData.links : [];
        const hasPageChangeHandler = typeof onPageChange === 'function';
        const currentPage = Number.parseInt(String(tableData?.current_page ?? 1), 10) || 1;

        const renderLinkContent = (link) => {
            const rawLabel = String(link?.label ?? '');
            const isPrevious = isPreviousLinkLabel(rawLabel);
            const isNext = isNextLinkLabel(rawLabel);

            if (isPrevious) {
                return <ChevronLeft className="h-4 w-4" />;
            }

            if (isNext) {
                return <ChevronRight className="h-4 w-4" />;
            }

            return <span>{rawLabel.trim()}</span>;
        };

        return (
            <div className="flex w-full min-w-0 max-w-full flex-col items-center justify-between gap-2 sm:flex-row">
                <div className="text-muted-foreground w-full min-w-0 flex-1 text-center text-sm break-words sm:w-auto sm:text-left">
                    {infoText}
                    {selectedCount > 0 && <> {selectedCount} baris dipilih</>}
                </div>

                {links.length > 0 && (
                    <div
                        className="flex min-w-0 max-w-full flex-wrap items-center justify-center gap-1.5 sm:justify-end"
                        aria-busy={pageLoading}
                    >
                        {links.map((link, index) => {
                            const rawLabel = String(link?.label ?? '');
                            const isDots =
                                rawLabel.includes('...') ||
                                rawLabel.includes('hellip') ||
                                rawLabel.trim() === '…';

                            if (isDots) {
                                return (
                                    <span key={`dots-${index}`} className="shrink-0 px-1.5 text-sm">
                                        ...
                                    </span>
                                );
                            }

                            const isPrevious = isPreviousLinkLabel(rawLabel);
                            const isNext = isNextLinkLabel(rawLabel);
                            const isDisabled = Boolean(link?.active) || !link?.url;
                            const labelText = isPrevious
                                ? 'Halaman sebelumnya'
                                : isNext
                                  ? 'Halaman berikutnya'
                                  : `Halaman ${rawLabel.trim()}`;

                            const buttonClass = cn('h-8 w-8 shrink-0 p-0');

                            if (isDisabled) {
                                return (
                                    <Button
                                        key={index}
                                        variant={link?.active ? 'default' : 'outline'}
                                        size="sm"
                                        className={buttonClass}
                                        disabled
                                        aria-label={labelText}
                                        aria-current={link?.active ? 'page' : undefined}
                                    >
                                        {renderLinkContent(link)}
                                    </Button>
                                );
                            }

                            if (hasPageChangeHandler) {
                                const pageNumber = resolvePageNumber(link, {
                                    isPrevious,
                                    isNext,
                                    currentPage,
                                });

                                if (pageNumber === null) {
                                    return (
                                        <Button
                                            key={index}
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            className={buttonClass}
                                            disabled
                                            aria-label={labelText}
                                        >
                                            {renderLinkContent(link)}
                                        </Button>
                                    );
                                }

                                return (
                                    <Button
                                        key={index}
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        className={buttonClass}
                                        onClick={() => onPageChange(pageNumber)}
                                        aria-label={labelText}
                                    >
                                        {renderLinkContent(link)}
                                    </Button>
                                );
                            }

                            return (
                                <Button
                                    key={index}
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    className={buttonClass}
                                    onClick={() => goToPage(link.url)}
                                    disabled={pageLoading}
                                    aria-label={labelText}
                                >
                                    {renderLinkContent(link)}
                                </Button>
                            );
                        })}
                    </div>
                )}
            </div>
        );
    }

    // Client-side pagination
    const filteredRows = table.getFilteredRowModel?.().rows;
    const total = Array.isArray(filteredRows) ? filteredRows.length : table.getRowModel().rows.length;
    const pageIndex = table.getState().pagination?.pageIndex ?? 0;
    const pageSize = table.getState().pagination?.pageSize ?? 10;
    const from = total === 0 ? 0 : pageIndex * pageSize + 1;
    const to = Math.min((pageIndex + 1) * pageSize, total);
    const pageCount = Math.max(0, table.getPageCount?.() ?? 0);
    const pageNumbers = pageCount > 0 ? buildPageNumbers(pageCount, pageIndex + 1) : [];

    return (
        <div className="flex w-full min-w-0 max-w-full flex-col items-center justify-between gap-2 sm:flex-row">
            <div className="text-muted-foreground w-full min-w-0 flex-1 text-center text-sm break-words sm:w-auto sm:text-left">
                Menampilkan {formatInteger(from)} sampai {formatInteger(to)} dari {formatInteger(total)} data
                {selectedCount > 0 && <> {selectedCount} baris dipilih</>}
            </div>

            <div className="flex min-w-0 max-w-full flex-wrap items-center justify-center gap-1.5 sm:justify-end">
                <Button
                    variant="outline"
                    size="sm"
                    className="hidden h-8 w-8 shrink-0 p-0 md:flex"
                    onClick={() => table.setPageIndex(0)}
                    disabled={!table.getCanPreviousPage()}
                    aria-label="Halaman pertama"
                >
                    <ChevronsLeft className="h-4 w-4" />
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    className="h-8 w-8 shrink-0 p-0"
                    onClick={() => table.previousPage()}
                    disabled={!table.getCanPreviousPage()}
                    aria-label="Halaman sebelumnya"
                >
                    <ChevronLeft className="h-4 w-4" />
                </Button>

                {pageNumbers.map((page, index) => {
                    if (page === '...') {
                        return (
                            <span key={`dots-${index}`} className="shrink-0 px-1.5 text-sm">
                                ...
                            </span>
                        );
                    }

                    const isActive = page === pageIndex + 1;

                    return (
                        <Button
                            key={`page-${page}`}
                            variant={isActive ? 'default' : 'outline'}
                            size="sm"
                            className="h-8 min-w-8 shrink-0 p-0"
                            onClick={() => table.setPageIndex(page - 1)}
                            disabled={isActive}
                            aria-current={isActive ? 'page' : undefined}
                        >
                            {page}
                        </Button>
                    );
                })}

                <Button
                    variant="outline"
                    size="sm"
                    className="h-8 w-8 shrink-0 p-0"
                    onClick={() => table.nextPage()}
                    disabled={!table.getCanNextPage()}
                    aria-label="Halaman berikutnya"
                >
                    <ChevronRight className="h-4 w-4" />
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    className="hidden h-8 w-8 shrink-0 p-0 md:flex"
                    onClick={() => table.setPageIndex(Math.max(0, (table.getPageCount?.() ?? 0) - 1))}
                    disabled={!table.getCanNextPage()}
                    aria-label="Halaman terakhir"
                >
                    <ChevronsRight className="h-4 w-4" />
                </Button>
            </div>
        </div>
    );
}
