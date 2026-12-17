<?php

use App\Models\ClassArm;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Session;
use App\Models\Student;
use App\Models\Subject;
use App\Models\SubjectAssignment;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\putJson;

beforeEach(function () {
    $this->school = School::factory()->create();
    $this->session = Session::create([
        'id' => (string) Str::uuid(),
        'school_id' => $this->school->id,
        'name' => '2025/2026',
        'slug' => '2025-2026',
        'start_date' => '2025-09-01',
        'end_date' => '2026-08-31',
        'status' => 'active',
    ]);
    $this->school->update(['current_session_id' => $this->session->id]);

    $this->user = User::factory()->create([
        'school_id' => $this->school->id,
        'role' => 'admin',
        'status' => 'active',
    ]);

    Sanctum::actingAs($this->user, [], 'sanctum');

    $this->class = SchoolClass::create([
        'id' => (string) Str::uuid(),
        'school_id' => $this->school->id,
        'name' => 'JSS 1',
        'slug' => 'jss-1',
    ]);

    $this->arm = ClassArm::create([
        'id' => (string) Str::uuid(),
        'school_class_id' => $this->class->id,
        'name' => 'A',
        'slug' => 'a',
    ]);

    $this->subjectA = Subject::create([
        'id' => (string) Str::uuid(),
        'school_id' => $this->school->id,
        'name' => 'Mathematics',
        'code' => 'MTH',
    ]);

    $this->subjectB = Subject::create([
        'id' => (string) Str::uuid(),
        'school_id' => $this->school->id,
        'name' => 'English Language',
        'code' => 'ENG',
    ]);

    $this->subjectC = Subject::create([
        'id' => (string) Str::uuid(),
        'school_id' => $this->school->id,
        'name' => 'Basic Science',
        'code' => 'BSC',
    ]);
});

function subjectGroupRow($test, string $subjectId, ?string $armId = null, ?string $sessionId = null, ?string $classId = null): SubjectAssignment
{
    return SubjectAssignment::create([
        'id' => (string) Str::uuid(), 'subject_id' => $subjectId,
        'session_id' => $sessionId ?? $test->session->id,
        'school_class_id' => $classId ?? $test->class->id,
        'class_arm_id' => $armId, 'class_section_id' => null,
    ]);
}

it('loads the complete edit selection without list search or pagination truncating it', function () {
    $seed = subjectGroupRow($this, $this->subjectA->id, $this->arm->id);
    subjectGroupRow($this, $this->subjectB->id, $this->arm->id);
    subjectGroupRow($this, $this->subjectC->id);
    getJson("/api/v1/settings/subject-assignments/{$seed->id}/group?per_page=1&search=nomatch")
        ->assertOk()->assertJsonCount(2, 'data');
});

it('adds and removes selected subjects atomically while retaining selected rows and other contexts', function () {
    $seed = subjectGroupRow($this, $this->subjectA->id, $this->arm->id);
    $retained = subjectGroupRow($this, $this->subjectB->id, $this->arm->id);
    $classWide = subjectGroupRow($this, $this->subjectA->id);
    $otherArm = ClassArm::create([
        'id' => (string) Str::uuid(), 'school_class_id' => $this->class->id, 'name' => 'B', 'slug' => 'b',
    ]);
    $armRow = subjectGroupRow($this, $this->subjectA->id, $otherArm->id);
    $oldSession = Session::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id, 'name' => 'Old', 'slug' => 'old',
        'start_date' => '2024-09-01', 'end_date' => '2025-08-31', 'status' => 'archived',
    ]);
    $history = subjectGroupRow($this, $this->subjectA->id, $this->arm->id, $oldSession->id);
    putJson("/api/v1/settings/subject-assignments/{$seed->id}/group", [
        'session_id' => $this->session->id, 'subject_ids' => [$this->subjectB->id, $this->subjectC->id],
    ])->assertOk()->assertJsonPath('meta.created', 1)->assertJsonPath('meta.removed', 1)->assertJsonCount(2, 'data');
    $this->assertDatabaseMissing('subject_school_class_assignments', ['id' => $seed->id]);
    foreach ([$retained, $classWide, $armRow, $history] as $untouched) {
        $this->assertDatabaseHas('subject_school_class_assignments', ['id' => $untouched->id]);
    }
    $this->assertDatabaseHas('subject_school_class_assignments', [
        'subject_id' => $this->subjectC->id, 'class_arm_id' => $this->arm->id, 'session_id' => $this->session->id,
    ]);
});

it('can clear all selected class-wide subjects without affecting an arm or recorded scores', function () {
    $seed = subjectGroupRow($this, $this->subjectA->id);
    subjectGroupRow($this, $this->subjectB->id);
    $armRow = subjectGroupRow($this, $this->subjectA->id, $this->arm->id);
    $term = \App\Models\Term::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id, 'session_id' => $this->session->id,
        'name' => 'First Term', 'slug' => 'first-term', 'start_date' => now(), 'end_date' => now()->addMonth(),
    ]);
    $student = Student::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id, 'admission_no' => 'SYNC-001',
        'first_name' => 'Test', 'last_name' => 'Pupil', 'gender' => 'F', 'status' => 'active',
        'date_of_birth' => now()->subYears(9), 'admission_date' => now()->subYear(),
        'current_session_id' => $this->session->id, 'current_term_id' => $term->id,
        'school_class_id' => $this->class->id, 'class_arm_id' => $this->arm->id,
    ]);
    $result = \App\Models\Result::create([
        'id' => (string) Str::uuid(), 'student_id' => $student->id, 'subject_id' => $this->subjectA->id,
        'session_id' => $this->session->id, 'term_id' => $term->id, 'total_score' => 70,
    ]);
    putJson("/api/v1/settings/subject-assignments/{$seed->id}/group", ['subject_ids' => []])
        ->assertOk()->assertJsonPath('meta.removed', 2)->assertJsonCount(0, 'data');
    $this->assertDatabaseHas('subject_school_class_assignments', ['id' => $armRow->id]);
    $this->assertDatabaseHas('results', ['id' => $result->id, 'total_score' => 70]);
});

it('rejects invalid selections before deleting any current subjects', function () {
    $seed = subjectGroupRow($this, $this->subjectA->id);
    $foreignSubject = Subject::create([
        'id' => (string) Str::uuid(), 'school_id' => School::factory()->create()->id, 'name' => 'Foreign',
    ]);
    putJson("/api/v1/settings/subject-assignments/{$seed->id}/group", ['subject_ids' => [$foreignSubject->id]])->assertNotFound();
    putJson("/api/v1/settings/subject-assignments/{$seed->id}/group", [])->assertUnprocessable();
    putJson("/api/v1/settings/subject-assignments/{$seed->id}/group", ['subject_ids' => [$this->subjectB->id, $this->subjectB->id]])->assertUnprocessable();
    $this->assertDatabaseHas('subject_school_class_assignments', ['id' => $seed->id]);
});

it('refuses a stale or historical session during group edits', function () {
    $seed = subjectGroupRow($this, $this->subjectA->id);
    putJson("/api/v1/settings/subject-assignments/{$seed->id}/group", [
        'session_id' => (string) Str::uuid(), 'subject_ids' => [],
    ])->assertUnprocessable();
    $this->school->update(['current_session_id' => null]);
    $this->user->unsetRelation('school');
    putJson("/api/v1/settings/subject-assignments/{$seed->id}/group", ['subject_ids' => []])->assertUnprocessable();
    $this->assertDatabaseHas('subject_school_class_assignments', ['id' => $seed->id]);
});
