import { Head, usePage } from '@inertiajs/react';
import { BadgePercent, CalendarDays, CircleDollarSign, CreditCard, Receipt, ShoppingCart, Ticket, TrendingUp, Users, Wallet } from 'lucide-react';
import AdminLayout from '../../Layouts/AdminLayout.jsx';
import { DataTable } from '../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../components/datatable/data-table-column-header.jsx';
import { Alert } from '../../components/ui/alert.jsx';
import { Badge } from '../../components/ui/badge.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card.jsx';

function flashMessage(value) {
    if (typeof value === 'string') {
        return value;
    }

    return value?.msg ?? value?.message ?? null;
}

function toNumber(value) {
    if (value === null || value === undefined || value === '') {
        return null;
    }

    const amount = Number(value);

    return Number.isNaN(amount) ? null : amount;
}

function formatNumber(value) {
    const amount = toNumber(value);

    if (amount === null) {
        return '-';
    }

    return new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(amount);
}

function formatRupiah(value) {
    const amount = toNumber(value);

    if (amount === null) {
        return '-';
    }

    return `Rp ${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 }).format(amount)}`;
}

function formatPercent(value) {
    const amount = toNumber(value);

    if (amount === null) {
        return '-';
    }

    return `${new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(amount)}%`;
}

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

// Pola kartu statistik wuzzuser (admin/dashboard): judul kecil + ikon di kanan
// atas, nilai besar di bawahnya, hint kecil di bawah nilai.
function StatCard({ label, value, hint, icon: Icon, iconClassName = 'bg-primary/10 text-primary' }) {
    return (
        <Card>
            <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                <CardTitle className="text-sm font-medium text-muted-foreground">{label}</CardTitle>
                {Icon && (
                    <span className={`inline-flex items-center justify-center rounded-lg p-2 ${iconClassName}`}>
                        <Icon className="h-4 w-4" aria-hidden="true" />
                    </span>
                )}
            </CardHeader>
            <CardContent>
                <div className="text-2xl font-bold text-foreground">{value}</div>
                {hint && <p className="mt-1 text-xs text-muted-foreground">{hint}</p>}
            </CardContent>
        </Card>
    );
}

function StatusBadge({ status }) {
    switch (status) {
        case 'Success':
            return <Badge variant="green">{displayValue(status)}</Badge>;
        case 'Pending':
        case 'Waiting':
        case 'User Reply':
            return <Badge variant="amber">{displayValue(status)}</Badge>;
        case 'Processing':
        case 'In progress':
            return <Badge variant="blue">{displayValue(status)}</Badge>;
        default:
            return <Badge variant="secondary">{displayValue(status)}</Badge>;
    }
}

function KpiRow({ label, item, money = false, barClass = 'bg-primary' }) {
    const target = toNumber(item?.target);
    const current = toNumber(item?.current);
    const progress = Math.min(100, Math.max(0, toNumber(item?.progress) ?? 0));
    const format = money ? formatRupiah : formatNumber;

    if (target === null || target <= 0) {
        return <p className="text-sm text-muted-foreground">{label}: Target belum diatur.</p>;
    }

    return (
        <div className="space-y-1.5">
            <div className="flex flex-wrap items-baseline justify-between gap-2 text-sm">
                <span className="font-medium text-foreground">{label}</span>
                <span className="text-muted-foreground">
                    {format(current)} / {format(target)} ({formatPercent(progress)})
                </span>
            </div>
            <div
                className="h-2 w-full overflow-hidden rounded-full bg-muted"
                role="progressbar"
                aria-label={label}
                aria-valuenow={Math.round(progress)}
                aria-valuemin="0"
                aria-valuemax="100"
            >
                <div className={`h-full rounded-full ${barClass}`} style={{ width: `${progress}%` }} />
            </div>
        </div>
    );
}

