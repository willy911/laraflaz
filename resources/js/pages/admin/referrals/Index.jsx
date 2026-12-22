import { Head, Link } from '@inertiajs/react';
import { Filter, RotateCcw } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';
import { formatDateTime, formatInteger } from '../../../lib/utils.js';

export default function ReferralIndex({ referrals, filters = {} }) {
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="whitespace-nowrap font-medium">{row.original.id}</span>,
        },
        {
            id: 'referrer',
            headerName: 'Pengguna',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Pengguna" />,
            cell: ({ row }) => {
                const referral = row.original;

                return (
                    <span className="whitespace-nowrap text-muted-foreground">
                        {referral.referrer_username ??
                            referral.refferal ??
                            (referral.user_id ? `#${referral.user_id}` : '-')}
                    </span>
                );
            },
        },
        {
            id: 'referred',
            headerName: 'Refferal',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Refferal" />,
            cell: ({ row }) => {
                const referral = row.original;

                return (
                    <span className="whitespace-nowrap text-muted-foreground">
                        {referral.referred_username ??
                            referral.username ??
                            (referral.user_refferal_id ? `#${referral.user_refferal_id}` : '-')}
                    </span>
                );
            },
        },
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Tanggal / Waktu',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal / Waktu" />,
            cell: ({ row }) => (
                <span className="whitespace-nowrap text-muted-foreground">
                    {formatDateTime(row.original.created_at)}
                </span>
            ),
        },
    ];

    return (
        <AdminLayout>
            <Head title="Referral" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Refferal</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {referrals?.total
                            ? `${formatInteger(referrals.total)} referral ditemukan.`
                            : 'Relasi pereferral dan pengguna yang direferensikan (read-only).'}
                    </p>
                </div>


                <Card>
                    <CardHeader>
                        <CardTitle>Filter Referral</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid w-56 gap-2">
                                <Label htmlFor="referral-search">Cari (username)</Label>
                                <Input
                                    id="referral-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Kata kunci"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="referral-date-from">Dari tanggal</Label>
                                <Input id="referral-date-from" name="date_from" type="date" defaultValue={filters.date_from ?? ''} />
                            </div>
                            <div className="grid w-44 gap-2">
                                <Label htmlFor="referral-date-to">Sampai tanggal</Label>
                                <Input id="referral-date-to" name="date_to" type="date" defaultValue={filters.date_to ?? ''} />
                            </div>
                            <Button type="submit" size="sm">
                                <Filter className="h-4 w-4" aria-hidden="true" />
                                Filter
                            </Button>
                            <Button type="button" variant="outline" size="sm" asChild>
                                <Link href="/admin/referral">
                                    <RotateCcw className="h-4 w-4" aria-hidden="true" />
                                    Reset
                                </Link>
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <DataTable
                    title="Refferal"
                    columns={columns}
                    tableData={referrals}
                    isLoading={loading}
                    emptyText="Belum ada referral."
                    showSearch={false}
                    showFilterToggle={false}
                    showRowsPerPage={false}
                    storageKey="table_referrals_index"
                />
            </div>
        </AdminLayout>
    );
}
