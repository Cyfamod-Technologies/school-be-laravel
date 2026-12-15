@php
    $classLabel = trim(collect([$studentInfo['class'] ?? null, $studentInfo['class_arm'] ?? null])->filter()->implode(' '));
    $resultPageSettings = $resultPageSettings ?? [];
    $showGrade = $resultPageSettings['show_grade'] ?? true;
    $showPosition = $resultPageSettings['show_position'] ?? true;
    $showClassAverage = $resultPageSettings['show_class_average'] ?? true;
    $showLowest = $resultPageSettings['show_lowest'] ?? true;
    $showHighest = $resultPageSettings['show_highest'] ?? true;
    $showRemarks = $resultPageSettings['show_remarks'] ?? true;
    $signatoryTitle = $resultPageSettings['signatory_title'] ?? 'principal';
    $signatoryLabel = $signatoryTitle === 'director' ? 'Director' : 'Principal';
    $optionalResultColumns = array_filter([
        $showGrade,
        $showPosition,
        $showClassAverage,
        $showLowest,
        $showHighest,
        $showRemarks,
    ]);
    $resultsTableColspan = 2 + count($resultsColumns) + count($optionalResultColumns);
    $hasSkillRatings = !empty($skillRatingsByCategory);
    $resultRowCount = count($resultsRows ?? []);
    $layoutDensityClass = match (true) {
        $resultRowCount <= 10 => 'page--sparse',
        $resultRowCount >= 17 => 'page--dense',
        default => 'page--balanced',
    };
