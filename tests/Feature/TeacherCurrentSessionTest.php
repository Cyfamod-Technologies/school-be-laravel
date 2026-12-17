<?php

use App\Models\ClassTeacher;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Session;
use App\Models\Staff;
use App\Models\Subject;
use App\Models\SubjectTeacherAssignment;
use App\Models\Term;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->school = School::factory()->create();
    $this->teacherUser = User::factory()->create(['school_id' => $this->school->id, 'role' => 'teacher', 'status' => 'active']);
    $this->teacher = Staff::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id, 'user_id' => $this->teacherUser->id,
        'full_name' => 'Teacher Session', 'role' => 'teacher',
        'email' => 'teacher@test.example', 'phone' => '08012345678', 'gender' => 'female',
    ]);
    $this->sessions = collect(['Old', 'Current'])->map(fn ($name) => Session::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id, 'name' => $name, 'slug' => strtolower($name),
        'start_date' => now(), 'end_date' => now()->addYear(), 'status' => 'active',
    ]));
    $this->term = Term::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id, 'session_id' => $this->sessions[1]->id,
        'name' => 'First Term', 'slug' => 'first-term', 'start_date' => now(), 'end_date' => now()->addMonths(3),
    ]);
    $this->school->update(['current_session_id' => $this->sessions[1]->id, 'current_term_id' => $this->term->id]);
    $this->classes = collect(['Old Class', 'Current Class'])->map(fn ($name) => SchoolClass::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id, 'name' => $name, 'slug' => Str::slug($name),
    ]));
    $this->subjects = collect(['Old Subject', 'Current Subject'])->map(fn ($name) => Subject::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id, 'name' => $name,
    ]));
    $this->oldTerm = Term::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id, 'session_id' => $this->sessions[0]->id,
        'name' => 'Old Term', 'slug' => 'old-term', 'start_date' => now(), 'end_date' => now()->addMonths(3),
    ]);
    SubjectTeacherAssignment::create([
        'id' => (string) Str::uuid(), 'staff_id' => $this->teacher->id, 'school_class_id' => $this->classes[0]->id,
        'subject_id' => $this->subjects[0]->id, 'session_id' => $this->sessions[0]->id, 'term_id' => $this->oldTerm->id,
    ]);
    Sanctum::actingAs($this->teacherUser, [], 'sanctum');
});

it('returns no historical classes or subjects when the teacher is unassigned in the current session', function () {
    $this->getJson('/api/v1/staff/dashboard')->assertOk()
        ->assertJsonCount(0, 'assignments')->assertJsonPath('stats.classes', 0)->assertJsonPath('stats.subjects', 0)
        ->assertJsonPath('current_session.id', $this->sessions[1]->id);
    $this->getJson('/api/v1/classes')->assertOk()->assertExactJson([]);
});

it('returns only classes and subjects assigned in the current session', function () {
    SubjectTeacherAssignment::create([
        'id' => (string) Str::uuid(), 'staff_id' => $this->teacher->id, 'school_class_id' => $this->classes[1]->id,
        'subject_id' => $this->subjects[1]->id, 'session_id' => $this->sessions[1]->id, 'term_id' => $this->term->id,
    ]);
    $this->getJson('/api/v1/staff/dashboard')->assertOk()
        ->assertJsonCount(1, 'assignments')->assertJsonPath('stats.classes', 1)->assertJsonPath('stats.subjects', 1)
        ->assertJsonPath('assignments.0.session.id', $this->sessions[1]->id)
        ->assertJsonPath('assignments.0.class.id', $this->classes[1]->id)
        ->assertJsonPath('assignments.0.subjects.0.id', $this->subjects[1]->id);
    $this->getJson('/api/v1/classes')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $this->classes[1]->id);
});

it('includes a current class-teacher allocation but drops it when the current session changes', function () {
    ClassTeacher::create([
        'id' => (string) Str::uuid(), 'staff_id' => $this->teacher->id, 'school_class_id' => $this->classes[1]->id,
        'session_id' => $this->sessions[1]->id, 'term_id' => $this->term->id,
    ]);
    $this->getJson('/api/v1/staff/dashboard')->assertOk()->assertJsonPath('assignments.0.is_class_teacher', true);
    $this->getJson('/api/v1/classes')->assertOk()->assertJsonPath('0.id', $this->classes[1]->id);
    $this->school->update(['current_session_id' => null, 'current_term_id' => null]);
    $this->teacherUser->unsetRelation('school');
    $this->getJson('/api/v1/staff/dashboard')->assertOk()->assertJsonCount(0, 'assignments');
    $this->getJson('/api/v1/classes')->assertOk()->assertExactJson([]);
});

it('rejects current-session score entry when the teacher has only old assignments or none', function (bool $removeOldAssignments) {
    if ($removeOldAssignments) {
        SubjectTeacherAssignment::where('staff_id', $this->teacher->id)->delete();
    }
    $student = \App\Models\Student::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id, 'admission_no' => 'SESSION-001',
        'first_name' => 'Test', 'last_name' => 'Pupil', 'gender' => 'F', 'status' => 'active',
        'date_of_birth' => now()->subYears(9), 'admission_date' => now()->subYear(),
        'school_class_id' => $this->classes[0]->id, 'current_session_id' => $this->sessions[1]->id,
        'current_term_id' => $this->term->id,
    ]);
    $this->postJson('/api/v1/results/batch', [
        'session_id' => $this->sessions[1]->id, 'term_id' => $this->term->id,
        'entries' => [['student_id' => $student->id, 'subject_id' => $this->subjects[0]->id, 'score' => 25]],
    ])->assertForbidden();
    $this->assertDatabaseMissing('results', ['student_id' => $student->id]);
})->with([false, true]);
