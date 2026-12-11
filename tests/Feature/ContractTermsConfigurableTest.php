<?php

namespace Tests\Feature;

use App\Models\Bands;
use App\Models\Bookings;
use App\Models\Contacts;
use App\Models\Contracts;
use App\Models\Events;
use App\Models\User;
use App\Services\PaymentDueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The balance due date on a booking contract can be set per contract, and a
 * booking contact's title is printed with their name in the signature block.
 */
class ContractTermsConfigurableTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Bands $band;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->band = Bands::factory()->create([
            'name' => 'Test Band', 'address' => '1 Test Way', 'city' => 'Testville', 'state' => 'LA', 'zip' => '70001',
        ]);
        $this->band->owners()->create(['user_id' => $this->owner->id]);
    }

    private function booking(array $contract = [], array $attrs = []): Bookings
    {
        $booking = Bookings::factory()->create([
            'band_id'         => $this->band->id,
            'author_id'       => $this->owner->id,
            'contract_option' => 'default',
            'event_type_id'   => 2,
            'price'           => 1000,
            'deposit_type'    => 'percent',
            'deposit_value'   => '50.00',
            ...$attrs,
        ]);
        Contracts::factory()->create([
            'contractable_type' => Bookings::class,
            'contractable_id'   => $booking->id,
            'author_id'         => $this->owner->id,
            'status'            => 'pending',
            'custom_terms'      => [],
            ...$contract,
        ]);

        return $booking;
    }

    private function attach(Bookings $booking, string $name, ?string $title = null): Contacts
    {
        $contact = Contacts::factory()->create(['band_id' => $booking->band_id, 'name' => $name]);
        $booking->contacts()->attach($contact, ['role' => 'Contact', 'title' => $title]);

        return $contact;
    }

    /** Render with the signers as the send flow loads them: through the booking, with their pivot. */
    private function render(Bookings $booking): string
    {
        $booking = $booking->fresh(['band', 'contract', 'contacts', 'events']);

        return view('pdf.bookingContract', [
            'booking'     => $booking,
            'logoDataUri' => '',
            'signers'     => $booking->contacts,
        ])->render();
    }

    private function text(string $html): string
    {
        return preg_replace('/\s+/', ' ', strip_tags($html));
    }

    public function test_signer_title_is_printed_with_their_name(): void
    {
        $booking = $this->booking();
        $this->attach($booking, 'Devon Hyde', 'President/CEO');

        $html = $this->render($booking);

        $this->assertStringContainsString('<strong class="underline">Devon Hyde, President/CEO</strong>', $html);
    }

    public function test_signer_title_is_printed_on_behalf_of_an_organization(): void
    {
        $booking = $this->booking(['buyer_name_override' => 'Lake Charles Memorial Health System']);
        $this->attach($booking, 'Devon Hyde', 'President/CEO');
        $this->attach($booking, 'No Title Person');

        $html = $this->render($booking);

        $this->assertStringContainsString('By: <strong>Devon Hyde, President/CEO</strong>, on behalf of Lake Charles Memorial Health System', $html);
        $this->assertStringContainsString('By: <strong>No Title Person</strong>, on behalf of', $html);
        // The title goes in the signature block, not in who the Buyer is.
        $this->assertStringContainsString('with <strong>Lake Charles Memorial Health System</strong>', $html);
    }

    public function test_balance_is_due_ten_days_before_by_default(): void
    {
        $booking = $this->booking();
        $this->attach($booking, 'Alice Able');

        $text = $this->text($this->render($booking));

        $this->assertStringContainsString('remaining gross compensation of $500.00 at least ten (10) days before the Performance.', $text);
        $this->assertStringContainsString('must be received at least ten (10) days before the Performance', $text);
        $this->assertStringContainsString('Buyer will pay a deposit of $500.00', $text);
    }

    public function test_balance_due_days_can_be_changed(): void
    {
        $booking = $this->booking(['balance_due_days' => 30]);
        $this->attach($booking, 'Alice Able');

        $text = $this->text($this->render($booking));

        $this->assertStringContainsString('at least thirty (30) days before the Performance.', $text);
        $this->assertStringNotContainsString('ten (10)', $text);
    }

    public function test_balance_can_be_due_on_the_day_of_the_performance_with_no_deposit(): void
    {
        $booking = $this->booking(['balance_due_days' => 0], ['deposit_type' => 'amount', 'deposit_value' => '0.00']);
        $this->attach($booking, 'Heather Hidalgo');

        $text = $this->text($this->render($booking));

        $this->assertStringContainsString('Buyer shall pay the full gross compensation of $1,000.00 on the day of the Performance.', $text);
        $this->assertStringContainsString('on the day of the Performance. (Additional fees may apply to credit card payments.)', $text);
        $this->assertStringNotContainsString('Buyer will pay a deposit', $text);
        $this->assertStringNotContainsString('days before the Performance', $text);
    }

    public function test_balance_due_clause_wording(): void
    {
        $contract = new Contracts();
        $this->assertSame('at least ten (10) days before the Performance', $contract->balanceDueClause());

        $contract->balance_due_days = 1;
        $this->assertSame('at least one (1) day before the Performance', $contract->balanceDueClause());

        $contract->balance_due_days = 21;
        $this->assertSame('at least twenty-one (21) days before the Performance', $contract->balanceDueClause());

        $contract->balance_due_days = 0;
        $this->assertSame('on the day of the Performance', $contract->balanceDueClause());
    }

    private function confirmedBooking(?int $balanceDueDays): Bookings
    {
        $this->travelTo('2026-11-04 12:00:00');
        $booking = $this->booking(
            ['status' => 'completed', 'signed_at' => '2026-01-01', 'balance_due_days' => $balanceDueDays],
            ['status' => 'confirmed'],
        );
        Events::factory()->forBand($this->band)->create([
            'eventable_type' => Bookings::class,
            'eventable_id'   => $booking->id,
            'date'           => '2026-12-20',
        ]);

        return $booking->refresh();
    }

    public function test_payment_tracking_follows_the_contracts_balance_due_date(): void
    {
        $standard = app(PaymentDueService::class)->stateFor($this->confirmedBooking(null));
        $this->assertSame('2026-12-13', $standard['balance']['due_date']);

        $dayOf = app(PaymentDueService::class)->stateFor($this->confirmedBooking(0));
        $this->assertSame('2026-12-20', $dayOf['balance']['due_date']);

        $thirty = app(PaymentDueService::class)->stateFor($this->confirmedBooking(30));
        $this->assertSame('2026-11-20', $thirty['balance']['due_date']);
    }

    public function test_no_pay_now_reminder_when_the_balance_is_due_on_the_day(): void
    {
        $this->travelTo('2026-12-13 09:00:00');
        $make = function (?int $days) {
            $booking = $this->booking(['balance_due_days' => $days], ['status' => 'confirmed']);
            Events::factory()->forBand($this->band)->create([
                'eventable_type' => Bookings::class,
                'eventable_id'   => $booking->id,
                'date'           => '2026-12-20',
            ]);

            return $booking->fresh();
        };

        $this->assertTrue($make(null)->needs_final_payment_reminder);
        $this->assertFalse($make(0)->needs_final_payment_reminder);
    }

    public function test_web_contract_editor_saves_the_balance_due_days(): void
    {
        $booking = $this->booking();
        $save = fn (array $extra) => $this->actingAs($this->owner)
            ->post(route('Update Booking Contract', ['band' => $this->band, 'booking' => $booking]), [
                'custom_terms' => [['title' => 'Payment', 'content' => 'Terms here.']],
                ...$extra,
            ]);

        $save(['balance_due_days' => 0])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, $booking->contract->fresh()->balance_due_days);

        $save(['balance_due_days' => null])->assertSessionHasNoErrors();
        $this->assertNull($booking->contract->fresh()->balance_due_days);

        $save(['balance_due_days' => -1])->assertSessionHasErrors('balance_due_days');
    }

    public function test_web_booking_contact_title_can_be_added_and_changed(): void
    {
        $booking = $this->booking();

        $this->actingAs($this->owner)
            ->post(route('Store Booking Contact', ['band' => $this->band, 'booking' => $booking]), [
                'name' => 'Devon Hyde', 'email' => 'devon@example.com', 'title' => 'CEO',
            ])->assertSessionHasNoErrors();

        $contact = $booking->fresh()->contacts->first();
        $this->assertSame('CEO', $contact->pivot->title);

        $this->actingAs($this->owner)
            ->put(route('Update Booking Contact', ['band' => $this->band, 'booking' => $booking, 'contact' => $contact->pivot->id]), [
                'name' => 'Devon Hyde', 'email' => 'devon@example.com', 'title' => 'President/CEO',
            ])->assertSessionHasNoErrors();

        $this->assertSame('President/CEO', $booking->fresh()->contacts->first()->pivot->title);
    }

    private function mobile()
    {
        return $this->withToken($this->owner->createToken('test')->plainTextToken)
            ->withHeaders(['X-Band-ID' => $this->band->id]);
    }

    public function test_mobile_contract_terms_save_and_return_the_balance_due_days(): void
    {
        $booking = $this->booking(['balance_due_days' => 30]);
        $url = "/api/mobile/bands/{$this->band->id}/bookings/{$booking->id}/contract/terms";
        $terms = ['custom_terms' => [['title' => 'Payment', 'content' => 'Terms.']]];

        // An app that doesn't know the field leaves it alone.
        $this->mobile()->postJson($url, $terms)
            ->assertOk()
            ->assertJsonPath('booking.contract.balance_due_days', 30);

        $this->mobile()->postJson($url, [...$terms, 'balance_due_days' => 0])
            ->assertOk()
            ->assertJsonPath('booking.contract.balance_due_days', 0);

        $this->mobile()->postJson($url, [...$terms, 'balance_due_days' => null])
            ->assertOk()
            ->assertJsonPath('booking.contract.balance_due_days', null);

        $this->mobile()->postJson($url, [...$terms, 'balance_due_days' => 400])->assertStatus(422);
    }

    public function test_mobile_booking_contact_title_can_be_added_and_changed(): void
    {
        $booking = $this->booking();
        $base = "/api/mobile/bands/{$this->band->id}/bookings/{$booking->id}/contacts";

        $this->mobile()->postJson($base, ['name' => 'Devon Hyde', 'email' => 'devon@example.com', 'title' => 'CEO'])
            ->assertOk()
            ->assertJsonPath('contacts.0.title', 'CEO');

        $bcId = $booking->fresh()->contacts->first()->pivot->id;
        $this->mobile()->patchJson("{$base}/{$bcId}", ['title' => 'President/CEO'])
            ->assertOk()
            ->assertJsonPath('contacts.0.title', 'President/CEO');
    }

    public function test_reattaching_a_contact_without_a_title_keeps_it(): void
    {
        $booking = $this->booking();
        $contact = $this->attach($booking, 'Devon Hyde', 'President/CEO');
        $service = app(\App\Services\BookingContactService::class);

        $service->attach($this->band, $booking, ['contact_id' => $contact->id, 'role' => 'Signer']);
        $pivot = $booking->fresh()->contacts->first()->pivot;
        $this->assertSame('Signer', $pivot->role);
        $this->assertSame('President/CEO', $pivot->title);

        $service->attach($this->band, $booking, ['contact_id' => $contact->id, 'title' => null]);
        $this->assertNull($booking->fresh()->contacts->first()->pivot->title);
    }

    public function test_mobile_booking_contact_can_be_removed_but_only_through_its_own_booking(): void
    {
        $booking = $this->booking();
        $other = $this->booking();
        $this->attach($booking, 'Keep Me');
        $bcId = $booking->fresh()->contacts->first()->pivot->id;

        $this->mobile()->deleteJson("/api/mobile/bands/{$this->band->id}/bookings/{$other->id}/contacts/{$bcId}")
            ->assertNotFound();
        $this->assertCount(1, $booking->fresh()->contacts);

        $this->mobile()->deleteJson("/api/mobile/bands/{$this->band->id}/bookings/{$booking->id}/contacts/{$bcId}")
            ->assertOk();
        $this->assertCount(0, $booking->fresh()->contacts);
    }
}
