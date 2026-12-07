@extends('layouts.app', ['title' => 'Monthly & Conversion Report · KGOLD AUTOMATION TEAM KPI'])

@php
    $tz = config('kpi.timezone', 'Asia/Manila');
    $nowLocal = now($tz);
    $todayStr = $nowLocal->toDateString();
    $yestStr = $nowLocal->copy()->subDay()->toDateString();
    $last7From = $nowLocal->copy()->subDays(6)->toDateString();
    $last30From = $nowLocal->copy()->subDays(29)->toDateString();
    $thisMonthFrom = $nowLocal->copy()->startOfMonth()->toDateString();
    $lastMonthFrom = $nowLocal->copy()->subMonthNoOverflow()->startOfMonth()->toDateString();
    $lastMonthTo = $nowLocal->copy()->subMonthNoOverflow()->endOfMonth()->toDateString();

    $bcSum = $reportData['broadcast_summary'];
    $seqSum = $reportData['sequence_summary'];
    $chSum = $reportData['channel_summary'];
    $pageRows = $reportData['page_rows'];
    $productRows = $reportData['product_rows'];
    $teamRows = $reportData['team_rows'];
    $dailyRows = $reportData['daily_rows'];
    $daysCount = $reportData['days'];

    $q = fn (array $extra = []) => array_merge(
        array_filter([
            'product' => $product ?? null,
            'team' => $team ?? null,
            'page' => $pageId,
            'from' => $from,
            'to' => $to,
            'order_filter' => $orderFilter !== 'all' ? $orderFilter : null,
            'tab' => $activeTab !== 'overview' ? $activeTab : null,
        ], fn ($v) => $v !== null && $v !== ''),
        $extra
    );

    $ordersQ = fn (array $extra = []) => array_merge(
        array_filter([
            'product' => $product ?? null,
            'team' => $team ?? null,
            'page' => $pageId,
            'from' => $from,
            'to' => $to,
        ], fn ($v) => $v !== null && $v !== ''),
        $extra
    );

    $rangeUrl = fn (string $f, string $t) => route('reports', array_filter([
        'product' => $product ?? null,
        'team' => $team ?? null,
        'page' => $pageId,
        'from' => $f,
        'to' => $t,
        'order_filter' => $orderFilter !== 'all' ? $orderFilter : null,
        'tab' => $activeTab !== 'overview' ? $activeTab : null,
    ], fn ($v) => $v !== null && $v !== ''));

    $filterUrl = fn (string $flt) => route('reports', array_filter([
        'product' => $product ?? null,
        'team' => $team ?? null,
        'page' => $pageId,
        'from' => $from,
        'to' => $to,
        'order_filter' => $flt !== 'all' ? $flt : null,
        'tab' => $activeTab !== 'overview' ? $activeTab : null,
    ], fn ($v) => $v !== null && $v !== ''));

    $dateBadge = $from === $to
        ? \Illuminate\Support\Carbon::parse($from)->format('M j, Y').' (1 day)'
        : \Illuminate\Support\Carbon::parse($from)->format('M j').' – '.\Illuminate\Support\Carbon::parse($to)->format('M j, Y')." ({$daysCount} days)";

    $authUser = auth()->user();
    $isAdmin = ! $authUser || $authUser->isAdmin();
    $since = $dataSince ? \Illuminate\Support\Carbon::parse($dataSince)->setTimezone($tz)->startOfDay() : null;

    $orderFilterLabels = [
        'all' => 'All Records',
        'with_orders' => 'Has Orders (> 0)',
        'direct' => 'Direct Orders Only',
        'assisted' => 'AI-Assisted Orders',
        'no_orders' => '0 Orders',
    ];

    $srcMeta = [
        'botcake_ai' => ['label' => 'Botcake AI', 'dot' => 'bg-src-ai', 'bar' => 'bg-src-ai'],
        'broadcast' => ['label' => 'Broadcast (Direct)', 'dot' => 'bg-src-broadcast', 'bar' => 'bg-src-broadcast'],
        'sequence' => ['label' => 'Sequence (Direct)', 'dot' => 'bg-src-sequence', 'bar' => 'bg-src-sequence'],
        'agent' => ['label' => 'Agent / Telesales', 'dot' => 'bg-src-agent', 'bar' => 'bg-src-agent'],
        'organic' => ['label' => 'Organic / Unattributed', 'dot' => 'bg-src-organic', 'bar' => 'bg-src-organic'],
        'pending' => ['label' => 'POS Only (Pending)', 'dot' => 'bg-slate-300', 'bar' => 'bg-slate-300'],
    ];
@endphp

