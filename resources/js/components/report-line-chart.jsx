import { useMemo, useState } from 'react';

/**
 * Grafik garis SVG tanpa dependency eksternal (pengganti Morris.Line CI).
 * Responsif via viewBox + w-full, aman untuk data kosong/semua nol (tanpa NaN),
 * menampilkan grid, sumbu Y angka, sumbu X tanggal (thinning otomatis), garis
 * + titik per seri, legend, tooltip hover + <title>, dan tabel sr-only.
 *
 * Props:
 * - data: array objek baris (mis. { date: '2026-12-01', all: 2, success: 1 })
 * - series: array { key, label, color } — color bebas string CSS (hex/hsl/var)
 * - xKey: nama field tanggal pada data
 * - height: tinggi viewBox grafik (px)
 */

const VIEW_WIDTH = 800;
const DEFAULT_HEIGHT = 280;
const PADDING = { top: 16, right: 16, bottom: 34, left: 48 };
const MAX_X_LABELS = 7;
const FALLBACK_COLORS = ['#02c0ce', '#f9bc0b', '#9403fc', '#4eb7eb', '#0acf97', '#f1556c', '#98a6ad'];
const MONTH_NAMES = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

function toFiniteNumber(value) {
    const num = Number(value);

    return Number.isFinite(num) ? num : 0;
}

function buildYAxis(maxValue) {
    const safeMax = Number.isFinite(maxValue) && maxValue > 0 ? maxValue : 1;
    const roughStep = safeMax / 4;
    const magnitude = 10 ** Math.floor(Math.log10(roughStep));
    const normalized = roughStep / magnitude;

    let factor = 1;

    if (normalized > 5) {
        factor = 10;
    } else if (normalized > 2) {
        factor = 5;
    } else if (normalized > 1) {
        factor = 2;
    }

    let step = factor * magnitude;

    if (!Number.isFinite(step) || step <= 0) {
        step = 1;
    }

    // Data laporan berupa jumlah (integer); jangan gunakan langkah pecahan.
    if (step < 1) {
        step = 1;
    }

    const domainMax = Math.max(step, Math.ceil(safeMax / step) * step);
    const tickCount = Math.max(1, Math.round(domainMax / step));
    const ticks = [];

    for (let i = 0; i <= tickCount; i += 1) {
        ticks.push(Math.round(i * step * 1e6) / 1e6);
    }

    return { domainMax, ticks };
}

function parseDateParts(value) {
    if (value === null || value === undefined) {
        return null;
    }

    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value));

    if (!match) {
        return null;
    }

    const month = Number(match[2]);

    if (month < 1 || month > 12) {
        return null;
    }

    return { year: match[1], month, day: match[3] };
}

function formatXLabel(value) {
    const parts = parseDateParts(value);

    if (!parts) {
        return String(value ?? '');
    }

    return `${parts.day}/${String(parts.month).padStart(2, '0')}`;
}

function formatTooltipDate(value) {
    const parts = parseDateParts(value);

    if (!parts) {
        return String(value ?? '');
    }

    return `${parts.day} ${MONTH_NAMES[parts.month - 1]} ${parts.year}`;
}

function formatNumber(value) {
    if (!Number.isFinite(value)) {
        return '0';
    }

    if (Number.isInteger(value)) {
        return String(value);
    }

    return value.toFixed(2).replace(/\.?0+$/, '');
}

function resolveChartHeight(height) {
    const parsed = Number(height);

    if (!Number.isFinite(parsed) || parsed <= 0) {
        return DEFAULT_HEIGHT;
    }

    return Math.max(160, parsed);
}