function OrdersTable({ rows }) {
    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => displayValue(row.original.id),
            width: '70px',
        },
        {
            id: 'user',
            accessorFn: (row) => row.username ?? (row.user_id ? `#${row.user_id}` : '-'),
            headerName: 'User',
            header: ({ column }) => <DataTableColumnHeader column={column} title="User" />,
            cell: ({ row }) => row.original.username ?? (row.original.user_id ? `#${row.original.user_id}` : '-'),
        },
        {
            id: 'service',
            accessorFn: (row) => row.service ?? (row.service_id ? `#${row.service_id}` : '-'),
            headerName: 'Service',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Service" />,
            cell: ({ row }) =>
                row.original.service ?? (row.original.service_id ? `#${row.original.service_id}` : '-'),
        },
        {
            id: 'quantity',
            accessorKey: 'quantity',
            headerName: 'Qty',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Qty" />,
            cell: ({ row }) => formatNumber(row.original.quantity),
        },
        {
            id: 'price',
            accessorKey: 'price',
            headerName: 'Harga',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Harga" />,
            cell: ({ row }) => formatRupiah(row.original.price),
        },
        {
            id: 'status',
            accessorKey: 'status',
            headerName: 'Status',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Status" />,
            cell: ({ row }) => <StatusBadge status={row.original.status} />,
        },
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Tanggal',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal" />,
            cell: ({ row }) => displayValue(row.original.created_at),
        },
    ];

    return (
        <DataTable
            columns={columns}
            data={rows}
            card={false}
            storageKey="table_admin_dashboard_recent_orders"
            emptyText="Belum ada order."
            showSearch={false}
            showFilterToggle={false}
            showRowsPerPage={false}
            showColumnVisibility={false}
            showToolbar={false}
        />
    );
}

function DepositsTable({ rows }) {
    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => displayValue(row.original.id),
            width: '70px',
        },
        {
            id: 'username',
            accessorKey: 'username',
            headerName: 'User',
            header: ({ column }) => <DataTableColumnHeader column={column} title="User" />,
            cell: ({ row }) => displayValue(row.original.username),
        },
        {
            id: 'amount',
            accessorKey: 'amount',
            headerName: 'Jumlah',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Jumlah" />,
            cell: ({ row }) => formatRupiah(row.original.amount),
        },
        {
            id: 'balance',
            accessorKey: 'balance',
            headerName: 'Saldo',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Saldo" />,
            cell: ({ row }) => formatRupiah(row.original.balance),
        },
        {
            id: 'status',
            accessorKey: 'status',
            headerName: 'Status',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Status" />,
            cell: ({ row }) => <StatusBadge status={row.original.status} />,
        },
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Tanggal',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal" />,
            cell: ({ row }) => displayValue(row.original.created_at),
        },
    ];

    return (
        <DataTable
            columns={columns}
            data={rows}
            card={false}
            storageKey="table_admin_dashboard_recent_deposits"
            emptyText="Belum ada deposit."
            showSearch={false}
            showFilterToggle={false}
            showRowsPerPage={false}
            showColumnVisibility={false}
            showToolbar={false}
        />
    );
}

function TicketsTable({ rows }) {
    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => displayValue(row.original.id),
            width: '70px',
        },
        {
            id: 'username',
            accessorKey: 'username',
            headerName: 'User',
            header: ({ column }) => <DataTableColumnHeader column={column} title="User" />,
            cell: ({ row }) => displayValue(row.original.username),
        },
        {
            id: 'subject',
            accessorKey: 'subject',
            headerName: 'Subjek',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Subjek" />,
            cell: ({ row }) => displayValue(row.original.subject),
        },
        {
            id: 'type',
            accessorKey: 'type',
            headerName: 'Tipe',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tipe" />,
            cell: ({ row }) => displayValue(row.original.type),
        },
        {
            id: 'status',
            accessorKey: 'status',
            headerName: 'Status',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Status" />,
            cell: ({ row }) => <StatusBadge status={row.original.status} />,
        },
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Tanggal',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal" />,
            cell: ({ row }) => displayValue(row.original.created_at),
        },
    ];

    return (
        <DataTable
            columns={columns}
            data={rows}
            card={false}
            storageKey="table_admin_dashboard_recent_tickets"
            emptyText="Belum ada tiket."
            showSearch={false}
            showFilterToggle={false}
            showRowsPerPage={false}
            showColumnVisibility={false}
            showToolbar={false}
        />
    );
}

