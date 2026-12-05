<?php

namespace Tests\Feature\Api\Mobile;

use App\Models\BandMembers;
use App\Models\BandPayoutConfig;
use App\Models\Bands;
use App\Models\Bookings;
use App\Models\Contacts;
use App\Models\Events;
use App\Models\Payments;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinanceReportsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $alex;
    private Bands $band;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-05 12:00:00');
        $this->owner = User::factory()->create(['name' => 'Olive Owner']);
        $this->alex = User::factory()->create(['name' => 'Alex Rivera']);
        $this->band = Bands::factory()->create(['name' => 'The Test Band']);
        $this->band->owners()->create(['user_id' => $this->owner->id]);
        $this->token = $this->owner->createToken('test-device')->plainTextToken;

        // 10% band cut, Alex $1,200 a gig, a sub $150 a gig.
        BandPayoutConfig::create([
            'band_id' => $this->band->id,
            'name' => 'Default',
            'is_active' => true,
            'band_cut_type' => 'percentage',
            'band_cut_value' => 10,
            'member_specific_config' => [
                ['user_id' => $this->alex->id, 'name' => 'Alex Rivera', 'payout_type' => 'fixed', 'value' => 1200],
                ['name' => '=Sam Sub', 'member_type' => 'sub', 'payout_type' => 'fixed', 'value' => 150],
            ],
        ]);
    }

    private function report(string $uri)
    {
        return $this->withHeaders([
            'Authorization' => "Bearer {$this->token}",
            'X-Band-ID' => $this->band->id,
            'Accept' => 'application/json',
        ])->get("/api/mobile/bands/{$this->band->id}/finances/reports/{$uri}");
    }

    private function booking(string $name, string $eventDate, int $price = 2000, string $status = 'confirmed'): Bookings
    {
        $booking = Bookings::factory()->for($this->band, 'band')->create([
            'name' => $name,
            'price' => $price,
            'status' => $status,
        ]);
        Events::factory()->forBand($this->band)->create([
            'eventable_type' => Bookings::class,
            'eventable_id' => $booking->id,
            'date' => $eventDate,
            'value' => null,
        ]);

        return $booking->refresh();
    }

    private function pay(Bookings $booking, int $dollars, string $date, string $status = 'paid'): Payments
    {
        return Payments::factory()->create([
            'band_id' => $this->band->id,
            'payable_type' => Bookings::class,
            'payable_id' => $booking->id,
            'amount' => $dollars,
            'status' => $status,
            'date' => $date,
            'name' => 'Deposit',
        ]);
    }

    public function test_payroll_totals_each_payee_over_the_years_performed_gigs(): void
    {
        $this->booking('Spring Gala', '2026-04-10');
        $this->booking('Summer Wedding', '2026-07-04');
        $this->booking('Cancelled Party', '2026-08-01', status: 'cancelled');
        $this->booking('Upcoming NYE', '2026-12-31');   // hasn't happened yet
        $this->booking('Last Year', '2025-11-01');

        $res = $this->report('payroll?year=2026')->assertOk();

        $res->assertJsonPath('summary.bookings', 2);
        $res->assertJsonPath('summary.gross', 4000);
        $res->assertJsonPath('summary.band_cut', 400);
        $res->assertJsonPath('summary.total_paid_out', 2700);
        $res->assertJsonPath('summary.nec_threshold', 2000);
        $res->assertJsonPath('summary.payees.0.payee', 'Alex Rivera');
        $res->assertJsonPath('summary.payees.0.user_id', $this->alex->id);
        $res->assertJsonPath('summary.payees.0.gigs', 2);
        $res->assertJsonPath('summary.payees.0.total', 2400);
        $res->assertJsonPath('summary.payees.0.meets_1099_threshold', true);
        $res->assertJsonPath('summary.payees.1.total', 300);
        $res->assertJsonPath('summary.payees.1.meets_1099_threshold', false);
        $res->assertJsonCount(4, 'rows');
        $res->assertJsonPath('rows.0.booking', 'Spring Gala');
    }

    public function test_payroll_counts_a_booking_in_the_year_its_last_event_happened(): void
    {
        // Dec 30 → Jan 2: completes in 2026, so it's 2026 payroll, not 2025.
        $run = $this->booking('New Year Run', '2025-12-30');
        Events::factory()->forBand($this->band)->create([
            'eventable_type' => Bookings::class,
            'eventable_id' => $run->id,
            'date' => '2026-01-02',
            'value' => null,
        ]);
        // Dec 1 → Dec 20, and today is Dec 5: not finished, not in yet.
        $partly = $this->booking('Holiday Residency', '2026-12-01');
        Events::factory()->forBand($this->band)->create([
            'eventable_type' => Bookings::class,
            'eventable_id' => $partly->id,
            'date' => '2026-12-20',
            'value' => null,
        ]);

        $this->report('payroll?year=2025')->assertOk()->assertJsonPath('summary.bookings', 0);

        $this->report('payroll?year=2026')->assertOk()
            ->assertJsonPath('summary.bookings', 1)
            ->assertJsonPath('rows.0.booking', 'New Year Run')
            ->assertJsonPath('rows.0.date', '2026-01-02');
    }

    public function test_payroll_counts_gigs_without_a_payout_config(): void
    {
        BandPayoutConfig::query()->delete();
        $this->booking('Spring Gala', '2026-04-10');

        $this->report('payroll?year=2026')
            ->assertOk()
            ->assertJsonPath('summary.bookings', 1)
            ->assertJsonPath('summary.bookings_without_payout_config', 1)
            ->assertJsonCount(0, 'rows');
    }

    public function test_deposits_are_payments_received_in_the_year_before_the_show(): void
    {
        $spring = $this->booking('Spring Gala', '2026-04-10');
        $nextYear = $this->booking('2027 Wedding', '2027-05-01');
        $cancelled = $this->booking('Cancelled Party', '2027-02-01', status: 'cancelled');

        $this->pay($spring, 500, '2025-10-01');    // received last year: on 2025's report only
        $this->pay($spring, 700, '2026-01-15');    // January deposit for an April show
        $this->pay($spring, 800, '2026-04-10');    // paid at the gig: not a deposit
        $this->pay($nextYear, 1000, '2026-11-20'); // for next year's show
        $this->pay($cancelled, 250, '2026-06-01');
        $this->pay($nextYear, 999, '2026-11-21', status: 'pending'); // not received

        $res = $this->report('deposits?year=2026')->assertOk();

        $res->assertJsonPath('summary.count', 3);
        $res->assertJsonPath('summary.total', 1950);
        $res->assertJsonPath('summary.for_this_year', 700);
        $res->assertJsonPath('summary.for_later_years', 1250);
        $res->assertJsonPath('summary.for_cancelled_bookings', 250);
        $res->assertJsonPath('summary.by_performance_year.0.performance_year', 2026);
        $res->assertJsonPath('summary.by_performance_year.1.amount', 1250);
        $res->assertJsonPath('rows.0.date', '2026-01-15');
        $res->assertJsonPath('rows.0.days_before', 85);
        $res->assertJsonPath('rows.0.performance_date', '2026-04-10');
    }

    public function test_a_deposit_is_only_on_the_report_for_the_year_it_was_received(): void
    {
        $farOut = $this->booking('2026 Reunion', '2026-06-01');
        $this->pay($farOut, 300, '2024-08-01');

        $this->report('deposits?year=2024')->assertOk()
            ->assertJsonPath('summary.total', 300)
            ->assertJsonPath('summary.for_later_years', 300);
        $this->report('deposits?year=2025')->assertOk()->assertJsonPath('summary.count', 0);
        $this->report('deposits?year=2026')->assertOk()->assertJsonPath('summary.count', 0);
    }

    public function test_payments_report_lists_every_payment_received_in_the_year(): void
    {
        $spring = $this->booking('Spring Gala', '2026-04-10');
        $this->pay($spring, 700, '2026-01-15');
        $this->pay($spring, 800, '2026-04-10');
        $this->pay($spring, 100, '2025-12-31');

        $this->report('payments?year=2026')
            ->assertOk()
            ->assertJsonPath('summary.count', 2)
            ->assertJsonPath('summary.total', 1500)
            ->assertJsonPath('summary.before_performance', 700)
            ->assertJsonPath('summary.on_or_after_performance', 800)
            ->assertJsonPath('summary.by_month.0.amount', 700)
            ->assertJsonPath('summary.by_month.3.amount', 800)
            ->assertJsonPath('rows.1.timing', 'after');
    }

    public function test_csv_downloads_are_spreadsheet_ready(): void
    {
        $this->booking('Spring Gala', '2026-04-10');

        $res = $this->report('payroll_summary/csv?year=2026')->assertOk();
        $res->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $res->assertHeader('Content-Disposition', 'attachment; filename="the-test-band-payroll-summary-2026.csv"');

        $lines = explode("\n", trim(ltrim($res->getContent(), "\u{FEFF}")));
        $this->assertSame('Payee,"Payee type",Gigs,Total,"At or above 1099-NEC threshold ($2,000)"', $lines[0]);
        $this->assertSame('"Alex Rivera",member,1,1200.00,No', $lines[1]);
        // A name that looks like a formula is defused for Excel.
        $this->assertSame("\"'=Sam Sub\",sub,1,150.00,No", $lines[2]);
    }

    public function test_deposits_csv_has_one_row_per_deposit(): void
    {
        $spring = $this->booking('Spring Gala', '2026-04-10');
        $contact = Contacts::factory()->create(['band_id' => $this->band->id, 'name' => 'Jo Client']);
        $payment = $this->pay($spring, 700, '2025-12-15');
        $payment->update(['payer_type' => Contacts::class, 'payer_id' => $contact->id, 'payment_type' => 'check']);

        $csv = $this->report('deposits/csv?year=2025')->assertOk()->getContent();
        $lines = explode("\n", trim(ltrim($csv, "\u{FEFF}")));

        $this->assertCount(2, $lines);
        $this->assertSame("2025-12-15,700.00,\"Jo Client\",Deposit,Check,\"Spring Gala\",{$spring->id},confirmed,2026-04-10,2026,116", $lines[1]);
    }

    public function test_payroll_breaks_down_one_person(): void
    {
        $this->booking('Spring Gala', '2026-04-10');
        $this->booking('Summer Wedding', '2026-07-04');

        $res = $this->report('payroll?year=2026')->assertOk();
        $key = "u{$this->alex->id}";
        $res->assertJsonPath('summary.payees.0.payee_key', $key);
        $res->assertJsonPath('rows.0.payee_key', $key);

        $csv = $this->report("payroll/csv?year=2026&payee={$key}")->assertOk();
        $csv->assertHeader('Content-Disposition', 'attachment; filename="the-test-band-payroll-alex-rivera-2026.csv"');
        $lines = explode("\n", trim(ltrim($csv->getContent(), "\u{FEFF}")));
        $this->assertCount(4, $lines); // header, two gigs, total
        $this->assertStringContainsString('"Spring Gala"', $lines[1]);
        $this->assertStringContainsString('"Summer Wedding"', $lines[2]);
        $this->assertSame(',,,"Alex Rivera",,Total,2400.00', $lines[3]);

        $this->report('payroll/csv?year=2026&payee=u999999')->assertNotFound();
    }

    public function test_reports_are_owner_only(): void
    {
        $member = User::factory()->create();
        BandMembers::create(['band_id' => $this->band->id, 'user_id' => $member->id]);
        setPermissionsTeamId($this->band->id);
        $member->givePermissionTo('read:bookings');
        setPermissionsTeamId(0);
        $this->token = $member->createToken('test-device', ['read:bookings'])->plainTextToken;

        $this->report('payroll?year=2026')->assertForbidden();
        $this->report('payroll/csv?year=2026')->assertForbidden();
    }

    public function test_unknown_report_is_not_found(): void
    {
        $this->report('ledger?year=2026')->assertNotFound();
        $this->report('payroll_summary?year=2026')->assertNotFound(); // CSV-only export
    }

    public function test_web_page_downloads_csv_for_an_owned_band(): void
    {
        $this->booking('Spring Gala', '2026-04-10');

        $this->actingAs($this->owner)
            ->get(route('Tax Reports', ['band' => $this->band->id, 'year' => 2026, 'download' => 'payroll']))
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="the-test-band-payroll-2026.csv"');

        $stranger = User::factory()->create();
        $this->actingAs($stranger)
            ->get(route('Tax Reports', ['band' => $this->band->id, 'year' => 2026, 'download' => 'payroll']))
            ->assertForbidden();
    }

    public function test_web_page_renders_all_three_reports(): void
    {
        $this->booking('Spring Gala', '2026-04-10');

        $this->withoutVite()
            ->actingAs($this->owner)
            ->get(route('Tax Reports', ['year' => 2026]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Finances/Reports')
                ->where('bandId', $this->band->id)
                ->where('year', 2026)
                ->where('reports.payroll.summary.total_paid_out', 1350)
                ->has('reports.deposits')
                ->has('reports.payments'));
    }
}
