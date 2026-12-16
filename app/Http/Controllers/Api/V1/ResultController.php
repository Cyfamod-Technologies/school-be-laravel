<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AssessmentComponent;
use App\Models\Result;
use App\Models\Session;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Term;
use App\Services\Teachers\TeacherAccessService;
use App\Services\StudentSessionPlacementResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * @OA\Tag(
 *     name="school-v1.9",
 *     description="v1.9 – Results, Components, Grading & Skills"
 * )
 */
class ResultController extends Controller
{
    public function __construct(
        private TeacherAccessService $teacherAccess,
        private StudentSessionPlacementResolver $placementResolver,
    ) {}

    public function assignedSubjects(Request $request)
    {
        $this->ensurePermission($request, ['results.enter', 'results.view']);
        $school = $request->user()->school;
        abort_unless($school, 422, 'Authenticated user is not associated with any school.');
        $validated = $request->validate([
            'session_id' => ['required', 'uuid'],
            'school_class_id' => ['required', 'uuid'],
            'class_arm_id' => ['nullable', 'uuid'],
            'class_section_id' => ['nullable', 'uuid'],
        ]);
        $ids = app(\App\Services\ResultSubjectAssignments::class)->ids(
            $school->id, $validated['session_id'], $validated['school_class_id'],
            $validated['class_arm_id'] ?? null, $validated['class_section_id'] ?? null,
        );

        return response()->json(['data' => $ids]);
    }

    /**
     * @OA\Get(
     *     path="/api/v1/results",
     *     tags={"school-v1.9"},
     *     summary="List results",
     *     description="Paginated results with filters for student, subject, session, term, class/arm/section, and score ranges.",
     *     @OA\Parameter(name="student_id", in="query", required=false, @OA\Schema(type="string", format="uuid")),
     *     @OA\Parameter(name="subject_id", in="query", required=false, @OA\Schema(type="string", format="uuid")),
     *     @OA\Parameter(name="session_id", in="query", required=false, @OA\Schema(type="string", format="uuid")),
     *     @OA\Parameter(name="term_id", in="query", required=false, @OA\Schema(type="string", format="uuid")),
     *     @OA\Parameter(name="assessment_component_id", in="query", required=false, @OA\Schema(type="string", format="uuid")),
     *     @OA\Parameter(name="school_class_id", in="query", required=false, @OA\Schema(type="string", format="uuid")),
     *     @OA\Parameter(name="class_arm_id", in="query", required=false, @OA\Schema(type="string", format="uuid")),
     *     @OA\Parameter(name="class_section_id", in="query", required=false, @OA\Schema(type="string", format="uuid")),
     *     @OA\Parameter(name="min_score", in="query", required=false, @OA\Schema(type="number")),
     *     @OA\Parameter(name="max_score", in="query", required=false, @OA\Schema(type="number")),
     *     @OA\Response(response=200, description="Results returned"),
     *     @OA\Response(response=401, description="Unauthenticated")
     * )
     */
    public function index(Request $request)
    {
        $this->ensurePermission($request, 'results.view');

        $school = optional($request->user())->school;

        if (! $school) {
            return response()->json([
                'message' => 'Authenticated user is not associated with any school.',
            ], 422);
        }

        $perPage = max((int) $request->input('per_page', 50), 1);

        $query = Result::query()
            ->with([
                'student:id,first_name,last_name,middle_name,admission_no,school_class_id,class_arm_id,current_session_id,current_term_id',
                'student.school_class:id,name',
                'student.class_arm:id,name',
                'subject:id,name,code',
                'session:id,name',
                'term:id,name,session_id',
                'assessment_component:id,name,label,order,weight',
            ])
            ->whereHas('student', function (Builder $builder) use ($school) {
                $builder->where('school_id', $school->id);
            });

        if ($request->filled('student_id')) {
            $query->where('student_id', $request->input('student_id'));
        }

        if ($request->filled('subject_id')) {
            $query->where('subject_id', $request->input('subject_id'));
        }

        if ($request->filled('session_id')) {
            $query->where('session_id', $request->input('session_id'));
        }

        if ($request->filled('term_id')) {
            $query->where('term_id', $request->input('term_id'));
        }

        if ($request->filled('assessment_component_id')) {
            $componentId = $request->input('assessment_component_id');
            if ($componentId === 'none' || $componentId === 'null') {
                $query->whereNull('assessment_component_id');
            } else {
                $query->where('assessment_component_id', $componentId);
            }
        }

        if ($request->filled('school_class_id')) {
            $query->where('school_class_id', $request->input('school_class_id'));
        }

        if ($request->filled('class_arm_id')) {
            $query->where('class_arm_id', $request->input('class_arm_id'));
        }

        if ($request->filled('class_section_id')) {
            $query->where('class_section_id', $request->input('class_section_id'));
        }

        if ($request->filled('min_score')) {
            $query->where('total_score', '>=', (float) $request->input('min_score'));
        }

        if ($request->filled('max_score')) {
            $query->where('total_score', '<=', (float) $request->input('max_score'));
        }

        $query->orderByDesc('updated_at');

        $scope = $this->teacherAccess->forUser($request->user());
        $scope->restrictResultQuery($query);

        $results = $query->paginate($perPage)->withQueryString();

        return response()->json($results);
    }

