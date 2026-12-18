import { Head, Link, usePage } from '@inertiajs/react';
import { Search } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import TableLoadingOverlay from '../../../components/table-loading-overlay.jsx';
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

function paginationLabel(label) {
    return String(label ?? '')
        .replace(/&laquo;/g, '«')
        .replace(/&raquo;/g, '»');
}

function Pagination({ links }) {
    if (!links?.length) {
        return null;
    }

    return (
        <nav className="flex flex-wrap items-center gap-1.5" aria-label="Paginasi lokasi pengguna">
            {links.map((link, index) =>
                link.url ? (
                    <Button key={`${index}-${link.label}`} asChild variant={link.active ? 'default' : 'outline'} size="sm">
                        <Link href={link.url} aria-current={link.active ? 'page' : undefined} preserveState preserveScroll>
                            {paginationLabel(link.label)}
                        </Link>
                    </Button>
                ) : (
                    <Button key={`${index}-${link.label}`} type="button" variant="outline" size="sm" disabled>
                        {paginationLabel(link.label)}
                    </Button>
                ),
            )}
        </nav>
    );
}

export default function LocationsIndex({ locations, filters = {} }) {
    const page = usePage();
    const firstError = page.props?.errors ? Object.values(page.props.errors)[0] : null;
    const errorMessage = flashMessage(firstError);

    const { formRef, loading, onSubmit, onChange } = useLiveFilterForm({ debounce: 200 });

    const rows = locations?.data ?? [];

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
                        <TableLoadingOverlay loading={loading}>
                            <Table className="min-w-[720px]">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>ID</TableHead>
                                        <TableHead>Username</TableHead>
                                        <TableHead>Latitude</TableHead>
                                        <TableHead>Longitude</TableHead>
                                        <TableHead>Tanggal &amp; Waktu</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {rows.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan="5" className="h-24 text-center text-muted-foreground">
                                                Belum ada data lokasi.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        rows.map((row) => (
                                            <TableRow key={row.id}>
                                                <TableCell className="font-medium">{row.id}</TableCell>
                                                <TableCell>{displayValue(row.username)}</TableCell>
                                                <TableCell className="tabular-nums">{displayValue(latitudeOf(row))}</TableCell>
                                                <TableCell className="tabular-nums">{displayValue(longitudeOf(row))}</TableCell>
                                                <TableCell className="text-muted-foreground">{displayValue(dateOf(row))}</TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>

                            <div className="flex flex-wrap items-center justify-between gap-3 pt-4">
                                <Pagination links={locations?.links} />
                                {locations?.total !== undefined && (
                                    <span className="text-sm text-muted-foreground">Total data: {locations.total}</span>
                                )}
                            </div>
                        </TableLoadingOverlay>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
