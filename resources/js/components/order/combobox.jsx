import * as PopoverPrimitive from '@radix-ui/react-popover';
import { Check, ChevronDown } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { cn } from '../../lib/utils.js';
import { Button } from '../ui/button.jsx';
import { Command, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList } from '../ui/command.jsx';

/**
 * Normalisasi teks untuk pencarian: huruf kecil + buang diakritik.
 */
function normalizeText(value) {
    return String(value ?? '')
        .toLowerCase()
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '');
}

/**
 * Filter ketat: SEMUA kata kunci harus muncul sebagai substring (bukan fuzzy).
 * Dipakai combobox pencarian layanan agar "tiktok foll" tidak ikut
 * mengembalikan "Facebook Followers" hanya karena kecocokan huruf acak.
 */
function containsAllTokens(value, search) {
    const haystack = normalizeText(value);
    const tokens = normalizeText(search).split(/\s+/).filter(Boolean);

    if (tokens.length === 0) {
        return 1;
    }

    return tokens.every((token) => haystack.includes(token)) ? 1 : 0;
}

/**
 * Combobox sederhana meniru pola wuzzuser (Popover + cmdk Command):
 * trigger Button variant outline shadcn, pencarian di dalam popover, item
 * dengan ikon Check pada yang terpilih, teks kosong bila tidak ada data.
 *
 * API tidak berubah: options/value/onChange/placeholder/searchPlaceholder/
 * emptyText/disabled/id/className, plus opsi `requireQuery` untuk combobox
 * pencarian (daftar baru muncul setelah pengguna mengetik).
 *
 * Opsi boleh menyertakan `icon` (React node, mis. elemen lucide) yang
 * dirender sebelum label di daftar dan di trigger saat opsi terpilih.
 * Opsi tanpa `icon` tampil sama seperti sebelumnya.
 *
 * @param {Array<{value: string, label: string, icon?: React.ReactNode}>} options
 * @param {string} value nilai terpilih (dicocokkan ke options[].value)
 * @param {(value: string) => void} onChange dipanggil dengan options[].value
 * @param {boolean} requireQuery bila true, item tidak ditampilkan sebelum ada query
 * @param {boolean} strictFilter bila true, pencarian memakai pencocokan substring ketat
 */
