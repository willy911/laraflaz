import { Link, useForm } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import CategoryCombobox from '../../../components/fetch-service/CategoryCombobox.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Switch } from '../../../components/ui/switch.jsx';
import { Textarea } from '../../../components/ui/textarea.jsx';

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

const BASE_PATH = '/admin/service';

function initialData(service) {
    if (service?.id !== undefined && service?.id !== null) {
        return {
            service_category_id: service?.service_category_id ?? '',
            api_id: service?.api_id ?? '',
            api_service_id: service?.api_service_id ?? '',
            name: service?.name ?? '',
            description: service?.description ?? '',
            price: service?.base_price ?? '',
            profit: service?.profit ?? '',
            custom_profit: service?.custom_profit ?? '',
            min: service?.min ?? '',
            max: service?.max ?? '',
            type: service?.type ?? 'Default',
            time: service?.time ?? '',
            status: String(service?.status ?? 1),
            api: Number(service?.api ?? 0),
            is_refill: Number(service?.is_refill ?? 0),
            is_cancel: Number(service?.is_cancel ?? 0),
            is_auto_update: Number(service?.is_auto_update ?? 1),
        };
    }

    return {
        service_category_id: '',
        api_id: '',
        api_service_id: '',
        name: '',
        description: '',
        price: '',
        profit: '',
        custom_profit: '',
        min: '',
        max: '',
        type: 'Default',
        time: 'New Service',
        status: '1',
        api: 0,
        is_refill: 0,
        is_cancel: 0,
        is_auto_update: 1,
    };
}

