import { Link, useForm } from '@inertiajs/react';
import { Check, Plus, Trash2 } from 'lucide-react';
import { Button } from '../../../components/ui/button.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Separator } from '../../../components/ui/separator.jsx';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table.jsx';
import { Textarea } from '../../../components/ui/textarea.jsx';

const KEY_FIELDS = [
    { field: 'data_service_key', label: 'Response Data Service', required: false },
    { field: 'service_id_key', label: 'Response ID Service', required: true },
    { field: 'category_key', label: 'Response Category Service', required: true },
    { field: 'service_name_key', label: 'Response Nama Service', required: true },
    { field: 'service_type_key', label: 'Response Type Service', required: false },
    { field: 'description_key', label: 'Response Description Service', required: false },
    { field: 'min_key', label: 'Response Min Service', required: true },
    { field: 'max_key', label: 'Response Max Service', required: true },
    { field: 'price_key', label: 'Response Price Service', required: true },
    { field: 'refill_key', label: 'Response Refill', required: false },
    { field: 'cancel_key', label: 'Response Cancel', required: false },
];

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

function FieldError({ children }) {
    if (!children) {
        return null;
    }

    return <p className="text-sm text-destructive">{children}</p>;
}

const blankParam = () => ({ param_key: '', param_value: '', param_type: 'custom' });

/**
 * Form mapping API Layanan bersama untuk Create/Edit.
 * Field mengikuti kolom nyata tabel terkait; parameter dinamis dikirim
 * sebagai array `params` (param_key/param_value/param_type) dan disimpan
 * ke api_request_param oleh controller.
 */
