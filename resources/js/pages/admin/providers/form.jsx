import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Plus, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent } from '../../../components/ui/card.jsx';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '../../../components/ui/dialog.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import { Switch } from '../../../components/ui/switch.jsx';
import { Textarea } from '../../../components/ui/textarea.jsx';
import { PROVIDER_PRESETS } from './presets.js';

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

const ENDPOINT_TYPES = ['profile', 'service', 'order', 'status', 'refill', 'status_refill', 'cancel'];

const ENDPOINT_TABS = [
    { type: 'profile', label: 'Balance' },
    { type: 'service', label: 'Services' },
    { type: 'order', label: 'Create Order' },
    { type: 'status', label: 'Order Status' },
    { type: 'refill', label: 'Create Order Refill' },
    { type: 'status_refill', label: 'Order Refill Status' },
    { type: 'cancel', label: 'Cancel Order' },
];

const KEY_FIELDS = {
    profile: ['balance_key'],
    service: [
        'data_service_key',
        'service_id_key',
        'service_type_key',
        'category_key',
        'service_name_key',
        'description_key',
        'min_key',
        'max_key',
        'price_key',
        'refill_key',
        'cancel_key',
    ],
    order: ['order_id_key'],
    status: ['status_key', 'start_count_key', 'remains_key'],
    refill: ['refill_id_key'],
    status_refill: ['refill_id_key'],
    cancel: ['cancel_id_key'],
};

const KEY_DEFAULTS = {
    data_service_key: '-',
    description_key: '-',
};

const TABLE_COLUMN_OPTIONS = {
    profile: [],
    service: [],
    order: [
        'service_id',
        'target',
        'quantity',
        'custom_comment',
        'custom_link',
        'inputMentions',
        'inputMentionsCustomList',
        'inputCustomCommentsPackage',
        'inputCommentLikes',
        'inputPoll',
        'custom_comments_package',
        'mentions',
        'mentions_custom_list',
        'mentions_hashtag',
        'mentions_with_hashtag',
        'hashtags',
        'comment_likes',
        'poll',
        'comment_replies',
    ],
    status: ['id'],
    refill: ['order_id'],
    status_refill: ['order_id'],
    cancel: ['order_id'],
};

const ENDPOINT_META = {
    profile: {
        tableColumns: TABLE_COLUMN_OPTIONS.profile,
        parseFields: [{ key: 'balance_key', label: 'Account Balance', placeholder: 'e.g. balance' }],
    },
    service: {
        tableColumns: TABLE_COLUMN_OPTIONS.service,
        parseFields: [
            { key: 'data_service_key', label: 'Data Service Key (Looping)', placeholder: 'e.g. data atau -' },
            { key: 'service_id_key', label: 'Service ID', placeholder: 'e.g. service' },
            { key: 'service_type_key', label: 'Service Type', placeholder: 'e.g. type' },
            { key: 'category_key', label: 'Category', placeholder: 'e.g. category' },
            { key: 'service_name_key', label: 'Service Name', placeholder: 'e.g. name' },
            { key: 'description_key', label: 'Description', placeholder: '-', optional: true },
            { key: 'min_key', label: 'Min', placeholder: 'e.g. min' },
            { key: 'max_key', label: 'Max', placeholder: 'e.g. max' },
            { key: 'price_key', label: 'Price', placeholder: 'e.g. rate' },
            { key: 'refill_key', label: 'Refill', placeholder: 'e.g. refill' },
            { key: 'cancel_key', label: 'Cancel', placeholder: 'e.g. cancel' },
        ],
    },
    order: {
        tableColumns: TABLE_COLUMN_OPTIONS.order,
        parseFields: [{ key: 'order_id_key', label: 'Order ID', placeholder: 'e.g. order' }],
    },
    status: {
        tableColumns: TABLE_COLUMN_OPTIONS.status,
        parseFields: [
            { key: 'status_key', label: 'Status', placeholder: 'e.g. status' },
            { key: 'start_count_key', label: 'Start Count', placeholder: 'e.g. start_count' },
            { key: 'remains_key', label: 'Remains', placeholder: 'e.g. remains' },
        ],
    },
    refill: {
        tableColumns: TABLE_COLUMN_OPTIONS.refill,
        parseFields: [{ key: 'refill_id_key', label: 'Refill ID', placeholder: 'e.g. refill' }],
    },
    status_refill: {
        tableColumns: TABLE_COLUMN_OPTIONS.status_refill,
        parseFields: [{ key: 'refill_id_key', label: 'Refill Status Key', placeholder: 'e.g. status' }],
    },
    cancel: {
        tableColumns: TABLE_COLUMN_OPTIONS.cancel,
        parseFields: [{ key: 'cancel_id_key', label: 'Cancel ID', placeholder: 'e.g. cancel' }],
    },
};

