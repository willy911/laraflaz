import Combobox from '../order/combobox.jsx';

/**
 * Normalisasi tipe profit provider ke kontrak fetch-service: `persen` | `biasa`.
 */
export function normalizeProfitType(value) {
    const raw = String(value ?? '').toLowerCase().trim();

    if (raw === 'persen' || raw === 'percent' || raw === 'percentage') {
        return 'persen';
    }

    if (raw === 'biasa' || raw === 'fixed' || raw === 'nominal') {
        return 'biasa';
    }

    return 'persen';
}

/**
 * Normalisasi mata uang provider ke kontrak fetch-service: `idr` | `dollar_us`.
 */
export function normalizeCurrency(value) {
    const raw = String(value ?? '').toLowerCase().trim();

    if (raw === 'dollar_us' || raw === 'usd' || raw === 'dollar' || raw === '$') {
        return 'dollar_us';
    }

    return 'idr';
}

/**
 * Nilai awal konfigurasi profit/kurs dari provider terpilih.
 */
export function providerDefaults(provider) {
    return {
        profit_type: normalizeProfitType(provider?.profit_type),
        profit: Number(provider?.profit) || 0,
        currency: normalizeCurrency(provider?.currency),
        kurs: Number(provider?.kurs) || 1,
    };
}

/**
 * Combobox provider API untuk halaman fetch layanan.
 * `onChange` menerima (providerId, providerObject).
 */
export default function ProviderCombobox({
    providers = [],
    value,
    onChange,
    placeholder = 'Pilih provider...',
    searchPlaceholder = 'Cari provider...',
    emptyText = 'Provider tidak ditemukan.',
    disabled = false,
    id,
    className = '',
}) {
    const options = (providers || []).map((provider) => ({
        value: String(provider.id),
        label: provider.name ?? `Provider #${provider.id}`,
    }));

    const handleChange = (nextValue) => {
        const provider = (providers || []).find((item) => String(item.id) === String(nextValue)) ?? null;
        onChange?.(String(nextValue ?? ''), provider);
    };

    return (
        <Combobox
            id={id}
            options={options}
            value={value === null || value === undefined ? '' : String(value)}
            onChange={handleChange}
            placeholder={placeholder}
            searchPlaceholder={searchPlaceholder}
            emptyText={emptyText}
            disabled={disabled}
            className={className}
        />
    );
}
