<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Tests\TestCase;
use App\Models\User;
use App\Models\Bands;
use App\Models\Events;
use App\Models\Bookings;
use App\Models\Contacts;
use App\Models\Payments;
use App\Enums\PaymentType;
use App\Services\PdfGeneratorService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Foundation\Testing\RefreshDatabase;

class BookingsControllerTest extends TestCase
{
    use RefreshDatabase;

    private $band;
    private $owner;
    private $member;
    private $nonMember;
    private $booking;

    protected function setUp(): void
    {
        parent::setUp();

        $this->band = Bands::factory()->create();
        $this->owner = User::factory()->create();
        $this->member = User::factory()->create();
        $this->nonMember = User::factory()->create();

        $this->band->owners()->create(['user_id' => $this->owner->id]);
        $this->band->members()->create(['user_id' => $this->member->id]);

        $this->booking = Bookings::factory()->create(['band_id' => $this->band->id]);
        // Add an event so the booking passes the controller's whereHas('events') filter
        Events::factory()->create([
            'eventable_type' => Bookings::class,
            'eventable_id'   => $this->booking->id,
            'date'           => now()->addDays(30)->format('Y-m-d'),
        ]);
    }

    protected function tearDown(): void
    {
        \Mockery::close();
        parent::tearDown();
    }

    private function mockPdfGeneratorForTest()
    {
        $mock = \Mockery::mock(PdfGeneratorService::class);

        $mock->shouldReceive('generateFromHtml')
            ->andReturn('%PDF-1.4 fake pdf content');

        $mock->shouldReceive('fromUrl')
            ->andReturnSelf();

        $mock->shouldReceive('pdf')
            ->andReturn('%PDF-1.4 fake pdf content');

        $this->app->instance(PdfGeneratorService::class, $mock);
    }

    public function test_owner_can_view_bookings_index()
    {
        $bookings = Bookings::factory()->count(3)->create(['band_id' => $this->band->id]);
        foreach ($bookings as $b) {
            Events::factory()->create([
                'eventable_type' => Bookings::class,
                'eventable_id'   => $b->id,
                'date'           => now()->addDays(30)->format('Y-m-d'),
            ]);
        }

        $response = $this->actingAs($this->owner)->get(route('Bookings Home', $this->band));


        $response->assertStatus(200);
        $response->assertInertia(
            fn($assert) => $assert
                ->component('Bookings/Index')
                ->has('bookings', 4) // 3 bookings created in the test + 1 booking created in the setUp method
                ->has('bands')
        );
    }

    public function test_member_can_view_bookings_index()
    {
        $bookings = Bookings::factory()->count(3)->create(['band_id' => $this->band->id]);
        foreach ($bookings as $b) {
            Events::factory()->create([
                'eventable_type' => Bookings::class,
                'eventable_id'   => $b->id,
                'date'           => now()->addDays(30)->format('Y-m-d'),
            ]);
        }

        $response = $this->actingAs($this->member)->get(route('Bookings Home', $this->band));

        $response->assertStatus(200);
        $response->assertInertia(
            fn($assert) => $assert
                ->component('Bookings/Index')
                ->has('bookings', 4)
        );
    }

    public function test_member_can_create_booking()
    {
        $duration = 2;
        \Illuminate\Support\Facades\DB::beginTransaction();
        setPermissionsTeamId($this->band->id);
        $this->member->givePermissionTo(['read:bookings', 'write:bookings']);
        setPermissionsTeamId(0);


        $bookingData = Bookings::factory()->withGigDetails()->duration($duration)->make(['band_id' => $this->band->id])->toArray();
        $bookingData['duration'] = $duration;
        $bookingData['start_time'] = Carbon::parse($bookingData['start_time'])->format('H:i');
        unset($bookingData['end_time']);

        $response = $this->actingAs($this->member)->post(route('bands.booking.store', $this->band), $bookingData);

        $response->assertStatus(302); // Assert that a redirect occurred


        // Strip gig-detail fields that moved to events and aren't on the bookings table,
        // and strip virtual/appended accessor fields that are not real DB columns.
        unset($bookingData['date'], $bookingData['start_time'], $bookingData['end_time'],
              $bookingData['venue_name'], $bookingData['venue_address']);
        unset($bookingData['status']);
        unset($bookingData['duration']);
        unset($bookingData['author_id']); // sometimes an owner or member can create a booking, which results in a different author_id
        unset($bookingData['amount_paid'], $bookingData['is_paid'], $bookingData['amount_due']);
        // Virtual appended accessors (not DB columns)
        unset($bookingData['start_date'], $bookingData['end_date'], $bookingData['event_count'],
              $bookingData['venue_summary'], $bookingData['is_multi_event'], $bookingData['total_duration'],
              $bookingData['expected_deposit_amount'], $bookingData['events']);

        $bookingData['author_id'] = $this->member->id;
        $bookingData['price'] = $bookingData['price'] * 100;

        $this->assertDatabaseHas('bookings', $bookingData);

        $booking = $this->band->bookings()->where('name', $bookingData['name'])->first();

        $this->assertNotNull($booking, 'Booking was not created');

        $this->assertNotNull($booking->contract->custom_terms);

        $response->assertRedirect(route('Booking Details', ['band' => $this->band, 'booking' => $booking]));
        \Illuminate\Support\Facades\DB::rollBack();
    }

