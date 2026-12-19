<?php

namespace App\Services\CreativeSpace;

final class CreativeReportPdf
{
    public static function render(array $report): string
    {
        $lines = ['Creative assessment '.$report['period'], 'Rubric: '.$report['rubric']['version']];
        if (isset($report['version'])) {
            $lines[] = 'Report version: '.$report['version'];
        }
        foreach ($report['scores'] as $part => $score) {
            $lines[] = "$part: $score";
        }
        if (isset($report['total'])) {
            $lines[] = 'Total: '.$report['total'];
        }
        foreach ($report['ranges'] as $range) {
            $lines[] = "{$range['role']}: {$range['start']} until {$range['end_exclusive']} (exclusive)";
        }
        $design = $report['evidence']['design'];
        $lines[] = $design === null ? 'Design evidence: unavailable' : 'Design task '.$design['task_id'];
        if ($design !== null) {
            $lines[] = 'SLA due: '.($design['sla_due_at'] ?? 'unavailable');
            $lines[] = 'First delivery: '.$design['first_delivered_at'];
            if (isset($design['reason'])) {
                $lines[] = 'Evidence reason: '.$design['reason'];
            }
        }

        foreach ($report['evidence']['production'] ?? [] as $item) {
            $lines[] = "Production {$item['kind']} task {$item['task_id']}, output v{$item['output_version']}";
            $lines[] = 'Contribution: '.implode(', ', $item['stages']);
            $lines[] = 'Accepted: '.$item['accepted_at'];
        }

        // Local text-only PDF using a standard PDF font and no remote assets.
        $text = preg_replace('/[^\x20-\x7e\n]/', '?', implode("\n", $lines));
        $pages = array_chunk(explode("\n", wordwrap($text, 85, "\n", true)), 48);
        $kids = [];
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>'];
        foreach ($pages as $page) {
            $pageId = count($objects) + 1;
            $streamId = $pageId + 1;
            $kids[] = "$pageId 0 R";
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents $streamId 0 R >>";
            $stream = "BT /F1 10 Tf 14 TL 36 750 Td\n";
            foreach ($page as $line) {
                $escaped = strtr($line, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
                $stream .= "($escaped) Tj T*\n";
            }
            $stream .= "ET\n";
            $objects[$streamId] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream';
        }
        $objects[2] = '<< /Type /Pages /Count '.count($kids).' /Kids ['.implode(' ', $kids).'] >>';
        $pdf = "%PDF-1.4\n";
        $xref = "0000000000 65535 f \n";
        foreach ($objects as $id => $object) {
            $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= "$id 0 obj\n$object\nendobj\n";
        }
        $start = strlen($pdf);
        $size = count($objects) + 1;

        return $pdf."xref\n0 $size\n$xref"."trailer\n<< /Size $size /Root 1 0 R >>\nstartxref\n$start\n%%EOF\n";
    }
}
