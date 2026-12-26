import React from 'react';
import { router, usePage } from '@inertiajs/react';
import {
    flexRender,
    getCoreRowModel,
    getFilteredRowModel,
    getPaginationRowModel,
    getSortedRowModel,
    useReactTable,
} from '@tanstack/react-table';
import { Loader2, Trash2 } from 'lucide-react';
import Sortable from 'sortablejs';

import { cn } from '../../lib/utils.js';
import { Button } from '../ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../ui/card.jsx';
import { Checkbox } from '../ui/checkbox.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../ui/table.jsx';
import { DataTableFilterCard } from './data-table-filter-card.jsx';
import { DataTablePagination } from './data-table-pagination.jsx';
import { DataTableToolbar } from './data-table-toolbar.jsx';

function slugify(value) {
    return String(value)
        .toLowerCase()
        .trim()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '');
}

function defaultGetRowId(row, index) {
    return String(row?.id ?? row?.key ?? index);
}

function upsertSortInput(form, name, value) {
    let input = form.querySelector(`input[data-flz-sort-input][name="${name}"]`);

    if (!input) {
        input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.setAttribute('data-flz-sort-input', '');
        form.appendChild(input);
    }

    input.value = value;
}

function defaultColumnFilterFn(row, columnId, filterValue) {
    if (
        filterValue === undefined ||
        filterValue === null ||
        filterValue === '' ||
        (Array.isArray(filterValue) && filterValue.length === 0)
    ) {
        return true;
    }

    const rowValue = row.getValue(columnId);

    if (Array.isArray(filterValue)) {
        const wanted = filterValue.map((value) => String(value));

        if (Array.isArray(rowValue)) {
            return rowValue.some((value) => wanted.includes(String(value)));
        }

        if (rowValue && typeof rowValue === 'object') {
            const candidates = [rowValue.id, rowValue.value, rowValue.key]
                .filter((value) => value !== undefined && value !== null)
                .map((value) => String(value));

            return candidates.some((candidate) => wanted.includes(candidate));
        }

        return wanted.includes(String(rowValue));
    }

    if (rowValue === null || rowValue === undefined) {
        return false;
    }

    return String(rowValue).toLowerCase().includes(String(filterValue).toLowerCase());
}

function globalRowFilterFn(row, _columnId, filterValue) {
    const search = typeof filterValue === 'string' ? filterValue : filterValue?.search;
    const needle = search === undefined || search === null ? '' : String(search).trim().toLowerCase();

    if (!needle) {
        return true;
    }

    const values = [];
    const collect = (value, depth = 0) => {
        if (depth > 4 || value === null || value === undefined) {
            return;
        }

        if (Array.isArray(value)) {
            value.forEach((item) => collect(item, depth + 1));
            return;
        }

        if (typeof value === 'object') {
            Object.values(value).forEach((item) => collect(item, depth + 1));
            return;
        }

        values.push(String(value));
    };

    try {
        collect(row.original ?? {});
    } catch {
        // Abaikan nilai yang tidak bisa ditelusuri (mis. struktur melingkar).
    }

    return values.join(' ').toLowerCase().includes(needle);
}

function countActiveFilters(filters) {
    if (!filters || typeof filters !== 'object') {
        return 0;
    }

    let count = 0;
    const keysToCheck = ['start', 'end'];

    for (const key in filters) {
        const value = filters[key];

        if (typeof value === 'object' && value !== null) {
            const subKeys = Array.isArray(value) ? [] : Object.keys(value);

            for (const subKey of subKeys) {
                if (keysToCheck.includes(subKey) && value[subKey] !== null && value[subKey] !== undefined) {
                    count += 1;
                }
            }
        } else if (value === true) {
            count += 1;
        }
    }

    return count;
}

const selectionColumn = {
    id: 'select',
    header: ({ table }) => (
        <Checkbox
            checked={
                table.getIsAllPageRowsSelected()
                    ? true
                    : table.getIsSomePageRowsSelected()
                      ? 'indeterminate'
                      : false
            }
            onCheckedChange={(checked) => table.toggleAllPageRowsSelected(Boolean(checked))}
            disabled={table.getRowModel().rows.length === 0}
            aria-label="Pilih semua baris di halaman ini"
        />
    ),
    cell: ({ row }) => (
        <Checkbox
            checked={row.getIsSelected()}
            onCheckedChange={(checked) => row.toggleSelected(Boolean(checked))}
            aria-label={`Pilih baris ${row.original?.id ?? row.id}`}
        />
    ),
    enableSorting: false,
    enableHiding: false,
    width: '40px',
};