@section('content')
    {{-- Page Header & Export Actions --}}
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-lg font-bold tracking-tight text-ink">Monthly & Conversion KPI Report</h1>
                <span class="pill bg-primary-soft text-primary num">{{ $dateBadge }}</span>
                @if ($orderFilter !== 'all')
                    <span class="pill bg-emerald-50 text-good border border-emerald-200/80">
                        Filter: {{ $orderFilterLabels[$orderFilter] ?? $orderFilter }}
                    </span>
                @endif
            </div>
            <p class="text-xs text-muted mt-0.5">
                Analyze how many Broadcasts and Sequences generated POS orders, plus Botcake AI, Agent, Product, Team & Daily breakdowns
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($isAdmin)
                <form method="POST" action="{{ route('reports.sync_range') }}" data-sync-form>
                    @csrf
                    <input type="hidden" name="from" value="{{ $from }}">
                    <input type="hidden" name="page" value="{{ $pageId }}">
                    <button type="submit" class="btn-ghost" title="Backfill Botcake broadcasts, POS orders & Pancake attribution from {{ $from }} to today">
                        <x-icon name="refresh" @class(['size-3.5 text-primary', 'animate-spin' => !empty($syncRunning)])/>
                        <span data-sync-label>{{ !empty($syncRunning) ? 'Syncing…' : 'Backfill Range' }}</span>
                    </button>
                </form>
            @endif

            <a href="{{ route('reports.export', $q(['section' => 'pages'])) }}" class="btn-ghost">
                <x-icon name="download" class="size-3.5 text-muted"/>
                <span>Pages CSV</span>
            </a>
            <a href="{{ route('reports.export', $q(['section' => 'broadcasts'])) }}" class="btn-ghost">
                <x-icon name="download" class="size-3.5 text-src-broadcast"/>
                <span>Broadcasts CSV</span>
            </a>
            <a href="{{ route('reports.export', $q(['section' => 'sequences'])) }}" class="btn-ghost">
                <x-icon name="download" class="size-3.5 text-src-sequence"/>
                <span>Sequences CSV</span>
            </a>
            <a href="{{ route('reports.pdf', $q()) }}" class="btn-primary">
                <x-icon name="printer" class="size-3.5"/>
                <span>Download PDF</span>
            </a>
        </div>
    </div>

    {{-- Historical Sync Coverage Notice --}}
    @if ($since && \Illuminate\Support\Carbon::parse($from, $tz)->lt($since))
        <div class="card !border-amber-200 !bg-amber-50/90 px-4 py-2.5 text-xs text-amber-950 flex flex-wrap items-center justify-between gap-2" role="alert">
            <div class="flex items-center gap-2">
                <x-icon name="alert" class="size-4 text-amber-600 shrink-0"/>
                <span>Earliest POS order currently synced in database is <b>{{ $since->format('M j, Y') }}</b>.{{ $isAdmin ? ' Click "Backfill Range" above to pull older dates from Botcake & POS.' : '' }}</span>
            </div>
        </div>
    @endif

    {{-- Dedicated 1-Month / Period Presets + Month Picker + Order Conversion Filter Bar --}}
    <section class="card p-4 flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
            <span class="text-[11px] font-semibold uppercase tracking-wider text-muted mr-1">Period:</span>
            <x-date-range-picker :from="$from" :to="$to"/>

            {{-- Quick Month Dropdown --}}
            <form method="GET" action="{{ route('reports') }}" class="inline-flex">
                @foreach (['product' => $product ?? null, 'team' => $team ?? null, 'page' => $pageId, 'order_filter' => $orderFilter !== 'all' ? $orderFilter : null, 'tab' => $activeTab !== 'overview' ? $activeTab : null] as $hk => $hv)
                    @if ($hv !== null && $hv !== '')
                        <input type="hidden" name="{{ $hk }}" value="{{ $hv }}">
                    @endif
                @endforeach
                <select name="month" onchange="this.form.requestSubmit()" aria-label="Jump to Month"
                        class="field !min-h-[32px] !text-xs font-medium cursor-pointer {{ $activeMonthKey !== '' ? '!border-primary !bg-primary-soft/40 !text-primary font-semibold' : '' }}">
                    <option value="">Jump to Month…</option>
                    @foreach ($monthOptions as $mo)
                        <option value="{{ $mo['key'] }}" @selected($activeMonthKey === $mo['key'])>{{ $mo['label'] }}</option>
                    @endforeach
                </select>
            </form>
        </div>

        {{-- Order Conversion Filter (Applies to Broadcasts, Sequences & Exports) --}}
        <div class="flex flex-wrap items-center gap-1.5">
            <span class="text-[11px] font-semibold uppercase tracking-wider text-muted mr-1">Conversion Filter:</span>
            @foreach ([
                ['all', 'All'],
                ['with_orders', 'Has Orders ('.kpi_num($bcSum['with_orders']).' BC · '.kpi_num($seqSum['with_orders']).' Seq)'],
                ['direct', 'Direct Orders'],
                ['assisted', 'AI-Assisted'],
                ['no_orders', '0 Orders'],
            ] as [$fKey, $fLbl])
                <a href="{{ $filterUrl($fKey) }}"
                   @class([
                       'px-2.5 py-1 rounded-full text-xs font-semibold border cursor-pointer transition-colors whitespace-nowrap',
                       'bg-primary text-white border-primary' => $orderFilter === $fKey,
                       'bg-white text-muted border-line hover:text-ink' => $orderFilter !== $fKey,
                   ])>{{ $fLbl }}</a>
            @endforeach
        </div>
    </section>

    {{-- 4-Column Executive Conversion KPI Strip --}}
    <section class="card overflow-hidden grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 divide-y sm:divide-y-0 sm:divide-x divide-line">
        {{-- Card 1: Broadcasts With Orders --}}
        <div class="p-5">
            <div class="flex items-center justify-between">
                <span class="text-[10px] font-semibold uppercase tracking-wider text-muted">Broadcasts w/ Orders</span>
                <span class="pill bg-sky-50 text-src-broadcast num">{{ kpi_pct($bcSum['hit_rate'], 1) }} hit rate</span>
            </div>
            <div class="flex items-baseline gap-1.5 mt-1.5">
                <span class="num text-2xl font-bold text-ink">{{ kpi_num($bcSum['with_orders']) }}</span>
                <span class="num text-sm font-medium text-muted">/ {{ kpi_num($bcSum['total_sent']) }} sent</span>
            </div>
            <div class="mt-2.5 h-2 rounded-full bg-slate-100 overflow-hidden">
                <div class="h-full rounded-full bg-src-broadcast" style="width: {{ min(100, ($bcSum['hit_rate'] ?? 0) * 100) }}%"></div>
            </div>
            <div class="text-[11px] text-muted mt-2 num leading-relaxed">
                <b>{{ kpi_num($bcSum['total_orders']) }}</b> orders ({{ kpi_num($bcSum['direct_orders']) }} direct · {{ kpi_num($bcSum['assisted_orders']) }} AI) · <b class="text-good">{{ kpi_peso($bcSum['total_sales']) }}</b>
                <span class="block text-[10px] text-slate-400">{{ kpi_num($bcSum['without_orders']) }} broadcasts w/ 0 orders · {{ kpi_num($bcSum['phones']) }} phone leads</span>
            </div>
        </div>

        {{-- Card 2: Sequences With Orders --}}
        <div class="p-5">
            <div class="flex items-center justify-between">
                <span class="text-[10px] font-semibold uppercase tracking-wider text-muted">Sequences w/ Orders</span>
                <span class="pill bg-violet-50 text-src-sequence num">{{ kpi_pct($seqSum['hit_rate'], 1) }} hit rate</span>
            </div>
            <div class="flex items-baseline gap-1.5 mt-1.5">
                <span class="num text-2xl font-bold text-ink">{{ kpi_num($seqSum['with_orders']) }}</span>
                <span class="num text-sm font-medium text-muted">/ {{ kpi_num($seqSum['total_active']) }} active</span>
            </div>
            <div class="mt-2.5 h-2 rounded-full bg-slate-100 overflow-hidden">
                <div class="h-full rounded-full bg-src-sequence" style="width: {{ min(100, ($seqSum['hit_rate'] ?? 0) * 100) }}%"></div>
            </div>
            <div class="text-[11px] text-muted mt-2 num leading-relaxed">
                <b>{{ kpi_num($seqSum['total_orders']) }}</b> orders ({{ kpi_num($seqSum['direct_orders']) }} direct · {{ kpi_num($seqSum['assisted_orders']) }} AI) · <b class="text-good">{{ kpi_peso($seqSum['total_sales']) }}</b>
                <span class="block text-[10px] text-slate-400">{{ kpi_num($seqSum['without_orders']) }} sequences w/ 0 orders · {{ kpi_num($seqSum['subscribers']) }} subscribers</span>
            </div>
        </div>

        {{-- Card 3: Botcake AI Closers & Automation Assist --}}
        <div class="p-5">
            <div class="flex items-center justify-between">
                <span class="text-[10px] font-semibold uppercase tracking-wider text-muted">Botcake AI Closed</span>
                <span class="pill bg-primary-soft text-primary num">{{ kpi_pct($chSum['ai_share'], 1) }} share</span>
            </div>
            <div class="flex items-baseline gap-2 mt-1.5">
                <span class="num text-2xl font-bold text-primary">{{ kpi_num($chSum['ai_orders']) }}</span>
                <span class="num text-xs font-semibold text-good">{{ kpi_peso($chSum['ai_sales']) }}</span>
            </div>
            <div class="mt-2.5 h-2 rounded-full bg-slate-100 overflow-hidden">
                <div class="h-full rounded-full bg-primary" style="width: {{ min(100, ($chSum['ai_share'] ?? 0) * 100) }}%"></div>
            </div>
            <div class="text-[11px] text-muted mt-2 num leading-relaxed">
                <b>{{ kpi_num($chSum['ai_assisted_by_broadcast']) }}</b> woken by Broadcast · <b>{{ kpi_num($chSum['ai_assisted_by_sequence']) }}</b> by Sequence
                <span class="block text-[10px] text-slate-400">{{ kpi_num($chSum['ai_direct']) }} closed from direct/ad chat · {{ kpi_num($chSum['handoff_orders']) }} human handoffs</span>
            </div>
        </div>

        {{-- Card 4: Verified Store POS Total ("and etc.") --}}
        <div class="p-5">
            <div class="flex items-center justify-between">
                <span class="text-[10px] font-semibold uppercase tracking-wider text-muted">Verified POS Total</span>
                <span class="pill bg-emerald-50 text-good num">AOV {{ $chSum['aov'] ? kpi_peso($chSum['aov']) : '—' }}</span>
            </div>
            <div class="flex items-baseline gap-2 mt-1.5">
                <span class="num text-2xl font-bold text-good">{{ kpi_peso($chSum['total_sales']) }}</span>
                <span class="num text-xs font-semibold text-ink">{{ kpi_num($chSum['total_orders']) }} ord</span>
            </div>
            <div class="mt-2.5 flex h-2 rounded-full overflow-hidden bg-slate-100 gap-0.5">
                @foreach ($chSum['sources'] as $sKey => $sRow)
                    @if ($sRow['orders'] > 0 && $chSum['total_orders'] > 0)
                        <div class="{{ $srcMeta[$sKey]['bar'] ?? 'bg-slate-300' }} rounded-full"
                             style="width: {{ max(3, $sRow['share'] * 100) }}%"></div>
                    @endif
                @endforeach
            </div>
            <div class="text-[11px] text-muted mt-2 num leading-relaxed">
                Agent/Tele: <b>{{ kpi_num($chSum['agent_orders']) }}</b> ({{ kpi_num($chSum['telesales_orders']) }} tele) · Organic: <b>{{ kpi_num($chSum['organic_orders']) }}</b>
                <span class="block text-[10px] text-slate-400">{{ kpi_num($chSum['canceled']) }} canceled/excluded orders across {{ $daysCount }} day(s)</span>
            </div>
        </div>
    </section>

    {{-- Split Analytics Card: Daily Velocity Chart + Channel & Delivery Health Breakdown --}}
    <div class="card overflow-hidden grid lg:grid-cols-12 divide-y lg:divide-y-0 lg:divide-x divide-line">
        <div class="lg:col-span-8 p-6 flex flex-col">
            <div class="flex items-center justify-between gap-3 mb-3">
                <div>
                    <h2 class="text-[15px] font-semibold tracking-tight text-ink">Period Revenue & Source Velocity</h2>
                    <p class="text-[11px] text-muted">{{ $reportData['chart']['subtitle'] }} · toggle series below</p>
                </div>
                <div class="flex items-center gap-1 rounded-xl border border-line p-0.5 bg-slate-50/70">
                    <button type="button" data-chart-toggle="bar" aria-label="Stacked bar chart"
                            class="p-1.5 rounded-lg cursor-pointer transition-colors bg-primary-soft text-primary">
                        <x-icon name="chart" class="size-3.5"/>
                    </button>
                    <button type="button" data-chart-toggle="line" aria-label="Line chart"
                            class="p-1.5 rounded-lg cursor-pointer transition-colors text-muted hover:text-ink">
                        <x-icon name="line-chart" class="size-3.5"/>
                    </button>
                </div>
            </div>

            <div class="h-[240px] relative flex-1">
                <canvas id="trend-chart" data-trend='@json($reportData['chart'])' data-chart-mode="bar" aria-label="Period revenue and orders chart" role="img"></canvas>
            </div>

            <div class="flex flex-wrap items-center gap-4 pt-3 mt-2 border-t border-line/60 text-xs select-none">
                @foreach ([
                    ['revenue', 'POS Revenue', 'bg-good'],
                    ['botcake_ai', 'Botcake AI', 'bg-src-ai'],
                    ['broadcast', 'Broadcast', 'bg-src-broadcast'],
                    ['sequence', 'Sequence', 'bg-src-sequence'],
                    ['agent', 'Agent', 'bg-src-agent'],
                    ['organic', 'Organic', 'bg-src-organic'],
                ] as [$sKey, $sLabel, $sBg])
                    <button type="button" data-series-toggle="{{ $sKey }}" aria-pressed="true"
                            class="inline-flex items-center gap-1.5 py-0.5 cursor-pointer text-ink font-medium transition-all duration-150 hover:opacity-80">
                        <span data-check-box class="size-4 rounded-[5px] {{ $sBg }} text-white grid place-items-center transition-colors duration-150">
                            <x-icon name="check" class="size-2.5 transition-opacity duration-150"/>
                        </span>
                        <span>{{ $sLabel }}</span>
                    </button>
                @endforeach
            </div>
        </div>

        <div class="lg:col-span-4 p-6 flex flex-col justify-between space-y-5">
            <div>
                <div class="flex items-center justify-between mb-3">
                    <h3 class="text-[14px] font-semibold text-ink">Attribution Breakdown (1 Order = 1 Source)</h3>
                    <a href="{{ route('orders', $ordersQ(['valid' => 1])) }}" class="text-xs font-medium text-primary hover:underline">Ledger →</a>
                </div>
                <ul class="space-y-2 text-xs">
                    @foreach ($chSum['sources'] as $sKey => $sRow)
                        <li>
                            <a href="{{ route('orders', $ordersQ(['source_type' => $sKey, 'valid' => 1])) }}"
                               class="flex items-center gap-2 hover:text-primary cursor-pointer group">
                                <span class="size-2 rounded-full shrink-0 {{ $srcMeta[$sKey]['dot'] ?? 'bg-slate-300' }}"></span>
                                <span class="text-muted group-hover:text-primary truncate">{{ $srcMeta[$sKey]['label'] ?? $sRow['label'] }}</span>
                                <span class="flex-1 border-b border-dotted border-slate-200 translate-y-[-2px]"></span>
                                <span class="num text-muted">{{ kpi_num($sRow['orders']) }} ord</span>
                                <span class="num font-semibold text-ink w-20 text-right">{{ kpi_peso($sRow['sales']) }}</span>
                                <span class="num text-muted w-9 text-right">{{ kpi_pct($sRow['share'], 0) }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>

            <div class="pt-4 border-t border-line">
                <div class="text-[11px] font-semibold uppercase tracking-wider text-muted mb-2.5">Broadcast Delivery & Funnel Health</div>
                <div class="grid grid-cols-2 gap-2.5 text-xs">
                    <div class="rounded-xl bg-slate-50 p-3">
                        <div class="text-[10px] text-muted uppercase">Delivered / Targeted</div>
                        <div class="num font-bold text-ink mt-0.5">{{ kpi_pct($bcSum['delivery_rate'], 1) }}</div>
                        <div class="num text-[10px] text-muted">{{ kpi_num($bcSum['delivered']) }} / {{ kpi_num($bcSum['targeted']) }}</div>
                    </div>
                    <div class="rounded-xl bg-slate-50 p-3">
                        <div class="text-[10px] text-muted uppercase">Avg Orders / Winner BC</div>
                        <div class="num font-bold text-src-broadcast mt-0.5">{{ $bcSum['avg_orders_per_converting'] !== null ? number_format($bcSum['avg_orders_per_converting'], 1) : '—' }}</div>
                        <div class="num text-[10px] text-muted">CVR {{ kpi_pct($bcSum['cvr'], 2) }} of delivered</div>
                    </div>
                    <div class="rounded-xl bg-red-50/50 p-3">
                        <div class="text-[10px] text-bad uppercase font-semibold">Failed / Not Delivered</div>
                        <div class="num font-bold text-bad mt-0.5">{{ kpi_num($bcSum['failed']) }}</div>
                        <div class="num text-[10px] text-muted">#613: {{ kpi_num($bcSum['api_limit']) }} · #551: {{ kpi_num($bcSum['blocked']) }}</div>
                    </div>
                    <div class="rounded-xl bg-primary-soft/50 p-3">
                        <div class="text-[10px] text-primary uppercase font-semibold">Phone Leads Left</div>
                        <div class="num font-bold text-primary mt-0.5">{{ kpi_num($bcSum['phones']) }}</div>
                        <div class="num text-[10px] text-muted">Lead rate {{ kpi_pct($bcSum['lead_rate'], 2) }}</div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Interactive 4-Tab Report Workspace --}}
    <div id="report-tabs-workspace" class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line pb-2">
            <div class="flex flex-wrap items-center gap-1.5">
                @foreach ([
                    ['overview', 'Pages, Products & Teams ('.$pageRows->count().')', 'layers'],
                    ['broadcasts', 'Broadcasts ('.kpi_num($totalFilteredBroadcasts).')', 'megaphone'],
                    ['sequences', 'Sequences ('.kpi_num($filteredSequences->count()).')', 'workflow'],
                    ['daily', 'Daily Breakdown ('.count($dailyRows).'d)', 'calendar'],
                ] as [$tKey, $tLbl, $tIcon])
                    <button type="button" data-report-tab="{{ $tKey }}"
                            @class([
                                'inline-flex items-center gap-2 px-3.5 py-2 rounded-xl text-xs cursor-pointer transition-all duration-150',
                                'bg-primary text-white font-semibold shadow-2xs' => $activeTab === $tKey,
                                'bg-white border border-line text-muted hover:text-ink font-medium' => $activeTab !== $tKey,
                            ])>
                        <x-icon :name="$tIcon" class="size-3.5"/>
                        <span>{{ $tLbl }}</span>
                    </button>
                @endforeach
            </div>
        </div>

        {{-- ================= TAB 1: OVERVIEW (PRODUCTS, TEAMS & PAGES) ================= --}}
        <div data-report-pane="overview" class="space-y-5 {{ $activeTab !== 'overview' ? 'hidden' : '' }}">
            {{-- Product & Team Side-by-Side Rollups --}}
            <div class="grid lg:grid-cols-2 gap-5">
                {{-- Product Rollup --}}
                <section class="card overflow-hidden">
                    <div class="card-head">
                        <div>
                            <h2 class="card-title">By Product ({{ $productRows->count() }})</h2>
                            <p class="card-sub">Broadcast & Sequence conversion hit rates grouped by product</p>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table data-sortable class="tbl">
                            <thead>
                                <tr>
                                    <th data-sort="text">Product ↕</th>
                                    <th data-sort="num">BC w/ Ord ↕</th>
                                    <th data-sort="num">Seq w/ Ord ↕</th>
                                    <th data-sort="num">AI Ord ↕</th>
                                    <th data-sort="num">POS Orders ↕</th>
                                    <th data-sort="num">POS Sales ↕</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($productRows as $pr)
                                    <tr data-sort-row>
                                        <td data-val="{{ $pr['name'] }}">
                                            <a href="{{ route('reports', $q(['product' => $pr['name'], 'page' => 'all'])) }}" class="font-semibold text-ink hover:text-primary">
                                                {{ $pr['name'] }}
                                            </a>
                                            <div class="text-[11px] text-muted num">{{ $pr['pages_count'] }} page(s) · {{ kpi_num($pr['bc_phones']) }} phones</div>
                                        </td>
                                        <td data-val="{{ $pr['bc_with_orders'] }}">
                                            <span class="font-semibold text-src-broadcast">{{ kpi_num($pr['bc_with_orders']) }}</span>
                                            <span class="text-muted text-[11px]">/ {{ kpi_num($pr['bc_sent']) }}</span>
                                            <div class="text-[10px] text-muted">{{ kpi_pct($pr['bc_hit_rate'], 0) }} · {{ kpi_num($pr['bc_total_orders']) }} ord</div>
                                        </td>
                                        <td data-val="{{ $pr['seq_with_orders'] }}">
                                            <span class="font-semibold text-src-sequence">{{ kpi_num($pr['seq_with_orders']) }}</span>
                                            <span class="text-muted text-[11px]">/ {{ kpi_num($pr['seq_active']) }}</span>
                                            <div class="text-[10px] text-muted">{{ kpi_pct($pr['seq_hit_rate'], 0) }} · {{ kpi_num($pr['seq_total_orders']) }} ord</div>
                                        </td>
                                        <td data-val="{{ $pr['ai_orders'] }}" class="font-semibold text-primary">{{ kpi_num($pr['ai_orders']) }}</td>
                                        <td data-val="{{ $pr['orders'] }}" class="font-bold text-ink">{{ kpi_num($pr['orders']) }}</td>
                                        <td data-val="{{ $pr['sales'] }}" class="font-bold text-good">{{ kpi_peso($pr['sales']) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="6" class="!text-center py-8 text-muted">No product data in this range.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>

                {{-- Team / Assignee Rollup --}}
                <section class="card overflow-hidden">
                    <div class="card-head">
                        <div>
                            <h2 class="card-title">By Team / Assignee ({{ $teamRows->count() }})</h2>
                            <p class="card-sub">Broadcasts & Sequences with orders per assigned page owner</p>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table data-sortable class="tbl">
                            <thead>
                                <tr>
                                    <th data-sort="text">Team / Member ↕</th>
                                    <th data-sort="num">BC w/ Ord ↕</th>
                                    <th data-sort="num">Seq w/ Ord ↕</th>
                                    <th data-sort="num">AI Ord ↕</th>
                                    <th data-sort="num">POS Orders ↕</th>
                                    <th data-sort="num">POS Sales ↕</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($teamRows as $tr)
                                    <tr data-sort-row>
                                        <td data-val="{{ $tr['name'] }}">
                                            <div class="font-semibold text-ink">{{ $tr['name'] }}</div>
                                            <div class="text-[11px] text-muted num">{{ $tr['pages_count'] }} page(s) · AOV {{ $tr['aov'] ? kpi_peso($tr['aov']) : '—' }}</div>
                                        </td>
                                        <td data-val="{{ $tr['bc_with_orders'] }}">
                                            <span class="font-semibold text-src-broadcast">{{ kpi_num($tr['bc_with_orders']) }}</span>
                                            <span class="text-muted text-[11px]">/ {{ kpi_num($tr['bc_sent']) }}</span>
                                            <div class="text-[10px] text-muted">{{ kpi_pct($tr['bc_hit_rate'], 0) }} · {{ kpi_num($tr['bc_total_orders']) }} ord</div>
                                        </td>
                                        <td data-val="{{ $tr['seq_with_orders'] }}">
                                            <span class="font-semibold text-src-sequence">{{ kpi_num($tr['seq_with_orders']) }}</span>
                                            <span class="text-muted text-[11px]">/ {{ kpi_num($tr['seq_active']) }}</span>
                                            <div class="text-[10px] text-muted">{{ kpi_pct($tr['seq_hit_rate'], 0) }} · {{ kpi_num($tr['seq_total_orders']) }} ord</div>
                                        </td>
                                        <td data-val="{{ $tr['ai_orders'] }}" class="font-semibold text-primary">{{ kpi_num($tr['ai_orders']) }}</td>
                                        <td data-val="{{ $tr['orders'] }}" class="font-bold text-ink">{{ kpi_num($tr['orders']) }}</td>
                                        <td data-val="{{ $tr['sales'] }}" class="font-bold text-good">{{ kpi_peso($tr['sales']) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="6" class="!text-center py-8 text-muted">No team data in this range.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>

            {{-- Full Per-Page Conversion Rollup Table --}}
            <section class="card overflow-hidden">
                <div class="card-head">
                    <div>
                        <h2 class="card-title">Page-by-Page Conversion Breakdown ({{ $pageRows->count() }})</h2>
                        <p class="card-sub">Every active page's Broadcasts w/ Orders, Sequences w/ Orders, Botcake AI, Agent, and Verified POS Sales</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <div class="relative">
                            <x-icon name="search" class="size-3.5 text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none"/>
                            <input type="search" data-table-search="rep-pages-tbl" placeholder="Search page, product, team…" aria-label="Search pages" class="search-field w-56">
                        </div>
                        <a href="{{ route('reports.export', $q(['section' => 'pages'])) }}" class="btn-ghost">
                            <x-icon name="download" class="size-3.5"/> CSV
                        </a>
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table id="rep-pages-tbl" data-sortable class="tbl">
                        <thead>
                            <tr>
                                <th data-sort="text">Page ↕</th>
                                <th data-sort="num">BC Sent ↕</th>
                                <th data-sort="num">BC w/ Orders ↕</th>
                                <th data-sort="num">BC Orders ↕</th>
                                <th data-sort="num">Seq Active ↕</th>
                                <th data-sort="num">Seq w/ Orders ↕</th>
                                <th data-sort="num">Seq Orders ↕</th>
                                <th data-sort="num">AI Orders ↕</th>
                                <th data-sort="num">Agent / Org ↕</th>
                                <th data-sort="num">Total Orders ↕</th>
                                <th data-sort="num">POS Sales ↕</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($pageRows as $pRow)
                                <tr data-sort-row data-search-item
                                    data-search="{{ strtolower($pRow['name'].' '.$pRow['fb_page_id'].' '.$pRow['product'].' '.$pRow['team']) }}">
                                    <td class="max-w-64" data-val="{{ $pRow['name'] }}">
                                        <a href="{{ route('reports', $q(['page' => $pRow['fb_page_id']])) }}" class="flex items-center gap-2.5 group">
                                            <x-page-avatar :id="$pRow['fb_page_id']" :name="$pRow['name']" size="size-7 !rounded-lg !text-[9px]"/>
                                            <div class="min-w-0">
                                                <div class="font-semibold text-ink group-hover:text-primary truncate" title="{{ $pRow['name'] }}">{{ $pRow['name'] }}</div>
                                                <div class="text-[10px] text-muted truncate">{{ $pRow['product'] }} · {{ $pRow['team'] }}</div>
                                            </div>
                                        </a>
                                    </td>
                                    <td data-val="{{ $pRow['bc_sent'] }}">{{ kpi_num($pRow['bc_sent']) }}</td>
                                    <td data-val="{{ $pRow['bc_with_orders'] }}">
                                        @if ($pRow['bc_with_orders'] > 0)
                                            <span class="pill bg-sky-50 text-src-broadcast num">{{ kpi_num($pRow['bc_with_orders']) }} ({{ kpi_pct($pRow['bc_hit_rate'], 0) }})</span>
                                        @else
                                            <span class="text-slate-400">0</span>
                                        @endif
                                    </td>
                                    <td data-val="{{ $pRow['bc_total_orders'] }}">
                                        @if ($pRow['bc_total_orders'] > 0)
                                            <span class="font-semibold text-ink">{{ kpi_num($pRow['bc_total_orders']) }}</span>
                                            <div class="text-[10px] text-muted">{{ kpi_peso($pRow['bc_total_sales']) }}</div>
                                        @else
                                            <span class="text-slate-400">0</span>
                                        @endif
                                    </td>
                                    <td data-val="{{ $pRow['seq_active'] }}">{{ kpi_num($pRow['seq_active']) }}</td>
                                    <td data-val="{{ $pRow['seq_with_orders'] }}">
                                        @if ($pRow['seq_with_orders'] > 0)
                                            <span class="pill bg-violet-50 text-src-sequence num">{{ kpi_num($pRow['seq_with_orders']) }} ({{ kpi_pct($pRow['seq_hit_rate'], 0) }})</span>
                                        @else
                                            <span class="text-slate-400">0</span>
                                        @endif
                                    </td>
                                    <td data-val="{{ $pRow['seq_total_orders'] }}">
                                        @if ($pRow['seq_total_orders'] > 0)
                                            <span class="font-semibold text-ink">{{ kpi_num($pRow['seq_total_orders']) }}</span>
                                            <div class="text-[10px] text-muted">{{ kpi_peso($pRow['seq_total_sales']) }}</div>
                                        @else
                                            <span class="text-slate-400">0</span>
                                        @endif
                                    </td>
                                    <td data-val="{{ $pRow['ai_orders'] }}">
                                        <span class="{{ $pRow['ai_orders'] > 0 ? 'font-semibold text-primary' : 'text-slate-400' }}">{{ kpi_num($pRow['ai_orders']) }}</span>
                                    </td>
                                    <td data-val="{{ $pRow['agent_orders'] + $pRow['organic_orders'] }}" class="text-muted">
                                        {{ kpi_num($pRow['agent_orders'] + $pRow['organic_orders']) }}
                                    </td>
                                    <td data-val="{{ $pRow['orders'] }}">
                                        <a href="{{ route('orders', $ordersQ(['page' => $pRow['fb_page_id'], 'valid' => 1])) }}" class="link-num font-bold">
                                            {{ kpi_num($pRow['orders']) }}
                                        </a>
                                    </td>
                                    <td data-val="{{ $pRow['sales'] }}" class="font-bold text-good">
                                        {{ $pRow['sales'] > 0 ? kpi_peso($pRow['sales']) : '—' }}
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="11" class="!text-center py-10 text-muted">No pages match the selected filter.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <x-table-pager target="rep-pages-tbl" :perPage="15"/>
            </section>
        </div>

        {{-- ================= TAB 2: BROADCASTS CONVERSION REPORT ================= --}}
        <div data-report-pane="broadcasts" class="space-y-5 {{ $activeTab !== 'broadcasts' ? 'hidden' : '' }}">
            {{-- Segment Conversion Rollup --}}
            @if ($bcSum['segments']->isNotEmpty())
                <section class="card overflow-hidden">
                    <div class="card-head">
                        <div>
                            <h2 class="card-title">Broadcast Segments Conversion Summary</h2>
                            <p class="card-sub">Which broadcast campaign segments convert into POS orders most frequently</p>
                        </div>
                    </div>
                    <div class="overflow-x-auto">
                        <table data-sortable class="tbl">
                            <thead>
                                <tr>
                                    <th data-sort="text">Segment ↕</th>
                                    <th data-sort="num">Sends ↕</th>
                                    <th data-sort="num">With Orders ↕</th>
                                    <th data-sort="num">0 Orders ↕</th>
                                    <th data-sort="num">Hit Rate ↕</th>
                                    <th data-sort="num">Delivered ↕</th>
                                    <th data-sort="num">Phones ↕</th>
                                    <th data-sort="num">Direct Ord ↕</th>
                                    <th data-sort="num">AI-Assisted ↕</th>
                                    <th data-sort="num">Total Orders ↕</th>
                                    <th data-sort="num">Total Sales ↕</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($bcSum['segments'] as $seg)
                                    <tr data-sort-row>
                                        <td data-val="{{ $seg['name'] }}" class="font-semibold text-ink">{{ $seg['name'] }}</td>
                                        <td data-val="{{ $seg['sent'] }}">{{ kpi_num($seg['sent']) }}</td>
                                        <td data-val="{{ $seg['with_orders'] }}" class="font-bold text-src-broadcast">{{ kpi_num($seg['with_orders']) }}</td>
                                        <td data-val="{{ $seg['without_orders'] }}" class="text-muted">{{ kpi_num($seg['without_orders']) }}</td>
                                        <td data-val="{{ $seg['hit_rate'] ?? 0 }}">
                                            <span class="pill {{ ($seg['with_orders'] ?? 0) > 0 ? 'bg-sky-50 text-src-broadcast' : 'bg-slate-100 text-muted' }} num">
                                                {{ kpi_pct($seg['hit_rate'], 1) }}
                                            </span>
                                        </td>
                                        <td data-val="{{ $seg['delivered'] }}">{{ kpi_num($seg['delivered']) }} <span class="text-[10px] text-muted">({{ kpi_pct($seg['delivery_rate'], 0) }})</span></td>
                                        <td data-val="{{ $seg['phones'] }}" class="text-primary font-medium">{{ kpi_num($seg['phones']) }}</td>
                                        <td data-val="{{ $seg['direct_orders'] }}">{{ kpi_num($seg['direct_orders']) }}</td>
                                        <td data-val="{{ $seg['assisted_orders'] }}">{{ kpi_num($seg['assisted_orders']) }}</td>
                                        <td data-val="{{ $seg['total_orders'] }}" class="font-bold text-ink">{{ kpi_num($seg['total_orders']) }}</td>
                                        <td data-val="{{ $seg['total_sales'] }}" class="font-bold text-good">{{ $seg['total_sales'] > 0 ? kpi_peso($seg['total_sales']) : '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif

            {{-- Detailed Broadcasts Table --}}
            <section class="card overflow-hidden">
                <div class="card-head">
                    <div>
                        <h2 class="card-title">
                            Broadcasts ({{ kpi_num($totalFilteredBroadcasts) }})
                            <span class="pill bg-sky-50 text-src-broadcast num">{{ kpi_num($bcSum['with_orders']) }} / {{ kpi_num($bcSum['total_sent']) }} converted</span>
                        </h2>
                        <p class="card-sub">
                            Ranked by highest POS orders · filter "{{ $orderFilterLabels[$orderFilter] ?? 'All' }}" active
                            @if ($broadcastsTruncated)
                                · showing top {{ kpi_num($filteredBroadcasts->count()) }} rows in browser (export CSV for all {{ kpi_num($totalFilteredBroadcasts) }})
                            @endif
                        </p>
                    </div>
                    <div class="flex items-center gap-2">
                        <div class="relative">
                            <x-icon name="search" class="size-3.5 text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none"/>
                            <input type="search" data-table-search="rep-bc-tbl" placeholder="Search broadcast, page, product…" aria-label="Search broadcasts" class="search-field w-56">
                        </div>
                        <a href="{{ route('reports.export', $q(['section' => 'broadcasts'])) }}" class="btn-ghost">
                            <x-icon name="download" class="size-3.5"/> Export CSV
                        </a>
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table id="rep-bc-tbl" data-sortable class="tbl">
                        <thead>
                            <tr>
                                <th data-sort="text">Broadcast & Page ↕</th>
                                <th data-sort="num">Sent At ↕</th>
                                <th data-sort="num">Delivered ↕</th>
                                <th data-sort="num">Phones ↕</th>
                                <th data-sort="num">Status ↕</th>
                                <th data-sort="num">Direct Ord ↕</th>
                                <th data-sort="num">AI-Assisted ↕</th>
                                <th data-sort="num">Total Orders ↕</th>
                                <th data-sort="num">Total Sales ↕</th>
                                <th data-sort="num">CVR ↕</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($filteredBroadcasts as $b)
                                <tr data-sort-row data-search-item
                                    data-search="{{ strtolower($b->name.' '.$b->page_name.' '.($b->product ?? '').' '.($b->team ?? '').' '.$b->segment) }}">
                                    <td class="max-w-72" data-val="{{ $b->name }}">
                                        <div class="font-semibold text-ink truncate" title="{{ $b->name }}">{{ $b->name }}</div>
                                        <div class="text-[11px] text-muted flex flex-wrap items-center gap-1.5 mt-0.5">
                                            <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-md bg-primary-soft text-primary font-medium">
                                                <x-page-avatar :id="$b->page_id" :name="$b->page_name" size="size-3.5 !rounded-full !text-[8px]"/>
                                                {{ $b->page_name }}
                                            </span>
                                            @if ($b->product)
                                                <span>· {{ $b->product }}</span>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="whitespace-nowrap text-xs text-muted" data-val="{{ $b->sent_at?->timestamp ?? 0 }}">{{ kpi_time($b->sent_at, 'M j, Y g:i A') }}</td>
                                    <td data-val="{{ $b->delivered }}">
                                        <span class="font-medium">{{ kpi_num($b->delivered) }}</span>
                                        <span class="text-[10px] text-muted">/ {{ kpi_num($b->targeted) }} ({{ kpi_pct($b->success_rate, 0) }})</span>
                                    </td>
                                    <td data-val="{{ $b->phone_count }}" class="{{ $b->phone_count > 0 ? 'font-bold text-primary' : 'text-slate-400' }}">
                                        {{ kpi_num($b->phone_count) }}
                                    </td>
                                    <td data-val="{{ $b->total_orders > 0 ? 1 : 0 }}">
                                        @if ($b->total_orders > 0)
                                            <span class="pill bg-emerald-50 text-good">Converted</span>
                                        @else
                                            <span class="pill bg-slate-100 text-muted">0 Orders</span>
                                        @endif
                                    </td>
                                    <td data-val="{{ $b->orders }}">
                                        @if ($b->orders > 0)
                                            <a class="link-num font-bold" href="{{ route('orders', $ordersQ(['source_type' => 'broadcast', 'source_id' => $b->id])) }}">{{ kpi_num($b->orders) }}</a>
                                        @else
                                            <span class="text-slate-400">0</span>
                                        @endif
                                    </td>
                                    <td data-val="{{ $b->assisted }}">
                                        @if ($b->assisted > 0)
                                            <a class="pill bg-primary-soft text-primary num hover:underline" href="{{ route('orders', $ordersQ(['source_type' => 'broadcast', 'source_id' => $b->id, 'assisted' => 1])) }}">+{{ kpi_num($b->assisted) }} AI</a>
                                        @else
                                            <span class="text-slate-400">0</span>
                                        @endif
                                    </td>
                                    <td data-val="{{ $b->total_orders }}" class="font-bold {{ $b->total_orders > 0 ? 'text-ink' : 'text-slate-400' }}">
                                        {{ kpi_num($b->total_orders) }}
                                    </td>
                                    <td data-val="{{ $b->total_sales }}" class="font-bold {{ $b->total_sales > 0 ? 'text-good' : 'text-slate-400 font-normal' }}">
                                        {{ $b->total_sales > 0 ? kpi_peso($b->total_sales) : '—' }}
                                    </td>
                                    <td data-val="{{ $b->cvr ?? 0 }}" class="text-xs text-muted">{{ kpi_pct($b->cvr, 2) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="10" class="!text-center py-10 text-muted">No broadcasts match the selected period and conversion filter.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <x-table-pager target="rep-bc-tbl" :perPage="15"/>
            </section>
        </div>

        {{-- ================= TAB 3: SEQUENCES CONVERSION REPORT ================= --}}
        <div data-report-pane="sequences" class="space-y-5 {{ $activeTab !== 'sequences' ? 'hidden' : '' }}">
            <section class="card overflow-hidden">
                <div class="card-head">
                    <div>
                        <h2 class="card-title">
                            Sequences ({{ kpi_num($filteredSequences->count()) }})
                            <span class="pill bg-violet-50 text-src-sequence num">{{ kpi_num($seqSum['with_orders']) }} / {{ kpi_num($seqSum['total_active']) }} converted</span>
                        </h2>
                        <p class="card-sub">Active sequences ranked by POS orders generated in the selected period ({{ $orderFilterLabels[$orderFilter] ?? 'All' }})</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <div class="relative">
                            <x-icon name="search" class="size-3.5 text-slate-400 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none"/>
                            <input type="search" data-table-search="rep-seq-tbl" placeholder="Search sequence, page, product…" aria-label="Search sequences" class="search-field w-56">
                        </div>
                        <a href="{{ route('reports.export', $q(['section' => 'sequences'])) }}" class="btn-ghost">
                            <x-icon name="download" class="size-3.5"/> Export CSV
                        </a>
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table id="rep-seq-tbl" data-sortable class="tbl">
                        <thead>
                            <tr>
                                <th data-sort="text">Sequence & Page ↕</th>
                                <th data-sort="num">Subscribers ↕</th>
                                <th data-sort="num">Completion ↕</th>
                                <th data-sort="num">Phones (Range / All) ↕</th>
                                <th data-sort="num">Status ↕</th>
                                <th data-sort="num">Direct Ord ↕</th>
                                <th data-sort="num">AI-Assisted ↕</th>
                                <th data-sort="num">Total Orders ↕</th>
                                <th data-sort="num">Total Sales ↕</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($filteredSequences as $s)
                                <tr data-sort-row data-search-item
                                    data-search="{{ strtolower($s->name.' '.$s->page_name.' '.($s->product ?? '').' '.($s->team ?? '')) }}">
                                    <td class="max-w-72" data-val="{{ $s->name }}">
                                        <div class="font-semibold text-ink truncate" title="{{ $s->name }}">{{ $s->name }}</div>
                                        <div class="text-[11px] text-muted flex flex-wrap items-center gap-1.5 mt-0.5">
                                            <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-md bg-primary-soft text-primary font-medium">
                                                <x-page-avatar :id="$s->page_id" :name="$s->page_name" size="size-3.5 !rounded-full !text-[8px]"/>
                                                {{ $s->page_name }}
                                            </span>
                                            <span>· {{ $s->published_steps }} steps</span>
                                        </div>
                                    </td>
                                    <td data-val="{{ $s->subscribers }}">{{ kpi_num($s->subscribers) }}</td>
                                    <td data-val="{{ $s->completion_rate ?? 0 }}">{{ kpi_pct($s->completion_rate, 0) }}</td>
                                    <td data-val="{{ $s->phone_in_range ?? $s->phone_total }}">
                                        <span class="font-semibold text-src-sequence">{{ $s->phone_in_range !== null ? kpi_num($s->phone_in_range) : '—' }}</span>
                                        <span class="text-[10px] text-muted">/ {{ kpi_num($s->phone_total) }}</span>
                                    </td>
                                    <td data-val="{{ $s->total_orders > 0 ? 1 : 0 }}">
                                        @if ($s->total_orders > 0)
                                            <span class="pill bg-emerald-50 text-good">Converted</span>
                                        @else
                                            <span class="pill bg-slate-100 text-muted">0 Orders</span>
                                        @endif
                                    </td>
                                    <td data-val="{{ $s->orders }}">
                                        @if ($s->orders > 0)
                                            <a class="link-num font-bold" href="{{ route('orders', $ordersQ(['source_type' => 'sequence', 'source_id' => $s->id])) }}">{{ kpi_num($s->orders) }}</a>
                                        @else
                                            <span class="text-slate-400">0</span>
                                        @endif
                                    </td>
                                    <td data-val="{{ $s->assisted }}">
                                        @if ($s->assisted > 0)
                                            <a class="pill bg-primary-soft text-primary num hover:underline" href="{{ route('orders', $ordersQ(['source_type' => 'sequence', 'source_id' => $s->id, 'assisted' => 1])) }}">+{{ kpi_num($s->assisted) }} AI</a>
                                        @else
                                            <span class="text-slate-400">0</span>
                                        @endif
                                    </td>
                                    <td data-val="{{ $s->total_orders }}" class="font-bold {{ $s->total_orders > 0 ? 'text-ink' : 'text-slate-400' }}">
                                        {{ kpi_num($s->total_orders) }}
                                    </td>
                                    <td data-val="{{ $s->total_sales }}" class="font-bold {{ $s->total_sales > 0 ? 'text-good' : 'text-slate-400 font-normal' }}">
                                        {{ $s->total_sales > 0 ? kpi_peso($s->total_sales) : '—' }}
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="9" class="!text-center py-10 text-muted">No sequences match the selected filter.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <x-table-pager target="rep-seq-tbl" :perPage="15"/>
            </section>
        </div>

        {{-- ================= TAB 4: DAILY BREAKDOWN TABLE ================= --}}
        <div data-report-pane="daily" class="space-y-5 {{ $activeTab !== 'daily' ? 'hidden' : '' }}">
            <section class="card overflow-hidden">
                <div class="card-head">
                    <div>
                        <h2 class="card-title">Day-by-Day Performance ({{ count($dailyRows) }} Days)</h2>
                        <p class="card-sub">Daily broadcasts sent, broadcasts w/ orders, and verified POS orders by source</p>
                    </div>
                    <a href="{{ route('reports.export', $q(['section' => 'daily'])) }}" class="btn-ghost">
                        <x-icon name="download" class="size-3.5"/> Export Daily CSV
                    </a>
                </div>

                <div class="overflow-x-auto">
                    <table id="rep-daily-tbl" data-sortable class="tbl">
                        <thead>
                            <tr>
                                <th data-sort="text">Date ↕</th>
                                <th data-sort="num">BC Sent ↕</th>
                                <th data-sort="num">BC w/ Orders ↕</th>
                                <th data-sort="num">BC Delivered ↕</th>
                                <th data-sort="num">BC Phones ↕</th>
                                <th data-sort="num">BC Orders ↕</th>
                                <th data-sort="num">Seq Orders ↕</th>
                                <th data-sort="num">AI Orders ↕</th>
                                <th data-sort="num">Agent ↕</th>
                                <th data-sort="num">Organic ↕</th>
                                <th data-sort="num">Total Orders ↕</th>
                                <th data-sort="num">POS Sales ↕</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($dailyRows as $dr)
                                <tr data-sort-row data-search-item data-search="{{ strtolower($dr['date'].' '.$dr['label'].' '.$dr['day']) }}">
                                    <td data-val="{{ $dr['date'] }}">
                                        <a href="{{ route('dashboard', $ordersQ(['from' => $dr['date'], 'to' => $dr['date']])) }}" class="font-semibold text-ink hover:text-primary">
                                            {{ $dr['label'] }}
                                        </a>
                                        <span class="text-[11px] text-muted ml-1">{{ $dr['day'] }}</span>
                                    </td>
                                    <td data-val="{{ $dr['bc_sent'] }}">{{ kpi_num($dr['bc_sent']) }}</td>
                                    <td data-val="{{ $dr['bc_with_orders'] }}">
                                        @if ($dr['bc_with_orders'] > 0)
                                            <span class="pill bg-sky-50 text-src-broadcast num">{{ kpi_num($dr['bc_with_orders']) }} ({{ kpi_pct($dr['bc_hit_rate'], 0) }})</span>
                                        @else
                                            <span class="text-slate-400">0</span>
                                        @endif
                                    </td>
                                    <td data-val="{{ $dr['bc_delivered'] }}">{{ kpi_num($dr['bc_delivered']) }}</td>
                                    <td data-val="{{ $dr['bc_phones'] }}" class="{{ $dr['bc_phones'] > 0 ? 'text-primary font-semibold' : 'text-slate-400' }}">{{ kpi_num($dr['bc_phones']) }}</td>
                                    <td data-val="{{ $dr['bc_orders'] }}">{{ kpi_num($dr['bc_orders']) }}</td>
                                    <td data-val="{{ $dr['seq_orders'] }}">{{ kpi_num($dr['seq_orders']) }}</td>
                                    <td data-val="{{ $dr['ai_orders'] }}" class="font-semibold text-primary">{{ kpi_num($dr['ai_orders']) }}</td>
                                    <td data-val="{{ $dr['agent_orders'] }}">{{ kpi_num($dr['agent_orders']) }}</td>
                                    <td data-val="{{ $dr['organic_orders'] }}" class="text-muted">{{ kpi_num($dr['organic_orders']) }}</td>
                                    <td data-val="{{ $dr['total_orders'] }}" class="font-bold text-ink">{{ kpi_num($dr['total_orders']) }}</td>
                                    <td data-val="{{ $dr['total_sales'] }}" class="font-bold text-good">{{ $dr['total_sales'] > 0 ? kpi_peso($dr['total_sales']) : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-table-pager target="rep-daily-tbl" :perPage="31"/>
            </section>
        </div>
    </div>
@endsection
