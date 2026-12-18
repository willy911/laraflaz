import { Link, useForm, usePage } from '@inertiajs/react';
import { Loader2, Mail } from 'lucide-react';
import { useState } from 'react';

import CaptchaWidget from '../../components/captcha-widget.jsx';
import { Button } from '../../components/ui/button.jsx';
import { Input } from '../../components/ui/input.jsx';
import { Label } from '../../components/ui/label.jsx';
import AuthLayout, { InputError } from './AuthLayout.jsx';

export default function Forgot() {
    const { captcha } = usePage().props;
    const [captchaKey, setCaptchaKey] = useState(0);
    const { data, setData, post, processing, errors } = useForm({
        email: '',
        captcha_token: '',
    });

    const submit = (event) => {
        event.preventDefault();
        post(window.location.pathname, {
            onFinish: () => {
                setData('captcha_token', '');
                setCaptchaKey((key) => key + 1);
            },
        });
    };

    return (
        <AuthLayout
            title="Lupa Password"
            heading="Lupa Password"
            description={
                <>
                    Masukan email Akun kamu. Tautan reset password akan dikirim ke email kamu.
                    Pastikan <em className="font-semibold not-italic">email</em> pada akun Anda aktif.
                </>
            }
        >
            <form onSubmit={submit} id="auth" className="grid gap-4">
                <div className="grid gap-2">
                    <Label htmlFor="email">Email</Label>
                    <div className="relative">
                        <Mail
                            aria-hidden="true"
                            className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
                        />
                        <Input
                            id="email"
                            type="email"
                            name="email"
                            autoComplete="email"
                            placeholder="Masukkan Email Yang Terdaftar"
                            value={data.email}
                            onChange={(event) => setData('email', event.target.value)}
                            aria-invalid={errors.email ? true : undefined}
                            className="pl-9"
                        />
                    </div>
                    <InputError message={errors.email} />
                </div>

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
                    {processing ? 'Mohon Tunggu...' : 'Kirim Link Reset Password'}
                </Button>

                <div className="flex items-center justify-between gap-3 text-sm text-muted-foreground">
                    <Link
                        href="/login"
                        className="font-medium text-primary underline-offset-4 hover:underline"
                    >
                        Masuk
                    </Link>
                    <Link
                        href="/register"
                        className="font-medium text-primary underline-offset-4 hover:underline"
                    >
                        Daftar
                    </Link>
                </div>
            </form>
        </AuthLayout>
    );
}
