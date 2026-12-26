import { Link, useForm, usePage } from '@inertiajs/react';
import { AtSign, Info, Loader2, Lock, Mail, Phone, User } from 'lucide-react';
import { useState } from 'react';

import GoogleAuthButton, { AuthDivider } from '../../components/auth/GoogleAuthButton.jsx';
import CaptchaWidget from '../../components/captcha-widget.jsx';
import { Alert, AlertDescription } from '../../components/ui/alert.jsx';
import { Button } from '../../components/ui/button.jsx';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '../../components/ui/dialog.jsx';
import { Input } from '../../components/ui/input.jsx';
import { Label } from '../../components/ui/label.jsx';
import AuthLayout, { InputError } from './AuthLayout.jsx';

const ICON_CLASS =
    'pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground';

export default function Register() {
    const { referrer, websiteConfig, captcha, googleAuthEnabled } = usePage().props;
    const [captchaKey, setCaptchaKey] = useState(0);

    const googleAuthHref = referrer
        ? `/auth/google/redirect?refferal=${encodeURIComponent(referrer)}`
        : '/auth/google/redirect';

    const registerTosRaw = websiteConfig?.register_tos;
    const registerTos = typeof registerTosRaw === 'string' ? registerTosRaw : '';
    const hasRegisterTos = registerTos.trim() !== '';

    const { data, setData, post, processing, errors, reset } = useForm({
        email: '',
        full_name: '',
        username: '',
        whatsapp_number: '',
        password: '',
        password_confirmation: '',
        // Diteruskan dari /register/{refferal} agar tetap terbaca saat submit.
        refferal: referrer ?? '',
        captcha_token: '',
    });

    const submit = (event) => {
        event.preventDefault();
        post(window.location.pathname, {
            onFinish: () => {
                reset('password', 'password_confirmation');
                setData('captcha_token', '');
                setCaptchaKey((key) => key + 1);
            },
        });
    };

    return (
        <AuthLayout
            title="Daftar"
            heading="Daftar"
            description="Lengkapi data berikut untuk membuat akun baru."
            breadcrumbItems={[
                { name: 'Beranda', path: '/' },
                { name: 'Daftar', path: '/register' },
            ]}
        >
            <form onSubmit={submit} id="auth" className="grid gap-4">
                {googleAuthEnabled && (
                    <div className="grid gap-4">
                        <GoogleAuthButton
                            href={googleAuthHref}
                            label="Daftar dengan Google"
                        />
                        <AuthDivider />
                    </div>
                )}

                <input type="hidden" name="refferal" value={data.refferal} readOnly />

                {referrer && (
                    <Alert>
                        <Info />
                        <AlertDescription>
                            Anda mendaftar melalui referral:{' '}
                            <span className="font-semibold text-foreground">{referrer}</span>
                        </AlertDescription>
                    </Alert>
                )}

                <div className="grid gap-2">
                    <Label htmlFor="email">Email</Label>
                    <div className="relative">
                        <Mail aria-hidden="true" className={ICON_CLASS} />
                        <Input
                            id="email"
                            type="email"
                            name="email"
                            autoComplete="email"
                            placeholder="contoh@gmail.com"
                            value={data.email}
                            onChange={(event) => setData('email', event.target.value)}
                            aria-invalid={errors.email ? true : undefined}
                            className="pl-9"
                        />
                    </div>
                    <p className="text-xs text-muted-foreground">
                        Hanya email @gmail.com, @yahoo.com, atau @outlook.com.
                    </p>
                    <InputError message={errors.email} />
                </div>

                <div className="grid gap-2">
                    <Label htmlFor="full_name">Nama Lengkap</Label>
                    <div className="relative">
                        <User aria-hidden="true" className={ICON_CLASS} />
                        <Input
                            id="full_name"
                            type="text"
                            name="full_name"
                            autoComplete="name"
                            placeholder="Masukkan Nama Lengkap"
                            value={data.full_name}
                            onChange={(event) => setData('full_name', event.target.value)}
                            aria-invalid={errors.full_name ? true : undefined}
                            className="pl-9"
                        />
                    </div>
                    <InputError message={errors.full_name} />
                </div>

                <div className="grid gap-2">
                    <Label htmlFor="username">Username</Label>
                    <div className="relative">
                        <AtSign aria-hidden="true" className={ICON_CLASS} />
                        <Input
                            id="username"
                            type="text"
                            name="username"
                            autoComplete="username"
                            placeholder="Masukkan Username"
                            value={data.username}
                            onChange={(event) => setData('username', event.target.value)}
                            aria-invalid={errors.username ? true : undefined}
                            className="pl-9"
                        />
                    </div>
                    <InputError message={errors.username} />
                </div>

                <div className="grid gap-2">
                    <Label htmlFor="whatsapp_number">Nomor Whatsapp</Label>
                    <div className="relative">
                        <Phone aria-hidden="true" className={ICON_CLASS} />
                        <Input
                            id="whatsapp_number"
                            type="text"
                            name="whatsapp_number"
                            autoComplete="tel"
                            placeholder="Masukkan nomor whatsapp"
                            value={data.whatsapp_number}
                            onChange={(event) => setData('whatsapp_number', event.target.value)}
                            aria-invalid={errors.whatsapp_number ? true : undefined}
                            className="pl-9"
                        />
                    </div>
                    <p className="text-xs text-muted-foreground">Harap isi dengan awalan 62</p>
                    <InputError message={errors.whatsapp_number} />
                </div>

                <div className="grid gap-2">
                    <Label htmlFor="password">Password</Label>
                    <div className="relative">
                        <Lock aria-hidden="true" className={ICON_CLASS} />
                        <Input
                            id="password"
                            type="password"
                            name="password"
                            autoComplete="new-password"
                            placeholder="Masukkan Password"
                            value={data.password}
                            onChange={(event) => setData('password', event.target.value)}
                            aria-invalid={errors.password ? true : undefined}
                            className="pl-9"
                        />
                    </div>
                    <InputError message={errors.password} />
                </div>

                <div className="grid gap-2">
                    <Label htmlFor="password_confirmation">Konfirmasi Password</Label>
                    <div className="relative">
                        <Lock aria-hidden="true" className={ICON_CLASS} />
                        <Input
                            id="password_confirmation"
                            type="password"
                            name="password_confirmation"
                            autoComplete="new-password"
                            placeholder="Konfirmasi Password"
                            value={data.password_confirmation}
                            onChange={(event) =>
                                setData('password_confirmation', event.target.value)
                            }
                            aria-invalid={errors.password_confirmation ? true : undefined}
                            className="pl-9"
                        />
                    </div>
                    <InputError message={errors.password_confirmation} />
                </div>

                {hasRegisterTos && (
                    <p className="text-center text-sm text-muted-foreground">
                        Dengan mendaftar, Anda menyetujui{' '}
                        <Dialog>
                            <DialogTrigger asChild>
                                <Button
                                    type="button"
                                    variant="link"
                                    className="h-auto p-0 align-baseline text-sm font-medium"
                                >
                                    Ketentuan Layanan
                                </Button>
                            </DialogTrigger>
                            <DialogContent className="sm:max-w-2xl">
                                <DialogHeader>
                                    <DialogTitle>Ketentuan Layanan</DialogTitle>
                                </DialogHeader>
                                <div
                                    className="max-h-[60vh] overflow-y-auto pr-1 text-sm leading-relaxed text-muted-foreground [&_p]:mb-2 [&_ul]:mb-2 [&_ul]:list-disc [&_ul]:pl-5 [&_ol]:mb-2 [&_ol]:list-decimal [&_ol]:pl-5 [&_li]:mb-1 [&_strong]:font-semibold [&_b]:font-semibold [&_a]:text-primary [&_a]:underline"
                                    dangerouslySetInnerHTML={{ __html: registerTos }}
                                />
                            </DialogContent>
                        </Dialog>
                    </p>
                )}

                <div className="grid gap-2">
                    <CaptchaWidget
                        captcha={captcha}
                        resetKey={captchaKey}
                        onToken={(token) => setData('captcha_token', token ?? '')}
                    />
                    <InputError message={errors.captcha_token} />
                </div>

                <Button type="submit" className="mt-2 w-full" disabled={processing}>
                    {processing && <Loader2 className="size-4 animate-spin" />}
                    {processing ? 'Mohon Tunggu...' : 'Daftar'}
                </Button>

                <p className="text-center text-sm text-muted-foreground">
                    Sudah punya akun?{' '}
                    <Link href="/login" className="font-medium text-primary underline-offset-4 hover:underline">
                        Login
                    </Link>
                </p>
            </form>
        </AuthLayout>
    );
}
