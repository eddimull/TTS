<?php

namespace App\Services\Reports;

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
     * Payroll: what each person earned from performances dated in $year, as
     * the band's payout configuration splits each booking (the same estimate
     * the booking's Payout page shows). Cancelled bookings and performances
     * that haven't happened yet are left out.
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
            ->with(['payout', 'events'])
            ->get()
            ->filter(function (Bookings $booking) use ($year, $today) {
                $date = $booking->start_date;

                return $date && $date->year === $year && $date->copy()->startOfDay()->lte($today);
            })
            ->sortBy(fn (Bookings $b) => [$b->start_date->format('Y-m-d'), $b->id])
            ->values();

        $rows = [];
        $payees = [];
        $bandCut = 0.0;
        $gross = 0.0;
        $unconfigured = 0;

        foreach ($bookings as $booking) {
            ['result' => $result] = $this->estimator->estimate($booking, $band->id);
            $date = $booking->start_date->format('Y-m-d');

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
     * Deposits: unearned revenue at the end of $year. Every booking payment
     * received on or before Dec 31 of $year for a performance dated after
     * that year, whenever it was received: a 2024 deposit for a 2026 show is
     * on both the 2024 and 2025 reports. The prior year-end balance comes
     * along as the opening figure.
     */
    public function deposits(Bands $band, int $year): array
    {
        $rows = $this->unearnedAtYearEnd($band, $year);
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
                'as_of' => "{$year}-12-31",
                'count' => $rows->count(),
                'total' => $sum($rows),
                'received_this_year' => $sum($rows->filter(fn ($r) => (int) substr($r['date'], 0, 4) === $year)),
                'received_earlier' => $sum($rows->filter(fn ($r) => (int) substr($r['date'], 0, 4) < $year)),
                'for_cancelled_bookings' => $sum($rows->where('booking_status', 'cancelled')),
                'prior_year_end_total' => $sum($this->unearnedAtYearEnd($band, $year - 1)),
                'by_performance_year' => $byYear,
            ],
            'rows' => $rows->map(fn ($r) => collect($r)->except('timing')->all())->all(),
        ];
    }

    /** Booking payments held on Dec 31 of $year for performances after it. */
    private function unearnedAtYearEnd(Bands $band, int $year): Collection
    {
        return $this->bookingPayments($band)
            ->where('date', '<=', Carbon::create($year, 12, 31)->endOfDay())
            ->whereHasMorph('payable', [Bookings::class], fn ($q) => $q->whereHas('events', fn ($e) => $e->whereYear('date', '>', $year)))
            ->get()
            ->map(fn (Payments $p) => $this->paymentRow($p))
            ->filter(fn ($r) => $r['performance_year'] !== null && $r['performance_year'] > $year)
            ->values();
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
            ->with(['payer', 'payable'])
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
