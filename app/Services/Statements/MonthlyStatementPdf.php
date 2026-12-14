<?php

declare(strict_types=1);

namespace App\Services\Statements;

use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;

/**
 * The monthly statement as an A4 PDF, from a statement payload (live draft or
 * frozen copy) and the document details ($doc, see the view).
 *
 * "Page X of Y" is stamped after layout: dompdf cannot count pages in CSS.
 */
final class MonthlyStatementPdf
{
    /** @param  array<string, mixed>  $statement  @param  array<string, mixed>  $doc */
    public function make(array $statement, array $doc): DomPdf
    {
        $pdf = Pdf::loadView('statements.monthly-pdf', ['s' => $statement, 'doc' => $doc])
            ->setPaper('a4', 'portrait');

        $pdf->render();

        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');

        $canvas->page_text(
            $canvas->get_width() - 34 - 44,
            $canvas->get_height() - 31,
            'Page {PAGE_NUM} of {PAGE_COUNT}',
            $font,
            6.5,
            [0.63, 0.63, 0.67],
        );

        return $pdf;
    }
}
