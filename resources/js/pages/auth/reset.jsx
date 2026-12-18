import { Link, useForm, usePage } from '@inertiajs/react';
import { Loader2, Lock, Mail } from 'lucide-react';
import { useState } from 'react';

import CaptchaWidget from '../../components/captcha-widget.jsx';
import { Button } from '../../components/ui/button.jsx';
import { Input } from '../../components/ui/input.jsx';
import { Label } from '../../components/ui/label.jsx';
import AuthLayout, { InputError } from './AuthLayout.jsx';

const ICON_CLASS =
    'pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground';

export default function Reset({ token, email }) {
    const { captcha } = usePage().props;
    const [captchaKey, setCaptchaKey] = useState(0);
    const { data, setData, post, processing, errors, reset } = useForm({
        token: token ?? '',
        email: email ?? '',
        password: '',
        password_confirmation: '',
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
            title="Reset Password"
            heading="Reset Password"
            description="Silahkan isi dengan kata sandi baru."
        >
            <form onSubmit={submit} autoComplete="off" className="grid gap-4">
                <input type="hidden" name="token" value={data.token} readOnly />

                <div className="grid gap-2">
                    <Label htmlFor="email">Email</Label>
                    <div className="relative">
                        <Mail aria-hidden="true" className={ICON_CLASS} />
                        <Input
                            id="email"
                            type="email"
                            name="email"
                            autoComplete="email"
                            placeholder="Masukkan Email Yang Terdaftar"
                            value={data.email}
                            readOnly
                            onChange={(event) => setData('email', event.target.value)}
                            aria-invalid={errors.email ? true : undefined}
                            className="bg-muted/50 pl-9"
                        />
                    </div>
                    <InputError message={errors.email} />
                </div>

                <div className="grid gap-2">
                    <Label htmlFor="password">Password Baru</Label>
                    <div className="relative">
                        <Lock aria-hidden="true" className={ICON_CLASS} />
                        <Input
                            id="password"
                            type="password"
                            name="password"
                            autoComplete="new-password"
                            placeholder="Masukkan Password Baru"
                            value={data.password}
                            onChange={(event) => setData('password', event.target.value)}
                            aria-invalid={errors.password ? true : undefined}
                            className="pl-9"
                        />
                    </div>
                    <InputError message={errors.password} />
                </div>

                <div className="grid gap-2">
                    <Label htmlFor="password_confirmation">Konfirmasi Password Baru</Label>
                    <div className="relative">
                        <Lock aria-hidden="true" className={ICON_CLASS} />
                        <Input
                            id="password_confirmation"
                            type="password"
                            name="password_confirmation"
                            autoComplete="new-password"
                            placeholder="Konfirmasi Password Baru"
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

                <InputError message={errors.token} />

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
                    {processing ? 'Mohon Tunggu...' : 'Ubah'}
                </Button>

                <p className="text-center text-sm text-muted-foreground">
                    Belum punya akun?{' '}
                    <Link
                        href="/register"
                        className="font-medium text-primary underline-offset-4 hover:underline"
                    >
                        Daftar Sekarang
                    </Link>
                </p>
            </form>
        </AuthLayout>
    );
}
