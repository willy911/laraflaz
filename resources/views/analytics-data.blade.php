<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>Monitor Layanan</title>
    <style>
        :root {
            --primary: #6879ef;
            --primary-dark: #5a6ad8;
            --primary-light: #eef2ff;
            --bg: #f8fafc;
            --surface: #ffffff;
            --text-main: #334155;
            --text-muted: #64748b;
            --border: #e2e8f0;
            --success: #10b981;
            --danger: #ef4444;
            --warning: #f59e0b;
        }

        *,
        *::before,
        *::after {
            box-sizing: border-box;
        }

        [hidden] {
            display: none !important;
        }

        html,
        body {
            margin: 0;
            padding: 0;
            max-width: 100%;
            overflow-x: hidden;
        }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, 'Noto Sans', sans-serif;
            background: var(--bg);
            color: var(--text-main);
            font-size: 13px;
            line-height: 1.45;
            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
        }

        body.modal-open {
            overflow: hidden;
        }

        .ico {
            width: 16px;
            height: 16px;
            display: inline-block;
            flex: 0 0 auto;
            vertical-align: middle;
        }

        .ico-sm {
            width: 12px;
            height: 12px;
        }

        .container {
            width: 100%;
            max-width: 880px;
            margin: 0 auto;
            padding: 16px 12px 96px;
        }

        /* Header */
        .header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 14px;
        }

        h1 {
            margin: 0;
            min-width: 0;
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 16px;
            font-weight: 700;
            color: var(--text-main);
            white-space: nowrap;
        }

        h1 .ico {
            color: var(--primary);
        }

        .window-badge {
            flex: 0 0 auto;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 4px 8px;
            border: 1px solid var(--border);
            border-radius: 12px;
            background: var(--surface);
            color: var(--text-muted);
            font-size: 10px;
            font-weight: 600;
            white-space: nowrap;
        }

        /* Ringkasan 3 kartu */
        .stats-summary {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 8px;
            margin-bottom: 16px;
        }

        .stat-box {
            min-width: 0;
            padding: 12px 6px;
            border: 1px solid var(--border);
            border-radius: 12px;
            background: var(--surface);
            text-align: center;
            box-shadow: 0 2px 4px rgba(15, 23, 42, 0.03);
        }

        .stat-box .num {
            display: block;
            margin-bottom: 4px;
            color: var(--primary);
            font-size: 20px;
            font-weight: 700;
            line-height: 1;
            font-variant-numeric: tabular-nums;
        }

        .stat-box .lbl {
            display: block;
            color: var(--text-muted);
            font-size: 10px;
            font-weight: 600;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }

        /* Section */
        section {
            margin-bottom: 16px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 2px 4px rgba(15, 23, 42, 0.02);
        }

        .sec-head {
            display: flex;
            flex-direction: column;
            gap: 10px;
            padding: 12px;
            border-bottom: 1px solid var(--border);
            background: var(--surface);
        }

        .sec-title {
            margin: 0;
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
            color: var(--text-main);
            font-size: 14px;
            font-weight: 700;
        }

        .ico-fast {
            color: var(--success);
        }

        .ico-new {
            color: #3b82f6;
        }

        .ico-slow {
            color: var(--danger);
        }

        .badge {
            display: inline-flex;
            align-items: center;
            padding: 3px 6px;
            border-radius: 4px;
            font-size: 10px;
            font-weight: 700;
            line-height: 1.2;
            white-space: nowrap;
        }

        .b-fast {
            background: #dcfce7;
            color: #166534;
        }

        .b-new {
            background: #dbeafe;
            color: #1e40af;
        }

        .b-slow {
            background: #fee2e2;
            color: #991b1b;
        }

        /* Search box */
        .search-box {
            position: relative;
            width: 100%;
        }

        .search-box .search-ico {
            position: absolute;
            left: 10px;
            top: 50%;
            transform: translateY(-50%);
            color: #94a3b8;
            pointer-events: none;
        }

        .search-box input {
            width: 100%;
            padding: 8px 10px 8px 32px;
            border: 1px solid var(--border);
            border-radius: 8px;
            background: var(--bg);
            color: var(--text-main);
            font: inherit;
            font-size: 12px;
            outline: none;
            -webkit-appearance: none;
            appearance: none;
        }

        .search-box input::placeholder {
            color: #94a3b8;
        }

        .search-box input:focus {
            border-color: var(--primary);
            background: var(--surface);
            box-shadow: 0 0 0 3px rgba(104, 121, 239, 0.15);
        }

        /* Tabel: scroll di dalam wrapper, halaman tidak overflow */
        .tbl-wrap {
            width: 100%;
            max-height: 300px;
            overflow: auto;
            -webkit-overflow-scrolling: touch;
            overscroll-behavior: contain;
        }

        table {
            width: 100%;
            min-width: 560px;
            border-collapse: separate;
            border-spacing: 0;
            font-size: 11px;
        }

        thead th {
            position: sticky;
            top: 0;
            z-index: 2;
            padding: 9px 10px;
            background: #f1f5f9;
            border-bottom: 1px solid var(--border);
            color: var(--text-muted);
            font-size: 10px;
            font-weight: 600;
            letter-spacing: 0.03em;
            text-align: left;
            text-transform: uppercase;
            white-space: nowrap;
        }

        tbody tr[data-search] {
            cursor: pointer;
        }

        tbody tr[data-search]:hover {
            background: var(--bg);
        }

        tbody tr[data-search]:focus {
            outline: none;
        }

        tbody tr[data-search]:focus-visible {
            outline: 2px solid var(--primary);
            outline-offset: -2px;
            background: var(--bg);
        }

        tbody td {
            padding: 9px 10px;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: middle;
            white-space: nowrap;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        .srv-id {
            display: inline-block;
            max-width: 110px;
            padding: 2px 5px;
            border-radius: 4px;
            background: var(--bg);
            color: var(--text-muted);
            font-family: 'SFMono-Regular', Consolas, 'Liberation Mono', Menlo, 'Courier New', monospace;
            font-size: 10.5px;
            font-weight: 700;
            overflow: hidden;
            text-overflow: ellipsis;
            vertical-align: middle;
        }

        .srv-name {
            display: block;
            max-width: 190px;
            overflow: hidden;
            text-overflow: ellipsis;
            color: var(--text-main);
            font-weight: 600;
        }

        .text-right {
            text-align: right;
        }

        .text-center {
            text-align: center;
        }

        .col-num {
            font-weight: 600;
            font-variant-numeric: tabular-nums;
        }

        .col-extra {
            color: var(--text-muted);
            font-weight: 500;
        }

        .dash {
            color: #cbd5e1;
        }

        .st-rate {
            color: var(--success);
            font-weight: 700;
            font-variant-numeric: tabular-nums;
        }

        .st-rate.low {
            color: var(--danger);
        }

        .badge-status {
            display: inline-block;
            min-width: 24px;
            padding: 2px 6px;
            border-radius: 4px;
            font-size: 10px;
            font-weight: 600;
            line-height: 1.5;
            text-align: center;
        }

        .text-proc {
            background: #fef3c7;
            color: var(--warning);
        }

        .text-fail {
            background: #fee2e2;
            color: var(--danger);
        }

        .empty-cell {
            padding: 28px 12px;
            color: var(--text-muted);
            font-size: 12px;
            text-align: center;
        }

        /* Tombol refresh floating */
        .refresh-float {
            position: fixed;
            right: 16px;
            bottom: calc(16px + env(safe-area-inset-bottom, 0px));
            z-index: 900;
            width: 46px;
            height: 46px;
            display: grid;
            place-items: center;
            padding: 0;
            border: none;
            border-radius: 50%;
            background: var(--primary);
            color: #ffffff;
            cursor: pointer;
            box-shadow: 0 4px 12px rgba(104, 121, 239, 0.4);
            transition: transform 0.15s ease, background 0.15s ease, box-shadow 0.15s ease;
            -webkit-tap-highlight-color: transparent;
        }

        .refresh-float:hover {
            background: var(--primary-dark);
        }

        .refresh-float:active {
            transform: scale(0.95);
        }

        .refresh-float:focus-visible {
            outline: 2px solid var(--primary-dark);
            outline-offset: 3px;
        }

        .refresh-float .ico {
            width: 18px;
            height: 18px;
        }

        /* Modal detail */
        .modal {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 9999;
            padding: 16px;
            align-items: center;
            justify-content: center;
            background: rgba(15, 23, 42, 0.6);
            -webkit-backdrop-filter: blur(2px);
            backdrop-filter: blur(2px);
        }

        .modal.show {
            display: flex;
        }

        .modal-box {
            width: 100%;
            max-width: 360px;
            max-height: 100%;
            overflow-y: auto;
            padding: 20px;
            border-radius: 16px;
            background: var(--surface);
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.1);
            animation: popUp 0.2s ease-out;
        }

        @keyframes popUp {
            from {
                transform: scale(0.95);
                opacity: 0;
            }

            to {
                transform: scale(1);
                opacity: 1;
            }
        }

        .m-head {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 16px;
            padding-bottom: 12px;
            border-bottom: 1px solid var(--border);
        }

        .m-head-text {
            flex: 1 1 auto;
            min-width: 0;
        }

        .m-sid {
            margin-bottom: 2px;
            color: var(--text-muted);
            font-size: 11px;
            font-weight: 600;
        }

        .m-sid span {
            color: var(--primary);
        }

        .m-title {
            margin-top: 4px;
            color: var(--text-main);
            font-size: 16px;
            font-weight: 700;
            line-height: 1.3;
            overflow-wrap: anywhere;
            word-break: break-word;
        }

        .close-btn {
            flex: 0 0 auto;
            width: 28px;
            height: 28px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0;
            border: none;
            border-radius: 50%;
            background: #f1f5f9;
            color: var(--text-muted);
            cursor: pointer;
            transition: background 0.15s ease, color 0.15s ease;
        }

        .close-btn:hover {
            background: #e2e8f0;
            color: var(--text-main);
        }

        .close-btn:focus-visible {
            outline: 2px solid var(--primary);
            outline-offset: 2px;
        }

        .m-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
        }

        .m-item {
            min-width: 0;
            padding: 12px 8px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: var(--bg);
            text-align: center;
        }

        .m-val {
            color: var(--text-main);
            font-size: 18px;
            font-weight: 700;
            line-height: 1.2;
            font-variant-numeric: tabular-nums;
            overflow-wrap: anywhere;
        }

        .m-val.m-success {
            color: var(--success);
        }

        .m-val.m-danger {
            color: var(--danger);
        }

        .m-val.m-warning {
            color: var(--warning);
        }

        .m-lbl {
            margin-top: 4px;
            color: var(--text-muted);
            font-size: 10px;
            font-weight: 600;
            letter-spacing: 0.03em;
            text-transform: uppercase;
        }

        .full-w {
            grid-column: 1 / -1;
        }

        .m-extra {
            background: var(--primary-light);
            border-color: #e0e7ff;
        }

        .m-extra .m-val {
            color: var(--primary-dark);
            font-size: 16px;
        }

        .m-extra .m-lbl {
            color: #6366f1;
        }

        @media (min-width: 560px) {
            .sec-head {
                flex-direction: row;
                align-items: center;
                justify-content: space-between;
            }

            .search-box {
                width: 240px;
                flex: 0 0 240px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .modal-box {
                animation: none;
            }

            .refresh-float {
                transition: none;
            }
        }
    </style>
</head>

<body>
    @php
        $windowDays = $windowDays ?? 14;
        $dataFast = $dataFast ?? [];
        $dataSlow = $dataSlow ?? [];
        $dataNew = $dataNew ?? [];

        $sections = [
            [
                'key' => 'fast',
                'title' => 'Cepat',
                'badge' => '≤ 2 Jam',
                'badge_class' => 'b-fast',
                'icon_class' => 'ico-fast',
                'search_id' => 'sFast',
                'table_id' => 'tFast',
                'rows' => $dataFast,
                'extra_label' => 'Durasi',
                'uses_date' => false,
            ],
            [
                'key' => 'new',
                'title' => 'Baru',
                'badge' => 'Added',
                'badge_class' => 'b-new',
                'icon_class' => 'ico-new',
                'search_id' => 'sNew',
                'table_id' => 'tNew',
                'rows' => $dataNew,
                'extra_label' => 'Tgl',
                'uses_date' => true,
            ],
            [
                'key' => 'slow',
                'title' => 'Lambat',
                'badge' => '≥ 1 Hari',
                'badge_class' => 'b-slow',
                'icon_class' => 'ico-slow',
                'search_id' => 'sSlow',
                'table_id' => 'tSlow',
                'rows' => $dataSlow,
                'extra_label' => 'Durasi',
                'uses_date' => false,
            ],
        ];
    @endphp

    <div class="container">
        <div class="header">
            <h1>
                <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                    stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                    <path d="M21.21 15.89A10 10 0 1 1 8 2.83" />
                    <path d="M22 12A10 10 0 0 0 12 2v10z" />
                </svg>
                <span>Monitor Layanan</span>
            </h1>
            <div class="window-badge">
                <svg class="ico ico-sm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                    stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                    <circle cx="12" cy="12" r="9" />
                    <path d="M12 7v5l3 2" />
                </svg>
                <span>Win: {{ $windowDays }} Hari</span>
            </div>
        </div>

        <div class="stats-summary">
            <div class="stat-box">
                <span class="num">{{ count($dataFast) }}</span>
                <span class="lbl">Cepat</span>
            </div>
            <div class="stat-box">
                <span class="num">{{ count($dataSlow) }}</span>
                <span class="lbl">Lambat</span>
            </div>
            <div class="stat-box">
                <span class="num">{{ count($dataNew) }}</span>
                <span class="lbl">Baru</span>
            </div>
        </div>

        @foreach ($sections as $section)
            <section>
                <div class="sec-head">
                    <h2 class="sec-title">
                        @if ($section['key'] === 'fast')
                            <svg class="ico {{ $section['icon_class'] }}" viewBox="0 0 24 24" fill="none"
                                stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                                aria-hidden="true" focusable="false">
                                <path d="M13 2 3 14h7l-1 8 10-12h-7z" />
                            </svg>
                        @elseif ($section['key'] === 'new')
                            <svg class="ico {{ $section['icon_class'] }}" viewBox="0 0 24 24" fill="none"
                                stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                                aria-hidden="true" focusable="false">
                                <circle cx="12" cy="12" r="9" />
                                <path d="M12 8v8M8 12h8" />
                            </svg>
                        @else
                            <svg class="ico {{ $section['icon_class'] }}" viewBox="0 0 24 24" fill="none"
                                stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                                aria-hidden="true" focusable="false">
                                <path d="M7 2h10M7 22h10" />
                                <path d="M8 2v3a4 4 0 0 0 4 4 4 4 0 0 0 4-4V2" />
                                <path d="M8 22v-3a4 4 0 0 1 4-4 4 4 0 0 1 4 4v3" />
                            </svg>
                        @endif
                        <span>{{ $section['title'] }}</span>
                        <span class="badge {{ $section['badge_class'] }}">{{ $section['badge'] }}</span>
                    </h2>
                    <div class="search-box">
                        <svg class="ico search-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                            stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"
                            focusable="false">
                            <circle cx="11" cy="11" r="7" />
                            <path d="m20 20-3.5-3.5" />
                        </svg>
                        <input type="search" id="{{ $section['search_id'] }}" data-table="{{ $section['table_id'] }}"
                            placeholder="Cari ID / Nama Layanan..."
                            aria-label="Cari layanan {{ $section['title'] }} berdasarkan ID atau nama" autocomplete="off"
                            spellcheck="false">
                    </div>
                </div>

                <div class="tbl-wrap">
                    <table id="{{ $section['table_id'] }}">
                        <thead>
                            <tr>
                                <th scope="col" width="50">ID</th>
                                <th scope="col">Layanan</th>
                                <th scope="col" class="text-right">Tot</th>
                                <th scope="col" class="text-right">Sks</th>
                                <th scope="col" class="text-center">Prs</th>
                                <th scope="col" class="text-center">Ggl</th>
                                <th scope="col" class="text-right">{{ $section['extra_label'] }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @if (count($section['rows']) === 0)
                                <tr>
                                    <td colspan="7" class="empty-cell">Tidak ada data</td>
                                </tr>
                            @else
                                @foreach ($section['rows'] as $r)
                                    @php
                                        $s = $r['stats'] ?? [];
                                        $total = (int) ($s['total'] ?? 0);
                                        $success = (int) ($s['success'] ?? 0);
                                        $failed = (int) ($s['failed'] ?? 0);
                                        $process = (int) ($s['process'] ?? 0);
                                        $rate = $s['rate'] ?? 0;
                                        $serviceId = $r['service_id'] ?? '';
                                        $name = $r['name'] ?? '';
                                        $extra = $section['uses_date'] ? ($r['fmt_date'] ?? '-') : ($r['fmt_time'] ?? '-');
                                        $rateLow = $total > 0 && (float) $rate < 50;
                                    @endphp
                                    <tr tabindex="0" data-search="{{ $serviceId }} {{ $name }}"
                                        data-service-id="{{ $serviceId }}" data-name="{{ $name }}"
                                        data-type="{{ $section['key'] }}" data-total="{{ $total }}"
                                        data-success="{{ $success }}" data-failed="{{ $failed }}"
                                        data-process="{{ $process }}" data-rate="{{ $rate }}"
                                        data-extra="{{ $extra }}">
                                        <td><span class="srv-id">{{ $serviceId }}</span></td>
                                        <td><span class="srv-name" title="{{ $name }}">{{ $name }}</span></td>
                                        <td class="text-right col-num">{{ $total }}</td>
                                        <td class="text-right">
                                            <span class="st-rate{{ $rateLow ? ' low' : '' }}">{{ $rate }}%</span>
                                        </td>
                                        <td class="text-center">
                                            @if ($process > 0)
                                                <span class="badge-status text-proc">{{ $process }}</span>
                                            @else
                                                <span class="dash">-</span>
                                            @endif
                                        </td>
                                        <td class="text-center">
                                            @if ($failed > 0)
                                                <span class="badge-status text-fail">{{ $failed }}</span>
                                            @else
                                                <span class="dash">-</span>
                                            @endif
                                        </td>
                                        <td class="text-right col-extra">{{ $extra }}</td>
                                    </tr>
                                @endforeach
                                <tr class="search-empty" hidden>
                                    <td colspan="7" class="empty-cell">Tidak ada hasil pencarian</td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>
            </section>
        @endforeach
    </div>

    <button type="button" class="refresh-float" id="refreshBtn" aria-label="Muat ulang data" title="Muat ulang">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
            stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
            <path d="M21 12a9 9 0 0 1-15.5 6.2L3 16" />
            <path d="M3 21v-5h5" />
            <path d="M3 12a9 9 0 0 1 15.5-6.2L21 8" />
            <path d="M21 3v5h-5" />
        </svg>
    </button>

    <div class="modal" id="detailModal" role="dialog" aria-modal="true" aria-labelledby="mName" aria-hidden="true">
        <div class="modal-box" role="document">
            <div class="m-head">
                <div class="m-head-text">
                    <div class="m-sid">SERVICE ID: <span id="mId">-</span></div>
                    <div class="m-title" id="mName">Nama Layanan</div>
                </div>
                <button type="button" class="close-btn" id="modalClose" aria-label="Tutup detail">
                    <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                        stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                        <path d="M6 6l12 12M18 6 6 18" />
                    </svg>
                </button>
            </div>

            <div class="m-grid">
                <div class="m-item">
                    <div class="m-val" id="mTotal">0</div>
                    <div class="m-lbl">Total Order</div>
                </div>
                <div class="m-item">
                    <div class="m-val m-success" id="mSuccess">0% (0)</div>
                    <div class="m-lbl">Sukses Rate</div>
                </div>
                <div class="m-item">
                    <div class="m-val m-danger" id="mFail">0</div>
                    <div class="m-lbl">Gagal / Batal</div>
                </div>
                <div class="m-item">
                    <div class="m-val m-warning" id="mProc">0</div>
                    <div class="m-lbl">Proses</div>
                </div>
                <div class="m-item full-w m-extra">
                    <div class="m-val" id="mExtra">-</div>
                    <div class="m-lbl" id="mExtraLbl">Info Tambahan</div>
                </div>
            </div>
        </div>
    </div>

    <script>
        (function () {
            'use strict';

            var modal = document.getElementById('detailModal');
            var modalClose = document.getElementById('modalClose');
            var refreshBtn = document.getElementById('refreshBtn');
            var lastFocused = null;

            function setText(id, value) {
                var el = document.getElementById(id);
                if (el) {
                    el.textContent = value;
                }
            }

            function openModal(row) {
                var d = row.dataset;

                setText('mId', d.serviceId || '-');
                setText('mName', d.name || '-');
                setText('mTotal', d.total || '0');
                setText('mSuccess', (d.rate || '0') + '% (' + (d.success || '0') + ')');
                setText('mFail', d.failed || '0');
                setText('mProc', d.process || '0');
                setText('mExtra', d.extra || '-');
                setText('mExtraLbl', d.type === 'new' ? 'Tanggal Ditambahkan' : 'Rata-rata Waktu Proses');

                lastFocused = row;
                modal.classList.add('show');
                modal.setAttribute('aria-hidden', 'false');
                document.body.classList.add('modal-open');

                if (modalClose) {
                    modalClose.focus();
                }
            }

            function closeModal() {
                if (!modal.classList.contains('show')) {
                    return;
                }

                modal.classList.remove('show');
                modal.setAttribute('aria-hidden', 'true');
                document.body.classList.remove('modal-open');

                if (lastFocused && typeof lastFocused.focus === 'function') {
                    lastFocused.focus();
                }
                lastFocused = null;
            }

            function filterTable(input) {
                var table = document.getElementById(input.getAttribute('data-table'));
                if (!table || !table.tBodies.length) {
                    return;
                }

                var tbody = table.tBodies[0];
                var rows = tbody.querySelectorAll('tr[data-search]');
                var query = input.value.trim().toLowerCase();
                var visible = 0;

                Array.prototype.forEach.call(rows, function (tr) {
                    var haystack = (tr.getAttribute('data-search') || '').toLowerCase();
                    var match = query === '' || haystack.indexOf(query) !== -1;
                    tr.hidden = !match;
                    if (match) {
                        visible++;
                    }
                });

                var emptyRow = tbody.querySelector('tr.search-empty');
                if (emptyRow) {
                    emptyRow.hidden = !(rows.length > 0 && visible === 0);
                }
            }

            Array.prototype.forEach.call(document.querySelectorAll('.search-box input[data-table]'), function (input) {
                var run = function () {
                    filterTable(input);
                };
                input.addEventListener('input', run);
                input.addEventListener('search', run);
            });

            document.addEventListener('click', function (event) {
                var target = event.target;
                if (!target || typeof target.closest !== 'function') {
                    return;
                }

                var row = target.closest('tr[data-search]');
                if (row) {
                    openModal(row);
                }
            });

            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape' || event.key === 'Esc') {
                    closeModal();
                    return;
                }

                var target = event.target;
                if (!target || typeof target.matches !== 'function' || !target.matches('tr[data-search]')) {
                    return;
                }

                if (event.key === 'Enter' || event.key === ' ' || event.key === 'Spacebar') {
                    event.preventDefault();
                    openModal(target);
                }
            });

            modal.addEventListener('click', function (event) {
                if (event.target === modal) {
                    closeModal();
                }
            });

            if (modalClose) {
                modalClose.addEventListener('click', closeModal);
            }

            if (refreshBtn) {
                refreshBtn.addEventListener('click', function () {
                    location.reload();
                });
            }
        })();
    </script>
</body>

</html>
