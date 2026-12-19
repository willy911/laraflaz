import { Head, Link, usePage } from '@inertiajs/react';
import {
    AlertCircle,
    ArrowDownCircle,
    ArrowUpCircle,
    CheckCircle,
    CircleDot,
    Clock,
    Eye,
    Filter,
    PlusCircle,
    RotateCcw,
} from 'lucide-react';
import { useRef, useState } from 'react';
import ServiceDetailDialog from '../../components/service/ServiceDetailDialog.jsx';
import TableLoadingOverlay from '../../components/table-loading-overlay.jsx';
import { Badge } from '../../components/ui/badge.jsx';
import { Button, buttonVariants } from '../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card.jsx';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '../../components/ui/dialog.jsx';
import { Label } from '../../components/ui/label.jsx';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '../../components/ui/select.jsx';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '../../components/ui/table.jsx';
import useLiveFilterForm from '../../hooks/useLiveFilterForm.js';
import { cn } from '../../lib/utils.js';
import GuestLayout from '../../Layouts/GuestLayout.jsx';
import UserLayout from '../../Layouts/UserLayout.jsx';
import {
    ALL_SELECT_VALUE,
    cleanPageLabel,
    formatTanggalIndonesia,
    fromSelectValue,
    toSelectValue,
} from './_shared.js';

// Peta badge mengikuti `page/service-log.php` CI (kunci = update_type).
const TYPE_BADGES = {
    'NEW SERVICE': { variant: 'green', Icon: PlusCircle },
    ACTIVATED: { variant: 'green', Icon: CheckCircle },
    DISABLED: { variant: 'red', Icon: AlertCircle },
    DELETED: { variant: 'red', Icon: AlertCircle },
    'PRICE INCREASE': { variant: 'amber', Icon: ArrowUpCircle },
    'PRICE DECREASE': { variant: 'blue', Icon: ArrowDownCircle },
    'MIN CHANGE': { variant: 'blue', Icon: CircleDot },
    'MAX CHANGE': { variant: 'blue', Icon: CircleDot },
};

const HEAD_CELL = 'text-xs font-medium uppercase tracking-wide text-muted-foreground';

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

function TypeBadge({ log }) {
    const label = log.type ?? log.update_type ?? '-';
    const badge = TYPE_BADGES[String(log.update_type)];

    if (!badge) {
        return <>{label}</>;
    }

    const Icon = badge.Icon;

    return (
        <Badge variant={badge.variant}>
            <Icon aria-hidden="true" />
            {label}
        </Badge>
    );
}

function PaginationLinks({ links }) {
    return (
        <nav className="flex flex-wrap items-center gap-1" aria-label="Pagination log layanan">
            {links.map((link, index) =>
                link.url ? (
                    <Link
                        key={`${index}-${link.label}`}
                        href={link.url}
                        preserveState
                        preserveScroll
                        aria-current={link.active ? 'page' : undefined}
                        className={cn(
                            buttonVariants({ variant: link.active ? 'default' : 'outline', size: 'sm' }),
                            'min-w-8',
                        )}
                    >
                        {cleanPageLabel(link.label)}
                    </Link>
                ) : (
                    <span
                        key={`${index}-${link.label}`}
                        aria-disabled="true"
                        className={cn(
                            buttonVariants({ variant: 'ghost', size: 'sm' }),
                            'pointer-events-none min-w-8 opacity-50',
                        )}
                    >
                        {cleanPageLabel(link.label)}
                    </span>
                ),
            )}
        </nav>
    );
}

/**
 * Log Layanan — presentasi Tailwind + shadcn (pola wuzzuser: header halaman,
 * Card filter/dialog, Card tabel, Badge status). Filter baris/tipe memakai
 * `useLiveFilterForm` (submit via FormData, `preserveUrl: true`) sehingga
 * URL browser tidak berubah saat memfilter.
 */
