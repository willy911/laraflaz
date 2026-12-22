import { Fragment } from 'react';
import { Check, PlusCircle, XCircle } from 'lucide-react';

import { cn, formatInteger } from '../../lib/utils.js';
import { Badge } from '../ui/badge.jsx';
import { Button } from '../ui/button.jsx';
import {
    Command,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
    CommandSeparator,
} from '../ui/command.jsx';
import { Popover, PopoverContent, PopoverTrigger } from '../ui/popover.jsx';
import { Separator } from '../ui/separator.jsx';

export function DataTableFacetedFilter({ column, label, options = [] }) {
    const rawFilterValue = column?.getFilterValue();
    const selectedValues = new Set(
        Array.isArray(rawFilterValue)
            ? rawFilterValue
            : rawFilterValue !== undefined && rawFilterValue !== null
              ? [rawFilterValue]
              : [],
    );

    const optionList = Array.isArray(options) ? options : [];

    return (
        <Popover>
            <PopoverTrigger asChild>
                <Button variant="outline" size="sm" className="h-8 w-full gap-2 border-dashed text-left">
                    <PlusCircle />
                    Pilih...
                    {selectedValues?.size > 0 && (
                        <>
                            <Separator orientation="vertical" className="mx-2 h-4" />
                            <Badge variant="secondary" className="rounded-sm px-1 font-normal lg:hidden">
                                {selectedValues.size} dipilih
                            </Badge>
                            <div className="hidden space-x-1 lg:flex">
                                {selectedValues.size > 2 ? (
                                    <Badge variant="secondary" className="rounded-sm px-1 font-normal">
                                        {selectedValues.size} dipilih
                                    </Badge>
                                ) : (
                                    optionList.flatMap((option) => {
                                        if (Array.isArray(option.items) && option.items.length > 0) {
                                            return option.items
                                                .filter((item) => selectedValues.has(item.value))
                                                .map((item) => (
                                                    <Badge
                                                        variant="secondary"
                                                        key={item.value}
                                                        className="max-w-24 truncate rounded-sm px-1 font-normal"
                                                    >
                                                        {item.label}
                                                    </Badge>
                                                ));
                                        }

                                        if (selectedValues.has(option.value)) {
                                            return (
                                                <Badge
                                                    variant="secondary"
                                                    key={option.value}
                                                    className="max-w-24 truncate rounded-sm px-1 font-normal"
                                                >
                                                    {option.label}
                                                </Badge>
                                            );
                                        }

                                        return [];
                                    })
                                )}
                            </div>
                        </>
                    )}
                </Button>
            </PopoverTrigger>
            <PopoverContent className="w-[220px] p-0" align="start">
                <Command
                    filter={(value, search, keywords) => {
                        const extendValue = `${value} ${(keywords ?? []).join(' ')}`;
                        return extendValue.toLowerCase().includes(search.toLowerCase()) ? 1 : 0;
                    }}
                >
                    <CommandInput placeholder={`Cari ${label ?? ''}...`} />
                    <CommandList>
                        <CommandEmpty>Tidak ada data.</CommandEmpty>
                        {optionList.map((option, index) => {
                            const isLast = index === optionList.length - 1;

                            const renderItem = (item) => {
                                const isSelected = selectedValues.has(item.value);

                                return (
                                    <CommandItem
                                        key={item.value}
                                        value={`${item.label ?? ''} ${item.value}`}
                                        keywords={[String(item.value)]}
                                        onSelect={() => {
                                            if (isSelected) {
                                                selectedValues.delete(item.value);
                                            } else {
                                                selectedValues.add(item.value);
                                            }

                                            const filterValues = Array.from(selectedValues);
                                            column?.setFilterValue(filterValues.length ? filterValues : undefined);
                                        }}
                                    >
                                        <div
                                            className={cn(
                                                'border-primary mr-2 flex h-4 w-4 items-center justify-center rounded-sm border',
                                                isSelected
                                                    ? 'bg-primary text-primary-foreground'
                                                    : 'opacity-50 [&_svg]:invisible',
                                            )}
                                        >
                                            <Check className="text-primary-foreground" />
                                        </div>
                                        {item.emoji && <span className="-mt-1 h-4 w-4">{item.emoji}</span>}
                                        {item.type === 'image' && item.image && (
                                            <img
                                                alt={item.label ?? item.image}
                                                decoding="async"
                                                className="max-w-20 object-contain md:max-h-5"
                                                src={item.image}
                                            />
                                        )}
                                        <span>{item.label}</span>
                                        {item.count !== undefined && item.count !== 0 && (
                                            <Badge variant="secondary" className="ml-auto rounded-sm px-1 font-normal">
                                                {formatInteger(item.count)}
                                            </Badge>
                                        )}
                                    </CommandItem>
                                );
                            };

                            if (Array.isArray(option.items) && option.items.length > 0) {
                                return (
                                    <Fragment key={option.value ?? index}>
                                        <CommandGroup
                                            heading={
                                                <div className="flex items-center space-x-2">
                                                    {option.emoji && <span className="-mt-px mr-1.5">{option.emoji}</span>}
                                                    {option.type === 'image' && option.image && (
                                                        <img
                                                            alt={option.label ?? option.image}
                                                            decoding="async"
                                                            className="-mt-px max-w-20 object-contain md:max-h-5"
                                                            src={option.image}
                                                        />
                                                    )}
                                                    <span>{option.label}</span>
                                                </div>
                                            }
                                        >
                                            {option.items.map((item) => renderItem(item))}
                                        </CommandGroup>
                                        {!isLast && <CommandSeparator />}
                                    </Fragment>
                                );
                            }

                            return <Fragment key={option.value ?? index}>{renderItem(option)}</Fragment>;
                        })}
                    </CommandList>
                    {selectedValues.size > 0 && (
                        <>
                            <CommandSeparator />
                            <CommandGroup>
                                <CommandItem
                                    onSelect={() => column?.setFilterValue(undefined)}
                                    className="from-destructive/75 dark:from-destructive/50 to-destructive data-[selected=true]:from-destructive data-[selected=true]:to-destructive/90 data-[selected=true]:text-primary-foreground hover:data-[selected=true]:text-primary-foreground text-primary-foreground flex items-center justify-center bg-gradient-to-b text-center text-xs dark:bg-gradient-to-t"
                                >
                                    <XCircle className="text-primary-foreground -mr-1" />
                                    Hapus Filter
                                </CommandItem>
                            </CommandGroup>
                        </>
                    )}
                </Command>
            </PopoverContent>
        </Popover>
    );
}
