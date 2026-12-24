import { useMemo } from 'react';
import { Filter, FilterX, Pencil, Search, X } from 'lucide-react';
import { toast } from 'sonner';

import { DataTableViewOptions } from './data-table-view-options.jsx';
import { Button } from '../ui/button.jsx';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '../ui/dropdown-menu.jsx';
import { Input } from '../ui/input.jsx';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '../ui/select.jsx';

function getSearchValue(globalFilter) {
    if (typeof globalFilter === 'string') {
        return globalFilter;
    }

    return globalFilter?.search ?? '';
}

function setSearchValue(table, value) {
    table.setGlobalFilter((data) => ({
        ...(typeof data === 'object' && data !== null ? data : {}),
        search: value,
    }));
}

export function SearchInput({ table }) {
    const searchValue = getSearchValue(table.getState().globalFilter);

    return (
        <div className="relative w-full min-w-0">
            <Search className="text-muted-foreground absolute top-1/2 left-2 h-4 w-4 -translate-y-1/2" />
            <Input
                placeholder="Cari..."
                value={searchValue}
                onChange={(event) => setSearchValue(table, event.target.value)}
                className="h-8 rounded-md pr-8 pl-8"
            />
            {searchValue && (
                <button
                    type="button"
                    onClick={() => setSearchValue(table, '')}
                    className="text-muted-foreground hover:text-foreground absolute top-1/2 right-2 -translate-y-1/2"
                    aria-label="Hapus pencarian"
                >
                    <X className="h-4 w-4" />
                </button>
            )}
        </div>
    );
}

