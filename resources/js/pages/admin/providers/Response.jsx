import { Head, Link, usePage } from '@inertiajs/react';
import { Code2, Eye, Filter, RotateCcw } from 'lucide-react';
import { useMemo, useState } from 'react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '../../../components/ui/dialog.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { formatDateTime, formatInteger } from '../../../lib/utils.js';

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

const LOG_PREVIEW_MAX = 60;

/**
 * Tampilkan nilai apa adanya; null/undefined/string kosong menjadi "-".
 */
export function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

/**
 * Format referensi ID dengan prefix "#"; kosong menjadi "-".
 */
export function formatReference(id) {
    if (id === null || id === undefined || id === '') {
        return '-';
    }

    return `#${id}`;
}

/**
 * Nama utama, fallback ke "#id", lalu "-".
 */
export function formatNameOrId(name, id) {
    if (name !== null && name !== undefined && name !== '') {
        return name;
    }

    return formatReference(id);
}

/**
 * true bila logs tidak berisi data (null, undefined, string kosong, array/objek kosong).
 */
export function isEmptyLogs(logs) {
    if (logs === null || logs === undefined || logs === '') {
        return true;
    }

    if (Array.isArray(logs)) {
        return logs.length === 0;
    }

    if (typeof logs === 'object') {
        return Object.keys(logs).length === 0;
    }

    return false;
}

/**
 * Preview logs satu baris (JSON.stringify) terpotong; kosong menjadi "".
 */
export function formatLogPreview(logs) {
    if (isEmptyLogs(logs)) {
        return '';
    }

    let text;

    try {
        text = JSON.stringify(logs);
    } catch {
        text = String(logs);
    }

    if (typeof text !== 'string' || text === '') {
        return '';
    }

    return text.length > LOG_PREVIEW_MAX ? `${text.slice(0, LOG_PREVIEW_MAX)}…` : text;
}

/**
 * Isi dialog log terformat (pretty JSON); kosong/tidak bisa diserialisasi tetap aman.
 */
export function formatLogJson(logs) {
    if (isEmptyLogs(logs)) {
        return 'Tidak ada log.';
    }

    try {
        return JSON.stringify(logs, null, 2) ?? 'Tidak ada log.';
    } catch {
        return String(logs);
    }
}

function buildLabelMap(options) {
    const map = {};

    (Array.isArray(options) ? options : []).forEach((item) => {
        if (item && typeof item === 'object' && item.value !== undefined && item.value !== null) {
            map[item.value] = item.label ?? item.value;
        } else if (typeof item === 'string' && item !== '') {
            map[item] = item;
        }
    });

    return map;
}

