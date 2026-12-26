import { Link, useForm, usePage } from '@inertiajs/react';
import { Loader2, Lock, User } from 'lucide-react';

import GoogleAuthButton, { AuthDivider } from '../../components/auth/GoogleAuthButton.jsx';
import { Button } from '../../components/ui/button.jsx';
import { Input } from '../../components/ui/input.jsx';
import { Label } from '../../components/ui/label.jsx';
import AuthLayout, { InputError } from './AuthLayout.jsx';

export default function Login() {
    const { googleAuthEnabled } = usePage().props ?? {};

    const { data, setData, post, processing, errors, reset } = useForm({
        username: '',
        password: '',
        remember: true,
    });

    const submit = (event) => {
        event.preventDefault();
        post(window.location.pathname, {
            onFinish: () => reset('password'),
        });
    };

    return (
        <AuthLayout
            title="Masuk"
            heading="Masuk"
            description="Masuk menggunakan username dan password akun Anda."
            breadcrumbItems={[
                { name: 'Beranda', path: '/' },
                { name: 'Masuk', path: '/login' },
            ]}
        >
            <form onSubmit={submit} id="auth" className="grid gap-4">
                {googleAuthEnabled && (
                    <div className="grid gap-4">
                        <GoogleAuthButton
                            href="/auth/google/redirect"
                            label="Masuk dengan Google"
                        />
                        <AuthDivider />
                    </div>
                )}

                <div className="grid gap-2">
                    <Label htmlFor="username">Username</Label>
                    <div className="relative">
                        <User
                            aria-hidden="true"
                            className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
                        />
                        <Input
                            id="username"
                            type="text"
                            name="username"
                            autoComplete="username"
                            placeholder="Username"
                            value={data.username}
                            onChange={(event) => setData('username', event.target.value)}
                            aria-invalid={errors.username ? true : undefined}
                            className="pl-9"
                        />
                    </div>
                    <InputError message={errors.username} />
                </div>

                <div className="grid gap-2">
                    <Label htmlFor="password">Password</Label>
                    <div className="relative">
                        <Lock
                            aria-hidden="true"
                            className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground"
                        />
                        <Input
                            id="password"
                            type="password"
                            name="password"
                            autoComplete="current-password"
                            placeholder="Password"
                            value={data.password}
                            onChange={(event) => setData('password', event.target.value)}
                            aria-invalid={errors.password ? true : undefined}
                            className="pl-9"
                        />
                    </div>
                    <InputError message={errors.password} />
                </div>

                <div className="flex items-center justify-between gap-3">
                    <label
                        htmlFor="defaultCheck1"
                        className="flex cursor-pointer items-center gap-2 text-sm text-muted-foreground"
                    >
                        <input
                            id="defaultCheck1"
                            type="checkbox"
                            name="remember"
                            checked={data.remember}
                            onChange={(event) => setData('remember', event.target.checked)}
                            className="size-4 rounded border-input accent-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        />
                        Remember me?
                    </label>
                    <Link
                        href="/forgot-password"
                        className="text-sm font-medium text-primary underline-offset-4 hover:underline"
                    >
                        Lupa Password?
                    </Link>
                </div>

                <Button type="submit" className="mt-2 w-full" disabled={processing}>
                    {processing && <Loader2 className="size-4 animate-spin" />}
                    {processing ? 'Mohon Tunggu...' : 'Masuk'}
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
