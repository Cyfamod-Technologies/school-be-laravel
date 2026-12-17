<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ClassArm;
use App\Models\SchoolClass;
use App\Models\Session;
use App\Models\Subject;
use App\Models\SubjectAssignment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @OA\Tag(
 *     name="school-v1.7",
 *     description="v1.7 – Subject & Teacher Assignments"
 * )
 */
class SubjectAssignmentController extends Controller
{
    /**
     * @OA\Get(
     *     path="/api/v1/settings/subject-assignments",
     *     tags={"school-v1.7"},
     *     summary="List subject-to-class assignments",
     *     description="Paginated list filtered by subject, class, arm, section, or search.",
     *
     *     @OA\Parameter(name="subject_id", in="query", required=false, @OA\Schema(type="string", format="uuid")),
     *     @OA\Parameter(name="school_class_id", in="query", required=false, @OA\Schema(type="string", format="uuid")),
     *     @OA\Parameter(name="class_arm_id", in="query", required=false, @OA\Schema(type="string", format="uuid")),
     *     @OA\Parameter(name="class_section_id", in="query", required=false, @OA\Schema(type="string", format="uuid")),
     *     @OA\Parameter(name="search", in="query", required=false, description="Search subject name/code", @OA\Schema(type="string")),
     *     @OA\Parameter(name="per_page", in="query", required=false, @OA\Schema(type="integer", minimum=1)),
     *
     *     @OA\Response(response=200, description="Assignments returned"),
     *     @OA\Response(response=401, description="Unauthenticated")
     * )
     */
    public function index(Request $request)
    {
        $this->ensurePermission($request, ['subject.assignments.view', 'subject.assignments.class']);
        $school = $request->user()->school;

        if (! $school) {
            return response()->json([
                'message' => 'Authenticated user is not associated with any school.',
            ], 422);
        }

        $sessionId = $request->input('session_id', $school->current_session_id);
        if (! $sessionId || ! Session::query()->whereKey($sessionId)->where('school_id', $school->id)->exists()) {
            return response()->json([
                'message' => 'Select a valid academic session for this school.',
            ], 422);
        }

        $perPage = max((int) $request->input('per_page', 15), 1);
        $sortBy = $request->input('sortBy', 'created_at');
        $sortDirection = strtolower($request->input('sortDirection', 'desc')) === 'asc' ? 'asc' : 'desc';
        $allowedSorts = ['created_at', 'updated_at'];
        if (! in_array($sortBy, $allowedSorts, true)) {
            $sortBy = 'created_at';
        }

        $query = SubjectAssignment::query()
            ->with([
                'subject:id,name,code,school_id',
                'session:id,name,school_id',
                'school_class:id,name,slug,school_id',
                'class_arm:id,name,school_class_id',
            ])
            ->where('session_id', $sessionId)
            ->whereHas('subject', fn (Builder $builder) => $builder->where('school_id', $school->id));

        if ($request->filled('subject_id')) {
            $query->where('subject_id', $request->input('subject_id'));
        }

        if ($request->filled('school_class_id')) {
            $query->where('school_class_id', $request->input('school_class_id'));
        }

        if ($request->filled('class_arm_id')) {
            $query->where('class_arm_id', $request->input('class_arm_id'));
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->whereHas('subject', function (Builder $builder) use ($search) {
                $builder->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }

        $assignments = $query->orderBy($sortBy, $sortDirection)
            ->paginate($perPage)
            ->withQueryString();

        return response()->json($assignments);
    }

    /**
     * @OA\Post(
     *     path="/api/v1/settings/subject-assignments",
     *     tags={"school-v1.7"},
     *     summary="Create subject-to-class assignment",
     *
     *     @OA\RequestBody(
     *         required=true,
     *
     *         @OA\JsonContent(
     *             required={"school_class_id"},
     *
     *             @OA\Property(property="subject_id", type="string", format="uuid"),
     *             @OA\Property(
     *                 property="subject_ids",
     *                 type="array",
     *
     *                 @OA\Items(type="string", format="uuid")
     *             ),
     *
     *             @OA\Property(property="school_class_id", type="string", format="uuid"),
     *             @OA\Property(property="class_arm_id", type="string", format="uuid"),
     *             @OA\Property(property="class_section_id", type="string", format="uuid", nullable=true)
     *         )
     *     ),
     *
     *     @OA\Response(response=201, description="Assignment created"),
     *     @OA\Response(response=422, description="Validation error or duplicate assignment")
     * )
     */
    public function store(Request $request)
    {
        $this->ensurePermission($request, ['subject.assignments.create', 'subject.assignments.class']);
        $school = $request->user()->school;

        if (! $school) {
            return response()->json([
                'message' => 'Authenticated user is not associated with any school.',
            ], 422);
        }

        $validated = $request->validate([
            'subject_id' => ['nullable', 'uuid', 'required_without:subject_ids'],
            'subject_ids' => ['nullable', 'array', 'min:1', 'required_without:subject_id'],
            'subject_ids.*' => ['uuid', 'distinct'],
            'school_class_id' => ['required', 'uuid'],
            'class_arm_id' => ['nullable', 'uuid'],
            'session_id' => ['nullable', 'uuid'],
        ]);

        $sessionId = $school->current_session_id;
        if (! $sessionId) {
            return response()->json([
                'message' => 'The school must set a current session before subjects can be assigned.',
            ], 422);
        }
        if (isset($validated['session_id']) && (string) $validated['session_id'] !== (string) $sessionId) {
            return response()->json([
                'message' => 'Subject assignments can only be changed for the current session.',
            ], 422);
        }

        $subjectIds = collect($validated['subject_ids'] ?? [$validated['subject_id'] ?? null])
            ->filter()
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values();

        [$class, $classArm] = $this->resolveClassContext(
            $school->id,
            $validated['school_class_id'],
            $validated['class_arm_id'] ?? null
        );

        $subjectsById = $subjectIds->mapWithKeys(
            fn (string $subjectId) => [$subjectId => $this->resolveSubject($school->id, $subjectId)]
        );

        $createdAssignmentIds = [];
        $skippedSubjectIds = [];

        DB::transaction(function () use ($subjectIds, $subjectsById, $class, $classArm, $sessionId, &$createdAssignmentIds, &$skippedSubjectIds): void {
            foreach ($subjectIds as $subjectId) {
                /** @var \App\Models\Subject $subject */
                $subject = $subjectsById->get($subjectId);

                if ($this->assignmentExists($subject->id, $sessionId, $class->id, $classArm?->id)) {
                    $skippedSubjectIds[] = $subject->id;

                    continue;
                }

                $assignment = SubjectAssignment::create([
                    'id' => (string) Str::uuid(),
                    'subject_id' => $subject->id,
                    'session_id' => $sessionId,
                    'school_class_id' => $class->id,
                    'class_arm_id' => $classArm?->id,
                    'class_section_id' => null,
                ]);

                $createdAssignmentIds[] = $assignment->id;
            }
        });

        if (count($createdAssignmentIds) === 0) {
            return response()->json([
                'message' => 'All selected subjects are already assigned to the selected class context.',
                'created_count' => 0,
                'skipped_count' => count($skippedSubjectIds),
                'skipped_subject_ids' => $skippedSubjectIds,
            ], 422);
        }

        $createdAssignments = SubjectAssignment::query()
            ->with([
                'subject:id,name,code',
                'session:id,name',
                'school_class:id,name',
                'class_arm:id,name',
            ])
            ->whereIn('id', $createdAssignmentIds)
            ->get()
            ->sortBy(fn (SubjectAssignment $assignment) => array_search($assignment->id, $createdAssignmentIds, true))
            ->values();

        if ($subjectIds->count() === 1 && count($skippedSubjectIds) === 0) {
            return response()->json([
                'message' => 'Subject assigned successfully.',
                'data' => $createdAssignments->first(),
            ], 201);
        }

        return response()->json([
            'message' => count($createdAssignmentIds) === 1
                ? 'Assigned 1 subject successfully.'
                : 'Assigned '.count($createdAssignmentIds).' subjects successfully.',
            'data' => $createdAssignments,
            'created_count' => count($createdAssignmentIds),
            'skipped_count' => count($skippedSubjectIds),
            'skipped_subject_ids' => $skippedSubjectIds,
        ], 201);
    }

    public function show(Request $request, SubjectAssignment $assignment)
    {
        $this->authorizeAssignment($request, $assignment);

        return response()->json([
            'id' => $assignment->id,
            'subject_id' => $assignment->subject_id,
            'session_id' => $assignment->session_id,
            'school_class_id' => $assignment->school_class_id,
            'class_arm_id' => $assignment->class_arm_id,
            'class_section_id' => null,
            'subject' => optional($assignment->subject)->only(['id', 'name', 'code']),
            'session' => optional($assignment->session)->only(['id', 'name']),
            'school_class' => optional($assignment->school_class)->only(['id', 'name']),
            'class_arm' => optional($assignment->class_arm)->only(['id', 'name']),
            'class_section' => null,
        ]);
    }

    public function group(Request $request, SubjectAssignment $assignment)
    {
        $this->ensurePermission($request, ['subject.assignments.view', 'subject.assignments.class']);
        $this->authorizeAssignment($request, $assignment);
        abort_unless($assignment->school_class?->school_id === $request->user()->school?->id, 404);

        return response()->json(['data' => $this->assignmentGroupQuery($assignment)
            ->with(['subject:id,name,code', 'session:id,name', 'school_class:id,name', 'class_arm:id,name'])
            ->get()]);
    }

    public function syncGroup(Request $request, SubjectAssignment $assignment)
    {
        $this->ensurePermission($request, ['subject.assignments.update', 'subject.assignments.class']);
        $this->authorizeAssignment($request, $assignment);
        $school = $request->user()->school;
        abort_unless($assignment->school_class?->school_id === $school?->id, 404);
        $validated = $request->validate([
            'subject_ids' => ['present', 'array'],
            'subject_ids.*' => ['required', 'uuid', 'distinct'],
            'session_id' => ['sometimes', 'required', 'uuid'],
        ]);
        if (! $school?->current_session_id || (string) $assignment->session_id !== (string) $school->current_session_id
            || (isset($validated['session_id']) && $validated['session_id'] !== $assignment->session_id)) {
            return response()->json(['message' => 'Historical subject assignments are read-only. Reload the current session before editing.'], 422);
        }

        // Validate the whole selection before removing anything.
        $subjectIds = collect($validated['subject_ids']);
        foreach ($subjectIds as $subjectId) {
            $this->resolveSubject($school->id, $subjectId);
        }

        $counts = DB::transaction(function () use ($request, $assignment, $subjectIds) {
            $seed = SubjectAssignment::whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $existing = $this->assignmentGroupQuery($seed)->lockForUpdate()->get();
            $added = $subjectIds->diff($existing->pluck('subject_id'));
            $removed = $existing->whereNotIn('subject_id', $subjectIds)->pluck('id');
            if ($added->isNotEmpty()) {
                $this->ensurePermission($request, ['subject.assignments.create', 'subject.assignments.class']);
            }
            if ($removed->isNotEmpty()) {
                $this->ensurePermission($request, ['subject.assignments.delete', 'subject.assignments.class']);
                SubjectAssignment::whereIn('id', $removed)->delete();
            }
            foreach ($added as $subjectId) {
                SubjectAssignment::create([
                    'id' => (string) Str::uuid(), 'subject_id' => $subjectId,
                    'session_id' => $seed->session_id, 'school_class_id' => $seed->school_class_id,
                    'class_arm_id' => $seed->class_arm_id, 'class_section_id' => $seed->class_section_id,
                ]);
            }

            return ['created' => $added->count(), 'removed' => $removed->count()];
        });

        return response()->json([
            'message' => 'Class subject assignments updated successfully.',
            'meta' => $counts,
            'data' => $this->assignmentGroupQuery($assignment)->with('subject:id,name,code')->get(),
        ]);
    }

    private function assignmentGroupQuery(SubjectAssignment $assignment): Builder
    {
        return SubjectAssignment::query()->where('session_id', $assignment->session_id)
            ->where('school_class_id', $assignment->school_class_id)
            ->where('class_arm_id', $assignment->class_arm_id)
            ->where('class_section_id', $assignment->class_section_id);
    }

    /**
     * @OA\Put(
     *     path="/api/v1/settings/subject-assignments/{id}",
     *     tags={"school-v1.7"},
     *     summary="Update subject-to-class assignment",
     *
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         required=true,
     *         description="Assignment ID",
     *
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *
     *     @OA\RequestBody(
     *         required=false,
     *
     *         @OA\JsonContent(
     *
     *             @OA\Property(property="subject_id", type="string", format="uuid"),
     *             @OA\Property(property="school_class_id", type="string", format="uuid"),
     *             @OA\Property(property="class_arm_id", type="string", format="uuid"),
     *             @OA\Property(property="class_section_id", type="string", format="uuid", nullable=true)
     *         )
     *     ),
     *
     *     @OA\Response(response=200, description="Assignment updated"),
     *     @OA\Response(response=404, description="Not found"),
     *     @OA\Response(response=422, description="Validation error or duplicate assignment")
     * )
     */
    public function update(Request $request, SubjectAssignment $assignment)
    {
        $this->ensurePermission($request, ['subject.assignments.update', 'subject.assignments.class']);
        $this->authorizeAssignment($request, $assignment);

        $validated = $request->validate([
            'subject_id' => ['sometimes', 'required', 'uuid'],
            'school_class_id' => ['sometimes', 'required', 'uuid'],
            'class_arm_id' => ['sometimes', 'nullable', 'uuid'],
        ]);

        $subjectId = $validated['subject_id'] ?? $assignment->subject_id;
        $classId = $validated['school_class_id'] ?? $assignment->school_class_id;
        $classArmId = array_key_exists('class_arm_id', $validated)
            ? $validated['class_arm_id']
            : $assignment->class_arm_id;

        $school = $request->user()->school;

        if (! $school) {
            return response()->json([
                'message' => 'Authenticated user is not associated with any school.',
            ], 422);
        }

        if (! $school->current_session_id || (string) $assignment->session_id !== (string) $school->current_session_id) {
            return response()->json([
                'message' => 'Historical subject assignments are read-only. Switch to the current session to make changes.',
            ], 422);
        }

        [$subject, $class, $classArm] = $this->resolveAssignmentEntities(
            $school->id,
            $subjectId,
            $classId,
            $classArmId
        );

        if ($this->assignmentExists($subject->id, $assignment->session_id, $class->id, $classArm?->id, $assignment->id)) {
            return response()->json([
                'message' => 'Subject is already assigned to the selected class context.',
            ], 422);
        }

        $assignment->fill([
            'subject_id' => $subject->id,
            'school_class_id' => $class->id,
            'class_arm_id' => $classArm?->id,
            'class_section_id' => null,
        ]);

        if ($assignment->isDirty()) {
            $assignment->save();
        }

        return response()->json([
            'message' => 'Subject assignment updated successfully.',
            'data' => $assignment->fresh()->load([
                'subject:id,name,code',
                'session:id,name',
                'school_class:id,name',
                'class_arm:id,name',
            ]),
        ]);
    }

    /**
     * @OA\Delete(
     *     path="/api/v1/settings/subject-assignments/{id}",
     *     tags={"school-v1.7"},
     *     summary="Delete subject-to-class assignment",
     *
     *     @OA\Parameter(
     *         name="id",
     *         in="path",
     *         required=true,
     *         description="Assignment ID",
     *
     *         @OA\Schema(type="string", format="uuid")
     *     ),
     *
     *     @OA\Response(response=200, description="Assignment deleted"),
     *     @OA\Response(response=404, description="Not found")
     * )
     */
    public function destroy(Request $request, SubjectAssignment $assignment)
    {
        $this->ensurePermission($request, ['subject.assignments.delete', 'subject.assignments.class']);
        $this->authorizeAssignment($request, $assignment);
        $school = $request->user()->school;
        if (! $school?->current_session_id || (string) $assignment->session_id !== (string) $school->current_session_id) {
            return response()->json([
                'message' => 'Historical subject assignments are read-only. Switch to the current session to make changes.',
            ], 422);
        }
        $assignment->delete();

        return response()->json([
            'message' => 'Subject assignment removed successfully.',
        ]);
    }

    private function resolveClassContext(string $schoolId, string $classId, ?string $classArmId): array
    {
        $class = SchoolClass::where('id', $classId)
            ->where('school_id', $schoolId)
            ->first();

        if (! $class) {
            abort(404, 'Class not found for the authenticated school.');
        }

        $classArm = null;
        if (! empty($classArmId)) {
            $classArm = ClassArm::where('id', $classArmId)
                ->where('school_class_id', $class->id)
                ->first();

            if (! $classArm) {
                abort(404, 'Class arm not found or does not belong to the selected class.');
            }
        }

        return [$class, $classArm];
    }

    private function resolveSubject(string $schoolId, string $subjectId): Subject
    {
        $subject = Subject::where('id', $subjectId)
            ->where('school_id', $schoolId)
            ->first();

        if (! $subject) {
            abort(404, 'Subject not found for the authenticated school.');
        }

        return $subject;
    }

    private function assignmentExists(string $subjectId, string $sessionId, string $classId, ?string $classArmId, ?string $ignoreId = null): bool
    {
        $query = SubjectAssignment::query()
            ->where('subject_id', $subjectId)
            ->where('session_id', $sessionId)
            ->where('school_class_id', $classId)
            ->when(
                $classArmId,
                fn (Builder $builder) => $builder->where('class_arm_id', $classArmId),
                fn (Builder $builder) => $builder->whereNull('class_arm_id'),
            );

        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }

        return $query->exists();
    }

    private function authorizeAssignment(Request $request, SubjectAssignment $assignment): void
    {
        $schoolId = optional($request->user()->school)->id;

        $assignment->loadMissing('subject', 'school_class');

        $belongsToSchool = $schoolId && (
            optional($assignment->subject)->school_id === $schoolId
            || optional($assignment->school_class)->school_id === $schoolId
        );

        abort_unless($belongsToSchool, 404);
    }
}
