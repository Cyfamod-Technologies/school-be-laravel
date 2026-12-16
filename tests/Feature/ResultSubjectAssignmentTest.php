<?php

use App\Models\{School, SchoolClass, Session, Student, Subject, Term, User};
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

it('uses arm-specific assignments and falls back to class assignments only when the arm has none', function () {
    $school = School::factory()->create();
    Sanctum::actingAs(User::factory()->create([
        'school_id' => $school->id, 'role' => 'admin', 'status' => 'active',
    ]), [], 'sanctum');
    $session = Session::create([
        'id' => (string) Str::uuid(), 'school_id' => $school->id,
        'name' => 'Test Session', 'slug' => 'test-session', 'status' => 'active',
        'start_date' => now(), 'end_date' => now()->addYear(),
    ]);
    $term = Term::create([
        'id' => (string) Str::uuid(), 'school_id' => $school->id, 'session_id' => $session->id,
        'name' => 'First Term', 'slug' => 'first-term', 'status' => 'active',
        'start_date' => now(), 'end_date' => now()->addMonths(3),
    ]);
    $class = SchoolClass::create([
        'id' => (string) Str::uuid(), 'school_id' => $school->id, 'name' => 'Test Class', 'slug' => 'test-class',
    ]);
    $student = Student::create([
        'id' => (string) Str::uuid(), 'school_id' => $school->id, 'admission_no' => 'TEST/001',
        'first_name' => 'Test', 'last_name' => 'Student', 'gender' => 'M',
        'school_class_id' => $class->id, 'current_session_id' => $session->id,
        'current_term_id' => $term->id, 'status' => 'active',
    ]);
    $subject = Subject::create([
        'id' => (string) Str::uuid(), 'school_id' => $school->id, 'name' => 'Maths', 'code' => 'MTH',
    ]);

    $arm = \App\Models\ClassArm::create([
        'id' => (string) Str::uuid(), 'school_class_id' => $class->id, 'name' => 'Science', 'slug' => 'science',
    ]);
    $otherArm = \App\Models\ClassArm::create([
        'id' => (string) Str::uuid(), 'school_class_id' => $class->id, 'name' => 'Arts', 'slug' => 'arts',
    ]);
    $armSubject = Subject::create([
        'id' => (string) Str::uuid(), 'school_id' => $school->id, 'name' => 'Physics', 'code' => 'PHY',
    ]);
    foreach ([[$subject->id, null], [$armSubject->id, $arm->id]] as [$subjectId, $armId]) {
        \App\Models\SubjectAssignment::create([
            'id' => (string) Str::uuid(), 'subject_id' => $subjectId,
            'session_id' => $session->id, 'school_class_id' => $class->id, 'class_arm_id' => $armId,
        ]);
    }
    $url = '/api/v1/results/assigned-subjects?';
    $query = ['session_id' => $session->id, 'school_class_id' => $class->id];
    $this->getJson($url.http_build_query($query + ['class_arm_id' => $arm->id]))
        ->assertOk()->assertExactJson(['data' => [$armSubject->id]]);
    $this->getJson($url.http_build_query($query + ['class_arm_id' => $otherArm->id]))
        ->assertOk()->assertExactJson(['data' => [$subject->id]]);
    $this->getJson($url.http_build_query($query))->assertOk()->assertExactJson(['data' => [$subject->id]]);
    $student->update(['class_arm_id' => $arm->id]);
    $payload = [
        'session_id' => $session->id, 'term_id' => $term->id,
        'entries' => [['student_id' => $student->id, 'subject_id' => $subject->id, 'score' => 20]],
    ];
    $this->postJson('/api/v1/results/batch', $payload)->assertUnprocessable();
    $this->assertDatabaseMissing('results', ['student_id' => $student->id]);
    $payload['entries'][0]['subject_id'] = $armSubject->id;
    $this->postJson('/api/v1/results/batch', $payload)->assertOk();
});
