<?php
namespace local_aifeedback;

defined('MOODLE_INTERNAL') || die();

/**
 * Checks PDF metadata and recovers pages from a submission without a text layer.
 */
class pdf_submission {
    /** Bound OCR work across a submission, including PDFs in archives. */
    private const MAX_OCR_PAGES = 20;

    /** Seconds spent on OCR for a submission: slow pages would hold the queue. */
    private const MAX_OCR_SECONDS = 300;

    /** Tesseract reports word confidence on a 0–100 scale. */
    private const MIN_OCR_CONFIDENCE = 60;

    /**
     * Read one PDF and record server-side checks for the assignment feedback.
     *
     * @param string $path local PDF
     * @param string $label submission filename (or archive entry)
     * @param array|null $images Vision images, shared across the submission
     * @param int $maximages Vision budget
     * @param array $checks PDF generators, unreadable files, and pages attempted with OCR
     * @return string extracted text
     */
    public static function read($path, $label, ?array &$images, $maximages, array &$checks): string {
        $info = self::inspect($path);
        foreach ($info['generators'] as $generator) {
            $checks['generators'][$generator] = $generator;
        }

        try {
            $native = content_extractor::read_pdf_path($path, true);
        } catch (\moodle_exception $e) {
            $native = '';
        }
        $vision = $images !== null && $maximages > count($images);
        if (self::has_text($native)) {
            if ($vision) {
                content_extractor::extract_pdf_images($path, $label, $images, $maximages);
            }
            return trim($native);
        }

        if ($info['pages'] === 0) {
            $checks['unreadable'][] = $label;
            return '';
        }

        $tesseract = content_extractor::find_binary('tesseract', 'tesseractpath');
        $ocrpages = array();
        $visionpages = array();
        for ($page = 1; $page <= $info['pages']; $page++) {
            if ($tesseract !== null && ($checks['ocrpages'] ?? 0) < self::MAX_OCR_PAGES
                    && ($checks['ocrseconds'] ?? 0) < self::MAX_OCR_SECONDS) {
                $checks['ocrpages'] = ($checks['ocrpages'] ?? 0) + 1;
                $start = microtime(true);
                $text  = self::ocr_page($path, $page, $tesseract);
                $checks['ocrseconds'] = ($checks['ocrseconds'] ?? 0) + microtime(true) - $start;
                if ($text !== '') {
                    $ocrpages[$page] = "=== " . $label . " (page " . $page . ") ===\n" . $text;
                    continue;
                }
            }

            if (!$vision || count($images) + count($visionpages) >= $maximages) {
                $checks['unreadable'][] = $label . ' (p. ' . $page . ')';
                return '';
            }
            $url = content_extractor::rasterize_pdf_page($path, $page, 150, content_extractor::image_max_dimension());
            if ($url === null) {
                $checks['unreadable'][] = $label . ' (p. ' . $page . ')';
                return '';
            }
            $visionpages[$page] = array('source' => $label . ' (page ' . $page . ')', 'data_url' => $url);
        }

        if ($vision) {
            foreach ($visionpages as $image) {
                $images[] = $image;
            }
            // Keep illustrations on successfully transcribed pages when the budget allows.
            content_extractor::extract_pdf_images($path, $label, $images, $maximages, array_keys($visionpages));
        }
        return implode("\n\n", $ocrpages);
    }

    /**
     * Read page count and match known generator signatures in PDF metadata.
     */
    private static function inspect($path): array {
        $bin = content_extractor::find_binary('pdfinfo', 'pdfinfopath');
        if ($bin === null) {
            return array('pages' => 0, 'generators' => array());
        }
        list($status, $info) = limits::run(array($bin, $path), content_extractor::PAGE_SECONDS, 200000);
        if ($status !== 0) {
            return array('pages' => 0, 'generators' => array());
        }
        return self::parse_info($info);
    }

    /**
     * Match known tools in Creator and Producer, and exact tool names in Author.
     *
     * @param string $info stdout from pdfinfo
     * @return array pages and recognized generators
     */
    public static function parse_info(string $info): array {
        preg_match_all('/^Pages:[ \t]*([0-9]+)[ \t]*\r?$/m', $info, $pages);
        preg_match_all('/^(?:Creator|Producer):[ \t]*(.*)$/m', $info, $metadata);
        preg_match_all('/^Author:[ \t]*(.*)$/m', $info, $authors);
        $signatures = array(
            'ReportLab' => 'reportlab',
            'python-docx' => 'python-docx',
            'Python' => 'python(?!-docx\b)',
            'Matplotlib' => 'matplotlib',
            'FPDF' => '(?:py)?fpdf2?',
            'pypdf' => 'pypdf2?',
            'pikepdf' => 'pikepdf',
            'xhtml2pdf' => 'xhtml2pdf',
            'PyMuPDF' => 'pymupdf',
            'WeasyPrint' => 'weasyprint',
            'iText' => 'itext(?:sharp)?',
            'TCPDF' => 'tcpdf',
            'Dompdf' => 'dompdf',
            'PDFKit' => 'pdfkit',
            'pdf-lib' => 'pdf-lib',
            'jsPDF' => 'jspdf',
            'wkhtmltopdf' => 'wkhtmltopdf',
            'Apache FOP' => 'apache fop',
        );
        $generators = array();
        $tools = implode("\n", $metadata[1]);
        $authors = array_map('trim', $authors[1]);
        foreach ($signatures as $name => $pattern) {
            // An author's name can contain words like "Python". Only match the entire field.
            if (preg_match('/\b(?:' . $pattern . ')\b/i', $tools)
                    || preg_grep('/\A(?:' . $pattern . ')\z/i', $authors)) {
                $generators[] = $name;
            }
        }
        // pdfinfo prints the actual page count after the user-controlled metadata fields.
        return array('pages' => (int)end($pages[1]), 'generators' => $generators);
    }

    /** Read a rendered page with Tesseract, using its word confidence to decide whether to fall back. */
    private static function ocr_page($path, $page, $tesseract): string {
        $image = content_extractor::render_pdf_page($path, $page, 300, true, 3000);
        if ($image === null) {
            return '';
        }
        $textfile = $image . '.txt';
        $tsvfile = $image . '.tsv';
        try {
            list($status) = limits::run(array($tesseract, $image, $image, '-l', 'fra+eng', 'txt', 'tsv'),
                content_extractor::DOCUMENT_SECONDS, 10000, true);
            if ($status !== 0 || !is_file($textfile) || !is_file($tsvfile)) {
                return '';
            }
            $text = trim((string)file_get_contents($textfile));
            $confidence = self::ocr_confidence((string)file_get_contents($tsvfile));
            return self::has_text($text) && $confidence >= self::MIN_OCR_CONFIDENCE ? $text : '';
        } finally {
            foreach (array($image, $textfile, $tsvfile) as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    /** Mean Tesseract confidence over recognized words containing letters or digits. */
    private static function ocr_confidence(string $tsv): float {
        $sum = 0.0;
        $count = 0;
        foreach (explode("\n", $tsv) as $line) {
            $word = explode("\t", $line, 12);
            if (count($word) === 12 && $word[0] === '5' && is_numeric($word[10])
                    && (float)$word[10] >= 0 && self::has_text($word[11])) {
                $sum += (float)$word[10];
                $count++;
            }
        }
        return $count > 0 ? $sum / $count : 0.0;
    }

    private static function has_text(string $text): bool {
        return preg_match('/[\p{L}\p{N}]/u', $text) === 1;
    }
}