    public function test_created_booking_event_end_time_is_start_plus_duration()
    {
        // Regression: the booking form submits start_time + duration and no
        // end_time. StoreBookingsRequest injects a placeholder end_time of
        // '00:00' before deriving the real end_time (start + duration) in
        // validated(). The controller must read the derived value, not the
        // placeholder, or every generated event ends at midnight.
        $duration = 3;
        \Illuminate\Support\Facades\DB::beginTransaction();
        setPermissionsTeamId($this->band->id);
        $this->member->givePermissionTo(['read:bookings', 'write:bookings']);
        setPermissionsTeamId(0);

        $bookingData = Bookings::factory()->withGigDetails()->duration($duration)->make(['band_id' => $this->band->id])->toArray();
        $bookingData['duration'] = $duration;
        $bookingData['start_time'] = '19:00';
        unset($bookingData['end_time']);

        $response = $this->actingAs($this->member)->post(route('bands.booking.store', $this->band), $bookingData);
        $response->assertStatus(302);

        $booking = $this->band->bookings()->where('name', $bookingData['name'])->firstOrFail();
        $event = $booking->events()->firstOrFail();

        // start 19:00 + 3h duration = 22:00, NOT midnight.
        $this->assertSame('19:00', $event->start_time->format('H:i'));
        $this->assertSame('22:00', $event->end_time->format('H:i'));
        $this->assertNotSame('00:00', $event->end_time->format('H:i'));

        \Illuminate\Support\Facades\DB::rollBack();
    }

    public function test_created_booking_event_does_not_seed_a_duplicate_end_time_marker()
    {
        // The event end is the canonical end_time column (shown as the End Time
        // pin in the timeline). store() must not also seed a free-form
        // 'End Time' marker into additional_data.times, which would duplicate it.
        \Illuminate\Support\Facades\DB::beginTransaction();
        setPermissionsTeamId($this->band->id);
        $this->member->givePermissionTo(['read:bookings', 'write:bookings']);
        setPermissionsTeamId(0);

        $bookingData = Bookings::factory()->withGigDetails()->duration(3)->make(['band_id' => $this->band->id])->toArray();
        $bookingData['duration'] = 3;
        $bookingData['start_time'] = '19:00';
        unset($bookingData['end_time']);

        $this->actingAs($this->member)->post(route('bands.booking.store', $this->band), $bookingData)
            ->assertStatus(302);

        $booking = $this->band->bookings()->where('name', $bookingData['name'])->firstOrFail();
        $event = $booking->events()->firstOrFail();

        $titles = collect($event->additional_data->times ?? [])->pluck('title');
        $this->assertNotContains('End Time', $titles, 'store() should not seed a duplicate End Time marker');
        // The other seeded markers should still be present.
        $this->assertContains('Load In', $titles);
        $this->assertContains('Soundcheck', $titles);
        // The canonical end_time column is still set.
        $this->assertSame('22:00', $event->end_time->format('H:i'));

        \Illuminate\Support\Facades\DB::rollBack();
    }

