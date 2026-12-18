import Combobox from '../order/combobox.jsx';

/**
 * Combobox kategori yang menerima dua bentuk data:
 * - `{ value, label }` (kategori dari API provider)
 * - `{ id, name }` (kategori lokal dari props Inertia)
 *
 * `allowAllLabel` (opsional) menambahkan opsi kosong bernilai '' di paling atas,
 * mis. "Semua Kategori".
 */
export default function CategoryCombobox({
    options = [],
    value,
    onChange,
    placeholder = 'Pilih kategori...',
    searchPlaceholder = 'Cari kategori...',
    emptyText = 'Kategori tidak ditemukan.',
    allowAllLabel = null,
    disabled = false,
    id,
    className = '',
}) {
    let normalized = (options || []).map((option) => ({
        value: String(option.value ?? option.id ?? ''),
        label: String(option.label ?? option.name ?? option.value ?? option.id ?? ''),
    }));

    if (allowAllLabel) {
        normalized = [{ value: '', label: allowAllLabel }, ...normalized.filter((option) => option.value !== '')];
    }

    const handleChange = (nextValue) => {
        onChange?.(String(nextValue ?? ''));
    };

    return (
        <Combobox
            id={id}
            options={normalized}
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
