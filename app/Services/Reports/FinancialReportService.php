<?php

namespace App\Services\Reports;

use App\Models\BandPayoutConfig;
use App\Models\Bands;
use App\Models\Bookings;
use App\Models\Payments;
use App\Services\BookingPayoutEstimator;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Year-scoped financial reports for tax prep. Each report returns
 *   ['report' => key, 'year' => int, 'summary' => [...], 'rows' => [...]]
 * where every money value is a float in dollars rounded to cents, so the same
 * structure feeds the JSON preview and the CSV export.
 *
 * Read-only: payroll goes through BookingPayoutEstimator, which never saves.
 */
class FinancialReportService
{
    public const REPORTS = ['payroll', 'deposits', 'payments'];

    public function __construct(private readonly BookingPayoutEstimator $estimator) {}

    public function build(string $report, Bands $band, int $year): array
    {
        return match ($report) {
            'payroll' => $this->payroll($band, $year),
            'deposits' => $this->deposits($band, $year),
            'payments' => $this->paymentsReceived($band, $year),
        };
    }

    /**
     * Payroll: what each person earned from bookings completed in $year, as
     * the band's payout configuration splits each booking (the same estimate
     * the booking's Payout page shows). A booking counts once all of its
     * events have happened, dated by its last event, so a multi-night run
     * from December into January is January's and one still partly upcoming
     * isn't in yet. Cancelled bookings are left out.
     *
     * The app doesn't record when members were actually paid, so this is
     * earnings by performance date, not a ledger of disbursements.
     */
    public function payroll(Bands $band, int $year): array
    {
        $today = Carbon::today();

        $bookings = Bookings::query()
            ->where('band_id', $band->id)
            ->where('status', '!=', 'cancelled')
            ->whereHas('events', fn ($q) => $q->whereYear('date', $year))
            // Everything BandPayoutConfig::calculateAttendanceWeights() reads,
            // so a year of bookings doesn't query per event and member.
            ->with([
                'payout',
                'events.eventMembers.bandRole',
                'events.eventMembers.user',
                'events.eventMembers.rosterMember.bandRole',
                'events.eventMembers.rosterMember.user',
            ])
            ->get()
            ->filter(function (Bookings $booking) use ($year, $today) {
                $date = $booking->end_date;

                return $date && $date->year === $year && $date->copy()->startOfDay()->lte($today);
            })
            ->sortBy(fn (Bookings $b) => [$b->end_date->format('Y-m-d'), $b->id])
            ->values();

        $configs = BandPayoutConfig::where('band_id', $band->id)
            ->with(['band.paymentGroups.users'])
            ->get();

        $rows = [];
        $payees = [];
        $bandCut = 0.0;
        $gross = 0.0;
        $unconfigured = 0;

        foreach ($bookings as $booking) {
            ['result' => $result] = $this->estimator->estimate($booking, $band->id, $configs);
            $date = $booking->end_date->format('Y-m-d');

            if (! $result) {
                $unconfigured++;
                continue;
            }

            $gross += (float) ($result['total_amount'] ?? 0);
            $bandCut += (float) ($result['band_cut'] ?? 0);

            foreach ($result['member_payouts'] ?? [] as $payout) {
                $amount = round((float) ($payout['amount'] ?? 0), 2);
                if ($amount == 0.0) {
                    continue;
                }

                $name = trim((string) ($payout['name'] ?? '')) ?: 'Unnamed';
                $userId = $payout['user_id'] ?? null;
                $type = $payout['type'] ?? null;
                $role = $payout['role'] ?? ($payout['group_name'] ?? null);

                // Same person across bookings: by account when they have one,
                // else by roster slot, else by name.
                $key = $userId ? "u{$userId}"
                    : (! empty($payout['roster_member_id']) ? "r{$payout['roster_member_id']}" : 'n'.mb_strtolower($name));

                $rows[] = [
                    'payee_key' => $key,
                    'date' => $date,
                    'booking_id' => $booking->id,
                    'booking' => $booking->name,
                    'payee' => $name,
                    'user_id' => $userId,
                    'type' => $type,
                    'role' => $role,
                    'amount' => $amount,
                ];

                $payees[$key] ??= [
                    'payee' => $name,
                    'user_id' => $userId,
                    'type' => $type,
                    'bookings' => [],
                    'total' => 0.0,
                ];
                $payees[$key]['bookings'][$booking->id] = true;
                $payees[$key]['total'] += $amount;
            }
        }

        $threshold = self::necThreshold($year);
        $payeeRows = collect($payees)
            ->map(fn ($p, $key) => [
                'payee_key' => $key,
                'payee' => $p['payee'],
                'user_id' => $p['user_id'],
                'type' => $p['type'],
                'gigs' => count($p['bookings']),
                'total' => round($p['total'], 2),
                'meets_1099_threshold' => round($p['total'], 2) >= $threshold,
            ])
            ->sortByDesc('total')
            ->values()
            ->all();

        $memberTotal = round(array_sum(array_column($rows, 'amount')), 2);

        return [
            'report' => 'payroll',
            'year' => $year,
            'summary' => [
                'bookings' => $bookings->count(),
                'bookings_without_payout_config' => $unconfigured,
                'gross' => round($gross, 2),
                'total_paid_out' => $memberTotal,
                'band_cut' => round($bandCut, 2),
                'payee_count' => count($payeeRows),
                'nec_threshold' => $threshold,
                'payees' => $payeeRows,
            ],
            'rows' => $rows,
        ];
    }