export default function Combobox({
    options = [],
    value,
    onChange,
    placeholder,
    searchPlaceholder,
    emptyText,
    queryHint = 'Ketik untuk mencari...',
    requireQuery = false,
    strictFilter = false,
    disabled = false,
    id,
    className = '',
}) {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const contentRef = useRef(null);

    // Saat popover berada di dalam Radix Dialog, react-remove-scroll memasang
    // listener di document yang memblokir wheel/touchmove. Hentikan propagasi
    // di elemen popover agar scroll native CommandList tetap berjalan.
    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const element = contentRef.current;

        if (!element) {
            return undefined;
        }

        const stopPropagation = (event) => {
            event.stopPropagation();
        };

        element.addEventListener('wheel', stopPropagation, { passive: true });
        element.addEventListener('touchmove', stopPropagation, { passive: true });

        return () => {
            element.removeEventListener('wheel', stopPropagation);
            element.removeEventListener('touchmove', stopPropagation);
        };
    }, [open]);

    // Fokuskan input pencarian begitu popover terbuka. Di dalam Radix Dialog
    // (modal), FocusScope Dialog bisa merebut fokus kembali selama branch
    // FocusScope Popover belum terdaftar, sehingga fokus dicoba ulang tiap
    // frame sampai input benar-benar menjadi document.activeElement.
    // Berlaku juga di luar Dialog (frame pertama langsung berhasil).
    useEffect(() => {
        if (!open) {
            return undefined;
        }

        let frame = null;
        let attempts = 0;
        const maxAttempts = 20;

        const focusInput = () => {
            frame = null;

            const input = contentRef.current?.querySelector('[cmdk-input]');

            if (input) {
                if (document.activeElement !== input) {
                    input.focus({ preventScroll: true });
                }

                if (document.activeElement === input) {
                    return;
                }
            }

            attempts += 1;

            if (attempts < maxAttempts) {
                frame = window.requestAnimationFrame(focusInput);
            }
        };

        focusInput();

        return () => {
            if (frame !== null) {
                window.cancelAnimationFrame(frame);
            }
        };
    }, [open]);

    const selectedOption = options.find((option) => String(option.value) === String(value ?? ''));
    const waitingForQuery = requireQuery && query.trim() === '';

    const handleOpenChange = (nextOpen) => {
        setOpen(nextOpen);

        // Query direset saat popover ditutup agar daftar tidak otomatis
        // tampil penuh ketika dibuka kembali.
        if (!nextOpen) {
            setQuery('');
        }
    };

    return (
        <PopoverPrimitive.Root open={open} onOpenChange={handleOpenChange}>
            <PopoverPrimitive.Trigger asChild>
                <Button
                    type="button"
                    id={id}
                    role="combobox"
                    aria-expanded={open}
                    aria-haspopup="listbox"
                    variant="outline"
                    disabled={disabled}
                    className={cn(
                        'w-full min-w-0 max-w-full justify-between overflow-hidden font-normal',
                        !selectedOption && 'text-muted-foreground',
                        className,
                    )}
                >
                    <span className="flex min-w-0 flex-1 items-center gap-2 text-left">
                        {selectedOption?.icon}
                        <span className="min-w-0 flex-1 truncate">
                            {selectedOption ? selectedOption.label : placeholder}
                        </span>
                    </span>
                    <ChevronDown className="size-4 shrink-0 opacity-50" />
                </Button>
            </PopoverPrimitive.Trigger>
            <PopoverPrimitive.Portal>
                <PopoverPrimitive.Content
                    ref={contentRef}
                    align="start"
                    sideOffset={4}
                    collisionPadding={8}
                    onOpenAutoFocus={(event) => event.preventDefault()}
                    onWheel={(event) => event.stopPropagation()}
                    onTouchMove={(event) => event.stopPropagation()}
                    className="pointer-events-auto z-[60] flex max-h-[var(--radix-popover-content-available-height)] w-[var(--radix-popover-trigger-width)] flex-col overflow-hidden rounded-lg border bg-popover p-0 text-popover-foreground shadow-lg outline-none"
                >
                    <Command
                        filter={strictFilter ? containsAllTokens : undefined}
                        className="flex h-auto min-h-0 w-full flex-col overflow-hidden [&_[data-slot=command-input-wrapper]]:shrink-0"
                    >
                        <CommandInput
                            value={query}
                            onValueChange={setQuery}
                            placeholder={searchPlaceholder}
                            className="h-9 w-full bg-transparent px-0 py-0 text-sm outline-none placeholder:text-muted-foreground"
                        />
                        <CommandList className="min-h-0 max-h-[300px] overflow-x-hidden overflow-y-auto overscroll-contain">
                            {waitingForQuery ? (
                                <div className="px-3 py-6 text-center text-sm text-muted-foreground">
                                    {queryHint}
                                </div>
                            ) : (
                                <>
                                    <CommandEmpty className="py-6 text-center text-sm text-muted-foreground">
                                        {emptyText}
                                    </CommandEmpty>
                                    <CommandGroup className="p-1">
                                        {options.map((option) => {
                                            const isSelected =
                                                String(option.value) === String(value ?? '');
                                            // cmdk memfilter berdasarkan `value` item, jadi isi
                                            // dengan label (pola wuzzuser kategori) + value asli
                                            // agar label unik tetap bisa dicari walau sama.
                                            const itemValue =
                                                String(option.value) === String(option.label)
                                                    ? String(option.label)
                                                    : `${option.label} ${option.value}`;

                                            return (
                                                <CommandItem
                                                    key={String(option.value)}
                                                    value={itemValue}
                                                    className="flex cursor-pointer items-center gap-2 rounded-md px-3 py-2 text-sm data-[selected=true]:bg-accent data-[selected=true]:text-accent-foreground aria-selected:bg-accent aria-selected:text-accent-foreground"
                                                    onSelect={() => {
                                                        onChange(option.value);
                                                        setOpen(false);
                                                    }}
                                                >
                                                    {option.icon}
                                                    <span className="min-w-0 flex-1">{option.label}</span>
                                                    <Check
                                                        className={cn(
                                                            'ml-auto size-4 shrink-0',
                                                            isSelected ? 'text-foreground opacity-100' : 'opacity-0',
                                                        )}
                                                    />
                                                </CommandItem>
                                            );
                                        })}
                                    </CommandGroup>
                                </>
                            )}
                        </CommandList>
                    </Command>
                </PopoverPrimitive.Content>
            </PopoverPrimitive.Portal>
        </PopoverPrimitive.Root>
    );
}
