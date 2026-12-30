<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use App\Services\LeadWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A customer who has no GST, existing loan, machinery or collateral must not leave the lead stuck. */
class OptionalCustomerDetailsTest extends TestCase
{
    use RefreshDatabase;

    private function pendingPerTab(array $lead = [], array $dpr = []): array
    {
        \Illuminate\Support\Facades\Storage::fake('public'); // no generated DPR on disk
        $this->actingAs(User::factory()->create()); // creating a lead logs who did it
        $lead = Lead::create(array_merge([
            'name' => 'Optional Case', 'mobile_number' => '+919825000009', 'status' => 'new',
            'business_name' => 'Shop', 'business_address' => 'Amreli', 'business_activity' => 'Trading', 'no_of_manpower' => '2',
            'gst_applicable' => 'Yes', 'gst_number' => '24ABCDE1234F1Z5',
            'required_loan_amount' => '500000', 'cc_amount' => '200000', 'term_loan_amount' => '300000',
        ], $lead));
        $lead->dprReport()->create(array_merge([
            'firm_name' => 'Shop', 'applicant_name' => 'Owner', 'activity' => 'Trading', 'term_required' => '300000',
            'cost_working_capital' => '500000', 'fin_promoter_capital' => '100000',
            'financials' => ['sales' => ['p1' => '1000']], 'saved_at' => now(),
        ], $dpr));

        return collect(app(LeadWorkflow::class)->tabProgress($lead->fresh(), ['business_details', 'loan_details', 'dpr']))
            ->pluck('pending', 'key')->all();
    }

    public static function customers(): array
    {
        // [lead, dpr, pending: business, loan, dpr (the ungenerated DPR document always counts as 1)]
        return [
            'nothing optional entered' => [[], [], 0, 0, 1],
            'not GST registered' => [['gst_applicable' => 'No', 'gst_number' => null], [], 0, 0, 1],
            'GST registered but number missing' => [['gst_number' => null], [], 1, 0, 1],
            'GST not answered' => [['gst_applicable' => null, 'gst_number' => null], [], 1, 0, 1],
            'only CC' => [['term_loan_amount' => null], [], 0, 0, 1],
            'only term loan' => [['cc_amount' => null], [], 0, 0, 1],
            // The DPR takes its required amounts from these two, so it waits as well.
            'neither CC nor term loan' => [['cc_amount' => null, 'term_loan_amount' => null], [], 0, 2, 2],
            'machinery cost without its quotation' => [[], ['cost_machinery' => '800000'], 0, 0, 2],
        ];
    }

    #[DataProvider('customers')]
    public function test_only_what_applies_to_the_customer_is_pending(array $lead, array $dpr, int $business, int $loan, int $dprPending): void
    {
        $pending = $this->pendingPerTab($lead, $dpr);

        $this->assertSame([$business, $loan, $dprPending], [$pending['business_details'], $pending['loan_details'], $pending['dpr']]);
    }
}
