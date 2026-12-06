<?php

namespace Tests\Feature\Api\Mobile;

use App\Models\BandOwners;
use App\Models\Bands;
use App\Models\Bookings;
use App\Models\EventMember;
use App\Models\Events;
use App\Models\Roster;
use App\Models\RosterMember;
use App\Models\RosterSlot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Clearing a roster slot from the mobile app (removing a member without
 * picking a sub) must remove the EventMember row, not blank it — a blanked
 * row showed up on the web app as an "Unknown" member on the performance.
 */
class AssignSubClearRemovesMemberTest extends TestCase
{
    use RefreshDatabase;

    private string $ownerToken;
    private Bands $band;
    private Events $event;
    private RosterSlot $slot;
    private RosterMember $rosterMember;
    private EventMember $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('db:seed', ['--class' => 'SubRolesPermissionsSeeder']);
        \setPermissionsTeamId(0);

        $owner      = User::factory()->create();
        $this->band = Bands::factory()->create();
        BandOwners::create(['user_id' => $owner->id, 'band_id' => $this->band->id]);
        $this->ownerToken = $owner->createToken('test-device')->plainTextToken;

        $roster     = Roster::factory()->create(['band_id' => $this->band->id]);
        $this->slot = RosterSlot::create(['roster_id' => $roster->id, 'name' => 'Drums', 'quantity' => 1]);

        $player             = User::factory()->create();
        $this->rosterMember = RosterMember::factory()->user($player)->create([
            'roster_id' => $roster->id,
            'slot_id'   => $this->slot->id,
        ]);

        $booking     = Bookings::factory()->create(['band_id' => $this->band->id]);
        $this->event = Events::factory()->create([
            'eventable_id'   => $booking->id,
            'eventable_type' => 'App\\Models\\Bookings',
            'date'           => now()->addDays(7)->format('Y-m-d'),
            'roster_id'      => $roster->id,
        ]);

        // Creating an event with a roster seeds its members from the roster.
        $this->member = EventMember::where('event_id', $this->event->id)
            ->where('roster_member_id', $this->rosterMember->id)
            ->firstOrFail();
    }

    private function assignSub(int $memberId, array $body)
    {
        return $this->withToken($this->ownerToken)
            ->postJson("/api/mobile/events/{$this->event->key}/members/{$memberId}/sub", $body);
    }

    public function test_clear_removes_the_member_instead_of_blanking_it(): void
    {
        $this->assignSub($this->member->id, ['clear' => true])->assertOk();

        $this->assertSoftDeleted('event_members', ['id' => $this->member->id]);
        $this->assertSame(0, EventMember::where('event_id', $this->event->id)->count());
    }

    public function test_cleared_slot_shows_as_unfilled_on_mobile(): void
    {
        $this->assignSub($this->member->id, ['clear' => true])->assertOk();

        $members = $this->withToken($this->ownerToken)
            ->withHeaders(['X-Band-ID' => $this->band->id])
            ->getJson("/api/mobile/events/{$this->event->key}")
            ->assertOk()
            ->json('event.members');

        $this->assertCount(1, $members);
        $this->assertNull($members[0]['id']);
        $this->assertSame($this->slot->id, $members[0]['slot_id']);
        $this->assertFalse($members[0]['is_filled']);
    }

    public function test_reassigning_same_person_to_cleared_slot_restores_their_row(): void
    {
        $this->assignSub($this->member->id, ['clear' => true])->assertOk();

        // Fresh client sees a synthetic slot (id null) and posts memberId 0.
        $this->assignSub(0, [
            'slot_id'          => $this->slot->id,
            'roster_member_id' => $this->rosterMember->id,
        ])->assertOk();

        $this->assertNotSoftDeleted('event_members', ['id' => $this->member->id]);
        $this->assertSame(1, EventMember::where('event_id', $this->event->id)->count());
    }

    public function test_stale_client_can_assign_into_cleared_member_id(): void
    {
        $this->assignSub($this->member->id, ['clear' => true])->assertOk();

        $this->assignSub($this->member->id, ['name' => 'Fill In Drummer'])->assertOk();

        $fresh = $this->member->fresh();
        $this->assertFalse($fresh->trashed());
        $this->assertSame('Fill In Drummer', $fresh->name);
    }

    public function test_invalid_body_does_not_revive_a_cleared_member(): void
    {
        $this->assignSub($this->member->id, ['clear' => true])->assertOk();

        $this->assignSub($this->member->id, [])->assertStatus(422);

        $this->assertSoftDeleted('event_members', ['id' => $this->member->id]);
    }
}
