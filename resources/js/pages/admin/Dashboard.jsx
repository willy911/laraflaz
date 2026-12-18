import { Head, usePage } from '@inertiajs/react';
import { CalendarDays, CircleDollarSign, CreditCard, ShoppingCart, Ticket, TrendingUp, Users } from 'lucide-react';
import AdminLayout from '../../Layouts/AdminLayout.jsx';
import { Alert } from '../../components/ui/alert.jsx';
import { Badge } from '../../components/ui/badge.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../components/ui/table.jsx';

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
    return (
        <Table>
            <TableHeader>
                <TableRow>
                    <TableHead>ID</TableHead>
                    <TableHead>User</TableHead>
                    <TableHead>Service</TableHead>
                    <TableHead>Qty</TableHead>
                    <TableHead>Harga</TableHead>
                    <TableHead>Status</TableHead>
                    <TableHead>Tanggal</TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                {rows.length === 0 ? (
                    <TableRow>
                        <TableCell colSpan="7" className="h-24 text-center text-muted-foreground">
                            Belum ada order.
                        </TableCell>
                    </TableRow>
                ) : (
                    rows.map((order) => (
                        <TableRow key={order.id}>
                            <TableCell>{displayValue(order.id)}</TableCell>
                            <TableCell>{order.username ?? (order.user_id ? `#${order.user_id}` : '-')}</TableCell>
                            <TableCell>{order.service ?? (order.service_id ? `#${order.service_id}` : '-')}</TableCell>
                            <TableCell>{formatNumber(order.quantity)}</TableCell>
                            <TableCell>{formatRupiah(order.price)}</TableCell>
                            <TableCell>
                                <StatusBadge status={order.status} />
                            </TableCell>
                            <TableCell>{displayValue(order.created_at)}</TableCell>
                        </TableRow>
                    ))
                )}
            </TableBody>
        </Table>
    );
}

function DepositsTable({ rows }) {
    return (
        <Table>
            <TableHeader>
                <TableRow>
                    <TableHead>ID</TableHead>
                    <TableHead>User</TableHead>
                    <TableHead>Jumlah</TableHead>
                    <TableHead>Saldo</TableHead>
                    <TableHead>Status</TableHead>
                    <TableHead>Tanggal</TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                {rows.length === 0 ? (
                    <TableRow>
                        <TableCell colSpan="6" className="h-24 text-center text-muted-foreground">
                            Belum ada deposit.
                        </TableCell>
                    </TableRow>
                ) : (
                    rows.map((deposit) => (
                        <TableRow key={deposit.id}>
                            <TableCell>{displayValue(deposit.id)}</TableCell>
                            <TableCell>{displayValue(deposit.username)}</TableCell>
                            <TableCell>{formatRupiah(deposit.amount)}</TableCell>
                            <TableCell>{formatRupiah(deposit.balance)}</TableCell>
                            <TableCell>
                                <StatusBadge status={deposit.status} />
                            </TableCell>
                            <TableCell>{displayValue(deposit.created_at)}</TableCell>
                        </TableRow>
                    ))
                )}
            </TableBody>
        </Table>
    );
}

function TicketsTable({ rows }) {
    return (
        <Table>
            <TableHeader>
                <TableRow>
                    <TableHead>ID</TableHead>
                    <TableHead>User</TableHead>
                    <TableHead>Subjek</TableHead>
                    <TableHead>Tipe</TableHead>
                    <TableHead>Status</TableHead>
                    <TableHead>Tanggal</TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                {rows.length === 0 ? (
                    <TableRow>
                        <TableCell colSpan="6" className="h-24 text-center text-muted-foreground">
                            Belum ada tiket.
                        </TableCell>
                    </TableRow>
                ) : (
                    rows.map((ticket) => (
                        <TableRow key={ticket.id}>
                            <TableCell>{displayValue(ticket.id)}</TableCell>
                            <TableCell>{displayValue(ticket.username)}</TableCell>
                            <TableCell>{displayValue(ticket.subject)}</TableCell>
                            <TableCell>{displayValue(ticket.type)}</TableCell>
                            <TableCell>
                                <StatusBadge status={ticket.status} />
                            </TableCell>
                            <TableCell>{displayValue(ticket.created_at)}</TableCell>
                        </TableRow>
                    ))
                )}
            </TableBody>
        </Table>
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
