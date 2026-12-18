import { cn } from '../../lib/utils.js';

function clampProgress(value) {
    const numeric = Number(value);

    if (!Number.isFinite(numeric)) {
        return 0;
    }

    return Math.min(100, Math.max(0, numeric));
}

function Progress({ className, value = 0, variant = '', ...props }) {
    const clamped = clampProgress(value);

    return (
        <div
            data-slot="progress"
            role="progressbar"
            aria-valuemin={0}
            aria-valuemax={100}
            aria-valuenow={clamped}
            className={cn(
                'relative h-2 w-full overflow-hidden rounded-full',
                variant === 'info' ? 'bg-blue-400/20' : 'bg-primary/20',
                className,
            )}
            {...props}
        >
            <div
                data-slot="progress-indicator"
                className={cn(
                    'h-full w-full flex-1 transition-all',
                    variant === 'info'
                        ? 'bg-gradient-to-b from-blue-400/75 to-blue-500 text-primary-foreground shadow-md hover:from-blue-400 hover:to-blue-600 dark:bg-gradient-to-t dark:from-blue-400/50 dark:hover:to-blue-500/40'
                        : 'bg-primary',
                )}
                style={{ transform: `translateX(-${100 - clamped}%)` }}
            />
        </div>
    );
}

export { Progress };
