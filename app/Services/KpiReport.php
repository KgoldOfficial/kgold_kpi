<?php

namespace App\Services;

use App\Models\Broadcast;
use App\Models\Page;
use App\Models\PosOrder;
use App\Models\Sequence;
use App\Models\SequenceStepSnapshot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class KpiReport
{
    public Carbon $fromUtc;

    public Carbon $toUtc;

    /** @var array<int, string> */
    public array $pageIds;

    /** @var array<string, string> */
    private array $pageNames;

    public function __construct(public string $pageId, public string $from, public string $to, ?Collection $pages = null)
    {
        $tz = config('kpi.timezone');
        $this->fromUtc = Carbon::parse($from, $tz)->startOfDay()->utc();
        $this->toUtc = Carbon::parse($to, $tz)->endOfDay()->utc();

        $pages ??= Page::where('active', true)->get();
        $this->pageNames = $pages->pluck('name', 'fb_page_id')->all();
        // Keep IDs strictly as strings (PHP's array_keys casts numeric string keys to int, breaking Postgres varchar IN (...) with emulated prepares).
        $this->pageIds = $pageId === 'all'
            ? $pages->pluck('fb_page_id')->map(fn ($id) => (string) $id)->values()->all()
            : [(string) $pageId];
    }

    private function scopePages($query, string $col = 'page_id')
    {
        $ids = array_map('strval', $this->pageIds);

        return count($ids) === 1
            ? $query->where($col, $ids[0])
            : $query->whereIn($col, $ids);
    }

    private function orders()
    {
        return $this->scopePages(PosOrder::query())
            ->whereBetween('ordered_at', [$this->fromUtc, $this->toUtc]);
    }

    /** Per-page rollup across all tracked pages for the selected date range. */
    public function pageBreakdown(Collection $pages): Collection
    {
        $pIds = $pages->pluck('fb_page_id')->map(fn ($id) => (string) $id)->values()->all();
        $orderAgg = PosOrder::whereIn('page_id', $pIds)
            ->whereBetween('ordered_at', [$this->fromUtc, $this->toUtc])
            ->selectRaw("
                page_id,
                count(*) filter (where is_valid) as valid_orders,
                coalesce(sum(total) filter (where is_valid), 0) as sales,
                count(*) filter (where not is_valid) as canceled,
                count(*) filter (where is_valid and source_type = 'broadcast') as bc_orders,
                count(*) filter (where is_valid and source_type = 'sequence') as seq_orders,
                count(*) filter (where is_valid and source_type = 'botcake_ai') as ai_orders,
                count(*) filter (where is_valid and source_type is null) as unattributed
            ")
            ->groupBy('page_id')
            ->get()
            ->keyBy('page_id');

        $bcAgg = Broadcast::whereIn('page_id', $pIds)
            ->whereBetween('sent_at', [$this->fromUtc, $this->toUtc])
            ->where('status', '!=', 'SCHEDULED')
            ->selectRaw('page_id, count(*) as bc_count, coalesce(sum(delivered), 0) as delivered, coalesce(sum(phone_count), 0) as phones')
            ->groupBy('page_id')
            ->get()
            ->keyBy('page_id');

        return $pages->map(function (Page $p) use ($orderAgg, $bcAgg) {
            $o = $orderAgg[$p->fb_page_id] ?? null;
            $b = $bcAgg[$p->fb_page_id] ?? null;
            $validOrders = (int) ($o->valid_orders ?? 0);
            $sales = (float) ($o->sales ?? 0);

            return [
                'fb_page_id' => (string) $p->fb_page_id,
                'name' => $p->name,
                'avatar' => $p->avatar_url,
                'product' => $p->product,
                'team' => $p->team,
                'has_botcake' => isset($p->has_botcake) ? (bool) $p->has_botcake : ! empty($p->botcake_token),
                'has_pancake' => isset($p->has_pancake) ? (bool) $p->has_pancake : ! empty($p->pancake_token),
                'orders' => $validOrders,
                'sales' => $sales,
                'aov' => $validOrders > 0 ? $sales / $validOrders : null,
                'canceled' => (int) ($o->canceled ?? 0),
                'bc_orders' => (int) ($o->bc_orders ?? 0),
                'seq_orders' => (int) ($o->seq_orders ?? 0),
                'ai_orders' => (int) ($o->ai_orders ?? 0),
                'unattributed' => (int) ($o->unattributed ?? 0),
                'bc_count' => (int) ($b->bc_count ?? 0),
                'bc_delivered' => (int) ($b->delivered ?? 0),
                'bc_phones' => (int) ($b->phones ?? 0),
            ];
        })->sortByDesc(fn ($r) => [$r['orders'], $r['sales'], $r['bc_phones']])->values();
    }

    public function timeline(): array
    {
        $tz = config('kpi.timezone');
        $start = Carbon::parse($this->from, $tz)->startOfDay();
        $end = Carbon::parse($this->to, $tz)->endOfDay();
        $spanDays = (int) round($start->diffInDays($end->copy()->startOfDay())) + 1;

        $rows = $this->scopePages(PosOrder::where('is_valid', true))
            ->whereBetween('ordered_at', [$start->copy()->utc(), $end->copy()->utc()])
            ->get(['ordered_at', 'source_type', 'total']);

        $labels = [];
        $series = array_fill_keys(array_keys(PosOrder::SOURCES) + ['pending' => 'Not yet attributed'], []);
        $hasPending = $rows->contains(fn ($r) => $r->source_type === null);
        if (! $hasPending) {
            unset($series['pending']);
        }
        $sales = [];

        if ($spanDays <= 2) {
            $stepHours = $spanDays === 1 ? 2 : 4;
            for ($slot = $start->copy(); $slot <= $end; $slot->addHours($stepHours)) {
                $slotEnd = $slot->copy()->addHours($stepHours);
                $labels[] = $spanDays === 1 ? $slot->format('ga') : $slot->format('M j ga');
                $bucket = $rows->filter(function ($o) use ($tz, $slot, $slotEnd) {
                    $local = $o->ordered_at->copy()->setTimezone($tz);

                    return $local->gte($slot) && $local->lt($slotEnd);
                });
                foreach (array_keys($series) as $src) {
                    $series[$src][] = $src === 'pending'
                        ? $bucket->whereNull('source_type')->count()
                        : $bucket->where('source_type', $src)->count();
                }
                $sales[] = (float) $bucket->sum('total');
            }

            return [
                'mode' => 'intraday',
                'subtitle' => $spanDays === 1 ? '2-hour intervals (Manila)' : '4-hour intervals across both days',
                'labels' => $labels,
                'series' => $series,
                'sales' => $sales,
            ];
        }

        for ($d = $start->copy(); $d <= $end; $d->addDay()) {
            $key = $d->toDateString();
            $labels[] = $d->format('M j');
            $dayRows = $rows->filter(fn ($o) => $o->ordered_at->copy()->setTimezone($tz)->toDateString() === $key);
            foreach (array_keys($series) as $src) {
                $series[$src][] = $src === 'pending'
                    ? $dayRows->whereNull('source_type')->count()
                    : $dayRows->where('source_type', $src)->count();
            }
            $sales[] = (float) $dayRows->sum('total');
        }

        return [
            'mode' => 'daily',
            'subtitle' => "{$spanDays}-day breakdown",
            'labels' => $labels,
            'series' => $series,
            'sales' => $sales,
        ];
    }

    public function comparison(?string $dataSince, ?array $curSales = null, ?Collection $curBroadcasts = null): ?array
    {
        if (! $dataSince) {
            return null;
        }
        $tz = config('kpi.timezone');
        $start = Carbon::parse($this->from, $tz)->startOfDay();
        $end = Carbon::parse($this->to, $tz)->endOfDay();
        $spanDays = (int) round($start->diffInDays($end->copy()->startOfDay())) + 1;

        $prevEnd = $start->copy()->subSecond();
        $prevStart = $prevEnd->copy()->subDays($spanDays - 1)->startOfDay();
        $sinceLocal = Carbon::parse($dataSince)->setTimezone($tz)->startOfDay();

        if ($prevStart->lt($sinceLocal)) {
            return null;
        }

        $prevAgg = $this->scopePages(PosOrder::where('is_valid', true))
            ->whereBetween('ordered_at', [$prevStart->copy()->utc(), $prevEnd->copy()->utc()])
            ->selectRaw("count(*) as orders, coalesce(sum(total), 0) as sales, count(*) filter (where source_type = 'botcake_ai') as ai_orders")
            ->first();

        $pOrders = (int) ($prevAgg->orders ?? 0);
        $pSales = (float) ($prevAgg->sales ?? 0);
        $pAi = (int) ($prevAgg->ai_orders ?? 0);
        $pBcPhone = (int) $this->scopePages(Broadcast::query())
            ->whereBetween('sent_at', [$prevStart->copy()->utc(), $prevEnd->copy()->utc()])
            ->where('status', '!=', 'SCHEDULED')
            ->sum('phone_count');

        $pct = fn (float $curr, float $prev): ?float => $prev > 0 ? ($curr - $prev) / $prev : null;

        $curSales ??= $this->salesBySource();
        $curOrders = $curSales['total_orders'];
        $curRev = $curSales['total_sales'];
        $curAov = $curOrders > 0 ? $curRev / $curOrders : 0;
        $prevAov = $pOrders > 0 ? $pSales / $pOrders : 0;
        $curBcPhone = $curBroadcasts ? (int) $curBroadcasts->sum('phone_count') : (int) $this->scopePages(Broadcast::query())
            ->whereBetween('sent_at', [$this->fromUtc, $this->toUtc])
            ->where('status', '!=', 'SCHEDULED')
            ->sum('phone_count');
        $curAi = $curSales['sources']['botcake_ai']['orders'] ?? 0;

        return [
            'label' => $spanDays === 1 && $this->from === now($tz)->toDateString() ? 'vs yesterday' : "vs prev {$spanDays}d",
            'sales' => $pct($curRev, $pSales),
            'orders' => $pct($curOrders, $pOrders),
            'aov' => $pct($curAov, $prevAov),
            'bc_phone' => $pct($curBcPhone, $pBcPhone),
            'ai_orders' => $pct($curAi, $pAi),
        ];
    }

    public function salesBySource(): array
    {
        $rows = $this->orders()->where('is_valid', true)
            ->selectRaw("coalesce(source_type, 'pending') as source, count(*) as orders, sum(total) as sales")
            ->groupBy('source')->get()->keyBy('source');

        $out = [];
        foreach (PosOrder::SOURCES + ['pending' => 'POS Only (needs Pancake token)'] as $key => $label) {
            if ($key === 'pending' && ! isset($rows[$key])) {
                continue;
            }
            $orders = (int) ($rows[$key]->orders ?? 0);
            $sales = (float) ($rows[$key]->sales ?? 0);
            $out[$key] = [
                'label' => $label,
                'orders' => $orders,
                'sales' => $sales,
                'aov' => $orders > 0 ? $sales / $orders : null,
            ];
        }

        $canceled = $this->orders()->where('is_valid', false)->count();

        return [
            'sources' => $out,
            'total_orders' => array_sum(array_column($out, 'orders')),
            'total_sales' => array_sum(array_column($out, 'sales')),
            'canceled' => $canceled,
        ];
    }

    /** @var array<string, Collection> */
    private array $creditCache = [];

    private function creditMap(string $type, bool $assisted = false): Collection
    {
        $ck = $type.':'.($assisted ? '1' : '0');
        if (isset($this->creditCache[$ck])) {
            return $this->creditCache[$ck];
        }
        $typeCol = $assisted ? 'assisted_type' : 'source_type';
        $idCol = $assisted ? 'assisted_id' : 'source_id';

        return $this->creditCache[$ck] = $this->scopePages(PosOrder::where('is_valid', true))
            ->where($typeCol, $type)->whereNotNull($idCol)
            ->when($type === 'sequence', fn ($q) => $q->whereBetween('ordered_at', [$this->fromUtc, $this->toUtc]))
            ->when($type === 'broadcast', fn ($q) => $q->whereBetween('ordered_at', [$this->fromUtc->copy()->subHours(6), $this->toUtc->copy()->addHours(36)]))
            ->selectRaw("{$idCol} as sid, count(*) as orders, sum(total) as sales")
            ->groupBy($idCol)->get()->keyBy('sid');
    }

    public static function segmentOf(string $name): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $name));
        if (preg_match('/^esme?ringhoy/i', $clean)) {
            return 'Esmeringhoy';
        }
        if (preg_match('/^within winning/i', $clean)) {
            return 'Within Winning';
        }
        if (preg_match('/^broadcast/i', $clean)) {
            return 'Broadcast';
        }
        $stripped = trim(preg_replace('/[-_\s]*\d+\s*$/', '', $clean));

        return $stripped !== '' ? $stripped : $clean;
    }

    public function broadcasts(bool $withErrors = false): Collection
    {
        $credited = $this->creditMap('broadcast');
        $assisted = $this->creditMap('broadcast', true);

        $cols = ['id', 'page_id', 'name', 'status', 'send_method', 'sent_at', 'targeted', 'delivered', 'failed', 'blocked_count', 'api_limit_count', 'seen', 'clicked', 'phone_count', 'failed_reason'];
        if ($withErrors) {
            $cols[] = 'error_breakdown';
        }

        return $this->scopePages(Broadcast::select($cols))
            ->whereBetween('sent_at', [$this->fromUtc, $this->toUtc])
            ->where('status', '!=', 'SCHEDULED')
            ->orderByDesc('sent_at')->get()
            ->map(function (Broadcast $b) use ($credited, $assisted) {
                $b->page_name = $this->pageNames[$b->page_id] ?? $b->page_id;
                $b->segment = self::segmentOf($b->name);
                $b->orders = (int) ($credited[$b->id]->orders ?? 0);
                $b->sales = (float) ($credited[$b->id]->sales ?? 0);
                $b->assisted = (int) ($assisted[$b->id]->orders ?? 0);
                $b->assisted_sales = (float) ($assisted[$b->id]->sales ?? 0);
                $b->total_orders = $b->orders + $b->assisted;
                $b->total_sales = $b->sales + $b->assisted_sales;
                $b->success_rate = $b->targeted ? $b->delivered / $b->targeted : null;
                $b->lead_rate = $b->delivered ? $b->phone_count / $b->delivered : null;
                $b->cvr = $b->delivered ? $b->total_orders / $b->delivered : null;

                return $b;
            });
    }

    public function broadcastSegments(Collection $broadcasts): Collection
    {
        return $broadcasts->groupBy('segment')->map(function (Collection $items, string $seg) {
            $targeted = $items->sum('targeted');
            $delivered = $items->sum('delivered');
            $orders = $items->sum('orders');
            $phone = $items->sum('phone_count');

            return [
                'name' => $seg,
                'count' => $items->count(),
                'targeted' => $targeted,
                'delivered' => $delivered,
                'failed' => $items->sum('failed'),
                'phone' => $phone,
                'orders' => $orders,
                'sales' => (float) $items->sum('sales'),
                'success_rate' => $targeted ? $delivered / $targeted : null,
                'cvr' => $delivered ? $orders / $delivered : null,
            ];
        })->sortByDesc('delivered')->values();
    }

    public function sequences(): Collection
    {
        $credited = $this->creditMap('sequence');
        $assisted = $this->creditMap('sequence', true);

        $fromDate = Carbon::parse($this->from)->toDateString();
        $toDate = Carbon::parse($this->to)->toDateString();

        $endSnap = $this->snapshotsOn('<=', $toDate);
        $startSnap = $this->snapshotsOn('<', $fromDate);

        return $this->scopePages(Sequence::where('published_steps', '>', 0))
            ->with('steps')->get()
            ->map(function (Sequence $s) use ($credited, $assisted, $endSnap, $startSnap) {
                $s->page_name = $this->pageNames[$s->page_id] ?? $s->page_id;
                $steps = $s->steps->values();
                $first = $steps->first();

                $delta = function (string $field, $stepIds) use ($endSnap, $startSnap) {
                    $sum = 0;
                    $known = false;
                    foreach ($stepIds as $id) {
                        if (isset($endSnap[$id]) && isset($startSnap[$id])) {
                            $sum += max(0, $endSnap[$id]->{$field} - $startSnap[$id]->{$field});
                            $known = true;
                        }
                    }

                    return $known ? $sum : null;
                };

                $s->entered = $first ? $delta('sends', [$first->id]) : null;
                $s->phone_in_range = $delta('phone_count', $steps->pluck('id'));
                $s->entered_total = $first->sends ?? 0;
                $s->completed_total = $steps->last()->sends ?? 0;
                $s->completion_rate = $s->entered_total > 0 ? $s->completed_total / $s->entered_total : null;
                $s->phone_total = $steps->sum('phone_count');

                $s->dropoff = null;
                $maxDrop = 0;
                foreach ($steps as $i => $step) {
                    $step->drop = $i > 0 ? max(0, $steps[$i - 1]->sends - $step->sends) : 0;
                    if ($step->drop > $maxDrop) {
                        $maxDrop = $step->drop;
                        $s->dropoff = $step;
                    }
                }

                $s->orders = (int) ($credited[$s->id]->orders ?? 0);
                $s->sales = (float) ($credited[$s->id]->sales ?? 0);
                $s->assisted = (int) ($assisted[$s->id]->orders ?? 0);
                $s->assisted_sales = (float) ($assisted[$s->id]->sales ?? 0);
                $s->total_orders = $s->orders + $s->assisted;
                $s->total_sales = $s->sales + $s->assisted_sales;
                $base = $s->entered ?? null;
                $s->cvr = $base ? $s->orders / $base : null;

                return $s;
            })
            ->sortByDesc(fn ($s) => [$s->total_orders, $s->subscribers])->values();
    }

    private function snapshotsOn(string $op, string $date): Collection
    {
        $latest = SequenceStepSnapshot::where('date', $op, $date)->max('date');
        if (! $latest) {
            return collect();
        }

        return DB::table('sequence_step_snapshots')
            ->whereDate('date', $latest)
            ->select(['step_id', 'sends', 'phone_count'])
            ->get()
            ->keyBy('step_id');
    }

    public function botcakeAi(): array
    {
        $agg = $this->orders()->where('is_valid', true)->selectRaw("
            count(*) filter (where source_type = 'botcake_ai') as orders,
            coalesce(sum(total) filter (where source_type = 'botcake_ai'), 0) as sales,
            count(*) filter (where source_type = 'botcake_ai' and assisted_type is not null) as assisted,
            count(*) filter (where source_type = 'agent' and coalesce(closed_by, '') != 'Telesales') as handoff
        ")->first();

        return [
            'orders' => (int) ($agg->orders ?? 0),
            'sales' => (float) ($agg->sales ?? 0),
            'assisted_by_automation' => (int) ($agg->assisted ?? 0),
            'handoff' => (int) ($agg->handoff ?? 0),
        ];
    }

    /**
     * Comprehensive multi-day / 1-month conversion & attribution report across Broadcasts, Sequences, Botcake AI, Agent, and POS.
     *
     * @return array<string, mixed>
     */
    public function periodReport(Collection $pages): array
    {
        $tz = config('kpi.timezone');
        $start = Carbon::parse($this->from, $tz)->startOfDay();
        $end = Carbon::parse($this->to, $tz)->endOfDay();
        $spanDays = (int) round($start->diffInDays($end->copy()->startOfDay())) + 1;

        $scopedPages = $this->pageId === 'all'
            ? $pages->values()
            : $pages->where('fb_page_id', (string) $this->pageId)->values();

        $pageMeta = $scopedPages->keyBy(fn ($p) => (string) $p->fb_page_id);

        $broadcasts = $this->broadcasts(false)->map(function (Broadcast $b) use ($pageMeta) {
            $pm = $pageMeta[(string) $b->page_id] ?? null;
            $b->product = $pm->product ?? null;
            $b->team = $pm->team ?? null;

            return $b;
        });

        $sequences = $this->sequences()->map(function (Sequence $s) use ($pageMeta) {
            $pm = $pageMeta[(string) $s->page_id] ?? null;
            $s->product = $pm->product ?? null;
            $s->team = $pm->team ?? null;

            return $s;
        });

        $sales = $this->salesBySource();
        $ai = $this->botcakeAi();

        $validOrderRows = $this->orders()
            ->where('is_valid', true)
            ->get(['page_id', 'ordered_at', 'total', 'source_type', 'assisted_type', 'closed_by']);

        $canceledByPage = $this->orders()
            ->where('is_valid', false)
            ->selectRaw('page_id, count(*) as cnt')
            ->groupBy('page_id')
            ->pluck('cnt', 'page_id');

        // 1) Broadcast conversion summary
        $bcTotalSent = $broadcasts->count();
        $bcWithOrders = $broadcasts->where('total_orders', '>', 0)->count();
        $bcWithDirect = $broadcasts->where('orders', '>', 0)->count();
        $bcWithAssisted = $broadcasts->where('assisted', '>', 0)->count();
        $bcWithoutOrders = max(0, $bcTotalSent - $bcWithOrders);
        $bcTargeted = (int) $broadcasts->sum('targeted');
        $bcDelivered = (int) $broadcasts->sum('delivered');
        $bcPhones = (int) $broadcasts->sum('phone_count');
        $bcDirectOrders = (int) $broadcasts->sum('orders');
        $bcAssistedOrders = (int) $broadcasts->sum('assisted');
        $bcTotalOrders = $bcDirectOrders + $bcAssistedOrders;
        $bcDirectSales = (float) $broadcasts->sum('sales');
        $bcAssistedSales = (float) $broadcasts->sum('assisted_sales');
        $bcTotalSales = $bcDirectSales + $bcAssistedSales;

        $segments = $broadcasts->groupBy('segment')->map(function (Collection $items, string $seg) {
            $sent = $items->count();
            $withOrd = $items->where('total_orders', '>', 0)->count();
            $targeted = (int) $items->sum('targeted');
            $delivered = (int) $items->sum('delivered');
            $directOrd = (int) $items->sum('orders');
            $assistOrd = (int) $items->sum('assisted');
            $totOrd = $directOrd + $assistOrd;
            $totSales = (float) $items->sum('total_sales');

            return [
                'name' => $seg,
                'sent' => $sent,
                'with_orders' => $withOrd,
                'without_orders' => max(0, $sent - $withOrd),
                'hit_rate' => $sent > 0 ? $withOrd / $sent : null,
                'targeted' => $targeted,
                'delivered' => $delivered,
                'failed' => (int) $items->sum('failed'),
                'phones' => (int) $items->sum('phone_count'),
                'direct_orders' => $directOrd,
                'assisted_orders' => $assistOrd,
                'total_orders' => $totOrd,
                'total_sales' => $totSales,
                'delivery_rate' => $targeted > 0 ? $delivered / $targeted : null,
                'cvr' => $delivered > 0 ? $totOrd / $delivered : null,
            ];
        })->sortByDesc(fn ($r) => [$r['total_orders'], $r['total_sales'], $r['sent']])->values();

        $broadcastSummary = [
            'total_sent' => $bcTotalSent,
            'with_orders' => $bcWithOrders,
            'with_direct_orders' => $bcWithDirect,
            'with_assisted_orders' => $bcWithAssisted,
            'without_orders' => $bcWithoutOrders,
            'hit_rate' => $bcTotalSent > 0 ? $bcWithOrders / $bcTotalSent : null,
            'targeted' => $bcTargeted,
            'delivered' => $bcDelivered,
            'failed' => (int) $broadcasts->sum('failed'),
            'blocked' => (int) $broadcasts->sum('blocked_count'),
            'api_limit' => (int) $broadcasts->sum('api_limit_count'),
            'seen' => (int) $broadcasts->sum('seen'),
            'clicked' => (int) $broadcasts->sum('clicked'),
            'phones' => $bcPhones,
            'delivery_rate' => $bcTargeted > 0 ? $bcDelivered / $bcTargeted : null,
            'lead_rate' => $bcDelivered > 0 ? $bcPhones / $bcDelivered : null,
            'direct_orders' => $bcDirectOrders,
            'assisted_orders' => $bcAssistedOrders,
            'total_orders' => $bcTotalOrders,
            'direct_sales' => $bcDirectSales,
            'assisted_sales' => $bcAssistedSales,
            'total_sales' => $bcTotalSales,
            'cvr' => $bcDelivered > 0 ? $bcTotalOrders / $bcDelivered : null,
            'avg_orders_per_converting' => $bcWithOrders > 0 ? $bcTotalOrders / $bcWithOrders : null,
            'segments' => $segments,
        ];

        // 2) Sequence conversion summary
        $seqTotalActive = $sequences->count();
        $seqWithOrders = $sequences->where('total_orders', '>', 0)->count();
        $seqWithDirect = $sequences->where('orders', '>', 0)->count();
        $seqWithAssisted = $sequences->where('assisted', '>', 0)->count();
        $seqWithoutOrders = max(0, $seqTotalActive - $seqWithOrders);
        $seqDirectOrders = (int) $sequences->sum('orders');
        $seqAssistedOrders = (int) $sequences->sum('assisted');
        $seqTotalOrders = $seqDirectOrders + $seqAssistedOrders;
        $seqDirectSales = (float) $sequences->sum('sales');
        $seqAssistedSales = (float) $sequences->sum('assisted_sales');
        $seqTotalSales = $seqDirectSales + $seqAssistedSales;
        $hasSeqRangePhones = $sequences->contains(fn ($s) => $s->phone_in_range !== null);

        $sequenceSummary = [
            'total_active' => $seqTotalActive,
            'with_orders' => $seqWithOrders,
            'with_direct_orders' => $seqWithDirect,
            'with_assisted_orders' => $seqWithAssisted,
            'without_orders' => $seqWithoutOrders,
            'hit_rate' => $seqTotalActive > 0 ? $seqWithOrders / $seqTotalActive : null,
            'subscribers' => (int) $sequences->sum('subscribers'),
            'phones_range' => $hasSeqRangePhones ? (int) $sequences->sum(fn ($s) => $s->phone_in_range ?? 0) : null,
            'phones_total' => (int) $sequences->sum('phone_total'),
            'direct_orders' => $seqDirectOrders,
            'assisted_orders' => $seqAssistedOrders,
            'total_orders' => $seqTotalOrders,
            'direct_sales' => $seqDirectSales,
            'assisted_sales' => $seqAssistedSales,
            'total_sales' => $seqTotalSales,
            'avg_orders_per_converting' => $seqWithOrders > 0 ? $seqTotalOrders / $seqWithOrders : null,
        ];

        // 3) Store POS & Channel Attribution Summary ("and etc.")
        $totalOrders = (int) $sales['total_orders'];
        $totalSales = (float) $sales['total_sales'];
        $aiAssistedByBc = $validOrderRows->where('source_type', 'botcake_ai')->where('assisted_type', 'broadcast')->count();
        $aiAssistedBySeq = $validOrderRows->where('source_type', 'botcake_ai')->where('assisted_type', 'sequence')->count();
        $telesalesOrders = $validOrderRows->where('source_type', 'agent')->where('closed_by', 'Telesales')->count();
        $agentRows = $validOrderRows->where('source_type', 'agent');
        $orgRows = $validOrderRows->filter(fn ($o) => in_array($o->source_type, ['organic', null], true));

        $sourcesWithShare = [];
        foreach ($sales['sources'] as $k => $src) {
            $sourcesWithShare[$k] = $src + [
                'share' => $totalOrders > 0 ? $src['orders'] / $totalOrders : 0.0,
                'sales_share' => $totalSales > 0 ? $src['sales'] / $totalSales : 0.0,
            ];
        }

        $channelSummary = [
            'total_orders' => $totalOrders,
            'total_sales' => $totalSales,
            'aov' => $totalOrders > 0 ? $totalSales / $totalOrders : null,
            'canceled' => (int) $sales['canceled'],
            'sources' => $sourcesWithShare,
            'ai_orders' => (int) $ai['orders'],
            'ai_sales' => (float) $ai['sales'],
            'ai_share' => $totalOrders > 0 ? $ai['orders'] / $totalOrders : null,
            'ai_assisted_by_automation' => (int) $ai['assisted_by_automation'],
            'ai_assisted_by_broadcast' => $aiAssistedByBc,
            'ai_assisted_by_sequence' => $aiAssistedBySeq,
            'ai_direct' => max(0, (int) $ai['orders'] - (int) $ai['assisted_by_automation']),
            'agent_orders' => $agentRows->count(),
            'agent_sales' => (float) $agentRows->sum('total'),
            'handoff_orders' => (int) $ai['handoff'],
            'telesales_orders' => $telesalesOrders,
            'organic_orders' => $orgRows->count(),
            'organic_sales' => (float) $orgRows->sum('total'),
        ];

        // 4) Per-Page, Per-Product, and Per-Team Rollups
        $bcByPage = $broadcasts->groupBy(fn ($b) => (string) $b->page_id);
        $seqByPage = $sequences->groupBy(fn ($s) => (string) $s->page_id);
        $ordByPage = $validOrderRows->groupBy(fn ($o) => (string) $o->page_id);

        $pageRows = $scopedPages->map(function (Page $p) use ($bcByPage, $seqByPage, $ordByPage, $canceledByPage) {
            $pid = (string) $p->fb_page_id;
            $pBcs = $bcByPage[$pid] ?? collect();
            $pSeqs = $seqByPage[$pid] ?? collect();
            $pOrds = $ordByPage[$pid] ?? collect();

            $bcSent = $pBcs->count();
            $bcWithOrd = $pBcs->where('total_orders', '>', 0)->count();
            $seqAct = $pSeqs->count();
            $seqWithOrd = $pSeqs->where('total_orders', '>', 0)->count();

            $ordCount = $pOrds->count();
            $salesSum = (float) $pOrds->sum('total');
            $aiOrds = $pOrds->where('source_type', 'botcake_ai');
            $agOrds = $pOrds->where('source_type', 'agent');
            $orgOrds = $pOrds->filter(fn ($o) => in_array($o->source_type, ['organic', null], true));

            return [
                'fb_page_id' => $pid,
                'name' => $p->name,
                'product' => $p->product ?: 'Unassigned Product',
                'team' => $p->team ?: 'Unassigned',
                'bc_sent' => $bcSent,
                'bc_with_orders' => $bcWithOrd,
                'bc_without_orders' => max(0, $bcSent - $bcWithOrd),
                'bc_hit_rate' => $bcSent > 0 ? $bcWithOrd / $bcSent : null,
                'bc_delivered' => (int) $pBcs->sum('delivered'),
                'bc_phones' => (int) $pBcs->sum('phone_count'),
                'bc_direct_orders' => (int) $pBcs->sum('orders'),
                'bc_assisted_orders' => (int) $pBcs->sum('assisted'),
                'bc_total_orders' => (int) $pBcs->sum('total_orders'),
                'bc_total_sales' => (float) $pBcs->sum('total_sales'),
                'seq_active' => $seqAct,
                'seq_with_orders' => $seqWithOrd,
                'seq_without_orders' => max(0, $seqAct - $seqWithOrd),
                'seq_hit_rate' => $seqAct > 0 ? $seqWithOrd / $seqAct : null,
                'seq_direct_orders' => (int) $pSeqs->sum('orders'),
                'seq_assisted_orders' => (int) $pSeqs->sum('assisted'),
                'seq_total_orders' => (int) $pSeqs->sum('total_orders'),
                'seq_total_sales' => (float) $pSeqs->sum('total_sales'),
                'ai_orders' => $aiOrds->count(),
                'ai_sales' => (float) $aiOrds->sum('total'),
                'agent_orders' => $agOrds->count(),
                'agent_sales' => (float) $agOrds->sum('total'),
                'organic_orders' => $orgOrds->count(),
                'organic_sales' => (float) $orgOrds->sum('total'),
                'orders' => $ordCount,
                'sales' => $salesSum,
                'aov' => $ordCount > 0 ? $salesSum / $ordCount : null,
                'canceled' => (int) ($canceledByPage[$pid] ?? 0),
            ];
        })->sortByDesc(fn ($r) => [$r['orders'], $r['sales'], $r['bc_with_orders']])->values();

        $rollupGroup = function (Collection $rows, string $key): Collection {
            return $rows->groupBy($key)->map(function (Collection $grp, string $label) {
                $bcSent = (int) $grp->sum('bc_sent');
                $bcWithOrd = (int) $grp->sum('bc_with_orders');
                $seqAct = (int) $grp->sum('seq_active');
                $seqWithOrd = (int) $grp->sum('seq_with_orders');
                $orders = (int) $grp->sum('orders');
                $sales = (float) $grp->sum('sales');

                return [
                    'name' => $label,
                    'pages_count' => $grp->count(),
                    'bc_sent' => $bcSent,
                    'bc_with_orders' => $bcWithOrd,
                    'bc_hit_rate' => $bcSent > 0 ? $bcWithOrd / $bcSent : null,
                    'bc_total_orders' => (int) $grp->sum('bc_total_orders'),
                    'bc_total_sales' => (float) $grp->sum('bc_total_sales'),
                    'bc_phones' => (int) $grp->sum('bc_phones'),
                    'seq_active' => $seqAct,
                    'seq_with_orders' => $seqWithOrd,
                    'seq_hit_rate' => $seqAct > 0 ? $seqWithOrd / $seqAct : null,
                    'seq_total_orders' => (int) $grp->sum('seq_total_orders'),
                    'seq_total_sales' => (float) $grp->sum('seq_total_sales'),
                    'ai_orders' => (int) $grp->sum('ai_orders'),
                    'ai_sales' => (float) $grp->sum('ai_sales'),
                    'agent_orders' => (int) $grp->sum('agent_orders'),
                    'organic_orders' => (int) $grp->sum('organic_orders'),
                    'orders' => $orders,
                    'sales' => $sales,
                    'aov' => $orders > 0 ? $sales / $orders : null,
                ];
            })->sortByDesc(fn ($r) => [$r['orders'], $r['sales'], $r['bc_with_orders']])->values();
        };

        $productRows = $rollupGroup($pageRows, 'product');

        // Expand comma-separated teams accurately
        $expandedTeamItems = collect();
        foreach ($pageRows as $pr) {
            $tNames = array_values(array_filter(array_map('trim', explode(',', (string) $pr['team']))));
            foreach (($tNames ?: ['Unassigned']) as $tn) {
                $expandedTeamItems->push(['team_label' => $tn] + $pr);
            }
        }
        $teamRows = $rollupGroup($expandedTeamItems, 'team_label');

        // 5) Daily Breakdown across the entire selected period
        $bcByDate = $broadcasts->groupBy(fn (Broadcast $b) => $b->sent_at ? $b->sent_at->copy()->setTimezone($tz)->toDateString() : '');
        $ordByDate = $validOrderRows->groupBy(fn ($o) => $o->ordered_at->copy()->setTimezone($tz)->toDateString());

        $dailyRows = [];
        $chartLabels = [];
        $chartSeries = [
            'botcake_ai' => [],
            'broadcast' => [],
            'sequence' => [],
            'agent' => [],
            'organic' => [],
        ];
        $chartSales = [];

        for ($d = $start->copy(); $d <= $end; $d->addDay()) {
            $ds = $d->toDateString();
            $dBcs = $bcByDate[$ds] ?? collect();
            $dOrds = $ordByDate[$ds] ?? collect();

            $dBcSent = $dBcs->count();
            $dBcWithOrd = $dBcs->where('total_orders', '>', 0)->count();
            $dAi = $dOrds->where('source_type', 'botcake_ai')->count();
            $dBcOrd = $dOrds->where('source_type', 'broadcast')->count();
            $dSeqOrd = $dOrds->where('source_type', 'sequence')->count();
            $dAgOrd = $dOrds->where('source_type', 'agent')->count();
            $dOrgOrd = $dOrds->filter(fn ($o) => in_array($o->source_type, ['organic', null], true))->count();
            $dTotOrd = $dOrds->count();
            $dTotSales = (float) $dOrds->sum('total');

            $dailyRows[] = [
                'date' => $ds,
                'label' => $d->format('M j, Y'),
                'short' => $d->format('M j'),
                'day' => $d->format('D'),
                'bc_sent' => $dBcSent,
                'bc_with_orders' => $dBcWithOrd,
                'bc_hit_rate' => $dBcSent > 0 ? $dBcWithOrd / $dBcSent : null,
                'bc_delivered' => (int) $dBcs->sum('delivered'),
                'bc_phones' => (int) $dBcs->sum('phone_count'),
                'bc_orders' => $dBcOrd,
                'seq_orders' => $dSeqOrd,
                'ai_orders' => $dAi,
                'agent_orders' => $dAgOrd,
                'organic_orders' => $dOrgOrd,
                'total_orders' => $dTotOrd,
                'total_sales' => $dTotSales,
            ];

            $chartLabels[] = $d->format('M j');
            $chartSeries['botcake_ai'][] = $dAi;
            $chartSeries['broadcast'][] = $dBcOrd;
            $chartSeries['sequence'][] = $dSeqOrd;
            $chartSeries['agent'][] = $dAgOrd;
            $chartSeries['organic'][] = $dOrgOrd;
            $chartSales[] = $dTotSales;
        }

        return [
            'days' => $spanDays,
            'broadcast_summary' => $broadcastSummary,
            'sequence_summary' => $sequenceSummary,
            'channel_summary' => $channelSummary,
            'page_rows' => $pageRows,
            'product_rows' => $productRows,
            'team_rows' => $teamRows,
            'daily_rows' => array_reverse($dailyRows),
            'chart' => [
                'mode' => 'daily',
                'subtitle' => "{$spanDays}-day conversion & revenue timeline",
                'labels' => $chartLabels,
                'series' => $chartSeries,
                'sales' => $chartSales,
            ],
            'broadcasts' => $broadcasts,
            'sequences' => $sequences,
        ];
    }

    public function orderList(array $filters, int $limit = 500): Collection
    {
        $cols = [
            'id', 'page_id', 'page_name', 'conversation_id', 'psid', 'phone', 'customer_name',
            'total', 'status', 'status_name', 'is_valid', 'ordered_at', 'items_summary',
            'source_type', 'source_id', 'source_name', 'assisted_type', 'assisted_id', 'assisted_name', 'closed_by',
        ];
        $q = $this->orders()->select($cols)->orderByDesc('ordered_at');

        if (! empty($filters['source_type'])) {
            $col = ! empty($filters['assisted']) ? 'assisted_type' : 'source_type';
            if ($filters['source_type'] === 'pending') {
                $q->whereNull('source_type');
            } else {
                $q->where($col, $filters['source_type']);
            }
        }
        if (! empty($filters['source_id'])) {
            $col = ! empty($filters['assisted']) ? 'assisted_id' : 'source_id';
            $q->where($col, $filters['source_id']);
            if (($filters['source_type'] ?? null) === 'broadcast') {
                $typeCol = ! empty($filters['assisted']) ? 'assisted_type' : 'source_type';
                $q = $this->scopePages(PosOrder::select($cols))->where($typeCol, 'broadcast')
                    ->where($col, $filters['source_id'])->orderByDesc('ordered_at');
            }
        }
        if (isset($filters['valid']) && $filters['valid'] !== '') {
            $q->where('is_valid', (bool) $filters['valid']);
        }

        return $q->limit($limit)->get();
    }
}
