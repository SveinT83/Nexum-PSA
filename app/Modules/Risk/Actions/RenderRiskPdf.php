<?php

namespace App\Modules\Risk\Actions;

use App\Models\Risk\RiskAssessment;
use App\Models\Risk\RiskItem;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** Shared browser/API PDF with the existing Risk template and summary. */
final class RenderRiskPdf
{
    private const DIRECT_HTML_LIMIT = 512 * 1024;

    public function handle(RiskAssessment $risk, ?int $forClient = null): Response
    {
        // All report relationships are materialized in one repeatable-read snapshot.
        $risk = DB::transaction(function () use ($risk, $forClient): RiskAssessment {
            $query = RiskAssessment::query()->with(['items.category', 'items.updates.creator', 'client', 'workContext', 'approver']);
            if ($forClient !== null) {
                $query->forCustomer($forClient);
            }

            return $query->findOrFail($risk->id);
        });

        $groupedItems = $risk->items
            ->groupBy(fn (RiskItem $item) => $item->category?->name ?? 'Uncategorized')
            ->sortKeys();

        $summary = $this->summaryFor($risk);
        $html = view('risk::Tech.pdf', compact('risk', 'groupedItems', 'summary'))->render();
        abort_if($forClient !== null && strlen($html) > self::DIRECT_HTML_LIMIT, 422, 'The assessment report exceeds the direct MCP render limit.');

        $options = new Options;
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', $forClient === null);
        $options->set('isFontSubsettingEnabled', true);
        $options->set('chroot', public_path());

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $filename = 'Risikoanalyse_'.($forClient === null ? str_replace(' ', '_', $risk->title) : $risk->id).'_'.now()->format('Y-m-d').'.pdf';

        return response($dompdf->output(), 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'inline; filename="'.$filename.'"');

    }

    private function summaryFor(RiskAssessment $risk): array
    {
        $avgScore = $risk->items->avg('score') ?? 0;

        return [
            'total' => $risk->items->count(),
            'mitigated' => $risk->items->whereIn('status', ['mitigated', 'accepted'])->count(),
            'open' => $risk->items->where('status', 'open')->count(),
            'critical_areas' => $risk->items->where('score', '>=', 16)->pluck('category.name')->unique()->filter()->values()->all(),
            'level' => match (true) {
                $avgScore >= 16 => 'Critical',
                $avgScore >= 10 => 'High',
                $avgScore >= 5 => 'Medium',
                default => 'Low',
            },
        ];
    }
}
