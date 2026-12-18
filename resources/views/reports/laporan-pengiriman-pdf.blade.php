<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Laporan Pengiriman Logistik — Global Trans Djaya</title>
    <style>
        @page {
            size: A4 landscape;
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
        }
        .header {
            border-bottom: 2px solid #b7791f;
            padding-bottom: 8px;
            margin-bottom: 10px;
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
            font-size: 8px;
            color: #6b7280;
        }
        .company {
            font-size: 9px;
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
        .meta-bar {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 10px;
            background: #f8fafc;
            border: 1px solid #e5e7eb;
        }
        .meta-bar td {
            padding: 6px 10px;
            font-size: 8px;
            border-right: 1px solid #e5e7eb;
        }
        .meta-bar td:last-child {
            border-right: none;
        }
        .meta-label {
            color: #6b7280;
            display: block;
            margin-bottom: 2px;
            font-size: 7px;
            text-transform: uppercase;
        }
        .meta-value {
            color: #06283a;
            font-weight: bold;
            font-size: 9px;
        }
        table.data {
            width: 100%;
            border-collapse: collapse;
        }
        table.data thead th {
            background-color: #06283a;
            color: #ffffff;
            font-weight: bold;
            text-align: left;
            padding: 5px 5px;
            font-size: 7.5px;
            border: 1px solid #06283a;
            vertical-align: middle;
        }
        table.data tbody td {
            padding: 4px 5px;
            border: 1px solid #e5e7eb;
            vertical-align: top;
            font-size: 7.5px;
            word-wrap: break-word;
        }
        table.data tbody tr:nth-child(even) {
            background-color: #f9fafb;
        }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .badge {
            display: inline-block;
            padding: 1px 4px;
            border-radius: 3px;
            font-size: 7px;
            font-weight: bold;
            background: #eef2ff;
            color: #1e3a8a;
        }
        .badge-completed, .badge-delivered {
            background: #dcfce7;
            color: #166534;
        }
        .badge-in_progress {
            background: #fef3c7;
            color: #92400e;
        }
        .badge-cancelled {
            background: #fee2e2;
            color: #991b1b;
        }
        .empty-row {
            text-align: center;
            padding: 20px;
            color: #6b7280;
            font-style: italic;
        }
        .footer {
            margin-top: 8px;
            font-size: 7.5px;
            color: #9ca3af;
            text-align: right;
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="header-left">
            <div class="company">Global Trans Djaya — MovLog</div>
            <h1 class="title">Laporan Rekapitulasi Pengiriman Logistik</h1>
        </div>
        <div class="header-right">
            Dicetak: {{ $generatedAt }}<br>
            Oleh: {{ $generatedBy }}
        </div>
    </div>

    <table class="meta-bar">
        <tr>
            <td>
                <span class="meta-label">Periode Laporan</span>
                <span class="meta-value">{{ $periodLabel }}</span>
            </td>
            <td>
                <span class="meta-label">Total Sesi Pengiriman</span>
                <span class="meta-value">{{ number_format($rows->count()) }} Sesi</span>
            </td>
            <td>
                <span class="meta-label">Selesai / Delivered</span>
                <span class="meta-value">{{ number_format($completedCount) }} Sesi</span>
            </td>
            <td>
                <span class="meta-label">Dalam Proses</span>
                <span class="meta-value">{{ number_format($inProgressCount) }} Sesi</span>
            </td>
        </tr>
    </table>

    <table class="data">
        <thead>
            <tr>
                <th style="width: 3%;" class="text-center">No</th>
                <th style="width: 9%;">No Sesi</th>
                <th style="width: 10%;">Customer</th>
                <th style="width: 10%;">Nama Kargo</th>
                <th style="width: 6%;" class="text-right">Jumlah</th>
                <th style="width: 8%;">Rute Asal</th>
                <th style="width: 8%;">Rute Tujuan</th>
                <th style="width: 7%;">Status</th>
                <th style="width: 8%;">Tahap Kini</th>
                <th style="width: 7%;">Tahap 1 (Kapal)</th>
                <th style="width: 7%;">Tahap 2 (Tongkang)</th>
                <th style="width: 7%;">Tahap 3 (Pelabuhan)</th>
                <th style="width: 6%;">Tahap 4 (Site)</th>
                <th style="width: 8%;">Tgl Dibuat</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                @php
                    $statusLower = strtolower($row['status']);
                    $badgeClass = match (true) {
                        str_contains($statusLower, 'deliver') || str_contains($statusLower, 'complet') => 'badge-delivered',
                        str_contains($statusLower, 'progress') => 'badge-in_progress',
                        str_contains($statusLower, 'cancel') => 'badge-cancelled',
                        default => '',
                    };
                @endphp
                <tr>
                    <td class="text-center">{{ $row['no'] }}</td>
                    <td><strong>{{ $row['assignment_no'] }}</strong></td>
                    <td>{{ $row['customer'] }}</td>
                    <td>{{ $row['cargo_name'] }}</td>
                    <td class="text-right">{{ $row['quantity'] }} {{ $row['unit'] }}</td>
                    <td>{{ $row['origin'] }}</td>
                    <td>{{ $row['destination'] }}</td>
                    <td><span class="badge {{ $badgeClass }}">{{ $row['status'] }}</span></td>
                    <td>{{ $row['current_checkpoint'] }}</td>
                    <td>{{ $row['stage_1'] }}</td>
                    <td>{{ $row['stage_2'] }}</td>
                    <td>{{ $row['stage_3'] }}</td>
                    <td>{{ $row['stage_4'] }}</td>
                    <td>{{ $row['created_at'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="14" class="empty-row">
                        Tidak ada data pengiriman pada periode yang dipilih.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="footer">
        Dokumen ini dihasilkan secara otomatis oleh sistem GTD MovLog.
    </div>
</body>
</html>
