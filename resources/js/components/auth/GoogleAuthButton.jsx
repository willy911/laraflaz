import { Button } from '../ui/button.jsx';
import { cn } from '../../lib/utils.js';

/**
 * Ikon Google 4 warna — inline SVG (tanpa Google Identity SDK / script
 * eksternal, aman terhadap CSP yang tidak mengizinkan script Google).
 */
function GoogleIcon() {
    return (
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <path
                fill="#4285F4"
                d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92a5.06 5.06 0 0 1-2.2 3.32v2.76h3.56c2.08-1.92 3.28-4.74 3.28-8.09Z"
            />
            <path
                fill="#34A853"
                d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.56-2.76c-.98.66-2.23 1.06-3.72 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84A11 11 0 0 0 12 23Z"
            />
            <path
                fill="#FBBC05"
                d="M5.84 14.11a6.6 6.6 0 0 1 0-4.22V7.05H2.18a11 11 0 0 0 0 9.9l3.66-2.84Z"
            />
            <path
                fill="#EA4335"
                d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1A11 11 0 0 0 2.18 7.05l3.66 2.84C6.71 7.31 9.14 5.38 12 5.38Z"
            />
        </svg>
    );
}

/**
 * Tombol login/daftar dengan Google berupa tautan redirect biasa
 * (`/auth/google/redirect`). Full-width, gaya tombol outline, ikon inline.
 */
export default function GoogleAuthButton({ href, label, className }) {
    if (!href) {
        return null;
    }

    return (
        <Button
            asChild
            variant="outline"
            className={cn('w-full', className)}
        >
            <a href={href} rel="nofollow">
                <GoogleIcon />
                <span>{label}</span>
            </a>
        </Button>
    );
}

/** Pembatas "atau" di antara tombol Google dan form kredensial. */
export function AuthDivider({ label = 'atau' }) {
    return (
        <div className="relative">
            <div className="absolute inset-0 flex items-center" aria-hidden="true">
                <span className="w-full border-t border-border" />
            </div>
            <div className="relative flex justify-center">
                <span className="bg-card px-2 text-xs uppercase tracking-wide text-muted-foreground">
                    {label}
                </span>
            </div>
        </div>
    );
}