const PARAM_TARGET_OPTIONS = [
    { value: 'api_key', label: 'API Key' },
    { value: 'secret_key', label: 'Secret Key' },
    { value: 'api_id', label: 'API ID' },
];

const DEFAULT_PARAMETER_KEYS = ['api_id', 'api_key', 'secret_key'];

const MASK = '••••••••';

function initialDefaultParameters(provider) {
    if (provider) {
        const rows = [];
        if (String(provider.api_id ?? '') !== '') rows.push({ key: 'api_id', value: String(provider.api_id) });
        if (provider.api_key_filled) rows.push({ key: 'api_key', value: '' });
        if (provider.secret_key_filled) rows.push({ key: 'secret_key', value: '' });
        if (rows.length > 0) return rows;
    }

    // Create / provider tanpa default terisi: satu baris kosong ala wuzzuser.
    return [{ key: 'api_key', value: '' }];
}

function flashMessage(value) {
    if (typeof value === 'string') {
        return value;
    }

    return value?.msg ?? value?.message ?? null;
}

function FieldError({ errors, name }) {
    if (!errors?.[name]) {
        return null;
    }

    return <p className="text-sm text-destructive">{errors[name]}</p>;
}

function CheckboxRow({ id, label, checked, onChange }) {
    return (
        <div className="flex items-center space-x-2">
            <input
                id={id}
                type="checkbox"
                className="size-4 accent-primary"
                checked={checked}
                onChange={(event) => onChange(event.target.checked)}
            />
            <Label htmlFor={id} className="cursor-pointer">
                {label}
            </Label>
        </div>
    );
}

function fallbackEndpoint(type) {
    const endpoint = {
        end_point: '',
        method: 'POST',
        success_response: '',
    };

    for (const field of KEY_FIELDS[type] ?? []) {
        endpoint[field] = KEY_DEFAULTS[field] ?? '';
    }

    endpoint.params = [];
    return endpoint;
}

function sanitizeParams(params) {
    if (!Array.isArray(params)) {
        return [];
    }

    return params.map((param) => ({
        param_key: param?.param_key ?? '',
        param_type: param?.param_type ?? 'custom',
        param_value: param?.param_value ?? '',
        param_target: param?.param_target ?? '',
    }));
}

function normalizeEndpoints(raw) {
    const result = {};

    for (const type of ENDPOINT_TYPES) {
        const fallback = fallbackEndpoint(type);
        const incoming = raw && typeof raw === 'object' && raw[type] && typeof raw[type] === 'object' ? raw[type] : null;

        if (!incoming) {
            result[type] = fallback;
            continue;
        }

        const merged = { ...fallback, ...incoming };
        merged.params = Array.isArray(incoming.params) ? sanitizeParams(incoming.params) : fallback.params;
        result[type] = merged;
    }

    return result;
}