export default function ReportLineChart({ data = [], series = [], xKey = 'date', height = DEFAULT_HEIGHT }) {
    const rows = useMemo(() => (Array.isArray(data) ? data : []), [data]);
    const chartSeries = useMemo(
        () =>
            (Array.isArray(series) ? series : [])
                .filter((item) => item && item.key !== undefined && item.key !== null && item.key !== '')
                .map((item, index) => ({
                    key: String(item.key),
                    label: item.label ?? String(item.key),
                    color: item.color || FALLBACK_COLORS[index % FALLBACK_COLORS.length],
                })),
        [series],
    );

    const chartHeight = resolveChartHeight(height);
    const [activeIndex, setActiveIndex] = useState(null);

    const model = useMemo(() => {
        if (rows.length === 0 || chartSeries.length === 0) {
            return null;
        }

        const valuesByIndex = rows.map((row) => chartSeries.map((item) => toFiniteNumber(row?.[item.key])));

        let maxValue = 0;

        valuesByIndex.forEach((values) => {
            values.forEach((value) => {
                if (value > maxValue) {
                    maxValue = value;
                }
            });
        });

        const { domainMax, ticks } = buildYAxis(maxValue);
        const plotWidth = Math.max(1, VIEW_WIDTH - PADDING.left - PADDING.right);
        const plotHeight = Math.max(1, chartHeight - PADDING.top - PADDING.bottom);

        const xAt = (index) => {
            if (rows.length === 1) {
                return PADDING.left + plotWidth / 2;
            }

            const ratio = Math.min(Math.max(index / (rows.length - 1), 0), 1);

            return PADDING.left + ratio * plotWidth;
        };

        const yAt = (value) => {
            const ratio = Math.min(Math.max(toFiniteNumber(value) / domainMax, 0), 1);

            return PADDING.top + plotHeight * (1 - ratio);
        };

        const paths = chartSeries.map((item, seriesIndex) => {
            const points = valuesByIndex.map((values, index) => ({
                x: xAt(index),
                y: yAt(values[seriesIndex]),
                value: values[seriesIndex],
            }));

            return {
                key: item.key,
                d: points
                    .map((point, pointIndex) => `${pointIndex === 0 ? 'M' : 'L'} ${point.x.toFixed(2)} ${point.y.toFixed(2)}`)
                    .join(' '),
                points,
            };
        });

        const labelStep = Math.max(1, Math.ceil(rows.length / MAX_X_LABELS));

        return { valuesByIndex, domainMax, ticks, plotWidth, plotHeight, xAt, yAt, paths, labelStep };
    }, [rows, chartSeries, chartHeight]);

    if (!model) {
        return (
            <div
                className="flex w-full items-center justify-center rounded-lg border border-dashed border-border bg-muted/20 px-4 text-center text-sm text-muted-foreground"
                style={{ minHeight: Math.min(chartHeight, 180) }}
                role="status"
            >
                Belum ada data untuk ditampilkan.
            </div>
        );
    }

    const safeActiveIndex = activeIndex !== null && activeIndex >= 0 && activeIndex < rows.length ? activeIndex : null;
    const ariaLabel = `Grafik garis ${rows.length} titik tanggal untuk seri ${chartSeries
        .map((item) => item.label)
        .join(', ')}.`;

    const renderXAxisLabel = (index) => {
        if (index === 0 || index === rows.length - 1) {
            return true;
        }

        if (index % model.labelStep !== 0) {
            return false;
        }

        // Hindari label tengah yang terlalu mepet dengan label terakhir.
        return rows.length - 1 - index >= Math.ceil(model.labelStep / 2);
    };

    const tooltipWidth = 200;
    const tooltipHeight = 34 + chartSeries.length * 16;
    let tooltipX = 0;
    let tooltipY = PADDING.top + 4;

    if (safeActiveIndex !== null) {
        const anchorX = model.xAt(safeActiveIndex);
        tooltipX = anchorX + 12;

        if (tooltipX + tooltipWidth > VIEW_WIDTH - 4) {
            tooltipX = anchorX - tooltipWidth - 12;
        }

        tooltipX = Math.max(4, tooltipX);
        tooltipY = Math.min(tooltipY, Math.max(PADDING.top, chartHeight - tooltipHeight - 4));
    }

    const columnWidth = model.plotWidth / Math.max(1, rows.length);

    return (
        <div className="w-full space-y-3">
            <ul className="flex flex-wrap items-center gap-x-4 gap-y-1.5" aria-label="Legenda grafik">
                {chartSeries.map((item) => (
                    <li key={item.key} className="flex items-center gap-1.5 text-xs text-muted-foreground">
                        <span
                            className="inline-block h-2.5 w-2.5 shrink-0 rounded-full"
                            style={{ backgroundColor: item.color }}
                            aria-hidden="true"
                        />
                        <span>{item.label}</span>
                    </li>
                ))}
            </ul>

            <div className="w-full overflow-hidden">
                <svg
                    viewBox={`0 0 ${VIEW_WIDTH} ${chartHeight}`}
                    className="h-auto w-full"
                    preserveAspectRatio="xMidYMid meet"
                    role="img"
                    aria-label={ariaLabel}
                >
                    <title>{ariaLabel}</title>

                    <g aria-hidden="true">
                        {model.ticks.map((tick) => {
                            const y = model.yAt(tick);

                            return (
                                <g key={`tick-${tick}`}>
                                    <line
                                        x1={PADDING.left}
                                        x2={VIEW_WIDTH - PADDING.right}
                                        y1={y}
                                        y2={y}
                                        stroke="currentColor"
                                        strokeOpacity={tick === 0 ? 0.25 : 0.12}
                                        strokeDasharray={tick === 0 ? undefined : '3 3'}
                                        className="text-muted-foreground"
                                    />
                                    <text
                                        x={PADDING.left - 8}
                                        y={y + 4}
                                        textAnchor="end"
                                        fontSize={11}
                                        fill="currentColor"
                                        className="text-muted-foreground"
                                    >
                                        {formatNumber(tick)}
                                    </text>
                                </g>
                            );
                        })}

                        {rows.map((row, index) => {
                            if (!renderXAxisLabel(index)) {
                                return null;
                            }

                            const x = model.xAt(index);
                            const isSingle = rows.length === 1;
                            const anchor = isSingle ? 'middle' : index === 0 ? 'start' : index === rows.length - 1 ? 'end' : 'middle';

                            return (
                                <text
                                    key={`x-${index}`}
                                    x={x}
                                    y={chartHeight - 10}
                                    textAnchor={anchor}
                                    fontSize={11}
                                    fill="currentColor"
                                    className="text-muted-foreground"
                                >
                                    {formatXLabel(row?.[xKey])}
                                </text>
                            );
                        })}
                    </g>

                    {chartSeries.map((item, seriesIndex) => {
                        const path = model.paths[seriesIndex];
                        const isDimmed = safeActiveIndex !== null;

                        return (
                            <g key={`series-${item.key}`}>
                                {rows.length > 1 && (
                                    <path
                                        d={path.d}
                                        fill="none"
                                        stroke={item.color}
                                        strokeWidth={2}
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                        opacity={isDimmed ? 0.7 : 1}
                                    />
                                )}
                                {path.points.map((point, pointIndex) => (
                                    <circle
                                        key={`point-${pointIndex}`}
                                        cx={point.x}
                                        cy={point.y}
                                        r={safeActiveIndex === pointIndex ? 4 : 2.5}
                                        fill={item.color}
                                        stroke="var(--card, #ffffff)"
                                        strokeWidth={1}
                                    >
                                        <title>{`${item.label} — ${formatTooltipDate(rows[pointIndex]?.[xKey])}: ${formatNumber(point.value)}`}</title>
                                    </circle>
                                ))}
                            </g>
                        );
                    })}

                    {safeActiveIndex !== null && (
                        <g pointerEvents="none" aria-hidden="true">
                            <line
                                x1={model.xAt(safeActiveIndex)}
                                x2={model.xAt(safeActiveIndex)}
                                y1={PADDING.top}
                                y2={PADDING.top + model.plotHeight}
                                stroke="currentColor"
                                strokeOpacity={0.4}
                                strokeDasharray="4 3"
                                className="text-muted-foreground"
                            />
                            <rect
                                x={tooltipX}
                                y={tooltipY}
                                width={tooltipWidth}
                                height={tooltipHeight}
                                rx={6}
                                fill="rgba(15, 23, 42, 0.92)"
                            />
                            <text x={tooltipX + 10} y={tooltipY + 18} fontSize={11} fontWeight={600} fill="#ffffff">
                                {formatTooltipDate(rows[safeActiveIndex]?.[xKey])}
                            </text>
                            {chartSeries.map((item, seriesIndex) => (
                                <g key={`tooltip-${item.key}`}>
                                    <circle cx={tooltipX + 14} cy={tooltipY + 31 + seriesIndex * 16} r={3} fill={item.color} />
                                    <text x={tooltipX + 22} y={tooltipY + 35 + seriesIndex * 16} fontSize={11} fill="#ffffff">
                                        {`${item.label}: ${formatNumber(model.valuesByIndex[safeActiveIndex][seriesIndex])}`}
                                    </text>
                                </g>
                            ))}
                        </g>
                    )}

                    {rows.map((row, index) => {
                        const columnX = PADDING.left + index * columnWidth;
                        const rowTooltip = [
                            formatTooltipDate(row?.[xKey]),
                            ...chartSeries.map(
                                (item, seriesIndex) =>
                                    `${item.label}: ${formatNumber(model.valuesByIndex[index][seriesIndex])}`,
                            ),
                        ].join('\n');

                        return (
                            <rect
                                key={`hit-${index}`}
                                x={columnX}
                                y={PADDING.top}
                                width={Math.max(1, columnWidth)}
                                height={model.plotHeight}
                                fill="transparent"
                                pointerEvents="all"
                                onMouseEnter={() => setActiveIndex(index)}
                                onMouseLeave={() => setActiveIndex((current) => (current === index ? null : current))}
                            >
                                <title>{rowTooltip}</title>
                            </rect>
                        );
                    })}
                </svg>
            </div>

            <table className="sr-only">
                <caption>{ariaLabel}</caption>
                <thead>
                    <tr>
                        <th scope="col">Tanggal</th>
                        {chartSeries.map((item) => (
                            <th key={`head-${item.key}`} scope="col">
                                {item.label}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row, index) => (
                        <tr key={`row-${index}`}>
                            <th scope="row">{formatTooltipDate(row?.[xKey])}</th>
                            {chartSeries.map((item, seriesIndex) => (
                                <td key={`cell-${item.key}-${index}`}>{formatNumber(model.valuesByIndex[index][seriesIndex])}</td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