export default function Dashboard({ stats = {}, kpi = {}, recentOrders = [], recentDeposits = [], recentTickets = [] }) {
    const page = usePage();
    const auth = page.props?.auth ?? {};
    const admin = auth?.admin ?? auth?.user;
    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    return (
        <AdminLayout>
            <Head title="Dashboard Admin" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Dashboard Admin</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {admin?.full_name || admin?.username
                            ? `Selamat datang, ${admin.full_name ?? admin.username}. `
                            : 'Selamat datang. '}
                        Berikut ringkasan aktivitas terbaru Flazpedia.
                    </p>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <div className="grid gap-4 md:grid-cols-2 md:gap-6 lg:grid-cols-4">
                    <StatCard
                        label="Profit Kotor Bulan Ini"
                        value={formatRupiah(stats.grossProfitMonth)}
                        icon={TrendingUp}
                        iconClassName="bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-400"
                    />
                    <StatCard
                        label="Biaya Bonus Deposit"
                        value={formatRupiah(stats.depositBonusCostMonth)}
                        hint={`Rate: ${formatPercent(stats.depositBonusRateMonth)}`}
                        icon={BadgePercent}
                        iconClassName="bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-400"
                    />
                    <StatCard
                        label="Profit Bersih Bulan Ini"
                        value={formatRupiah(stats.netProfitMonth)}
                        icon={Wallet}
                        iconClassName="bg-primary/10 text-primary"
                    />
                    <StatCard
                        label="Avg Order Value"
                        value={formatRupiah(stats.avgOrderValue)}
                        icon={Receipt}
                        iconClassName="bg-sky-100 text-sky-700 dark:bg-sky-500/15 dark:text-sky-400"
                    />
                </div>

                <div className="grid gap-4 md:grid-cols-2 md:gap-6 lg:grid-cols-4">
                    <StatCard
                        label="Order Hari Ini"
                        value={formatNumber(stats.orderToday)}
                        icon={ShoppingCart}
                        iconClassName="bg-primary/10 text-primary"
                    />
                    <StatCard
                        label="Order Bulan Ini"
                        value={formatNumber(stats.orderMonth)}
                        icon={CalendarDays}
                        iconClassName="bg-sky-100 text-sky-700 dark:bg-sky-500/15 dark:text-sky-400"
                    />
                    <StatCard
                        label="Revenue Bulan Ini"
                        value={formatRupiah(stats.revenueMonth)}
                        icon={CircleDollarSign}
                        iconClassName="bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-400"
                    />
                    <StatCard
                        label="Profit Hari Ini"
                        value={formatRupiah(stats.profitToday)}
                        icon={TrendingUp}
                        iconClassName="bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-400"
                    />
                </div>

                <div className="grid gap-4 md:grid-cols-2 md:gap-6 lg:grid-cols-4">
                    <StatCard
                        label="Total User"
                        value={formatNumber(stats.totalUser)}
                        icon={Users}
                        iconClassName="bg-violet-100 text-violet-700 dark:bg-violet-500/15 dark:text-violet-400"
                    />
                    <StatCard
                        label="Profit Bulan Ini"
                        value={formatRupiah(stats.profitMonth)}
                        icon={TrendingUp}
                        iconClassName="bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-400"
                    />
                    <StatCard
                        label="Deposit Pending"
                        value={formatNumber(stats.depositPending)}
                        hint={`Total ${formatRupiah(stats.depositPendingAmount)} menunggu konfirmasi`}
                        icon={CreditCard}
                        iconClassName="bg-red-100 text-red-700 dark:bg-red-500/15 dark:text-red-400"
                    />
                    <StatCard
                        label="Tiket Pending"
                        value={formatNumber(stats.ticketPending)}
                        hint={`${formatNumber(stats.ticketWaiting)} Waiting · menunggu balasan admin`}
                        icon={Ticket}
                        iconClassName="bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-400"
                    />
                </div>

                <div className="grid gap-6 lg:grid-cols-2">
                    <Card>
                        <CardHeader>
                            <CardTitle>Target Bulanan</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <KpiRow label="Order" item={kpi.order} />
                            <KpiRow label="Revenue" item={kpi.revenue} money barClass="bg-emerald-500" />
                            <KpiRow label="Profit" item={kpi.profit} money barClass="bg-amber-500" />
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>Order Terbaru</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <OrdersTable rows={recentOrders ?? []} />
                        </CardContent>
                    </Card>
                </div>

                <div className="grid gap-6 lg:grid-cols-2">
                    <Card>
                        <CardHeader>
                            <CardTitle>Deposit Terbaru</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <DepositsTable rows={recentDeposits ?? []} />
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>Tiket Terbaru</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <TicketsTable rows={recentTickets ?? []} />
                        </CardContent>
                    </Card>
                </div>
            </div>
        </AdminLayout>
    );
}
