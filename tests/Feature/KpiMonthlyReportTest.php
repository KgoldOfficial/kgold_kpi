<?php

namespace Tests\Feature;

use App\Models\Broadcast;
use App\Models\Page;
use App\Models\PosOrder;
use App\Models\Sequence;
use App\Models\SequenceStep;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class KpiMonthlyReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (empty(config('app.key'))) {
            config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        }
    }

    private function seedKpiFixture(): array
    {
        $tz = config('kpi.timezone', 'Asia/Manila');
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:30:00', $tz));

        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $member = User::factory()->create(['name' => 'Ana Member', 'role' => 'member', 'is_active' => true]);

        $pageA = Page::create([
            'fb_page_id' => '1001',
            'name' => 'Brusko Lakas Page',
            'product' => 'Brusko Capsule',
            'team' => 'Ana Member',
            'active' => true,
        ]);
        $pageB = Page::create([
            'fb_page_id' => '1002',
            'name' => 'Herbal Glow Page',
            'product' => 'Herbal Glow',
            'team' => 'Team Beta',
            'active' => true,
        ]);

        $member->pages()->attach([$pageA->id]);

        // 3 broadcasts on Page A, 1 broadcast on Page B inside the 30-day window
        $bcDirect = Broadcast::create([
            'id' => 501,
            'page_id' => '1001',
            'name' => 'Within Winning Promo 1',
            'status' => 'FINISHED',
            'send_method' => 'utility_message',
            'sent_at' => Carbon::parse('2026-11-20 09:00:00', $tz)->utc(),
            'targeted' => 1000,
            'delivered' => 900,
            'failed' => 100,
            'phone_count' => 25,
        ]);

        $bcAssisted = Broadcast::create([
            'id' => 502,
            'page_id' => '1001',
            'name' => 'Esmeringhoy Followup',
            'status' => 'FINISHED',
            'send_method' => 'utility_message',
            'sent_at' => Carbon::parse('2026-12-01 14:00:00', $tz)->utc(),
            'targeted' => 500,
            'delivered' => 450,
            'failed' => 50,
            'phone_count' => 12,
        ]);

        $bcZero = Broadcast::create([
            'id' => 503,
            'page_id' => '1001',
            'name' => 'Broadcast Teaser Zero',
            'status' => 'FINISHED',
            'send_method' => 'utility_message',
            'sent_at' => Carbon::parse('2026-12-03 10:00:00', $tz)->utc(),
            'targeted' => 300,
            'delivered' => 280,
            'failed' => 20,
            'phone_count' => 0,
        ]);

        Broadcast::create([
            'id' => 504,
            'page_id' => '1002',
            'name' => 'Herbal Blast Winner',
            'status' => 'FINISHED',
            'send_method' => 'utility_message',
            'sent_at' => Carbon::parse('2026-12-05 11:00:00', $tz)->utc(),
            'targeted' => 400,
            'delivered' => 380,
            'failed' => 20,
            'phone_count' => 8,
        ]);

        // Sequences: 2 on Page A (1 converting, 1 zero), 1 on Page B (converting via AI assist)
        $seqConverting = Sequence::create([
            'id' => 701,
            'page_id' => '1001',
            'name' => '3-Day Nurture Sequence',
            'steps_count' => 3,
            'published_steps' => 3,
            'subscribers' => 600,
        ]);
        SequenceStep::create([
            'id' => 7011,
            'sequence_id' => $seqConverting->id,
            'position' => 1,
            'name' => 'Step 1',
            'sends' => 600,
            'delivery' => 580,
            'seen' => 400,
            'phone_count' => 18,
        ]);

        Sequence::create([
            'id' => 702,
            'page_id' => '1001',
            'name' => 'Cold Sequence Zero',
            'steps_count' => 2,
            'published_steps' => 2,
            'subscribers' => 150,
        ]);

        Sequence::create([
            'id' => 703,
            'page_id' => '1002',
            'name' => 'Herbal Upsell Sequence',
            'steps_count' => 2,
            'published_steps' => 2,
            'subscribers' => 220,
        ]);

        // POS Orders
        PosOrder::create([
            'id' => 9001,
            'page_id' => '1001',
            'page_name' => $pageA->name,
            'customer_name' => 'Juan Dela Cruz',
            'phone' => '09171111111',
            'total' => 1299,
            'status' => 1,
            'status_name' => 'Confirmed',
            'is_valid' => true,
            'ordered_at' => Carbon::parse('2026-11-20 12:00:00', $tz)->utc(),
            'source_type' => 'broadcast',
            'source_id' => $bcDirect->id,
            'source_name' => $bcDirect->name,
        ]);

        PosOrder::create([
            'id' => 9002,
            'page_id' => '1001',
            'page_name' => $pageA->name,
            'customer_name' => 'Maria Santos',
            'phone' => '09172222222',
            'total' => 1599,
            'status' => 1,
            'status_name' => 'Confirmed',
            'is_valid' => true,
            'ordered_at' => Carbon::parse('2026-12-01 16:30:00', $tz)->utc(),
            'source_type' => 'botcake_ai',
            'source_name' => 'Botcake AI',
            'assisted_type' => 'broadcast',
            'assisted_id' => $bcAssisted->id,
            'assisted_name' => $bcAssisted->name,
            'closed_by' => 'BotcakeAI',
        ]);

        PosOrder::create([
            'id' => 9003,
            'page_id' => '1001',
            'page_name' => $pageA->name,
            'customer_name' => 'Pedro Reyes',
            'phone' => '09173333333',
            'total' => 999,
            'status' => 1,
            'status_name' => 'Confirmed',
            'is_valid' => true,
            'ordered_at' => Carbon::parse('2026-12-04 15:00:00', $tz)->utc(),
            'source_type' => 'sequence',
            'source_id' => $seqConverting->id,
            'source_name' => $seqConverting->name,
        ]);

        PosOrder::create([
            'id' => 9004,
            'page_id' => '1002',
            'page_name' => $pageB->name,
            'customer_name' => 'Liza Soberano',
            'phone' => '09174444444',
            'total' => 1899,
            'status' => 1,
            'status_name' => 'Confirmed',
            'is_valid' => true,
            'ordered_at' => Carbon::parse('2026-12-05 13:00:00', $tz)->utc(),
            'source_type' => 'broadcast',
            'source_id' => 504,
            'source_name' => 'Herbal Blast Winner',
        ]);

        PosOrder::create([
            'id' => 9005,
            'page_id' => '1002',
            'page_name' => $pageB->name,
            'customer_name' => 'Carlo Aquino',
            'phone' => '09175555555',
            'total' => 1499,
            'status' => 1,
            'status_name' => 'Confirmed',
            'is_valid' => true,
            'ordered_at' => Carbon::parse('2026-12-06 10:00:00', $tz)->utc(),
            'source_type' => 'botcake_ai',
            'source_name' => 'Botcake AI',
            'assisted_type' => 'sequence',
            'assisted_id' => 703,
            'assisted_name' => 'Herbal Upsell Sequence',
            'closed_by' => 'BotcakeAI',
        ]);

        PosOrder::create([
            'id' => 9006,
            'page_id' => '1001',
            'page_name' => $pageA->name,
            'customer_name' => 'Canceled Buyer',
            'phone' => '09176666666',
            'total' => 999,
            'status' => 7,
            'status_name' => 'Canceled',
            'is_valid' => false,
            'ordered_at' => Carbon::parse('2026-12-06 11:00:00', $tz)->utc(),
        ]);

        return compact('admin', 'member', 'pageA', 'pageB', 'bcZero');
    }

    public function test_reports_page_defaults_to_last_30_days_and_computes_conversion_counts(): void
    {
        ['admin' => $admin] = $this->seedKpiFixture();

        $res = $this->actingAs($admin)->get(route('reports'));

        $res->assertOk();
        $res->assertViewHas('from', '2026-11-08');
        $res->assertViewHas('to', '2026-12-07');

        $reportData = $res->viewData('reportData');
        $this->assertSame(30, $reportData['days']);

        // 4 total broadcasts sent across both pages; 3 converted (501 direct, 502 AI-assisted, 504 direct), 1 had 0 orders (503)
        $bcSum = $reportData['broadcast_summary'];
        $this->assertSame(4, $bcSum['total_sent']);
        $this->assertSame(3, $bcSum['with_orders']);
        $this->assertSame(2, $bcSum['with_direct_orders']);
        $this->assertSame(1, $bcSum['with_assisted_orders']);
        $this->assertSame(1, $bcSum['without_orders']);
        $this->assertEqualsWithDelta(0.75, $bcSum['hit_rate'], 0.001);
        $this->assertSame(3, $bcSum['total_orders']);

        // 3 active sequences; 2 converted (701 direct, 703 AI-assisted), 1 had 0 orders (702)
        $seqSum = $reportData['sequence_summary'];
        $this->assertSame(3, $seqSum['total_active']);
        $this->assertSame(2, $seqSum['with_orders']);
        $this->assertSame(1, $seqSum['without_orders']);
        $this->assertSame(2, $seqSum['total_orders']);

        // Store POS summary
        $chSum = $reportData['channel_summary'];
        $this->assertSame(5, $chSum['total_orders']);
        $this->assertSame(2, $chSum['ai_orders']);
        $this->assertSame(1, $chSum['ai_assisted_by_broadcast']);
        $this->assertSame(1, $chSum['ai_assisted_by_sequence']);
        $this->assertSame(1, $chSum['canceled']);
    }

    public function test_reports_page_supports_month_selector_and_order_conversion_filters(): void
    {
        ['admin' => $admin] = $this->seedKpiFixture();

        // Filter to November 2026 + with_orders only
        $novRes = $this->actingAs($admin)->get(route('reports', [
            'month' => '2026-11',
            'order_filter' => 'with_orders',
        ]));

        $novRes->assertOk();
        $novRes->assertViewHas('from', '2026-11-01');
        $novRes->assertViewHas('to', '2026-11-30');
        $this->assertCount(1, $novRes->viewData('filteredBroadcasts'));
        $this->assertSame(501, $novRes->viewData('filteredBroadcasts')->first()->id);

        // Filter to 0 Orders across full 30 days
        $zeroRes = $this->actingAs($admin)->get(route('reports', [
            'order_filter' => 'no_orders',
        ]));

        $zeroRes->assertOk();
        $this->assertCount(1, $zeroRes->viewData('filteredBroadcasts'));
        $this->assertSame(503, $zeroRes->viewData('filteredBroadcasts')->first()->id);
        $this->assertCount(1, $zeroRes->viewData('filteredSequences'));
        $this->assertSame(702, $zeroRes->viewData('filteredSequences')->first()->id);
    }

    public function test_member_only_sees_assigned_pages_in_monthly_report(): void
    {
        ['member' => $member] = $this->seedKpiFixture();

        $res = $this->actingAs($member)->get(route('reports'));
        $res->assertOk();

        $reportData = $res->viewData('reportData');
        // Member is only assigned Page A (1001): 3 broadcasts (2 with orders), 2 sequences (1 with orders), 3 valid orders
        $this->assertSame(3, $reportData['broadcast_summary']['total_sent']);
        $this->assertSame(2, $reportData['broadcast_summary']['with_orders']);
        $this->assertSame(2, $reportData['sequence_summary']['total_active']);
        $this->assertSame(1, $reportData['sequence_summary']['with_orders']);
        $this->assertSame(3, $reportData['channel_summary']['total_orders']);
    }

    public function test_date_range_picker_renders_quick_select_presets_and_custom_range(): void
    {
        ['admin' => $admin] = $this->seedKpiFixture();

        $res = $this->actingAs($admin)->get(route('reports', ['from' => '2026-11-15', 'to' => '2026-12-02']));
        $res->assertOk();
        $res->assertViewHas('from', '2026-11-15');
        $res->assertViewHas('to', '2026-12-02');
        $res->assertSee('data-drp', false);
        $res->assertSee('Nov 15 – Dec 2, 2026');
        foreach (['Last 3 days', 'Last 10 days', 'Last 14 days', 'Last 60 days', 'Last 90 days', 'This week', 'Last month'] as $label) {
            $res->assertSee($label);
        }
        $res->assertSee('data-from="2026-09-09" data-to="2026-12-07"', false);
        $this->assertSame(18, $res->viewData('reportData')['days']);

        $this->actingAs($admin)
            ->get(route('dashboard', ['from' => '2026-12-01', 'to' => '2026-12-07']))
            ->assertOk()
            ->assertSee('Last 7 days');
    }

    public function test_csv_exports_and_pdf_download_work_cleanly(): void
    {
        ['admin' => $admin] = $this->seedKpiFixture();

        foreach (['broadcasts', 'sequences', 'pages', 'daily'] as $section) {
            $csvRes = $this->actingAs($admin)->get(route('reports.export', [
                'section' => $section,
                'order_filter' => 'with_orders',
            ]));
            $csvRes->assertOk();
            $this->assertStringContainsString('text/csv', (string) $csvRes->headers->get('Content-Type'));
            $this->assertNotEmpty($csvRes->streamedContent());
        }

        $pdfRes = $this->actingAs($admin)->get(route('reports.pdf'));
        $pdfRes->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfRes->headers->get('Content-Type'));

        // Also verify updated /broadcasts and /sequences pages render cleanly with 30D filter
        $this->actingAs($admin)->get(route('broadcasts', ['from' => '2026-11-08', 'to' => '2026-12-07']))->assertOk();
        $this->actingAs($admin)->get(route('sequences', ['from' => '2026-11-08', 'to' => '2026-12-07']))->assertOk();
    }
}
