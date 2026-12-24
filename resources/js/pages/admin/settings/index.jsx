import { useEffect, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { Check, Info, KeyRound, Loader2, Mail, Plus, RotateCcw, Trash2, Wifi } from 'lucide-react';
import AdminLayout from '../../../Layouts/AdminLayout.jsx';
import { DataTable } from '../../../components/datatable/data-table.jsx';
import { Alert } from '../../../components/ui/alert.jsx';
import { Badge } from '../../../components/ui/badge.jsx';
import { Button } from '../../../components/ui/button.jsx';
import { Card, CardContent, CardHeader, CardTitle } from '../../../components/ui/card.jsx';
import { Input } from '../../../components/ui/input.jsx';
import { Label } from '../../../components/ui/label.jsx';
import RichTextEditor from '../../../components/ui/rich-text-editor.jsx';
import { Switch } from '../../../components/ui/switch.jsx';
import { Textarea } from '../../../components/ui/textarea.jsx';

const SELECT_CLASS =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 dark:bg-input/30';

// Urutan & label menu mengikuti component/menu.php CI admin website-config.
const SECTION_ORDER = [
    'profile',
    'landing_page',
    'information_page',
    'social_media_contact',
    'smtp',
    'tags',
    'register',
    'recaptcha',
    'tripay',
    'flazpay',
    'waysender',
    'others',
    'qrisneo',
    'cdn',
];

// Judul kartu mengikuti $page masing-masing method CI Website_config.
const SECTION_META = {
    profile: { label: 'Profil / Detail Website', title: 'Pengaturan Profile Website' },
    landing_page: { label: 'Landing Page', title: 'Pengaturan Website Landing Page' },
    information_page: { label: 'Informasi Halaman', title: 'Pengaturan Informasi Halaman' },
    social_media_contact: { label: 'Sosial Media', title: 'Pengaturan Website Sosial Media' },
    smtp: { label: 'SMTP', title: 'Pengaturan Konfigurasi SMTP' },
    tags: { label: 'Tag Tambahan', title: 'Pengaturan Tag Tambahan' },
    register: { label: 'Register', title: 'Pengaturan Halaman Registrasi' },
    recaptcha: { label: 'Recaptcha V2', title: 'Pengaturan ReCaptcha V2' },
    tripay: { label: 'Tripay', title: 'Pengaturan Tripay' },
    flazpay: { label: 'FlazPay', title: 'Pengaturan FlazPay' },
    waysender: { label: 'Waysender', title: 'Pengaturan Waysender' },
    others: { label: 'Lainnya', title: 'Pengaturan Lainnya' },
    qrisneo: { label: 'Qris Code', title: 'Pengaturan Qris Code' },
    cdn: { label: 'CDN', title: 'Pengaturan CDN' },
};

const LANDING_ARRAY_KEYS = [
    'landing_widget_icon',
    'landing_widget_header',
    'landing_widget_body',
    'landing_faq_question',
    'landing_faq_answer',
];

const WIDGET_KEYS = ['landing_widget_icon', 'landing_widget_header', 'landing_widget_body'];
const FAQ_KEYS = ['landing_faq_question', 'landing_faq_answer'];

const CDN_REQUIRED_KEYS = [
    'cdn_url',
    'cdn_endpoint',
    'cdn_bucket',
    'cdn_region',
    'cdn_access_key_id',
    'cdn_secret_access_key',
];

// Field informasi halaman & register yang memakai editor rich-text TinyMCE.
const RICH_TEXT_FIELDS = ['order_info', 'deposit_info', 'register_tos'];

function normalizeSwitchValue(value) {
    if (value === true) {
        return 'on';
    }

    if (value === false || value === null || value === undefined) {
        return '';
    }

    return ['on', '1', 'true', 'yes'].includes(String(value).trim().toLowerCase()) ? 'on' : '';
}

function parseArrayValue(value) {
    if (Array.isArray(value)) {
        return value.map((entry) => (entry === null || entry === undefined ? '' : String(entry)));
    }

    if (typeof value !== 'string' || value.trim() === '') {
        return [];
    }

    try {
        const parsed = JSON.parse(value);

        if (Array.isArray(parsed)) {
            return parsed.map((entry) => (entry === null || entry === undefined ? '' : String(entry)));
        }
    } catch {
        return [];
    }

    return [];
}

function assetUrl(path) {
    if (typeof path !== 'string' || path.trim() === '') {
        return null;
    }

    const trimmed = path.trim();

    if (/^(https?:)?\/\//i.test(trimmed) || trimmed.startsWith('/') || trimmed.startsWith('data:')) {
        return trimmed;
    }

    return `/${trimmed.replace(/^\/+/, '')}`;
}

function buildSectionValues(section, items = []) {
    const out = {};

    for (const item of items) {
        if (item.hidden) {
            continue;
        }

        if (item.type === 'image') {
            continue;
        }

        if (section === 'landing_page' && LANDING_ARRAY_KEYS.includes(item.name)) {
            continue;
        }

        if (item.secret) {
            // Secret tidak pernah diisi dari props: kosong berarti
            // pertahankan nilai lama di server.
            out[item.name] = '';
            continue;
        }

        if (item.type === 'switch') {
            out[item.name] = normalizeSwitchValue(item.value);
            continue;
        }

        if (item.name === 'smtp_encryption') {
            const raw = String(item.value ?? '');
            out[item.name] = raw === '' || raw === '0' ? '0' : raw;
            continue;
        }

        const raw = String(item.value ?? '');
        out[item.name] =
            raw === '' && item.default !== undefined && item.default !== null ? String(item.default) : raw;
    }

    if (section === 'landing_page') {
        const map = Object.fromEntries(items.map((item) => [item.name, item]));

        const widgetIcon = parseArrayValue(map.landing_widget_icon?.value);
        const widgetHeader = parseArrayValue(map.landing_widget_header?.value);
        const widgetBody = parseArrayValue(map.landing_widget_body?.value);

        let widgetCount = Math.max(widgetIcon.length, widgetHeader.length, widgetBody.length);
        if (widgetCount === 0) {
            widgetCount = 2;
        }

        out.landing_widget_icon = Array.from({ length: widgetCount }, (_, index) => widgetIcon[index] ?? '');
        out.landing_widget_header = Array.from({ length: widgetCount }, (_, index) => widgetHeader[index] ?? '');
        out.landing_widget_body = Array.from({ length: widgetCount }, (_, index) => widgetBody[index] ?? '');

        const faqQuestion = parseArrayValue(map.landing_faq_question?.value);
        const faqAnswer = parseArrayValue(map.landing_faq_answer?.value);

        let faqCount = Math.max(faqQuestion.length, faqAnswer.length);
        if (faqCount === 0) {
            faqCount = 2;
        }

        out.landing_faq_question = Array.from({ length: faqCount }, (_, index) => faqQuestion[index] ?? '');
        out.landing_faq_answer = Array.from({ length: faqCount }, (_, index) => faqAnswer[index] ?? '');
    }

    return out;
}

function buildAllValues(tabs) {
    const values = {};

    for (const section of Object.keys(tabs ?? {})) {
        values[section] = buildSectionValues(section, tabs[section] ?? []);
    }

    return values;
}

function FieldError({ message }) {
    if (!message) {
        return null;
    }

    return <p className="text-sm text-destructive">{message}</p>;
}

function HelpText({ item }) {
    if (!item.help && !item.help_link) {
        return null;
    }

    return (
        <p className="text-xs text-muted-foreground">
            {item.help}
            {item.help_link && (
                <>
                    {' '}
                    <a
                        href={item.help_link}
                        target="_blank"
                        rel="noreferrer"
                        className="font-medium text-primary underline underline-offset-2"
                    >
                        {item.help_link_text ?? item.help_link}
                    </a>
                </>
            )}
            {item.help_after && <> {item.help_after}</>}
        </p>
    );
}

function ImageUploadField({ item, file, onFileChange, error, resetKey }) {
    const [objectUrl, setObjectUrl] = useState(null);
    const fieldId = `setting-${item.name}`;

    useEffect(() => {
        if (!file) {
            setObjectUrl(null);
            return undefined;
        }

        const url = URL.createObjectURL(file);
        setObjectUrl(url);

        return () => URL.revokeObjectURL(url);
    }, [file]);

    const preview = objectUrl ?? item.preview_url ?? assetUrl(item.value);
    const tooltip = item.tooltip ? { icon: Info, content: item.tooltip } : '';

    return (
        <div className="grid gap-2">
            <Label htmlFor={fieldId} tooltip={tooltip}>
                {item.label ?? item.name}
            </Label>

            {preview ? (
                <div className="flex items-center gap-3">
                    <img
                        src={preview}
                        alt={item.label ?? item.name}
                        className="h-24 max-w-56 rounded-md border bg-muted/30 object-contain p-1"
                    />
                    {item.value && (
                        <span className="text-xs break-all text-muted-foreground">{item.value}</span>
                    )}
                </div>
            ) : (
                <p className="text-xs text-muted-foreground">Belum ada gambar.</p>
            )}

            <Input
                key={resetKey}
                id={fieldId}
                name={item.name}
                type="file"
                accept={item.accept ?? '.png, .jpg, .jpeg, .webp'}
                onChange={(event) => onFileChange(event.target.files?.[0] ?? null)}
                aria-invalid={error ? true : undefined}
            />

            {file && <p className="text-xs text-muted-foreground">Dipilih: {file.name}</p>}
            {item.tooltip && <p className="text-xs text-muted-foreground">{item.tooltip}</p>}
            <FieldError message={error} />
        </div>
    );
}

function SwitchField({ item, value, onChange, error }) {
    const fieldId = `setting-${item.name}`;

    return (
        <div className="grid gap-2">
            <div className="flex items-center gap-3">
                <Switch
                    id={fieldId}
                    checked={value === 'on'}
                    onCheckedChange={(checked) => onChange(checked ? 'on' : '')}
                />
                <Label htmlFor={fieldId} className="font-normal">
                    {item.label ?? item.name}
                </Label>
            </div>
            <HelpText item={item} />
            <FieldError message={error} />
        </div>
    );
}

function RadioField({ item, value, onChange, error }) {
    return (
        <div className="grid gap-2">
            <Label>{item.label ?? item.name}</Label>
            <div className="flex flex-wrap items-center gap-6">
                {Object.entries(item.options ?? {}).map(([optionValue, optionLabel]) => (
                    <label key={optionValue} className="flex cursor-pointer items-center gap-2 text-sm">
                        <input
                            type="radio"
                            name={item.name}
                            value={optionValue}
                            checked={String(value ?? '') === optionValue}
                            onChange={() => onChange(optionValue)}
                            className="size-4 accent-primary"
                        />
                        <span>{optionLabel}</span>
                    </label>
                ))}
            </div>
            <HelpText item={item} />
            <FieldError message={error} />
        </div>
    );
}

function SelectField({ item, value, onChange, error }) {
    const fieldId = `setting-${item.name}`;

    return (
        <div className="grid gap-2">
            <Label htmlFor={fieldId}>{item.label ?? item.name}</Label>
            <select
                id={fieldId}
                name={item.name}
                value={value ?? ''}
                onChange={(event) => onChange(event.target.value)}
                className={SELECT_CLASS}
                aria-invalid={error ? true : undefined}
            >
                {Object.entries(item.options ?? {}).map(([optionValue, optionLabel]) => (
                    <option key={optionValue} value={optionValue}>
                        {optionLabel}
                    </option>
                ))}
            </select>
            <HelpText item={item} />
            <FieldError message={error} />
        </div>
    );
}

function SettingField({ item, value, onChange, error }) {
    const type = item.type ?? (item.secret ? 'password' : 'text');

    if (type === 'switch') {
        return <SwitchField item={item} value={value} onChange={onChange} error={error} />;
    }

    if (type === 'radio') {
        return <RadioField item={item} value={value} onChange={onChange} error={error} />;
    }

    if (type === 'select') {
        return <SelectField item={item} value={value} onChange={onChange} error={error} />;
    }

    const fieldId = `setting-${item.name}`;
    const tooltip = item.tooltip ? { icon: Info, content: item.tooltip } : '';
    const placeholder = item.secret
        ? item.filled
            ? item.value || '••••••••'
            : item.placeholder || 'Isi nilai baru'
        : (item.placeholder ?? '');

    const label = (
        <Label htmlFor={fieldId} tooltip={tooltip}>
            <span>{item.label ?? item.name}</span>
            {item.secret && (
                <Badge variant={item.filled ? 'green' : 'secondary'} className="gap-1">
                    <KeyRound aria-hidden="true" />
                    {item.filled ? 'Sensitif · terisi' : 'Sensitif · kosong'}
                </Badge>
            )}
        </Label>
    );

    if (RICH_TEXT_FIELDS.includes(item.name)) {
        return (
            <div className="grid gap-2">
                {label}
                <RichTextEditor
                    id={fieldId}
                    name={item.name}
                    value={value ?? ''}
                    onChange={(html) => onChange(html)}
                    placeholder={placeholder}
                    rows={item.rows ?? 8}
                    aria-invalid={error ? true : undefined}
                />
                <HelpText item={item} />
                <FieldError message={error} />
            </div>
        );
    }

    if (type === 'textarea') {
        return (
            <div className="grid gap-2">
                {label}
                <Textarea
                    id={fieldId}
                    name={item.name}
                    rows={item.rows ?? 4}
                    maxLength={item.maxlength}
                    value={value ?? ''}
                    onChange={(event) => onChange(event.target.value)}
                    placeholder={placeholder}
                    autoComplete={item.secret ? 'new-password' : 'off'}
                    aria-invalid={error ? true : undefined}
                    className={item.monospace ? 'font-mono text-xs' : undefined}
                />
                <HelpText item={item} />
                <FieldError message={error} />
            </div>
        );
    }

    return (
        <div className="grid gap-2">
            {label}
            <Input
                id={fieldId}
                name={item.name}
                type={type === 'password' ? 'password' : type}
                min={type === 'number' ? (item.min ?? undefined) : undefined}
                value={value ?? ''}
                onChange={(event) => onChange(event.target.value)}
                placeholder={placeholder}
                autoComplete={item.secret ? 'new-password' : 'off'}
                aria-invalid={error ? true : undefined}
            />
            {item.secret && (
                <p className="text-xs text-muted-foreground">Kosongkan untuk mempertahankan nilai lama.</p>
            )}
            <HelpText item={item} />
            <FieldError message={error} />
        </div>
    );
}

function Separator() {
    return <hr className="border-border" />;
}

export default function SettingsIndex({ tabs = {} }) {
    const sectionNames = [
        ...SECTION_ORDER.filter((section) => Object.prototype.hasOwnProperty.call(tabs, section)),
        ...Object.keys(tabs).filter((section) => !SECTION_ORDER.includes(section)),
    ];

    const [activeSection, setActiveSection] = useState(sectionNames[0] ?? 'profile');
    const [serverTabs, setServerTabs] = useState(tabs);
    const [values, setValues] = useState(() => buildAllValues(tabs));
    const [files, setFiles] = useState({});
    const [resetCounters, setResetCounters] = useState({});
    const [fieldErrors, setFieldErrors] = useState({});
    const [formError, setFormError] = useState(null);
    const [processing, setProcessing] = useState(false);
    const [testingSmtp, setTestingSmtp] = useState(false);
    const [testingCdn, setTestingCdn] = useState(false);

    useEffect(() => {
        setServerTabs(tabs);
    }, [tabs]);

    useEffect(() => {
        if (sectionNames.length > 0 && !sectionNames.includes(activeSection)) {
            setActiveSection(sectionNames[0]);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [tabs, activeSection]);

    const activeItems = tabs[activeSection] ?? [];
    const itemMap = Object.fromEntries(activeItems.map((item) => [item.name, item]));
    const currentValues = values[activeSection] ?? buildSectionValues(activeSection, activeItems);
    const currentFiles = files[activeSection] ?? {};
    const resetKey = resetCounters[activeSection] ?? 0;
    const meta = SECTION_META[activeSection] ?? {
        label: String(activeSection).replaceAll('_', ' '),
        title: String(activeSection).replaceAll('_', ' '),
    };

    function clearFieldError(name) {
        setFieldErrors((previous) => {
            if (!(name in previous)) {
                return previous;
            }

            const next = { ...previous };
            delete next[name];
            return next;
        });
    }

    function setField(sectionName, name, value) {
        setValues((previous) => {
            const nextSection = {
                ...(previous[sectionName] ?? {}),
                [name]: value,
            };

            // ReCaptcha dan Cloudflare Turnstile saling eksklusif: mengaktifkan
            // salah satu otomatis menonaktifkan yang lain.
            if (sectionName === 'recaptcha' && normalizeSwitchValue(value) === 'on') {
                if (name === 'captcha_is_true') {
                    nextSection.turnstile_is_true = '';
                } else if (name === 'turnstile_is_true') {
                    nextSection.captcha_is_true = '';
                }
            }

            return {
                ...previous,
                [sectionName]: nextSection,
            };
        });
        clearFieldError(name);

        if (sectionName === 'recaptcha') {
            if (name === 'captcha_is_true') {
                clearFieldError('turnstile_is_true');
            } else if (name === 'turnstile_is_true') {
                clearFieldError('captcha_is_true');
            }
        }

        setFormError(null);
    }

    function setFile(sectionName, name, file) {
        setFiles((previous) => ({
            ...previous,
            [sectionName]: {
                ...(previous[sectionName] ?? {}),
                [name]: file,
            },
        }));
        clearFieldError(name);
        setFormError(null);
    }

    function addLandingRow(keys) {
        setValues((previous) => {
            const sectionValues = previous.landing_page ?? {};
            const count = (sectionValues[keys[0]] ?? []).length;

            if (count >= 4) {
                return previous;
            }

            const nextSection = { ...sectionValues };
            keys.forEach((key) => {
                nextSection[key] = [...(sectionValues[key] ?? []), ''];
            });

            return { ...previous, landing_page: nextSection };
        });
        clearFieldError(keys === WIDGET_KEYS ? 'landing_widget_icon' : 'landing_faq_answer');
        setFormError(null);
    }

    function removeLandingRow(keys, index) {
        setValues((previous) => {
            const sectionValues = previous.landing_page ?? {};
            const count = (sectionValues[keys[0]] ?? []).length;

            if (count <= 1) {
                return previous;
            }

            const nextSection = { ...sectionValues };
            keys.forEach((key) => {
                nextSection[key] = (sectionValues[key] ?? []).filter((_, rowIndex) => rowIndex !== index);
            });

            return { ...previous, landing_page: nextSection };
        });
        setFormError(null);
    }

    function updateLandingCell(key, index, value) {
        setValues((previous) => {
            const sectionValues = previous.landing_page ?? {};
            const array = Array.isArray(sectionValues[key]) ? [...sectionValues[key]] : [];
            array[index] = value;

            return {
                ...previous,
                landing_page: {
                    ...sectionValues,
                    [key]: array,
                },
            };
        });

        if (WIDGET_KEYS.includes(key)) {
            clearFieldError('landing_widget_icon');
        }

        if (FAQ_KEYS.includes(key)) {
            clearFieldError('landing_faq_answer');
        }

        setFormError(null);
    }

    function selectSection(section) {
        setActiveSection(section);
        setFieldErrors({});
        setFormError(null);
    }

    function validateActiveSection() {
        const errors = {};

        if (activeSection === 'recaptcha'
            && normalizeSwitchValue(currentValues.captcha_is_true) === 'on'
            && normalizeSwitchValue(currentValues.turnstile_is_true) === 'on') {
            errors.turnstile_is_true = 'Hanya satu layanan captcha yang dapat diaktifkan.';
        }

        if (activeSection !== 'landing_page') {
            return errors;
        }

        const widgetCount = (currentValues.landing_widget_icon ?? []).length;

        if (widgetCount < 2) {
            errors.landing_widget_icon = 'Widget minimal 2';
        } else if (widgetCount > 4) {
            errors.landing_widget_icon = 'Widget maksimal 4';
        }

        const faqCount = (currentValues.landing_faq_answer ?? []).length;

        if (faqCount < 2) {
            errors.landing_faq_answer = 'Pertanyaan Umum minimal 2';
        } else if (faqCount > 4) {
            errors.landing_faq_answer = 'Pertanyaan Umum maksimal 4';
        }

        return errors;
    }

    function handleSubmit(event) {
        event.preventDefault();

        if (processing) {
            return;
        }

        const localErrors = validateActiveSection();

        if (Object.keys(localErrors).length > 0) {
            setFieldErrors(localErrors);
            setFormError(Object.values(localErrors)[0]);
            return;
        }

        setFieldErrors({});
        setFormError(null);

        const payload = {
            section: activeSection,
            values: {
                [activeSection]: currentValues,
            },
        };

        let hasFile = false;
        Object.entries(currentFiles).forEach(([key, file]) => {
            if (file instanceof File) {
                payload[key] = file;
                hasFile = true;
            }
        });

        const multipart = activeSection === 'profile' || activeSection === 'landing_page' || hasFile;

        router.post('/admin/website-config', payload, {
            forceFormData: multipart,
            preserveScroll: true,
            preserveState: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onSuccess: (page) => {
                const nextTabs = page?.props?.tabs ?? serverTabs;
                const freshItems = nextTabs[activeSection] ?? [];

                setServerTabs(nextTabs);
                setValues((previous) => ({
                    ...previous,
                    [activeSection]: buildSectionValues(activeSection, freshItems),
                }));
                setFiles((previous) => ({ ...previous, [activeSection]: {} }));
                setResetCounters((previous) => ({
                    ...previous,
                    [activeSection]: (previous[activeSection] ?? 0) + 1,
                }));
                setFieldErrors({});
                setFormError(null);
            },
            onError: (errors) => {
                const mapped = {};

                Object.entries(errors ?? {}).forEach(([key, message]) => {
                    const value = Array.isArray(message) ? message[0] : message;
                    mapped[key] = value === null || value === undefined ? '' : String(value);
                });

                setFieldErrors(mapped);
                const first = Object.values(mapped).find(Boolean);
                setFormError(first ?? 'Gagal menyimpan pengaturan.');
            },
        });
    }

    function handleReset() {
        const freshItems = serverTabs[activeSection] ?? tabs[activeSection] ?? [];

        setValues((previous) => ({
            ...previous,
            [activeSection]: buildSectionValues(activeSection, freshItems),
        }));
        setFiles((previous) => ({ ...previous, [activeSection]: {} }));
        setResetCounters((previous) => ({
            ...previous,
            [activeSection]: (previous[activeSection] ?? 0) + 1,
        }));
        setFieldErrors({});
        setFormError(null);
    }

    function handleSmtpTest() {
        if (testingSmtp) {
            return;
        }

        setTestingSmtp(true);
        router.post('/admin/website-config/smtp-test', {}, {
            preserveScroll: true,
            preserveState: true,
            onFinish: () => setTestingSmtp(false),
        });
    }

    function isCdnComplete() {
        return CDN_REQUIRED_KEYS.every((name) => {
            const item = itemMap[name];
            const value = String(currentValues[name] ?? '').trim();

            if (value !== '') {
                return true;
            }

            return Boolean(item?.secret && item?.filled === true);
        });
    }

    function handleCdnTest() {
        if (testingCdn || processing) {
            return;
        }

        setTestingCdn(true);
        router.post(
            '/admin/website-config/cdn-test',
            { values: { cdn: currentValues } },
            {
                preserveScroll: true,
                preserveState: true,
                onFinish: () => setTestingCdn(false),
            }
        );
    }

    function renderField(name) {
        const item = itemMap[name];

        if (!item || item.hidden) {
            return null;
        }

        if (item.type === 'image') {
            return (
                <ImageUploadField
                    key={item.name}
                    item={item}
                    file={currentFiles[item.name] ?? null}
                    onFileChange={(file) => setFile(activeSection, item.name, file)}
                    error={fieldErrors[item.name]}
                    resetKey={resetKey}
                />
            );
        }

        return (
            <SettingField
                key={item.name}
                item={item}
                value={currentValues[item.name] ?? ''}
                onChange={(value) => setField(activeSection, item.name, value)}
                error={fieldErrors[item.name]}
            />
        );
    }

    function renderLandingPage() {
        const widgetIcons = currentValues.landing_widget_icon ?? [];
        const faqQuestions = currentValues.landing_faq_question ?? [];
        const widgetRows = widgetIcons.map((_, index) => ({ index }));
        const faqRows = faqQuestions.map((_, index) => ({ index }));

        const widgetColumns = [
            {
                id: 'landing_widget_icon',
                header: () => itemMap.landing_widget_icon?.label ?? 'Icon (Font Awesome)',
                enableSorting: false,
                enableHiding: false,
                width: '176px',
                cell: ({ row }) => {
                    const index = row.original.index;

                    return (
                        <div className="min-w-44">
                            <Input
                                value={currentValues.landing_widget_icon?.[index] ?? ''}
                                placeholder={itemMap.landing_widget_icon?.placeholder ?? 'Example: fa fa-star'}
                                onChange={(event) =>
                                    updateLandingCell('landing_widget_icon', index, event.target.value)
                                }
                                aria-label={`Icon widget ${index + 1}`}
                                autoComplete="off"
                            />
                        </div>
                    );
                },
            },
            {
                id: 'landing_widget_header',
                header: () => itemMap.landing_widget_header?.label ?? 'Header',
                enableSorting: false,
                enableHiding: false,
                width: '176px',
                cell: ({ row }) => {
                    const index = row.original.index;

                    return (
                        <div className="min-w-44">
                            <Input
                                value={currentValues.landing_widget_header?.[index] ?? ''}
                                onChange={(event) =>
                                    updateLandingCell('landing_widget_header', index, event.target.value)
                                }
                                aria-label={`Header widget ${index + 1}`}
                                autoComplete="off"
                            />
                        </div>
                    );
                },
            },
            {
                id: 'landing_widget_body',
                header: () => itemMap.landing_widget_body?.label ?? 'Body',
                enableSorting: false,
                enableHiding: false,
                width: '256px',
                cell: ({ row }) => {
                    const index = row.original.index;

                    return (
                        <div className="min-w-64 whitespace-normal">
                            <Textarea
                                rows={4}
                                value={currentValues.landing_widget_body?.[index] ?? ''}
                                onChange={(event) =>
                                    updateLandingCell('landing_widget_body', index, event.target.value)
                                }
                                aria-label={`Body widget ${index + 1}`}
                            />
                        </div>
                    );
                },
            },
            {
                id: 'actions',
                header: () => <div className="text-right">Aksi</div>,
                enableSorting: false,
                enableHiding: false,
                width: '64px',
                cell: ({ row }) => {
                    const index = row.original.index;

                    return (
                        <div className="text-right">
                            <Button
                                type="button"
                                variant="destructive"
                                size="icon"
                                onClick={() => removeLandingRow(WIDGET_KEYS, index)}
                                disabled={widgetIcons.length <= 1}
                                aria-label={`Hapus widget ${index + 1}`}
                            >
                                <Trash2 aria-hidden="true" />
                            </Button>
                        </div>
                    );
                },
            },
        ];

        const faqColumns = [
            {
                id: 'landing_faq_question',
                header: () => itemMap.landing_faq_question?.label ?? 'Pertanyaan',
                enableSorting: false,
                enableHiding: false,
                width: '192px',
                cell: ({ row }) => {
                    const index = row.original.index;

                    return (
                        <div className="min-w-48">
                            <Input
                                value={currentValues.landing_faq_question?.[index] ?? ''}
                                onChange={(event) =>
                                    updateLandingCell('landing_faq_question', index, event.target.value)
                                }
                                aria-label={`Pertanyaan FAQ ${index + 1}`}
                                autoComplete="off"
                            />
                        </div>
                    );
                },
            },
            {
                id: 'landing_faq_answer',
                header: () => itemMap.landing_faq_answer?.label ?? 'Jawaban',
                enableSorting: false,
                enableHiding: false,
                width: '256px',
                cell: ({ row }) => {
                    const index = row.original.index;

                    return (
                        <div className="min-w-64 whitespace-normal">
                            <Textarea
                                rows={4}
                                value={currentValues.landing_faq_answer?.[index] ?? ''}
                                onChange={(event) =>
                                    updateLandingCell('landing_faq_answer', index, event.target.value)
                                }
                                aria-label={`Jawaban FAQ ${index + 1}`}
                            />
                        </div>
                    );
                },
            },
            {
                id: 'actions',
                header: () => <div className="text-right">Aksi</div>,
                enableSorting: false,
                enableHiding: false,
                width: '64px',
                cell: ({ row }) => {
                    const index = row.original.index;

                    return (
                        <div className="text-right">
                            <Button
                                type="button"
                                variant="destructive"
                                size="icon"
                                onClick={() => removeLandingRow(FAQ_KEYS, index)}
                                disabled={faqQuestions.length <= 1}
                                aria-label={`Hapus FAQ ${index + 1}`}
                            >
                                <Trash2 aria-hidden="true" />
                            </Button>
                        </div>
                    );
                },
            },
        ];

        return (
            <div className="grid gap-5">
                {renderField('landing_title')}
                {renderField('landing_color_bg')}
                {renderField('landing_header_img')}
                <Separator />
                {renderField('landing_slogan_text')}
                <Separator />
                {renderField('landing_total_user')}
                {renderField('landing_total_order')}
                {renderField('landing_total_service')}
                <Separator />

                <div className="grid gap-2">
                    <Label>Widget</Label>
                    <DataTable
                        columns={widgetColumns}
                        data={widgetRows}
                        getRowId={(row, index) => `widget-${row?.index ?? index}`}
                        card={false}
                        showToolbar={false}
                        showSearch={false}
                        showFilterToggle={false}
                        showRowsPerPage={false}
                        showColumnVisibility={false}
                        showFilterCard={false}
                        storageKey="table_admin_settings_landing_widgets"
                    />

                    <div className="flex flex-wrap items-center gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => addLandingRow(WIDGET_KEYS)}
                            disabled={widgetIcons.length >= 4}
                        >
                            <Plus aria-hidden="true" />
                            Tambah Widget
                        </Button>
                        <p className="text-xs text-muted-foreground">Keterangan: Minimal 2, maksimal 4.</p>
                    </div>
                    <FieldError message={fieldErrors.landing_widget_icon} />
                </div>

                {renderField('landing_about_us')}

                <div className="grid gap-2">
                    <Label>Pertanyaan Umum</Label>
                    <DataTable
                        columns={faqColumns}
                        data={faqRows}
                        getRowId={(row, index) => `faq-${row?.index ?? index}`}
                        card={false}
                        showToolbar={false}
                        showSearch={false}
                        showFilterToggle={false}
                        showRowsPerPage={false}
                        showColumnVisibility={false}
                        showFilterCard={false}
                        storageKey="table_admin_settings_landing_faq"
                    />

                    <div className="flex flex-wrap items-center gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => addLandingRow(FAQ_KEYS)}
                            disabled={faqQuestions.length >= 4}
                        >
                            <Plus aria-hidden="true" />
                            Tambah FAQ
                        </Button>
                        <p className="text-xs text-muted-foreground">Keterangan: Minimal 2, maksimal 4.</p>
                    </div>
                    <FieldError message={fieldErrors.landing_faq_answer} />
                </div>
            </div>
        );
    }

    function renderSectionBody() {
        switch (activeSection) {
            case 'profile':
                return (
                    <div className="grid gap-5">
                        {renderField('title')}
                        {renderField('short_title')}
                        {renderField('footer')}
                        <Separator />
                        {renderField('logo')}
                        {renderField('logo_sm')}
                        {renderField('favicon')}
                        <Separator />
                        {renderField('meta_tags_description')}
                        {renderField('meta_tags_keywords')}
                        {renderField('meta_tags_author')}
                        <Separator />
                        {renderField('meta_tags_image')}
                        <Separator />
                        <div className="grid gap-2">
                            <Label>{itemMap.is_website_under_maintenance?.section_label ?? 'Status Website'}</Label>
                            {renderField('is_website_under_maintenance')}
                        </div>
                    </div>
                );

            case 'landing_page':
                return renderLandingPage();

            case 'social_media_contact':
                return (
                    <div className="grid gap-5">
                        {renderField('social_media_facebook')}
                        {renderField('social_media_instagram')}
                        {renderField('social_media_youtube')}
                        {renderField('social_media_whatsapp')}
                        {renderField('social_media_twitter')}
                        <Separator />
                        {renderField('contact_address')}
                        {renderField('contact_phone_number')}
                        {renderField('contact_email')}
                    </div>
                );

            case 'information_page':
                return (
                    <div className="grid gap-5">
                        <h5 className="text-base font-semibold">Informasi Halaman Pemesanan</h5>
                        <Separator />
                        {renderField('order_info_type')}
                        <Separator />
                        {renderField('order_info')}
                        <h5 className="text-base font-semibold">Informasi Halaman Deposit</h5>
                        <Separator />
                        {renderField('deposit_info_type')}
                        <Separator />
                        {renderField('deposit_info')}
                    </div>
                );

            case 'smtp':
                return (
                    <div className="grid gap-5">
                        {renderField('smtp_host')}
                        {renderField('smtp_from')}
                        <div className="grid gap-4 md:grid-cols-12">
                            <div className="md:col-span-3">{renderField('smtp_encryption')}</div>
                            <div className="md:col-span-9">{renderField('smtp_port')}</div>
                        </div>
                        {renderField('smtp_auth')}
                        {renderField('smtp_username')}
                        {renderField('smtp_password')}
                        <div className="grid gap-2">
                            <div>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={handleSmtpTest}
                                    disabled={testingSmtp || processing}
                                >
                                    <Mail aria-hidden="true" />
                                    {testingSmtp ? 'Mengirim...' : 'Kirim Email Percobaan'}
                                </Button>
                            </div>
                            <p className="text-xs text-muted-foreground">
                                Sistem akan mengirim email ke nilai dari bidang <strong>Email Dari</strong> yang Anda
                                tetapkan di atas. Pastikan untuk menyimpan pengaturan terlebih dahulu!
                            </p>
                        </div>
                    </div>
                );

            case 'tags':
                return (
                    <div className="grid gap-5">
                        {renderField('tags_header')}
                        {renderField('tags_body')}
                    </div>
                );

            case 'register':
                return (
                    <div className="grid gap-5">
                        {renderField('register_tos')}
                        <div className="grid gap-2">
                            <Label>Konfigurasi</Label>
                            {renderField('register_show')}
                            {renderField('register_verif')}
                        </div>
                    </div>
                );

            case 'recaptcha':
                return (
                    <div className="grid gap-5">
                        {renderField('captcha_is_true')}
                        {renderField('recaptcha_site_key')}
                        {renderField('recaptcha_secret_key')}
                        <Separator />
                        <h6 className="text-base font-semibold">Cloudflare Turnstile</h6>
                        <p className="text-xs text-muted-foreground">
                            Hanya satu layanan captcha yang dapat diaktifkan. Mengaktifkan salah satu akan
                            menonaktifkan yang lain.
                        </p>
                        {renderField('turnstile_is_true')}
                        {renderField('turnstile_site_key')}
                        {renderField('turnstile_secret_key')}
                    </div>
                );

            case 'tripay':
                return (
                    <div className="grid gap-5">
                        {renderField('tripay_api_key')}
                        {renderField('tripay_private_key')}
                        {renderField('tripay_merchant_code')}
                    </div>
                );

            case 'flazpay':
                return (
                    <div className="grid gap-5">
                        {renderField('flazpay_merchant_id')}
                        {renderField('flazpay_client_id')}
                        {renderField('flazpay_client_secret')}
                    </div>
                );

            case 'waysender':
                return (
                    <div className="grid gap-5">
                        {renderField('waysender_endpoint')}
                        {renderField('waysender_api_key')}
                        {renderField('waysender_sender')}
                    </div>
                );

            case 'others':
                return (
                    <div className="grid gap-5">
                        {renderField('hall_of_fame_show')}
                        {renderField('monitoring_show')}
                        {renderField('last_orders_marquee_show')}
                        {renderField('limit_order')}
                        {renderField('bonus_refferal')}
                        <Separator />
                        <div className="grid gap-4">
                            <h6 className="text-base font-semibold">Target KPI Bulanan</h6>
                            {renderField('kpi_target_order_monthly')}
                            {renderField('kpi_target_revenue_monthly')}
                            {renderField('kpi_target_profit_monthly')}
                        </div>
                        <Separator />
                        <div className="grid gap-4">
                            <h6 className="text-base font-semibold">Callback GoPay</h6>
                            {renderField('gopay_callback_secret')}
                        </div>
                    </div>
                );

            case 'qrisneo':
                return (
                    <div className="grid gap-5">
                        {renderField('qrisneo')}
                        {renderField('qrisdana')}
                    </div>
                );

            case 'cdn':
                return (
                    <div className="grid gap-5">
                        {renderField('cdn_url')}
                        {renderField('cdn_endpoint')}
                        <div className="grid gap-4 md:grid-cols-12">
                            <div className="md:col-span-8">{renderField('cdn_bucket')}</div>
                            <div className="md:col-span-4">{renderField('cdn_region')}</div>
                        </div>
                        <Separator />
                        {renderField('cdn_access_key_id')}
                        {renderField('cdn_secret_access_key')}
                        <p className="text-xs text-muted-foreground">
                            Jika konfigurasi CDN belum lengkap atau unggahan ke CDN gagal, gambar akan otomatis
                            disimpan ke storage lokal.
                        </p>
                        {isCdnComplete() && (
                            <div className="grid gap-2">
                                <div>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={handleCdnTest}
                                        disabled={testingCdn || processing}
                                    >
                                        {testingCdn ? (
                                            <Loader2 className="animate-spin" aria-hidden="true" />
                                        ) : (
                                            <Wifi aria-hidden="true" />
                                        )}
                                        {testingCdn ? 'Menguji...' : 'Test Koneksi'}
                                    </Button>
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    Test koneksi mengunggah lalu menghapus objek uji kecil memakai konfigurasi form
                                    saat ini. Bila field secret dikosongkan, secret tersimpan di database yang
                                    dipakai.
                                </p>
                            </div>
                        )}
                    </div>
                );

            default:
                return (
                    <div className="grid gap-5">
                        {activeItems
                            .filter((item) => !item.hidden)
                            .map((item) => (
                                <div key={item.name}>{renderField(item.name)}</div>
                            ))}
                    </div>
                );
        }
    }

    return (
        <AdminLayout title="Pengaturan Website">
            <Head title="Pengaturan Website" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-foreground">Pengaturan Website</h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Kelola pengaturan website per seksi. Field sensitif tidak menampilkan nilai tersimpan —
                        biarkan kosong untuk mempertahankan nilai lama, atau isi nilai baru untuk menggantinya.
                    </p>
                </div>

                <div
                    className="grid grid-cols-1 gap-2 min-[420px]:grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-7"
                    role="group"
                    aria-label="Menu seksi pengaturan website"
                >
                    {sectionNames.map((section) => {
                        const active = section === activeSection;
                        const label = SECTION_META[section]?.label ?? section.replaceAll('_', ' ');

                        return (
                            <Button
                                key={section}
                                type="button"
                                variant={active ? 'default' : 'outline'}
                                className="h-auto min-h-9 w-full justify-center whitespace-normal px-3 py-2 text-center leading-tight font-semibold shadow-sm"
                                onClick={() => selectSection(section)}
                                aria-pressed={active}
                                aria-current={active ? 'true' : undefined}
                            >
                                {label}
                            </Button>
                        );
                    })}
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base font-semibold">{meta.title}</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-5">
                        {formError && <Alert variant="destructive">{formError}</Alert>}

                        <form onSubmit={handleSubmit} autoComplete="off" className="grid gap-5">
                            {renderSectionBody()}

                            <div className="flex flex-wrap items-center gap-2 border-t pt-4">
                                <Button type="submit" disabled={processing}>
                                    <Check aria-hidden="true" />
                                    {processing ? 'Menyimpan...' : 'Submit'}
                                </Button>
                                <Button type="button" variant="outline" onClick={handleReset} disabled={processing}>
                                    <RotateCcw aria-hidden="true" />
                                    Reset
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>
            </div>
        </AdminLayout>
    );
}
