<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Http\Requests\Mobile\FinanceYearRequest;
use App\Models\Bands;
use App\Services\Reports\FinancialReportCsv;
use App\Services\Reports\FinancialReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Owner-only tax reports: payroll, deposits (paid before the performance),
 * and all payments received, for one calendar year.
 */
class FinanceReportsController extends Controller
{
    public function __construct(
        private readonly FinancialReportService $reports,
        private readonly FinancialReportCsv $csv,
    ) {}

    /**
     * GET /api/mobile/bands/{band}/finances/reports/{report}?year=2026
     *
     * {report} is payroll | deposits | payments. Money is in dollars.
     */
    public function show(FinanceYearRequest $request, Bands $band, string $report): JsonResponse
    {
        abort_unless(in_array($report, FinancialReportService::REPORTS, true), 404);

        return response()->json(
            $this->reports->build($report, $band, $this->year($request))
        );
    }

    /**
     * GET /api/mobile/bands/{band}/finances/reports/{export}/csv?year=2026
     *
     * {export} is payroll | payroll_summary | deposits | payments. With
     * ?payee=<payee_key> the payroll export is that one person's gigs.
     */
    public function csv(FinanceYearRequest $request, Bands $band, string $export): Response
    {
        abort_unless(in_array($export, FinancialReportCsv::EXPORTS, true), 404);
        $payee = $request->validate(['payee' => 'nullable|string|max:255'])['payee'] ?? null;

        $report = $this->reports->build($export === 'payroll_summary' ? 'payroll' : $export, $band, $this->year($request));
        ['filename' => $filename, 'content' => $content] = $this->csv->render($export, $report, $band->name, $payee);

        return response($content, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function year(FinanceYearRequest $request): int
    {
        return $request->integer('year') ?: (int) date('Y');
    }
}
