import { Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, ChevronsLeft, ChevronsRight } from 'lucide-react';

import { cn, formatInteger } from '../../lib/utils.js';
import { Button } from '../ui/button.jsx';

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

export function DataTablePagination({ table, tableData, serverPaginated }) {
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

        const renderLinkContent = (link) => {
            const rawLabel = String(link?.label ?? '');
            const isPrevious = /prev/i.test(rawLabel) || rawLabel.includes('&laquo;') || rawLabel.includes('«');
            const isNext = /next/i.test(rawLabel) || rawLabel.includes('&raquo;') || rawLabel.includes('»');

            if (isPrevious) {
                return <ChevronLeft className="h-4 w-4" />;
            }

            if (isNext) {
                return <ChevronRight className="h-4 w-4" />;
            }

            return <span>{rawLabel.trim()}</span>;
        };

        return (
            <div className="flex flex-col items-center justify-between gap-2 sm:flex-row">
                <div className="text-muted-foreground flex-1 text-sm">
                    {infoText}
                    {selectedCount > 0 && <> {selectedCount} baris dipilih</>}
                </div>

                {links.length > 0 && (
                    <div className="flex items-center space-x-2">
                        {links.map((link, index) => {
                            const rawLabel = String(link?.label ?? '');
                            const isDots =
                                rawLabel.includes('...') ||
                                rawLabel.includes('hellip') ||
                                rawLabel.trim() === '…';

                            if (isDots) {
                                return (
                                    <span key={`dots-${index}`} className="px-2 text-sm">
                                        ...
                                    </span>
                                );
                            }

                            const isPrevious =
                                /prev/i.test(rawLabel) || rawLabel.includes('&laquo;') || rawLabel.includes('«');
                            const isNext =
                                /next/i.test(rawLabel) || rawLabel.includes('&raquo;') || rawLabel.includes('»');
                            const isDisabled = Boolean(link?.active) || !link?.url;
                            const labelText = isPrevious
                                ? 'Halaman sebelumnya'
                                : isNext
                                  ? 'Halaman berikutnya'
                                  : `Halaman ${rawLabel.trim()}`;

                            const buttonClass = cn('h-8 w-8 p-0');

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

                            return (
                                <Button
                                    key={index}
                                    variant="outline"
                                    size="sm"
                                    className={buttonClass}
                                    asChild
                                >
                                    <Link
                                        href={link.url}
                                        preserveScroll
                                        preserveState
                                        aria-label={labelText}
                                    >
                                        {renderLinkContent(link)}
                                    </Link>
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
        <div className="flex flex-col items-center justify-between gap-2 sm:flex-row">
            <div className="text-muted-foreground flex-1 text-sm">
                Menampilkan {formatInteger(from)} sampai {formatInteger(to)} dari {formatInteger(total)} data
                {selectedCount > 0 && <> {selectedCount} baris dipilih</>}
            </div>

            <div className="flex items-center space-x-2">
                <Button
                    variant="outline"
                    size="sm"
                    className="hidden h-8 w-8 p-0 md:flex"
                    onClick={() => table.setPageIndex(0)}
                    disabled={!table.getCanPreviousPage()}
                    aria-label="Halaman pertama"
                >
                    <ChevronsLeft className="h-4 w-4" />
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    className="h-8 w-8 p-0"
                    onClick={() => table.previousPage()}
                    disabled={!table.getCanPreviousPage()}
                    aria-label="Halaman sebelumnya"
                >
                    <ChevronLeft className="h-4 w-4" />
                </Button>

                {pageNumbers.map((page, index) => {
                    if (page === '...') {
                        return (
                            <span key={`dots-${index}`} className="px-2 text-sm">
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
                            className="h-8 min-w-8 p-0"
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
                    className="h-8 w-8 p-0"
                    onClick={() => table.nextPage()}
                    disabled={!table.getCanNextPage()}
                    aria-label="Halaman berikutnya"
                >
                    <ChevronRight className="h-4 w-4" />
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    className="hidden h-8 w-8 p-0 md:flex"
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
