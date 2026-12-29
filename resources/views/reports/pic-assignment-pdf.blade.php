<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Laporan Tugas PIC — {{ $session->assignment_no }}</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 14mm 12mm 14mm 12mm;
        }
        * {
            box-sizing: border-box;
        }
        body {
            font-family: DejaVu Sans, Arial, Helvetica, sans-serif;
            font-size: 8.5px;
            color: #1f2937;
            margin: 0;
            padding: 0;
            line-height: 1.4;
        }
        .header {
            border-bottom: 2px solid #b7791f;
            padding-bottom: 8px;
            margin-bottom: 12px;
            display: table;
            width: 100%;
        }
        .header-left {
            display: table-cell;
            vertical-align: bottom;
        }
        .header-right {
            display: table-cell;
            vertical-align: bottom;
            text-align: right;
            font-size: 7.5px;
            color: #6b7280;
        }
        .company {
            font-size: 8.5px;
            font-weight: bold;
            color: #b7791f;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            margin-bottom: 2px;
        }
        .title {
            font-size: 14px;
            font-weight: bold;
            color: #06283a;
            margin: 0;
        }
        .meta-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
            background: #f8fafc;
            border: 1px solid #e5e7eb;
        }
        .meta-table td {
            padding: 6px 8px;
            border: 1px solid #e5e7eb;
            vertical-align: top;
            width: 25%;
        }
        .meta-label {
            color: #6b7280;
            display: block;
            font-size: 7px;
            text-transform: uppercase;
            margin-bottom: 2px;
        }
        .meta-value {
            color: #06283a;
            font-weight: bold;
            font-size: 8.5px;
        }
        .stage-block {
            margin-bottom: 14px;
            border: 1px solid #cbd5e1;
            border-radius: 4px;
            page-break-inside: avoid;
        }
        .stage-header {
            background: #06283a;
            color: #ffffff;
            padding: 6px 10px;
            font-size: 9.5px;
            font-weight: bold;
        }
        .stage-meta {
            background: #f1f5f9;
            padding: 5px 10px;
            font-size: 7.5px;
            color: #334155;
            border-bottom: 1px solid #cbd5e1;
        }
        .stage-body {
            padding: 8px 10px;
        }
        .section-subtitle {
            font-size: 8px;
            font-weight: bold;
            color: #06283a;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            margin: 6px 0 4px 0;
        }
        table.data {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 6px;
        }
        table.data th {
            background: #e2e8f0;
            color: #0f172a;
            font-weight: bold;
            text-align: left;
            padding: 4px 6px;
            font-size: 7.5px;
            border: 1px solid #cbd5e1;
        }
        table.data td {
            padding: 4px 6px;
            border: 1px solid #e2e8f0;
            font-size: 7.5px;
            vertical-align: top;
        }
        .badge {
            display: inline-block;
            padding: 1px 5px;
            border-radius: 3px;
            font-size: 7px;
            font-weight: bold;
            background: #dcfce7;
            color: #166534;
        }
        .kv-list {
            margin: 0;
            padding: 0;
            list-style: none;
        }
        .kv-list li {
            margin-bottom: 2px;
        }
        .footer {
            margin-top: 14px;
            padding-top: 6px;
            border-top: 1px solid #e5e7eb;
            font-size: 7px;
            color: #6b7280;
            text-align: center;
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="header-left">
            <div class="company">Global Trans Djaya · MOVLOG</div>
            <h1 class="title">Laporan Tugas PIC ({{ $session->assignment_no }})</h1>
        </div>
        <div class="header-right">
            <div>Dicetak oleh: <strong>{{ $picUser->name }}</strong></div>
            <div>Tanggal cetak: {{ $generatedAt }}</div>
        </div>
    </div>

    <table class="meta-table">
        <tr>
            <td>
                <span class="meta-label">No. Shipment</span>
                <span class="meta-value">{{ $session->assignment_no }}</span>
            </td>
            <td>
                <span class="meta-label">Pelanggan</span>
                <span class="meta-value">{{ $session->customer?->company_name ?? '-' }}</span>
            </td>
            <td>
                <span class="meta-label">Rute Pengiriman</span>
                <span class="meta-value">{{ $session->origin_location ?? '-' }} &rarr; {{ $session->destination_location ?? '-' }}</span>
            </td>
            <td>
                <span class="meta-label">Tahap Tugas PIC</span>
                <span class="meta-value">{{ $stageSummary }}</span>
            </td>
        </tr>
    </table>

    @foreach($stages as $stage)
        <div class="stage-block">
            <div class="stage-header">
                Tahap {{ $stage['sequence'] }}: {{ $stage['name'] }}
                <span class="badge" style="float: right;">{{ $stage['status'] }}</span>
            </div>
            <div class="stage-meta">
                <strong>PIC:</strong> {{ implode(', ', $stage['pics']) ?: $picUser->name }}
                &nbsp;|&nbsp;
                <strong>Mulai:</strong> {{ $stage['actual_start'] ?? '-' }}
                &nbsp;|&nbsp;
                <strong>Selesai:</strong> {{ $stage['actual_finish'] ?? '-' }}
            </div>
            <div class="stage-body">
                @if(!empty($stage['packing_list']))
                    <div class="section-subtitle">Realisasi Packing List</div>
                    <table class="data">
                        <thead>
                            <tr>
                                <th>Item Barang</th>
                                <th style="width: 18%; text-align: right;">Target</th>
                                <th style="width: 18%; text-align: right;">Tercatat</th>
                                <th style="width: 16%; text-align: right;">Progres</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($stage['packing_list'] as $pl)
                                <tr>
                                    <td>{{ $pl['item_name'] }}</td>
                                    <td style="text-align: right;">{{ $pl['target'] }} {{ $pl['unit'] }}</td>
                                    <td style="text-align: right;">{{ $pl['reported'] }} {{ $pl['unit'] }}</td>
                                    <td style="text-align: right;">{{ $pl['percentage'] }}%</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif

                @if(!empty($stage['general_fields']))
                    <div class="section-subtitle">Laporan Umum Tahap ({{ $stage['general_status'] }})</div>
                    <table class="data">
                        <thead>
                            <tr>
                                <th style="width: 32%;">Parameter</th>
                                <th>Nilai</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($stage['general_fields'] as $label => $val)
                                <tr>
                                    <td><strong>{{ $label }}</strong></td>
                                    <td>{{ $val }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif

                @if(!empty($stage['movements']))
                    <div class="section-subtitle">Daftar Armada ({{ count($stage['movements']) }})</div>
                    <table class="data">
                        <thead>
                            <tr>
                                <th style="width: 22%;">Armada</th>
                                <th style="width: 14%;">Status</th>
                                <th style="width: 52%;">Detail Laporan</th>
                                <th style="width: 12%; text-align: center;">Foto</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($stage['movements'] as $mov)
                                <tr>
                                    <td>
                                        <strong>{{ $mov['name'] }}</strong><br>
                                        <span style="color: #64748b; font-size: 7px;">{{ $mov['type'] }}</span>
                                    </td>
                                    <td>
                                        <span class="badge">{{ $mov['status'] }}</span>
                                        @if(!empty($mov['event_at']))
                                            <div style="color: #64748b; font-size: 6.5px; margin-top: 2px;">{{ $mov['event_at'] }}</div>
                                        @endif
                                    </td>
                                    <td>
                                        @if(!empty($mov['fields']))
                                            <ul class="kv-list">
                                                @foreach($mov['fields'] as $k => $v)
                                                    <li><strong>{{ $k }}:</strong> {{ $v }}</li>
                                                @endforeach
                                            </ul>
                                        @else
                                            <span style="color: #94a3b8;">-</span>
                                        @endif
                                    </td>
                                    <td style="text-align: center;">{{ $mov['photos_count'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        </div>
    @endforeach

    <div class="footer">
        Dokumen ini digenerate otomatis oleh sistem GTD MOVLOG untuk laporan tugas PIC {{ $picUser->name }}.
    </div>
</body>
</html>
