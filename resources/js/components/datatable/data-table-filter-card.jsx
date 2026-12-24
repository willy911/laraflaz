import { XCircle } from 'lucide-react';

import { DataTableFacetedFilter } from './data-table-faceted-filter.jsx';
import { Button } from '../ui/button.jsx';
import { Card, CardContent } from '../ui/card.jsx';
import { Label } from '../ui/label.jsx';
import { Textarea } from '../ui/textarea.jsx';

export function DataTableFilterCard({
    isOpen = false,
    table,
    isFiltered = false,
    filters = [],
    initialGlobalFilterState = { search: '' },
}) {
    if (!isOpen) {
        return null;
    }

    const globalFilter = table.getState().globalFilter;
    const searchValue = typeof globalFilter === 'string' ? globalFilter : (globalFilter?.search ?? '');
    const filterList = Array.isArray(filters) ? filters : [];

    const updateSearch = (value) => {
        table.setGlobalFilter((data) => ({
            ...(typeof data === 'object' && data !== null ? data : {}),
            search: value,
        }));
    };

    return (
        <div className="min-w-0 max-w-full space-y-4 lg:col-span-4">
            <Card>
                <CardContent>
                    <div className="flex min-w-0 items-center">
                        <div className="flex min-w-0 flex-1 flex-col items-center space-y-2.5">
                            {filterList.map((filter, index) => {
                                if (!filter) {
                                    return null;
                                }

                                // Filter daterange tidak didukung di flazpedia (tanpa datepicker).
                                if (filter.type === 'daterange') {
                                    return null;
                                }

                                const columnKey = filter.column_filter
                                    ? filter.column
                                    : filter.column && Array.isArray(filter.options)
                                      ? filter.column
                                      : null;

                                if (!columnKey) {
                                    return null;
                                }

                                const column = table.getColumn(columnKey);

                                if (!column) {
                                    return null;
                                }

                                return (
                                    <div className="grid w-full min-w-0 gap-1" key={index}>
                                        <Label className="text-[13px]">{filter.label}</Label>
                                        <DataTableFacetedFilter
                                            column={column}
                                            label={filter.label}
                                            options={filter.options}
                                        />
                                    </div>
                                );
                            })}
                            <div className="grid w-full min-w-0 gap-2">
                                <Label>Cari</Label>
                                <Textarea
                                    className="min-h-28"
                                    placeholder="Cari..."
                                    value={searchValue}
                                    onChange={(event) => updateSearch(event.target.value)}
                                />
                            </div>
                            {isFiltered && (
                                <Button
                                    size="sm"
                                    variant="destructive"
                                    onClick={() => {
                                        table.resetColumnFilters();
                                        table.setGlobalFilter(initialGlobalFilterState ?? { search: '' });
                                    }}
                                    className="w-full"
                                >
                                    <XCircle className="h-4 w-4" />
                                    Hapus Filter
                                </Button>
                            )}
                        </div>
                    </div>
                </CardContent>
            </Card>
        </div>
    );
}
