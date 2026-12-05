<?php

namespace App\Services\Reports;

/**
 * Flattens a FinancialReportService report into a single-table CSV that opens
 * cleanly in Excel / Numbers / Google Sheets: one header row, one record per
 * line, plain numbers for money (no "$" or thousands separators) so columns
 * sum, and ISO dates.
 */
class FinancialReportCsv
{
    /** Report keys accepted for export; payroll_summary is the per-payee roll-up. */
    public const EXPORTS = ['payroll', 'payroll_summary', 'deposits', 'payments'];

    /**
     * @return array{filename: string, content: string}
     */
    public function render(string $export, array $report, string $bandName, ?string $payeeKey = null): array
    {
        // One person's payroll: their gigs only, named in the filename.
        $payeeName = null;
        if ($export === 'payroll' && $payeeKey !== null) {
            $report['rows'] = array_values(array_filter($report['rows'], fn ($r) => $r['payee_key'] === $payeeKey));
            $payeeName = collect($report['summary']['payees'])->firstWhere('payee_key', $payeeKey)['payee'] ?? null;
            abort_if($payeeName === null, 404, 'No payroll for that person this year.');
        }

        [$columns, $records] = match ($export) {
            'payroll' => [
                ['Performance date', 'Booking', 'Booking ID', 'Payee', 'Payee type', 'Role / group', 'Amount'],
                [
                    ...array_map(fn ($r) => [
                        $r['date'], $r['booking'], $r['booking_id'], $r['payee'],
                        $r['type'], $r['role'], $this->money($r['amount']),
                    ], $report['rows']),
                    // A single person's breakdown ends with their total.
                    ...($payeeName !== null ? [['', '', '', $payeeName, '', 'Total', $this->money(array_sum(array_column($report['rows'], 'amount')))]] : []),
                ],
            ],
            'payroll_summary' => [
                ['Payee', 'Payee type', 'Gigs', 'Total', 'At or above 1099-NEC threshold ($'.number_format($report['summary']['nec_threshold']).')'],
                array_map(fn ($p) => [
                    $p['payee'], $p['type'], $p['gigs'], $this->money($p['total']),
                    $p['meets_1099_threshold'] ? 'Yes' : 'No',
                ], $report['summary']['payees']),
            ],
            'deposits' => [
                ['Date received', 'Amount', 'Payer', 'Description', 'Method', 'Booking', 'Booking ID', 'Booking status', 'Performance date', 'Performance year', 'Days before performance'],
                array_map(fn ($r) => [
                    $r['date'], $this->money($r['amount']), $r['payer'], $r['description'], $r['method'],
                    $r['booking'], $r['booking_id'], $r['booking_status'], $r['performance_date'],
                    $r['performance_year'], $r['days_before'],
                ], $report['rows']),
            ],
            'payments' => [
                ['Date received', 'Amount', 'Payer', 'Description', 'Method', 'Booking', 'Booking ID', 'Booking status', 'Performance date', 'Received'],
                array_map(fn ($r) => [
                    $r['date'], $this->money($r['amount']), $r['payer'], $r['description'], $r['method'],
                    $r['booking'], $r['booking_id'], $r['booking_status'], $r['performance_date'],
                    match ($r['timing']) {
                        'before' => 'Before performance',
                        'after' => 'On/after performance',
                        default => '',
                    },
                ], $report['rows']),
            ],
        };

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $columns, escape: '');
        foreach ($records as $record) {
            fputcsv($handle, array_map(fn ($v) => $this->cell($v), $record), escape: '');
        }
        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return [
            'filename' => $this->filename($bandName, $payeeName ? "payroll {$payeeName}" : $export, $report['year']),
            // BOM so Excel reads UTF-8 names (accents, emoji) correctly.
            'content' => "\u{FEFF}".$content,
        ];
    }

    public function filename(string $bandName, string $export, int $year): string
    {
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($bandName)), '-') ?: 'band';

        $part = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($export)), '-');

        return "{$slug}-{$part}-{$year}.csv";
    }

    private function money(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    /**
     * Neutralise spreadsheet formula injection: client and member names are
     * user-entered, and a leading =, +, -, @ would run as a formula in Excel.
     * Money and dates are already strings of digits, so only text is touched.
     */
    private function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $value = (string) $value;
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($value)) {
            return "'".$value;
        }

        return $value;
    }
}