    /**
     * Deposits: booking payments received during $year before the day of the
     * performance they're for, whether that show was later the same year or
     * in a later year. Each deposit is on the report for the year it was
     * received and no other.
     */
    public function deposits(Bands $band, int $year): array
    {
        $rows = $this->bookingPayments($band)
            ->whereYear('date', $year)
            ->get()
            ->map(fn (Payments $p) => $this->paymentRow($p))
            ->filter(fn ($r) => $r['timing'] === 'before')
            ->values();

        $sum = fn (Collection $c) => round($c->sum('amount'), 2);

        $byYear = $rows
            ->groupBy('performance_year')
            ->map(fn (Collection $g, $perfYear) => [
                'performance_year' => (int) $perfYear,
                'count' => $g->count(),
                'amount' => $sum($g),
            ])
            ->sortBy('performance_year')
            ->values()
            ->all();

        return [
            'report' => 'deposits',
            'year' => $year,
            'summary' => [
                'count' => $rows->count(),
                'total' => $sum($rows),
                'for_this_year' => $sum($rows->where('performance_year', $year)),
                'for_later_years' => $sum($rows->filter(fn ($r) => $r['performance_year'] > $year)),
                'for_cancelled_bookings' => $sum($rows->where('booking_status', 'cancelled')),
                'by_performance_year' => $byYear,
            ],
            'rows' => $rows->map(fn ($r) => collect($r)->except('timing')->all())->all(),
        ];
    }

    /**
     * Every payment received in $year (gross receipts, cash basis), with
     * whether it arrived before the performance it's for.
     */
    public function paymentsReceived(Bands $band, int $year): array
    {
        $rows = Payments::query()
            ->where('band_id', $band->id)
            ->where('status', 'paid')
            ->whereNotNull('date')
            ->whereYear('date', $year)
            ->with(['payer', 'payable' => fn ($q) => $q->morphWith([Bookings::class => ['events']])])
            ->orderBy('date')
            ->orderBy('id')
            ->get()
            ->map(fn (Payments $p) => $this->paymentRow($p))
            ->values();

        $byMonth = [];
        for ($m = 1; $m <= 12; $m++) {
            $byMonth[] = [
                'month' => $m,
                'amount' => round($rows->filter(fn ($r) => (int) substr($r['date'], 5, 2) === $m)->sum('amount'), 2),
            ];
        }

        $byMethod = $rows
            ->groupBy(fn ($r) => $r['method'] ?? 'Unspecified')
            ->map(fn (Collection $g, $method) => [
                'method' => $method,
                'count' => $g->count(),
                'amount' => round($g->sum('amount'), 2),
            ])
            ->sortByDesc('amount')
            ->values()
            ->all();

        return [
            'report' => 'payments',
            'year' => $year,
            'summary' => [
                'count' => $rows->count(),
                'total' => round($rows->sum('amount'), 2),
                'before_performance' => round($rows->where('timing', 'before')->sum('amount'), 2),
                'on_or_after_performance' => round($rows->where('timing', 'after')->sum('amount'), 2),
                'by_month' => $byMonth,
                'by_method' => $byMethod,
            ],
            'rows' => $rows->all(),
        ];
    }

    /**
     * 1099-NEC reporting threshold for payments made in $year: $600 through
     * 2025, $2,000 from 2026 (One Big Beautiful Bill Act). Surfaced as a hint
     * for the band's accountant, not a filing decision.
     */
    public static function necThreshold(int $year): float
    {
        return $year >= 2026 ? 2000.0 : 600.0;
    }

    private function bookingPayments(Bands $band)
    {
        return Payments::query()
            ->where('band_id', $band->id)
            ->where('payable_type', Bookings::class)
            ->where('status', 'paid')
            ->whereNotNull('date')
            ->with(['payer', 'payable' => fn ($q) => $q->with('events')])
            ->orderBy('date')
            ->orderBy('id');
    }

    private function paymentRow(Payments $payment): array
    {
        $payable = $payment->payable;
        $paid = Carbon::parse($payment->date)->startOfDay();
        $performance = $payable instanceof Bookings ? $payable->start_date?->copy()->startOfDay() : null;

        $timing = match (true) {
            $performance === null => null,
            $paid->lt($performance) => 'before',
            default => 'after',
        };

        return [
            'date' => $paid->format('Y-m-d'),
            'amount' => round((int) $payment->getRawOriginal('amount') / 100, 2),
            'description' => $payment->name,
            'payer' => $payment->payer?->name,
            'method' => $payment->payment_type?->label(),
            'booking_id' => $payable instanceof Bookings ? $payable->id : null,
            'booking' => $payable?->name,
            'booking_status' => $payable instanceof Bookings ? $payable->status : null,
            'performance_date' => $performance?->format('Y-m-d'),
            'performance_year' => $performance?->year,
            'days_before' => $timing === 'before' ? (int) $paid->diffInDays($performance) : null,
            'timing' => $timing,
        ];
    }
}