@endphp
@include('partials.result-print-sizing')
<div class="page print-custom {{ $layoutDensityClass }} {{ $hasSkillRatings ? 'page--with-skills' : 'page--without-skills' }}">
        @if(($showPrintButton ?? true))
        <div class="print-actions">
            <button id="print-button" type="button" onclick="window.print()">Print</button>
        </div>
        @endif

        <div class="page-content">
        <div class="page-main">
        <div class="school-heading">
            @php
                $schoolLines = preg_split('/<br\s*\/?>/i', (string) $schoolName) ?: [];
                $schoolLines = array_values(array_filter(array_map('trim', $schoolLines), fn ($line) => $line !== ''));
                if (empty($schoolLines)) {
                    $schoolLines = [(string) $schoolName];
                }
            @endphp
            <h1>
                @foreach ($schoolLines as $index => $line)
                    @if ($index > 0)
                        <br>
                    @endif
                    @php
                        $hasRtlScript = preg_match('/[\x{0590}-\x{08FF}]/u', $line) === 1;
                        $displaySchoolLine = $hasRtlScript && ($shapeArabicForPdf ?? false)
                            ? \App\Support\ArabicPdfText::forDompdf($line)
                            : (function_exists('mb_strtoupper')
                                ? mb_strtoupper($line, 'UTF-8')
                                : strtoupper($line));
                    @endphp
                    <span class="school-name-line {{ $hasRtlScript ? 'school-name-line--rtl' : '' }}">{{ $displaySchoolLine }}</span>
                @endforeach
            </h1>
            <p>
                @if(!empty($schoolAddress))
                    {{ $schoolAddress }}
                @endif
                @if(!empty($schoolPhone))
                    {{ !empty($schoolAddress) ? ' | ' : '' }}Phone: {{ $schoolPhone }}
                @endif
                @if(!empty($schoolEmail))
                    {{ (!empty($schoolAddress) || !empty($schoolPhone)) ? ' | ' : '' }}Email: {{ $schoolEmail }}
                @endif
            </p>
        </div>

        <table class="table-one">
            <tr>
                <td class="logo-cell">
                    @if($schoolLogoUrl)
                        <img src="{{ $schoolLogoUrl }}" alt="School logo">
                    @else
                        <span class="placeholder">Logo</span>
                    @endif
                </td>
                <td colspan="3" class="term-info">
                    <strong>End of Term Report</strong><br>
                    @if($termStart && $termEnd)
                        Term Period: {{ $termStart }} - {{ $termEnd }}<br>
                    @endif
                    @if(!empty($schoolOpenedDays))
                        No. of Times School Opened: {{ $schoolOpenedDays }}<br>
                    @endif
                    @if($nextTermStart)
                        Next term begins: {{ $nextTermStart }}
                    @endif
                </td>
                <td colspan="2" class="student-meta">
                    <span class="student-meta-line student-meta-line--admission"><strong>Admission No.:</strong> {{ $studentInfo['admission_no'] ?? 'N/A' }}</span><br>
                    Name: {{ $studentInfo['name'] ?? 'N/A' }}<br>
                    Gender: {{ $studentInfo['gender'] ?? 'N/A' }}<br>
                    Class: {{ $classLabel ?: 'N/A' }}
                </td>
                <td rowspan="2" class="photo-cell" align="center">
                    @if($studentPhotoUrl)
                        <img src="{{ $studentPhotoUrl }}" alt="Student photo">
                    @else
                        <span class="placeholder">Photo</span>
                    @endif
                </td>
            </tr>
            <tr>
                <td>Session: {{ $sessionName ?? 'N/A' }}</td>
                <td>Term: {{ $termName ?? 'N/A' }}</td>
                <td>Report Date: {{ $reportDate }}</td>
                <td>No. of Days Present: {{ $attendance['present'] ?? 'N/A' }}</td>
                <td>No. of Days Absent: {{ $attendance['absent'] ?? 'N/A' }}</td>
                <td>No. in Class: {{ $classSize ?: 'N/A' }}</td>
            </tr>
        </table>

        <table class="table-two">
            <tr>
                <th>Subject</th>
                @foreach($resultsColumns as $column)
                    <th>{{ $column['label'] }}</th>
                @endforeach
                <th>Total Marks</th>
                @if($showGrade)
                    <th>Grade</th>
                @endif
                @if($showPosition)
                    <th>Position</th>
                @endif
                @if($showClassAverage)
                    <th>Class Average</th>
                @endif
                @if($showLowest)
                    <th>Lowest</th>
                @endif
                @if($showHighest)
                    <th>Highest</th>
                @endif
                @if($showRemarks)
                    <th>Remarks</th>
                @endif
            </tr>
            @forelse($resultsRows as $row)
                <tr>
                    <td class="subject-name">
                        <span class="subject-label">
                            <span class="subject-number">{{ $loop->iteration }}.</span>
                            <span class="subject-text">{{ $row['subject_name'] }}</span>
                        </span>
                    </td>
                    @foreach($resultsColumns as $column)
                        @php
                            $value = $row['component_values'][$column['id']] ?? null;
                        @endphp
                        <td>{{ $value !== null ? number_format($value, 0) : '-' }}</td>
                    @endforeach
                    <td>{{ $row['total'] !== null ? number_format($row['total'], 0) : '-' }}</td>
                    @if($showGrade)
                        <td>{{ $row['grade'] ?? '-' }}</td>
                    @endif
                    @if($showPosition)
                        <td>{{ $row['position'] ?? '-' }}</td>
                    @endif
                    @if($showClassAverage)
                        <td>{{ $row['class_average'] !== null ? number_format($row['class_average'], 1) : '-' }}</td>
                    @endif
                    @if($showLowest)
                        <td>{{ $row['lowest'] !== null ? number_format($row['lowest'], 1) : '-' }}</td>
                    @endif
                    @if($showHighest)
                        <td>{{ $row['highest'] !== null ? number_format($row['highest'], 1) : '-' }}</td>
                    @endif
                    @if($showRemarks)
                        <td>{{ $row['remarks'] ?? '-' }}</td>
                    @endif
                </tr>
            @empty
                <tr>
                    <td colspan="{{ $resultsTableColspan }}">No subject results available for the selected period.</td>
                </tr>
            @endforelse
        </table>
        </div>

        <div class="page-spacer" aria-hidden="true"></div>

        <div class="page-footer">
        <div class="flex-row">
            <div class="flex-col">
                <div class="section-title">Grading System</div>
                <div class="info-box">
                    @php
                        $formatScore = function ($value) {
                            $formatted = number_format($value ?? 0, 2);
                            return rtrim(rtrim($formatted, '0'), '.');
                        };

                        $gradeLine = collect($gradeRanges ?? [])->map(function ($range) use ($formatScore) {
                            $label = strtoupper($range['label'] ?? '');
                            $min = $formatScore($range['min'] ?? 0);
                            $max = $formatScore($range['max'] ?? 0);
                            $remarks = strtoupper($range['remarks'] ?? '');
                            return $remarks
                                ? "{$label} = {$min} - {$max} [{$remarks}]"
                                : "{$label} = {$min} - {$max}";
                        })->implode(' , ');
                    @endphp
                    <div class="grade-line">
                        <strong>KEY TO GRADINGS:</strong> {{ !empty($gradeLine) ? $gradeLine : 'No grading scale configured.' }}
                    </div>
                </div>
                @if($hasSkillRatings)
                    <table class="rating-key-table">
                        <tr>
                            <td colspan="2" style="font-weight:bold;text-transform:uppercase;text-align:center;background:#0f172a;color:#ffffff;">Key to Ratings</td>
                        </tr>
                        <tr>
                            <td>5</td>
                            <td>Excellent Degree of Observable Trait</td>
                        </tr>
                        <tr>
                            <td>4</td>
                            <td>Good Level of Observable Trait</td>
                        </tr>
                        <tr>
                            <td>3</td>
                            <td>Fair But Acceptable Level of Observable Trait</td>
                        </tr>
                        <tr>
                            <td>2</td>
                            <td>Poor Level of Observable Trait</td>
                        </tr>
                        <tr>
                            <td>1</td>
                            <td>No Observable Trait</td>
                        </tr>
                    </table>
                @endif

                    <div class="info-box summary-box" style="margin-top: 8px;">
                        <div class="section-title">Summary</div>
                        <div class="summary-content">
                        <p>Marks Obtainable: {{ $aggregate['total_possible'] !== null ? number_format($aggregate['total_possible'], 0) : '-' }}</p>
                        <p>Marks Obtained: {{ $aggregate['total_obtained'] !== null ? number_format($aggregate['total_obtained'], 0) : '-' }}</p>
                        <p>Average: {{ $aggregate['average'] !== null ? number_format($aggregate['average'], 2) : '-' }}</p>
                        @if($showClassAverage)
                            <p>Class Average: {{ $aggregate['class_average'] !== null ? number_format($aggregate['class_average'], 2) : '-' }}</p>
                        @endif
                        @if($showPosition)
                            <p>Position: {{ $aggregate['position'] !== null ? $aggregate['position'] . ' of ' . ($classSize ?: 'N/A') : '-' }}</p>
                        @endif
                        <p>Class Teacher Comment : {{ $aggregate['class_teacher_comment'] ?? 'No comment provided.' }}</p>
                        @if(!empty($classTeacherName))
                            <p><strong>Class Teacher:</strong> {{ $classTeacherName }}</p>
                        @endif
                        <p>{{ $signatoryLabel }} Comment : {{ $aggregate['principal_comment'] ?? 'No comment provided.' }}</p>
                        @if($showGrade && !empty($aggregate['final_grade']))
                            <p><strong>Final Grade:</strong> {{ $aggregate['final_grade'] }}</p>
                        @endif
                        @if(!empty($principalName))
                            <p><strong>Signed:</strong> {{ $principalName }}</p>
                        @endif
                        @if(!empty($principalSignatureUrl))
                            <div style="margin-top: 8px; display: flex; align-items: center; gap: 12px;">
                                <span style="font-weight: 500;">{{ $signatoryLabel }} signature:</span>
                                <img src="{{ $principalSignatureUrl }}" alt="{{ $signatoryLabel }} signature" style="max-height:50px;width:auto;">
                            </div>
                        @endif
                        </div>
                    </div>

            </div>
            @if($hasSkillRatings)
                <div class="flex-col">
                    <div class="section-title">Skills &amp; Behaviour</div>
                    <div class="info-box skills-box" style="padding:10px 14px;">
                        <div class="skills-content">
                        @php
                            $skillChunks = array_chunk($skillRatingsByCategory, 2);
                        @endphp
                        @foreach($skillChunks as $chunk)
                            <div class="skill-grid" style="margin-bottom:10px;">
                                @foreach($chunk as $category)
                                    <div class="skill-card">
                                        <div class="skill-card-title">{{ strtoupper($category['category']) }}</div>
                                        <table class="skill-table">
                                            @foreach($category['skills'] as $skill)
                                                <tr>
                                                    <td>{{ $skill['skill'] }}</td>
                                                    <td width="80" align="center">{{ $skill['value'] !== null ? number_format($skill['value'], 0) : '-' }}</td>
                                                </tr>
                                            @endforeach
                                        </table>
                                    </div>
                                @endforeach
                                @if(count($chunk) === 1)
                                    <div class="skill-card" style="visibility:hidden;"></div>
                                @endif
                            </div>
                        @endforeach
                        </div>
                    </div>
                </div>
            @endif
        </div>
        </div>
        </div>
    </div>
</div>