    public function test_non_member_cannot_create_booking()
    {
        $bookingData = Bookings::factory()->withGigDetails()->make(['band_id' => $this->band->id])->toArray();
        unset($bookingData['author_id']);
        unset($bookingData['amount_paid']);
        unset($bookingData['is_paid']);
        unset($bookingData['amount_due']);

        $response = $this->actingAs($this->nonMember)->post(route('bands.booking.store', $this->band), $bookingData);

        $response->assertStatus(403);
        // Strip dropped columns and virtual appended accessors before assertDatabaseMissing
        $dbCheck = collect($bookingData)->except([
            'date', 'start_time', 'end_time', 'venue_name', 'venue_address',
            'start_date', 'end_date', 'event_count', 'venue_summary',
            'is_multi_event', 'total_duration', 'expected_deposit_amount', 'events',
        ])->toArray();
        $this->assertDatabaseMissing('bookings', $dbCheck);
    }

    public function test_owner_can_update_booking()
    {
        $booking = Bookings::factory()->create(['band_id' => $this->band->id]);
        // Booking PATCH no longer accepts the legacy gig-detail fields — they're
        // prohibited and live on the events subresource now. Use a plain factory
        // payload (no withGigDetails) for booking updates.
        $updatedData = Bookings::factory()->make(['band_id' => $this->band->id])->toArray();
        $updatedName = $updatedData['name'];

        $response = $this->actingAs($this->owner)->put(route('bands.booking.update', [$this->band, $booking]), $updatedData);

        //this is two fold. The request excludes the author_id, so this checks that the author_id is not updated and the result exists
        unset($updatedData['author_id']);
        unset($updatedData['amount_paid'], $updatedData['is_paid'], $updatedData['amount_due']);
        // Strip virtual appended accessors (not real DB columns)
        unset($updatedData['start_date'], $updatedData['end_date'], $updatedData['event_count'],
              $updatedData['venue_summary'], $updatedData['is_multi_event'], $updatedData['total_duration'],
              $updatedData['expected_deposit_amount'], $updatedData['events']);
        $updatedData['price'] = $updatedData['price'] * 100;

        $response->assertSessionHas('successMessage', "$updatedName has been updated.");
        $this->assertDatabaseHas('bookings', $updatedData);
    }

    public function test_owner_can_delete_booking()
    {
        $response = $this->actingAs($this->owner)->delete(route('bands.booking.destroy', [$this->band, $this->booking]));
        
        $response->assertRedirect(route('Bookings Home'));
        $this->assertDatabaseMissing('bookings', ['id' => $this->booking->id]);
    }

    public function test_owner_can_delete_booking_with_contacts()
    {
        $contact = Contacts::factory()->create();
        $this->booking->contacts()->attach($contact);

        $response = $this->actingAs($this->owner)->delete(route('bands.booking.destroy', [$this->band, $this->booking]));

        $response->assertRedirect(route('Bookings Home'));
        $this->assertDatabaseMissing('bookings', ['id' => $this->booking->id]);
        $this->assertDatabaseMissing('booking_contacts', ['booking_id' => $this->booking->id, 'contact_id' => $contact->id]);
        $this->assertDatabaseHas('contacts', ['id' => $contact->id]); // Ensure the contact itself is not deleted
    }

    public function test_owner_can_delete_booking_with_events()
    {
        $event = Events::factory()->create([
            'eventable_type' => 'App\Models\Bookings',
            'eventable_id' => $this->booking->id
        ]);
        

        $response = $this->actingAs($this->owner)->delete(route('bands.booking.destroy', [$this->band, $this->booking]));

        $response->assertRedirect(route('Bookings Home'));
        $this->assertDatabaseMissing('bookings', ['id' => $this->booking->id]);
        $this->assertDatabaseMissing('events', ['eventable_type'=> 'App\Models\Bookings', 'eventable_id' => $this->booking->id]);
    }

    public function test_owner_can_view_booking_details()
    {
        $response = $this->actingAs($this->owner)->get(route('Booking Details', [$this->band, $this->booking]));

        $response->assertStatus(200);
        $response->assertInertia(
            fn($assert) => $assert
                ->component('Bookings/Show')
                ->has('booking')
                ->has('band')
        );
    }

    public function test_booking_can_be_updated()
    {
        $this->booking->name = 'Updated Booking Name';

        // Booking PATCH no longer accepts date/start_time/end_time/venue_*. They
        // moved to the events subresource and are prohibited on the booking
        // request. Strip them and any virtual accessors before sending.
        $payload = collect($this->booking->toArray())->except([
            'date', 'start_time', 'end_time', 'venue_name', 'venue_address',
            'start_date', 'end_date', 'event_count', 'venue_summary',
            'is_multi_event', 'total_duration', 'events',
        ])->toArray();

        $response = $this->actingAs($this->owner)->put(route('bands.booking.update', [$this->band, $this->booking]), $payload);

        $response->assertRedirect();
        $response->assertSessionHas('successMessage');
        $this->assertDatabaseHas('bookings', ['name' => 'Updated Booking Name']);
    }

