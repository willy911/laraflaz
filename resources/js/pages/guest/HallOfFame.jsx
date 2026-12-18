import { Head, Link, usePage } from '@inertiajs/react';
import {
    Award,
    CalendarDays,
    ShoppingCart,
    Tags,
    TrendingUp,
    TriangleAlert,
    Trophy,
    Wallet,
} from 'lucide-react';
import { Alert, AlertDescription, AlertTitle } from '../../components/ui/alert.jsx';
import { Badge } from '../../components/ui/badge.jsx';
import { Button } from '../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card.jsx';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '../../components/ui/table.jsx';
import { cn } from '../../lib/utils.js';
import GuestLayout from '../../Layouts/GuestLayout.jsx';
import UserLayout from '../../Layouts/UserLayout.jsx';
import { formatInteger, formatRupiah } from './_shared.js';

function Board({ title, rows, renderValue, emptyText, icon: Icon = Award }) {
    return (
        <Card className="shadow-sm">
            <CardHeader>
                <CardTitle className="flex items-center gap-2 text-base">
                    <Icon className="size-4 text-primary" aria-hidden="true" />
                    {title}
                </CardTitle>
            </CardHeader>
            <CardContent>
                {rows.length === 0 ? (
                    <p className="py-4 text-sm text-muted-foreground">{emptyText}</p>
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead className="w-16">#</TableHead>
                                <TableHead>Nama</TableHead>
                                <TableHead className="text-right">Nilai</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.map((row, index) => {
                                const no = index + 1;

                                return (
                                    <TableRow key={`${row.name}-${index}`}>
                                        <TableCell>
                                            <Badge
                                                variant={no <= 3 ? 'default' : 'secondary'}
                                                className="min-w-9 gap-1"
                                            >
                                                {no === 1 && (
                                                    <Trophy className="size-3" aria-hidden="true" />
                                                )}
                                                #{no}
                                            </Badge>
                                        </TableCell>
                                        <TableCell className="max-w-[220px] truncate font-medium">
                                            {row.name || '-'}
                                        </TableCell>
                                        <TableCell className="text-right whitespace-nowrap text-muted-foreground">
                                            {renderValue(row)}
                                        </TableCell>
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>
                )}
            </CardContent>
        </Card>
    );
}

/**
 * Hall of Fame — presentasi Tailwind + shadcn (pola wuzzuser ranking:
 * grid Card per papan peringkat + Badge nomor). Empat papan, ikon
 * tropi di peringkat 1, dan nilai ala CI tetap sama. URL periode
 * existing tidak berubah.
 */
export default function HallOfFame({
    enabled = false,
    period = 'current',
    monthLabel = '',
    order = [],
    deposit = [],
    service = [],
    high = [],
}) {
    const { auth } = usePage().props;
    const isUser = Boolean(auth?.user);
    const Layout = isUser ? UserLayout : GuestLayout;
    const isPrevious = period === 'previous';
    const periodText = isPrevious ? 'Bulan Lalu' : 'Bulan Ini';

    return (
        <Layout>
            <Head title="Hall Of Fame" />

            <div className={cn('space-y-6', !isUser && 'mx-auto w-full max-w-6xl px-4 py-8')}>
                <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                    <div className="space-y-1">
                        <h1 className="flex items-center gap-2 text-2xl font-semibold tracking-tight md:text-3xl">
                            <Trophy className="size-6 text-primary" aria-hidden="true" />
                            Hall Of Fame
                        </h1>
                        <p className="flex items-center gap-2 text-sm text-muted-foreground">
                            Peringkat pengguna dan layanan terbaik {periodText.toLowerCase()}.
                            {monthLabel && <Badge variant="outline">{monthLabel}</Badge>}
                        </p>
                    </div>
                    <Button asChild variant="outline" size="sm">
                        <Link href={isPrevious ? '/hall-of-fame' : '/hall-of-fame/previous'}>
                            <CalendarDays />
                            {isPrevious ? 'Kembali ke Bulan Ini' : 'Lihat Bulan Lalu'}
                        </Link>
                    </Button>
                </div>

                {!enabled && (
                    <Alert className="border-amber-200 bg-amber-50 text-amber-800">
                        <TriangleAlert className="text-amber-600" />
                        <AlertTitle>Fitur dinonaktifkan</AlertTitle>
                        <AlertDescription className="text-amber-700">
                            Fitur Hall Of Fame sedang dinonaktifkan oleh pengelola situs.
                        </AlertDescription>
                    </Alert>
                )}

                <div className="grid gap-4 lg:grid-cols-2">
                    <Board
                        title={`Top Pemesanan ${periodText}`}
                        rows={order}
                        icon={ShoppingCart}
                        renderValue={(row) => `${formatRupiah(row.rupiah)} (${formatInteger(row.total)})`}
                        emptyText="Belum ada pesanan sukses pada periode ini."
                    />
                    <Board
                        title={`Top Deposit ${periodText}`}
                        rows={deposit}
                        icon={Wallet}
                        renderValue={(row) => `${formatRupiah(row.rupiah)} (${formatInteger(row.total)})`}
                        emptyText="Belum ada deposit sukses pada periode ini."
                    />
                    <Board
                        title={`Top Layanan Terlaris ${periodText}`}
                        rows={service}
                        icon={Tags}
                        renderValue={(row) => `${formatInteger(row.total)}x dipesan`}
                        emptyText="Belum ada pesanan layanan pada periode ini."
                    />
                    <Board
                        title={`Layanan Dengan Penjualan Tertinggi ${periodText}`}
                        rows={high}
                        icon={TrendingUp}
                        renderValue={(row) =>
                            `${formatRupiah(row.rupiah)} (${formatInteger(row.total)}x dipesan)`
                        }
                        emptyText="Belum ada penjualan layanan pada periode ini."
                    />
                </div>
            </div>
        </Layout>
    );
}
