<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>KPI Conversion Report ({{ $from }} to {{ $to }})</title>
    <style>
        @page { margin: 22px 26px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9px; line-height: 1.38; color: #1e293b; margin: 0; }
        h1 { font-size: 14px; font-weight: bold; color: #162B4D; margin: 0 0 2px 0; }
        h2 { font-size: 10.5px; font-weight: bold; color: #162B4D; text-transform: uppercase; margin: 11px 0 4px 0; letter-spacing: 0.25px; }
        table { width: 100%; border-collapse: collapse; margin: 3px 0 6px 0; }
        th { background-color: #162B4D; color: #ffffff; font-size: 8px; font-weight: bold; text-transform: uppercase; padding: 4.5px 6px; text-align: left; }
        td { padding: 4px 6px; border-bottom: 1px solid #e2e8f0; font-size: 8.8px; }
        tr.alt td { background-color: #f8fafc; }
        .kpi-strip td { border: 1px solid #cbd5e1; text-align: center; padding: 6px 5px; background-color: #f8fafc; width: 25%; }
        .kpi-lbl { font-size: 7.5px; text-transform: uppercase; color: #64748b; font-weight: bold; }
        .kpi-big { font-size: 12px; font-weight: bold; color: #0f172a; margin-top: 2px; }
        .kpi-sub { font-size: 7.8px; color: #475569; margin-top: 1px; }
        .right { text-align: right; }
        .bold { font-weight: bold; }
        .good { color: #047857; font-weight: bold; }
        .indigo { color: #4B55F5; font-weight: bold; }
        .sky { color: #0284c7; font-weight: bold; }
        .violet { color: #7c3aed; font-weight: bold; }
        .muted { color: #64748b; }
    </style>
</head>
<body>
    @php
        $bcSum = $reportData['broadcast_summary'];
        $seqSum = $reportData['sequence_summary'];
        $chSum = $reportData['channel_summary'];
        $daysCount = $reportData['days'];
        $scopeName = $pageId === 'all'
            ? ('All '.$pages->count().' Scoped Pages'.($product ? " · Product: {$product}" : '').($team ? " · Team: {$team}" : ''))
            : ($pages->firstWhere('fb_page_id', (string) $pageId)?->name ?? $pageId);
    @endphp

    <div style="border-bottom: 2px solid #162B4D; padding-bottom: 5px; margin-bottom: 8px;">
        <h1>KGOLD AUTOMATION TEAM — MONTHLY & CONVERSION KPI REPORT</h1>
        <div class="muted">
            Period: <strong>{{ $from }} to {{ $to }} ({{ $daysCount }} days)</strong>
            · Scope: <strong>{{ $scopeName }}</strong>
            · Prepared by: <strong>{{ $preparedBy }}</strong>
            · Generated: {{ $generatedAt }}
        </div>
    </div>

    <table class="kpi-strip">
        <tr>
            <td>
                <div class="kpi-lbl">Broadcasts w/ Orders</div>
                <div class="kpi-big sky">{{ kpi_num($bcSum['with_orders']) }} / {{ kpi_num($bcSum['total_sent']) }} ({{ kpi_pct($bcSum['hit_rate'], 1) }})</div>
                <div class="kpi-sub">{{ kpi_num($bcSum['total_orders']) }} orders ({{ kpi_num($bcSum['direct_orders']) }} direct + {{ kpi_num($bcSum['assisted_orders']) }} AI) · {{ kpi_peso($bcSum['total_sales']) }}</div>
            </td>
            <td>
                <div class="kpi-lbl">Sequences w/ Orders</div>
                <div class="kpi-big violet">{{ kpi_num($seqSum['with_orders']) }} / {{ kpi_num($seqSum['total_active']) }} ({{ kpi_pct($seqSum['hit_rate'], 1) }})</div>
                <div class="kpi-sub">{{ kpi_num($seqSum['total_orders']) }} orders ({{ kpi_num($seqSum['direct_orders']) }} direct + {{ kpi_num($seqSum['assisted_orders']) }} AI) · {{ kpi_peso($seqSum['total_sales']) }}</div>
            </td>
            <td>
                <div class="kpi-lbl">Botcake AI Closers</div>
                <div class="kpi-big indigo">{{ kpi_num($chSum['ai_orders']) }} ({{ kpi_pct($chSum['ai_share'], 1) }})</div>
                <div class="kpi-sub">{{ kpi_peso($chSum['ai_sales']) }} · {{ kpi_num($chSum['ai_assisted_by_broadcast']) }} BC-woken · {{ kpi_num($chSum['ai_assisted_by_sequence']) }} Seq-woken</div>
            </td>
            <td>
                <div class="kpi-lbl">Verified Store POS Total</div>
                <div class="kpi-big good">{{ kpi_peso($chSum['total_sales']) }} ({{ kpi_num($chSum['total_orders']) }} ord)</div>
                <div class="kpi-sub">AOV {{ $chSum['aov'] ? kpi_peso($chSum['aov']) : '—' }} · Agent: {{ kpi_num($chSum['agent_orders']) }} · Organic: {{ kpi_num($chSum['organic_orders']) }}</div>
            </td>
        </tr>
    </table>

    <h2>1. Product Conversion Breakdown</h2>
    <table>
        <thead>
            <tr>
                <th>Product</th>
                <th class="right">Pages</th>
                <th class="right">BC Sent</th>
                <th class="right">BC w/ Orders</th>
                <th class="right">BC Hit %</th>
                <th class="right">BC Orders</th>
                <th class="right">Seq Active</th>
                <th class="right">Seq w/ Orders</th>
                <th class="right">Seq Orders</th>
                <th class="right">AI Orders</th>
                <th class="right">Total POS Orders</th>
                <th class="right">Total POS Sales</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($reportData['product_rows'] as $i => $pr)
                <tr class="{{ $i % 2 === 1 ? 'alt' : '' }}">
                    <td class="bold">{{ $pr['name'] }}</td>
                    <td class="right">{{ kpi_num($pr['pages_count']) }}</td>
                    <td class="right">{{ kpi_num($pr['bc_sent']) }}</td>
                    <td class="right sky">{{ kpi_num($pr['bc_with_orders']) }}</td>
                    <td class="right">{{ kpi_pct($pr['bc_hit_rate'], 1) }}</td>
                    <td class="right">{{ kpi_num($pr['bc_total_orders']) }}</td>
                    <td class="right">{{ kpi_num($pr['seq_active']) }}</td>
                    <td class="right violet">{{ kpi_num($pr['seq_with_orders']) }}</td>
                    <td class="right">{{ kpi_num($pr['seq_total_orders']) }}</td>
                    <td class="right indigo">{{ kpi_num($pr['ai_orders']) }}</td>
                    <td class="right bold">{{ kpi_num($pr['orders']) }}</td>
                    <td class="right good">{{ kpi_peso($pr['sales']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h2>2. Page-by-Page Conversion Breakdown (Top 25 Pages)</h2>
    <table>
        <thead>
            <tr>
                <th>Page</th>
                <th>Product / Team</th>
                <th class="right">BC w/ Ord / Sent</th>
                <th class="right">BC Ord</th>
                <th class="right">Seq w/ Ord / Act</th>
                <th class="right">Seq Ord</th>
                <th class="right">AI Ord</th>
                <th class="right">Agent/Org</th>
                <th class="right">Total Orders</th>
                <th class="right">POS Sales</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($reportData['page_rows']->take(25) as $i => $pRow)
                <tr class="{{ $i % 2 === 1 ? 'alt' : '' }}">
                    <td class="bold">{{ $pRow['name'] }}</td>
                    <td class="muted">{{ $pRow['product'] }} · {{ $pRow['team'] }}</td>
                    <td class="right">{{ kpi_num($pRow['bc_with_orders']) }} / {{ kpi_num($pRow['bc_sent']) }} ({{ kpi_pct($pRow['bc_hit_rate'], 0) }})</td>
                    <td class="right">{{ kpi_num($pRow['bc_total_orders']) }}</td>
                    <td class="right">{{ kpi_num($pRow['seq_with_orders']) }} / {{ kpi_num($pRow['seq_active']) }}</td>
                    <td class="right">{{ kpi_num($pRow['seq_total_orders']) }}</td>
                    <td class="right indigo">{{ kpi_num($pRow['ai_orders']) }}</td>
                    <td class="right">{{ kpi_num($pRow['agent_orders'] + $pRow['organic_orders']) }}</td>
                    <td class="right bold">{{ kpi_num($pRow['orders']) }}</td>
                    <td class="right good">{{ kpi_peso($pRow['sales']) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($topBroadcasts->isNotEmpty())
        <h2>3. Top Broadcasts (Showing Top {{ $topBroadcasts->count() }})</h2>
        <table>
            <thead>
                <tr>
                    <th>Broadcast Name</th>
                    <th>Page</th>
                    <th>Sent At</th>
                    <th class="right">Delivered</th>
                    <th class="right">Phones</th>
                    <th class="right">Direct Ord</th>
                    <th class="right">AI-Assisted</th>
                    <th class="right">Total Orders</th>
                    <th class="right">Total Sales</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($topBroadcasts as $i => $b)
                    <tr class="{{ $i % 2 === 1 ? 'alt' : '' }}">
                        <td class="bold">{{ $b->name }}</td>
                        <td>{{ $b->page_name }}</td>
                        <td>{{ kpi_time($b->sent_at, 'Y-m-d H:i') }}</td>
                        <td class="right">{{ kpi_num($b->delivered) }} / {{ kpi_num($b->targeted) }}</td>
                        <td class="right">{{ kpi_num($b->phone_count) }}</td>
                        <td class="right">{{ kpi_num($b->orders) }}</td>
                        <td class="right">{{ kpi_num($b->assisted) }}</td>
                        <td class="right bold">{{ kpi_num($b->total_orders) }}</td>
                        <td class="right good">{{ kpi_peso($b->total_sales) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($topSequences->isNotEmpty())
        <h2>4. Top Sequences (Showing Top {{ $topSequences->count() }})</h2>
        <table>
            <thead>
                <tr>
                    <th>Sequence Name</th>
                    <th>Page</th>
                    <th class="right">Steps</th>
                    <th class="right">Subscribers</th>
                    <th class="right">Phones</th>
                    <th class="right">Direct Ord</th>
                    <th class="right">AI-Assisted</th>
                    <th class="right">Total Orders</th>
                    <th class="right">Total Sales</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($topSequences as $i => $s)
                    <tr class="{{ $i % 2 === 1 ? 'alt' : '' }}">
                        <td class="bold">{{ $s->name }}</td>
                        <td>{{ $s->page_name }}</td>
                        <td class="right">{{ $s->published_steps }}</td>
                        <td class="right">{{ kpi_num($s->subscribers) }}</td>
                        <td class="right">{{ kpi_num($s->phone_in_range ?? $s->phone_total) }}</td>
                        <td class="right">{{ kpi_num($s->orders) }}</td>
                        <td class="right">{{ kpi_num($s->assisted) }}</td>
                        <td class="right bold">{{ kpi_num($s->total_orders) }}</td>
                        <td class="right good">{{ kpi_peso($s->total_sales) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
