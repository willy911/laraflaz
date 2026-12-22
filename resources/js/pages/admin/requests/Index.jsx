import { Head } from '@inertiajs/react';
import { Inbox } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { DataTableColumnHeader } from '../../../components/datatable/data-table-column-header.jsx';
import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';

export default function RequestUserIndex({ requests = [], note }) {
    const rows = Array.isArray(requests) ? requests : [];

    const columns = [
        {
            id: 'data',
            accessorFn: (row) => String(row),
            headerName: 'Data',
            header: ({ column }) => <DataTableColumnHeader column={column} title="Data" />,
            cell: ({ row }) => <span className="text-muted-foreground">{String(row.original)}</span>,
        },
    ];

    return (
        <AdminLayout>
            <Head title="Request User" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Request User</h1>
                    <p className="mt-1 text-sm text-muted-foreground">Halaman read-only untuk endpoint CI admin/Request@user.</p>
                </div>


                {note && (
                    <Alert>
                        <Inbox className="h-4 w-4" aria-hidden="true" />
                        <AlertTitle>Catatan porting</AlertTitle>
                        <AlertDescription>{note}</AlertDescription>
                    </Alert>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>Request User</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <DataTable
                            columns={columns}
                            data={rows}
                            emptyText="Tidak ada data request user. Endpoint CI adalah stub tanpa sumber data, jadi tidak ada daftar yang bisa ditampilkan."
                            showSearch={false}
                            showFilterToggle={false}
                            card={false}
                            storageKey="table_requests_user_index"
                        />
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
