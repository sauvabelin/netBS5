<?php

declare(strict_types=1);

namespace App\Tests\Support;

/** Reads the text that FPDF wrote in a document. */
trait PdfTextTrait
{
    /** @return list<string> the text of the PDF, page by page */
    private function pdfPages(string $pdf): array
    {
        $this->assertStringStartsWith('%PDF-', $pdf);

        preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $streams);
        $texts = array_map(fn ($stream) => mb_convert_encoding((string) @gzuncompress($stream), 'UTF-8', 'ISO-8859-1'), $streams[1]);

        return array_values(array_filter($texts, fn ($text) => str_contains($text, ' Tj')));
    }
}