    /**
     * @OA\Post(
     *     path="/api/v1/results/batch",
     *     tags={"school-v1.9"},
     *     summary="Batch upsert results",
     *     description="Creates or updates multiple result records for students and subjects.",
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"entries"},
     *             @OA\Property(property="session_id", type="string", format="uuid"),
     *             @OA\Property(property="term_id", type="string", format="uuid"),
     *             @OA\Property(property="assessment_component_id", type="string", format="uuid"),
     *             @OA\Property(property="entries", type="array",
     *                 @OA\Items(
     *                     required={"student_id","subject_id","score"},
     *                     @OA\Property(property="student_id", type="string", format="uuid"),
     *                     @OA\Property(property="subject_id", type="string", format="uuid"),
     *                     @OA\Property(property="score", type="number", nullable=true, description="Null clears the recorded score.", example=75),
     *                     @OA\Property(property="remarks", type="string"),
     *                     @OA\Property(property="assessment_component_id", type="string", format="uuid"),
     *                     @OA\Property(property="session_id", type="string", format="uuid"),
     *                     @OA\Property(property="term_id", type="string", format="uuid")
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(response=200, description="Results processed"),
     *     @OA\Response(response=422, description="Validation error")
     * )
     */
    public function batchUpsert(Request $request)
    {
        $this->ensurePermission($request, 'results.enter');

        $school = optional($request->user())->school;

        if (! $school) {
            return response()->json([
                'message' => 'Authenticated user is not associated with any school.',
            ], 422);
        }

        $validated = $request->validate([
            'session_id' => ['nullable', 'uuid'],
            'term_id' => ['nullable', 'uuid'],
            'assessment_component_id' => ['nullable', 'uuid'],
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.student_id' => ['required', 'uuid'],
            'entries.*.subject_id' => ['required', 'uuid'],
            'entries.*.score' => ['present', 'nullable', 'numeric', 'between:0,100'],
            'entries.*.remarks' => ['nullable', 'string', 'max:1000'],
            'entries.*.assessment_component_id' => ['nullable', 'uuid'],
            'entries.*.session_id' => ['nullable', 'uuid'],
            'entries.*.term_id' => ['nullable', 'uuid'],
        ]);

        $defaultSessionId = $validated['session_id'] ?? $school->current_session_id;
        $defaultTermId = $validated['term_id'] ?? $school->current_term_id;
        $defaultComponentId = $validated['assessment_component_id'] ?? null;

        $entries = collect($validated['entries']);

        $studentIds = $entries->pluck('student_id')->unique()->values();
        $subjectIds = $entries->pluck('subject_id')->unique()->values();
        $sessionIds = $entries->pluck('session_id')->filter()->values();
        $termIds = $entries->pluck('term_id')->filter()->values();
        $componentIds = $entries->pluck('assessment_component_id')->filter()->values();

        if ($defaultSessionId) {
            $sessionIds->push($defaultSessionId);
        }

        if ($defaultTermId) {
            $termIds->push($defaultTermId);
        }

        if ($defaultComponentId) {
            $componentIds->push($defaultComponentId);
        }

        $sessions = $sessionIds->isEmpty()
            ? collect()
            : Session::query()
                ->where('school_id', $school->id)
                ->whereIn('id', $sessionIds->unique())
                ->get()
                ->keyBy('id');

        $terms = $termIds->isEmpty()
            ? collect()
            : Term::query()
                ->where('school_id', $school->id)
                ->whereIn('id', $termIds->unique())
                ->get()
                ->keyBy('id');

        $students = Student::query()
            ->where('school_id', $school->id)
            ->whereIn('id', $studentIds)
            ->get()
            ->keyBy('id');

        if ($students->count() !== $studentIds->count()) {
            $missing = $studentIds->diff($students->keys());
            throw ValidationException::withMessages([
                'entries' => ['One or more students were not found for this school: ' . $missing->implode(', ')],
            ]);
        }

        $subjects = Subject::query()
            ->where('school_id', $school->id)
            ->whereIn('id', $subjectIds)
            ->get()
            ->keyBy('id');

        if ($subjects->count() !== $subjectIds->count()) {
            $missing = $subjectIds->diff($subjects->keys());
            throw ValidationException::withMessages([
                'entries' => ['One or more subjects were not found for this school: ' . $missing->implode(', ')],
            ]);
        }

        $components = $componentIds->isEmpty()
            ? collect()
            : AssessmentComponent::query()
                ->where('school_id', $school->id)
                ->whereIn('id', $componentIds->unique())
                ->with(['subjects' => function ($query) {
                    $query->select('subjects.id', 'subjects.name', 'subjects.code');
                }])
                ->get()
                ->keyBy('id');

        if ($componentIds->isNotEmpty() && $components->count() !== $componentIds->unique()->count()) {
            $missing = $componentIds->unique()->diff($components->keys());
            throw ValidationException::withMessages([
                'assessment_component_id' => ['One or more assessment components were not found for this school: ' . $missing->implode(', ')],
            ]);
        }

        $scope = $this->teacherAccess->forUser($request->user());

        if ($scope->isTeacher()) {
            foreach ($entries as $entry) {
                $student = $students->get($entry['student_id']);
                $entrySession = $entry['session_id'] ?? $defaultSessionId ?? $student->current_session_id;
                $entryTerm = $entry['term_id'] ?? $defaultTermId ?? $student->current_term_id;
                $entryComponentId = $entry['assessment_component_id'] ?? $defaultComponentId;

                if (! $scope->allowsStudentSubject($student, $entry['subject_id'], $entrySession, $entryTerm, $entryComponentId)) {
                    abort(403, 'You are not allowed to record results for one or more students or subjects.');
                }
            }
        }

        $created = 0;
        $updated = 0;
        $savedResults = collect();
        $placementCache = [];

        DB::transaction(function () use (
            $entries,
            $defaultSessionId,
            $defaultTermId,
            $defaultComponentId,
            $sessions,
            $terms,
            $students,
            $subjects,
            $components,
            $school,
            &$created,
            &$updated,
            &$savedResults,
            &$placementCache,
        ) {
            $assignmentCache = [];
            foreach ($entries as $entry) {
                $student = $students->get($entry['student_id']);
                $subject = $subjects->get($entry['subject_id']);

                $entrySessionId = $entry['session_id'] ?? $defaultSessionId;
                $entryTermId = $entry['term_id'] ?? $defaultTermId;
                $entryComponentId = $entry['assessment_component_id'] ?? $defaultComponentId;

                $term = $entryTermId ? $terms->get($entryTermId) : null;

                if ($term === null && $entryTermId !== null) {
                    throw ValidationException::withMessages([
                        'entries' => ["Selected term {$entryTermId} is not available for this school."],
                    ]);
                }

                if (! $entrySessionId && $term) {
                    $entrySessionId = $term->session_id;
                }

                if (! $entrySessionId) {
                    throw ValidationException::withMessages([
                        'entries' => ['Session is required for each score entry.'],
                    ]);
                }

                $session = $sessions->get($entrySessionId);
                if (! $session) {
                    $session = Session::query()
                        ->where('school_id', $school->id)
                        ->where('id', $entrySessionId)
                        ->first();

                    if (! $session) {
                        throw ValidationException::withMessages([
                            'entries' => ["Selected session {$entrySessionId} is not available for this school."],
                        ]);
                    }

                    $sessions->put($session->id, $session);
                }

                if ($term && $term->session_id !== $session->id) {
                    throw ValidationException::withMessages([
                        'entries' => ['The selected term does not belong to the specified session.'],
                    ]);
                }

                if ($entryComponentId) {
                    $component = $components->get($entryComponentId);

                    if (! $component) {
                        throw ValidationException::withMessages([
                            'entries' => ["Assessment component {$entryComponentId} is not available for this school."],
                        ]);
                    }

                    $componentSubjectIds = $component->subjects->pluck('id')->map(fn ($id) => (string) $id);
                    if ($componentSubjectIds->isNotEmpty() && ! $componentSubjectIds->contains($subject->id)) {
                        throw ValidationException::withMessages([
                            'entries' => ['The selected assessment component is not attached to the chosen subject.'],
                        ]);
                    }
                }

                if (! $entryTermId) {
                    throw ValidationException::withMessages([
                        'entries' => ['Term is required for each score entry.'],
                    ]);
                }

                $query = Result::query()
                    ->where('student_id', $student->id)
                    ->where('subject_id', $subject->id)
                    ->where('session_id', $entrySessionId)
                    ->where('term_id', $entryTermId);

                if ($entryComponentId) {
                    $query->where('assessment_component_id', $entryComponentId);
                } else {
                    $query->whereNull('assessment_component_id');
                }

                /** @var Result|null $result */
                $result = $query->first();

                // An explicitly cleared score removes only this assessment entry.
                if ($entry['score'] === null) {
                    $query->delete();
                    continue;
                }

                $placementKey = $student->id.':'.$entrySessionId;
                $placement = $placementCache[$placementKey]
                    ??= $this->placementResolver->resolve($student, $entrySessionId);

                $assignmentKey = implode('|', [$entrySessionId, $placement['school_class_id'], $placement['class_arm_id'], $placement['class_section_id']]);
                $allowedSubjectIds = $assignmentCache[$assignmentKey] ??= app(\App\Services\ResultSubjectAssignments::class)->ids(
                    $school->id, $entrySessionId, $placement['school_class_id'],
                    $placement['class_arm_id'], $placement['class_section_id'],
                );
                if (! $allowedSubjectIds->contains($subject->id)) {
                    throw ValidationException::withMessages([
                        'entries' => ['The selected subject is not assigned to this student’s class/arm for the selected session. Assign the subject before entering scores.'],
                    ]);
                }

                $payload = [
                    'total_score' => $entry['score'],
                    'remarks' => array_key_exists('remarks', $entry) && $entry['remarks'] !== '' ? $entry['remarks'] : null,
                    'school_class_id' => $placement['school_class_id'],
                    'class_arm_id' => $placement['class_arm_id'],
                    'class_section_id' => $placement['class_section_id'],
                ];

                if ($result) {
                    $result->fill($payload);
                    if ($result->isDirty()) {
                        $result->save();
                        $updated++;
                    }
                } else {
                    $result = Result::create([
                        'id' => (string) Str::uuid(),
                        'student_id' => $student->id,
                        'subject_id' => $subject->id,
                        'session_id' => $entrySessionId,
                        'term_id' => $entryTermId,
                        'assessment_component_id' => $entryComponentId,
                    ] + $payload);
                    $created++;
                }

                $savedResults->push(
                    $result->fresh([
                        'student:id,first_name,last_name,middle_name,admission_no,school_class_id,class_arm_id',
                        'student.school_class:id,name',
                        'student.class_arm:id,name',
                        'subject:id,name,code',
                        'session:id,name',
                        'term:id,name',
                        'assessment_component:id,name,label,order,weight',
                    ])
                );
            }
        });

        return response()->json([
            'message' => 'Scores saved successfully.',
            'meta' => [
                'created' => $created,
                'updated' => $updated,
                'total' => $savedResults->count(),
            ],
            'data' => $savedResults,
        ]);
    }
}