export default function ServiceForm({ service = null, categories = [], providers = [], inDialog = false, onSuccess = null, onCancel = null }) {
    const isEdit = service?.id !== undefined && service?.id !== null;
    const { data, setData, post, patch, processing, errors } = useForm(initialData(service));

    const submit = (event) => {
        event.preventDefault();

        if (isEdit) {
            patch(`${BASE_PATH}/${service.id}`, {
                preserveScroll: true,
                onSuccess: () => {
                    onSuccess?.();
                },
            });

            return;
        }

        post(BASE_PATH);
    };

    const flagField = (key, label) => (
        <div className="grid gap-2" key={key}>
            <div className="flex items-center gap-2">
                <Switch
                    id={key === 'api' ? 'check1' : key}
                    checked={Number(data[key]) === 1}
                    onCheckedChange={(checked) => setData(key, checked ? 1 : 0)}
                />
                <Label htmlFor={key === 'api' ? 'check1' : key}>{label}</Label>
            </div>
            {errors[key] && <p className="text-sm text-destructive">{errors[key]}</p>}
        </div>
    );

    return (
        <form onSubmit={submit} className="grid gap-4">
            <div className="grid gap-2">
                <Label htmlFor="service_category_id" isRequired>
                    Kategori
                </Label>
                <CategoryCombobox
                    id="service_category_id"
                    options={categories}
                    value={data.service_category_id}
                    onChange={(value) => setData('service_category_id', value)}
                    placeholder="Pilih/ketik..."
                    searchPlaceholder="Cari kategori..."
                    emptyText="Kategori tidak ditemukan."
                />
                {errors.service_category_id && <p className="text-sm text-destructive">{errors.service_category_id}</p>}
                {errors.category_id && <p className="text-sm text-destructive">{errors.category_id}</p>}
            </div>

            <div className="grid gap-2">
                <Label htmlFor="api_id" isRequired>
                    API
                </Label>
                <select
                    id="api_id"
                    className={SELECT_CLASS}
                    value={data.api_id}
                    onChange={(event) => setData('api_id', event.target.value)}
                    aria-invalid={errors.api_id ? true : undefined}
                    required
                >
                    <option value="">Pilih/ketik...</option>
                    {providers.map((provider) => (
                        <option key={provider.id} value={provider.id}>
                            {provider.name}
                        </option>
                    ))}
                </select>
                {errors.api_id && <p className="text-sm text-destructive">{errors.api_id}</p>}
            </div>

            <div className="grid gap-2">
                <Label htmlFor="api_service_id" isRequired>
                    API ID Layanan
                </Label>
                <Input
                    id="api_service_id"
                    type="number"
                    min="1"
                    value={data.api_service_id}
                    onChange={(event) => setData('api_service_id', event.target.value)}
                    required
                />
                {errors.api_service_id && <p className="text-sm text-destructive">{errors.api_service_id}</p>}
            </div>

            <div className="grid gap-2">
                <Label htmlFor="name" isRequired>
                    Nama
                </Label>
                <Input id="name" type="text" value={data.name} onChange={(event) => setData('name', event.target.value)} required />
                {errors.name && <p className="text-sm text-destructive">{errors.name}</p>}
            </div>

            <div className="grid gap-2">
                <Label htmlFor="description" isRequired>
                    Deskripsi
                </Label>
                <Textarea
                    id="description"
                    rows={isEdit ? 10 : 4}
                    cols={isEdit ? undefined : 50}
                    value={data.description}
                    onChange={(event) => setData('description', event.target.value)}
                    aria-invalid={errors.description ? true : undefined}
                    required
                />
                {errors.description && <p className="text-sm text-destructive">{errors.description}</p>}
            </div>

            <div className="grid gap-2">
                <Label htmlFor="price" isRequired>
                    Harga/K
                </Label>
                <Input
                    id="price"
                    type="number"
                    min="0"
                    step="any"
                    value={data.price}
                    onChange={(event) => setData('price', event.target.value)}
                    required
                />
                {errors.price && <p className="text-sm text-destructive">{errors.price}</p>}
            </div>

            <div className="grid gap-2">
                <Label htmlFor="profit" isRequired>
                    Keuntungan/K
                </Label>
                <Input
                    id="profit"
                    type="number"
                    min="0"
                    step="any"
                    value={data.profit}
                    onChange={(event) => setData('profit', event.target.value)}
                    required
                />
                {errors.profit && <p className="text-sm text-destructive">{errors.profit}</p>}
            </div>

            <div className="grid gap-2">
                <Label htmlFor="custom_profit" isRequired>
                    Custom Keuntungan %
                </Label>
                <Input
                    id="custom_profit"
                    type="number"
                    min="0"
                    step="1"
                    value={data.custom_profit}
                    onChange={(event) => setData('custom_profit', event.target.value)}
                    placeholder="0"
                />
                {errors.custom_profit && <p className="text-sm text-destructive">{errors.custom_profit}</p>}
            </div>

            <div className="grid gap-2">
                <Label htmlFor="min" isRequired>
                    Minimal Pesan
                </Label>
                <Input
                    id="min"
                    type="number"
                    min="1"
                    step="1"
                    value={data.min}
                    onChange={(event) => setData('min', event.target.value)}
                    required
                />
                {errors.min && <p className="text-sm text-destructive">{errors.min}</p>}
            </div>

            <div className="grid gap-2">
                <Label htmlFor="max" isRequired>
                    Maksimal Pesan
                </Label>
                <Input
                    id="max"
                    type="number"
                    min="1"
                    step="1"
                    value={data.max}
                    onChange={(event) => setData('max', event.target.value)}
                    required
                />
                {errors.max && <p className="text-sm text-destructive">{errors.max}</p>}
            </div>

            <div className="grid gap-2">
                <Label htmlFor="time">Average Time</Label>
                <Input
                    id="time"
                    type="text"
                    value={data.time}
                    onChange={(event) => setData('time', event.target.value)}
                    placeholder="New Service"
                />
                {errors.time && <p className="text-sm text-destructive">{errors.time}</p>}
            </div>

            {flagField('api', 'Pesan via API')}
            {flagField('is_refill', 'Support Refill ? ')}
            {flagField('is_cancel', 'Support Cancel ? ')}
            {flagField('is_auto_update', 'Otomatis Perbarui (API)')}

            <div className="grid gap-2">
                <Label htmlFor="status">Status</Label>
                <div className="flex items-center gap-2">
                    <Switch
                        id="status"
                        checked={String(data.status) === '1'}
                        onCheckedChange={(checked) => setData('status', checked ? '1' : '0')}
                        aria-label="Status layanan"
                    />
                    <span className={`text-xs font-medium ${String(data.status) === '1' ? 'text-emerald-600' : 'text-red-600'}`}>
                        {String(data.status) === '1' ? 'Aktif' : 'Nonaktif'}
                    </span>
                </div>
                {errors.status && <p className="text-sm text-destructive">{errors.status}</p>}
            </div>

            <div className="grid gap-2">
                <Label htmlFor="type" isRequired>
                    Tipe
                </Label>
                <Input
                    id="type"
                    type="text"
                    value={data.type}
                    onChange={(event) => setData('type', event.target.value)}
                    placeholder="Default"
                />
                {errors.type && <p className="text-sm text-destructive">{errors.type}</p>}
            </div>

            <div className="flex flex-wrap items-center gap-2 pt-2">
                {inDialog ? (
                    <Button type="button" variant="outline" onClick={() => onCancel?.()}>
                        <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                        Batal
                    </Button>
                ) : (
                    <Button variant="outline" asChild>
                        <Link href={BASE_PATH}>
                            <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                            Batal
                        </Link>
                    </Button>
                )}
                <Button type="submit" disabled={processing}>
                    {processing ? 'Menyimpan…' : 'Submit'}
                </Button>
            </div>
        </form>
    );
}
