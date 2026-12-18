import { Minus, Plus } from 'lucide-react';
import { useState } from 'react';
import { Button } from '../../../components/ui/button.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Switch } from '../../../components/ui/switch.jsx';
import { Textarea } from '../../../components/ui/textarea.jsx';

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

function FieldError({ children }) {
    if (!children) {
        return null;
    }

    return <p className="mt-1 text-sm text-destructive">{children}</p>;
}

export default function DepositMethodForm({ data, setData, errors, processing, submitLabel, onSubmit }) {
    const [params, setParams] = useState(() => {
        const count = Math.max(
            (data.pertama ?? []).length,
            (data.kedua ?? []).length,
            (data.rate_key ?? []).length,
            1,
        );
        return Array.from({ length: count }, (_, i) => ({
            pertama: data.pertama?.[i] ?? '',
            kedua: data.kedua?.[i] ?? '',
            rate_key: data.rate_key?.[i] ?? '',
        }));
    });

    const syncParams = (next) => {
        setParams(next);
        setData((previous) => ({
            ...previous,
            pertama: next.map((row) => row.pertama),
            kedua: next.map((row) => row.kedua),
            rate_key: next.map((row) => row.rate_key),
        }));
    };

    const updateRow = (index, field, value) => {
        syncParams(params.map((row, i) => (i === index ? { ...row, [field]: value } : row)));
    };

    const addRow = () => syncParams([...params, { pertama: '', kedua: '', rate_key: '' }]);

    const removeRow = (index) => {
        if (params.length <= 1) {
            return;
        }
        syncParams(params.filter((_, i) => i !== index));
    };

    // Urutan field mengikuti form CI deposit_method/add.php & edit.php:
    // Nama, Tipe, Kategori, Image, Rate, Request parameters, Deskripsi,
    // Minimal Deposit, Payment Gateway, Payment Gateway Kode.
    return (
        <form onSubmit={onSubmit} className="space-y-5">
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div className="grid gap-2">
                    <Label htmlFor="method-name" isRequired>
                        Nama
                    </Label>
                    <Input
                        id="method-name"
                        type="text"
                        value={data.name ?? ''}
                        onChange={(e) => setData('name', e.target.value)}
                        autoComplete="off"
                        required
                    />
                    <FieldError>{errors.name}</FieldError>
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="method-type" isRequired>
                        Tipe
                    </Label>
                    <select
                        id="method-type"
                        value={data.type ?? 'manual'}
                        onChange={(e) => setData('type', e.target.value)}
                        className={SELECT_CLASS}
                    >
                        <option value="auto">AUTO (DEPOSIT OTOMATIS)</option>
                        <option value="manual">MANUAL</option>
                        <option value="direct">DIRECT (KIRIM SALDO)</option>
                    </select>
                    <FieldError>{errors.type}</FieldError>
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="method-category" isRequired>
                        Kategori
                    </Label>
                    <select
                        id="method-category"
                        value={data.category ?? 'bank'}
                        onChange={(e) => setData('category', e.target.value)}
                        className={SELECT_CLASS}
                    >
                        <option value="bank">BANK (TRANSFER BANK)</option>
                        <option value="emoney">E-WALLET (OVO / DANA / GOPAY )</option>
                        <option value="pulsa">PULSA (TRANSFER PULSA)</option>
                        <option value="va">VIRTUAL ACCOUNT (VA BANK)</option>
                        <option value="qris">QRIS (OVO / DANA / GOPAY / SHOPEEPAY / LINK AJA / DLL)</option>
                        <option value="mart">MINIMARKET (ALFAMART / ALFAMIDI / INDOMARET)</option>
                        <option value="usd">USD</option>
                    </select>
                    <FieldError>{errors.category}</FieldError>
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="method-image" isRequired>
                        Image
                    </Label>
                    <Input
                        id="method-image"
                        type="file"
                        accept="image/*"
                        onChange={(e) => setData('image', e.target.files?.[0] ?? null)}
                    />
                    <FieldError>{errors.image}</FieldError>
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="method-rate" isRequired>
                        Rate
                    </Label>
                    <Input
                        id="method-rate"
                        type="number"
                        step="any"
                        value={data.rate ?? ''}
                        onChange={(e) => setData('rate', e.target.value)}
                        required
                    />
                    <FieldError>{errors.rate}</FieldError>
                </div>
            </div>

            <fieldset className="space-y-3 rounded-lg border p-4">
                <legend className="px-1 text-sm font-medium">Request parameters</legend>
                {params.map((row, index) => (
                    <div key={index} className="flex flex-wrap items-end gap-3">
                        <div className="grid w-36 gap-2">
                            <Label htmlFor={`param-pertama-${index}`}>MIN</Label>
                            <Input
                                id={`param-pertama-${index}`}
                                type="number"
                                step="any"
                                value={row.pertama}
                                onChange={(e) => updateRow(index, 'pertama', e.target.value)}
                            />
                        </div>
                        <div className="grid w-36 gap-2">
                            <Label htmlFor={`param-kedua-${index}`}>MAX</Label>
                            <Input
                                id={`param-kedua-${index}`}
                                type="number"
                                step="any"
                                value={row.kedua}
                                onChange={(e) => updateRow(index, 'kedua', e.target.value)}
                            />
                        </div>
                        <div className="grid w-36 gap-2">
                            <Label htmlFor={`param-rate-${index}`}>RATE</Label>
                            <Input
                                id={`param-rate-${index}`}
                                type="number"
                                step="any"
                                value={row.rate_key}
                                onChange={(e) => updateRow(index, 'rate_key', e.target.value)}
                            />
                        </div>
                        <Button
                            type="button"
                            variant="destructive"
                            size="sm"
                            onClick={() => removeRow(index)}
                            disabled={params.length <= 1}
                        >
                            <Minus className="h-4 w-4" aria-hidden="true" />
                            Hapus Baris
                        </Button>
                    </div>
                ))}
                <Button type="button" variant="outline" size="sm" onClick={addRow}>
                    <Plus className="h-4 w-4" aria-hidden="true" />
                    Tambah Baris Param
                </Button>
                <FieldError>{errors.pertama ?? errors.kedua ?? errors.rate_key}</FieldError>
            </fieldset>

            <div className="grid gap-2">
                <Label htmlFor="method-desc" isRequired>
                    Deskripsi
                </Label>
                <Textarea
                    id="method-desc"
                    value={data.description ?? ''}
                    onChange={(e) => setData('description', e.target.value)}
                    rows={3}
                    required
                />
                <FieldError>{errors.description}</FieldError>
            </div>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div className="grid gap-2">
                    <Label htmlFor="method-min" isRequired>
                        Minimal Deposit
                    </Label>
                    <Input
                        id="method-min"
                        type="number"
                        step="any"
                        value={data.min_deposit ?? ''}
                        onChange={(e) => setData('min_deposit', e.target.value)}
                        required
                    />
                    <FieldError>{errors.min_deposit}</FieldError>
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="method-gateway">Payment Gateway (opsional)</Label>
                    <select
                        id="method-gateway"
                        value={data.payment_gateway ?? ''}
                        onChange={(e) => setData('payment_gateway', e.target.value)}
                        className={SELECT_CLASS}
                    >
                        <option value="">Tanpa gateway</option>
                        <option value="tripay">tripay</option>
                        <option value="paydisini">paydisini</option>
                        <option value="qrisneo">qrisneo</option>
                        <option value="qrisdana">qrisdana</option>
                    </select>
                    <FieldError>{errors.payment_gateway}</FieldError>
                </div>
            </div>

            <div className="grid gap-2">
                <Label htmlFor="method-code">Payment Gateway Kode (opsional)</Label>
                <Textarea
                    id="method-code"
                    value={data.payment_gateway_code ?? ''}
                    onChange={(e) => setData('payment_gateway_code', e.target.value)}
                    rows={3}
                />
                <FieldError>{errors.payment_gateway_code}</FieldError>
            </div>

            <div className="grid w-full gap-2 sm:w-64">
                <Label htmlFor="method-status">Status</Label>
                <div className="flex items-center gap-2">
                    <Switch
                        id="method-status"
                        checked={String(data.status ?? '1') === '1'}
                        onCheckedChange={(checked) => setData('status', checked ? '1' : '0')}
                        aria-label="Status metode deposit"
                    />
                    <span
                        className={`text-xs font-medium ${
                            String(data.status ?? '1') === '1' ? 'text-emerald-600' : 'text-red-600'
                        }`}
                    >
                        {String(data.status ?? '1') === '1' ? 'Aktif' : 'Nonaktif'}
                    </span>
                </div>
                <FieldError>{errors.status}</FieldError>
            </div>

            <Button type="submit" disabled={processing}>
                {processing ? 'Menyimpan...' : submitLabel}
            </Button>
        </form>
    );
}