export function DataTable({
    title = null,
    columns = [],
    data = null,
    tableData = undefined,
    filters = [],
    initialGlobalFilterState = { search: '' },
    tableState,
    onChange,
    isLoading = false,
    rowSelectionActions = [],
    additionalButton = null,
    onBulkDelete = null,
    bulkDeleteLoading = false,
    bulkDeleteDisabled = false,
    draggableRows = false,
    onRowReorder = null,
    storageKey = undefined,
    emptyText = 'Tidak ada data.',
    isLoadingText = 'Memuat data...',
    showSearch = true,
    showFilterToggle = true,
    showRowsPerPage = true,
    showColumnVisibility = true,
    showToolbar = true,
    showFilterCard = true,
    showPagination = true,
    card = true,
    className,
    cardClassName,
    rowClassName = null,
    pageSizeOptions = [10, 15, 25, 50, 100],
    defaultPageSize = 10,
    manual = false,
    showRowSelection = undefined,
    rowSelection: controlledRowSelection,
    onRowSelectionChange,
    getRowId,
    onPageSizeChange,
    onServerQueryChange,
}) {
    const page = usePage();
    const pageUrl = page?.url ?? '';
    const pathname = React.useMemo(() => {
        if (pageUrl) {
            return String(pageUrl).split('?')[0].split('#')[0];
        }

        if (typeof window !== 'undefined') {
            return window.location.pathname;
        }

        return '';
    }, [pageUrl]);

    const isAdminPath = pathname === '/admin' || pathname.startsWith('/admin/');
    const shouldInjectRowSelection = showRowSelection === undefined ? isAdminPath : Boolean(showRowSelection);
    const sourceColumns = Array.isArray(columns) ? columns : [];
    const hasSelectionColumn = sourceColumns.some(
        (column) =>
            column?.id === 'select' ||
            column?.id === '__select' ||
            column?.meta?.isSelectionColumn === true,
    );
    const resolvedColumns = React.useMemo(() => {
        if (!shouldInjectRowSelection || hasSelectionColumn) {
            return sourceColumns;
        }

        return [selectionColumn, ...sourceColumns];
    }, [sourceColumns, shouldInjectRowSelection, hasSelectionColumn]);

    const resolvedStorageKey = React.useMemo(() => {
        if (storageKey === null) {
            return null;
        }

        if (typeof storageKey === 'string' && storageKey !== '') {
            return storageKey;
        }

        const titleSlug = title ? `_${slugify(title)}` : '';

        return `table_state_${pathname}${titleSlug}`;
    }, [storageKey, pathname, title]);

    const getInitialState = React.useCallback(
        (key, fallback) => {
            if (!resolvedStorageKey || typeof window === 'undefined') {
                return fallback;
            }

            try {
                const saved = window.localStorage.getItem(resolvedStorageKey);

                if (saved) {
                    const parsed = JSON.parse(saved);

                    if (parsed && parsed[key] !== undefined) {
                        return parsed[key];
                    }
                }
            } catch (error) {
                console.error(`Gagal memuat ${key} dari localStorage`, error);
            }

            return fallback;
        },
        [resolvedStorageKey],
    );

    const [isFilterCardOpen, setIsFilterCardOpen] = React.useState(false);
    const [serverPageLoading, setServerPageLoading] = React.useState(false);

    const [sorting, setSorting] = React.useState(() => {
        const value = getInitialState('sorting', tableState?.sorting ?? []);
        return Array.isArray(value) ? value : [];
    });

    const [columnVisibility, setColumnVisibility] = React.useState(() => {
        const value = getInitialState('columnVisibility', tableState?.columnVisibility ?? {});
        return value && typeof value === 'object' ? value : {};
    });

    const [columnFilters, setColumnFilters] = React.useState(() => {
        const value = getInitialState('columnFilters', tableState?.columnFilters ?? []);
        return Array.isArray(value) ? value : [];
    });

    const [globalFilter, setGlobalFilter] = React.useState(() => {
        const value = getInitialState(
            'globalFilter',
            tableState?.globalFilter ?? initialGlobalFilterState ?? { search: '' },
        );
        return value ?? { search: '' };
    });

    const [pagination, setPagination] = React.useState(() => {
        const fallback = {
            pageIndex: 0,
            pageSize: defaultPageSize,
            ...(tableState?.pagination ?? {}),
        };
        const value = getInitialState('pagination', fallback);
        return {
            pageIndex: 0,
            pageSize: defaultPageSize,
            ...(value && typeof value === 'object' ? value : {}),
        };
    });

    const [internalRowSelection, setInternalRowSelection] = React.useState(() => {
        const value = getInitialState('rowSelection', tableState?.rowSelection ?? {});
        return value && typeof value === 'object' ? value : {};
    });

    const isRowSelectionControlled = controlledRowSelection !== undefined;
    const currentRowSelection = isRowSelectionControlled
        ? (controlledRowSelection ?? {})
        : internalRowSelection;
    const selectedRowIds = React.useMemo(() => {
        if (!currentRowSelection || typeof currentRowSelection !== 'object') {
            return [];
        }

        return Object.entries(currentRowSelection)
            .filter(([, selected]) => Boolean(selected))
            .map(([rowId]) => rowId);
    }, [currentRowSelection]);
    const selectedRowCount = selectedRowIds.length;

    const handleRowSelectionChange = React.useCallback(
        (updater) => {
            const next = typeof updater === 'function' ? updater(currentRowSelection) : updater;
            const normalized = next && typeof next === 'object' ? next : {};

            if (!isRowSelectionControlled) {
                setInternalRowSelection(normalized);
            }

            if (typeof onRowSelectionChange === 'function') {
                onRowSelectionChange(normalized);
            }
        },
        [currentRowSelection, isRowSelectionControlled, onRowSelectionChange],
    );

    React.useEffect(() => {
        if (!resolvedStorageKey || typeof window === 'undefined') {
            return;
        }

        try {
            window.localStorage.setItem(
                resolvedStorageKey,
                JSON.stringify({
                    sorting,
                    columnVisibility,
                    rowSelection: currentRowSelection,
                    columnFilters,
                    pagination,
                    globalFilter,
                }),
            );
        } catch (error) {
            console.error('Gagal menyimpan data ke localStorage:', error);
        }
    }, [sorting, columnVisibility, currentRowSelection, columnFilters, pagination, globalFilter, resolvedStorageKey]);

    const onChangeRef = React.useRef(onChange);
    const hasOnChange = typeof onChange === 'function';

    React.useEffect(() => {
        onChangeRef.current = onChange;
    }, [onChange]);

    const handleChange = React.useCallback(() => {
        if (typeof onChangeRef.current !== 'function') {
            return;
        }

        onChangeRef.current({
            pagination,
            columnFilters,
            globalFilter,
            sorting,
            columnVisibility,
        });
    }, [pagination, columnFilters, globalFilter, sorting, columnVisibility]);

    React.useEffect(() => {
        if (!manual || !hasOnChange) {
            return undefined;
        }

        const delay = setTimeout(handleChange, 200);

        return () => clearTimeout(delay);
    }, [manual, hasOnChange, handleChange]);

    const rowsData = React.useMemo(() => {
        if (Array.isArray(data)) {
            return data;
        }

        if (Array.isArray(tableData?.data)) {
            return tableData.data;
        }

        if (Array.isArray(tableData)) {
            return tableData;
        }

        return [];
    }, [data, tableData]);

    const isServerPaginated = Boolean(
        tableData &&
            !Array.isArray(tableData) &&
            (Array.isArray(tableData.links) || tableData.current_page !== undefined),
    );

    const isServerSortable = isServerPaginated && !manual && !draggableRows;

    const onServerQueryChangeRef = React.useRef(onServerQueryChange);

    React.useEffect(() => {
        onServerQueryChangeRef.current = onServerQueryChange;
    }, [onServerQueryChange]);

    const submitServerSort = React.useCallback(
        (nextSorting) => {
            if (manual || draggableRows) {
                return;
            }

            const sorters = Array.isArray(nextSorting) ? nextSorting : [];
            const firstSorter = sorters[0];
            const columnId = firstSorter?.id ? String(firstSorter.id) : '';
            const direction = columnId === '' ? '' : firstSorter?.desc ? 'desc' : 'asc';

            if (typeof onServerQueryChangeRef.current === 'function') {
                onServerQueryChangeRef.current({ sort: columnId, direction, page: '' });
                return;
            }

            if (typeof document !== 'undefined') {
                const form = document.querySelector('form[data-live-filter-form]');

                if (form) {
                    upsertSortInput(form, 'sort', columnId);
                    upsertSortInput(form, 'direction', direction);

                    if (typeof form.requestSubmit === 'function') {
                        form.requestSubmit();
                    } else {
                        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
                    }

                    return;
                }
            }

            if (typeof window === 'undefined') {
                return;
            }

            const baseUrl = tableData?.first_page_url || tableData?.path || window.location.href;
            let url;

            try {
                url = new URL(baseUrl, window.location.origin);
            } catch {
                return;
            }

            url.searchParams.delete('page');

            if (columnId !== '') {
                url.searchParams.set('sort', columnId);
                url.searchParams.set('direction', direction);
            } else {
                url.searchParams.delete('sort');
                url.searchParams.delete('direction');
            }

            router.get(
                `${url.pathname}${url.search}`,
                {},
                {
                    preserveState: true,
                    preserveScroll: true,
                    replace: true,
                },
            );
        },
        [manual, draggableRows, tableData],
    );

    const handleServerPageChange = React.useCallback((pageNumber) => {
        if (typeof onServerQueryChangeRef.current !== 'function') {
            return;
        }

        onServerQueryChangeRef.current({ page: pageNumber });
    }, []);

    const serverSortRestoredRef = React.useRef(false);

    const handleSortingChange = React.useCallback(
        (updater) => {
            const next = typeof updater === 'function' ? updater(sorting) : updater;
            const normalized = Array.isArray(next) ? next : [];

            setSorting(normalized);

            if (isServerSortable) {
                serverSortRestoredRef.current = true;
                submitServerSort(normalized);
            }
        },
        [sorting, isServerSortable, submitServerSort],
    );

    React.useEffect(() => {
        if (!isServerSortable || serverSortRestoredRef.current) {
            return undefined;
        }

        const initialSorting = Array.isArray(sorting) ? sorting : [];

        if (initialSorting.length === 0 || !initialSorting[0]?.id) {
            serverSortRestoredRef.current = true;
            return undefined;
        }

        const timeout = setTimeout(() => {
            if (serverSortRestoredRef.current) {
                return;
            }

            serverSortRestoredRef.current = true;
            submitServerSort(initialSorting);
        }, 0);

        return () => clearTimeout(timeout);
    }, [isServerSortable, sorting, submitServerSort]);

    const serverPageSize = tableData?.per_page ?? tableState?.pagination?.pageSize ?? defaultPageSize;

    const serverPagination = React.useMemo(
        () => ({
            pageIndex: Math.max(0, (Number(tableData?.current_page ?? 1) || 1) - 1),
            pageSize: serverPageSize,
        }),
        [tableData?.current_page, serverPageSize],
    );

    const useServerPaginationState = isServerPaginated && !manual;

    const table = useReactTable({
        data: rowsData,
        columns: resolvedColumns,
        defaultColumn: {
            filterFn: defaultColumnFilterFn,
        },
        getRowId: getRowId ?? defaultGetRowId,
        state: {
            sorting,
            columnVisibility,
            rowSelection: currentRowSelection,
            columnFilters,
            pagination: useServerPaginationState ? serverPagination : pagination,
            globalFilter,
        },
        onSortingChange: handleSortingChange,
        onColumnFiltersChange: setColumnFilters,
        onGlobalFilterChange: setGlobalFilter,
        onColumnVisibilityChange: setColumnVisibility,
        onRowSelectionChange: handleRowSelectionChange,
        onPaginationChange: setPagination,
        enableRowSelection: true,
        enableMultiRowSelection: true,
        enableGlobalFilter: true,
        globalFilterFn: globalRowFilterFn,
        getCoreRowModel: getCoreRowModel(),
        ...(manual
            ? {
                  manualPagination: true,
                  manualFiltering: true,
                  manualSorting: true,
                  rowCount: tableData?.total ?? rowsData.length,
              }
            : {
                  getFilteredRowModel: getFilteredRowModel(),
                  manualFiltering: false,
                  ...(isServerSortable
                      ? {
                            manualPagination: true,
                            manualSorting: true,
                            rowCount: tableData?.total ?? rowsData.length,
                        }
                      : {
                            getSortedRowModel: getSortedRowModel(),
                            manualSorting: false,
                            ...(isServerPaginated
                                ? {
                                      manualPagination: true,
                                      rowCount: tableData?.total ?? rowsData.length,
                                  }
                                : {
                                      manualPagination: false,
                                      getPaginationRowModel: getPaginationRowModel(),
                                  }),
                        }),
              }),
    });

    const handleSortEnd = React.useCallback(
        (evt) => {
            const container = evt?.from;

            if (!container || typeof onRowReorder !== 'function') {
                return;
            }

            const orderedIds = Array.from(container.querySelectorAll('tr[data-row-id]'))
                .map((el) => el.getAttribute('data-row-id'))
                .filter((id) => id !== null && id !== '')
                .map((id) => (/^\d+$/.test(id) ? Number(id) : id));

            if (orderedIds.length > 1) {
                onRowReorder(orderedIds);
            }
        },
        [onRowReorder],
    );

    const tbodyRef = React.useRef(null);
    const handleSortEndRef = React.useRef(handleSortEnd);

    React.useEffect(() => {
        handleSortEndRef.current = handleSortEnd;
    }, [handleSortEnd]);

    React.useEffect(() => {
        if (!draggableRows) {
            return undefined;
        }

        const element = tbodyRef.current;

        if (!element) {
            return undefined;
        }

        const sortable = Sortable.create(element, {
            handle: '.drag-handle',
            draggable: 'tr[data-row-id]',
            animation: 150,
            ghostClass: 'bg-muted',
            onEnd: (evt) => handleSortEndRef.current(evt),
        });

        return () => {
            sortable.destroy();
        };
    }, [draggableRows]);

    const columnFiltersState = table.getState().columnFilters ?? [];
    const globalFilterState = table.getState().globalFilter;
    const globalSearchValue =
        typeof globalFilterState === 'string' ? globalFilterState : (globalFilterState?.search ?? '');
    const isFiltered =
        columnFiltersState.length > 0 ||
        countActiveFilters(globalFilterState) > 0 ||
        Boolean(globalSearchValue);

    const hasFilters = Array.isArray(filters) && filters.length > 0;
    const canShowFilterCard = hasFilters && showFilterCard;
    const filterCardVisible = canShowFilterCard && isFilterCardOpen;
    const canToggleFilter = canShowFilterCard && showFilterToggle;

    const visibleColumnCount = table.getVisibleLeafColumns().length || resolvedColumns.length || 1;

    const showLoading = isLoading || serverPageLoading;

    const bodyRows = (
        <>
            {showLoading ? (
                <TableRow>
                    <TableCell colSpan={visibleColumnCount} className="h-[4rem] text-center">
                        <div className="flex items-center justify-center">
                            <Loader2 className="mr-2 h-4 w-4 animate-spin" />
                            {isLoadingText}
                        </div>
                    </TableCell>
                </TableRow>
            ) : table.getRowModel().rows?.length ? (
                table.getRowModel().rows.map((row) => {
                    const isDeleted = Boolean(row.original?.deleted_at);

                    return (
                        <React.Fragment key={row.id}>
                            <TableRow
                                className={cn(
                                    isDeleted && 'bg-red-300/50 hover:bg-red-300/60',
                                    typeof rowClassName === 'function'
                                        ? rowClassName(row)
                                        : rowClassName,
                                )}
                                data-state={
                                    row.getIsSelected() ? 'selected' : isDeleted ? 'deleted' : undefined
                                }
                                data-row-id={row.id}
                            >
                                {row.getVisibleCells().map((cell) => (
                                    <TableCell width={cell.column.columnDef.width ?? 'auto'} key={cell.id}>
                                        {flexRender(cell.column.columnDef.cell, cell.getContext())}
                                    </TableCell>
                                ))}
                            </TableRow>
                        </React.Fragment>
                    );
                })
            ) : (
                <TableRow>
                    <TableCell colSpan={visibleColumnCount} className="h-24 text-center">
                        {emptyText}
                    </TableCell>
                </TableRow>
            )}
        </>
    );

    const content = (
        <div className="min-w-0 max-w-full space-y-2 lg:space-y-4">
            {showToolbar && (
                <DataTableToolbar
                    table={table}
                    isFilterCardOpen={isFilterCardOpen}
                    setIsFilterCardOpen={setIsFilterCardOpen}
                    rowSelectionActions={rowSelectionActions}
                    additionalButton={additionalButton}
                    showSearch={showSearch}
                    showFilterToggle={canToggleFilter}
                    showRowsPerPage={showRowsPerPage}
                    showColumnVisibility={showColumnVisibility}
                    pageSizeOptions={pageSizeOptions}
                    pageSize={isServerPaginated ? serverPageSize : undefined}
                    onPageSizeChange={onPageSizeChange}
                />
            )}

            {typeof onBulkDelete === 'function' && selectedRowCount > 0 && (
                <div className="flex w-full min-w-0 flex-wrap items-center justify-between gap-2 rounded-md border bg-muted/40 px-2 py-1.5">
                    <span className="text-muted-foreground text-xs">{selectedRowCount} baris dipilih</span>
                    <Button
                        type="button"
                        variant="destructive"
                        size="sm"
                        className="rounded-md"
                        onClick={() => onBulkDelete(selectedRowIds)}
                        disabled={bulkDeleteLoading || bulkDeleteDisabled}
                        aria-label={`Hapus ${selectedRowCount} baris terpilih`}
                    >
                        {bulkDeleteLoading ? (
                            <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
                        ) : (
                            <Trash2 className="h-4 w-4" aria-hidden="true" />
                        )}
                        {bulkDeleteLoading ? 'Menghapus...' : 'Hapus'}
                    </Button>
                </div>
            )}

            <div className="min-w-0 max-w-full rounded-md border">
                <Table>
                    <TableHeader>
                        {table.getHeaderGroups().map((headerGroup) => (
                            <TableRow key={headerGroup.id}>
                                {headerGroup.headers.map((header) => (
                                    <TableHead key={header.id} colSpan={header.colSpan}>
                                        {header.isPlaceholder
                                            ? null
                                            : flexRender(header.column.columnDef.header, header.getContext())}
                                    </TableHead>
                                ))}
                            </TableRow>
                        ))}
                    </TableHeader>
                    {draggableRows ? (
                        <tbody
                            ref={tbodyRef}
                            data-slot="table-body"
                            className="[&_tr:last-child]:border-0"
                        >
                            {bodyRows}
                        </tbody>
                    ) : (
                        <TableBody>{bodyRows}</TableBody>
                    )}
                </Table>
            </div>

            {showPagination && (
                <DataTablePagination
                    table={table}
                    tableData={tableData}
                    serverPaginated={isServerPaginated}
                    onPageChange={typeof onServerQueryChange === 'function' ? handleServerPageChange : undefined}
                    onLoadingChange={setServerPageLoading}
                />
            )}
        </div>
    );

    const contentClassName = cn(
        'min-w-0 max-w-full',
        filterCardVisible && 'lg:col-span-8 lg:self-start',
        cardClassName,
    );

    return (
        <div
            className={cn(
                'flex w-full min-w-0 max-w-full flex-1 flex-col gap-4',
                filterCardVisible && 'lg:grid lg:flex-none lg:grid-cols-12',
                className,
            )}
        >
            {canShowFilterCard && (
                <DataTableFilterCard
                    isOpen={isFilterCardOpen}
                    table={table}
                    isFiltered={isFiltered}
                    filters={filters}
                    initialGlobalFilterState={initialGlobalFilterState}
                />
            )}

            {card ? (
                <Card className={contentClassName}>
                    {title && (
                        <CardHeader>
                            <CardTitle>{title}</CardTitle>
                        </CardHeader>
                    )}
                    <CardContent>{content}</CardContent>
                </Card>
            ) : (
                <div className={contentClassName}>{content}</div>
            )}
        </div>
    );
}