export default function ServiceLog({ logs, filters = {}, rowsOptions = [10, 25, 50, 100], typeOptions = [] }) {
    const page = usePage();
    const { auth } = page.props;
    const isUser = Boolean(auth?.user);
    const Layout = isUser ? UserLayout : GuestLayout;
    const pathname = (page.url ?? '').split('?')[0] || '/page/service-log';

    const rows = logs?.data ?? [];
    const links = logs?.links ?? [];

    const [limit, setLimit] = useState(filters?.rows ? String(filters.rows) : '20');
    const [type, setType] = useState(filters?.type ?? '');
    const [filterOpen, setFilterOpen] = useState(false);
    const [selectedService, setSelectedService] = useState(null);

    // Hook live-filter: submit via FormData tanpa mengubah URL browser.
    const { formRef, loading, onSubmit, onChange, submitNow } = useLiveFilterForm({
        action: pathname,
    });

    // Nilai rows/type disimpan di hidden input uncontrolled agar langsung
    // terbaca FormData saat submitNow dipanggil pada handler yang sama.
    const rowsInputRef = useRef(null);
    const typeInputRef = useRef(null);

    const applyLimit = (value) => {
        const next = String(value);
        setLimit(next);

        if (rowsInputRef.current) {
            rowsInputRef.current.value = next;
        }

        submitNow();
    };

    const applyType = (value) => {
        const next = fromSelectValue(value) ?? '';
        setType(next);

        if (typeInputRef.current) {
            typeInputRef.current.value = next;
        }

        submitNow();
    };

    const resetFilters = () => {
        setLimit('20');
        setType('');

        if (rowsInputRef.current) {
            rowsInputRef.current.value = '20';
        }

        if (typeInputRef.current) {
            typeInputRef.current.value = '';
        }

        submitNow();
    };

    return (
        <Layout>
            <Head title="Log Layanan" />

            <div className={cn('space-y-6', !isUser && 'mx-auto w-full max-w-7xl px-4 py-8')}>
                <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div className="space-y-1">
                        <h1 className="text-2xl font-semibold tracking-tight md:text-3xl">Log Layanan</h1>
                        <p className="text-sm text-muted-foreground">
                            Riwayat perubahan layanan beserta tipe pembaruan dan catatannya.
                        </p>
                    </div>
                    <Button onClick={() => setFilterOpen(true)} className="w-full sm:w-auto">
                        <Filter />
                        Filter Data
                    </Button>
                </div>

                <Dialog open={filterOpen} onOpenChange={setFilterOpen}>
                    <DialogContent className="sm:max-w-2xl">
                        <DialogHeader>
                            <DialogTitle className="flex items-center gap-2">
                                <Filter className="size-4 text-primary" aria-hidden="true" />
                                Filter Data
                            </DialogTitle>
                            <DialogDescription>
                                Pilih jumlah baris dan tipe pembaruan yang ingin ditampilkan.
                            </DialogDescription>
                        </DialogHeader>

                        <form
                            ref={formRef}
                            onSubmit={onSubmit}
                            onChange={onChange}
                            className="space-y-4"
                        >
                            <input ref={rowsInputRef} type="hidden" name="rows" defaultValue={limit} />
                            <input ref={typeInputRef} type="hidden" name="type" defaultValue={type} />
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div
                                    className="grid gap-2"
                                    onChange={(event) => event.stopPropagation()}
                                >
                                    <Label htmlFor="service-log-rows">Baris</Label>
                                    <Select value={String(limit)} onValueChange={applyLimit}>
                                        <SelectTrigger id="service-log-rows">
                                            <SelectValue placeholder="Jumlah baris" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {rowsOptions.map((option) => (
                                                <SelectItem key={option} value={String(option)}>
                                                    {option}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div
                                    className="grid gap-2"
                                    onChange={(event) => event.stopPropagation()}
                                >
                                    <Label htmlFor="service-log-type">Tipe</Label>
                                    <Select
                                        value={toSelectValue(type)}
                                        onValueChange={applyType}
                                    >
                                        <SelectTrigger id="service-log-type">
                                            <SelectValue placeholder="Tipe pembaruan" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value={ALL_SELECT_VALUE}>Semua</SelectItem>
                                            {typeOptions.map((option) => (
                                                <SelectItem key={option.value} value={String(option.value)}>
                                                    {option.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                            </div>

                            <DialogFooter>
                                <Button type="button" variant="outline" onClick={resetFilters}>
                                    <RotateCcw />
                                    Reset
                                </Button>
                                <Button type="submit">
                                    <Filter />
                                    Filter
                                </Button>
                            </DialogFooter>
                        </form>
                    </DialogContent>
                </Dialog>

                <Card className="shadow-sm">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <Clock className="size-4 text-primary" aria-hidden="true" />
                            Service Update Log
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <TableLoadingOverlay loading={loading}>
                            {rows.length === 0 ? (
                                <p className="py-8 text-center text-sm text-muted-foreground">
                                    Belum ada log layanan yang cocok.
                                </p>
                            ) : (
                                <>
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead className={HEAD_CELL}>ID Layanan</TableHead>
                                            <TableHead className={HEAD_CELL}>Service Name</TableHead>
                                            <TableHead className={HEAD_CELL}>Update Type</TableHead>
                                            <TableHead className={HEAD_CELL}>Note</TableHead>
                                            <TableHead className={HEAD_CELL}>Tanggal/Waktu</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {rows.map((row) => (
                                            <TableRow key={row.id}>
                                                <TableCell>
                                                    {row.service_available &&
                                                    row.service_id !== null &&
                                                    row.service_id !== '' ? (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            className="w-full"
                                                            onClick={() =>
                                                                setSelectedService({
                                                                    id: row.service_id,
                                                                    name: row.name,
                                                                })
                                                            }
                                                        >
                                                            <Eye />
                                                            {row.service_id}
                                                        </Button>
                                                    ) : (
                                                        <Button
                                                            variant="secondary"
                                                            size="sm"
                                                            className="w-full"
                                                            disabled
                                                        >
                                                            <Eye />
                                                            {displayValue(row.service_id)}
                                                        </Button>
                                                    )}
                                                </TableCell>
                                                <TableCell className="whitespace-normal">
                                                    {displayValue(row.name)}
                                                </TableCell>
                                                <TableCell>
                                                    <TypeBadge log={row} />
                                                </TableCell>
                                                <TableCell className="whitespace-normal">
                                                    {displayValue(row.note)}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    {formatTanggalIndonesia(row.updated_at)}
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>

                                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                    {links.length > 0 && <PaginationLinks links={links} />}
                                    {typeof logs?.total === 'number' && (
                                        <p className="text-sm text-muted-foreground">Total data: {logs.total}</p>
                                    )}
                                </div>
                            </>
                        )}
                        </TableLoadingOverlay>
                    </CardContent>
                </Card>
            </div>

            <ServiceDetailDialog
                service={selectedService}
                open={Boolean(selectedService)}
                onOpenChange={(open) => {
                    if (!open) {
                        setSelectedService(null);
                    }
                }}
            />
        </Layout>
    );
}
