import { Head, usePage } from '@inertiajs/react';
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
import { DataTable } from '../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../components/datatable/data-table-column-header.jsx';
import ServiceDetailDialog from '../../components/service/ServiceDetailDialog.jsx';
import { Badge } from '../../components/ui/badge.jsx';
import { Button } from '../../components/ui/button.jsx';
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
import useLiveFilterForm from '../../hooks/useLiveFilterForm.js';
import { cn } from '../../lib/utils.js';
import GuestLayout from '../../Layouts/GuestLayout.jsx';
import UserLayout from '../../Layouts/UserLayout.jsx';
import {
    ALL_SELECT_VALUE,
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

    const columns = [
        {
            id: 'service_id',
            accessorKey: 'service_id',
            headerName: 'ID Layanan',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID Layanan" />,
            cell: ({ row }) => {
                const log = row.original;

                if (log.service_available && log.service_id !== null && log.service_id !== '') {
                    return (
                        <Button
                            type="button"
                            size="sm"
                            className="w-full"
                            onClick={() =>
                                setSelectedService({
                                    id: log.service_id,
                                    name: log.name,
                                })
                            }
                        >
                            <Eye />
                            {log.service_id}
                        </Button>
                    );
                }

                return (
                    <Button variant="secondary" size="sm" className="w-full" disabled>
                        <Eye />
                        {displayValue(log.service_id)}
                    </Button>
                );
            },
            width: '140px',
        },
        {
            id: 'name',
            accessorKey: 'name',
            headerName: 'Service Name',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Service Name" />,
            cell: ({ row }) => <span className="whitespace-normal">{displayValue(row.original.name)}</span>,
        },
        {
            id: 'update_type',
            accessorKey: 'update_type',
            headerName: 'Update Type',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Update Type" />,
            cell: ({ row }) => <TypeBadge log={row.original} />,
        },
        {
            id: 'note',
            accessorKey: 'note',
            headerName: 'Note',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Note" />,
            cell: ({ row }) => <span className="whitespace-normal">{displayValue(row.original.note)}</span>,
        },
        {
            id: 'updated_at',
            accessorKey: 'updated_at',
            headerName: 'Tanggal/Waktu',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal/Waktu" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap">{formatTanggalIndonesia(row.original.updated_at)}</span>
            ),
        },
    ];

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
                    <CardContent>
                        <DataTable
                            title={null}
                            columns={columns}
                            tableData={logs}
                            isLoading={loading}
                            card={false}
                            storageKey="table_guest_service_log"
                            emptyText="Belum ada log layanan yang cocok."
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            getRowId={(row, index) => String(row?.id ?? index)}
                        />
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
