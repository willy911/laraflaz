import * as React from 'react';
import { Check, Minus } from 'lucide-react';

import { cn } from '../../lib/utils.js';

/**
 * Checkbox kompatibel API wuzzuser:
 * - `checked` boleh boolean atau string `'indeterminate'`
 * - `onCheckedChange(value: boolean)` dipanggil saat nilai berubah
 *
 * Memakai `<input type="checkbox">` native yang di-style shadcn, dengan
 * `indeterminate` diset lewat ref.
 */
const Checkbox = React.forwardRef(function Checkbox(
    { className, checked = false, onCheckedChange, disabled = false, onChange, ...props },
    ref,
) {
    const inputRef = React.useRef(null);
    const isIndeterminate = checked === 'indeterminate';

    React.useImperativeHandle(ref, () => inputRef.current);

    React.useEffect(() => {
        if (inputRef.current) {
            inputRef.current.indeterminate = isIndeterminate;
        }
    }, [isIndeterminate]);

    return (
        <span
            data-slot="checkbox-wrapper"
            className={cn('relative inline-flex size-4 shrink-0 items-center justify-center align-middle', className)}
        >
            <input
                ref={inputRef}
                type="checkbox"
                data-slot="checkbox"
                checked={isIndeterminate ? false : Boolean(checked)}
                disabled={disabled}
                aria-checked={isIndeterminate ? 'mixed' : Boolean(checked)}
                onChange={(event) => {
                    onChange?.(event);
                    onCheckedChange?.(event.target.checked);
                }}
                className={cn(
                    'peer size-4 shrink-0 cursor-pointer appearance-none rounded-sm border border-input bg-transparent shadow-xs transition-[color,box-shadow] outline-none',
                    'checked:border-primary checked:bg-primary',
                    '[&:indeterminate]:border-primary [&:indeterminate]:bg-primary',
                    'focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50',
                    'aria-invalid:border-destructive aria-invalid:ring-destructive/20 dark:aria-invalid:ring-destructive/40',
                    'disabled:cursor-not-allowed disabled:opacity-50',
                )}
                {...props}
            />
            <span className="pointer-events-none absolute inset-0 flex items-center justify-center text-primary-foreground">
                {isIndeterminate ? (
                    <Minus className="size-3" strokeWidth={3} />
                ) : checked ? (
                    <Check className="size-3" strokeWidth={3} />
                ) : null}
            </span>
        </span>
    );
});

export { Checkbox };
