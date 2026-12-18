import { Head } from '@inertiajs/react';
import { ShieldAlert } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';

/**
 * Placeholder modul hak akses. Controller AccessController adalah
 * stub redirect 'Modul belum tersedia' (tidak ada tabel access /
 * kolom sub_access pada skema nyata), sehingga halaman ini hanya
 * tercapai bila routing kelak me-render-nya langsung.
 */
export default function AccessIndex() {
    return (
        <AdminLayout>
            <Head title="Hak Akses" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Hak Akses</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Modul hak akses admin belum tersedia pada skema database saat ini.
                    </p>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2">
                            <ShieldAlert className="size-4" aria-hidden="true" />
                            Hak Akses
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <p className="text-sm text-muted-foreground">
                            Modul belum tersedia. Modul hak akses admin belum tersedia pada skema database saat ini. CRUD
                            akun admin dikelola melalui menu Admin.
                        </p>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