    public function test_member_can_view_booking_details()
    {
        $response = $this->actingAs($this->member)->get(route('Booking Details', [$this->band, $this->booking]));

        $response->assertStatus(200);
        $response->assertInertia(
            fn($assert) => $assert
                ->component('Bookings/Show')
                ->has('booking')
                ->has('band')
        );
    }

    public function test_non_member_cannot_view_booking_details()
    {
        $response = $this->actingAs($this->nonMember)->get(route('Booking Details', [$this->band, $this->booking]));

        $response->assertStatus(403);
    }

    public function test_owner_can_view_booking_contacts()
    {
        $response = $this->actingAs($this->owner)->get(route('Booking Contacts', [$this->band, $this->booking]));

        $response->assertStatus(200);
        $response->assertInertia(
            fn($assert) => $assert
                ->component('Bookings/Contacts')
                ->has('booking')
                ->has('band')
        );
    }

    public function test_owner_can_add_booking_contact()
    {
        $contactData = [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'phone' => '1234567890',
            'role' => 'Manager',
            'is_primary' => true,
        ];

        $response = $this->actingAs($this->owner)->post(route('Store Booking Contact', [$this->band, $this->booking]), $contactData);

        $response->assertRedirect();
        $response->assertSessionHas('successMessage');
        $this->assertDatabaseHas('contacts', ['email' => 'john@example.com']);
    }

    public function test_owner_can_update_booking_contact()
    {
        $contact = Contacts::factory()->create();
        $this->booking->contacts()->attach($contact);

        // Get the BookingContacts pivot record that was created
        $bookingContact = $this->booking->contacts()->where('contact_id', $contact->id)->first()->pivot;

        $updatedData = [
            'name' => 'Jane Doe',
            'email' => 'jane@example.com',
            'phone' => '9876543210',
            'role' => 'Assistant To The Regional Manager',
            'is_primary' => false,
        ];

        $response = $this->actingAs($this->owner)->put(route('Update Booking Contact', [$this->band, $this->booking, $bookingContact]), $updatedData);

        $response->assertRedirect();
        $response->assertSessionHas('successMessage');

        $this->assertDatabaseHas('booking_contacts', ['role' => $updatedData['role']]);
    }

    public function test_owner_can_delete_booking_contact()
    {
        $contact = Contacts::factory()->create();
        $this->booking->contacts()->attach($contact);

        // Get the BookingContacts pivot record that was created
        $bookingContact = $this->booking->contacts()->where('contact_id', $contact->id)->first()->pivot;

        $response = $this->actingAs($this->owner)->delete(route('Delete Booking Contact', [$this->band, $this->booking, $bookingContact]));

        $response->assertRedirect();
        $response->assertSessionHas('successMessage');
        $this->assertDatabaseMissing('booking_contacts', ['contact_id' => $contact->id, 'booking_id' => $this->booking->id]);
    }

    public function test_owner_can_view_booking_finances()
    {
        $response = $this->actingAs($this->owner)->get(route('Booking Finances', [$this->band, $this->booking]));

        $response->assertStatus(200);
        $response->assertInertia(
            fn($assert) => $assert
                ->component('Bookings/Finances')
                ->has('booking')
                ->has('band')
                ->has('payments')
        );
    }

    public function test_booking_finances_includes_deposit_details()
    {
        $this->booking->update([
            'price'         => '1000.00',
            'deposit_type'  => 'amount',
            'deposit_value' => '300.00',
        ]);
        $response = $this->actingAs($this->owner)->get(route('Booking Finances', [$this->band, $this->booking]));

        $response->assertInertia(
            fn($assert) => $assert
                ->component('Bookings/Finances')
                ->where('booking.deposit_type', 'amount')
                ->where('booking.expected_deposit_amount', '300.00')
                ->where('booking.payment_due', null)
        );
    }