function EndpointPanel({ type, config, value, onChange, errors }) {
    const endpoint = value ?? fallbackEndpoint(type);
    const params = Array.isArray(endpoint.params) ? endpoint.params : [];
    const tableColumnOptions = config?.tableColumns ?? [];
    const parseFields = config?.parseFields ?? [];
    const baseId = `endpoint-${type}`;
    const [checkResults, setCheckResults] = useState({});

    const methodValue = endpoint.method ?? 'POST';
    const methodOptions = ['POST', 'GET'];
    const hasCustomMethod = methodValue !== '' && !methodOptions.includes(methodValue);

    function patch(partial) {
        onChange({ ...endpoint, ...partial });
    }

    function setParams(nextParams) {
        patch({ params: nextParams });
    }

    function updateParam(index, changes) {
        setParams(params.map((param, i) => (i === index ? { ...param, ...changes } : param)));
    }

    function addParam() {
        setParams([...params, { param_key: '', param_type: 'custom', param_value: '', param_target: '' }]);
    }

    function removeParam(index) {
        setParams(params.filter((_, i) => i !== index));
    }

    function changeParamType(index, nextType) {
        const current = params[index] ?? {};
        const changes = { param_type: nextType, param_target: '', param_value: '' };

        if (nextType === 'default_parameter') {
            changes.param_target = current.param_target || 'api_key';
            changes.param_value = '';
        } else if (nextType === 'table_column') {
            changes.param_value = tableColumnOptions.includes(current.param_value)
                ? current.param_value
                : (tableColumnOptions[0] ?? '');
        } else {
            changes.param_value = '';
        }

        updateParam(index, changes);
    }

    function checkParseField(field) {
        let ok = false;
        let msg = 'Invalid Example Response format.';
        const raw = endpoint.success_response ?? '';
        let parsed = false;
        let json = null;

        try {
            json = JSON.parse(raw);
            parsed = true;
        } catch {
            parsed = false;
        }

        if (parsed) {
            const path = String(endpoint[field.key] ?? '').trim();

            if (path === '') {
                msg = `Invalid ${field.label} format.`;
            } else {
                const valueAtPath = path
                    .split('.')
                    .reduce((acc, key) => (acc !== null && acc !== undefined ? acc[key] : undefined), json);

                if (valueAtPath === undefined || valueAtPath === null || typeof valueAtPath === 'object') {
                    msg = `Invalid ${field.label} format.`;
                } else {
                    ok = true;
                    msg = `Valid response: ${valueAtPath}`;
                }
            }
        }

        setCheckResults((previous) => ({ ...previous, [field.key]: { ok, msg } }));
    }

    return (
        <div className="space-y-4">
            <div className="grid gap-2">
                <h5 className="text-base font-semibold">1. Endpoint</h5>
                <div className="grid items-start gap-4 md:grid-cols-5">
                    <div className="col-span-5 grid gap-2 md:col-span-1">
                        <Label htmlFor={`${baseId}-method`} isRequired>
                            Method
                        </Label>
                        <select
                            id={`${baseId}-method`}
                            value={methodValue}
                            onChange={(event) => patch({ method: event.target.value })}
                            className={SELECT_CLASS}
                        >
                            {methodOptions.map((method) => (
                                <option key={method} value={method}>
                                    {method}
                                </option>
                            ))}
                            {hasCustomMethod && (
                                <option value={methodValue}>{String(methodValue).toUpperCase()}</option>
                            )}
                        </select>
                        <FieldError errors={errors} name={`endpoints.${type}.method`} />
                    </div>
                    <div className="col-span-5 grid gap-2 md:col-span-4">
                        <Label htmlFor={`${baseId}-end-point`} isRequired>
                            URL
                        </Label>
                        <Input
                            id={`${baseId}-end-point`}
                            type="text"
                            value={endpoint.end_point ?? ''}
                            onChange={(event) => patch({ end_point: event.target.value })}
                            placeholder="https://..."
                        />
                        <FieldError errors={errors} name={`endpoints.${type}.end_point`} />
                    </div>
                </div>
            </div>

            <div className="grid gap-2">
                <h5 className="text-base font-semibold">2. Request Parameters</h5>

                {params.length === 0 && (
                    <p className="text-sm text-muted-foreground">Belum ada parameter.</p>
                )}

                {params.map((param, index) => {
                    const paramType = param.param_type || 'custom';
                    const typeOptions = [
                        { value: 'custom', label: 'Custom' },
                        { value: 'default_parameter', label: 'Default Parameter' },
                    ];
                    if (tableColumnOptions.length > 0 || paramType === 'table_column') {
                        typeOptions.push({ value: 'table_column', label: 'Table Column' });
                    }
                    if (!typeOptions.some((option) => option.value === paramType)) {
                        typeOptions.push({ value: paramType, label: paramType });
                    }

                    const targetValue = param.param_target ?? '';
                    const targetOptions = [...PARAM_TARGET_OPTIONS];
                    if (!targetOptions.some((option) => option.value === targetValue)) {
                        targetOptions.push({ value: targetValue, label: targetValue || 'Pilih target…' });
                    }

                    const columnValue = param.param_value ?? '';
                    const columnOptions = [...tableColumnOptions];
                    if (!columnOptions.includes(columnValue)) {
                        columnOptions.push(columnValue);
                    }

                    return (
                        <div key={index} className="mb-3 flex items-end space-x-4">
                            <div className="grid w-full grid-cols-1 items-start gap-4 sm:grid-cols-3">
                                <div className="grid gap-2">
                                    <Label htmlFor={`${baseId}-param-${index}-type`} isRequired>
                                        Type
                                    </Label>
                                    <select
                                        id={`${baseId}-param-${index}-type`}
                                        value={paramType}
                                        onChange={(event) => changeParamType(index, event.target.value)}
                                        className={SELECT_CLASS}
                                    >
                                        {typeOptions.map((option) => (
                                            <option key={option.value} value={option.value}>
                                                {option.label}
                                            </option>
                                        ))}
                                    </select>
                                    <FieldError errors={errors} name={`endpoints.${type}.params.${index}.param_type`} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor={`${baseId}-param-${index}-key`} isRequired>
                                        Key
                                    </Label>
                                    <Input
                                        id={`${baseId}-param-${index}-key`}
                                        type="text"
                                        value={param.param_key ?? ''}
                                        onChange={(event) => updateParam(index, { param_key: event.target.value })}
                                        placeholder="mis. key, action, service"
                                    />
                                    <FieldError errors={errors} name={`endpoints.${type}.params.${index}.param_key`} />
                                </div>

                                <div className="grid gap-2">
                                    <Label
                                        htmlFor={
                                            paramType === 'default_parameter'
                                                ? `${baseId}-param-${index}-target`
                                                : paramType === 'table_column'
                                                  ? `${baseId}-param-${index}-column`
                                                  : `${baseId}-param-${index}-value`
                                        }
                                    >
                                        Value
                                    </Label>

                                    {paramType === 'default_parameter' && (
                                        <>
                                            <select
                                                id={`${baseId}-param-${index}-target`}
                                                value={targetValue}
                                                onChange={(event) =>
                                                    updateParam(index, {
                                                        param_target: event.target.value,
                                                        param_value: '',
                                                    })
                                                }
                                                className={SELECT_CLASS}
                                            >
                                                {targetOptions.map((option) => (
                                                    <option key={option.value} value={option.value}>
                                                        {option.label}
                                                    </option>
                                                ))}
                                            </select>
                                            <p className="text-xs text-muted-foreground">
                                                Diambil dari Default Parameters
                                            </p>
                                            <FieldError
                                                errors={errors}
                                                name={`endpoints.${type}.params.${index}.param_target`}
                                            />
                                        </>
                                    )}

                                    {paramType === 'custom' && (
                                        <>
                                            <Input
                                                id={`${baseId}-param-${index}-value`}
                                                type="text"
                                                value={param.param_value ?? ''}
                                                onChange={(event) =>
                                                    updateParam(index, { param_value: event.target.value })
                                                }
                                                placeholder="Nilai literal"
                                            />
                                            <FieldError
                                                errors={errors}
                                                name={`endpoints.${type}.params.${index}.param_value`}
                                            />
                                        </>
                                    )}

                                    {paramType === 'table_column' && (
                                        <>
                                            <select
                                                id={`${baseId}-param-${index}-column`}
                                                value={columnValue}
                                                onChange={(event) =>
                                                    updateParam(index, { param_value: event.target.value })
                                                }
                                                className={SELECT_CLASS}
                                            >
                                                {columnOptions.map((column) => (
                                                    <option key={column} value={column}>
                                                        {column || 'Pilih kolom…'}
                                                    </option>
                                                ))}
                                            </select>
                                            <FieldError
                                                errors={errors}
                                                name={`endpoints.${type}.params.${index}.param_value`}
                                            />
                                        </>
                                    )}
                                </div>
                            </div>

                            <Button
                                type="button"
                                variant="destructive"
                                size="sm"
                                onClick={() => removeParam(index)}
                                aria-label={`Hapus parameter ${index + 1}`}
                            >
                                <Trash2 className="h-4 w-4" aria-hidden="true" />
                            </Button>
                        </div>
                    );
                })}

                <FieldError errors={errors} name={`endpoints.${type}.params`} />

                <div>
                    <Button type="button" variant="outline" size="sm" onClick={addParam}>
                        <Plus className="h-4 w-4" aria-hidden="true" />
                        Add Parameter
                    </Button>
                </div>
            </div>

            <div className="grid gap-2">
                <h5 className="text-base font-semibold">3. Example Response (JSON)</h5>
                <Textarea
                    id={`${baseId}-success-response`}
                    value={endpoint.success_response ?? ''}
                    onChange={(event) => patch({ success_response: event.target.value })}
                    className="min-h-[250px]"
                    rows={10}
                />
                <FieldError errors={errors} name={`endpoints.${type}.success_response`} />
            </div>

            <div className="grid gap-2">
                <h5 className="text-base font-semibold">4. Parse Response</h5>
                {parseFields.map((field) => {
                    const result = checkResults[field.key];

                    return (
                        <div className="grid gap-1" key={field.key}>
                            <div className="grid items-end gap-4 lg:grid-cols-5">
                                <div className="grid gap-2 lg:col-span-4">
                                    <Label htmlFor={`${baseId}-${field.key}`} isRequired={!field.optional}>
                                        {field.label}
                                        {field.optional ? ' (opsional)' : ''}
                                    </Label>
                                    <Input
                                        id={`${baseId}-${field.key}`}
                                        type="text"
                                        value={endpoint[field.key] ?? ''}
                                        onChange={(event) => patch({ [field.key]: event.target.value })}
                                        placeholder={field.placeholder}
                                    />
                                    <FieldError errors={errors} name={`endpoints.${type}.${field.key}`} />
                                </div>
                                <Button
                                    className="w-full"
                                    type="button"
                                    size="sm"
                                    onClick={() => checkParseField(field)}
                                >
                                    Check
                                </Button>
                            </div>
                            {result && (
                                <p
                                    className={
                                        result.ok
                                            ? 'text-sm text-emerald-600 dark:text-emerald-400'
                                            : 'text-sm text-destructive'
                                    }
                                >
                                    {result.msg}
                                </p>
                            )}
                        </div>
                    );
                })}
            </div>
        </div>
    );
}

