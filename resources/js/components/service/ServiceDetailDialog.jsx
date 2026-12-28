import { BarChart3, History, Timer } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { formatDurationRecent, formatInteger, toPlainText } from '../../pages/guest/_shared.js';
import { DataTable } from '../datatable/data-table.jsx';
import { DataTableColumnHeader } from '../datatable/data-table-column-header.jsx';
import { Badge } from '../ui/badge.jsx';
import { Button } from '../ui/button.jsx';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '../ui/dialog.jsx';
import { Separator } from '../ui/separator.jsx';

const DETAIL_ERROR = 'Gagal memuat detail layanan.';

const STATUS_ROWS = [
    { key: 'pending', label: 'Pending', variant: 'amber' },
    { key: 'in_progress', label: 'In Progress', variant: 'blue' },
    { key: 'processing', label: 'Processing', variant: 'green' },
    { key: 'success', label: 'Success', variant: 'green' },
    { key: 'partial', label: 'Partial', variant: 'secondary' },
    { key: 'error', label: 'Error', variant: 'red' },
];

/**
 * Dialog detail layanan bersama (dipakai `PriceList` dan `Monitoring`).
 * Konten dimuat dari `GET /request/service/service_description?id=...`
 * (`LegacyServiceAjaxController::serviceDescription`) dan dirender
 * terstruktur dari `msg` (stats/recent_success/average_time); `html` legacy
 * sengaja tidak dirender karena memiliki tiga label "Average Time" duplikat.
 */
