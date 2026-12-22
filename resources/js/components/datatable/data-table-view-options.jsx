import { Check, Settings2 } from 'lucide-react';

import { cn } from '../../lib/utils.js';
import { Button } from '../ui/button.jsx';
import { Command, CommandEmpty, CommandGroup, CommandItem, CommandList } from '../ui/command.jsx';
import { Popover, PopoverContent, PopoverTrigger } from '../ui/popover.jsx';

export function DataTableViewOptions({ table }) {
    return (
        <Popover>
            <PopoverTrigger asChild>
                <Button variant="outline" size="sm" role="combobox" className="ml-auto h-8 w-full">
                    <Settings2 />
                    Kolom
                </Button>
            </PopoverTrigger>
            <PopoverContent className="w-56 p-0" align="end">
                <Command>
                    <CommandList>
                        <CommandEmpty>Tidak ada kolom.</CommandEmpty>
                        <CommandGroup>
                            {table
                                .getAllColumns()
                                .filter(
                                    (column) =>
                                        (typeof column.accessorFn !== 'undefined' ||
                                            column.columnDef?.accessorKey !== undefined ||
                                            typeof column.columnDef?.accessorFn === 'function') &&
                                        column.getCanHide(),
                                )
                                .map((column) => {
                                    const columnTitle =
                                        column.columnDef?.headerName ?? column.columnDef?.title ?? column.id;

                                    return (
                                        <CommandItem
                                            key={column.id}
                                            value={column.id}
                                            className="capitalize"
                                            onSelect={() => {
                                                column.toggleVisibility(!column.getIsVisible());
                                            }}
                                        >
                                            {columnTitle}
                                            <Check
                                                className={cn(
                                                    'ml-auto',
                                                    column.getIsVisible() ? 'opacity-100' : 'opacity-0',
                                                )}
                                            />
                                        </CommandItem>
                                    );
                                })}
                        </CommandGroup>
                    </CommandList>
                </Command>
            </PopoverContent>
        </Popover>
    );
}