function MainPanel({ data, setData, errors, activePreset, onApplyPreset, provider }) {
    const defaultParameters = Array.isArray(data.default_parameters) ? data.default_parameters : [];
    const usedKeys = new Set(defaultParameters.map((row) => row.key));

    // Sinkronkan baris default parameter ke state `default_parameters` dan
    // field top-level `api_id`/`api_key`/`secret_key` (kompatibilitas payload).
    function syncRows(nextRows) {
        setData((current) => {
            const values = { api_id: '', api_key: '', secret_key: '' };
            for (const row of nextRows) {
                if (Object.prototype.hasOwnProperty.call(values, row.key)) {
                    values[row.key] = row.value ?? '';
                }
            }

            return {
                ...current,
                default_parameters: nextRows,
                api_id: values.api_id,
                api_key: values.api_key,
                secret_key: values.secret_key,
            };
        });
    }

    function setRowValue(index, value) {
        syncRows(defaultParameters.map((row, i) => (i === index ? { ...row, value } : row)));
    }

    function setRowKey(index, nextKey) {
        if (nextKey !== defaultParameters[index]?.key && usedKeys.has(nextKey)) {
            return;
        }

        syncRows(defaultParameters.map((row, i) => (i === index ? { ...row, key: nextKey } : row)));
    }

    function removeRow(index) {
        syncRows(defaultParameters.filter((_, i) => i !== index));
    }

    function addRow() {
        const nextKey = DEFAULT_PARAMETER_KEYS.find((key) => !usedKeys.has(key));
        if (!nextKey) {
            return;
        }

        syncRows([...defaultParameters, { key: nextKey, value: '' }]);
    }

    function changeApiId(value) {
        if (defaultParameters.some((row) => row.key === 'api_id')) {
            syncRows(defaultParameters.map((row) => (row.key === 'api_id' ? { ...row, value } : row)));
            return;
        }

        syncRows([...defaultParameters, { key: 'api_id', value }]);
    }

    return (
        <div className="space-y-4">
            <div className="grid gap-2">
                <h5 className="text-base font-semibold">1. Settings</h5>

                <div className="grid items-start gap-4 lg:grid-cols-4">
                    <div className="grid gap-2">
                        <Label htmlFor="provider-name" isRequired>
                            Name
                        </Label>
                        <Input
                            id="provider-name"
                            type="text"
                            value={data.name}
                            onChange={(event) => setData('name', event.target.value)}
                        />
                        <FieldError errors={errors} name="name" />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="provider-api-id">API ID</Label>
                        <Input
                            id="provider-api-id"
                            type="text"
                            value={data.api_id}
                            onChange={(event) => changeApiId(event.target.value)}
                        />
                        <FieldError errors={errors} name="api_id" />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="provider-currency">Currency</Label>
                        <select
                            id="provider-currency"
                            value={data.currency}
                            onChange={(event) => setData('currency', event.target.value)}
                            className={SELECT_CLASS}
                        >
                            <option value="idr">IDR</option>
                            <option value="dollar_us">Dollar US</option>
                        </select>
                        <FieldError errors={errors} name="currency" />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="provider-profit-type">Profit Configs</Label>
                        <div className="flex gap-2">
                            <select
                                id="provider-profit-type"
                                value={data.profit_type}
                                onChange={(event) => setData('profit_type', event.target.value)}
                                className={`${SELECT_CLASS} min-w-0 flex-1`}
                            >
                                <option value="biasa">Biasa</option>
                                <option value="persen">Persen</option>
                            </select>
                            <div className="min-w-0 flex-1">
                                <Input
                                    id="provider-profit"
                                    type="number"
                                    step="any"
                                    value={data.profit}
                                    onChange={(event) => setData('profit', event.target.value)}
                                />
                            </div>
                        </div>
                        <FieldError errors={errors} name="profit_type" />
                        <FieldError errors={errors} name="profit" />
                    </div>

                    {data.currency === 'dollar_us' && (
                        <div className="grid gap-2">
                            <Label htmlFor="provider-kurs">Kurs</Label>
                            <Input
                                id="provider-kurs"
                                type="number"
                                step="any"
                                value={data.kurs}
                                onChange={(event) => setData('kurs', event.target.value)}
                            />
                            <FieldError errors={errors} name="kurs" />
                        </div>
                    )}
                </div>

                <div className="grid items-start gap-4 lg:grid-cols-4">
                    <div className="grid gap-2">
                        <Label>Type</Label>
                        <CheckboxRow
                            id="provider-type-manual"
                            label="Manual"
                            checked={data.is_manual}
                            onChange={() => setData('is_manual', true)}
                        />
                        <CheckboxRow
                            id="provider-type-auto"
                            label="auto"
                            checked={!data.is_manual}
                            onChange={() => setData('is_manual', false)}
                        />
                        <FieldError errors={errors} name="is_manual" />
                    </div>

                    <div className="grid gap-2">
                        <Label>Status</Label>
                        <div className="flex items-center gap-2">
                            <Switch
                                id="provider-status-active"
                                checked={String(data.status) === '1'}
                                onCheckedChange={(checked) => setData('status', checked ? '1' : '0')}
                                aria-label="Status provider"
                            />
                            <Label htmlFor="provider-status-active" className="cursor-pointer">
                                {String(data.status) === '1' ? 'Aktif' : 'Nonaktif'}
                            </Label>
                        </div>
                        <div className="flex items-center gap-2">
                            <Switch
                                id="provider-is-auto-update"
                                checked={Boolean(data.is_auto_update)}
                                onCheckedChange={(checked) => setData('is_auto_update', checked)}
                                aria-label="Auto Update"
                            />
                            <Label htmlFor="provider-is-auto-update" className="cursor-pointer">
                                Auto Update
                            </Label>
                        </div>
                        <FieldError errors={errors} name="status" />
                        <FieldError errors={errors} name="is_auto_update" />
                    </div>

                    <div className="grid gap-2">
                        <Label>Quick API Setup</Label>
                        <CheckboxRow
                            id="provider-quick-setup-v2"
                            label="V2"
                            checked={activePreset === 'providersmm_v2'}
                            onChange={() => onApplyPreset('providersmm_v2')}
                        />
                        <CheckboxRow
                            id="provider-quick-setup-smmindo"
                            label="Indonesian SMM"
                            checked={activePreset === 'medan_pedia'}
                            onChange={() => onApplyPreset('medan_pedia')}
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label>Recommended Providers</Label>
                        <CheckboxRow
                            id="provider-recommended-flazpedia"
                            label="Flazpedia"
                            checked={activePreset === 'flazpedia'}
                            onChange={() => onApplyPreset('flazpedia')}
                        />
                    </div>
                </div>

                {data.is_manual && (
                    <p className="text-xs text-muted-foreground">
                        Provider manual tidak memakai konfigurasi endpoint upstream; tab endpoint dinonaktifkan.
                    </p>
                )}
            </div>

            <div className="grid gap-2">
                <h5 className="text-base font-semibold">2. Default Parameters</h5>

                {defaultParameters.map((row, index) => (
                    <div className="mb-3 flex items-end space-x-4" key={index}>
                        <div className="grid w-full grid-cols-2 gap-4">
                            <div className="grid gap-2">
                                <Label htmlFor={`provider-default-${index}-key`} isRequired>
                                    Key
                                </Label>
                                <select
                                    id={`provider-default-${index}-key`}
                                    value={row.key}
                                    onChange={(event) => setRowKey(index, event.target.value)}
                                    className={`${SELECT_CLASS} font-mono`}
                                >
                                    {DEFAULT_PARAMETER_KEYS.map((key) => (
                                        <option key={key} value={key} disabled={key !== row.key && usedKeys.has(key)}>
                                            {key}
                                        </option>
                                    ))}
                                </select>
                                <FieldError errors={errors} name={`default_parameters.${index}.key`} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor={`provider-default-${index}-value`} isRequired>
                                    Value
                                </Label>
                                <Input
                                    id={`provider-default-${index}-value`}
                                    type="text"
                                    autoComplete="new-password"
                                    value={row.value}
                                    onChange={(event) => setRowValue(index, event.target.value)}
                                    placeholder={
                                        row.key === 'api_key' && provider?.api_key_filled
                                            ? MASK
                                            : row.key === 'secret_key' && provider?.secret_key_filled
                                              ? MASK
                                              : ''
                                    }
                                />
                                <FieldError errors={errors} name={`default_parameters.${index}.value`} />
                                <FieldError errors={errors} name={row.key} />
                            </div>
                        </div>
                        <Button type="button" variant="destructive" size="sm" onClick={() => removeRow(index)}>
                            Delete
                        </Button>
                    </div>
                ))}

                <div>
                    <Button
                        className="w-40"
                        type="button"
                        size="sm"
                        onClick={addRow}
                        disabled={defaultParameters.length >= DEFAULT_PARAMETER_KEYS.length}
                        title={
                            defaultParameters.length >= DEFAULT_PARAMETER_KEYS.length
                                ? 'Semua key default parameter sudah dipakai.'
                                : undefined
                        }
                    >
                        Add Parameter
                    </Button>
                </div>
            </div>
        </div>
    );
}

