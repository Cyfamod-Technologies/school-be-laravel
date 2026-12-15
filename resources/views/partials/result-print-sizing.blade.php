@php
    $textPercent = max(70, min(110, (int) ($resultPageSettings['print_text_percent'] ?? 100)));
    $spacingPercent = max(40, min(110, (int) ($resultPageSettings['print_spacing_percent'] ?? 100)));
    $isPdfSizing = $shapeArabicForPdf ?? false;
    $sizingRules = [
        ['.page.print-custom', 'padding', '12px 12px'],
        ['.page.print-custom .page-content', 'gap', '6px'],
        ['.page.print-custom table', 'margin-bottom', '3px'],
        ['.page.print-custom table', 'font-size', '9px'],
        ['.page.print-custom .table-one td', 'padding', '2px 3px'],
        ['.page.print-custom .table-one td', 'font-size', '10px'],
        ['.page.print-custom .table-two th', 'padding', '7px 3px'],
        ['.page.print-custom .table-two th', 'font-size', '9px'],
        ['.page.print-custom .table-two td', 'padding', '7px 3px'],
        ['.page.print-custom .table-two td', 'font-size', '9px'],
        ['.page.print-custom .section-title', 'margin-bottom', '3px'],
        ['.page.print-custom .section-title', 'font-size', '11px'],
        ['.page.print-custom .school-heading', 'margin-top', '8px'],
        ['.page.print-custom .school-heading', 'margin-bottom', '3px'],
        ['.page.print-custom .school-heading h1', 'font-size', '18px'],
        ['.page.print-custom.page--sparse .school-heading h1', 'font-size', '20px'],
        ['.page.print-custom .school-heading p', 'font-size', '10px'],
        ['.page.print-custom .school-heading p', 'margin-top', '1px'],
        ['.page.print-custom.page--sparse .school-heading p, .page.print-custom.page--sparse .table-one td', 'font-size', '10.5px'],
        ['.page.print-custom .info-box', 'margin-top', '3px'],
        ['.page.print-custom .info-box', 'margin-bottom', '3px'],
        ['.page.print-custom .info-box', 'padding', '5px 8px'],
        ['.page.print-custom.page--sparse .info-box', 'padding', '6px 9px'],
        ['.page.print-custom.page--sparse .summary-box, .page.print-custom.page--sparse .skills-box', 'padding-bottom', '8px'],
        ['.page.print-custom.page--sparse .summary-box', 'padding-bottom', '4px'],
        ['.page.print-custom.page--sparse .summary-content', 'gap', '5px'],
        ['.page.print-custom.page--sparse .skills-content', 'gap', '14px'],
        ['.page.print-custom .skill-grid', 'gap', '4px'],
        ['.page.print-custom .flex-row', 'gap', '8px'],
        ['.page.print-custom .skill-table td', 'padding', '2px 4px'],
        ['.page.print-custom .skill-table td', 'font-size', '9px'],
        ['.page.print-custom.page--sparse .table-two th', 'font-size', '9.4px'],
        ['.page.print-custom.page--sparse .table-two td, .page.print-custom.page--sparse .skill-table td, .page.print-custom.page--sparse .rating-key-table td', 'font-size', '9.5px'],
        ['.page.print-custom .skill-card-title', 'padding', '3px 6px'],
        ['.page.print-custom .skill-card-title', 'font-size', '10px'],
        ['.page.print-custom .rating-key-table td', 'padding', '2px 4px'],
        ['.page.print-custom .rating-key-table td', 'font-size', '9px'],
        ['.page.print-custom .rating-key-table tr:first-child td', 'font-size', '10px'],
        ['.page.print-custom .rating-key-table', 'margin-top', '3px'],
        ['.page.print-custom .grade-line', 'font-size', '10px'],
        ['.page.print-custom.page--sparse .grade-line, .page.print-custom.page--sparse .summary-box p', 'font-size', '10.6px'],
        ['.page.print-custom.page--sparse .summary-box p', 'margin', '1px 0'],
        ['.page.print-custom .summary-box p', 'margin', '2px 0'],
        ['.page.print-custom .summary-box p', 'font-size', '10px'],
        ['.page.print-custom .signature-box', 'margin-top', '3px'],
    ];
    if ($isPdfSizing) {
        $sizingRules = array_merge($sizingRules, [
            ['.page.print-custom.print-custom.print-custom .student-meta-line--admission', 'font-size', '10px'],
            ['.page.print-custom.print-custom.print-custom .page-footer .info-box, .page.print-custom.print-custom.print-custom .page-footer .rating-key-table, .page.print-custom.print-custom.print-custom .page-footer .skill-grid', 'margin-bottom', '3px'],
            ['.page.print-custom.print-custom.print-custom .page-footer .skills-box', 'padding', '5px 7px'],
            ['.page.print-custom.print-custom.print-custom .page-footer .summary-box p', 'margin', '1px 0'],
            ['.page.print-custom.print-custom.print-custom', 'padding', '4px 6px'],
            ['.page.print-custom.print-custom.print-custom .school-heading', 'margin-bottom', '2px'],
            ['.page.print-custom.print-custom.print-custom .school-heading h1', 'font-size', '16px'],
            ['.page.print-custom.print-custom.print-custom .school-heading p', 'margin-top', '1px'],
            ['.page.print-custom.print-custom.print-custom .school-heading p', 'font-size', '8.5px'],
            ['.page.print-custom.print-custom.print-custom table', 'margin-bottom', '3px'],
            ['.page.print-custom.print-custom.print-custom .table-one td', 'padding', '2px 3px'],
            ['.page.print-custom.print-custom.print-custom .table-one td', 'font-size', '8.5px'],
            ['.page.print-custom.print-custom.print-custom .table-one .student-meta-line--admission', 'font-size', '8px'],
            ['.page.print-custom.print-custom.print-custom .table-two th, .page.print-custom.print-custom.print-custom .table-two td', 'padding', '3px 2px'],
            ['.page.print-custom.print-custom.print-custom .table-two th, .page.print-custom.print-custom.print-custom .table-two td', 'font-size', '8px'],
            ['.page.print-custom.print-custom.print-custom .section-title', 'margin-bottom', '2px'],
            ['.page.print-custom.print-custom.print-custom .section-title', 'font-size', '9px'],
            ['.page.print-custom.print-custom.print-custom .page-footer .grade-line, .page.print-custom.print-custom.print-custom .page-footer .summary-box p, .page.print-custom.print-custom.print-custom .page-footer .rating-key-table td, .page.print-custom.print-custom.print-custom .page-footer .skill-table td', 'font-size', '7.5px'],
            ['.page.print-custom.print-custom.print-custom .page-footer .rating-key-table td, .page.print-custom.print-custom.print-custom .page-footer .skill-table td', 'padding', '1px 3px'],
            ['.page.print-custom.print-custom.print-custom .page-footer .skill-card-title', 'padding', '2px 4px'],
            ['.page.print-custom.print-custom.print-custom .page-footer .skill-card-title', 'font-size', '8px'],
        ]);
    }
@endphp
@if($textPercent !== 100 || $spacingPercent !== 100)
<style>
@if(!$isPdfSizing)
@media print {
@endif
@foreach($sizingRules as [$selector, $property, $value])
    @php
        $percent = $property === 'font-size' ? $textPercent : $spacingPercent;
        $scaled = preg_replace_callback('/([\d.]+)px/', fn ($match) => round((float) $match[1] * $percent / 100, 3).'px', $value);
    @endphp
    @if($percent !== 100)
    {{ $selector }} { {{ $property }}: {{ $scaled }} !important; }
    @endif
@endforeach
@if(!$isPdfSizing)
}
@endif
</style>
@endif