    public function test_owner_can_add_booking_payment()
    {
        $paymentType = PaymentType::CreditCard;
        $paymentData = [
            'name' => 'Deposit',
            'amount' => 500,
            'date' => now()->format('Y-m-d'),
            'payment_type' => $paymentType->value,
        ];

        $response = $this->actingAs($this->owner)->post(route('Store Booking Payment', [$this->band, $this->booking]), $paymentData);

        $response->assertRedirect();
        $response->assertSessionHas('successMessage');
        $this->assertDatabaseHas('payments', ['name' => 'Deposit', 'amount' => 50000]); // Remember, amount is stored in cents
    }

    public function test_owner_can_delete_booking_payment()
    {
        $payment = Payments::factory()->create(['payable_id' => $this->booking->id, 'payable_type' => Bookings::class]);

        $response = $this->actingAs($this->owner)->delete(route('Delete Booking Payment', [$this->band, $this->booking, $payment]));

        $response->assertRedirect();
        $response->assertSessionHas('successMessage');
        $this->assertDatabaseMissing('payments', ['id' => $payment->id]);
    }

    public function test_owner_can_download_booking_receipt()
    {
        $this->mockPdfGeneratorForTest();

        $response = $this->actingAs($this->owner)->get(route('Booking Receipt', [$this->band, $this->booking]));

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_owner_can_download_booking_contract()
    {
        $this->mockPdfGeneratorForTest();

        // Mock Storage for S3 operations
        Storage::fake('s3');

        // Create a fake logo file
        Storage::disk('s3')->put('default.png', 'fake image content');

        $this->band->logo = '/images/default.png';
        $this->band->address = '123 Test St';
        $this->band->city = 'Test City';
        $this->band->state = 'LA';
        $this->band->zip = '70506';
        $this->band->save();

        $contacts = Contacts::factory()->count(2)->create();
        $this->booking->contacts()->attach($contacts, ['role' => 'Test Role']);
        $this->booking->contract()->create([
            'author_id' => $this->owner->id,
            'custom_terms' => [['title' => 'Test Term', 'content' => 'Test Content']],
        ]);

        $response = $this->actingAs($this->owner)->get(route('Download Booking Contract', [$this->band, $this->booking]));

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_contract_download_succeeds_without_custom_terms()
    {
        $this->mockPdfGeneratorForTest();

        // Mock Storage for S3 operations
        Storage::fake('s3');

        // Create a fake logo file
        Storage::disk('s3')->put('default.png', 'fake image content');

        $this->band->logo = '/images/default.png';
        $this->band->address = '123 Test St';
        $this->band->city = 'Test City';
        $this->band->state = 'LA';
        $this->band->zip = '70506';
        $this->band->save();

        $contacts = Contacts::factory()->count(2)->create();
        $this->booking->contacts()->attach($contacts, ['role' => 'Test Role']);
        $this->booking->contract()->create([
            'author_id' => $this->owner->id,
            'custom_terms' => null,
        ]);

        $response = $this->actingAs($this->owner)->get(route('Download Booking Contract', [$this->band, $this->booking]));

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_contract_download_uses_the_chosen_signers()
    {
        $this->withoutVite();
        Storage::fake('s3');
        Storage::disk('s3')->put('default.png', 'fake image content');

        $this->band->update([
            'logo'    => '/images/default.png',
            'address' => '123 Test St',
            'city'    => 'Test City',
            'state'   => 'LA',
            'zip'     => '70506',
        ]);

        $first  = Contacts::factory()->create(['band_id' => $this->band->id, 'name' => 'First Contact']);
        $second = Contacts::factory()->create(['band_id' => $this->band->id, 'name' => 'Second Contact']);
        $this->booking->contacts()->attach([$first->id, $second->id], ['role' => 'Client']);
        $this->booking->contract()->create(['author_id' => $this->owner->id]);

        $rendered = [];
        $mock = \Mockery::mock(PdfGeneratorService::class);
        $mock->shouldReceive('generateFromHtml')
            ->andReturnUsing(function (string $html) use (&$rendered) {
                $rendered[] = $html;

                return '%PDF-1.4 fake pdf content';
            });
        $this->app->instance(PdfGeneratorService::class, $mock);

        $response = $this->actingAs($this->owner)->get(route('Download Booking Contract', [
            'band'       => $this->band,
            'booking'    => $this->booking,
            'signer_ids' => [$second->id],
        ]));

        $response->assertStatus(200);
        $this->assertCount(1, $rendered);
        $this->assertStringContainsString('<strong>Second Contact</strong>', $rendered[0]);
        $this->assertStringNotContainsString('signature:signer2', $rendered[0]);
    }

    public function test_contract_download_rejects_a_signer_not_on_the_booking()
    {
        $outsider = Contacts::factory()->create(['band_id' => $this->band->id]);

        $this->actingAs($this->owner)
            ->get(route('Download Booking Contract', [
                'band'       => $this->band,
                'booking'    => $this->booking,
                'signer_ids' => [$outsider->id],
            ]))
            ->assertSessionHasErrors('signer_ids.0');
    }

    public function test_enabling_portal_access_sets_password_change_required_flag()
    {
        $contact = Contacts::factory()->create([
            'band_id' => $this->band->id,
            'email' => 'test@example.com',
            'can_login' => false,
        ]);

        $this->booking->contacts()->attach($contact, ['role' => 'Client']);

        $response = $this->actingAs($this->owner)->post(
            route('booking.contact.enablePortal', [$this->band, $this->booking]),
            ['contact_id' => $contact->id]
        );

        $response->assertRedirect();
        $response->assertSessionHas('successMessage');

        // Verify the contact now has portal access
        $contact->refresh();
        $this->assertTrue($contact->can_login);
        $this->assertTrue($contact->password_change_required);
        $this->assertNotNull($contact->password);
    }

    public function test_enabling_portal_access_sends_notification()
    {
        \Notification::fake();

        $contact = Contacts::factory()->create([
            'band_id' => $this->band->id,
            'email' => 'test@example.com',
            'can_login' => false,
        ]);

        $this->booking->contacts()->attach($contact, ['role' => 'Client']);

        $response = $this->actingAs($this->owner)->post(
            route('booking.contact.enablePortal', [$this->band, $this->booking]),
            ['contact_id' => $contact->id]
        );

        $response->assertRedirect();

        // Assert notification was sent
        \Notification::assertSentTo(
            $contact,
            \App\Notifications\ContactPortalAccessGranted::class
        );
    }

    public function test_cannot_enable_portal_access_for_contact_not_on_booking()
    {
        $otherContact = Contacts::factory()->create([
            'band_id' => $this->band->id,
            'can_login' => false,
        ]);

        // Contact not attached to booking
        $response = $this->actingAs($this->owner)->post(
            route('booking.contact.enablePortal', [$this->band, $this->booking]),
            ['contact_id' => $otherContact->id]
        );

        $response->assertStatus(403);

        // Verify contact still doesn't have access
        $otherContact->refresh();
        $this->assertFalse($otherContact->can_login);
    }

    public function test_end_to_end_portal_access_and_login_flow()
    {
        \Notification::fake();

        // Step 1: Create a contact and attach to booking
        $contact = Contacts::factory()->create([
            'band_id' => $this->band->id,
            'email' => 'newcontact@example.com',
            'can_login' => false,
        ]);

        $this->booking->contacts()->attach($contact, ['role' => 'Client']);

        // Step 2: Band owner enables portal access
        $response = $this->actingAs($this->owner)->post(
            route('booking.contact.enablePortal', [$this->band, $this->booking]),
            ['contact_id' => $contact->id]
        );

        $response->assertRedirect();
        $response->assertSessionHas('successMessage');

        // Step 3: Verify contact has access and password_change_required flag set by the application
        $contact->refresh();
        $this->assertTrue($contact->can_login);
        $this->assertTrue($contact->password_change_required);
        $this->assertNotNull($contact->password);

        // Step 4: Capture the temporary password from the notification using reflection
        \Notification::assertSentTo(
            $contact,
            \App\Notifications\ContactPortalAccessGranted::class,
            function ($notification) use (&$temporaryPassword) {
                // Use reflection to access protected property
                $reflection = new \ReflectionClass($notification);
                $property = $reflection->getProperty('temporaryPassword');
                $property->setAccessible(true);
                $temporaryPassword = $property->getValue($notification);
                return true;
            }
        );

        $this->assertNotNull($temporaryPassword, 'Temporary password should be captured from notification');

        // Step 5: Log out any existing sessions and clear auth
        auth()->guard('contact')->logout();
        auth()->guard('web')->logout();

        // Step 6: Contact attempts to log in with temporary password from notification
        $loginResponse = $this->post(route('portal.login'), [
            'email' => 'newcontact@example.com',
            'password' => $temporaryPassword,
        ]);

        // Step 7: Should be redirected to password change page, NOT dashboard
        $loginResponse->assertRedirect(route('portal.password.change'));
        $this->assertAuthenticatedAs($contact, 'contact');

        // Step 7: Contact changes their password
        $changePasswordResponse = $this->actingAs($contact, 'contact')->post(route('portal.password.change'), [
            'current_password' => $temporaryPassword,
            'password' => 'mynewsecurepassword123',
            'password_confirmation' => 'mynewsecurepassword123',
        ]);

        // Step 8: After changing password, should be redirected to dashboard
        $changePasswordResponse->assertRedirect(route('portal.dashboard'));

        // Step 9: Verify password was changed and flag was cleared
        $contact->refresh();
        $this->assertTrue(\Hash::check('mynewsecurepassword123', $contact->password));
        $this->assertFalse($contact->password_change_required);

        // Step 10: Logout and log back in with new password - should go straight to dashboard
        $this->post(route('portal.logout'));
        $this->assertGuest('contact');

        $secondLoginResponse = $this->post(route('portal.login'), [
            'email' => 'newcontact@example.com',
            'password' => 'mynewsecurepassword123',
        ]);

        // Should go to dashboard now, not password change page
        $secondLoginResponse->assertRedirect(route('portal.dashboard'));
    }

    public function test_update_accepts_valid_deposit_percent(): void
    {
        $this->actingAs($this->owner)
            ->put(route('bands.booking.update', ['band' => $this->band->id, 'booking' => $this->booking->id]), [
                'name'            => $this->booking->name,
                'event_type_id'   => $this->booking->event_type_id,
                'price'           => '1000.00',
                'contract_option' => 'default',
                'deposit_type'    => 'percent',
                'deposit_value'   => '25',
            ])
            ->assertRedirect();

        $this->assertSame('percent', $this->booking->fresh()->deposit_type);
        $this->assertSame('25.00', (string) $this->booking->fresh()->deposit_value);
    }

    public function test_update_rejects_deposit_percent_above_100(): void
    {
        $this->actingAs($this->owner)
            ->put(route('bands.booking.update', ['band' => $this->band->id, 'booking' => $this->booking->id]), [
                'name'            => $this->booking->name,
                'event_type_id'   => $this->booking->event_type_id,
                'price'           => '1000.00',
                'contract_option' => 'default',
                'deposit_type'    => 'percent',
                'deposit_value'   => '125',
            ])
            ->assertSessionHasErrors('deposit_value');
    }

    public function test_update_rejects_deposit_amount_exceeding_price(): void
    {
        $this->actingAs($this->owner)
            ->put(route('bands.booking.update', ['band' => $this->band->id, 'booking' => $this->booking->id]), [
                'name'            => $this->booking->name,
                'event_type_id'   => $this->booking->event_type_id,
                'price'           => '1000.00',
                'contract_option' => 'default',
                'deposit_type'    => 'amount',
                'deposit_value'   => '1500',
            ])
            ->assertSessionHasErrors('deposit_value');
    }

    public function test_update_rejects_deposit_change_when_contract_is_signed(): void
    {
        \App\Models\Contracts::factory()->create([
            'contractable_id'   => $this->booking->id,
            'contractable_type' => \App\Models\Bookings::class,
            'status'            => 'completed',
        ]);

        $this->actingAs($this->owner)
            ->put(route('bands.booking.update', ['band' => $this->band->id, 'booking' => $this->booking->id]), [
                'name'            => $this->booking->name,
                'event_type_id'   => $this->booking->event_type_id,
                'price'           => '1000.00',
                'contract_option' => 'default',
                'deposit_type'    => 'amount',
                'deposit_value'   => '600',
            ])
            ->assertSessionHasErrors('deposit_type');
    }

    public function test_inertia_booking_response_includes_expected_deposit_amount(): void
    {
        $booking = \App\Models\Bookings::factory()->create([
            'band_id'       => $this->band->id,
            'price'         => '1000.00',
            'deposit_type'  => 'percent',
            'deposit_value' => '40.00',
        ]);

        $array = $booking->fresh()->toArray();
        $this->assertSame('400.00', $array['expected_deposit_amount']);
        $this->assertSame('percent', $array['deposit_type']);
        $this->assertSame('40.00', (string) $array['deposit_value']);
    }
}