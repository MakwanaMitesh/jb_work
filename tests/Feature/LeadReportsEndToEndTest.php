<?php

namespace Tests\Feature;

use App\Models\Bank;
use App\Models\City;
use App\Models\CustomerConstitution;
use App\Models\Lead;
use App\Models\LoanProduct;
use App\Models\LoanProductConstitution;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use DOMDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;
use ZipArchive;

/**
 * End-to-end: create a Lead through the real Create Lead form (every report tab
 * filled in), then generate + download every report and inspect the files.
 *
 * Runs against a throw-away storage folder so real storage/app/public files
 * are never overwritten. Set REPORT_EXPORT_DIR to also copy every downloaded
 * file there (e.g. ~/Downloads/...) for manual inspection.
 */
class LeadReportsEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private LoanProduct $businessLoan;
    private CustomerConstitution $proprietorship;
    private City $city;
    private Bank $sbi;
    private string $storageRoot;

    /** Demo values in the master templates that must never reach a generated file. */
    private const TEMPLATE_DEMO_TEXT = [
        'cma' => ['R R ENTERPRISE', 'BHAVESHKUMAR RAVJIBHAI SOJITRA'],
        'dpr' => ['KIRTI MINI OIL MILL', 'PANTH CREATION'],
        'or' => ['SALIM FIROZBHAI LAGADIYA', 'FIROZ NAZARALI LAGADIYA'],
        'ss' => ['SUVARN SALES AGENCY'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Isolated storage: generators write via storage_path(), downloads read via the disks.
        $this->storageRoot = sys_get_temp_dir() . '/jb_e2e_' . uniqid();
        File::makeDirectory($this->storageRoot . '/app/public', 0755, true);
        $this->app->useStoragePath($this->storageRoot);
        config([
            'filesystems.disks.public.root' => $this->storageRoot . '/app/public',
            'filesystems.disks.local.root' => $this->storageRoot . '/app/private',
        ]);
        Storage::forgetDisk(['public', 'local']);

        $this->seed(DatabaseSeeder::class);

        $this->admin = User::where('email', 'admin@gmail.com')->first()
            ?? tap(User::factory()->create(), fn (User $u) => $u->assignRole('Admin'));

        $this->businessLoan = LoanProduct::firstOrCreate(['code' => 'BL'], ['name' => 'Business Loan', 'status' => 'active']);
        $this->proprietorship = CustomerConstitution::firstOrCreate(['code' => 'PROP'], ['name' => 'Proprietorship', 'status' => 'active']);
        LoanProductConstitution::firstOrCreate([
            'loan_product_id' => $this->businessLoan->id,
            'constitution_id' => $this->proprietorship->id,
        ], ['status' => 'active']);
        $this->city = City::firstOrCreate(['name' => 'Surat'], ['status' => 'active']);
        $this->sbi = Bank::firstOrCreate(['name' => 'State Bank of India'], ['status' => 'active']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storageRoot);
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Payloads
    // ------------------------------------------------------------------

    private function fullPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            // Details sheet
            'name' => 'Rameshbhai Kantilal Patel',
            'business_name' => 'Patel Precision Engineering',
            'firm_name' => 'Patel Precision Engineering',
            'email' => 'ramesh.patel@example.com',
            'mobile_number' => '+919825012345',
            'alternate_mobile_number' => '+919825012346',
            'date_of_birth' => '1980-06-15',
            'place_of_birth' => 'Navsari',
            'occupation' => 'Business',
            'gender' => 'Male',
            'address' => '12, Shanti Kunj Society, Adajan, Surat - 395009',
            'business_address' => 'Plot 45, Sachin GIDC, Surat - 394230',
            'aadhar_card' => '456789012345',
            'pan_card' => 'ABCPP1234K',
            'udyam_registration' => 'UDYAM-GJ-22-0012345',
            'fssai_license' => '',
            'education' => 'B.E. Mechanical',
            'mother_name' => 'Savitaben Patel',
            'father_full_name' => 'Kantilal Patel',
            'relationship' => 'Son',
            'introduction' => 'Second-generation entrepreneur running a CNC job shop since 2010.',
            'gst_applicable' => 'Yes',
            'gst_number' => '24ABCPP1234K1Z5',
            'business_activity' => 'CNC Job Work',
            'business_experience' => '15 Years',
            'no_of_manpower' => '18',
            'business_location' => 'Sachin GIDC, Surat',
            'area_of_premises' => '4500 sq.ft.',
            'land_and_factory_building' => 'Leased industrial shed with RCC roof',
            'connectivity' => 'Near NH-48',
            'required_loan_amount' => '7500000',
            'cc_amount' => '2500000',
            'cc_details' => 'Stock of raw material and finished goods',
            'term_loan_amount' => '5000000',
            'term_loan_machinery_details' => 'One VMC and one CNC lathe',
            'bank_id' => $this->sbi->id,
            'loan_product_id' => $this->businessLoan->id,
            'constitution_id' => $this->proprietorship->id,
            'city_id' => $this->city->id,
            'source' => 'Walk-in',
            'status' => 'new',
            'notes' => 'E2E test lead',
            'bank_details' => [[
                'bank_name' => 'State Bank of India',
                'account_number' => '30123456789',
                'account_type' => 'Current',
                'ifsc_code' => 'SBIN0003321',
            ]],
            'current_loans' => [[
                'bank_name' => 'HDFC Bank', 'loan_type' => 'Vehicle Loan', 'loan_amount' => '800000',
                'disburse_date' => '2024-01-10', 'emi' => '17500', 'outstanding_amount' => '450000', 'tenure' => '60',
            ]],
            'bank_loan_details' => [
                'branch_name' => 'SBI Sachin GIDC Branch',
                'business_years' => '15 Years',
                'inspection_remarks' => 'Unit visited; machines running.',
            ],

            // CMA tab
            'cma' => [
                'firm_name' => 'Patel Precision Engineering',
                'proprietor_name' => 'Rameshbhai Kantilal Patel',
                'activity' => 'CNC Job Work',
                'pan' => 'ABCPP1234K',
                'udyam_no' => 'UDYAM-GJ-22-0012345',
                'mobile' => '+919825012345',
                'email' => 'ramesh.patel@example.com',
                'address' => 'Plot 45, Sachin GIDC, Surat - 394230',
                'business_experience' => '15 Years',
                'area_of_operation' => 'South Gujarat',
                'manpower' => '18',
                'space' => '4500 sq.ft.',
                'connectivity' => 'Near NH-48',
                'location' => 'Sachin GIDC',
                'electricity_water' => 'Available',
                'existing_facility' => 'SBI CC 25 Lakh',
            ],

            // DPR tab
            'dpr' => [
                'firm_name' => 'Patel Precision Engineering',
                'applicant_name' => 'Rameshbhai Kantilal Patel',
                'activity' => 'CNC Job Work',
                'term_required' => '50,00,000',
                'cc_required' => '25,00,000',
                'cost_machinery' => '55,00,000',
                'fin_promoter_capital' => '5,00,000',
                'machinery' => [
                    ['particulars' => 'Vertical Machining Centre', 'qty' => '1', 'amount' => '35,00,000'],
                    ['particulars' => 'CNC Turning Lathe', 'qty' => '1', 'amount' => '20,00,000'],
                ],
                'collateral' => [
                    ['type' => 'Residential', 'address' => '12, Shanti Kunj Society, Adajan', 'value' => '80,00,000'],
                ],
                'financials' => [
                    'sales' => ['p1' => '1,20,00,000', 'p2' => '1,45,00,000', 'p3' => '1,70,00,000'],
                    'net_profit' => ['p1' => '9,00,000', 'p2' => '11,50,000', 'p3' => '13,00,000'],
                ],
            ],

            // SBI Stock Statement tab
            'ss' => [
                'statement_date' => '2026-11-30',
                'company_name' => 'Patel Precision Engineering',
                'cc_limit' => '25,00,000',
                'place' => 'Surat',
                'items' => [
                    ['name' => 'MS Round Bar', 'opening_qty' => 100, 'opening_rate' => 650, 'in_qty' => 40, 'in_rate' => 660, 'out_qty' => 60, 'out_rate' => 900],
                    ['name' => 'Finished Shafts', 'opening_qty' => 500, 'opening_rate' => 180, 'in_qty' => 300, 'in_rate' => 185, 'out_qty' => 450, 'out_rate' => 260],
                ],
                'debtor_name' => 'Gujarat Auto Parts',
                'debtor_number' => 3,
                'debtor_amount' => 480000,
                'margin_stock' => 25,
            ],

            // Opinion Report tab
            'opr' => [
                'deponent_name' => 'Rameshbhai Kantilal Patel',
                'father_name' => 'Kantilal Patel',
                'relationship' => 'Son',
                'date_of_birth' => '1980-06-15',
                'place_of_birth' => 'Navsari',
                'borrower_name' => 'Patel Precision Engineering',
                'income_per_month' => '1,25,000',
                'properties' => [[
                    'place' => 'Adajan, Surat', 'ownership_origin' => 'Self acquired', 'ownership_type' => 'Individual name',
                    'encumbered' => 'No', 'extent_acres' => '0.05', 'market_value' => '80,00,000', 'case_suit' => 'No',
                    'land_type' => 'Non agricultural', 'ceiling' => 'Does not come in ceiling area',
                ]],
                'family_members' => [
                    ['name' => 'Meenaben Patel', 'date_of_birth' => '1983-02-20', 'occupation' => 'Housewife', 'relation' => 'Wife'],
                ],
            ],

            // Application Form tab
            'af' => [
                'enterprise_name' => 'Patel Precision Engineering',
                'applicant_name' => 'Rameshbhai Kantilal Patel',
                'constitution' => 'Proprietary',
                'category' => 'Tarun',
                'pincode' => '394230',
                'state' => 'Gujarat',
                'business_premises' => 'Rented',
                'pan_din_number' => 'ABCPP1234K',
                'sex' => 'M',
                // Linked fields the browser form auto-fills from the Details sheet.
                'business_address' => 'Plot 45, Sachin GIDC, Surat - 394230',
                'registered_office_address' => 'Plot 45, Sachin GIDC, Surat - 394230',
                'residential_address' => '12, Shanti Kunj Society, Adajan, Surat - 395009',
                'mobile_number' => '+919825012345',
                'email' => 'ramesh.patel@example.com',
            ],
        ], $overrides);
    }

    private function createLeadViaForm(array $payload): Lead
    {
        $before = Lead::max('id') ?? 0;
        $response = $this->actingAs($this->admin)->post(route('admin.leads.store'), $payload);
        $response->assertSessionHasNoErrors();
        $response->assertRedirect();

        $lead = Lead::where('id', '>', $before)->latest('id')->first();
        $this->assertNotNull($lead, 'Lead was not created by the Create Lead form.');

        return $lead->fresh();
    }

    // ------------------------------------------------------------------
    // File helpers
    // ------------------------------------------------------------------

    private function downloadBytes($response): string
    {
        $base = $response->baseResponse;
        if ($base instanceof StreamedResponse) {
            return $response->streamedContent();
        }
        if ($base instanceof BinaryFileResponse) {
            return file_get_contents($base->getFile()->getPathname());
        }

        return (string) $base->getContent();
    }

    private function export(string $relative, string $bytes): void
    {
        $dir = getenv('REPORT_EXPORT_DIR');
        if (! $dir) {
            return;
        }
        $target = rtrim($dir, '/') . '/' . $relative;
        File::ensureDirectoryExists(dirname($target));
        file_put_contents($target, $bytes);
    }

    /**
     * Opens an OOXML (xlsx/docx) file, asserts the package is intact and every XML part
     * is well-formed (Excel/Word refuse to open the file otherwise), and returns all text.
     */
    private function assertValidOfficeFile(string $bytes, string $requiredPart, string $label): string
    {
        $this->assertSame("PK\x03\x04", substr($bytes, 0, 4), "$label is not a ZIP/OOXML file.");

        $tmp = tempnam(sys_get_temp_dir(), 'ooxml_');
        file_put_contents($tmp, $bytes);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmp, ZipArchive::CHECKCONS) === true, "$label ZIP package is corrupt.");
        $this->assertNotFalse($zip->locateName($requiredPart), "$label is missing $requiredPart.");

        $text = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (! preg_match('/\.(xml|rels)$/', $name)) {
                continue;
            }
            $xml = $zip->getFromIndex($i);
            $dom = new DOMDocument();
            $ok = @$dom->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE);
            $this->assertTrue($ok, "$label: XML part $name is not well-formed (file would not open in Office).");
            $text .= ' ' . $dom->textContent;
        }
        $zip->close();
        unlink($tmp);

        return $text;
    }

    private function assertValidPdf(string $bytes, string $label): void
    {
        $this->assertStringStartsWith('%PDF-', $bytes, "$label is not a PDF.");
        $this->assertStringContainsString('%%EOF', substr($bytes, -1024), "$label PDF is truncated.");
        $this->assertGreaterThan(2000, strlen($bytes), "$label PDF is suspiciously small.");
    }

    private function assertAttachment($response, string $expectedName): void
    {
        $response->assertOk();
        $disposition = (string) $response->headers->get('content-disposition');
        $this->assertStringContainsString('attachment', $disposition);
        $this->assertStringContainsString($expectedName, $disposition);
    }

    /** Generate (POST) then download (GET) one report; returns the downloaded bytes. */
    private function generateAndDownload(Lead $lead, string $generateRoute, string $downloadRoute, string $fileName): string
    {
        $this->actingAs($this->admin)
            ->post(route($generateRoute, $lead))
            ->assertRedirect()
            ->assertSessionHas('success');

        $response = $this->actingAs($this->admin)->get(route($downloadRoute, $lead));
        $this->assertAttachment($response, $fileName);

        return $this->downloadBytes($response);
    }

    // ------------------------------------------------------------------
    // TC-01 … TC-03: create lead + every report, full data
    // ------------------------------------------------------------------

    public function test_tc01_create_lead_with_every_tab_saves_lead_and_all_tab_records(): void
    {
        $lead = $this->createLeadViaForm($this->fullPayload());

        $this->assertSame('Rameshbhai Kantilal Patel', $lead->name);
        $this->assertSame('ABCPP1234K', $lead->pan_card);
        $this->assertNotNull($lead->cmaProfile?->saved_at, 'CMA tab not saved.');
        $this->assertNotNull($lead->dprReport?->saved_at, 'DPR tab not saved.');
        $this->assertNotNull($lead->stockStatement?->saved_at, 'Stock Statement tab not saved.');
        $this->assertNotNull($lead->opinionReport?->saved_at, 'Opinion Report tab not saved.');
        $this->assertNotNull($lead->applicationForm?->saved_at, 'Application Form tab not saved.');

        $this->actingAs($this->admin)->get(route('admin.leads.show', $lead))->assertOk()->assertSee('Rameshbhai Kantilal Patel');
        $this->actingAs($this->admin)->get(route('admin.leads.edit', $lead))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.leads.index'))->assertOk()->assertSee('Rameshbhai Kantilal Patel');
    }

    public function test_tc02_every_report_generates_downloads_and_contains_the_lead_data(): void
    {
        $lead = $this->createLeadViaForm($this->fullPayload());
        $id = $lead->id;

        // CMA (Excel)
        $bytes = $this->generateAndDownload($lead, 'admin.leads.cma.generate', 'admin.leads.cma.download', "CMA_$id.xlsx");
        $text = $this->assertValidOfficeFile($bytes, 'xl/workbook.xml', 'CMA');
        $this->assertStringContainsString('Patel Precision Engineering', $text);
        $this->assertStringContainsString('ABCPP1234K', $text);
        foreach (self::TEMPLATE_DEMO_TEXT['cma'] as $demo) {
            $this->assertStringNotContainsString($demo, $text, "CMA still contains template demo text '$demo'.");
        }
        $this->export("CMA_$id.xlsx", $bytes);

        // DPR (Word)
        $bytes = $this->generateAndDownload($lead, 'admin.leads.dpr.generate', 'admin.leads.dpr.download', "DPR_$id.docx");
        $text = $this->assertValidOfficeFile($bytes, 'word/document.xml', 'DPR');
        $this->assertStringContainsString('Patel Precision Engineering', $text);
        $this->assertStringContainsString('Rameshbhai Kantilal Patel', $text);
        $this->assertStringContainsString('Vertical Machining Centre', $text);
        foreach (self::TEMPLATE_DEMO_TEXT['dpr'] as $demo) {
            $this->assertStringNotContainsString($demo, $text, "DPR still contains template demo text '$demo'.");
        }
        $this->export("DPR_$id.docx", $bytes);

        // Opinion Report (Word)
        $bytes = $this->generateAndDownload($lead, 'admin.leads.or.generate', 'admin.leads.or.download', "OR_$id.docx");
        $text = $this->assertValidOfficeFile($bytes, 'word/document.xml', 'Opinion Report');
        $this->assertStringContainsString('Rameshbhai Kantilal Patel', $text);
        $this->assertStringContainsString('Kantilal Patel', $text);
        foreach (self::TEMPLATE_DEMO_TEXT['or'] as $demo) {
            $this->assertStringNotContainsString($demo, $text, "OR still contains template demo text '$demo'.");
        }
        $this->export("OR_$id.docx", $bytes);

        // SBI Stock Statement (Excel)
        $bytes = $this->generateAndDownload($lead, 'admin.leads.sbi-stock-statement.generate', 'admin.leads.sbi-stock-statement.download', "SBI_Stock_Statement_$id.xlsx");
        $text = $this->assertValidOfficeFile($bytes, 'xl/workbook.xml', 'Stock Statement');
        $this->assertStringContainsString('Patel Precision Engineering', $text);
        $this->assertStringContainsString('MS Round Bar', $text);
        foreach (self::TEMPLATE_DEMO_TEXT['ss'] as $demo) {
            $this->assertStringNotContainsString($demo, $text, "Stock Statement still contains template demo text '$demo'.");
        }
        $this->export("SBI_Stock_Statement_$id.xlsx", $bytes);

        // Application Form (Excel)
        $bytes = $this->generateAndDownload($lead, 'admin.leads.application-form.generate', 'admin.leads.application-form.download', "Application_Form_$id.xlsx");
        $text = $this->assertValidOfficeFile($bytes, 'xl/workbook.xml', 'Application Form');
        $this->assertStringContainsString('Patel Precision Engineering', $text);
        $this->export("Application_Form_$id.xlsx", $bytes);

        // Inspection Sheet (PDF) — SBI + Business Loan only
        $this->actingAs($this->admin)->post(route('admin.leads.inspection-sheet.generate', $lead))->assertRedirect();
        $response = $this->actingAs($this->admin)->get(route('admin.leads.inspection-sheet.pdf', $lead));
        $this->assertAttachment($response, "inspection_sheet_lead_$id.pdf");
        $bytes = $this->downloadBytes($response);
        $this->assertValidPdf($bytes, 'Inspection Sheet');
        $this->export("Inspection_Sheet_$id.pdf", $bytes);
    }

    public function test_tc03_download_all_zip_contains_every_report(): void
    {
        $lead = $this->createLeadViaForm($this->fullPayload());
        $id = $lead->id;
        $this->actingAs($this->admin)->post(route('admin.leads.application-form.generate', $lead));

        $response = $this->actingAs($this->admin)->get(route('admin.leads.download-all', $lead));
        $this->assertAttachment($response, "Lead_{$id}_All_Documents.zip");
        $bytes = $this->downloadBytes($response);

        $tmp = tempnam(sys_get_temp_dir(), 'all_');
        file_put_contents($tmp, $bytes);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($tmp, ZipArchive::CHECKCONS) === true, 'Download-all ZIP is corrupt.');
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        unlink($tmp);
        $this->export("Lead_{$id}_All_Documents.zip", $bytes);

        foreach (["CMA_$id.xlsx", "DPR_$id.docx", "OR_$id.docx"] as $expected) {
            $this->assertContains($expected, $names, "Download-all ZIP is missing $expected. Got: " . implode(', ', $names));
        }
        $this->assertTrue((bool) preg_grep('/stock/i', $names), 'Download-all ZIP has no Stock Statement. Got: ' . implode(', ', $names));
        $this->assertTrue((bool) preg_grep('/inspection/i', $names), 'Download-all ZIP has no Inspection Sheet. Got: ' . implode(', ', $names));
        $this->assertTrue((bool) preg_grep('/application/i', $names), 'Download-all ZIP has no Application Form. Got: ' . implode(', ', $names));
    }

    // ------------------------------------------------------------------
    // TC-04 … TC-07: edge cases
    // ------------------------------------------------------------------

    public function test_tc04_download_without_generating_first_auto_generates(): void
    {
        $lead = $this->createLeadViaForm($this->fullPayload());

        foreach ([
            ['admin.leads.cma.download', 'xl/workbook.xml'],
            ['admin.leads.dpr.download', 'word/document.xml'],
            ['admin.leads.or.download', 'word/document.xml'],
            ['admin.leads.sbi-stock-statement.download', 'xl/workbook.xml'],
        ] as [$route, $part]) {
            $response = $this->actingAs($this->admin)->get(route($route, $lead));
            $response->assertOk();
            $this->assertValidOfficeFile($this->downloadBytes($response), $part, $route);
        }

        $response = $this->actingAs($this->admin)->get(route('admin.leads.inspection-sheet.pdf', $lead));
        $response->assertOk();
        $this->assertValidPdf($this->downloadBytes($response), 'Inspection Sheet (auto)');
    }

    public function test_tc05_minimal_lead_with_only_required_fields_still_generates_every_report(): void
    {
        $lead = $this->createLeadViaForm([
            'name' => 'Minimal Lead',
            'mobile_number' => '+919000000001',
            'loan_product_id' => $this->businessLoan->id,
            'bank_id' => $this->sbi->id,
            'status' => 'new',
        ]);
        $id = $lead->id;

        $files = [
            ["CMA_$id.xlsx", 'admin.leads.cma.generate', 'admin.leads.cma.download', 'xl/workbook.xml'],
            ["DPR_$id.docx", 'admin.leads.dpr.generate', 'admin.leads.dpr.download', 'word/document.xml'],
            ["OR_$id.docx", 'admin.leads.or.generate', 'admin.leads.or.download', 'word/document.xml'],
            ["SBI_Stock_Statement_$id.xlsx", 'admin.leads.sbi-stock-statement.generate', 'admin.leads.sbi-stock-statement.download', 'xl/workbook.xml'],
        ];
        foreach ($files as [$name, $gen, $dl, $part]) {
            $bytes = $this->generateAndDownload($lead, $gen, $dl, $name);
            $text = $this->assertValidOfficeFile($bytes, $part, "$name (minimal lead)");
            foreach (self::TEMPLATE_DEMO_TEXT as $demos) {
                foreach ($demos as $demo) {
                    $this->assertStringNotContainsString($demo, $text, "$name (minimal lead) leaks template demo text '$demo'.");
                }
            }
            $this->export("minimal-lead/$name", $bytes);
        }

        // Application Form needs constitution + business address: refused with a clear message, no crash.
        $this->actingAs($this->admin)->post(route('admin.leads.application-form.generate', $lead))
            ->assertRedirect()
            ->assertSessionHasErrors('af_generate');
        $this->actingAs($this->admin)->get(route('admin.leads.application-form.download', $lead))->assertNotFound();
    }

    public function test_tc11_application_form_generates_when_its_tab_was_never_filled(): void
    {
        $payload = $this->fullPayload();
        unset($payload['af']);
        $lead = $this->createLeadViaForm($payload);

        $bytes = $this->generateAndDownload($lead, 'admin.leads.application-form.generate', 'admin.leads.application-form.download', "Application_Form_{$lead->id}.xlsx");
        $text = $this->assertValidOfficeFile($bytes, 'xl/workbook.xml', 'Application Form (lead defaults)');
        $this->assertStringContainsString('Patel Precision Engineering', $text);
        $this->assertStringContainsString('Rameshbhai Kantilal Patel', $text);
    }

    public function test_tc06_special_characters_and_gujarati_text_keep_files_openable(): void
    {
        $name = 'Shah & Sons <Traders> "Quote" O\'Brien ગુજરાત';
        $lead = $this->createLeadViaForm($this->fullPayload([
            'name' => $name,
            'business_name' => $name,
            'firm_name' => $name,
            'cma' => ['firm_name' => $name, 'proprietor_name' => $name],
            'dpr' => ['firm_name' => $name, 'applicant_name' => $name],
            'ss' => ['company_name' => $name],
            'opr' => ['deponent_name' => $name, 'borrower_name' => $name],
            'af' => ['enterprise_name' => $name, 'applicant_name' => $name],
        ]));
        $id = $lead->id;

        foreach ([
            ["CMA_$id.xlsx", 'admin.leads.cma.generate', 'admin.leads.cma.download', 'xl/workbook.xml'],
            ["DPR_$id.docx", 'admin.leads.dpr.generate', 'admin.leads.dpr.download', 'word/document.xml'],
            ["OR_$id.docx", 'admin.leads.or.generate', 'admin.leads.or.download', 'word/document.xml'],
            ["SBI_Stock_Statement_$id.xlsx", 'admin.leads.sbi-stock-statement.generate', 'admin.leads.sbi-stock-statement.download', 'xl/workbook.xml'],
            ["Application_Form_$id.xlsx", 'admin.leads.application-form.generate', 'admin.leads.application-form.download', 'xl/workbook.xml'],
        ] as [$file, $gen, $dl, $part]) {
            $bytes = $this->generateAndDownload($lead, $gen, $dl, $file);
            $text = $this->assertValidOfficeFile($bytes, $part, "$file (special chars)");
            $this->assertStringContainsString('Shah & Sons <Traders>', $text, "$file lost/garbled the special-character name.");
            $this->assertStringContainsString('ગુજરાત', $text, "$file lost the Gujarati text.");
            $this->export("special-characters/$file", $bytes);
        }

        $this->actingAs($this->admin)->post(route('admin.leads.inspection-sheet.generate', $lead))->assertRedirect();
        $response = $this->actingAs($this->admin)->get(route('admin.leads.inspection-sheet.pdf', $lead));
        $response->assertOk();
        $bytes = $this->downloadBytes($response);
        $this->assertValidPdf($bytes, 'Inspection Sheet (special chars)');
        $this->export("special-characters/Inspection_Sheet_$id.pdf", $bytes);
    }

    public function test_tc07_regenerating_after_editing_the_lead_reflects_new_data(): void
    {
        $lead = $this->createLeadViaForm($this->fullPayload());
        $this->generateAndDownload($lead, 'admin.leads.dpr.generate', 'admin.leads.dpr.download', "DPR_{$lead->id}.docx");

        $payload = $this->fullPayload([
            'business_name' => 'Patel Precision Industries',
            'firm_name' => 'Patel Precision Industries',
            'dpr' => ['firm_name' => 'Patel Precision Industries'],
            'cma' => ['firm_name' => 'Patel Precision Industries'],
        ]);
        $this->actingAs($this->admin)->put(route('admin.leads.update', $lead), $payload)->assertSessionHasNoErrors()->assertRedirect();

        $bytes = $this->generateAndDownload($lead, 'admin.leads.dpr.generate', 'admin.leads.dpr.download', "DPR_{$lead->id}.docx");
        $text = $this->assertValidOfficeFile($bytes, 'word/document.xml', 'DPR (regenerated)');
        $this->assertStringContainsString('Patel Precision Industries', $text, 'Regenerated DPR does not show the edited firm name.');

        $bytes = $this->generateAndDownload($lead, 'admin.leads.cma.generate', 'admin.leads.cma.download', "CMA_{$lead->id}.xlsx");
        $text = $this->assertValidOfficeFile($bytes, 'xl/workbook.xml', 'CMA (regenerated)');
        $this->assertStringContainsString('Patel Precision Industries', $text, 'Regenerated CMA does not show the edited firm name.');
    }

    // ------------------------------------------------------------------
    // TC-08 … TC-10: validation, applicability, permissions
    // ------------------------------------------------------------------

    public function test_tc08_invalid_tab_inputs_are_rejected_and_nothing_is_saved(): void
    {
        $count = Lead::count();
        $this->actingAs($this->admin)->post(route('admin.leads.store'), $this->fullPayload([
            'mobile_number' => 'abc',
            'dpr' => ['term_required' => 'fifty lakh', 'email' => 'not-an-email'],
            'ss' => ['items' => [['name' => 'X', 'opening_qty' => 'many']]],
            'opr' => ['relationship' => 'Uncle'],
            'af' => ['pincode' => '12'],
        ]))->assertSessionHasErrors([
            'mobile_number', 'dpr.term_required', 'dpr.email', 'ss.items.0.opening_qty', 'opr.relationship', 'af.pincode',
        ]);
        $this->assertSame($count, Lead::count());

        $this->actingAs($this->admin)->post(route('admin.leads.store'), ['status' => 'new'])
            ->assertSessionHasErrors(['name', 'mobile_number', 'loan_product_id']);
    }

    public function test_tc09_inspection_sheet_is_refused_for_non_sbi_lead(): void
    {
        $hdfc = Bank::firstOrCreate(['name' => 'HDFC Bank'], ['status' => 'active']);
        $lead = $this->createLeadViaForm($this->fullPayload(['bank_id' => $hdfc->id]));

        $this->actingAs($this->admin)->get(route('admin.leads.inspection-sheet.pdf', $lead))->assertNotFound();
        $this->actingAs($this->admin)->post(route('admin.leads.inspection-sheet.generate', $lead))->assertNotFound();

        // Other reports still work for a non-SBI lead.
        $this->actingAs($this->admin)->get(route('admin.leads.cma.download', $lead))->assertOk();
    }

    public function test_tc10_user_without_download_permission_cannot_download_or_generate(): void
    {
        $lead = $this->createLeadViaForm($this->fullPayload());

        $role = Role::firstOrCreate(['name' => 'E2E Viewer', 'guard_name' => 'web']);
        $role->syncPermissions(array_filter(['leads.view', 'cma.view', 'dpr.view'], fn ($p) => \Spatie\Permission\Models\Permission::where('name', $p)->exists()));
        $viewer = User::factory()->create(['status' => 'active']);
        $viewer->assignRole($role);

        foreach ([
            'admin.leads.cma.download', 'admin.leads.dpr.download', 'admin.leads.or.download',
            'admin.leads.sbi-stock-statement.download', 'admin.leads.inspection-sheet.pdf',
            'admin.leads.application-form.download', 'admin.leads.download-all',
        ] as $route) {
            $this->actingAs($viewer)->get(route($route, $lead))->assertForbidden();
        }
        foreach ([
            'admin.leads.cma.generate', 'admin.leads.dpr.generate', 'admin.leads.or.generate',
            'admin.leads.sbi-stock-statement.generate', 'admin.leads.inspection-sheet.generate',
            'admin.leads.application-form.generate',
        ] as $route) {
            $this->actingAs($viewer)->post(route($route, $lead))->assertForbidden();
        }
    }
}
