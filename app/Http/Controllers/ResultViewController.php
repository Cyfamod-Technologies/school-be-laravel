<?php

namespace App\Http\Controllers;

use App\Models\AssessmentComponentStructure;
use App\Models\Attendance;
use App\Models\ClassArm;
use App\Models\ClassSection;
use App\Models\ClassTeacher;
use App\Models\CommentRange;
use App\Models\GradeRange;
use App\Models\GradingScale;
use App\Models\PositionRange;
use App\Models\Result;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Session;
use App\Models\SkillRating;
use App\Models\Student;
use App\Models\SubjectAssignment;
use App\Models\Term;
use App\Models\TermSummary;
use App\Models\User;
use App\Support\SkillScope;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ResultViewController extends Controller
{
    /**
     * @OA\Get(
     *     path="/api/v1/students/{student}/results/print",
     *     tags={"school-v1.4"},
     *     summary="Print a student's result",
     *     description="Renders the printable result sheet for the selected student, session, and term.",
     *
     *     @OA\Parameter(
     *         name="student",
     *         in="path",
     *         required=true,
     *         description="Student ID",
     *
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *
     *     @OA\Parameter(
     *         name="session_id",
     *         in="query",
     *         required=false,
     *         description="Session ID to print (defaults to student's current session)",
     *
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *
     *     @OA\Parameter(
     *         name="term_id",
     *         in="query",
     *         required=false,
     *         description="Term ID to print (defaults to student's current term)",
     *
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *
     *     @OA\Response(response=200, description="Printable HTML view"),
     *     @OA\Response(response=403, description="Forbidden")
     * )
     */
    public function show(Request $request, Student $student)
    {
        // Temporarily allow all users to view/print single student results (permission check disabled).

        $user = $request->user();
        $role = strtolower((string) ($user->role ?? ''));
        $isAdmin = $user instanceof User
            && (in_array($role, ['admin', 'super_admin'], true) || $user->hasAnyRole(['admin', 'super_admin']));

        $data = $this->buildResultPageData(
            $student,
            $request->input('session_id'),
            $request->input('term_id'),
            $isAdmin ? null : optional($user?->school)->id
        );

        return view('result', $data);
    }

    /**
     * @OA\Get(
     *     path="/api/v1/students/{student}/early-years-report/print",
     *     tags={"school-v1.4"},
     *     summary="Print a student's early years report",
     *     description="Renders the printable early years report for the selected student, session, and term.",
     *
     *     @OA\Parameter(
     *         name="student",
     *         in="path",
     *         required=true,
     *         description="Student ID",
     *
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *
     *     @OA\Parameter(
     *         name="session_id",
     *         in="query",
     *         required=false,
     *         description="Session ID to print (defaults to student's current session)",
     *
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *
     *     @OA\Parameter(
     *         name="term_id",
     *         in="query",
     *         required=false,
     *         description="Term ID to print (defaults to student's current term)",
     *
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *
     *     @OA\Response(response=200, description="Printable HTML view"),
     *     @OA\Response(response=403, description="Forbidden")
     * )
     */
    public function earlyYearsReport(Request $request, Student $student)
    {
        $user = $request->user();
        $role = strtolower((string) ($user->role ?? ''));
        $isAdmin = $user instanceof User
            && (in_array($role, ['admin', 'super_admin'], true) || $user->hasAnyRole(['admin', 'super_admin']));

        $data = $this->buildEarlyYearsReportData(
            $student,
            $request->input('session_id'),
            $request->input('term_id'),
            $isAdmin ? null : optional($user?->school)->id
        );

        return view('early-years-report', $data);
    }

    /**
     * @OA\Get(
     *     path="/api/v1/results/bulk/print",
     *     tags={"school-v1.4"},
     *     summary="Bulk print class results",
     *     description="Generates printable result sheets for a class (optionally filtered by arm/section).",
     *
     *     @OA\Parameter(
     *         name="session_id",
     *         in="query",
     *         required=true,
     *         description="Session ID",
     *
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *
     *     @OA\Parameter(
     *         name="term_id",
     *         in="query",
     *         required=true,
     *         description="Term ID",
     *
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *
     *     @OA\Parameter(
     *         name="school_class_id",
     *         in="query",
     *         required=true,
     *         description="Class ID",
     *
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *
     *     @OA\Parameter(
     *         name="class_arm_id",
     *         in="query",
     *         required=false,
     *         description="Arm ID",
     *
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *
     *     @OA\Parameter(
     *         name="class_section_id",
     *         in="query",
     *         required=false,
     *         description="Section ID",
     *
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *
     *     @OA\Response(response=200, description="Printable HTML view or JSON error"),
     *     @OA\Response(response=422, description="Validation error")
     * )
     */
    public function bulkPrint(Request $request)
    {
        // Temporarily allow all users to bulk print results (permission check disabled).

        $validated = $request->validate([
            'session_id' => ['required', 'uuid'],
            'term_id' => ['required', 'uuid'],
            'school_class_id' => ['required', 'uuid'],
            'class_arm_id' => ['nullable', 'uuid'],
            'class_section_id' => ['nullable', 'uuid'],
        ]);

        $schoolId = null;

        try {
            $schoolId = optional($request->user()->school)->id;
            if (! $schoolId && ! empty($validated['school_class_id'])) {
                // Fallback for admins/super admins without a linked school record: infer school from the class.
                $schoolId = SchoolClass::query()
                    ->whereKey($validated['school_class_id'])
                    ->value('school_id');
            }

            if (! $schoolId) {
                abort(403, 'You are not linked to any school.');
            }

            $studentIds = Result::query()
                ->where('session_id', $validated['session_id'])
                ->where('term_id', $validated['term_id'])
                ->where('school_class_id', $validated['school_class_id'])
                ->when($validated['class_arm_id'] ?? null, fn ($query, $arm) => $query->where('class_arm_id', $arm))
                ->when($validated['class_section_id'] ?? null, fn ($query, $section) => $query->where('class_section_id', $section))
                ->distinct()
                ->pluck('student_id');

            $students = Student::query()
                ->with([
                    'school',
                    'school_class',
                    'class_arm',
                    'class_section',
                    'parent',
                ])
                ->where('school_id', $schoolId)
                ->whereIn('id', $studentIds)
                ->whereNotIn('status', ['inactive', 'Inactive'])
                ->orderBy('last_name')
                ->orderBy('first_name')
                ->orderBy('middle_name')
                ->get();

            $pages = $students
                ->map(function (Student $record) use ($validated, $schoolId) {
                    try {
                        return $this->buildResultPageData(
                            $record,
                            $validated['session_id'],
                            $validated['term_id'],
                            $schoolId
                        );
                    } catch (\Exception $e) {
                        // Skip students without results or with errors instead of failing entire bulk print
                        // Log the error for debugging but continue with other students
                        \Log::info("Skipped student {$record->id} in bulk print: ".$e->getMessage());

                        return null;
                    }
                })
                ->filter() // Remove null entries (students without results)
                ->values();

            $session = Session::query()
                ->where('school_id', $schoolId)
                ->find($validated['session_id']);

            $term = Term::query()
                ->where('school_id', $schoolId)
                ->find($validated['term_id']);

            $class = SchoolClass::query()
                ->where('school_id', $schoolId)
                ->find($validated['school_class_id']);

            // If no students have results, return an error with context
            if ($pages->isEmpty()) {
                $sessionName = $session?->name ?? 'Unknown Session';
                $termName = $term?->name ?? 'Unknown Term';
                $className = $class?->name ?? 'Unknown Class';

                throw new HttpResponseException(
                    response()->json([
                        'message' => "No results found for any students in {$className} for {$sessionName} - {$termName}. Please ensure results have been added before attempting to print. Total students checked: {$students->count()}",
                        'session_id' => $validated['session_id'],
                        'term_id' => $validated['term_id'],
                        'class_id' => $validated['school_class_id'],
                        'students_checked' => $students->count(),
                    ], 422)
                );
            }

            $classArm = null;
            if (! empty($validated['class_arm_id'])) {
                $classArm = ClassArm::query()
                    ->whereKey($validated['class_arm_id'])
                    ->whereHas('school_class', fn ($query) => $query->where('school_id', $schoolId))
                    ->first();
            }

            $classSection = null;
            if (! empty($validated['class_section_id'])) {
                $classSection = ClassSection::query()
                    ->whereKey($validated['class_section_id'])
                    ->whereHas('class_arm.school_class', fn ($query) => $query->where('school_id', $schoolId))
                    ->first();
            }

            return view('result-bulk', [
                'pages' => $pages,
                'filters' => [
                    'session' => $session?->name,
                    'term' => $term?->name,
                    'class' => $class?->name,
                    'class_arm' => $classArm?->name,
                    'class_section' => $classSection?->name,
                    'student_count' => $pages->count(), // Count of students WITH results
                    'total_students' => $students->count(), // Total students in class
                ],
                'generatedAt' => Carbon::now()->format('jS F Y, h:i A'),
                'documentTitle' => sprintf(
                    '%s - %s - %s Results',
                    $class?->name ?? 'Class',
                    $session?->name ?? 'Session',
                    $term?->name ?? 'Term'
                ),
            ]);
        } catch (HttpResponseException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $errorRef = (string) Str::uuid();
            \Log::error('Bulk result printing failed', [
                'error_ref' => $errorRef,
                'message' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
                'user_id' => optional($request->user())->id,
                'school_id' => $schoolId,
                'filters' => $validated ?? [],
            ]);

            throw new HttpResponseException(
                response()->json([
                    'message' => 'Bulk result printing failed. Please contact support with code: '.$errorRef,
                ], 500)
            );
        }
    }

    public function sessionBulkPrint(Request $request)
    {
        $validated = $request->validate([
            'session_id' => ['required', 'uuid'],
            'school_class_id' => ['required', 'uuid'],
            'class_arm_id' => ['nullable', 'uuid'],
            'class_section_id' => ['nullable', 'uuid'],
        ]);

        $schoolId = null;

        try {
            $schoolId = optional($request->user()->school)->id;
            if (! $schoolId && ! empty($validated['school_class_id'])) {
                $schoolId = SchoolClass::query()
                    ->whereKey($validated['school_class_id'])
                    ->value('school_id');
            }

            if (! $schoolId) {
                abort(403, 'You are not linked to any school.');
            }

            $school = School::query()->find($schoolId);
            if (! $school?->result_enable_session_print) {
                abort(403, 'Session result printing is not enabled for this school.');
            }

            $studentIds = Result::query()
                ->where('session_id', $validated['session_id'])
                ->where('school_class_id', $validated['school_class_id'])
                ->when($validated['class_arm_id'] ?? null, fn ($query, $arm) => $query->where('class_arm_id', $arm))
                ->when($validated['class_section_id'] ?? null, fn ($query, $section) => $query->where('class_section_id', $section))
                ->distinct()
                ->pluck('student_id');

            $students = Student::query()
                ->with([
                    'school',
                    'school_class',
                    'class_arm',
                    'class_section',
                    'parent',
                ])
                ->where('school_id', $schoolId)
                ->whereIn('id', $studentIds)
                ->whereNotIn('status', ['inactive', 'Inactive'])
                ->orderBy('last_name')
                ->orderBy('first_name')
                ->orderBy('middle_name')
                ->get();

            $pages = $students
                ->map(function (Student $record) use ($validated, $schoolId) {
                    try {
                        return $this->buildSessionResultPageData(
                            $record,
                            $validated['session_id'],
                            $schoolId
                        );
                    } catch (\Exception $e) {
                        \Log::info("Skipped student {$record->id} in session result print: ".$e->getMessage());

                        return null;
                    }
                })
                ->filter()
                ->values();

            $session = Session::query()
                ->where('school_id', $schoolId)
                ->find($validated['session_id']);

            $class = SchoolClass::query()
                ->where('school_id', $schoolId)
                ->find($validated['school_class_id']);

            if ($pages->isEmpty()) {
                $sessionName = $session?->name ?? 'Unknown Session';
                $className = $class?->name ?? 'Unknown Class';

                throw new HttpResponseException(
                    response()->json([
                        'message' => "No session results found for any students in {$className} for {$sessionName}. Please ensure term results have been added before attempting to print.",
                        'session_id' => $validated['session_id'],
                        'class_id' => $validated['school_class_id'],
                        'students_checked' => $students->count(),
                    ], 422)
                );
            }

            $classArm = null;
            if (! empty($validated['class_arm_id'])) {
                $classArm = ClassArm::query()
                    ->whereKey($validated['class_arm_id'])
                    ->whereHas('school_class', fn ($query) => $query->where('school_id', $schoolId))
                    ->first();
            }

            $classSection = null;
            if (! empty($validated['class_section_id'])) {
                $classSection = ClassSection::query()
                    ->whereKey($validated['class_section_id'])
                    ->whereHas('class_arm.school_class', fn ($query) => $query->where('school_id', $schoolId))
                    ->first();
            }

            return view('session-result-bulk', [
                'pages' => $pages,
                'filters' => [
                    'session' => $session?->name,
                    'class' => $class?->name,
                    'class_arm' => $classArm?->name,
                    'class_section' => $classSection?->name,
                    'student_count' => $pages->count(),
                    'total_students' => $students->count(),
                ],
                'generatedAt' => Carbon::now()->format('jS F Y, h:i A'),
                'documentTitle' => sprintf(
                    '%s - %s Session Results',
                    $class?->name ?? 'Class',
                    $session?->name ?? 'Session'
                ),
            ]);
        } catch (HttpResponseException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $errorRef = (string) Str::uuid();
            \Log::error('Session result printing failed', [
                'error_ref' => $errorRef,
                'message' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
                'user_id' => optional($request->user())->id,
                'school_id' => $schoolId,
                'filters' => $validated ?? [],
            ]);

            throw new HttpResponseException(
                response()->json([
                    'message' => 'Session result printing failed. Please contact support with code: '.$errorRef,
                ], 500)
            );
        }
    }

    public function buildResultPageData(
        Student $student,
        ?string $requestedSessionId = null,
        ?string $requestedTermId = null,
        ?string $requestingSchoolId = null
    ) {
        $user = auth()->user();
        $role = strtolower((string) ($user->role ?? ''));
        $isAdmin = $user instanceof User
            && (in_array($role, ['admin', 'super_admin'], true) || $user->hasAnyRole(['admin', 'super_admin']));
        $isTeacher = $user instanceof User
            && (str_contains($role, 'teacher') || $user->hasAnyRole(['teacher']));

        $student->loadMissing([
            'school',
            'school_class',
            'class_arm',
            'class_section',
            'parent',
        ]);

        if (! $isAdmin && $requestingSchoolId !== null && $requestingSchoolId !== $student->school_id) {
            abort(403, 'You are not allowed to view this student result.');
        }

        $sessionId = $this->normalizeContextId($requestedSessionId);
        $termId = $this->normalizeContextId($requestedTermId);

        // Prefer explicit session/term, then school's current context, then student's
        $school = $student->school;
        if (! $sessionId && $school && $school->current_session_id) {
            $sessionId = $this->normalizeContextId($school->current_session_id);
        }
        if (! $termId && $school && $school->current_term_id) {
            $termId = $this->normalizeContextId($school->current_term_id);
        }

        if (! $sessionId) {
            $sessionId = $this->normalizeContextId($student->current_session_id);
        }
        if (! $termId) {
            $termId = $this->normalizeContextId($student->current_term_id);
        }

        $session = $sessionId
            ? Session::query()
                ->where('school_id', $student->school_id)
                ->find($sessionId)
            : null;

        $term = $termId
            ? Term::query()
                ->where('school_id', $student->school_id)
                ->find($termId)
            : null;

        if ($term && (! $session || $term->session_id !== $session->id)) {
            $session = $term->session()->where('school_id', $student->school_id)->first();
        }

        if (! $session && $student->current_session_id) {
            $session = $student->session()->where('school_id', $student->school_id)->first();
        }

        if (! $term && $student->current_term_id) {
            $term = $student->term()->where('school_id', $student->school_id)->first();
        }

        $this->applyHistoricalResultPlacement($student, $session?->id, $term?->id);

        $results = Result::query()
            ->where('student_id', $student->id)
            ->when($session, fn ($query) => $query->where('session_id', $session->id))
            ->when($term, fn ($query) => $query->where('term_id', $term->id))
            ->with([
                'subject:id,name,code',
                'assessment_component:id,name,label,order',
                'grade_range:id,grade_label,description,min_score,max_score',
            ])
            ->get();

        if ($results->isEmpty()) {
            $hasAnyResults = Result::query()
                ->where('student_id', $student->id)
                ->exists();

            if (! $hasAnyResults) {
                $studentName = trim(collect([
                    $student->first_name,
                    $student->middle_name,
                    $student->last_name,
                ])->filter()->implode(' '));

                $message = $studentName
                    ? "Results have not been added for {$studentName} in the selected session/term."
                    : 'Results have not been added for this student in the selected session/term.';

                throw new HttpResponseException(
                    response()->json([
                        'message' => $message,
                        'student_id' => $student->id,
                        'session_id' => $sessionId,
                        'term_id' => $termId,
                    ], 422)
                );
            }
        }

        $gradeScale = $this->resolveGradeScale($student->school_id, $session?->id);
        $gradeRanges = $gradeScale?->grade_ranges?->sortByDesc('min_score')->values() ?? collect();
        $positionRanges = ($term?->use_position_ranges ?? false)
            ? ($gradeScale?->position_ranges?->sortBy('position')->values() ?? collect())
            : collect();
        $componentColumns = $this->buildComponentColumns($results, $student, $term);
        $classSize = $this->resolveHistoricalClassSize($student, $session?->id, $term?->id);

        $subjectStatisticsData = $this->computeSubjectStatistics(
            $student,
            $session?->id,
            $term?->id,
            $results,
            $positionRanges,
            $classSize
        );
        $subjectStats = $subjectStatisticsData['subjects'];
        $subjectRows = $this->buildSubjectRows($results, $componentColumns, $gradeRanges, $subjectStats);

        $subjectCount = $this->resolveSubjectCount($student, $session?->id);
        if ($subjectCount <= 0) {
            $subjectCount = $subjectRows->count();
        }

        $overallStats = $this->computeOverallStatistics(
            $subjectStats,
            $subjectStatisticsData['overall_totals'],
            $student,
            $classSize,
            $positionRanges,
            $subjectCount
        );

        // Keep the summary in sync with the totals visible in the report table.
        $displayedTotalObtained = $this->resolveDisplayedTotalObtained($subjectRows);
        if ($displayedTotalObtained !== null) {
            $overallStats['total_obtained'] = $displayedTotalObtained;
        }

        if ($subjectCount > 0) {
            $overallStats['total_possible'] = $subjectCount * 100;
            $overallStats['average'] = $overallStats['total_obtained'] !== null
                ? round($overallStats['total_obtained'] / $subjectCount, 2)
                : null;
        }

        $termSummary = TermSummary::query()
            ->where('student_id', $student->id)
            ->when($session, fn ($query) => $query->where('session_id', $session->id))
            ->when($term, fn ($query) => $query->where('term_id', $term->id))
            ->first();

        $attendanceCounts = $this->computeAttendanceCounts($student, $session, $term);
        $usesManualAttendance = ($term?->attendance_entry_mode ?: 'daily') === 'manual';
        $attendancePresent = $usesManualAttendance
            ? ($termSummary?->days_present ?? 0)
            : ($attendanceCounts['present'] ?? 0);
        $attendanceAbsent = $usesManualAttendance
            ? ($termSummary?->days_absent ?? 0)
            : ($attendanceCounts['absent'] ?? 0);

        $skillRatingsByCategory = SkillRating::query()
            ->where('student_id', $student->id)
            ->when($session, fn ($query) => $query->where('session_id', $session->id))
            ->when($term, fn ($query) => $query->where('term_id', $term->id))
            ->whereHas('skill_type', function ($query) use ($student) {
                SkillScope::applyTypeVisibility(
                    $query,
                    $student->school,
                    SkillScope::normalizeClassId($student->school_class_id)
                );
            })
            ->with([
                'skill_type:id,name,skill_category_id,school_class_id',
                'skill_type.skill_category:id,name,school_class_id',
            ])
            ->get()
            ->filter(fn (SkillRating $rating) => $rating->skill_type !== null && (int) $rating->rating_value > 0)
            ->sortBy(fn (SkillRating $rating) => Str::lower(optional($rating->skill_type->skill_category)->name ?? ''), SORT_NATURAL, false)
            ->groupBy(function (SkillRating $rating) {
                return optional($rating->skill_type->skill_category)->name ?? 'Other Skills';
            })
            ->map(function ($items, $category) {
                return [
                    'category' => $category,
                    'skills' => $items
                        ->sortBy(fn (SkillRating $rating) => Str::lower($rating->skill_type->name ?? ''), SORT_NATURAL, false)
                        ->map(function (SkillRating $rating) {
                            return [
                                'skill' => $rating->skill_type->name ?? null,
                                'value' => $rating->rating_value,
                            ];
                        })
                        ->filter(fn (array $entry) => ! empty($entry['skill']))
                        ->values()
                        ->all(),
                ];
            })
            ->filter(fn (array $entry) => ! empty($entry['skills']))
            ->values()
            ->all();

        $classTeacher = $this->resolveClassTeacher($student, $session?->id, $term?->id);

        $nextTerm = $term ? $this->resolveNextTerm($term) : null;

        $sessionName = $session?->name ?? optional($student->session)->name;
        $termName = $term?->name ?? optional($student->term)->name;
        $studentName = trim(collect([$student->first_name, $student->middle_name, $student->last_name])->filter()->implode(' '));

        $resultPageSettings = $this->resolveResultPageSettings($student->school);
        if ($student->school_class && $student->school_class->result_show_position !== null) {
            $resultPageSettings['show_position'] = (bool) $student->school_class->result_show_position;
        }
        $useAutomaticComments = ($resultPageSettings['comment_mode'] ?? 'manual') === 'range';
        if ($useAutomaticComments) {
            $teacherComment = $this->generateTeacherComment(
                $overallStats['average'] ?? $termSummary?->average_score,
                $student,
                $session?->id
            );
            $principalComment = $this->generatePrincipalComment(
                $overallStats['average'] ?? $termSummary?->average_score,
                $student,
                $session?->id
            );
        } else {
            $teacherComment = $termSummary?->overall_comment;
            $principalComment = $termSummary?->principal_comment;

            if ($teacherComment === null || trim((string) $teacherComment) === '') {
                $teacherComment = $this->generateTeacherComment(
                    $overallStats['average'] ?? $termSummary?->average_score,
                    $student,
                    $session?->id
                );
            }

            if ($principalComment === null || trim((string) $principalComment) === '') {
                $principalComment = $this->generatePrincipalComment(
                    $overallStats['average'] ?? $termSummary?->average_score,
                    $student,
                    $session?->id
                );
            }
        }

        $data = [
            'student' => $student,
            'schoolName' => optional($student->school)->name ?? 'School',
            'schoolAddress' => optional($student->school)->address,
            'schoolPhone' => optional($student->school)->phone,
            'schoolEmail' => optional($student->school)->email,
            'schoolLogoUrl' => $this->resolveMediaUrl(optional($student->school)->logo_url),
            'sessionName' => $sessionName,
            'termName' => $termName,
            'termStart' => $term?->start_date?->format('jS F Y'),
            'termEnd' => $term?->end_date?->format('jS F Y'),
            'nextTermStart' => $nextTerm?->start_date?->format('jS F Y'),
            'reportDate' => $term?->end_date?->format('jS F Y') ?? Carbon::now()->format('jS F Y'),
            'classSize' => $overallStats['class_size'] ?? $classSize,
            'schoolOpenedDays' => optional($student->school)->term_school_opened_days,
            'documentTitle' => $studentName ? "{$studentName} | Result Slip" : 'Result Slip',
            'studentInfo' => [
                'name' => $studentName,
                'admission_no' => $student->admission_no,
                'gender' => $student->gender,
                'class' => optional($student->school_class)->name,
                'class_arm' => optional($student->class_arm)->name,
                'class_section' => optional($student->class_section)->name,
            ],
            'studentPhotoUrl' => $this->resolveMediaUrl($student->photo_url),
            'resultsColumns' => $componentColumns->map(function (array $column) {
                return [
                    'id' => $column['id'],
                    'label' => $column['label'],
                ];
            })->values()->all(),
            'resultsRows' => $subjectRows->all(),
            'termSummary' => $termSummary,
            'attendance' => [
                'present' => $attendancePresent,
                'absent' => $attendanceAbsent,
            ],
            'aggregate' => [
                'total_obtained' => $overallStats['total_obtained'],
                'total_possible' => $overallStats['total_possible'],
                'average' => $overallStats['average'],
                'position' => $overallStats['position'],
                'class_average' => $overallStats['class_average'],
                'final_grade' => $termSummary?->final_grade,
                'class_teacher_comment' => $teacherComment,
                'principal_comment' => $principalComment,
            ],
            'gradeRanges' => $gradeRanges
                ->map(function ($range) {
                    return [
                        'label' => $range->grade_label,
                        'min' => $range->min_score,
                        'max' => $range->max_score,
                        'remarks' => $range->description,
                    ];
                })
                ->values()
                ->all(),
            'skillRatingsByCategory' => $skillRatingsByCategory,
            'classTeacherName' => $classTeacher?->staff?->full_name,
            'principalName' => optional($student->school)->owner_name,
            'principalSignatureUrl' => optional($student->school)->signature_url,
            'resultPageSettings' => $resultPageSettings,
            'showPrintButton' => ! $isTeacher,
        ];

        return $data;
    }

    public function buildSessionResultPageData(
        Student $student,
        ?string $requestedSessionId = null,
        ?string $requestingSchoolId = null
    ): array {
        $user = auth()->user();
        $role = strtolower((string) ($user->role ?? ''));
        $isAdmin = $user instanceof User
            && (in_array($role, ['admin', 'super_admin'], true) || $user->hasAnyRole(['admin', 'super_admin']));

        $student->loadMissing([
            'school',
            'school_class',
            'class_arm',
            'class_section',
            'parent',
        ]);

        if (! $isAdmin && $requestingSchoolId !== null && $requestingSchoolId !== $student->school_id) {
            abort(403, 'You are not allowed to view this student session result.');
        }

        $sessionId = $this->normalizeContextId($requestedSessionId);
        $school = $student->school;

        if (! $sessionId && $school && $school->current_session_id) {
            $sessionId = $this->normalizeContextId($school->current_session_id);
        }

        if (! $sessionId) {
            $sessionId = $this->normalizeContextId($student->current_session_id);
        }

        $session = $sessionId
            ? Session::query()
                ->where('school_id', $student->school_id)
                ->find($sessionId)
            : null;

        if (! $session) {
            throw new HttpResponseException(
                response()->json([
                    'message' => 'Unable to resolve the session for this print request.',
                    'student_id' => $student->id,
                    'session_id' => $sessionId,
                ], 422)
            );
        }

        $this->applyHistoricalResultPlacement($student, $session->id);

        $terms = Term::query()
            ->where('school_id', $student->school_id)
            ->where('session_id', $session->id)
            ->whereIn('term_number', [1, 2, 3])
            ->orderBy('term_number')
            ->get();

        if ($terms->isEmpty()) {
            throw new HttpResponseException(
                response()->json([
                    'message' => 'No terms were found for the selected session.',
                    'student_id' => $student->id,
                    'session_id' => $session->id,
                ], 422)
            );
        }

        $results = Result::query()
            ->where('student_id', $student->id)
            ->where('session_id', $session->id)
            ->whereIn('term_id', $terms->pluck('id'))
            ->with([
                'subject:id,name,code',
                'assessment_component:id,name,label,order',
                'grade_range:id,grade_label,description,min_score,max_score',
            ])
            ->get();

        if ($results->isEmpty()) {
            throw new HttpResponseException(
                response()->json([
                    'message' => 'No session results were found for this student.',
                    'student_id' => $student->id,
                    'session_id' => $session->id,
                ], 422)
            );
        }

        $gradeScale = $this->resolveGradeScale($student->school_id, $session->id);
        $gradeRanges = $gradeScale?->grade_ranges?->sortByDesc('min_score')->values() ?? collect();
        $positionRanges = $gradeScale?->position_ranges?->sortBy('position')->values() ?? collect();
        $classSize = $this->resolveHistoricalClassSize($student, $session->id);

        $resultPageSettings = $this->resolveResultPageSettings($student->school);
        if ($student->school_class && $student->school_class->result_show_position !== null) {
            $resultPageSettings['show_position'] = (bool) $student->school_class->result_show_position;
        }

        $termSections = $this->buildSessionTermSections(
            $results,
            $terms,
            $student,
            $gradeRanges,
            $positionRanges,
            $classSize,
            $resultPageSettings['collapse_session_ca'] ?? false
        );
        $termRows = $this->buildSessionSubjectRows($termSections, $gradeRanges);

        $positionRangeTerm = $terms->firstWhere('term_number', 3) ?? $terms->last();
        $sessionPositionRanges = ($positionRangeTerm?->use_position_ranges ?? false)
            ? $positionRanges
            : collect();

        $overallStats = $this->computeSessionOverallStatistics(
            $student,
            $session->id,
            $terms,
            $classSize,
            $sessionPositionRanges
        );

        $teacherComment = $this->generateTeacherComment($overallStats['average'], $student, $session->id);
        $principalComment = $this->generatePrincipalComment($overallStats['average'], $student, $session->id);
        $signatoryTitle = $resultPageSettings['signatory_title'] ?? 'principal';

        $thirdTerm = $terms->firstWhere('term_number', 3);
        $skillRatingsByCategory = collect();

        if ($thirdTerm) {
            $skillRatingsByCategory = SkillRating::query()
                ->where('student_id', $student->id)
                ->where('session_id', $session->id)
                ->where('term_id', $thirdTerm->id)
                ->whereHas('skill_type', function ($query) use ($student) {
                    SkillScope::applyTypeVisibility(
                        $query,
                        $student->school,
                        SkillScope::normalizeClassId($student->school_class_id)
                    );
                })
                ->with([
                    'skill_type:id,name,skill_category_id,school_class_id',
                    'skill_type.skill_category:id,name,school_class_id',
                ])
                ->get()
                ->filter(fn (SkillRating $rating) => $rating->skill_type !== null && (int) $rating->rating_value > 0)
                ->sortBy(fn (SkillRating $rating) => Str::lower(optional($rating->skill_type->skill_category)->name ?? ''), SORT_NATURAL, false)
                ->groupBy(fn (SkillRating $rating) => optional($rating->skill_type->skill_category)->name ?? 'Other Skills')
                ->map(function ($items, $category) {
                    return [
                        'category' => $category,
                        'skills' => $items
                            ->sortBy(fn (SkillRating $rating) => Str::lower($rating->skill_type->name ?? ''), SORT_NATURAL, false)
                            ->map(fn (SkillRating $rating) => [
                                'skill' => $rating->skill_type->name,
                                'rating' => $rating->rating_value,
                            ])->values()->all(),
                    ];
                })
                ->values();
        }

        $sessionName = $session->name;
        $studentName = trim(collect([$student->first_name, $student->middle_name, $student->last_name])->filter()->implode(' '));

        return [
            'student' => $student,
            'schoolName' => optional($student->school)->name ?? 'School',
            'schoolAddress' => optional($student->school)->address,
            'schoolPhone' => optional($student->school)->phone,
            'schoolEmail' => optional($student->school)->email,
            'schoolLogoUrl' => $this->resolveMediaUrl(optional($student->school)->logo_url),
            'studentPhotoUrl' => $this->resolveMediaUrl($student->photo_url),
            'documentTitle' => $studentName ? "{$studentName} | Session Result" : 'Session Result',
            'sessionName' => $sessionName,
            'termLabels' => $terms->map(function (Term $term) {
                return [
                    'id' => $term->id,
                    'number' => $term->term_number,
                    'label' => trim((string) $term->name) !== '' ? $term->name : "{$term->term_number} Term",
                ];
            })->values()->all(),
            'termSections' => $termSections->all(),
            'studentInfo' => [
                'name' => $studentName,
                'admission_no' => $student->admission_no,
                'gender' => $student->gender,
                'class' => optional($student->school_class)->name,
                'class_arm' => optional($student->class_arm)->name,
                'class_section' => optional($student->class_section)->name,
            ],
            'resultsRows' => $termRows->all(),
            'skillRatingsByCategory' => $skillRatingsByCategory->all(),
            'aggregate' => [
                'total_obtained' => $overallStats['total_obtained'],
                'total_possible' => $overallStats['total_possible'],
                'average' => $overallStats['average'],
                'class_average' => $overallStats['class_average'],
                'position' => $overallStats['position'],
                'subject_count' => $termRows->count(),
                'class_teacher_comment' => $teacherComment,
                'principal_comment' => $principalComment,
            ],
            'classSize' => $classSize,
            'principalName' => optional($student->school)->owner_name,
            'principalSignatureUrl' => optional($student->school)->signature_url,
            'resultPageSettings' => $resultPageSettings,
            'signatoryLabel' => $signatoryTitle === 'director' ? 'Director' : 'Principal',
        ];
    }

    public function buildEarlyYearsReportData(
        Student $student,
        ?string $requestedSessionId = null,
        ?string $requestedTermId = null,
        ?string $requestingSchoolId = null
    ) {
        $user = auth()->user();
        $role = strtolower((string) ($user->role ?? ''));
        $isAdmin = $user instanceof User
            && (in_array($role, ['admin', 'super_admin'], true) || $user->hasAnyRole(['admin', 'super_admin']));

        $student->loadMissing([
            'school',
            'school_class',
            'class_arm',
            'class_section',
            'parent',
        ]);

        if (! $isAdmin && $requestingSchoolId !== null && $requestingSchoolId !== $student->school_id) {
            abort(403, 'You are not allowed to view this student report.');
        }

        $sessionId = $this->normalizeContextId($requestedSessionId);
        $termId = $this->normalizeContextId($requestedTermId);

        $school = $student->school;
        if (! $sessionId && $school && $school->current_session_id) {
            $sessionId = $this->normalizeContextId($school->current_session_id);
        }
        if (! $termId && $school && $school->current_term_id) {
            $termId = $this->normalizeContextId($school->current_term_id);
        }

        if (! $sessionId) {
            $sessionId = $this->normalizeContextId($student->current_session_id);
        }
        if (! $termId) {
            $termId = $this->normalizeContextId($student->current_term_id);
        }

        $session = $sessionId
            ? Session::query()
                ->where('school_id', $student->school_id)
                ->find($sessionId)
            : null;

        $term = $termId
            ? Term::query()
                ->where('school_id', $student->school_id)
                ->find($termId)
            : null;

        if ($term && (! $session || $term->session_id !== $session->id)) {
            $session = $term->session()->where('school_id', $student->school_id)->first();
        }

        if (! $session && $student->current_session_id) {
            $session = $student->session()->where('school_id', $student->school_id)->first();
        }

        if (! $term && $student->current_term_id) {
            $term = $student->term()->where('school_id', $student->school_id)->first();
        }

        $this->applyHistoricalResultPlacement($student, $session?->id, $term?->id);

        $termSummary = TermSummary::query()
            ->where('student_id', $student->id)
            ->when($session, fn ($query) => $query->where('session_id', $session->id))
            ->when($term, fn ($query) => $query->where('term_id', $term->id))
            ->first();

        $attendanceCounts = $this->computeAttendanceCounts($student, $session, $term);
        $usesManualAttendance = ($term?->attendance_entry_mode ?: 'daily') === 'manual';
        $attendancePresent = $usesManualAttendance
            ? $termSummary?->days_present
            : ($attendanceCounts['present'] ?? null);
        $attendanceAbsent = $usesManualAttendance
            ? $termSummary?->days_absent
            : ($attendanceCounts['absent'] ?? null);
        $schoolOpenedDays = optional($student->school)->term_school_opened_days;

        $classSize = $this->resolveHistoricalClassSize($student, $session?->id, $term?->id);

        $skillRatingsByCategory = SkillRating::query()
            ->where('student_id', $student->id)
            ->when($session, fn ($query) => $query->where('session_id', $session->id))
            ->when($term, fn ($query) => $query->where('term_id', $term->id))
            ->whereHas('skill_type', function ($query) use ($student) {
                SkillScope::applyTypeVisibility(
                    $query,
                    $student->school,
                    SkillScope::normalizeClassId($student->school_class_id)
                );
            })
            ->with([
                'skill_type:id,name,description,skill_category_id,school_class_id',
                'skill_type.skill_category:id,name,school_class_id',
            ])
            ->get()
            ->filter(fn (SkillRating $rating) => $rating->skill_type !== null && (int) $rating->rating_value > 0)
            ->sortBy(fn (SkillRating $rating) => Str::lower(optional($rating->skill_type->skill_category)->name ?? ''), SORT_NATURAL, false)
            ->groupBy(function (SkillRating $rating) {
                return optional($rating->skill_type->skill_category)->name ?? 'Other Skills';
            })
            ->map(function ($items, $category) {
                return [
                    'category' => $category,
                    'skills' => $items
                        ->sortBy(fn (SkillRating $rating) => Str::lower($rating->skill_type->name ?? ''), SORT_NATURAL, false)
                        ->map(function (SkillRating $rating) {
                            $type = $rating->skill_type;
                            $description = is_string($type?->description) ? trim($type->description) : '';
                            $skillLabel = $description !== '' ? $description : ($type->name ?? null);

                            return [
                                'skill' => $skillLabel,
                                'grade' => $this->formatSkillGrade($rating->rating_value),
                            ];
                        })
                        ->filter(fn (array $entry) => ! empty($entry['skill']))
                        ->values()
                        ->all(),
                ];
            })
            ->filter(fn (array $entry) => ! empty($entry['skills']))
            ->values()
            ->all();

        $classTeacher = $this->resolveClassTeacher($student, $session?->id, $term?->id);

        $nextTerm = $term ? $this->resolveNextTerm($term) : null;

        $sessionName = $session?->name ?? optional($student->session)->name;
        $termName = $term?->name ?? optional($student->term)->name;
        $resultPageSettings = $this->resolveResultPageSettings($student->school);
        $useAutomaticComments = ($resultPageSettings['comment_mode'] ?? 'manual') === 'range';

        if ($useAutomaticComments) {
            $teacherComment = $this->generateTeacherComment(
                $termSummary?->average_score,
                $student,
                $session?->id
            );
            $principalComment = $this->generatePrincipalComment(
                $termSummary?->average_score,
                $student,
                $session?->id
            );
        } else {
            $teacherComment = $termSummary?->overall_comment;
            if ($teacherComment === null || trim((string) $teacherComment) === '') {
                $teacherComment = $this->generateTeacherComment(
                    $termSummary?->average_score,
                    $student,
                    $session?->id
                );
            }

            $principalComment = $termSummary?->principal_comment;
            if ($principalComment === null || trim((string) $principalComment) === '') {
                $principalComment = $this->generatePrincipalComment(
                    $termSummary?->average_score,
                    $student,
                    $session?->id
                );
            }
        }

        return [
            'student' => $student,
            'schoolName' => optional($student->school)->name ?? 'School',
            'schoolAddress' => optional($student->school)->address,
            'schoolPhone' => optional($student->school)->phone,
            'schoolEmail' => optional($student->school)->email,
            'schoolLogoUrl' => $this->resolveMediaUrl(optional($student->school)->logo_url),
            'sessionName' => $sessionName,
            'termName' => $termName,
            'termStart' => $term?->start_date?->format('jS F Y'),
            'termEnd' => $term?->end_date?->format('jS F Y'),
            'nextTermStart' => $nextTerm?->start_date?->format('jS F Y'),
            'reportDate' => $term?->end_date?->format('jS F Y') ?? Carbon::now()->format('jS F Y'),
            'classSize' => $classSize,
            'schoolOpenedDays' => $schoolOpenedDays,
            'studentInfo' => [
                'name' => trim(collect([$student->first_name, $student->middle_name, $student->last_name])->filter()->implode(' ')),
                'admission_no' => $student->admission_no,
                'gender' => $student->gender,
                'class' => optional($student->school_class)->name,
                'class_arm' => optional($student->class_arm)->name,
                'class_section' => optional($student->class_section)->name,
            ],
            'studentPhotoUrl' => $this->resolveMediaUrl($student->photo_url),
            'attendance' => [
                'present' => $attendancePresent,
                'absent' => $attendanceAbsent,
            ],
            'skillRatingsByCategory' => $skillRatingsByCategory,
            'teacherComment' => $teacherComment,
            'principalComment' => $principalComment,
            'classTeacherName' => $classTeacher?->staff?->full_name,
            'signatoryTitle' => $resultPageSettings['signatory_title'] ?? 'principal',
            'principalName' => optional($student->school)->owner_name,
            'principalSignatureUrl' => $this->resolveMediaUrl(optional($student->school)->signature_url),
            'reportTitle' => 'Early Years Report',
        ];
    }

    private function generateTeacherComment(?float $average, ?Student $student = null, ?string $sessionId = null): string
    {
        if ($average === null) {
            return 'Automatic comment unavailable because the result average has not been computed yet.';
        }

        // Get comment ranges from database if student and sessionId are provided
        if ($student && $sessionId) {
            $commentRange = $this->findMatchingCommentRange($student, $sessionId, $average);
            if ($commentRange && ! empty(trim((string) $commentRange->teacher_comment))) {
                return trim((string) $commentRange->teacher_comment);
            }
        }

        // Fallback to default hardcoded comments
        if ($average >= 80) {
            return 'An outstanding performance. The student demonstrates exceptional understanding, excellent participation, and remarkable consistency. Keep up the excellent work.';
        }

        if ($average >= 70) {
            return 'An excellent performance. The student demonstrates strong understanding, active participation, and consistent effort in class. Keep striving for excellence.';
        }

        if ($average >= 60) {
            return 'A very good performance. The student shows good understanding and participates well but can improve with more consistency.';
        }

        if ($average >= 50) {
            return 'A good effort. The student has a fair grasp of concepts but needs to work harder to improve understanding and performance.';
        }

        if ($average >= 45) {
            return 'A fair performance. The student needs to pay more attention, participate actively, and put in extra effort to improve.';
        }

        if ($average >= 40) {
            return 'A weak pass. The student shows minimal understanding and must improve study habits and commitment.';
        }

        if ($average >= 35) {
            return 'A below-average performance. The student shows limited understanding and needs greater concentration, regular practice, and additional academic support.';
        }

        if ($average >= 30) {
            return 'A poor performance. The student is struggling with key concepts and needs consistent practice, closer supervision, and serious improvement.';
        }

        return 'A very poor performance. The student requires urgent academic support, regular revision, and close guidance to improve.';
    }

    private function generatePrincipalComment(?float $average, ?Student $student = null, ?string $sessionId = null): string
    {
        if ($average === null) {
            return 'Automatic comment unavailable because the result average has not been computed yet.';
        }

        // Get comment ranges from database if student and sessionId are provided
        if ($student && $sessionId) {
            $commentRange = $this->findMatchingCommentRange($student, $sessionId, $average);
            if ($commentRange && ! empty(trim((string) $commentRange->principal_comment))) {
                return trim((string) $commentRange->principal_comment);
            }
        }

        // Fallback to default hardcoded comments
        if ($average >= 70) {
            return 'An outstanding result. Keep up the excellent work and continue to be a good example to others.';
        }

        if ($average >= 60) {
            return 'A commendable performance. With a little more effort, you can achieve even greater success.';
        }

        if ($average >= 50) {
            return 'A satisfactory performance. There is room for improvement. Work harder next term.';
        }

        if ($average >= 45) {
            return 'A fair result. You need to be more focused and committed to your studies.';
        }

        if ($average >= 40) {
            return 'A marginal pass. Greater effort and seriousness are required for improvement.';
        }

        return 'An unsatisfactory performance. Immediate improvement is required through hard work and discipline.';
    }

    private function findMatchingCommentRange(Student $student, string $sessionId, float $score): ?CommentRange
    {
        $boundedRange = fn ($query) => $query->where(
            fn ($rangeQuery) => $rangeQuery
                ->where('min_score', '>', 0)
                ->orWhere('max_score', '<', 100)
        );

        $defaultQuery = GradingScale::query()
            ->where('school_id', $student->school_id)
            ->whereHas('comment_ranges', $boundedRange)
            ->with([
                'comment_ranges' => fn ($query) => $boundedRange($query)->orderBy('min_score'),
            ]);

        $gradeScale = null;

        if ($sessionId) {
            $gradeScale = (clone $defaultQuery)
                ->where('session_id', $sessionId)
                ->first();
        }

        if (! $gradeScale) {
            $gradeScale = (clone $defaultQuery)
                ->whereNull('session_id')
                ->first();
        }

        if (! $gradeScale || $gradeScale->comment_ranges->isEmpty()) {
            return null;
        }

        /** @var Collection<int, CommentRange> $ranges */
        $ranges = $gradeScale->comment_ranges->sortBy('min_score')->values();

        // Find the matching comment range for the score
        foreach ($ranges as $range) {
            if ($score >= (float) $range->min_score && $score <= (float) $range->max_score) {
                return $range;
            }
        }

        return null;
    }

    private function normalizeContextId(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $string = trim((string) $value);

        return $string === '' ? null : $string;
    }

    private function computeAttendanceCounts(Student $student, ?Session $session, ?Term $term): array
    {
        if (! $session || ! $term) {
            return ['present' => null, 'absent' => null];
        }

        $counts = Attendance::query()
            ->selectRaw("SUM(CASE WHEN status IN ('present', 'late') THEN 1 ELSE 0 END) as present_count")
            ->selectRaw("SUM(CASE WHEN status IN ('absent', 'excused') THEN 1 ELSE 0 END) as absent_count")
            ->where('student_id', $student->id)
            ->where('session_id', $session->id)
            ->where('term_id', $term->id)
            ->first();

        return [
            'present' => $counts ? (int) ($counts->present_count ?? 0) : null,
            'absent' => $counts ? (int) ($counts->absent_count ?? 0) : null,
        ];
    }

    private function formatSkillGrade(?int $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $number = (int) $value;
        if ($number < 1 || $number > 5) {
            return null;
        }

        return 'Q'.$number;
    }

    private function buildComponentColumns(Collection $results, Student $student, ?Term $term): Collection
    {
        return $results
            ->filter(fn (Result $result) => $result->assessment_component !== null)
            ->groupBy(fn (Result $result) => $result->assessment_component_id)
            ->map(function (Collection $items) use ($student, $term) {
                $component = $items->first()->assessment_component;
                $label = $this->injectComponentScoreIntoLabel(
                    (string) ($component->label ?? $component->name ?? 'Component'),
                    $component?->id ? (string) $component->id : null,
                    $student->school_class_id ? (string) $student->school_class_id : null,
                    $term?->id ? (string) $term->id : null
                );

                return [
                    'id' => $component->id,
                    'name' => (string) ($component->name ?? ''),
                    'label' => strtoupper($label),
                    'order' => $component->order ?? PHP_INT_MAX,
                ];
            })
            ->values()
            ->sortBy('order')
            ->values();
    }

    private function injectComponentScoreIntoLabel(
        string $label,
        ?string $assessmentComponentId,
        ?string $classId,
        ?string $termId
    ): string {
        $trimmedLabel = trim($label);

        if (
            $trimmedLabel === '' ||
            ! str_contains($trimmedLabel, '%') ||
            preg_match('/\d+(?:\.\d+)?\s*%/', $trimmedLabel)
        ) {
            return $trimmedLabel;
        }

        if (! $assessmentComponentId) {
            return $trimmedLabel;
        }

        $maxScore = AssessmentComponentStructure::getMaxScore(
            $assessmentComponentId,
            $classId,
            $termId
        );

        if ($maxScore === null || $maxScore <= 0) {
            return $trimmedLabel;
        }

        $scoreLabel = fmod($maxScore, 1.0) === 0.0
            ? (string) (int) $maxScore
            : rtrim(rtrim(number_format($maxScore, 2, '.', ''), '0'), '.');

        return preg_replace('/(?<!\d)%/', $scoreLabel.'%', $trimmedLabel) ?? $trimmedLabel;
    }

    private function buildSubjectRows(Collection $results, Collection $componentColumns, Collection $gradeRanges, Collection $subjectStats): Collection
    {
        return $results
            ->groupBy('subject_id')
            ->map(function (Collection $items) use ($componentColumns, $gradeRanges, $subjectStats) {
                $first = $items->first();
                $subjectName = $first?->subject?->name ?? 'Subject';
                $subjectId = $first?->subject_id;
                $componentScores = [];

                $summary = [
                    'total' => null,
                    'grade' => null,
                    'remarks' => null,
                    'position' => null,
                    'class_average' => null,
                    'lowest' => null,
                    'highest' => null,
                ];

                foreach ($items as $result) {
                    if ($result->assessment_component_id) {
                        $componentScores[$result->assessment_component_id] = $result->total_score;
                    } else {
                        $summary['total'] = $result->total_score;
                        $summary['grade'] = $result->grade_range->grade_label ?? null;
                        $summary['remarks'] = $result->grade_range->description ?? null;
                        $summary['position'] = $result->position_in_subject;
                        $summary['class_average'] = $result->class_average;
                        $summary['lowest'] = $result->lowest_in_class;
                        $summary['highest'] = $result->highest_in_class;
                    }
                }

                if ($summary['total'] === null) {
                    $summary['total'] = collect($componentScores)->sum();
                }

                $summary['grade'] = $this->resolveGradeLabel($summary['total'], $summary['grade'], $gradeRanges);
                $matchedRange = $this->resolveGradeRange($summary['total'], $summary['grade'], $gradeRanges);
                if ($matchedRange) {
                    if (! $summary['grade']) {
                        $summary['grade'] = $matchedRange->grade_label;
                    }
                    if ($summary['remarks'] === null || $summary['remarks'] === '') {
                        $summary['remarks'] = $matchedRange->description;
                    }
                }

                $componentValues = [];
                foreach ($componentColumns as $column) {
                    $componentValues[$column['id']] = $componentScores[$column['id']] ?? null;
                }

                $stats = $subjectId ? $subjectStats->get($subjectId) : null;
                if ($stats) {
                    if ($summary['position'] === null) {
                        $summary['position'] = $stats['position'];
                    }
                    if ($summary['class_average'] === null) {
                        $summary['class_average'] = $stats['average'];
                    }
                    if ($summary['lowest'] === null) {
                        $summary['lowest'] = $stats['lowest'];
                    }
                    if ($summary['highest'] === null) {
                        $summary['highest'] = $stats['highest'];
                    }
                }

                return [
                    'subject_id' => $subjectId,
                    'subject_name' => $subjectName,
                    'component_values' => $componentValues,
                    'total' => $summary['total'],
                    'grade' => $summary['grade'],
                    'remarks' => $summary['remarks'],
                    'position' => $summary['position'],
                    'class_average' => $summary['class_average'],
                    'lowest' => $summary['lowest'],
                    'highest' => $summary['highest'],
                ];
            })
            ->values()
            ->sortBy(fn ($row) => Str::lower($row['subject_name'] ?? ''), SORT_NATURAL)
            ->values();
    }

    private function buildSessionTermSections(
        Collection $results,
        Collection $terms,
        Student $student,
        Collection $gradeRanges,
        Collection $positionRanges,
        int $classSize,
        bool $collapseCa
    ): Collection {
        return $terms
            ->map(function (Term $term) use ($results, $student, $gradeRanges, $positionRanges, $classSize, $collapseCa) {
                $termResults = $results
                    ->filter(fn (Result $result) => (string) $result->term_id === (string) $term->id)
                    ->values();

                $componentColumns = $this->buildComponentColumns($termResults, $student, $term);
                $sessionComponentColumns = $collapseCa
                    ? $this->buildSessionComponentColumns($componentColumns)
                    : $componentColumns;
                $subjectStatisticsData = $this->computeSubjectStatistics(
                    $student,
                    (string) $term->session_id,
                    (string) $term->id,
                    $termResults,
                    ($term->use_position_ranges ?? false) ? $positionRanges : collect(),
                    $classSize
                );
                $subjectRows = $this->buildSubjectRows(
                    $termResults,
                    $componentColumns,
                    $gradeRanges,
                    $subjectStatisticsData['subjects']
                );
                if ($collapseCa) {
                    $subjectRows = $this->collapseSessionComponentScores($subjectRows, $sessionComponentColumns);
                }

                return [
                    'id' => (string) $term->id,
                    'number' => (int) $term->term_number,
                    'label' => trim((string) $term->name) !== '' ? (string) $term->name : "{$term->term_number} Term",
                    'columns' => $sessionComponentColumns
                        ->map(fn (array $column) => [
                            'id' => $column['id'],
                            'label' => $column['label'],
                        ])
                        ->values()
                        ->all(),
                    'rows' => $subjectRows
                        ->keyBy(fn (array $row) => (string) ($row['subject_id'] ?? ''))
                        ->all(),
                ];
            })
            ->values()
            ->values();
    }

    private function buildSessionComponentColumns(Collection $componentColumns): Collection
    {
        $caColumns = $componentColumns
            ->reject(fn (array $column) => $this->isExamComponent($column))
            ->values();

        if ($caColumns->isEmpty()) {
            return $componentColumns
                ->map(fn (array $column) => array_merge($column, ['source_ids' => [$column['id']]]))
                ->values();
        }

        $columns = collect([[
            'id' => 'combined_ca',
            'label' => 'CA',
            'order' => $caColumns->min('order') ?? 0,
            'source_ids' => $caColumns->pluck('id')->all(),
        ]]);

        return $columns
            ->concat(
                $componentColumns
                    ->filter(fn (array $column) => $this->isExamComponent($column))
                    ->map(fn (array $column) => array_merge($column, ['source_ids' => [$column['id']]]))
            )
            ->sortBy('order')
            ->values();
    }

    private function collapseSessionComponentScores(Collection $subjectRows, Collection $sessionComponentColumns): Collection
    {
        return $subjectRows
            ->map(function (array $row) use ($sessionComponentColumns) {
                $sourceValues = $row['component_values'] ?? [];
                $componentValues = [];

                foreach ($sessionComponentColumns as $column) {
                    $values = collect($column['source_ids'] ?? [$column['id']])
                        ->map(fn ($sourceId) => $sourceValues[$sourceId] ?? null)
                        ->filter(fn ($value) => $value !== null);

                    $componentValues[$column['id']] = $values->isEmpty()
                        ? null
                        : round((float) $values->sum(), 2);
                }

                $row['component_values'] = $componentValues;

                return $row;
            })
            ->values();
    }

    private function isExamComponent(array $column): bool
    {
        $nameAndLabel = trim(($column['name'] ?? '').' '.($column['label'] ?? ''));

        return preg_match('/\bexam(?:s|ination)?\b/i', $nameAndLabel) === 1;
    }

    private function buildSessionSubjectRows(Collection $termSections, Collection $gradeRanges): Collection
    {
        $subjectRows = $termSections
            ->flatMap(function (array $section) {
                return collect($section['rows'] ?? [])->map(function (array $row) {
                    return [
                        'subject_id' => (string) ($row['subject_id'] ?? ''),
                        'subject_name' => $row['subject_name'] ?? 'Subject',
                    ];
                });
            })
            ->filter(fn (array $row) => $row['subject_id'] !== '')
            ->groupBy('subject_id')
            ->map(fn (Collection $items) => $items->first());

        return $subjectRows
            ->map(function (array $subjectRow, string $subjectId) use ($termSections, $gradeRanges) {
                $perTerm = [];
                $termScores = [];

                foreach ($termSections as $section) {
                    $termNumber = (int) ($section['number'] ?? 0);
                    $row = $section['rows'][$subjectId] ?? null;

                    $perTerm[$termNumber] = $row;
                    $termScores[$termNumber] = $row['total'] ?? null;
                }

                $availableScores = collect($termScores)
                    ->filter(fn ($score) => $score !== null)
                    ->values();

                $sessionTotal = $availableScores->isEmpty()
                    ? null
                    : round((float) $availableScores->sum(), 2);
                $average = $availableScores->isEmpty()
                    ? null
                    : round((float) $availableScores->average(), 2);

                $matchedRange = $this->resolveGradeRange($average, null, $gradeRanges);

                return [
                    'subject_id' => $subjectId,
                    'subject_name' => $subjectRow['subject_name'] ?? 'Subject',
                    'per_term' => $perTerm,
                    'annual' => [
                        'first' => $termScores[1] ?? null,
                        'second' => $termScores[2] ?? null,
                        'third' => $termScores[3] ?? null,
                        'total' => $sessionTotal,
                        'average' => $average,
                        'grade' => $matchedRange?->grade_label,
                        'remarks' => $matchedRange?->description,
                    ],
                ];
            })
            ->values()
            ->sortBy(fn ($row) => Str::lower($row['subject_name'] ?? ''), SORT_NATURAL)
            ->values();
    }

    private function resolveResultTotalForEntries(Collection $entries): ?float
    {
        if ($entries->isEmpty()) {
            return null;
        }

        $overall = $entries->first(function (Result $result) {
            return $result->assessment_component_id === null && $result->total_score !== null;
        });

        if ($overall && $overall->total_score !== null) {
            return round((float) $overall->total_score, 2);
        }

        $componentTotal = $entries
            ->filter(fn (Result $result) => $result->assessment_component_id !== null)
            ->pluck('total_score')
            ->filter(fn ($value) => $value !== null)
            ->sum();

        $hasComponentScores = $entries->contains(fn (Result $result) => $result->assessment_component_id !== null);

        return $hasComponentScores ? round((float) $componentTotal, 2) : null;
    }

    private function computeSessionOverallStatistics(
        Student $student,
        string $sessionId,
        Collection $terms,
        int $classSize,
        Collection $positionRanges
    ): array {
        $termIds = $terms->pluck('id')->filter()->values();

        $studentRows = Result::query()
            ->where('student_id', $student->id)
            ->where('session_id', $sessionId)
            ->whereIn('term_id', $termIds)
            ->get()
            ->groupBy(fn (Result $result) => $result->subject_id.':'.$result->term_id)
            ->map(fn (Collection $entries) => $this->resolveResultTotalForEntries($entries))
            ->filter(fn ($score) => $score !== null)
            ->values();

        $totalObtained = $studentRows->isEmpty() ? null : round($studentRows->sum(), 2);
        $average = $studentRows->isEmpty() ? null : round($studentRows->average(), 2);
        $totalPossible = $studentRows->isEmpty() ? null : ($studentRows->count() * 100);

        $classRows = Result::query()
            ->where('session_id', $sessionId)
            ->whereIn('term_id', $termIds)
            ->where('school_class_id', $student->school_class_id)
            ->when($student->class_arm_id, fn ($query, $armId) => $query->where('class_arm_id', $armId))
            ->when($student->class_section_id, fn ($query, $sectionId) => $query->where('class_section_id', $sectionId))
            ->get()
            ->groupBy(fn (Result $result) => $result->student_id.':'.$result->subject_id.':'.$result->term_id)
            ->map(fn (Collection $entries) => [
                'student_id' => (string) optional($entries->first())->student_id,
                'score' => $this->resolveResultTotalForEntries($entries),
            ])
            ->filter(fn (array $row) => $row['student_id'] !== '' && $row['score'] !== null)
            ->groupBy('student_id')
            ->map(function (Collection $entries) {
                $scores = $entries->pluck('score')->filter(fn ($score) => $score !== null)->values();

                return $scores->isEmpty()
                    ? null
                    : round($scores->average(), 2);
            })
            ->filter(fn ($score) => $score !== null);

        $classAverage = $classRows->isEmpty()
            ? null
            : round((float) $classRows->average(), 2);

        $position = $average === null
            ? null
            : $this->resolvePositionForScore(
                $average,
                $classRows->map(fn ($score) => (float) $score),
                $positionRanges,
                $classSize
            );

        return [
            'total_obtained' => $totalObtained,
            'total_possible' => $totalPossible,
            'average' => $average,
            'class_average' => $classAverage,
            'position' => $position,
        ];
    }

    private function computeSubjectStatistics(
        Student $student,
        ?string $sessionId,
        ?string $termId,
        Collection $results,
        Collection $positionRanges,
        int $classSize
    ): array {
        if (! $sessionId || ! $termId || ! $student->school_class_id) {
            return [
                'subjects' => collect(),
                'overall_totals' => collect(),
                'class_size' => 0,
            ];
        }

        // Every report for the same class context must use the same subject
        // population when calculating class-wide totals and averages.
        $subjectIds = $this->resolveSubjectIds($student, $sessionId);

        if ($subjectIds->isEmpty()) {
            $subjectIds = $results
                ->pluck('subject_id')
                ->filter()
                ->unique()
                ->values();
        }

        if ($subjectIds->isEmpty()) {
            return [
                'subjects' => collect(),
                'overall_totals' => collect(),
                'class_size' => 0,
            ];
        }

        $rows = Result::query()
            ->select(['subject_id', 'student_id', 'total_score', 'assessment_component_id'])
            ->whereIn('subject_id', $subjectIds)
            ->where('session_id', $sessionId)
            ->where('term_id', $termId)
            ->where('school_class_id', $student->school_class_id)
            ->when($student->class_arm_id, fn ($query, $armId) => $query->where('class_arm_id', $armId))
            ->when($student->class_section_id, fn ($query, $sectionId) => $query->where('class_section_id', $sectionId))
            ->get();

        if ($rows->isEmpty()) {
            return [
                'subjects' => collect(),
                'overall_totals' => collect(),
                'class_size' => 0,
            ];
        }

        $overallTotals = [];

        $subjects = $rows->groupBy('subject_id')->map(function (Collection $subjectEntries) use ($student, &$overallTotals, $positionRanges, $classSize) {
            $totalsByStudent = $subjectEntries
                ->groupBy('student_id')
                ->map(function (Collection $entries) {
                    $overall = $entries->first(function ($row) {
                        return $row->assessment_component_id === null && $row->total_score !== null;
                    });

                    if ($overall) {
                        return (float) $overall->total_score;
                    }

                    return $entries
                        ->filter(fn ($row) => $row->assessment_component_id !== null)
                        ->pluck('total_score')
                        ->filter(fn ($value) => $value !== null)
                        ->sum();
                })
                ->filter(fn ($total) => $total !== null);

            if ($totalsByStudent->isEmpty()) {
                return [
                    'average' => null,
                    'highest' => null,
                    'lowest' => null,
                    'position' => null,
                    'total_possible' => null,
                    'total_obtained_by_student' => null,
                ];
            }

            foreach ($totalsByStudent as $studentId => $total) {
                $overallTotals[$studentId] = ($overallTotals[$studentId] ?? 0) + $total;
            }

            $studentScore = $totalsByStudent->get($student->id);

            $position = $this->resolvePositionForScore(
                $studentScore !== null ? (float) $studentScore : null,
                $totalsByStudent->map(fn ($score) => (float) $score),
                $positionRanges,
                $classSize
            );

            return [
                'average' => round($totalsByStudent->average(), 2),
                'highest' => round($totalsByStudent->max(), 2),
                'lowest' => round($totalsByStudent->min(), 2),
                'position' => $position,
                'total_possible' => $totalsByStudent->max(),
                'total_obtained_by_student' => $studentScore,
            ];
        });

        return [
            'subjects' => $subjects,
            'overall_totals' => collect($overallTotals),
            'class_size' => count($overallTotals),
        ];
    }

    private function computeOverallStatistics(
        Collection $subjectStats,
        Collection $overallTotals,
        Student $student,
        int $existingClassSize,
        Collection $positionRanges,
        int $offeredSubjectCount = 0
    ): array {
        $subjectCount = max(1, $offeredSubjectCount ?: $subjectStats->count());

        $studentTotal = $overallTotals->get($student->id);

        $studentAverages = $overallTotals
            ->map(fn ($total) => (float) $total / $subjectCount);
        $classSize = $existingClassSize > 0 ? $existingClassSize : $overallTotals->count();
        $classAverage = $studentAverages->isEmpty() || $classSize <= 0
            ? null
            : $studentAverages->sum() / $classSize;

        $scoreSource = $overallTotals->map(fn ($total) => (float) $total);
        $studentScore = $studentTotal !== null ? (float) $studentTotal : null;

        if ($positionRanges->isNotEmpty()) {
            $scoreSource = $scoreSource->map(
                fn ($total) => round($total / $subjectCount, 2),
            );
            $studentScore = $studentScore !== null
                ? round($studentScore / $subjectCount, 2)
                : null;
        }

        $position = $this->resolvePositionForScore(
            $studentScore,
            $scoreSource,
            $positionRanges,
            $classSize
        );

        return [
            'total_obtained' => $studentTotal !== null ? (float) $studentTotal : null,
            'total_possible' => $studentTotal !== null ? $subjectCount * 100 : null,
            'average' => ($studentTotal !== null && $subjectCount > 0) ? round($studentTotal / $subjectCount, 2) : null,
            'class_average' => $classAverage !== null ? round($classAverage, 2) : null,
            'position' => $position,
            'class_size' => $classSize ?: $existingClassSize,
        ];
    }

    private function applyHistoricalResultPlacement(
        Student $student,
        ?string $sessionId,
        ?string $termId = null,
    ): void {
        if (! $sessionId) {
            return;
        }

        $placement = Result::query()
            ->where('student_id', $student->id)
            ->where('session_id', $sessionId)
            ->when($termId, fn ($query, $id) => $query->where('term_id', $id))
            ->whereNotNull('school_class_id')
            ->first(['school_class_id', 'class_arm_id', 'class_section_id']);

        if (! $placement) {
            return;
        }

        $student->school_class_id = $placement->school_class_id;
        $student->class_arm_id = $placement->class_arm_id;
        $student->class_section_id = $placement->class_section_id;
        $student->unsetRelation('school_class');
        $student->unsetRelation('class_arm');
        $student->unsetRelation('class_section');
        $student->loadMissing(['school_class', 'class_arm', 'class_section']);
    }

    private function resolveHistoricalClassSize(
        Student $student,
        ?string $sessionId,
        ?string $termId = null,
    ): int {
        if ($sessionId && $student->school_class_id) {
            $historicalSize = Result::query()
                ->where('session_id', $sessionId)
                ->when($termId, fn ($query, $id) => $query->where('term_id', $id))
                ->where('school_class_id', $student->school_class_id)
                ->when($student->class_arm_id, fn ($query, $id) => $query->where('class_arm_id', $id))
                ->when($student->class_section_id, fn ($query, $id) => $query->where('class_section_id', $id))
                ->distinct()
                ->count('student_id');

            if ($historicalSize > 0) {
                return $historicalSize;
            }
        }

        return Student::query()
            ->where('school_id', $student->school_id)
            ->where('school_class_id', $student->school_class_id)
            ->when($student->class_arm_id, fn ($query, $id) => $query->where('class_arm_id', $id))
            ->when($student->class_section_id, fn ($query, $id) => $query->where('class_section_id', $id))
            ->whereNotIn('status', ['inactive', 'Inactive'])
            ->count();
    }

    private function resolveDisplayedTotalObtained(Collection $subjectRows): ?float
    {
        $totals = $subjectRows
            ->pluck('total')
            ->filter(fn ($total) => $total !== null && is_numeric($total));

        return $totals->isEmpty() ? null : round((float) $totals->sum(), 2);
    }

    private function resolveSubjectCount(Student $student, ?string $sessionId): int
    {
        return $this->resolveSubjectIds($student, $sessionId)->count();
    }

    private function resolveSubjectIds(Student $student, ?string $sessionId): Collection
    {
        if (! $student->school_class_id) {
            return collect();
        }

        $baseQuery = SubjectAssignment::query()
            ->where('session_id', $sessionId)
            ->where('school_class_id', $student->school_class_id);

        if ($student->class_arm_id) {
            $armQuery = (clone $baseQuery)
                ->where('class_arm_id', $student->class_arm_id);

            if ($armQuery->exists()) {
                $baseQuery = $armQuery;
            } else {
                $baseQuery->whereNull('class_arm_id');
            }
        } else {
            $baseQuery->whereNull('class_arm_id');
        }

        if ($student->class_section_id) {
            $sectionQuery = (clone $baseQuery)
                ->where('class_section_id', $student->class_section_id);

            if ($sectionQuery->exists()) {
                $baseQuery = $sectionQuery;
            } else {
                $baseQuery->whereNull('class_section_id');
            }
        } else {
            $baseQuery->whereNull('class_section_id');
        }

        return $baseQuery
            ->distinct()
            ->pluck('subject_id')
            ->filter()
            ->values();
    }

    private function resolveGradeRanges(string $schoolId, ?string $sessionId): Collection
    {
        $gradeScale = $this->resolveGradeScale($schoolId, $sessionId);

        if (! $gradeScale) {
            return collect();
        }

        return $gradeScale->grade_ranges->sortByDesc('min_score')->values();
    }

    private function resolveGradeScale(string $schoolId, ?string $sessionId): ?GradingScale
    {
        $defaultQuery = GradingScale::query()
            ->where('school_id', $schoolId)
            ->with([
                'grade_ranges' => fn ($query) => $query->orderByDesc('min_score'),
                'position_ranges' => fn ($query) => $query->orderBy('position'),
            ]);

        $gradeScale = null;

        if ($sessionId) {
            $gradeScale = (clone $defaultQuery)
                ->where('session_id', $sessionId)
                ->first();
        }

        if (! $gradeScale) {
            $gradeScale = (clone $defaultQuery)
                ->whereNull('session_id')
                ->first();
        }

        return $gradeScale;
    }

    private function resolveGradeRange(?float $score, ?string $gradeLabel, Collection $gradeRanges): ?GradeRange
    {
        if ($gradeLabel) {
            $normalized = Str::lower(trim($gradeLabel));
            $byLabel = $gradeRanges->first(function (GradeRange $range) use ($normalized) {
                return Str::lower(trim((string) $range->grade_label)) === $normalized;
            });

            if ($byLabel) {
                return $byLabel;
            }
        }

        if ($score === null) {
            return null;
        }

        return $gradeRanges->first(function (GradeRange $range) use ($score) {
            return $score >= $range->min_score && $score <= $range->max_score;
        });
    }

    private function resolveGradeLabel(?float $score, ?string $existing, Collection $gradeRanges): ?string
    {
        if ($existing) {
            return $existing;
        }

        $match = $this->resolveGradeRange($score, null, $gradeRanges);

        return $match?->grade_label ?? null;
    }

    private function resolvePositionForScore(
        ?float $score,
        Collection $scoresByStudent,
        Collection $positionRanges,
        ?int $maxPosition = null
    ): ?int {
        if ($score === null) {
            return null;
        }

        $position = null;

        if ($positionRanges->isEmpty()) {
            $higherCount = $scoresByStudent->filter(fn ($value) => $value > $score)->count();
            $position = $higherCount + 1;
        } else {
            $matched = $positionRanges->first(function (PositionRange $range) use ($score) {
                return $score >= $range->min_score && $score <= $range->max_score;
            });

            if ($matched) {
                $position = (int) $matched->position;
            } else {
                $unassigned = $scoresByStudent->filter(function ($value) use ($positionRanges) {
                    return ! $this->scoreInPositionRanges((float) $value, $positionRanges);
                });

                if ($unassigned->isEmpty()) {
                    $position = null;
                } else {
                    $higherCount = $unassigned->filter(fn ($value) => $value > $score)->count();
                    $offset = (int) ($positionRanges->max('position') ?? 0);
                    $position = $offset + $higherCount + 1;
                }
            }
        }

        if ($position === null) {
            return null;
        }

        $resolvedMax = $maxPosition !== null && $maxPosition > 0
            ? $maxPosition
            : $scoresByStudent->count();
        if ($resolvedMax > 0 && $position > $resolvedMax) {
            return $resolvedMax;
        }

        return $position;
    }

    private function scoreInPositionRanges(float $score, Collection $positionRanges): bool
    {
        return $positionRanges->contains(function (PositionRange $range) use ($score) {
            return $score >= $range->min_score && $score <= $range->max_score;
        });
    }

    private function resolveResultPageSettings(?School $school): array
    {
        return [
            'show_grade' => $school?->result_show_grade ?? true,
            'show_position' => $school?->result_show_position ?? true,
            'show_class_average' => $school?->result_show_class_average ?? true,
            'show_lowest' => $school?->result_show_lowest ?? true,
            'show_highest' => $school?->result_show_highest ?? true,
            'show_remarks' => $school?->result_show_remarks ?? true,
            'hide_student_identity' => $school?->result_hide_student_identity ?? false,
            'allow_shared_pin_access' => $school?->result_allow_shared_pin_access ?? false,
            'enable_session_result_print' => $school?->result_enable_session_print ?? false,
            'collapse_session_ca' => $school?->result_collapse_session_ca ?? false,
            'comment_mode' => $school?->result_comment_mode ?? 'manual',
            'print_text_percent' => (int) ($school?->result_print_text_percent ?? 100),
            'print_spacing_percent' => (int) ($school?->result_print_spacing_percent ?? 100),
            'signatory_title' => $school?->result_signatory_title ?? 'principal',
        ];
    }

    private function resolveNextTerm(Term $term): ?Term
    {
        $currentTermBoundary = $term->end_date ?? $term->start_date;

        return Term::query()
            ->where('school_id', $term->school_id)
            ->whereKeyNot($term->getKey())
            ->when(
                $currentTermBoundary,
                fn ($query) => $query->where('start_date', '>', $currentTermBoundary)
            )
            ->orderBy('start_date')
            ->first();
    }

    private function resolveClassTeacher(Student $student, ?string $sessionId, ?string $termId): ?ClassTeacher
    {
        return ClassTeacher::query()
            ->when($student->school_class_id, fn ($query, $classId) => $query->where('school_class_id', $classId))
            ->when($student->class_arm_id, fn ($query) => $query->where('class_arm_id', $student->class_arm_id))
            ->when($student->class_section_id, fn ($query) => $query->where('class_section_id', $student->class_section_id))
            ->when($sessionId, fn ($query) => $query->where('session_id', $sessionId))
            ->whereHas('school_class', fn ($query) => $query->where('school_id', $student->school_id))
            ->with('staff:id,full_name')
            ->orderByDesc('created_at')
            ->first();
    }

    private function resolveMediaUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        if (Str::startsWith($path, ['http://', 'https://', 'data:'])) {
            return $path;
        }

        $trimmed = ltrim($path, '/');

        if (Str::startsWith($trimmed, 'storage/')) {
            return asset($trimmed);
        }

        return asset('storage/'.$trimmed);
    }
}
