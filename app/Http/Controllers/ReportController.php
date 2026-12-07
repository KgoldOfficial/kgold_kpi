<?php

namespace App\Http\Controllers;

use App\Services\KpiReport;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    private const MAX_RENDERED_BROADCASTS = 500;

    public function index(Request $request, DashboardController $dashboard): View
    {
        [$report, $shared, $periodMeta] = $this->resolveReportContext($request, $dashboard);
        $data = $this->cachedPeriodReport($report, $shared['pages']);

        $orderFilter = $this->normalizeOrderFilter((string) $request->input('order_filter', 'all'));
        $activeTab = $this->normalizeTab((string) $request->input('tab', 'overview'));

        $filteredBroadcasts = $this->applyOrderFilter($data['broadcasts'], $orderFilter)
            ->sortByDesc(fn ($b) => [$b->total_orders, $b->total_sales, $b->sent_at?->timestamp ?? 0])
            ->values();

        $filteredSequences = $this->applyOrderFilter($data['sequences'], $orderFilter)
            ->sortByDesc(fn ($s) => [$s->total_orders, $s->total_sales, $s->subscribers])
            ->values();

        $totalFilteredBroadcasts = $filteredBroadcasts->count();
        $renderedBroadcasts = $filteredBroadcasts->take(self::MAX_RENDERED_BROADCASTS);

        return view('reports', $shared + $periodMeta + [
            'reportData' => $data,
            'orderFilter' => $orderFilter,
            'activeTab' => $activeTab,
            'filteredBroadcasts' => $renderedBroadcasts,
            'totalFilteredBroadcasts' => $totalFilteredBroadcasts,
            'broadcastsTruncated' => $totalFilteredBroadcasts > self::MAX_RENDERED_BROADCASTS,
            'filteredSequences' => $filteredSequences,
        ]);
    }

    public function exportCsv(Request $request, DashboardController $dashboard): StreamedResponse
    {
        [$report, $shared] = $this->resolveReportContext($request, $dashboard);
        $data = $this->cachedPeriodReport($report, $shared['pages']);
        $section = (string) $request->input('section', 'broadcasts');
        $orderFilter = $this->normalizeOrderFilter((string) $request->input('order_filter', 'all'));
        $from = $report->from;
        $to = $report->to;
        $scopeSlug = $report->pageId === 'all' ? 'all-pages' : $report->pageId;

        if ($section === 'sequences') {
            $rows = $this->applyOrderFilter($data['sequences'], $orderFilter)
                ->sortByDesc(fn ($s) => [$s->total_orders, $s->total_sales, $s->subscribers])
                ->values();

            return response()->streamDownload(function () use ($rows): void {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, [
                    'Sequence ID', 'Page', 'Product', 'Team', 'Sequence Name', 'Published Steps',
                    'Subscribers', 'Entered (Range)', 'Phone Leads (Range)', 'Phone Leads (All-Time)',
                    'Has Orders', 'Direct Orders', 'AI/Agent-Assisted Orders', 'Total Orders',
                    'Direct Sales (PHP)', 'Assisted Sales (PHP)', 'Total Sales (PHP)', 'Completion Rate %',
                ]);
                foreach ($rows as $s) {
                    fputcsv($out, [
                        $s->id,
                        $s->page_name,
                        $s->product,
                        $s->team,
                        $s->name,
                        $s->published_steps,
                        $s->subscribers,
                        $s->entered ?? '',
                        $s->phone_in_range ?? '',
                        $s->phone_total,
                        $s->total_orders > 0 ? 'Yes' : 'No',
                        $s->orders,
                        $s->assisted,
                        $s->total_orders,
                        round((float) $s->sales, 2),
                        round((float) $s->assisted_sales, 2),
                        round((float) $s->total_sales, 2),
                        $s->completion_rate !== null ? round($s->completion_rate * 100, 2) : '',
                    ]);
                }
                fclose($out);
            }, "kpi-sequences-{$orderFilter}-{$scopeSlug}-{$from}-to-{$to}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        if ($section === 'pages') {
            $rows = $data['page_rows'];

            return response()->streamDownload(function () use ($rows): void {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, [
                    'FB Page ID', 'Page Name', 'Product', 'Team',
                    'Broadcasts Sent', 'Broadcasts w/ Orders', 'Broadcast Hit Rate %', 'Broadcast Orders (Direct+Assisted)', 'Broadcast Sales (PHP)', 'Broadcast Phone Leads',
                    'Active Sequences', 'Sequences w/ Orders', 'Sequence Hit Rate %', 'Sequence Orders (Direct+Assisted)', 'Sequence Sales (PHP)',
                    'Botcake AI Orders', 'Botcake AI Sales (PHP)', 'Agent Orders', 'Organic Orders',
                    'Total Valid POS Orders', 'Total Verified POS Sales (PHP)', 'AOV (PHP)', 'Canceled Orders',
                ]);
                foreach ($rows as $r) {
                    fputcsv($out, [
                        $r['fb_page_id'],
                        $r['name'],
                        $r['product'],
                        $r['team'],
                        $r['bc_sent'],
                        $r['bc_with_orders'],
                        $r['bc_hit_rate'] !== null ? round($r['bc_hit_rate'] * 100, 2) : '',
                        $r['bc_total_orders'],
                        round((float) $r['bc_total_sales'], 2),
                        $r['bc_phones'],
                        $r['seq_active'],
                        $r['seq_with_orders'],
                        $r['seq_hit_rate'] !== null ? round($r['seq_hit_rate'] * 100, 2) : '',
                        $r['seq_total_orders'],
                        round((float) $r['seq_total_sales'], 2),
                        $r['ai_orders'],
                        round((float) $r['ai_sales'], 2),
                        $r['agent_orders'],
                        $r['organic_orders'],
                        $r['orders'],
                        round((float) $r['sales'], 2),
                        $r['aov'] !== null ? round((float) $r['aov'], 2) : '',
                        $r['canceled'],
                    ]);
                }
                fclose($out);
            }, "kpi-pages-report-{$scopeSlug}-{$from}-to-{$to}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        if ($section === 'daily') {
            $rows = $data['daily_rows'];

            return response()->streamDownload(function () use ($rows): void {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, [
                    'Date', 'Day', 'Broadcasts Sent', 'Broadcasts w/ Orders', 'Broadcast Hit Rate %',
                    'Broadcast Delivered', 'Broadcast Phone Leads',
                    'Broadcast POS Orders', 'Sequence POS Orders', 'Botcake AI POS Orders', 'Agent POS Orders', 'Organic POS Orders',
                    'Total Valid POS Orders', 'Total Verified POS Sales (PHP)',
                ]);
                foreach ($rows as $r) {
                    fputcsv($out, [
                        $r['date'],
                        $r['day'],
                        $r['bc_sent'],
                        $r['bc_with_orders'],
                        $r['bc_hit_rate'] !== null ? round($r['bc_hit_rate'] * 100, 2) : '',
                        $r['bc_delivered'],
                        $r['bc_phones'],
                        $r['bc_orders'],
                        $r['seq_orders'],
                        $r['ai_orders'],
                        $r['agent_orders'],
                        $r['organic_orders'],
                        $r['total_orders'],
                        round((float) $r['total_sales'], 2),
                    ]);
                }
                fclose($out);
            }, "kpi-daily-report-{$scopeSlug}-{$from}-to-{$to}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $rows = $this->applyOrderFilter($data['broadcasts'], $orderFilter)
            ->sortByDesc(fn ($b) => [$b->total_orders, $b->total_sales, $b->sent_at?->timestamp ?? 0])
            ->values();

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Broadcast ID', 'Page', 'Product', 'Team', 'Segment', 'Broadcast Name', 'Sent At (Manila)',
                'Method', 'Status', 'Targeted', 'Delivered', 'Delivery Rate %', 'Seen', 'Clicked',
                'Failed', 'Blocked (#551)', 'API Limit (#613)', 'Failed Reason', 'Phone Leads', 'Lead Rate %',
                'Has Orders', 'Direct Orders', 'AI/Agent-Assisted Orders', 'Total Orders',
                'Direct Sales (PHP)', 'Assisted Sales (PHP)', 'Total Sales (PHP)', 'CVR %',
            ]);
            foreach ($rows as $b) {
                fputcsv($out, [
                    $b->id,
                    $b->page_name,
                    $b->product,
                    $b->team,
                    $b->segment,
                    $b->name,
                    kpi_time($b->sent_at, 'Y-m-d H:i'),
                    $b->send_method,
                    $b->status,
                    $b->targeted,
                    $b->delivered,
                    $b->success_rate !== null ? round($b->success_rate * 100, 2) : '',
                    $b->seen,
                    $b->clicked,
                    $b->failed,
                    $b->blocked_count,
                    $b->api_limit_count,
                    $b->failed_reason,
                    $b->phone_count,
                    $b->lead_rate !== null ? round($b->lead_rate * 100, 2) : '',
                    $b->total_orders > 0 ? 'Yes' : 'No',
                    $b->orders,
                    $b->assisted,
                    $b->total_orders,
                    round((float) $b->sales, 2),
                    round((float) $b->assisted_sales, 2),
                    round((float) $b->total_sales, 2),
                    $b->cvr !== null ? round($b->cvr * 100, 2) : '',
                ]);
            }
            fclose($out);
        }, "kpi-broadcasts-{$orderFilter}-{$scopeSlug}-{$from}-to-{$to}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function downloadPdf(Request $request, DashboardController $dashboard): Response
    {
        [$report, $shared, $periodMeta] = $this->resolveReportContext($request, $dashboard);
        $data = $this->cachedPeriodReport($report, $shared['pages']);
        $orderFilter = $this->normalizeOrderFilter((string) $request->input('order_filter', 'all'));

        $topBroadcasts = $this->applyOrderFilter($data['broadcasts'], $orderFilter)
            ->sortByDesc(fn ($b) => [$b->total_orders, $b->total_sales, $b->phone_count])
            ->take(25)
            ->values();

        $topSequences = $this->applyOrderFilter($data['sequences'], $orderFilter)
            ->sortByDesc(fn ($s) => [$s->total_orders, $s->total_sales, $s->subscribers])
            ->take(20)
            ->values();

        $tz = config('kpi.timezone', 'Asia/Manila');
        $pdf = Pdf::loadView('reports-pdf', $shared + $periodMeta + [
            'reportData' => $data,
            'orderFilter' => $orderFilter,
            'topBroadcasts' => $topBroadcasts,
            'topSequences' => $topSequences,
            'generatedAt' => now($tz)->format('M j, Y · g:i A').' PHT',
            'preparedBy' => $request->user()?->name ?? 'Admin',
        ])->setPaper('a4', 'landscape');

        return $pdf->download("KPI-Report-{$report->from}-to-{$report->to}.pdf");
    }

    public function syncRange(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);
        $tz = config('kpi.timezone', 'Asia/Manila');
        $minAllowed = now($tz)->subDays(62)->toDateString();
        $from = (string) $request->input('from', now($tz)->subDays(29)->toDateString());
        try {
            $parsedFrom = Carbon::parse($from, $tz)->toDateString();
        } catch (\Throwable) {
            $parsedFrom = now($tz)->subDays(29)->toDateString();
        }
        if ($parsedFrom < $minAllowed) {
            $parsedFrom = $minAllowed;
        }

        $pageId = (string) $request->input('page', 'all');
        $pageArg = ($pageId !== '' && $pageId !== 'all') ? ' --page='.escapeshellarg($pageId) : '';
        $fromArg = ' --from='.escapeshellarg($parsedFrom);
        $artisan = base_path('artisan');

        Cache::forget('kpi:sync_meta');
        if (PHP_OS_FAMILY === 'Windows') {
            $php = PHP_BINARY;
            pclose(popen("start \"kpi-sync-range\" /B \"{$php}\" \"{$artisan}\" kpi:sync{$fromArg}{$pageArg} > NUL 2>&1", 'r'));
        } else {
            $php = is_executable('/usr/local/bin/php') ? '/usr/local/bin/php' : 'php';
            exec("{$php} ".escapeshellarg($artisan)." kpi:sync{$fromArg}{$pageArg} > /dev/null 2>&1 &");
        }

        return back()->with('status', "Started background backfill sync from {$parsedFrom} to today — refresh in a couple of minutes to see newly synced records.");
    }

    /**
     * @return array{0: KpiReport, 1: array<string, mixed>, 2: array<string, mixed>}
     */
    private function resolveReportContext(Request $request, DashboardController $dashboard): array
    {
        $tz = config('kpi.timezone', 'Asia/Manila');
        $nowLocal = now($tz);
        $today = $nowLocal->toDateString();
        $defaultFrom = $nowLocal->copy()->subDays(29)->toDateString();
        $defaultTo = $today;

        $selectedMonth = trim((string) $request->input('month', ''));
        if ($selectedMonth !== '' && preg_match('/^\d{4}-\d{2}$/', $selectedMonth) && ! $request->filled('from') && ! $request->filled('to')) {
            try {
                $mStart = Carbon::createFromFormat('Y-m-d', "{$selectedMonth}-01", $tz)->startOfMonth();
                $mEnd = $mStart->copy()->endOfMonth();
                if ($mEnd->gt($nowLocal)) {
                    $mEnd = $nowLocal->copy();
                }
                $defaultFrom = $mStart->toDateString();
                $defaultTo = $mEnd->toDateString();
            } catch (\Throwable) {
                $selectedMonth = '';
            }
        }

        [$report, $shared] = $dashboard->resolveContext($request, $defaultFrom, $defaultTo);

        // Build last 12 months list for quick 1-click month filtering
        $monthOptions = [];
        for ($i = 0; $i < 12; $i++) {
            $m = $nowLocal->copy()->startOfMonth()->subMonths($i);
            $mFrom = $m->toDateString();
            $mTo = $i === 0 ? $today : $m->copy()->endOfMonth()->toDateString();
            $monthOptions[] = [
                'key' => $m->format('Y-m'),
                'label' => $m->format('F Y'),
                'from' => $mFrom,
                'to' => $mTo,
                'active' => $report->from === $mFrom && $report->to === $mTo,
            ];
        }

        $activeMonthKey = collect($monthOptions)->firstWhere('active', true)['key'] ?? '';

        return [
            $report,
            $shared,
            [
                'monthOptions' => $monthOptions,
                'activeMonthKey' => $activeMonthKey,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cachedPeriodReport(KpiReport $report, Collection $pages): array
    {
        $ids = array_map('strval', $report->pageIds);
        $ver = Cache::get('kpi:ver', '1');
        $cacheKey = "kpi:rep:{$ver}:".md5(implode(',', $ids)."|{$report->from}|{$report->to}");

        return Cache::remember($cacheKey, 900, fn () => $report->periodReport($pages));
    }

    private function normalizeOrderFilter(string $filter): string
    {
        return in_array($filter, ['all', 'with_orders', 'direct', 'assisted', 'no_orders'], true) ? $filter : 'all';
    }

    private function normalizeTab(string $tab): string
    {
        return in_array($tab, ['overview', 'broadcasts', 'sequences', 'daily'], true) ? $tab : 'overview';
    }

    private function applyOrderFilter(Collection $items, string $filter): Collection
    {
        return match ($filter) {
            'with_orders' => $items->filter(fn ($i) => (int) $i->total_orders > 0)->values(),
            'direct' => $items->filter(fn ($i) => (int) $i->orders > 0)->values(),
            'assisted' => $items->filter(fn ($i) => (int) $i->assisted > 0)->values(),
            'no_orders' => $items->filter(fn ($i) => (int) $i->total_orders === 0)->values(),
            default => $items->values(),
        };
    }
}
