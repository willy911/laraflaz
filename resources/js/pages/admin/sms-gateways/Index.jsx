import { Head, Link, router, usePage } from '@inertiajs/react';
import { Pencil, Plus, Search, Trash2 } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import useLiveFilterForm from '../../../hooks/useLiveFilterForm.js';

function flashMessage(value) {
    if (typeof value === 'string') {
        return value;
    }

    return value?.msg ?? value?.message ?? null;
}

function displayValue(value) {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return value;
}

function maskedCell(filled) {
    return filled ? '••••••••' : '-';
}

export default function SmsGatewaysIndex({ smsGateways, filters = {}, secretColumns = [] }) {
    const page = usePage();
    const confirm = useConfirm();
    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    function destroy(item) {
        confirm({
            title: 'Hapus SMS Gateway',
            description: `Hapus SMS gateway #${item.id} (${item.target ?? ''})?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`/admin/sms-gateways/${item.id}`, { preserveScroll: true });
            },
        });
    }

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="font-medium">{row.original.id}</span>,
        },
        {
            id: 'target',
            accessorKey: 'target',
            headerName: 'Target',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Target" />,
            cell: ({ row }) => displayValue(row.original.target),
        },
        {
            id: 'msg',
            accessorKey: 'msg',
            headerName: 'Pesan',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Pesan" />,
            cell: ({ row }) => (
                <span className="block max-w-[360px] whitespace-normal text-muted-foreground">
                    {displayValue(row.original.msg)}
                </span>
            ),
        },
        ...secretColumns.map((secretColumn, index) => ({
            id: `secret_${index}`,
            accessorKey: `${secretColumn}_filled`,
            headerName: secretColumn,
            header: ({ column }) => <DataTableColumnHeader column={column} title={secretColumn} />,
            cell: ({ row }) => (
                <span className="font-mono text-muted-foreground">
                    {maskedCell(row.original[`${secretColumn}_filled`])}
                </span>
            ),
        })),
        {
            id: 'created_at',
            accessorKey: 'created_at',
            headerName: 'Dibuat',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Dibuat" />,
            cell: ({ row }) => (
                <span className="text-muted-foreground">{displayValue(row.original.created_at)}</span>
            ),
        },
        {
            id: 'updated_at',
            accessorKey: 'updated_at',
            headerName: 'Diperbarui',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Diperbarui" />,
            cell: ({ row }) => (
                <span className="text-muted-foreground">{displayValue(row.original.updated_at)}</span>
            ),
        },
        {
            id: 'actions',
            headerName: 'Aksi',
            enableSorting: false,
            enableHiding: false,
            header: () => <div className="text-center">Aksi</div>,
            cell: ({ row }) => {
                const item = row.original;

                return (
                    <div className="flex items-center justify-center gap-1.5">
                        <Button variant="outline" size="icon" asChild>
                            <Link
                                href={`/admin/sms-gateways/${item.id}/edit`}
                                title="Edit"
                                aria-label="Edit"
                            >
                                <Pencil className="h-4 w-4" aria-hidden="true" />
                            </Link>
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            size="icon"
                            onClick={() => destroy(item)}
                            title="Hapus"
                            aria-label="Hapus"
                        >
                            <Trash2 className="h-4 w-4" aria-hidden="true" />
                        </Button>
                    </div>
                );
            },
            width: '110px',
        },
    ];

    return (
        <AdminLayout>
            <Head title="SMS Gateway" />

            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">SMS Gateway</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Kredensial gateway hanya ditandai terisi atau tidak — nilainya tidak ditampilkan.
                        </p>
                    </div>
                    <Button asChild>
                        <Link href="/admin/sms-gateways/create">
                            <Plus aria-hidden="true" />
                            Tambah SMS Gateway
                        </Link>
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Cari SMS Gateway</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form
                            ref={formRef}
                            onSubmit={onSubmit}
                            onChange={onChange}
                            className="flex flex-wrap items-end gap-3"
                        >
                            <div className="grid min-w-56 flex-1 gap-2">
                                <Label htmlFor="sms-gateway-search">Cari target atau pesan</Label>
                                <Input
                                    id="sms-gateway-search"
                                    name="search"
                                    type="search"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Cari target atau pesan…"
                                    aria-label="Cari SMS gateway"
                                />
                            </div>
                            <Button type="submit">
                                <Search aria-hidden="true" />
                                Cari
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <DataTable
                    title="Daftar SMS Gateway"
                    columns={columns}
                    tableData={smsGateways}
                    isLoading={loading}
                    emptyText="Belum ada SMS gateway."
                    showSearch={false}
                    showFilterToggle={false}
                    showRowsPerPage={false}
                    storageKey="table_sms_gateways_index"
                />
            </div>
        </AdminLayout>
    );
}
