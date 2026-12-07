@props(['from', 'to', 'align' => 'left'])
@php
    use Illuminate\Support\Carbon;

    $tz = config('kpi.timezone', 'Asia/Manila');
    $now = now($tz);
    $todayStr = $now->toDateString();

    $presets = [
        ['Today', $todayStr, $todayStr],
        ['Yesterday', $now->copy()->subDay()->toDateString(), $now->copy()->subDay()->toDateString()],
        ['Last 3 days', $now->copy()->subDays(2)->toDateString(), $todayStr],
        ['Last 7 days', $now->copy()->subDays(6)->toDateString(), $todayStr],
        ['Last 10 days', $now->copy()->subDays(9)->toDateString(), $todayStr],
        ['Last 14 days', $now->copy()->subDays(13)->toDateString(), $todayStr],
        ['Last 30 days', $now->copy()->subDays(29)->toDateString(), $todayStr],
        ['Last 60 days', $now->copy()->subDays(59)->toDateString(), $todayStr],
        ['Last 90 days', $now->copy()->subDays(89)->toDateString(), $todayStr],
        ['This week', $now->copy()->startOfWeek(Carbon::SUNDAY)->toDateString(), $todayStr],
        ['This month', $now->copy()->startOfMonth()->toDateString(), $todayStr],
        ['Last month', $now->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $now->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
    ];

    try {
        $fromC = Carbon::parse($from, $tz);
        $toC = Carbon::parse($to, $tz);
    } catch (\Throwable) {
        $fromC = $now->copy();
        $toC = $now->copy();
    }

    if ($fromC->toDateString() === $toC->toDateString()) {
        $label = $fromC->format('M j, Y');
    } elseif ($fromC->year === $toC->year) {
        $label = $fromC->format('M j').' – '.$toC->format('M j, Y');
    } else {
        $label = $fromC->format('M j, Y').' – '.$toC->format('M j, Y');
    }

    $activePreset = collect($presets)->first(fn ($p) => $p[1] === $fromC->toDateString() && $p[2] === $toC->toDateString())[0] ?? null;
@endphp

<div class="relative" data-drp
     data-from="{{ $fromC->toDateString() }}"
     data-to="{{ $toC->toDateString() }}"
     data-today="{{ $todayStr }}">
    <button type="button" data-drp-toggle aria-haspopup="dialog" aria-expanded="false"
            class="field flex items-center gap-2 cursor-pointer whitespace-nowrap">
        <x-icon name="calendar" class="size-3.5 text-muted shrink-0"/>
        <span class="num font-semibold text-ink">{{ $label }}</span>
        @if ($activePreset)
            <span class="pill !px-1.5 !py-0 bg-primary-soft text-primary">{{ $activePreset }}</span>
        @endif
        <x-icon name="chevron-down" data-drp-chevron class="size-3.5 text-muted shrink-0 transition-transform duration-200"/>
    </button>

    <div data-drp-panel role="dialog" aria-label="Select date range"
         class="hidden absolute {{ $align === 'right' ? 'right-0' : 'left-0' }} mt-1.5 z-50 w-[min(96vw,720px)] rounded-2xl bg-white border border-line shadow-xl overflow-hidden">
        <div class="flex flex-col sm:flex-row">
            <div class="sm:w-40 shrink-0 border-b sm:border-b-0 sm:border-r border-line p-3 bg-slate-50/50">
                <div class="px-2 pb-2 text-[10px] font-semibold uppercase tracking-wider text-slate-400">Quick Select</div>
                <div class="flex flex-wrap sm:flex-col gap-0.5">
                    @foreach ($presets as [$pLabel, $pFrom, $pTo])
                        @php $isActive = $activePreset === $pLabel; @endphp
                        <button type="button" data-drp-preset data-from="{{ $pFrom }}" data-to="{{ $pTo }}"
                                @class([
                                    'text-left px-2.5 py-1.5 rounded-lg text-xs cursor-pointer transition-colors whitespace-nowrap',
                                    'bg-primary-soft text-primary font-semibold' => $isActive,
                                    'text-ink font-medium hover:bg-slate-100' => ! $isActive,
                                ])>{{ $pLabel }}</button>
                    @endforeach
                </div>
            </div>

            <div class="flex-1 p-4 min-w-0">
                <div data-drp-calendars class="grid sm:grid-cols-2 gap-6"></div>
                <div class="mt-4 pt-3 border-t border-line flex flex-wrap items-center justify-between gap-3">
                    <span data-drp-summary class="text-xs text-muted num"></span>
                    <div class="flex items-center gap-2">
                        <button type="button" data-drp-cancel class="btn-ghost">Cancel</button>
                        <button type="button" data-drp-apply class="btn-primary">Apply</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