export default function ProviderResponsesIndex({ responses, filters = {}, types = [], statuses = [] }) {
    const page = usePage();
    const basePath = (page.url ?? '/admin/services/providers/response').split('?')[0];
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ action: basePath });
    const [logOpen, setLogOpen] = useState(false);
    const [selectedLog, setSelectedLog] = useState(null);

    const typeLabels = useMemo(() => buildLabelMap(types), [types]);
    const statusLabels = useMemo(() => buildLabelMap(statuses), [statuses]);

    const openLog = (logs) => {
        setSelectedLog(logs ?? null);
        setLogOpen(true);
    };

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="whitespace-nowrap font-medium">{displayValue(row.original.id)}</span>,
            width: '70px',
        },
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Tanggal/Waktu',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal/Waktu" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">{formatDateTime(row.original.created_at)}</span>
            ),
        },
        {
            id: 'type',
            accessorKey: 'type',
            headerName: 'Tipe',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tipe" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap">{typeLabels[row.original.type] ?? displayValue(row.original.type)}</span>
            ),
        },
        {
            id: 'username',
            accessorKey: 'username',
            headerName: 'User',
            header: ({ column }) => <DataTableColumnHeader column={column} title="User" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">
                    {formatNameOrId(row.original.username, row.original.user_id)}
                </span>
            ),
        },
        {
            id: 'provider_name',
            accessorKey: 'provider_name',
            headerName: 'Provider',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Provider" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">
                    {formatNameOrId(row.original.provider_name, row.original.service_provider_id)}
                </span>
            ),
        },
        {
            id: 'service_name',
            accessorKey: 'service_name',
            headerName: 'Layanan',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Layanan" />,
            cell: ({ row }) => (
                <span className="block max-w-[260px] truncate text-muted-foreground" title={row.original.service_name ?? ''}>
                    {formatNameOrId(row.original.service_name, row.original.service_id)}
                </span>
            ),
        },
        {
            id: 'order_id',
            accessorKey: 'order_id',
            headerName: 'Order',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Order" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">{formatReference(row.original.order_id)}</span>
            ),
        },
        {
            id: 'order_refill_id',
            accessorKey: 'order_refill_id',
            headerName: 'Refill',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Refill" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">
                    {formatReference(row.original.order_refill_id)}
                </span>
            ),
        },
        {
            id: 'order_cancel_id',
            accessorKey: 'order_cancel_id',
            headerName: 'Cancel',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Cancel" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">
                    {formatReference(row.original.order_cancel_id)}
                </span>
            ),
        },
        {
            id: 'status',
            accessorKey: 'status',
            headerName: 'Status',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Status" />,
            cell: ({ row }) => {
                const status = row.original.status;
                const variant = status === 'success' ? 'green' : status === 'fail' ? 'red' : 'secondary';

                return (
                    <Badge variant={variant} className="whitespace-nowrap">
                        {statusLabels[status] ?? displayValue(status)}
                    </Badge>
                );
            },
            width: '100px',
        },
        {
            id: 'logs',
            accessorKey: 'logs',
            headerName: 'Log',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Log" />,
            enableSorting: false,
            cell: ({ row }) => {
                const logs = row.original.logs;

                if (isEmptyLogs(logs)) {
                    return <span className="text-muted-foreground">-</span>;
                }

                return (
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="h-7 max-w-[220px] justify-start gap-1.5 px-2"
                        onClick={() => openLog(logs)}
                        title="Lihat log respon API"
                    >
                        <Code2 className="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                        <span className="truncate font-mono text-xs">{formatLogPreview(logs)}</span>
                    </Button>
                );
            },
        },
    ];

    return (
        <AdminLayout
            title="Respon API Provider"
            breadcrumbs={[{ label: 'API' }, { label: 'Respon API', href: basePath }]}
        >
            <Head title="Respon API Provider" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Respon API Provider</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {responses?.total
                            ? `${formatInteger(responses.total)} log ditemukan.`
                            : 'Riwayat respon API provider (read-only).'}
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Respon API</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-52 flex-1 gap-2">
                                <Label htmlFor="provider-response-search">Cari</Label>
                                <Input
                                    id="provider-response-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Kata kunci…"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-56 gap-2">
                                <Label htmlFor="provider-response-type">Tipe</Label>
                                <select
                                    id="provider-response-type"
                                    name="type"
                                    defaultValue={filters.type ?? ''}
                                    className={SELECT_CLASS}
                                >
                                    <option value="">Semua</option>
                                    {types.map((type) => (
                                        <option key={type.value} value={type.value}>
                                            {type.label ?? type.value}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-36 gap-2">
                                <Label htmlFor="provider-response-status">Status</Label>
                                <select
                                    id="provider-response-status"
                                    name="status"
                                    defaultValue={filters.status ?? ''}
                                    className={SELECT_CLASS}
                                >
                                    <option value="">Semua</option>
                                    {statuses.map((status) => (
                                        <option key={status.value} value={status.value}>
                                            {status.label ?? status.value}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="provider-response-date-from">Dari Tanggal</Label>
                                <Input
                                    id="provider-response-date-from"
                                    name="date_from"
                                    type="date"
                                    defaultValue={filters.date_from ?? ''}
                                />
                            </div>
                            <div className="grid w-40 gap-2">
                                <Label htmlFor="provider-response-date-to">Sampai Tanggal</Label>
                                <Input
                                    id="provider-response-date-to"
                                    name="date_to"
                                    type="date"
                                    defaultValue={filters.date_to ?? ''}
                                />
                            </div>
                            <Button type="submit" size="sm">
                                <Filter className="h-4 w-4" aria-hidden="true" />
                                Filter
                            </Button>
                            <Button type="button" variant="outline" size="sm" asChild>
                                <Link href={basePath}>
                                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                    Reset
                                </Link>
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <DataTable
                    title="Respon API Provider"
                    columns={columns}
                    tableData={responses}
                    isLoading={loading}
                    emptyText="Belum ada log respon API provider."
                    showSearch={false}
                    showFilterToggle={false}
                    showRowsPerPage={false}
                    storageKey="table_provider_responses_index"
                />
            </div>

            <Dialog open={logOpen} onOpenChange={setLogOpen}>
                <DialogContent className="w-full sm:max-w-3xl">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Eye className="h-4 w-4" aria-hidden="true" />
                            Log Respon API
                        </DialogTitle>
                        <DialogDescription />
                    </DialogHeader>
                    <pre className="max-h-[65vh] overflow-auto rounded-lg bg-muted/40 p-4 font-mono text-xs whitespace-pre-wrap break-all">
                        {formatLogJson(selectedLog)}
                    </pre>
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
