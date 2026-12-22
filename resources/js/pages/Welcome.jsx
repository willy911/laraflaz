import { Head } from '@inertiajs/react';
import { DataTable } from '../components/datatable/data-table.jsx';

export default function Welcome({ counts, usersCount, servicesCount, dbError, websiteConfig }) {
    const users = counts?.users ?? usersCount ?? null;
    const services = counts?.services ?? servicesCount ?? null;
    const siteTitle = websiteConfig?.title || 'Flazpedia';

    const rows = [
        { key: 'user', table: 'user', count: users ?? '—' },
        { key: 'service', table: 'service', count: services ?? '—' },
    ];

    const columns = [
        {
            id: 'tabel',
            enableSorting: false,
            enableHiding: false,
            header: 'Tabel',
            cell: ({ row }) => <code>{row.original.table}</code>,
        },
        {
            id: 'jumlah',
            enableSorting: false,
            enableHiding: false,
            header: 'Jumlah baris',
            cell: ({ row }) => <span className="tabular-nums">{row.original.count}</span>,
        },
    ];

    return (
        <>
            <Head title={siteTitle} />
            <main className="flex min-h-screen flex-col items-center justify-center bg-neutral-50 px-6 py-12 text-neutral-900">
                <div className="w-full max-w-xl rounded-2xl border border-neutral-200 bg-white p-8 shadow-sm">
                    <p className="text-sm font-medium tracking-wide text-neutral-500 uppercase">
                        {siteTitle}
                    </p>
                    <h1 className="mt-2 text-2xl font-semibold">
                        Flazpedia — Laravel migration in progress
                    </h1>

                    {dbError ? (
                        <p className="mt-6 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                            {dbError} Halaman tetap tampil sebagai bukti fondasi
                            berjalan; periksa koneksi MySQL <code>fp_test</code>.
                        </p>
                    ) : (
                        <div className="mt-6 overflow-hidden rounded-lg border border-neutral-200">
                            <DataTable
                                title={null}
                                columns={columns}
                                data={rows}
                                card={false}
                                showToolbar={false}
                                showSearch={false}
                                showFilterToggle={false}
                                showRowsPerPage={false}
                                showColumnVisibility={false}
                                showFilterCard={false}
                                defaultPageSize={100}
                                storageKey={null}
                                emptyText="-"
                                getRowId={(row, index) => String(row?.key ?? index)}
                            />
                        </div>
                    )}

                    <p className="mt-6 text-sm leading-6 text-neutral-500">
                        Fondasi Laravel 12 + Inertia React (monolith). Hitungan
                        di atas dibaca read-only dari database lokal{' '}
                        <code>fp_test</code> sebagai bukti koneksi.
                    </p>
                </div>
            </main>
        </>
    );
}
