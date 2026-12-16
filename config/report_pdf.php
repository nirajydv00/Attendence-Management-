<?php

function attendance_pdf_encode_text(string $text): string
{
    $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '';
    $text = preg_replace('/\s+/u', ' ', trim($text)) ?? '';

    if (function_exists('iconv')) {
        $encoded = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        if ($encoded !== false) {
            return $encoded;
        }
    }

    return preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
}

function attendance_pdf_escape_text(string $text): string
{
    return attendance_pdf_escape_encoded(attendance_pdf_encode_text($text));
}

function attendance_pdf_escape_encoded(string $text): string
{
    return str_replace(
        ['\\', '(', ')'],
        ['\\\\', '\\(', '\\)'],
        $text
    );
}

function attendance_pdf_fit_text(string $text, int $maxBytes): string
{
    $encoded = attendance_pdf_encode_text($text);
    if (strlen($encoded) <= $maxBytes) {
        return $encoded;
    }

    return substr($encoded, 0, max(0, $maxBytes - 3)) . '...';
}

function attendance_build_pdf_report(
    string $title,
    string $subtitle,
    array $headers,
    array $rows,
    array $summaryLines = [],
    array $columnWeights = []
): string {
    $pageWidth = 842;
    $pageHeight = 595;
    $left = 40;
    $contentWidth = 762;
    $rowHeight = 21;
    $rowsPerPage = 19;
    $pageCount = max(1, (int) ceil(count($rows) / $rowsPerPage));
    $weights = $columnWeights;

    if (count($weights) !== count($headers) || array_sum($weights) <= 0) {
        $weights = array_fill(0, count($headers), 1);
    }
    $weightTotal = array_sum($weights);
    $columnWidths = [];
    foreach ($weights as $weight) {
        $columnWidths[] = $contentWidth * ((float) $weight / $weightTotal);
    }
    if ($columnWidths !== []) {
        $columnWidths[array_key_last($columnWidths)] += $contentWidth - array_sum($columnWidths);
    }

    $pageContents = [];
    for ($page = 0; $page < $pageCount; $page++) {
        $content = [];
        $content[] = '0.08 0.17 0.32 rg 0 528 ' . $pageWidth . ' 67 re f';
        $content[] = 'BT /F2 18 Tf ' . $left . ' 570 Td (Attendance Management) Tj ET';
        $content[] = 'BT /F2 13 Tf ' . $left . ' 548 Td (' . attendance_pdf_escape_text($title) . ') Tj ET';
        $content[] = 'BT /F1 8 Tf ' . $left . ' 534 Td (' . attendance_pdf_escape_text($subtitle) . ') Tj ET';
        $content[] = 'BT /F1 8 Tf 665 570 Td (Generated ' . date('Y-m-d H:i') . ') Tj ET';

        if ($summaryLines !== []) {
            $summary = attendance_pdf_fit_text(implode('  |  ', array_map('strval', $summaryLines)), 170);
            $content[] = '0.18 0.25 0.36 rg';
            $content[] = 'BT /F2 8 Tf ' . $left . ' 512 Td (' . attendance_pdf_escape_encoded($summary) . ') Tj ET';
        }

        $tableTop = $summaryLines === [] ? 510 : 492;
        $headerY = $tableTop - 22;
        $content[] = '0.19 0.37 0.75 rg ' . $left . ' ' . $headerY . ' ' . $contentWidth . ' 22 re f';
        $columnX = $left;
        foreach ($headers as $index => $header) {
            $maxBytes = max(5, (int) floor(($columnWidths[$index] - 10) / 4.5));
            $label = attendance_pdf_fit_text((string) $header, $maxBytes);
            $content[] = '1 1 1 rg';
            $content[] = 'BT /F2 7 Tf ' . ($columnX + 5) . ' ' . ($headerY + 8) .
                ' Td (' . attendance_pdf_escape_encoded($label) . ') Tj ET';
            $columnX += $columnWidths[$index];
        }

        $firstRow = $page * $rowsPerPage;
        $pageRows = array_slice($rows, $firstRow, $rowsPerPage);
        if ($pageRows === []) {
            $content[] = '0.38 0.43 0.51 rg';
            $content[] = 'BT /F1 10 Tf ' . ($left + 6) . ' ' . ($headerY - 24) .
                ' Td (No attendance records match these filters.) Tj ET';
        }

        foreach ($pageRows as $rowIndex => $row) {
            $rowY = $headerY - (($rowIndex + 1) * $rowHeight);
            if ($rowIndex % 2 === 0) {
                $content[] = '0.96 0.97 0.99 rg ' . $left . ' ' . $rowY . ' ' . $contentWidth . ' ' . $rowHeight . ' re f';
            }
            $content[] = '0.88 0.90 0.94 RG 0.4 w ' . $left . ' ' . $rowY . ' m ' .
                ($left + $contentWidth) . ' ' . $rowY . ' l S';

            $columnX = $left;
            foreach ($headers as $columnIndex => $_header) {
                $rawValue = $row[$columnIndex] ?? '';
                $value = $rawValue === null ? 'N/A' : (string) $rawValue;
                $maxBytes = max(5, (int) floor(($columnWidths[$columnIndex] - 10) / 4.5));
                $value = attendance_pdf_fit_text($value, $maxBytes);
                $content[] = '0.17 0.23 0.33 rg';
                $content[] = 'BT /F1 7 Tf ' . ($columnX + 5) . ' ' . ($rowY + 7) .
                    ' Td (' . attendance_pdf_escape_encoded($value) . ') Tj ET';
                $columnX += $columnWidths[$columnIndex];
            }
        }

        $content[] = '0.42 0.48 0.56 rg';
        $content[] = 'BT /F1 8 Tf 40 25 Td (Attendance Management  |  Page ' .
            ($page + 1) . ' of ' . $pageCount . ') Tj ET';
        $pageContents[] = implode("\n", $content);
    }

    $objects = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '',
        3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
    ];
    $pageReferences = [];
    foreach ($pageContents as $index => $pageContent) {
        $pageObject = 5 + ($index * 2);
        $streamObject = $pageObject + 1;
        $pageReferences[] = $pageObject . ' 0 R';
        $objects[$pageObject] =
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . $pageWidth . ' ' . $pageHeight .
            '] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $streamObject . ' 0 R >>';
        $objects[$streamObject] =
            "<< /Length " . strlen($pageContent) . " >>\nstream\n" . $pageContent . "\nendstream";
    }
    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $pageReferences) .
        '] /Count ' . $pageCount . ' >>';

    ksort($objects);
    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [0];
    foreach ($objects as $objectNumber => $objectBody) {
        $offsets[$objectNumber] = strlen($pdf);
        $pdf .= $objectNumber . " 0 obj\n" . $objectBody . "\nendobj\n";
    }

    $xrefOffset = strlen($pdf);
    $objectCount = count($objects) + 1;
    $pdf .= "xref\n0 " . $objectCount . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($objectNumber = 1; $objectNumber < $objectCount; $objectNumber++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$objectNumber]);
    }
    $pdf .= "trailer\n<< /Size " . $objectCount . " /Root 1 0 R >>\n";
    $pdf .= "startxref\n" . $xrefOffset . "\n%%EOF\n";

    return $pdf;
}
