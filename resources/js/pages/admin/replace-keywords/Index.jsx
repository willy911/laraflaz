import { Link, router, usePage } from '@inertiajs/react';
import { Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { useConfirm } from '../../../components/confirm-dialog.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Checkbox } from '../../../components/ui/checkbox.jsx';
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

export default function ReplaceKeywordsIndex({ replaceKeywords, filters = {} }) {
    const page = usePage();
    const confirm = useConfirm();
    const basePath = (page.url ?? '/admin/replace-keyword').split('?')[0];
    const rows = replaceKeywords?.data ?? [];
    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const [selectedIds, setSelectedIds] = useState([]);
    const [processing, setProcessing] = useState(false);

    const rowsKey = rows.map((row) => row.id).join(',');
    const currentUrl = page.url ?? basePath;

    useEffect(() => {
        setSelectedIds((previous) => (previous.length === 0 ? previous : []));
        setProcessing(false);
    }, [rowsKey, currentUrl]);

    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const destroy = (entry) => {
        confirm({
            title: 'Hapus Replace Keyword',
            description: `Hapus replace keyword "${entry.name}"?`,
            confirmLabel: 'Hapus',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.delete(`${basePath}/${entry.id}`, { preserveScroll: true });
            },
        });
    };

    const bulkDestroy = () => {
        if (processing || selectedIds.length === 0) {
            return;
        }

        confirm({
            title: 'Hapus Replace Keyword Terpilih',
            description: `Hapus ${selectedIds.length} replace keyword terpilih?`,
            confirmLabel: 'Hapus Terpilih',
            confirmVariant: 'destructive',
            onConfirm: () => {
                router.post(
                    '/admin/replace-keyword/bulk-delete',
                    { ids: selectedIds },
                    {
                        preserveScroll: true,
                        onStart: () => setProcessing(true),
                        onFinish: () => setProcessing(false),
                        onSuccess: () => setSelectedIds([]),
                        onError: (errors) => {
                            const first = Object.values(errors ?? {})[0];
                            toast.error(typeof first === 'string' ? first : 'Gagal menghapus replace keyword terpilih.');
                        },
                    },
                );
            },
        });
    };

    const rowSelection = Object.fromEntries(selectedIds.map((id) => [String(id), true]));

    const handleRowSelectionChange = (selection) => {
        const nextIds = Object.keys(selection ?? {})
            .filter((key) => selection[key])
            .map((key) => (/^\d+$/.test(key) ? Number(key) : key));

        setSelectedIds(nextIds);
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
                    disabled={rows.length === 0 || processing}
                    aria-label="Pilih semua replace keyword"
                />
            ),
            cell: ({ row }) => (
                <Checkbox
                    checked={row.getIsSelected()}
                    onCheckedChange={(checked) => row.toggleSelected(Boolean(checked))}
                    disabled={processing}
                    aria-label={`Pilih replace keyword ${row.original.name ?? row.original.id}`}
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
            cell: ({ row }) => displayValue(row.original.id),
        },
        {
            id: 'name',
            accessorKey: 'name',
            headerName: 'Kata Kunci',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Kata Kunci" />,
            cell: ({ row }) => (
                <span className="font-medium text-foreground">{displayValue(row.original.name)}</span>
            ),
        },
        {
            id: 'target',
            accessorKey: 'target',
            headerName: 'Kata Ganti',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Kata Ganti" />,
            cell: ({ row }) => <span className="text-muted-foreground">{displayValue(row.original.target)}</span>,
        },
        {
            id: 'actions',
            headerName: 'Aksi',
            enableSorting: false,
            enableHiding: false,
            header: () => <div className="text-center">Aksi</div>,
            cell: ({ row }) => {
                const entry = row.original;

                return (
                    <div className="flex items-center justify-center gap-1.5">
                        <Button variant="outline" size="icon" asChild>
                            <Link href={`${basePath}/${entry.id}/edit`} title="Edit" aria-label="Edit">
                                <Pencil className="h-4 w-4" aria-hidden="true" />
                            </Link>
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            size="icon"
                            onClick={() => destroy(entry)}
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
        <AdminLayout title="Replace Keyword" breadcrumbs={[{ label: 'Replace Keyword', href: basePath }]}>
            <div className="space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">Replace Keyword</h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {replaceKeywords?.total
                                ? `${replaceKeywords.total} data ditemukan.`
                                : 'Kelola pasangan kata kunci dan kata ganti.'}
                        </p>
                    </div>
                    <Button asChild>
                        <Link href={`${basePath}/create`}>
                            <Plus aria-hidden="true" />
                            Tambah Replace Keyword
                        </Link>
                    </Button>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Filter Replace Keyword</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form ref={formRef} onSubmit={onSubmit} onChange={onChange} className="flex flex-wrap items-end gap-3">
                            <div className="grid min-w-52 flex-1 gap-2">
                                <Label htmlFor="replace-keyword-search">Cari kata kunci</Label>
                                <Input
                                    id="replace-keyword-search"
                                    name="search"
                                    type="text"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Ketik kata kunci…"
                                    autoComplete="off"
                                />
                            </div>
                            <div className="flex items-center gap-2">
                                <Button type="submit">Filter</Button>
                                <Button variant="outline" asChild>
                                    <Link href={basePath}>
                                        <RotateCcw aria-hidden="true" />
                                        Reset
                                    </Link>
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <DataTable
                    title="Daftar Replace Keyword"
                    columns={columns}
                    tableData={replaceKeywords}
                    isLoading={loading}
                    emptyText="Belum ada replace keyword."
                    showSearch={false}
                    showFilterToggle={false}
                    showRowsPerPage={false}
                    storageKey="table_replace_keywords_index"
                    rowSelection={rowSelection}
                    onRowSelectionChange={handleRowSelectionChange}
                    additionalButton={
                        selectedIds.length > 0 ? (
                            <div className="flex w-full items-center justify-end gap-2">
                                <span className="text-sm text-muted-foreground">{selectedIds.length} dipilih</span>
                                <Button
                                    type="button"
                                    variant="destructive"
                                    size="sm"
                                    onClick={bulkDestroy}
                                    disabled={processing}
                                >
                                    <Trash2 className="h-4 w-4" aria-hidden="true" />
                                    {processing ? 'Menghapus…' : 'Hapus'}
                                </Button>
                            </div>
                        ) : null
                    }
                />
            </div>
        </AdminLayout>
    );
}
