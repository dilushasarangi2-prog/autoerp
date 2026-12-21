{{--
@author Kasun Vimarshana <kasunvmail@gmail.com>
Phone: +94713525253
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $header['report_title'] }}</title>
    <style>
        @page { size: A4 portrait; margin: 12mm; }
        body { font: 11px/1.4 "DejaVu Sans", sans-serif; color: #17283d; }
        section + section { page-break-before: always; margin-top: 2em; }
        h1 { margin: 6px 0; font-size: 19px; }
        h2 { font-size: 13px; margin: 12px 0 4px; }
        table { width: 100%; table-layout: fixed; border-collapse: collapse; font-size: 10px; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th, td { padding: 5px 3px; border-bottom: 1px solid #dce3ec; text-align: left; vertical-align: top; overflow-wrap: anywhere; word-wrap: break-word; }
        th { background: #e9eff6; }
        .amount { text-align: right; font-variant-numeric: tabular-nums; }
        .balance { background: #eff6f5; font-weight: bold; }
        .subtotal { background: #f3f6fa; font-weight: bold; }
        .detail { color: #42556a; }
        .issued { float: right; }
        p { color: #42556a; }
        @media print { button { display: none; } }
    </style>
</head>
<body>
    @if ($mode !== 'pdf')
        <button type="button" onclick="window.print()">Print</button>
    @endif
    @foreach ($tables as $table)
        <section>
            <span class="issued">Issued {{ $header['report_date'] }}</span>
            <strong>{{ $header['company_name'] }}</strong>
            <h1>{{ $header['report_title'] }}</h1>
            <div>Period {{ $header['duration'] }}</div>
            <h2>{{ $table['title'] }}</h2>
            @if ($table['rows'])
                @php($combined = ($header['group_by'] ?? null) === 'owner')
                @php($widths = $combined ? [12, 16, 13, 28, 15, 16] : [11, 14, 24, 9, 13, 14, 15])
                <table>
                    <thead>
                        <tr>
                            @foreach ($table['columns'] as $column)
                                <th scope="col" style="width: {{ $widths[$loop->index] }}%"
                                    @class(['amount' => $table['numeric'][$loop->index]])>{{ $column }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($table['rows'] as $row)
                            <tr @class(['balance' => $loop->first || $loop->last, 'detail' => ! $combined && $row[0] === '', 'subtotal' => $combined && $row[0] === ''])>
                                @foreach ($row as $cell)
                                    <td @class(['amount' => $table['numeric'][$loop->index]])>{{ $cell }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p>{{ $description }}</p>
            @endif
        </section>
    @endforeach
</body>
</html>
