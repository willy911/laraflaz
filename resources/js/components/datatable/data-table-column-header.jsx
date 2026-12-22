import { ArrowDown, ArrowUp, ArrowUpDown } from 'lucide-react';

import { cn } from '../../lib/utils.js';
import { Button } from '../ui/button.jsx';

export function DataTableColumnHeader({ column, title, className }) {
    if (!column.getCanSort()) {
        return <div className={cn('text-[13px]', className)}>{title}</div>;
    }

    const sorted = column.getIsSorted();

    return (
        <div className={cn('flex items-center space-x-2', className)}>
            <Button
                variant="ghost"
                size="sm"
                className="data-[state=open]:bg-accent dark:hover:bg-muted/0 -ml-3 flex h-8 w-full justify-between text-[13px]"
                onClick={() => column.toggleSorting(sorted === 'asc')}
            >
                <span>{title}</span>
                {sorted === 'desc' ? (
                    <ArrowDown className="h-4 w-4" />
                ) : sorted === 'asc' ? (
                    <ArrowUp className="h-4 w-4" />
                ) : (
                    <ArrowUpDown className="text-muted-foreground h-4 w-4" />
                )}
            </Button>
        </div>
    );
}
