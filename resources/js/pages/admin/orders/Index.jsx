import { useEffect, useRef, useState } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
import {
    Ban,
    ChevronDown,
    Copy,
    Eye,
    FilePenLine,
    Loader2,
    RefreshCw,
    RotateCcw,
    Trash2,
    Undo2,
} from 'lucide-react';
import { toast } from 'sonner';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import Combobox from '../../../components/order/combobox.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Checkbox } from '../../../components/ui/checkbox.jsx';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../components/ui/dialog.jsx';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '../../../components/ui/dropdown-menu.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Progress } from '../../../components/ui/progress.jsx';
import { Tooltip, TooltipContent, TooltipTrigger } from '../../../components/ui/tooltip.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { formatDateTime, formatInteger, formatRupiah } from '../../../lib/utils.js';
import { OrderDetailContent } from './Show.jsx';

const MAX_MASS_EDIT_ROWS = 50;
const DEFAULT_ROWS_OPTIONS = [10, 15, 25, 50, 100];

function filterValue(value) {
    return value === null || value === undefined ? '' : String(value);
}

function readUrlQueryParams(rawUrl) {
    try {
        const raw = String(rawUrl ?? '');
        const queryIndex = raw.indexOf('?');

        if (queryIndex === -1) {
            return new URLSearchParams();
        }

        return new URLSearchParams(raw.slice(queryIndex + 1).split('#')[0]);
    } catch {
        return new URLSearchParams();
    }
}

function getCsrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

function firstValidationError(payload) {
    if (!payload || typeof payload !== 'object' || !payload.errors || typeof payload.errors !== 'object') {
        return '';
    }

    const first = Object.values(payload.errors).find((value) => typeof value === 'string' && value !== '');

    return typeof first === 'string' ? first : '';
}

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

function serviceLabel(order) {
    const name = order.service_name ?? order.service ?? '';
    const parts = [order.service_id, name]
        .filter((value) => value !== null && value !== undefined && String(value).trim() !== '')
        .map((value) => String(value).trim());

    return parts.length > 0 ? parts.join(' - ') : '-';
}

// Mapping status_order (Lib.php CI) ke varian Button token tema.
const STATUS_BUTTON_VARIANTS = {
    Pending: 'warning',
    Processing: 'info',
    'In progress': 'info',
    Success: 'success',
    Error: 'destructive',
    Partial: 'secondary',
};

function statusButtonVariant(status) {
    return STATUS_BUTTON_VARIANTS[status] ?? 'secondary';
}

// Error/Partial memicu refund otomatis cron; hanya boleh lewat aksi Refund eksplisit.
const REFUND_ONLY_STATUSES = ['Error', 'Partial'];

// Status yang trigger-nya menampilkan progress bar biru di belakang label.
const PROGRESS_STATUSES = ['In progress', 'Processing'];

function isProgressStatus(status) {
    return PROGRESS_STATUSES.includes(status);
}

// Progress ala wuzzuser: ((quantity - remains) / quantity) * 100, clamp 0..100.
// Aman untuk remains/quantity null, bukan angka, atau quantity <= 0.
function orderProgress(order) {
    const quantity = Number(order?.quantity);
    const remains = order?.remains;

    if (!Number.isFinite(quantity) || quantity <= 0) {
        return 0;
    }

    if (remains === null || remains === undefined || remains === '' || typeof remains === 'boolean') {
        return 0;
    }

    const numericRemains = Number(remains);

    if (!Number.isFinite(numericRemains)) {
        return 0;
    }

    const progress = ((quantity - numericRemains) / quantity) * 100;

    return Number.isFinite(progress) ? Math.min(100, Math.max(0, progress)) : 0;
}

