import { Head, usePage } from '@inertiajs/react';
import { FileText } from 'lucide-react';
import GuestLayout from '../../Layouts/GuestLayout.jsx';
import UserLayout from '../../Layouts/UserLayout.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../components/ui/card.jsx';
import { toPlainText } from './_shared.js';

/**
 * Halaman statis — pola Card shadcn wuzzuser (CardHeader ber-ikon +
 * CardContent). Props `page.{title,slug,content}`, layout kondisional,
 * dan isi teks polos existing tidak berubah; hanya kelas Bootstrap lama
 * diganti Tailwind.
 */
export default function Page({ page }) {
    const { auth } = usePage().props;
    const Layout = auth?.user ? UserLayout : GuestLayout;
    const current = page ?? {};
    const content = toPlainText(current.content);

    return (
        <Layout>
            <Head title={current.title || 'Halaman'} />

            <Card>
                <CardHeader>
                    <CardTitle className="flex items-center gap-2 text-brand">
                        <FileText className="size-4" />
                        {current.title}
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    {content !== '' ? (
                        <p className="whitespace-pre-line text-sm leading-relaxed text-slate-700">{content}</p>
                    ) : (
                        <p className="text-sm text-slate-500">Halaman ini belum memiliki konten.</p>
                    )}
                </CardContent>
            </Card>
        </Layout>
    );
}
