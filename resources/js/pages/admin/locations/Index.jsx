import { Head, usePage } from '@inertiajs/react';
import { Search } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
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

// Kolom CI memakai ejaan langtitude/longtitude/tanggal; fallback
// mencakup ejaan baku (latitude/longitude/tangga) bila skema kelak
// memakai nama tersebut.
function latitudeOf(row) {
    return row.langtitude ?? row.latitude ?? null;
}

function longitudeOf(row) {
    return row.longtitude ?? row.longitude ?? null;
}

function dateOf(row) {
    return row.tanggal ?? row.tangga ?? row.created_at ?? null;
}

export default function LocationsIndex({ locations, filters = {} }) {
    const page = usePage();
    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const columns = [
        {
            id: 'id',
            accessorKey: 'id',
            headerName: 'ID',
            header: ({ column }) => <DataTableColumnHeader column={column} title="ID" />,
            cell: ({ row }) => <span className="font-medium">{row.original.id}</span>,
            width: '70px',
        },
        {
            id: 'username',
            accessorKey: 'username',
            headerName: 'Username',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Username" />,
            cell: ({ row }) => displayValue(row.original.username),
        },
        {
            id: 'latitude',
            accessorFn: (row) => latitudeOf(row),
            headerName: 'Latitude',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Latitude" />,
            cell: ({ row }) => <span className="tabular-nums">{displayValue(latitudeOf(row.original))}</span>,
        },
        {
            id: 'longitude',
            accessorFn: (row) => longitudeOf(row),
            headerName: 'Longitude',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Longitude" />,
            cell: ({ row }) => <span className="tabular-nums">{displayValue(longitudeOf(row.original))}</span>,
        },
        {
            id: 'tanggal',
            accessorFn: (row) => dateOf(row),
            headerName: 'Tanggal & Waktu',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Tanggal & Waktu" />,
            cell: ({ row }) => (
                <span className="text-muted-foreground">{displayValue(dateOf(row.original))}</span>
            ),
        },
    ];

    return (
        <AdminLayout>
            <Head title="Lokasi Pengguna" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Lokasi Pengguna</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Koordinat terakhir dan waktu pengiriman lokasi pengguna (read-only).
                    </p>
                </div>

                {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

                <Card>
                    <CardHeader>
                        <CardTitle>Cari Lokasi Pengguna</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form
                            ref={formRef}
                            onSubmit={onSubmit}
                            onChange={onChange}
                            className="flex flex-wrap items-end gap-3"
                        >
                            <div className="grid min-w-56 flex-1 gap-2">
                                <Label htmlFor="location-search">Cari username</Label>
                                <Input
                                    id="location-search"
                                    name="search"
                                    type="search"
                                    defaultValue={filters.search ?? ''}
                                    placeholder="Cari username…"
                                    aria-label="Cari lokasi pengguna"
                                />
                            </div>
                            <Button type="submit">
                                <Search aria-hidden="true" />
                                Cari
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>Daftar Lokasi</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <DataTable
                            columns={columns}
                            tableData={locations}
                            isLoading={loading}
                            emptyText="Belum ada data lokasi."
                            showSearch={false}
                            showFilterToggle={false}
                            showRowsPerPage={false}
                            card={false}
                            storageKey="table_locations_index"
                        />
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