function ProviderFormBody({ provider = null, endpoints: endpointsProp = null, onDone }) {
    const page = usePage();
    const isEdit = provider !== null;

    const [activeTab, setActiveTab] = useState('main');
    const [activePreset, setActivePreset] = useState(null);

    const {
        data,
        setData,
        post,
        put,
        processing,
        errors: validationErrors,
        clearErrors,
    } = useForm({
        name: provider?.name ?? '',
        api_id: provider?.api_id ?? '',
        currency: provider?.currency ?? 'idr',
        kurs: provider?.kurs ?? 0,
        profit_type: provider?.profit_type ?? 'biasa',
        profit: provider?.profit ?? 0,
        is_manual: Boolean(provider?.is_manual),
        is_auto_update: Boolean(provider?.is_auto_update),
        status: String(provider?.status ?? 1),
        // Secret selalu mulai kosong: kosong = pertahankan nilai lama,
        // nilai asli tidak pernah dimuat ke form.
        api_key: '',
        secret_key: '',
        default_parameters: initialDefaultParameters(provider),
        endpoints: normalizeEndpoints(endpointsProp),
    });

    const errors =
        validationErrors && Object.keys(validationErrors).length > 0
            ? validationErrors
            : (page.props?.errors ?? {});
    const errorMessage = flashMessage(Object.values(errors)[0]);

    useEffect(() => {
        if (data.is_manual && activeTab !== 'main') {
            setActiveTab('main');
        }
    }, [data.is_manual, activeTab]);

    function handleTabChange(nextTab) {
        if (data.is_manual && nextTab !== 'main') {
            return;
        }

        setActiveTab(nextTab);
    }

    function updateEndpoint(type, nextValue) {
        setData((current) => ({
            ...current,
            endpoints: {
                ...(current.endpoints ?? {}),
                [type]: nextValue,
            },
        }));
    }

    function applyPreset(preset) {
        const clonedEndpoints = JSON.parse(JSON.stringify(preset.endpoints));
        setData((current) => ({
            ...current,
            name: preset.provider.name,
            currency: preset.provider.currency,
            profit_type: preset.provider.profit_type,
            profit: preset.provider.profit,
            is_manual: Boolean(preset.provider.is_manual),
            api_key: current.api_key,
            secret_key: current.secret_key,
            endpoints: normalizeEndpoints(clonedEndpoints),
        }));
        setActivePreset(preset.id);
        clearErrors();
    }

    function applyPresetById(presetId) {
        const preset = PROVIDER_PRESETS.find((item) => item.id === presetId);
        if (!preset) {
            return;
        }

        applyPreset(preset);
    }

    function submit(event) {
        event.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                onDone?.();
            },
        };

        if (isEdit) {
            put(`/admin/api-providers/${provider.id}`, options);
        } else {
            post('/admin/api-providers', options);
        }
    }

    const activeTabMeta = ENDPOINT_TABS.find((tab) => tab.type === activeTab);

    return (
        <div className="space-y-4">
            {errorMessage && <Alert variant="destructive">{errorMessage}</Alert>}

            <form onSubmit={submit} className="grid gap-4" autoComplete="off">
                <div className="grid w-full grid-cols-2 items-center gap-2 sm:grid-cols-3 lg:grid-cols-4">
                    <Button
                        type="button"
                        size="sm"
                        variant={activeTab === 'main' ? 'default' : 'outline'}
                        className="w-full"
                        onClick={() => handleTabChange('main')}
                    >
                        Main
                    </Button>
                    {ENDPOINT_TABS.map((tab) => (
                        <Button
                            key={tab.type}
                            type="button"
                            size="sm"
                            variant={activeTab === tab.type ? 'default' : 'outline'}
                            className="w-full"
                            disabled={data.is_manual}
                            onClick={() => handleTabChange(tab.type)}
                        >
                            {tab.label}
                        </Button>
                    ))}
                </div>

                <div className="pt-2">
                    {activeTab === 'main' || !activeTabMeta ? (
                        <MainPanel
                            data={data}
                            setData={setData}
                            errors={errors}
                            activePreset={activePreset}
                            onApplyPreset={applyPresetById}
                            provider={provider}
                        />
                    ) : (
                        <EndpointPanel
                            key={activeTabMeta.type}
                            type={activeTabMeta.type}
                            config={ENDPOINT_META[activeTabMeta.type]}
                            value={data.endpoints?.[activeTabMeta.type]}
                            onChange={(nextValue) => updateEndpoint(activeTabMeta.type, nextValue)}
                            errors={errors}
                        />
                    )}
                </div>

                <div className="flex flex-wrap items-center gap-2 border-t pt-4">
                    <Button type="submit" disabled={processing}>
                        Submit
                    </Button>
                    <Button type="button" variant="outline" onClick={() => onDone?.()}>
                        Cancel
                    </Button>
                </div>
            </form>
        </div>
    );
}

