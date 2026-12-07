<?php

namespace Tests\Feature\Api\Mobile;

use App\Models\BandMembers;
use App\Models\BandOwners;
use App\Models\BandPayoutConfig;
use App\Models\Bands;
use App\Models\Bookings;
use App\Models\EventMember;
use App\Models\Events;
use App\Models\PayoutMemberAdjustment;
use App\Models\Roster;
use App\Models\RosterMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Per-person payout adjustments: money moved to one person on a booking,
 * taken from a source chosen by whoever adds it.
 *
 * Config mirrors a real band's flow:
 *   gross $2000 -> band cut $200 -> subs fixed $200 each -> performers equal split
 * with one sub (the singer) and four rostered performers, so before any
 * adjustment: band 200, singer 200, performers 400 each.
 */
class PayoutMemberAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private string $token;
    private Bands $band;
    private Bookings $booking;
    private Events $event;
    private EventMember $singer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->band  = Bands::factory()->create();
        BandOwners::create(['band_id' => $this->band->id, 'user_id' => $this->owner->id]);
        $this->token = $this->owner->createToken('test')->plainTextToken;

        BandPayoutConfig::create([
            'band_id' => $this->band->id,
            'name' => 'Flow',
            'is_active' => true,
            'band_cut_type' => 'none',
            'band_cut_value' => 0,
            'member_payout_type' => 'equal_split',
            'include_owners' => true,
            'include_members' => true,
            'minimum_payout' => 0,
            'flow_diagram' => [
                'nodes' => [
                    ['id' => 'income', 'type' => 'income', 'data' => ['label' => 'Income']],
                    ['id' => 'cut', 'type' => 'bandCut', 'data' => ['label' => 'Band cut', 'cutType' => 'fixed', 'value' => 200]],
                    ['id' => 'subs', 'type' => 'payoutGroup', 'data' => [
                        'label' => 'Subs', 'sourceType' => 'roster',
                        'rosterConfig' => ['memberTypeFilter' => 'substitutes_only'],
                        'incomingAllocationType' => 'remainder',
                        'distributionMode' => 'fixed', 'fixedAmountPerMember' => 200,
                    ]],
                    ['id' => 'performers', 'type' => 'payoutGroup', 'data' => [
                        'label' => 'Performers', 'sourceType' => 'roster',
                        'rosterConfig' => ['memberTypeFilter' => 'members_only'],
                        'incomingAllocationType' => 'remainder',
                        'distributionMode' => 'equal_split',
                    ]],
                ],
                'edges' => [
                    ['source' => 'income', 'target' => 'cut'],
                    ['source' => 'cut', 'target' => 'subs'],
                    ['source' => 'subs', 'target' => 'performers'],
                ],
            ],
        ]);

        $this->booking = Bookings::factory()->create(['band_id' => $this->band->id, 'price' => 2000]);
        $this->event   = Events::factory()->create([
            'eventable_id' => $this->booking->id,
            'eventable_type' => Bookings::class,
            'value' => 2000,
        ]);

        $roster = Roster::factory()->create(['band_id' => $this->band->id]);
        for ($i = 1; $i <= 4; $i++) {
            $player = User::factory()->create(['name' => "Performer {$i}"]);
            $rm = RosterMember::factory()->user($player)->create(['roster_id' => $roster->id]);
            EventMember::create([
                'event_id' => $this->event->id,
                'band_id' => $this->band->id,
                'user_id' => $player->id,
                'roster_member_id' => $rm->id,
                'attendance_status' => 'attended',
            ]);
        }

        $singerUser   = User::factory()->create(['name' => 'Singer']);
        $this->singer = EventMember::create([
            'event_id' => $this->event->id,
            'band_id' => $this->band->id,
            'user_id' => $singerUser->id,
            'name' => 'Singer',
            'attendance_status' => 'attended',
        ]);
    }

    private function api(): self
    {
        return $this->withHeaders([
            'Authorization' => "Bearer {$this->token}",
            'X-Band-ID' => $this->band->id,
            'Accept' => 'application/json',
        ]);
    }

    private function url(string $suffix = ''): string
    {
        return "/api/mobile/bands/{$this->band->id}/bookings/{$this->booking->id}/payout{$suffix}";
    }

    private function adjust(array $body)
    {
        return $this->api()->postJson($this->url('/member-adjustments'), $body + [
            'event_member_id' => $this->singer->id,
        ]);
    }

    private function payoutResult(): array
    {
        return $this->api()->getJson($this->url())->assertOk()->json('result');
    }

    private function amountFor(array $result, string $name): float
    {
        return (float) collect($result['member_payouts'])->firstWhere('name', $name)['amount'];
    }

    public function test_baseline_without_adjustments(): void
    {
        $result = $this->payoutResult();

        $this->assertEquals(200, $result['band_cut']);
        $this->assertEquals(200, $this->amountFor($result, 'Singer'));
        $this->assertEquals(400, $this->amountFor($result, 'Performer 1'));
    }

    public function test_double_pay_taken_from_the_performers_group(): void
    {
        $this->adjust([
            'amount' => 200,
            'source' => 'payout_group',
            'source_node_id' => 'performers',
            'reason' => 'Covered piano',
        ])->assertCreated()->assertJsonPath('member_adjustment.reason', 'Covered piano');

        $result = $this->payoutResult();

        $this->assertEquals(400, $this->amountFor($result, 'Singer'));
        foreach (range(1, 4) as $i) {
            $this->assertEquals(350, $this->amountFor($result, "Performer {$i}"));
        }
        $this->assertEquals(200, $result['band_cut']);
        $this->assertEquals(2000, $result['total_amount']);
        $this->assertEquals(1800, $result['total_member_payout']);
        $this->assertSame('Performers', $result['member_adjustments'][0]['source_label']);
    }

    public function test_tip_as_extra_income_grows_the_total_and_nobody_else_changes(): void
    {
        $this->adjust(['amount' => 50, 'source' => 'extra_income', 'reason' => 'Tip'])->assertCreated();

        $result = $this->payoutResult();

        $this->assertEquals(250, $this->amountFor($result, 'Singer'));
        $this->assertEquals(400, $this->amountFor($result, 'Performer 1'));
        $this->assertEquals(2050, $result['total_amount']);
        $this->assertEquals(200, $result['band_cut']);
    }

    public function test_adjustment_from_the_band_cut(): void
    {
        $this->adjust(['amount' => 100, 'source' => 'band_cut'])->assertCreated();

        $result = $this->payoutResult();

        $this->assertEquals(300, $this->amountFor($result, 'Singer'));
        $this->assertEquals(100, $result['band_cut']);
        $this->assertEquals(400, $this->amountFor($result, 'Performer 1'));
    }

    public function test_from_everyone_else_is_proportional_to_their_pay(): void
    {
        $this->adjust(['amount' => 160, 'source' => 'everyone_else'])->assertCreated();

        $result = $this->payoutResult();

        // The four performers (400 each) are the only others being paid.
        $this->assertEquals(360, $this->amountFor($result, 'Singer'));
        $this->assertEquals(360, $this->amountFor($result, 'Performer 1'));
    }

    public function test_reason_is_optional_and_negative_amounts_are_allowed(): void
    {
        $this->adjust(['amount' => -50, 'source' => 'band_cut'])->assertCreated()
            ->assertJsonPath('member_adjustment.reason', null);

        $result = $this->payoutResult();

        $this->assertEquals(150, $this->amountFor($result, 'Singer'));
        $this->assertEquals(250, $result['band_cut']);
    }

    public function test_payout_response_lists_adjustments_and_sources(): void
    {
        $this->adjust(['amount' => 50, 'source' => 'extra_income', 'reason' => 'Tip'])->assertCreated();

        $response = $this->api()->getJson($this->url())->assertOk();

        $response->assertJsonPath('member_adjustments.0.recipient_name', 'Singer');
        $response->assertJsonPath('member_adjustments.0.amount', '50.00');
        $sources = collect($response->json('adjustment_sources'));
        $this->assertEqualsCanonicalizing(
            ['extra_income', 'band_cut', 'payout_group', 'everyone_else'],
            $sources->pluck('source')->unique()->values()->all()
        );
        $this->assertEqualsCanonicalizing(['subs', 'performers'], $sources->whereNotNull('node_id')->pluck('node_id')->all());
        $singer = collect($response->json('result.member_payouts'))->firstWhere('name', 'Singer');
        $this->assertSame('Tip', $singer['adjustments'][0]['reason']);
    }

    public function test_delete_restores_the_original_split(): void
    {
        $id = $this->adjust(['amount' => 200, 'source' => 'payout_group', 'source_node_id' => 'performers'])
            ->assertCreated()->json('member_adjustment.id');

        $this->api()->deleteJson($this->url("/member-adjustments/{$id}"))->assertOk();

        $this->assertSoftDeleted('payout_member_adjustments', ['id' => $id]);
        $this->assertEquals(400, $this->amountFor($this->payoutResult(), 'Performer 1'));
    }

    public function test_unknown_payout_group_is_rejected(): void
    {
        $this->adjust(['amount' => 50, 'source' => 'payout_group', 'source_node_id' => 'nope'])
            ->assertUnprocessable()->assertJsonValidationErrors('source_node_id');
    }

    public function test_person_from_another_booking_is_rejected(): void
    {
        $other = Bookings::factory()->create(['band_id' => $this->band->id]);
        $otherEvent = Events::factory()->create(['eventable_id' => $other->id, 'eventable_type' => Bookings::class]);
        $stranger = EventMember::create([
            'event_id' => $otherEvent->id, 'band_id' => $this->band->id, 'name' => 'Stranger',
        ]);

        $this->adjust(['event_member_id' => $stranger->id, 'amount' => 50, 'source' => 'extra_income'])
            ->assertUnprocessable()->assertJsonValidationErrors('event_member_id');
    }

    public function test_member_without_write_bookings_cannot_add(): void
    {
        $member = User::factory()->create();
        BandMembers::create(['band_id' => $this->band->id, 'user_id' => $member->id]);
        $token = $member->createToken('m')->plainTextToken;

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'X-Band-ID' => $this->band->id,
            'Accept' => 'application/json',
        ])->postJson($this->url('/member-adjustments'), [
            'event_member_id' => $this->singer->id, 'amount' => 50, 'source' => 'extra_income',
        ])->assertForbidden();

        $this->assertSame(0, PayoutMemberAdjustment::count());
    }

    public function test_sub_sees_their_adjusted_pay_on_the_event(): void
    {
        $this->adjust(['amount' => 200, 'source' => 'payout_group', 'source_node_id' => 'performers'])->assertCreated();

        $config = BandPayoutConfig::where('band_id', $this->band->id)->first();
        $result = $config->calculatePayouts(2000, null, $this->booking->fresh());

        $this->assertEquals(400, \App\Models\Payout::amountForUserInResult($result, User::find($this->singer->user_id)));
    }

    public function test_adjustment_shows_when_the_gross_is_zero(): void
    {
        $this->adjust(['amount' => 75, 'source' => 'extra_income', 'reason' => 'Tip'])->assertCreated();
        // A free gig: the gross is overridden down to $0.
        $payout = $this->booking->fresh()->payout;
        $payout->adjustments()->create(['amount' => -2000, 'description' => 'Free gig', 'created_by' => $this->owner->id]);
        $payout->recalculateAdjustedAmount();

        $result = $this->payoutResult();

        // Before, a $0 gross skipped the calculation entirely (result null).
        $this->assertNotNull($result);
        $this->assertEquals(75, $result['total_amount']);
        $singer = collect($result['member_payouts'])->firstWhere('name', 'Singer');
        $this->assertSame('Tip', $singer['adjustments'][0]['reason']);
    }

    public function test_recipient_does_not_fund_their_own_adjustment(): void
    {
        $performer1 = EventMember::where('event_id', $this->event->id)->whereNotNull('roster_member_id')->orderBy('id')->first();

        $this->adjust([
            'event_member_id' => $performer1->id,
            'amount' => 300,
            'source' => 'payout_group',
            'source_node_id' => 'performers',
        ])->assertCreated();

        $result = $this->payoutResult();

        $this->assertEquals(700, $this->amountFor($result, 'Performer 1'));
        foreach (range(2, 4) as $i) {
            $this->assertEquals(300, $this->amountFor($result, "Performer {$i}"));
        }
        $this->assertEquals(1800, $result['total_member_payout']);
    }

    public function test_odd_cents_are_conserved(): void
    {
        $this->adjust(['amount' => 0.03, 'source' => 'payout_group', 'source_node_id' => 'performers'])->assertCreated();

        $result = $this->payoutResult();

        $sum = collect($result['member_payouts'])->sum(fn ($p) => round($p['amount'] * 100));
        $this->assertSame(180000, (int) $sum);
        $this->assertEquals(200.03, $this->amountFor($result, 'Singer'));
    }

    public function test_same_named_unlinked_subs_are_told_apart(): void
    {
        $first = EventMember::create([
            'event_id' => $this->event->id, 'band_id' => $this->band->id,
            'name' => 'Drum sub', 'attendance_status' => 'attended',
        ]);
        $second = EventMember::create([
            'event_id' => $this->event->id, 'band_id' => $this->band->id,
            'name' => 'Drum sub', 'attendance_status' => 'attended',
        ]);

        $this->adjust(['event_member_id' => $second->id, 'amount' => 50, 'source' => 'band_cut'])->assertCreated();

        $rows = collect($this->payoutResult()['member_payouts'])->where('name', 'Drum sub')->values();
        $byEventMember = $rows->keyBy('event_member_id');
        $this->assertEquals(200, $byEventMember[$first->id]['amount']);
        $this->assertEquals(250, $byEventMember[$second->id]['amount']);
    }

    public function test_cached_calculation_result_is_refreshed(): void
    {
        $this->payoutResult();
        $id = $this->adjust(['amount' => 200, 'source' => 'payout_group', 'source_node_id' => 'performers'])
            ->assertCreated()->json('member_adjustment.id');

        $cached = $this->booking->fresh()->payout->calculation_result;
        $this->assertEquals(400, $this->amountFor($cached, 'Singer'));

        $this->api()->deleteJson($this->url("/member-adjustments/{$id}"))->assertOk();

        $cached = $this->booking->fresh()->payout->calculation_result;
        $this->assertEquals(200, $this->amountFor($cached, 'Singer'));
    }

    public function test_legacy_payment_group_display_is_synced(): void
    {
        $config = new BandPayoutConfig(['band_id' => $this->band->id]);
        $result = [
            'total_amount' => 1000, 'distributable_amount' => 1000, 'band_cut' => 0,
            'total_member_payout' => 1000, 'remaining' => 0,
            'member_payouts' => [
                ['name' => 'A', 'user_id' => 1, 'amount' => 500.0, 'group_index' => 0, 'group_payout_index' => 0],
                ['name' => 'B', 'user_id' => 2, 'amount' => 500.0, 'group_index' => 0, 'group_payout_index' => 1],
            ],
            'payment_group_payouts' => [[
                'group_name' => 'Players',
                'payouts' => [
                    ['user_name' => 'A', 'user_id' => 1, 'amount' => 500.0],
                    ['user_name' => 'B', 'user_id' => 2, 'amount' => 500.0],
                ],
                'total' => 1000,
            ]],
        ];
        $toA = new PayoutMemberAdjustment([
            'user_id' => 1, 'recipient_name' => 'A', 'amount' => 100, 'source' => 'everyone_else',
        ]);
        $toNewcomer = new PayoutMemberAdjustment([
            'user_id' => 3, 'recipient_name' => 'C', 'amount' => 20, 'source' => 'extra_income',
        ]);

        $out = $config->applyMemberAdjustments($result, [$toA, $toNewcomer]);

        $group = $out['payment_group_payouts'][0];
        $this->assertEquals(600, $group['payouts'][0]['amount']);
        $this->assertEquals(400, $group['payouts'][1]['amount']);
        $this->assertEquals(1000, $group['total']);
        $this->assertSame('Individual adjustments', $out['payment_group_payouts'][1]['group_name']);
        $this->assertEquals(20, $out['payment_group_payouts'][1]['total']);
    }

    public function test_payout_events_name_unregistered_roster_members(): void
    {
        $roster = Roster::where('band_id', $this->band->id)->first();
        $rm = RosterMember::factory()->create(['roster_id' => $roster->id, 'user_id' => null, 'name' => 'Guest Keys']);
        $em = EventMember::create([
            'event_id' => $this->event->id, 'band_id' => $this->band->id,
            'roster_member_id' => $rm->id, 'attendance_status' => 'attended',
        ]);

        $member = collect($this->api()->getJson($this->url())->assertOk()->json('events.0.members'))
            ->firstWhere('id', $em->id);

        $this->assertSame('Guest Keys', $member['name']);
        $this->assertSame($rm->id, $member['roster_member_id']);
    }

    public function test_whole_cents_are_conserved_over_a_fractional_base_split(): void
    {
        $config = new BandPayoutConfig(['band_id' => $this->band->id]);
        $third = 100 / 3;
        $result = [
            'total_amount' => 100, 'distributable_amount' => 100, 'band_cut' => 0,
            'total_member_payout' => 100, 'remaining' => 0,
            'member_payouts' => [
                ['name' => 'A', 'user_id' => 1, 'amount' => $third],
                ['name' => 'B', 'user_id' => 2, 'amount' => $third],
                ['name' => 'C', 'user_id' => 3, 'amount' => $third],
            ],
        ];
        $tip = new PayoutMemberAdjustment([
            'user_id' => 4, 'recipient_name' => 'D', 'amount' => 0.01, 'source' => 'everyone_else',
        ]);

        $out = $config->applyMemberAdjustments($result, [$tip]);

        $cents = collect($out['member_payouts'])->sum(fn ($p) => (int) round($p['amount'] * 100));
        $this->assertSame(10000, $cents);
        $this->assertEquals(0.01, collect($out['member_payouts'])->firstWhere('name', 'D')['amount']);
    }

    public function test_recipient_matched_by_account_in_an_all_members_group_does_not_fund_themselves(): void
    {
        $config = new BandPayoutConfig(['band_id' => $this->band->id]);
        $result = [
            'total_amount' => 300, 'distributable_amount' => 300, 'band_cut' => 0,
            'total_member_payout' => 300, 'remaining' => 0,
            'member_payouts' => [
                ['name' => 'Keys', 'user_id' => 9, 'roster_member_id' => 5, 'amount' => 100.0, 'node_id' => 'roster'],
                ['name' => 'Keys', 'user_id' => 9, 'roster_member_id' => null, 'amount' => 100.0, 'node_id' => 'all'],
                ['name' => 'Bass', 'user_id' => 10, 'roster_member_id' => null, 'amount' => 100.0, 'node_id' => 'all'],
            ],
        ];
        $bonus = new PayoutMemberAdjustment([
            'user_id' => 9, 'roster_member_id' => 5, 'recipient_name' => 'Keys',
            'amount' => 50, 'source' => 'everyone_else',
        ]);

        $out = $config->applyMemberAdjustments($result, [$bonus])['member_payouts'];

        $this->assertEquals(150, $out[0]['amount']);
        $this->assertEquals(100, $out[1]['amount']);
        $this->assertEquals(50, $out[2]['amount']);
    }

    public function test_legacy_equal_split_stats_include_the_adjustment(): void
    {
        $config = BandPayoutConfig::where('band_id', $this->band->id)->first();
        $config->update(['flow_diagram' => null, 'member_payout_type' => 'equal_split']);
        $this->adjust(['amount' => 100, 'source' => 'extra_income'])->assertCreated();

        $singer = User::find($this->singer->user_id);
        $booking = $this->booking->fresh(['payout.memberAdjustments', 'payout.adjustments']);
        $band = $this->band->fresh('activePayoutConfig');
        $booking->payout->calculation_result = null; // force the uncached path

        $service = new \App\Services\UserStatsService($singer);
        $share = (fn () => $this->calculateUserShareFromBooking($band, $booking, []))->call($service);

        // Five attendees split $2000 equally (400 each), plus the $100 tip.
        $this->assertEqualsWithDelta(50000, $share, 1);
    }

    /** A legacy equal-split band with two owners and a booking nobody is rostered on. */
    private function anonymousLegacyBooking(): array
    {
        $band = Bands::factory()->create();
        $owners = User::factory()->count(2)->create();
        foreach ($owners as $o) {
            BandOwners::create(['band_id' => $band->id, 'user_id' => $o->id]);
        }
        BandPayoutConfig::create([
            'band_id' => $band->id, 'name' => 'Legacy', 'is_active' => true,
            'band_cut_type' => 'none', 'band_cut_value' => 0,
            'member_payout_type' => 'equal_split',
            'include_owners' => true, 'include_members' => true, 'minimum_payout' => 0,
        ]);
        $booking = Bookings::factory()->create(['band_id' => $band->id, 'price' => 100]);
        Events::factory()->create([
            'eventable_id' => $booking->id, 'eventable_type' => Bookings::class, 'value' => 100,
        ]);

        return [$band, $owners, $booking];
    }

    private function statsShare(User $user, Bands $band, Bookings $booking, array $status): float
    {
        $booking = $booking->fresh(['payout.memberAdjustments', 'payout.adjustments']);
        $booking->payout->calculation_result = null; // the uncached path
        $band = $band->fresh('activePayoutConfig');
        $band->owners_count = 2;
        $band->members_count = 0;

        return (fn () => $this->calculateUserShareFromBooking($band, $booking, $status))
            ->call(new \App\Services\UserStatsService($user));
    }

    private function directAdjustment(Bookings $booking, User $to, float $amount, string $source): void
    {
        $payout = $booking->fresh()->payout ?? $booking->payout()->create([
            'band_id' => $booking->band_id, 'base_amount' => 100, 'adjusted_amount' => 100,
        ]);
        PayoutMemberAdjustment::create([
            'payout_id' => $payout->id,
            'user_id' => $to->id, 'recipient_name' => $to->name,
            'amount' => $amount, 'source' => $source, 'created_by' => $to->id,
        ]);
    }

    public function test_anonymous_legacy_stats_take_funding_from_the_pool(): void
    {
        [$band, $owners, $booking] = $this->anonymousLegacyBooking();
        $this->directAdjustment($booking, $owners[0], 10, 'everyone_else');

        $owner = ['is_owner' => true, 'is_member' => false];
        $first = $this->statsShare($owners[0], $band, $booking, $owner);
        $second = $this->statsShare($owners[1], $band, $booking, $owner);

        // $100 pool: the $10 comes out of both anonymous shares, so the two
        // still add up to $100 (55 + 45) rather than 60 + 50.
        $this->assertEqualsWithDelta(5500, $first, 1);
        $this->assertEqualsWithDelta(4500, $second, 1);
    }

    public function test_anonymous_legacy_stats_keep_adjustment_only_income(): void
    {
        [$band, , $booking] = $this->anonymousLegacyBooking();
        $guest = User::factory()->create();
        $this->directAdjustment($booking, $guest, 20, 'extra_income');

        $share = $this->statsShare($guest, $band, $booking, ['is_owner' => false, 'is_member' => false]);

        $this->assertEqualsWithDelta(2000, $share, 1);
    }
}