export default function ServiceDetailDialog({ service = null, open = false, onOpenChange }) {
    const [detailMsg, setDetailMsg] = useState(null);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState('');
    const detailRequestRef = useRef(0);
    const serviceId = service?.id;

    useEffect(() => {
        const requestId = detailRequestRef.current + 1;
        detailRequestRef.current = requestId;
        setDetailMsg(null);
        setDetailError('');
        setDetailLoading(false);

        if (!open || serviceId === null || serviceId === undefined || serviceId === '') {
            return undefined;
        }

        setDetailLoading(true);

        const load = async () => {
            try {
                const response = await fetch(
                    `/request/service/service_description?id=${encodeURIComponent(serviceId)}`,
                    {
                        credentials: 'same-origin',
                        headers: { Accept: 'application/json' },
                    },
                );
                const data = await response.json();

                if (detailRequestRef.current !== requestId) {
                    return;
                }

                if (data && typeof data === 'object' && data.msg && typeof data.msg === 'object') {
                    setDetailMsg(data.msg);
                } else if (
                    data &&
                    typeof data === 'object' &&
                    typeof data.msg === 'string' &&
                    data.msg.trim() !== ''
                ) {
                    setDetailError(data.msg.trim());
                } else {
                    // Termasuk string JSON "Not found" CI untuk id tak dikenal.
                    setDetailError(
                        typeof data === 'string' && data.trim() !== '' ? data.trim() : DETAIL_ERROR,
                    );
                }
            } catch {
                if (detailRequestRef.current === requestId) {
                    setDetailError(DETAIL_ERROR);
                }
            } finally {
                if (detailRequestRef.current === requestId) {
                    setDetailLoading(false);
                }
            }
        };

        load();

        return () => {
            detailRequestRef.current += 1;
        };
    }, [open, serviceId]);

    const detail = detailMsg ?? {};
    const fallbackRefill = detail.refill ?? (detail.is_refill ? 'Ya' : 'Tidak');
    const fallbackCancel = detail.cancel ?? (detail.is_cancel ? 'Ya' : 'Tidak');
    const fallbackDescription = detailMsg ? toPlainText(detailMsg.description) : '';
    const detailCategory = service?.category ?? '-';
    const stats = detail.stats && typeof detail.stats === 'object' ? detail.stats : null;
    const totalOrders = stats ? Math.max(0, Number(stats.total_orders ?? 0)) : 0;
    const recentSuccess = Array.isArray(detail.recent_success) ? detail.recent_success.slice(0, 3) : [];
    const averageTime = detail.average_time ?? detail.time ?? '';

    const rows = [
        {
            key: 'id',
            label: 'ID',
            value: detail.id ?? service?.id,
        },
        {
            key: 'service',
            label: 'Service',
            value: <span className="whitespace-normal">{detail.name ?? service?.name}</span>,
        },
        {
            key: 'kategori',
            label: 'Kategori',
            value: <span className="whitespace-normal">{detailCategory}</span>,
        },
        {
            key: 'min-maks',
            label: 'Min / Maks',
            value: (
                <>
                    {detail.min != null ? formatInteger(detail.min) : '-'} /{' '}
                    {detail.max != null ? formatInteger(detail.max) : '-'}
                </>
            ),
        },
        {
            key: 'catatan',
            label: 'Catatan',
            value: <span className="whitespace-pre-line">{fallbackDescription || '-'}</span>,
        },
        {
            key: 'harga',
            label: 'Harga',
            value: (
                <>
                    <Badge variant="blue">Rp {detail.price ?? '-'}</Badge>
                    <span className="ml-1 text-muted-foreground">/ 1K</span>
                </>
            ),
        },
        {
            key: 'tipe',
            label: 'Tipe',
            value: detail.type || '-',
        },
        {
            key: 'refill',
            label: 'Refill',
            value: <Badge variant={detail.is_refill ? 'green' : 'secondary'}>{fallbackRefill}</Badge>,
        },
        {
            key: 'cancel',
            label: 'Cancel',
            value: <Badge variant={detail.is_cancel ? 'green' : 'secondary'}>{fallbackCancel}</Badge>,
        },
    ];

    const columns = [
        {
            id: 'label',
            headerName: 'Keterangan',
            enableSorting: false,
            enableHiding: false,
            header: ({ column }) => <DataTableColumnHeader column={column} title="Keterangan" />,
            cell: ({ row }) => <span className="font-medium">{row.original.label}</span>,
            width: '160px',
        },
        {
            id: 'value',
            headerName: 'Nilai',
            enableSorting: false,
            enableHiding: false,
            header: ({ column }) => <DataTableColumnHeader column={column} title="Nilai" />,
            cell: ({ row }) => row.original.value,
        },
    ];

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>
                        {service ? (
                            <>
                                #{service.id}
                                {service.name ? ` ${service.name}` : ''}
                            </>
                        ) : (
                            'Detail Layanan'
                        )}
                    </DialogTitle>
                    <DialogDescription>Detail layanan yang dimuat dari server.</DialogDescription>
                </DialogHeader>

                <div className="max-h-[70vh] space-y-4 overflow-y-auto text-sm">
                    {detailLoading ? (
                        <p className="py-6 text-center text-muted-foreground">Memuat...</p>
                    ) : detailError ? (
                        <p className="py-6 text-center text-muted-foreground">{detailError}</p>
                    ) : detailMsg ? (
                        <>
                            <DataTable
                                title={null}
                                columns={columns}
                                data={rows}
                                card={false}
                                showToolbar={false}
                                showPagination={false}
                                showSearch={false}
                                showFilterToggle={false}
                                showRowsPerPage={false}
                                showColumnVisibility={false}
                                showFilterCard={false}
                                defaultPageSize={100}
                                storageKey={null}
                                showRowSelection={false}
                                emptyText="-"
                                getRowId={(row, index) => String(row?.key ?? index)}
                            />

                            <Separator />

                            <section className="space-y-2">
                                <h3 className="flex items-center gap-2 text-sm font-semibold">
                                    <BarChart3 className="size-4 text-primary" aria-hidden="true" />
                                    Statistik Pesanan
                                </h3>
                                <Badge variant="blue">
                                    Total Pesanan: {formatInteger(totalOrders)} pesanan
                                </Badge>
                                <div className="grid gap-1.5 sm:grid-cols-2">
                                    {STATUS_ROWS.map((row) => {
                                        const count = stats ? Math.max(0, Number(stats[row.key] ?? 0)) : 0;
                                        const percent =
                                            totalOrders > 0
                                                ? Math.round((count / totalOrders) * 10000) / 100
                                                : 0;

                                        return (
                                            <div
                                                key={row.key}
                                                className="flex flex-wrap items-center justify-between gap-2"
                                            >
                                                <Badge variant={row.variant}>{row.label}</Badge>
                                                <span className="text-muted-foreground">
                                                    {percent}% ({formatInteger(count)} pesanan)
                                                </span>
                                            </div>
                                        );
                                    })}
                                </div>
                            </section>

                            <Separator />

                            <section className="space-y-2">
                                <h3 className="flex items-center gap-2 text-sm font-semibold">
                                    <History className="size-4 text-primary" aria-hidden="true" />
                                    Pesanan Terakhir
                                </h3>
                                {recentSuccess.length > 0 ? (
                                    <ul className="list-inside list-disc space-y-1 text-muted-foreground">
                                        {recentSuccess.map((row, index) => (
                                            <li key={`${row.updated_at ?? index}-${index}`}>
                                                Selesai dalam waktu{' '}
                                                {formatDurationRecent(row.duration_seconds)} (Jumlah Pesanan:{' '}
                                                {formatInteger(row.quantity)})
                                            </li>
                                        ))}
                                    </ul>
                                ) : (
                                    <p className="text-muted-foreground">Belum ada data pesanan terakhir.</p>
                                )}
                            </section>

                            <Separator />

                            <section className="space-y-2">
                                <h3 className="flex items-center gap-2 text-sm font-semibold">
                                    <Timer className="size-4 text-primary" aria-hidden="true" />
                                    Estimasi Waktu Layanan
                                </h3>
                                <p className="text-muted-foreground">{averageTime || '-'}</p>
                            </section>
                        </>
                    ) : (
                        <p className="py-6 text-center text-muted-foreground">Memuat...</p>
                    )}
                </div>

                <DialogFooter>
                    <Button variant="destructive" onClick={() => onOpenChange?.(false)}>
                        Tutup
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