export default function ApiServiceForm({ apis = [], item = null, params = [], basePath }) {
    const initial = {};
    KEY_FIELDS.forEach(({ field }) => {
        initial[field] = item?.[field] ?? '';
    });

    const { data, setData, post, put, processing, errors } = useForm({
        api_id: item?.api_id != null ? String(item.api_id) : '',
        end_point: item?.end_point ?? '',
        method: item?.method ?? 'GET',
        success_response: item?.success_response ?? '',
        ...initial,
        params: params.length
            ? params.map((param) => ({
                  param_key: param.param_key ?? '',
                  param_value: param.param_value ?? '',
                  param_type: param.param_type ?? 'custom',
              }))
            : [blankParam()],
    });

    const updateParam = (index, fieldName, value) => {
        const next = data.params.map((param, i) => (i === index ? { ...param, [fieldName]: value } : param));
        setData('params', next);
    };

    const removeParam = (index) => {
        setData(
            'params',
            data.params.length > 1 ? data.params.filter((_, i) => i !== index) : [blankParam()],
        );
    };

    const submit = (event) => {
        event.preventDefault();

        if (item?.id) {
            put(`${basePath}/${item.id}`);
        } else {
            post(basePath);
        }
    };

    const methodOptions = [...new Set(['GET', 'POST', data.method].filter(Boolean))];

    return (
        <form onSubmit={submit} className="space-y-5">
            <div className="grid gap-2">
                <Label htmlFor="api_id" isRequired>
                    Nama API
                </Label>
                <select
                    id="api_id"
                    name="api_id"
                    className={SELECT_CLASS}
                    value={data.api_id}
                    onChange={(event) => setData('api_id', event.target.value)}
                    required
                >
                    <option value="">— Pilih Nama API —</option>
                    {apis.map((api) => (
                        <option key={api.id} value={api.id}>
                            {api.name}
                        </option>
                    ))}
                </select>
                <FieldError>{errors.api_id}</FieldError>
            </div>

            <Separator />

            <fieldset className="space-y-4 rounded-xl border border-border bg-muted/30 p-4">
                <legend className="px-1 text-sm font-semibold tracking-wide text-foreground uppercase">Tempat API URL Layanan</legend>

                <div className="grid gap-2">
                    <Label htmlFor="end_point" isRequired>
                        API URL (End Point)
                    </Label>
                    <Input
                        id="end_point"
                        name="end_point"
                        value={data.end_point}
                        onChange={(event) => setData('end_point', event.target.value)}
                        placeholder="https://url.mu/api/api-service"
                        autoComplete="off"
                        required
                    />
                    <FieldError>{errors.end_point}</FieldError>
                </div>

                <div className="grid gap-2 sm:w-56">
                    <Label htmlFor="method" isRequired>
                        HTTP Method
                    </Label>
                    <select
                        id="method"
                        name="method"
                        className={SELECT_CLASS}
                        value={data.method}
                        onChange={(event) => setData('method', event.target.value)}
                        required
                    >
                        {methodOptions.map((option) => (
                            <option key={option} value={option}>
                                {option}
                            </option>
                        ))}
                    </select>
                    <FieldError>{errors.method}</FieldError>
                </div>

                <div className="space-y-2">
                    <Label>Request parameters</Label>
                    <FieldError>{errors.params}</FieldError>
                    <div className="overflow-hidden rounded-lg border border-border bg-card">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Parameter</TableHead>
                                    <TableHead>Parameter Type</TableHead>
                                    <TableHead>Value</TableHead>
                                    <TableHead className="w-16 text-right">
                                        <span className="sr-only">Aksi</span>
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {data.params.map((param, index) => (
                                    <TableRow key={index}>
                                        <TableCell>
                                            <Input
                                                id={`param-key-${index}`}
                                                name={`params[${index}][param_key]`}
                                                value={param.param_key}
                                                onChange={(event) => updateParam(index, 'param_key', event.target.value)}
                                                autoComplete="off"
                                            />
                                        </TableCell>
                                        <TableCell>
                                            <select
                                                id={`param-type-${index}`}
                                                name={`params[${index}][param_type]`}
                                                className={SELECT_CLASS}
                                                value={param.param_type}
                                                onChange={(event) => updateParam(index, 'param_type', event.target.value)}
                                            >
                                                <option value="custom">custom</option>
                                                <option value="table_column">table_column</option>
                                            </select>
                                        </TableCell>
                                        <TableCell>
                                            <Input
                                                id={`param-value-${index}`}
                                                name={`params[${index}][param_value]`}
                                                value={param.param_value}
                                                onChange={(event) => updateParam(index, 'param_value', event.target.value)}
                                                autoComplete="off"
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Button
                                                type="button"
                                                variant="destructive"
                                                size="icon"
                                                onClick={() => removeParam(index)}
                                                title="Hapus"
                                                aria-label="Hapus parameter"
                                            >
                                                <Trash2 className="h-4 w-4" aria-hidden="true" />
                                            </Button>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                    <Button
                        type="button"
                        size="sm"
                        onClick={() => setData('params', [...data.params, blankParam()])}
                        title="Tambah Parameter"
                    >
                        <Plus className="h-4 w-4" aria-hidden="true" />
                        Tambah Parameter
                    </Button>
                </div>
            </fieldset>

            <div className="grid gap-2">
                <Label htmlFor="success_response" isRequired>
                    Success Response (JSON)
                </Label>
                <Textarea
                    id="success_response"
                    name="success_response"
                    className="font-mono"
                    value={data.success_response}
                    onChange={(event) => setData('success_response', event.target.value)}
                    rows="5"
                    required
                />
                <FieldError>{errors.success_response}</FieldError>
            </div>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                {KEY_FIELDS.map(({ field, label, required }) => (
                    <div key={field} className="grid gap-2">
                        <Label htmlFor={field} isRequired={required}>
                            {label}
                            {required ? '' : ' (Opsional)'}
                        </Label>
                        <Input
                            id={field}
                            name={field}
                            value={data[field]}
                            onChange={(event) => setData(field, event.target.value)}
                            autoComplete="off"
                            required={required}
                        />
                        <FieldError>{errors[field]}</FieldError>
                    </div>
                ))}
            </div>

            <div className="flex flex-wrap items-center gap-2 border-t pt-5">
                <Button type="submit" disabled={processing}>
                    <Check className="h-4 w-4" aria-hidden="true" />
                    {processing ? 'Menyimpan…' : 'Submit'}
                </Button>
                <Button variant="outline" asChild>
                    <Link href={basePath}>Batal</Link>
                </Button>
            </div>
        </form>
    );
}