// Dropdown status inline di kolom Status: trigger berwarna sesuai status,
// daftar item berasal dari prop `statuses`.
function StatusDropdown({ order, statuses = [], updating = false, onSelect }) {
    const showProgress = isProgressStatus(order.status);
    const progress = showProgress ? orderProgress(order) : 0;
    const progressInfo = showProgress
        ? `Progres ${Math.round(progress)}% (sisa ${formatInteger(order.remains)} dari ${formatInteger(order.quantity)})`
        : '';
    const progressTooltip = showProgress
        ? `${Math.round(progress)}% - tersisa ${formatInteger(order.remains)} dari ${formatInteger(order.quantity)}`
        : '';
    const statusText = displayValue(order.status);
    const selectableStatuses = statuses.filter((status) => !REFUND_ONLY_STATUSES.includes(status));
    const statusIcon = updating ? (
        <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />
    ) : (
        <ChevronDown className="h-4 w-4" aria-hidden="true" />
    );

    const triggerButton = (
        <Button
            type="button"
            variant={showProgress ? 'info' : statusButtonVariant(order.status)}
            size="sm"
            disabled={updating}
            title={showProgress ? undefined : `Ubah status order #${order.id}`}
            aria-label={
                showProgress
                    ? `Ubah status order #${order.id}, status saat ini ${statusText}, ${progressInfo}`
                    : `Ubah status order #${order.id}, status saat ini ${statusText}`
            }
            className={
                showProgress ? 'relative min-w-32 overflow-hidden bg-blue-400/20 bg-none px-2 dark:bg-none' : undefined
            }
        >
            {showProgress && (
                <Progress
                    variant="info"
                    value={progress}
                    className="absolute inset-0 h-full w-full rounded-none"
                    aria-hidden="true"
                />
            )}
            {showProgress ? (
                <span className="relative z-10 inline-flex items-center gap-1.5">
                    <span>{statusText}</span>
                    {statusIcon}
                </span>
            ) : (
                <>
                    <span>{statusText}</span>
                    {statusIcon}
                </>
            )}
        </Button>
    );

    return (
        <DropdownMenu>
            {showProgress ? (
                <Tooltip>
                    <TooltipTrigger asChild>
                        <DropdownMenuTrigger asChild>{triggerButton}</DropdownMenuTrigger>
                    </TooltipTrigger>
                    <TooltipContent
                        className="bg-gradient-to-b from-blue-400 to-blue-500 text-primary-foreground shadow-md hover:from-blue-400 hover:to-blue-600 dark:bg-gradient-to-t dark:from-blue-400/50 dark:hover:to-blue-500/40"
                        arrowClassName="z-50 size-2.5 translate-y-[calc(-50%_-_2px)] rotate-45 rounded-[2px] bg-blue-500 fill-blue-500"
                    >
                        <p>{progressTooltip}</p>
                    </TooltipContent>
                </Tooltip>
            ) : (
                <DropdownMenuTrigger asChild>{triggerButton}</DropdownMenuTrigger>
            )}
            <DropdownMenuContent align="end" className="min-w-40">
                {selectableStatuses.map((status) => (
                    <DropdownMenuItem
                        key={status}
                        disabled={updating || status === order.status}
                        onSelect={() => onSelect(order, status)}
                    >
                        {status}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

// Select native bergaya shadcn: form live-filter harus tetap mengirim seluruh
// field filter, termasuk opsi kosong "Semua" yang tidak valid sebagai SelectItem Radix.
const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

export default function OrderIndex({
    orders,
    filters = {},
    statuses = [],
    categories = [],
    services = [],
    providers = [],
    rowsOptions = [],
}) {
    const confirm = useConfirm();
    const rows = orders?.data ?? [];
    const page = usePage();

    const queryRef = useRef(null);

    if (queryRef.current === null) {
        const urlParams = readUrlQueryParams(page?.url);

        queryRef.current = {
            sort: urlParams.get('sort') ?? '',
            direction: urlParams.get('direction') ?? '',
            page: urlParams.get('page') ?? '',
        };
    }

    const { formRef, loading, onSubmit, onChange, submitNow, submitParams } = useLiveFilterForm({
        debounce: 200,
        extraParams: () => {
            queryRef.current.page = '';

            return {
                sort: queryRef.current.sort,
                direction: queryRef.current.direction,
                page: '',
            };
        },
    });

    const collectFormParams = () => {
        const form = formRef.current;
        const params = {};

        if (!form) {
            return params;
        }

        const formData = new FormData(form);

        formData.forEach((value, key) => {
            if (typeof value === 'string' && value !== '') {
                params[key] = value;
            }
        });

        return params;
    };

    const submitLiveQuery = (overrides = {}) => {
        const patch = overrides && typeof overrides === 'object' ? overrides : {};
        const mergeValue = (key) => {
            if (Object.prototype.hasOwnProperty.call(patch, key)) {
                return filterValue(patch[key]);
            }

            return filterValue(queryRef.current?.[key]);
        };

        queryRef.current = {
            sort: mergeValue('sort'),
            direction: mergeValue('direction'),
            page: mergeValue('page'),
        };

        submitParams({
            ...collectFormParams(),
            sort: queryRef.current.sort,
            direction: queryRef.current.direction,
            page: queryRef.current.page,
        });
    };

    const runOrderAction = async ({ endpoint, method = 'POST', body, fallbackMessage }) => {
        const csrf = getCsrfToken();
        let response;

        try {
            response = await fetch(endpoint, {
                method,
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...(body ? { 'Content-Type': 'application/json' } : {}),
                    ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
                },
                body: body ? JSON.stringify(body) : undefined,
            });
        } catch {
            toast.error('Gagal!', { description: fallbackMessage });

            return false;
        }

        let payload = null;

        try {
            payload = await response.json();
        } catch {
            payload = null;
        }

        if (response.ok && payload?.status !== false) {
            const message =
                payload && typeof payload.message === 'string' && payload.message !== ''
                    ? payload.message
                    : fallbackMessage;

            toast.success('Berhasil!', { description: message });
            submitLiveQuery({});

            return true;
        }

        const errorMessage =
            (payload && typeof payload.message === 'string' && payload.message !== ''
                ? payload.message
                : '') ||
            firstValidationError(payload) ||
            fallbackMessage;

        toast.error('Gagal!', { description: errorMessage });

        return false;
    };

    // Filter Kategori/Layanan memakai Combobox: nilai disimpan di hidden input
    // uncontrolled agar FormData langsung berisi nilai baru saat submitNow().
    const [categoryId, setCategoryId] = useState(() => filterValue(filters.category_id));
    const [serviceId, setServiceId] = useState(() => filterValue(filters.service_id));
    const categoryInputRef = useRef(null);
    const serviceInputRef = useRef(null);

    useEffect(() => {
        const incoming = filterValue(filters.category_id);
        setCategoryId(incoming);

        if (categoryInputRef.current) {
            categoryInputRef.current.value = incoming;
        }
    }, [filters.category_id]);

    useEffect(() => {
        const incoming = filterValue(filters.service_id);
        setServiceId(incoming);

        if (serviceInputRef.current) {
            serviceInputRef.current.value = incoming;
        }
    }, [filters.service_id]);

    const categoryOptions = [
        { value: '', label: 'Semua' },
        ...categories.map((category) => ({
            value: String(category.id),
            label: String(category.name ?? ''),
        })),
    ];

    const serviceOptions = [
        { value: '', label: 'Semua' },
        ...services.map((service) => ({
            value: String(service.id),
            label: `${service.id} - ${service.name ?? ''}`,
        })),
    ];

    const applyCategoryFilter = (value) => {
        const next = String(value ?? '');

        setCategoryId(next);

        if (categoryInputRef.current) {
            categoryInputRef.current.value = next;
        }

        submitNow();
    };

    const applyServiceFilter = (value) => {
        const next = String(value ?? '');

        setServiceId(next);

        if (serviceInputRef.current) {
            serviceInputRef.current.value = next;
        }

        submitNow();
    };

    const resolvedRowsOptions = (Array.isArray(rowsOptions) && rowsOptions.length > 0
        ? rowsOptions
        : DEFAULT_ROWS_OPTIONS
    ).map(String);
    const selectedRowsPerPage = filterValue(filters.rows ?? '15');
    const rowsChoices = resolvedRowsOptions.includes(selectedRowsPerPage)
        ? resolvedRowsOptions
        : [...resolvedRowsOptions, selectedRowsPerPage];

    const [detailOpen, setDetailOpen] = useState(false);
    const [detailId, setDetailId] = useState(null);
    const [detail, setDetail] = useState(null);
    const [detailLoading, setDetailLoading] = useState(false);
    const [detailError, setDetailError] = useState(null);

    const [statusUpdatingId, setStatusUpdatingId] = useState(null);

    const [selectedIds, setSelectedIds] = useState([]);

    // Pilihan hanya berlaku untuk data halaman yang sedang tampil.
    useEffect(() => {
        setSelectedIds([]);
    }, [orders]);

    const rowSelection = Object.fromEntries(selectedIds.map((id) => [String(id), true]));

    const handleRowSelectionChange = (selection) => {
        const nextIds = Object.keys(selection ?? {})
            .filter((key) => selection[key])
            .map((key) => (/^\d+$/.test(key) ? Number(key) : key));

        setSelectedIds(nextIds);
    };

    const copyText = async (text, successMessage, emptyMessage) => {
        if (!text) {
            toast.info(emptyMessage);

            return;
        }

        try {
            await navigator.clipboard.writeText(text);
            toast.success(successMessage);
        } catch {
            toast.error('Gagal menyalin ke clipboard.');
        }
    };

    const selectedSet = new Set(selectedIds);
    const selectedRows = rows.filter((order) => selectedSet.has(Number(order.id)));

    const copySelectedIds = () => {
        const values = selectedRows.map((order) => String(order.id));
        void copyText(values.join('\n'), `${values.length} ID order disalin.`, 'Tidak ada order terpilih.');
    };

    const copySelectedPoids = () => {
        const values = selectedRows
            .map((order) => order.api_order_id)
            .filter((value) => value !== null && value !== undefined)
            .map((value) => String(value).trim())
            .filter((value) => value !== '' && value !== '-');

        void copyText(values.join('\n'), `${values.length} POID disalin.`, 'Order terpilih tidak memiliki POID.');
    };

    const copyTarget = (order) => {
        const value = order.target === null || order.target === undefined ? '' : String(order.target).trim();
        void copyText(value, 'Target disalin.', 'Target kosong.');
    };

    const handleMassEdit = () => {
        if (selectedIds.length === 0) {
            toast.error('Tidak ada data untuk diproses.');

            return;
        }

        if (selectedIds.length > MAX_MASS_EDIT_ROWS) {
            toast.error('Data yang dipilih terlalu banyak, maksimal 50 data.');

            return;
        }

        router.get('/admin/order/mass-edit', { ids: selectedIds.join(',') });
    };

    const handleStatusChange = async (order, nextStatus) => {
        if (!order || order.status === nextStatus) {
            return;
        }

        const id = Number(order.id);

        setStatusUpdatingId(id);

        try {
            await runOrderAction({
                endpoint: `/admin/order/${order.id}/status`,
                method: 'POST',
                body: { status: nextStatus },
                fallbackMessage: 'Gagal mengubah status order.',
            });
        } finally {
            setStatusUpdatingId((current) => (current === id ? null : current));
        }
    };

    const handleForceRefill = (order) => {
        confirm({
            title: 'Force Refill',
            description: `Force refill order #${order.id}?`,
            confirmLabel: 'Force Refill',
            confirmVariant: 'success',
            onConfirm: () =>
                runOrderAction({
                    endpoint: `/admin/order/${order.id}/force-refill`,
                    method: 'POST',
                    fallbackMessage: 'Gagal memproses force refill order.',
                }),
        });
    };

    const handleForceCancel = (order) => {
        confirm({
            title: 'Force Cancel',
            description: `Force cancel order #${order.id}?`,
            confirmLabel: 'Force Cancel',
            confirmVariant: 'warning',
            onConfirm: () =>
                runOrderAction({
                    endpoint: `/admin/order/${order.id}/force-cancel`,
                    method: 'POST',
                    fallbackMessage: 'Gagal memproses force cancel order.',
                }),
        });
    };

    const handleRefund = (order) => {
        confirm({
            title: 'Refund Order',
            description: `Refund order #${order.id} ke saldo pengguna? Status order akan diubah menjadi Error dan saldo langsung dikreditkan.`,
            confirmLabel: 'Refund',
            confirmVariant: 'warning',
            onConfirm: () =>
                runOrderAction({
                    endpoint: `/admin/order/${order.id}/refund`,
                    method: 'POST',
                    body: { status: 'Error' },
                    fallbackMessage: 'Gagal memproses refund order.',
                }),
        });
    };

    const handleDelete = (order) => {
        confirm({
            title: 'Hapus Order',
            description: `Hapus order #${order.id}?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () =>
                runOrderAction({
                    endpoint: `/admin/order/${order.id}`,
                    method: 'DELETE',
                    fallbackMessage: 'Gagal menghapus order.',
                }),
        });
    };

    const resetFilters = () => {
        const form = formRef.current;

        if (form) {
            ['search', 'api_id', 'status'].forEach((name) => {
                const field = form.elements.namedItem(name);

                if (field && 'value' in field) {
                    field.value = '';
                }
            });

            const rowsField = form.elements.namedItem('rows');

            if (rowsField && 'value' in rowsField) {
                const defaultRows = resolvedRowsOptions.includes('15')
                    ? '15'
                    : (resolvedRowsOptions[0] ?? '15');

                rowsField.value = defaultRows;
            }
        }

        setCategoryId('');
        setServiceId('');

        if (categoryInputRef.current) {
            categoryInputRef.current.value = '';
        }

        if (serviceInputRef.current) {
            serviceInputRef.current.value = '';
        }

        queryRef.current = { ...queryRef.current, page: '' };
        submitLiveQuery({ page: '' });
    };

    const openDetail = async (id) => {
        setDetailId(id);
        setDetail(null);
        setDetailError(null);
        setDetailLoading(true);
        setDetailOpen(true);

        try {
            const response = await fetch(`/admin/order/${id}`, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                throw new Error('Gagal memuat detail.');
            }

            const payload = await response.json();
            setDetail(payload);
        } catch (error) {
            setDetailError('Gagal memuat detail.');
        } finally {
            setDetailLoading(false);
        }
    };

    const handleDetailOpenChange = (open) => {
        setDetailOpen(open);
        if (!open) {
            setDetailId(null);
            setDetail(null);
            setDetailError(null);
            setDetailLoading(false);
        }
    };

    const columns = [
        {
            id: 'select',
            header: ({ table }) => (
                <Checkbox
                    checked={
                        table.getIsAllPageRowsSelected()
                            ? true
                            : table.getIsSomePageRowsSelected()
                              ? 'indeterminate'
                              : false
                    }
                    onCheckedChange={(checked) => table.toggleAllPageRowsSelected(Boolean(checked))}
                    disabled={rows.length === 0}
                    aria-label="Pilih semua order di halaman ini"
                />
            ),
            cell: ({ row }) => (
                <Checkbox
                    checked={row.getIsSelected()}
                    onCheckedChange={(checked) => row.toggleSelected(Boolean(checked))}
                    aria-label={`Pilih order #${row.original.id}`}
                />
            ),
            enableSorting: false,
            enableHiding: false,
            width: '40px',
        },
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="font-medium whitespace-nowrap">{row.original.id}</span>,
            width: '70px',
        },
        {
            id: 'api_order_id',
            accessorKey: 'api_order_id',
            headerName: 'POID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="POID" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">{displayValue(row.original.api_order_id)}</span>
            ),
        },
        {
            id: 'api_name',
            accessorKey: 'api_name',
            headerName: 'API',
            header: ({ column }) => <DataTableColumnHeader column={column} title="API" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">{displayValue(row.original.api_name)}</span>
            ),
        },
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Tanggal/Waktu',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal/Waktu" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">
                    {formatDateTime(row.original.created_at)}
                </span>
            ),
        },
        {
            id: 'username',
            accessorKey: 'username',
            headerName: 'Pengguna',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Pengguna" />,
            cell: ({ row }) => {
                const order = row.original;

                return (
                    <span className="whitespace-nowrap text-muted-foreground">
                        {order.username ?? (order.user_id ? `#${order.user_id}` : '-')}
                    </span>
                );
            },
        },
        {
            id: 'service',
            accessorFn: (order) => serviceLabel(order),
            headerName: 'Layanan',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Layanan" />,
            cell: ({ row }) => {
                const label = serviceLabel(row.original);

                return (
                    <div
                        className="w-[250px] min-w-[220px] max-w-[280px] truncate text-muted-foreground"
                        title={label}
                    >
                        {label}
                    </div>
                );
            },
            width: '250px',
        },
        {
            id: 'target',
            accessorKey: 'target',
            headerName: 'Target',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Target" />,
            cell: ({ row }) => {
                const order = row.original;

                return (
                    <div className="flex w-[320px] min-w-[260px] items-center gap-1.5">
                        <div
                            className="h-9 min-w-0 flex-1 truncate rounded-md border border-input bg-background px-3 py-2 text-sm leading-5 text-foreground shadow-xs"
                            title={order.target ? String(order.target) : undefined}
                        >
                            {displayValue(order.target)}
                        </div>
                        {order.target && (
                            <Button
                                type="button"
                                variant="outline"
                                size="icon"
                                className="size-9 shrink-0"
                                onClick={() => copyTarget(order)}
                                title="Salin target"
                                aria-label={`Salin target order #${order.id}`}
                            >
                                <Copy className="h-4 w-4" aria-hidden="true" />
                            </Button>
                        )}
                    </div>
                );
            },
            width: '320px',
        },
        {
            id: 'quantity',
            accessorKey: 'quantity',
            headerName: 'Jumlah',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Jumlah" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">{formatInteger(row.original.quantity)}</span>
            ),
        },
        {
            id: 'price',
            accessorKey: 'price',
            headerName: 'Harga',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Harga" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">{formatRupiah(row.original.price)}</span>
            ),
        },
        {
            id: 'status',
            accessorKey: 'status',
            headerName: 'Status',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Status" />,
            cell: ({ row }) => {
                const order = row.original;

                return (
                    <div className="flex justify-center whitespace-nowrap">
                        <StatusDropdown
                            order={order}
                            statuses={statuses}
                            updating={statusUpdatingId === Number(order.id)}
                            onSelect={handleStatusChange}
                        />
                    </div>
                );
            },
            width: '150px',
        },
        {
            id: 'actions',
            headerName: 'Aksi',
            enableSorting: false,
            enableHiding: false,
            header: () => <div className="text-center">Aksi</div>,
            cell: ({ row }) => {
                const order = row.original;

                return (
                    <div className="flex items-center justify-center gap-1.5">
                        <Button
                            type="button"
                            variant="info"
                            size="icon"
                            onClick={() => openDetail(order.id)}
                            title="Detail"
                            aria-label={`Detail order #${order.id}`}
                        >
                            <Eye className="h-4 w-4" aria-hidden="true" />
                        </Button>
                        {order.can_force_refill === true && (
                            <Button
                                type="button"
                                variant="success"
                                size="icon"
                                onClick={() => handleForceRefill(order)}
                                title="Force Refill"
                                aria-label={`Force refill order #${order.id}`}
                            >
                                <RefreshCw className="h-4 w-4" aria-hidden="true" />
                            </Button>
                        )}
                        {order.can_force_cancel === true && (
                            <Button
                                type="button"
                                variant="secondary"
                                size="icon"
                                onClick={() => handleForceCancel(order)}
                                title="Force Cancel"
                                aria-label={`Force cancel order #${order.id}`}
                            >
                                <Ban className="h-4 w-4" aria-hidden="true" />
                            </Button>
                        )}
                        {order.can_refund === true && (
                            <Button
                                type="button"
                                variant="warning"
                                size="icon"
                                onClick={() => handleRefund(order)}
                                title="Refund"
                                aria-label={`Refund order #${order.id}`}
                            >
                                <Undo2 className="h-4 w-4" aria-hidden="true" />
                            </Button>
                        )}
                        <Button
                            type="button"
                            variant="destructive"
                            size="icon"
                            onClick={() => handleDelete(order)}
                            title="Hapus"
                            aria-label={`Hapus order #${order.id}`}
                        >
                            <Trash2 className="h-4 w-4" aria-hidden="true" />
                        </Button>
                    </div>
                );
            },
            width: '220px',
        },
    ];

    return (
        <AdminLayout>
            <Head title="Order Admin" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Pesanan</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {orders?.total ? `${formatInteger(orders.total)} order ditemukan.` : 'Kelola seluruh order pengguna.'}
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Pesanan</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-52 flex-1 gap-2">
                                <Label htmlFor="order-search">Cari order</Label>
                                <Input
                                    id="order-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filterValue(filters.search)}
                                    placeholder="Cari ID, username, atau target…"
                                    autoComplete="off"
                                />
                            </div>
                            {/* Perubahan Kategori/Layanan dikirim eksplisit via
                                submitNow; stopPropagation mencegah onChange dari input
                                cari di dalam portal Combobox memicu debounce form. */}
                            <div
                                className="grid w-48 gap-2"
                                onChange={(event) => event.stopPropagation()}
                            >
                                <Label htmlFor="order-category">Kategori</Label>
                                <Combobox
                                    id="order-category"
                                    options={categoryOptions}
                                    value={categoryId}
                                    onChange={applyCategoryFilter}
                                    placeholder="Semua"
                                    searchPlaceholder="Cari kategori..."
                                    emptyText="Kategori tidak ditemukan."
                                />
                                <input
                                    ref={categoryInputRef}
                                    type="hidden"
                                    name="category_id"
                                    defaultValue={categoryId}
                                />
                            </div>
                            <div
                                className="grid w-48 gap-2"
                                onChange={(event) => event.stopPropagation()}
                            >
                                <Label htmlFor="order-service">Layanan</Label>
                                <Combobox
                                    id="order-service"
                                    options={serviceOptions}
                                    value={serviceId}
                                    onChange={applyServiceFilter}
                                    placeholder="Semua"
                                    searchPlaceholder="Cari layanan..."
                                    emptyText="Layanan tidak ditemukan."
                                />
                                <input
                                    ref={serviceInputRef}
                                    type="hidden"
                                    name="service_id"
                                    defaultValue={serviceId}
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="order-api">API</Label>
                                <select
                                    id="order-api"
                                    name="api_id"
                                    defaultValue={filterValue(filters.api_id)}
                                    className={SELECT_CLASS}
                                >
                                    <option value="">Semua</option>
                                    {providers.map((provider) => (
                                        <option key={provider.id} value={provider.id}>
                                            {provider.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="order-status">Status</Label>
                                <select
                                    id="order-status"
                                    name="status"
                                    defaultValue={filterValue(filters.status)}
                                    className={SELECT_CLASS}
                                >
                                    <option value="">Semua</option>
                                    {statuses.map((status) => (
                                        <option key={status} value={status}>
                                            {status}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid w-32 shrink-0 gap-2">
                                <Label htmlFor="order-rows">Baris</Label>
                                <select id="order-rows" name="rows" defaultValue={selectedRowsPerPage} className={SELECT_CLASS}>
                                    {rowsChoices.map((option) => (
                                        <option key={option} value={option}>
                                            {option}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="flex items-center gap-2">
                                <Button type="submit">Filter</Button>
                                <Button type="button" variant="outline" onClick={resetFilters}>
                                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                    Reset
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <DataTable
                    title="Pesanan"
                    columns={columns}
                    tableData={orders}
                    isLoading={loading}
                    emptyText="Belum ada order."
                    showSearch={false}
                    showFilterToggle={false}
                    showRowsPerPage={false}
                    showFilterCard={false}
                    storageKey="table_admin_orders_index"
                    onServerQueryChange={(changes) => submitLiveQuery(changes)}
                    rowSelection={rowSelection}
                    onRowSelectionChange={handleRowSelectionChange}
                    additionalButton={
                        selectedIds.length > 0 ? (
                            <div className="flex w-full flex-wrap items-center gap-2 rounded-md border bg-muted/40 px-3 py-2">
                                <span className="mr-1 text-sm font-medium text-foreground">
                                    {formatInteger(selectedIds.length)} order dipilih
                                </span>
                                <Button type="button" variant="outline" size="sm" onClick={copySelectedIds}>
                                    <Copy className="h-4 w-4" aria-hidden="true" />
                                    Salin ID
                                </Button>
                                <Button type="button" variant="outline" size="sm" onClick={copySelectedPoids}>
                                    <Copy className="h-4 w-4" aria-hidden="true" />
                                    Salin POID
                                </Button>
                                <Button type="button" size="sm" onClick={handleMassEdit}>
                                    <FilePenLine className="h-4 w-4" aria-hidden="true" />
                                    Ubah Massal
                                </Button>
                            </div>
                        ) : null
                    }
                />
            </div>

            <Dialog open={detailOpen} onOpenChange={handleDetailOpenChange}>
                <DialogContent className="max-w-3xl sm:max-w-3xl max-h-[90vh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Detail Order #{detailId}</DialogTitle>
                        <DialogDescription className="sr-only">Rincian data order #{detailId}.</DialogDescription>
                    </DialogHeader>

                    {detailLoading ? (
                        <p className="text-sm text-muted-foreground">Memuat detail...</p>
                    ) : detailError ? (
                        <Alert variant="destructive">{detailError}</Alert>
                    ) : detail?.order ? (
                        <OrderDetailContent key={detail.order.id} order={detail.order} inDialog />
                    ) : null}
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
