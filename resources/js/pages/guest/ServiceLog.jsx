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
    XCircle,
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
import AdminLayout from '../../Layouts/AdminLayout.jsx';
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
    'REFILL ENABLED': { variant: 'green', Icon: RotateCcw },
    'REFILL DISABLED': { variant: 'red', Icon: RotateCcw },
    'CANCEL ENABLED': { variant: 'green', Icon: XCircle },
    'CANCEL DISABLED': { variant: 'red', Icon: XCircle },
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

function readUrlQueryParams(url) {
    try {
        const raw = typeof url === 'string' ? url : '';
        const queryIndex = raw.indexOf('?');

        if (queryIndex === -1) {
            return new URLSearchParams();
        }

        return new URLSearchParams(raw.slice(queryIndex + 1).split('#')[0]);
    } catch {
        return new URLSearchParams();
    }
}

/**
 * Log Layanan — presentasi Tailwind + shadcn (pola wuzzuser: header halaman,
 * Card filter/dialog, Card tabel, Badge status). Filter baris/tipe, sorting,
 * dan pagination memakai `useLiveFilterForm().submitParams` (fetch JSON Inertia
 * in-place) sehingga URL browser tidak berubah dan tidak ada kunjungan Inertia.
 */
export default function ServiceLog({ logs, filters = {}, rowsOptions = [10, 25, 50, 100], typeOptions = [] }) {
    const page = usePage();
    const { auth } = page.props;
    const isAdmin = Boolean(auth?.admin);
    const isUser = !isAdmin && Boolean(auth?.user);
    const Layout = isAdmin ? AdminLayout : isUser ? UserLayout : GuestLayout;
    const pathname = (page.url ?? '').split('?')[0] || (isAdmin ? '/admin/service-log' : '/service-log');
    const layoutProps = isAdmin
        ? {
              title: 'Service Log',
              breadcrumbs: [
                  { label: 'Layanan', href: '/admin/service' },
                  { label: 'Service Log', href: '/admin/service-log' },
              ],
          }
        : {};

    const queryRef = useRef(null);

    if (queryRef.current === null) {
        const urlParams = readUrlQueryParams(page.url);

        queryRef.current = {
            rows: filters?.rows ? String(filters.rows) : '20',
            type: filters?.type ?? '',
            sort: urlParams.get('sort') ?? '',
            direction: urlParams.get('direction') ?? '',
            page: urlParams.get('page') ?? '',
        };
    }

    const [limit, setLimit] = useState(() => queryRef.current.rows);
    const [type, setType] = useState(() => queryRef.current.type);
    const [filterOpen, setFilterOpen] = useState(false);
    const [selectedService, setSelectedService] = useState(null);

    // Hook live-filter: kirim params eksplisit tanpa mengubah URL browser.
    const { loading, submitParams } = useLiveFilterForm({
        action: pathname,
    });

    const commitQuery = (patch) => {
        const next = { ...queryRef.current, ...patch };
        queryRef.current = next;
        submitParams({
            rows: next.rows,
            type: next.type,
            sort: next.sort,
            direction: next.direction,
            page: next.page,
        });
    };

    const applyLimit = (value) => {
        const next = String(value);
        setLimit(next);
        commitQuery({ rows: next, page: '' });
    };

    const applyType = (value) => {
        const next = fromSelectValue(value) ?? '';
        setType(next);
        commitQuery({ type: next, page: '' });
    };

    const resetFilters = () => {
        setLimit('20');
        setType('');
        commitQuery({ rows: '20', type: '', page: '' });
    };

    const handleFilterSubmit = (event) => {
        event?.preventDefault?.();
        commitQuery({ rows: String(limit), type, page: '' });
    };

    const handleServerQueryChange = (changes) => {
        if (!changes || typeof changes !== 'object') {
            return;
        }

        const patch = {};

        ['sort', 'direction', 'page'].forEach((key) => {
            if (Object.prototype.hasOwnProperty.call(changes, key)) {
                const value = changes[key];
                patch[key] = value === null || value === undefined ? '' : String(value);
            }
        });

        commitQuery(patch);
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
        <Layout {...layoutProps}>
            <Head title="Log Layanan" />

            <div className={cn('space-y-6', !isAdmin && !isUser && 'mx-auto w-full max-w-7xl px-4 py-8')}>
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

                        <form onSubmit={handleFilterSubmit} className="space-y-4">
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
                            onServerQueryChange={handleServerQueryChange}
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
