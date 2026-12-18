import { Head } from '@inertiajs/react';
import { Inbox } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Alert, AlertDescription, AlertTitle } from '../../../components/ui/alert.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';

export default function RequestUserIndex({ requests = [], note }) {
    const rows = Array.isArray(requests) ? requests : [];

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
                        <Table className="min-w-[640px]">
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Data</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {rows.length === 0 ? (
                                    <TableRow>
                                        <TableCell className="h-24 text-center text-muted-foreground">
                                            Tidak ada data request user. Endpoint CI adalah stub tanpa sumber data, jadi tidak ada daftar
                                            yang bisa ditampilkan.
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    rows.map((row, index) => (
                                        <TableRow key={row?.id ?? index} className="align-top">
                                            <TableCell className="text-muted-foreground">{String(row)}</TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                        </Table>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