export function ProviderFormDialog({ open, onOpenChange, provider = null, endpoints = null }) {
    const isEdit = provider !== null && provider !== undefined;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="w-full sm:max-w-5xl max-h-[90vh] overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{isEdit ? `Edit Provider #${provider.id}` : 'Tambah Provider'}</DialogTitle>
                    <DialogDescription />
                </DialogHeader>
                <ProviderFormBody
                    key={provider?.id ?? 'create'}
                    provider={provider}
                    endpoints={endpoints}
                    onDone={() => onOpenChange?.(false)}
                />
            </DialogContent>
        </Dialog>
    );
}

export default function ProviderFormPage({ provider = null, endpoints = null }) {
    const isEdit = provider !== null;

    return (
        <AdminLayout
            title={isEdit ? `Edit Provider #${provider.id}` : 'Tambah Provider'}
            breadcrumbs={[{ label: 'Provider API', href: '/admin/api-providers' }, { label: isEdit ? 'Edit' : 'Tambah' }]}
        >
            <Head title={isEdit ? `Edit Provider #${provider.id}` : 'Tambah Provider'} />

            <div className="mx-auto w-full max-w-5xl space-y-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="text-2xl font-bold tracking-tight text-foreground">
                            {isEdit ? `Edit Provider #${provider.id}` : 'Tambah Provider'}
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            Atur settings provider dan konfigurasi endpoint upstream. Kunci API dan secret tidak ditampilkan;
                            biarkan kosong untuk mempertahankan nilai tersimpan, atau isi dengan nilai baru untuk menggantinya.
                        </p>
                    </div>
                    <Button variant="outline" asChild>
                        <Link href="/admin/api-providers">
                            <ArrowLeft className="h-4 w-4" aria-hidden="true" />
                            Kembali
                        </Link>
                    </Button>
                </div>

                <Card>
                    <CardContent className="pt-6">
                        <ProviderFormBody
                            key={provider?.id ?? 'create'}
                            provider={provider}
                            endpoints={endpoints}
                            onDone={() => router.visit('/admin/api-providers')}
                        />
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
