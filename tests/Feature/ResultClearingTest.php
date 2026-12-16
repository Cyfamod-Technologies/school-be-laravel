<?php

use App\Models\{AssessmentComponent, Result, School, SchoolClass, Session, Student, Subject, Term, User};
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

it('clears an assessment score without removing other scores and preserves zero', function () {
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
    $this->postJson('/api/v1/results/batch', [
        'session_id' => $session->id, 'term_id' => $term->id,
        'entries' => [['student_id' => $student->id, 'subject_id' => $subject->id, 'score' => 5]],
    ])->assertUnprocessable()->assertJsonValidationErrors('entries');
    \App\Models\SubjectAssignment::create([
        'id' => (string) Str::uuid(), 'subject_id' => $subject->id,
        'session_id' => $session->id, 'school_class_id' => $class->id,
    ]);
    $this->getJson('/api/v1/results/assigned-subjects?'.http_build_query([
        'session_id' => $session->id, 'school_class_id' => $class->id,
    ]))->assertOk()->assertJsonPath('data.0', $subject->id);
    $components = collect(['CA1', 'Exam'])->map(fn ($name) => AssessmentComponent::create([
        'id' => (string) Str::uuid(), 'school_id' => $school->id, 'name' => $name, 'weight' => 50, 'order' => 1,
    ]));
    $payload = [
        'session_id' => $session->id, 'term_id' => $term->id,
        'assessment_component_id' => $components[0]->id,
        'entries' => [['student_id' => $student->id, 'subject_id' => $subject->id, 'score' => 5]],
    ];
    $this->postJson('/api/v1/results/batch', $payload)->assertOk();
    $other = $payload;
    $other['assessment_component_id'] = $components[1]->id;
    $other['entries'][0]['score'] = 0;
    $this->postJson('/api/v1/results/batch', $other)->assertOk();
    $payload['entries'][0]['score'] = null;
    $this->postJson('/api/v1/results/batch', $payload)->assertOk()->assertJsonCount(0, 'data');
    $this->assertDatabaseMissing('results', ['student_id' => $student->id, 'assessment_component_id' => $components[0]->id]);
    $this->assertDatabaseHas('results', ['student_id' => $student->id, 'assessment_component_id' => $components[1]->id, 'total_score' => 0]);
    $this->postJson('/api/v1/results/batch', $payload)->assertOk();
    unset($payload['entries'][0]['score']);
    $this->postJson('/api/v1/results/batch', $payload)->assertUnprocessable();
});