function MassActionsDropdown({ table, rowSelectionActions }) {
    const selectedRowCount = Object.keys(table.getState().rowSelection ?? {}).length;

    if (selectedRowCount === 0) {
        return null;
    }

    const handleCopyToClipboard = (selectedIds) => {
        if (typeof navigator === 'undefined' || !navigator.clipboard) {
            toast.error('Gagal!', { description: 'Gagal menyalin ke clipboard.' });
            return;
        }

        navigator.clipboard
            .writeText(selectedIds.join(', '))
            .then(() => {
                toast.success('Berhasil!', { description: 'Teks berhasil disalin.' });
            })
            .catch(() => {
                toast.error('Gagal!', { description: 'Gagal menyalin ke clipboard.' });
            });
    };

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="outline" size="sm" className="rounded-md">
                    <Pencil className="h-4 w-4" />
                    Aksi Massal
                    <span className="sr-only">Buka menu</span>
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="rounded-md">
                {rowSelectionActions.map((action, index) => (
                    <DropdownMenuItem
                        key={index}
                        className="cursor-pointer"
                        onClick={() => {
                            let selectedIds = Object.keys(table.getState().rowSelection ?? {}).map((id) =>
                                /^\d+$/.test(id) ? Number(id) : id,
                            );

                            if (action.column !== undefined) {
                                selectedIds = table
                                    .getSelectedRowModel()
                                    .rows.filter((row) => row.getValue(action.column) !== null)
                                    .map((row) => row.getValue(action.column));
                            }

                            if (action.type === 'copy') {
                                handleCopyToClipboard(selectedIds);
                                return;
                            }

                            if (action.type === 'edit-order') {
                                const selectedData = table.getSelectedRowModel().rows.map((row) => {
                                    const { id, target, start_count, remains, status, user } = row.original ?? {};

                                    return {
                                        id,
                                        target,
                                        start_count,
                                        remains,
                                        status,
                                        user,
                                    };
                                });

                                action.onClick?.(selectedData);
                                return;
                            }

                            if (action.type === 'edit-service') {
                                const selectedData = table.getSelectedRowModel().rows.map((row) => {
                                    const { id, name, service_category_id, description } = row.original ?? {};

                                    return {
                                        id,
                                        name,
                                        service_category_id,
                                        description,
                                    };
                                });

                                action.onClick?.(selectedData);
                                return;
                            }

                            action.onClick?.(selectedIds);
                        }}
                    >
                        {action.label}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

export function DataTableToolbar({
    table,
    isFilterCardOpen = false,
    setIsFilterCardOpen,
    rowSelectionActions = [],
    additionalButton = null,
    showSearch = true,
    showFilterToggle = false,
    showRowsPerPage = true,
    showColumnVisibility = true,
    pageSizeOptions = [10, 15, 25, 50, 100],
    pageSize,
    onPageSizeChange,
}) {
    const selectedCount = Object.keys(table.getState().rowSelection ?? {}).length;
    const hasMassActions = Array.isArray(rowSelectionActions) && rowSelectionActions.length > 0 && selectedCount > 0;
    const canToggleFilter = Boolean(showFilterToggle && typeof setIsFilterCardOpen === 'function');
    const currentPageSize = Number(pageSize ?? table.getState().pagination?.pageSize ?? 10);

    const resolvedPageSizeOptions = useMemo(() => {
        const values = [...(Array.isArray(pageSizeOptions) ? pageSizeOptions : []), currentPageSize]
            .map((value) => Number(value))
            .filter((value) => Number.isFinite(value) && value > 0);

        return Array.from(new Set(values)).sort((a, b) => a - b);
    }, [pageSizeOptions, currentPageSize]);

    const filterIcon = isFilterCardOpen ? <FilterX className="h-4 w-4" /> : <Filter className="h-4 w-4" />;
    const filterLabel = isFilterCardOpen ? 'Tutup Filter' : 'Filter';

    return (
        <div className="flex w-full min-w-0 flex-1 flex-col gap-2 xl:flex-row xl:justify-between">
            <div className="flex min-w-0 flex-1 flex-wrap items-center gap-2">
                {showSearch && (
                    <div className="w-full min-w-0 xl:w-[250px]">
                        <SearchInput table={table} />
                    </div>
                )}
                {canToggleFilter && (
                    <Button
                        variant="outline"
                        size="sm"
                        className="hidden rounded-md xl:flex"
                        onClick={() => setIsFilterCardOpen(!isFilterCardOpen)}
                    >
                        {filterIcon}
                        {filterLabel}
                    </Button>
                )}
                {hasMassActions && (
                    <div className="hidden xl:flex">
                        <MassActionsDropdown table={table} rowSelectionActions={rowSelectionActions} />
                    </div>
                )}
                {additionalButton && <div className="hidden min-w-0 flex-1 xl:flex">{additionalButton}</div>}
            </div>

            <div className="flex min-w-0 flex-wrap items-center gap-2">
                {additionalButton && <div className="min-w-0 flex-1 xl:hidden">{additionalButton}</div>}
                {canToggleFilter && (
                    <Button
                        variant="outline"
                        size="sm"
                        className="flex-1 rounded-md xl:hidden"
                        onClick={() => setIsFilterCardOpen(!isFilterCardOpen)}
                    >
                        {filterIcon}
                        {filterLabel}
                    </Button>
                )}
                {hasMassActions && (
                    <div className="flex xl:hidden">
                        <MassActionsDropdown table={table} rowSelectionActions={rowSelectionActions} />
                    </div>
                )}
                {showRowsPerPage && (
                    <div className="flex-1">
                        <Select
                            value={`${currentPageSize}`}
                            onValueChange={(value) => {
                                const nextPageSize = Number(value);

                                if (typeof onPageSizeChange === 'function') {
                                    onPageSizeChange(nextPageSize);
                                } else {
                                    table.setPageSize(nextPageSize);
                                }
                            }}
                        >
                            <SelectTrigger
                                size="sm"
                                className="w-full rounded-md text-xs"
                                aria-label="Baris per halaman"
                                title="Baris per halaman"
                            >
                                <SelectValue placeholder={`${currentPageSize}`} />
                            </SelectTrigger>
                            <SelectContent side="top" className="rounded-md">
                                {resolvedPageSizeOptions.map((size) => (
                                    <SelectItem key={size} value={`${size}`}>
                                        {size} baris
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                )}
                {showColumnVisibility && (
                    <div className="flex-1">
                        <DataTableViewOptions table={table} />
                    </div>
                )}
            </div>
        </div>
    );
}
