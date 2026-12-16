<?php

use App\Models\AssessmentComponent;
use App\Models\ClassArm;
use App\Models\Result;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Session;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Term;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\get;

beforeEach(function () {
    $this->school = School::factory()->create([
        'owner_name' => 'Mrs Director',
        'result_signatory_title' => 'director',
        'result_enable_session_print' => true,
    ]);

    $this->user = User::factory()->create([
        'school_id' => $this->school->id,
        'role' => 'admin',
        'status' => 'active',
    ]);

    Sanctum::actingAs($this->user, [], 'sanctum');

    $this->session = Session::create([
        'id' => (string) Str::uuid(),
        'school_id' => $this->school->id,
        'name' => '2025/2026 Session',
        'slug' => '2025-2026-session',
        'start_date' => now()->subMonths(6),
        'end_date' => now()->addMonths(6),
        'status' => 'active',
    ]);

    $this->terms = collect([
        ['name' => '1st Term', 'term_number' => 1],
        ['name' => '2nd Term', 'term_number' => 2],
        ['name' => '3rd Term', 'term_number' => 3],
    ])->map(function (array $termData) {
        return Term::create([
            'id' => (string) Str::uuid(),
            'school_id' => $this->school->id,
            'session_id' => $this->session->id,
            'name' => $termData['name'],
            'term_number' => $termData['term_number'],
            'slug' => Str::slug($termData['name']),
            'start_date' => now()->subMonths(5 - $termData['term_number']),
            'end_date' => now()->subMonths(4 - $termData['term_number']),
            'status' => 'active',
        ]);
    });

    $this->class = SchoolClass::create([
        'id' => (string) Str::uuid(),
        'school_id' => $this->school->id,
        'name' => 'JSS 1',
        'slug' => 'jss-1',
    ]);

    $this->classArm = ClassArm::create([
        'id' => (string) Str::uuid(),
        'school_class_id' => $this->class->id,
        'name' => 'A',
        'slug' => 'a',
    ]);

    $this->student = Student::create([
        'id' => (string) Str::uuid(),
        'school_id' => $this->school->id,
        'admission_no' => 'JSS-001',
        'first_name' => 'Amina',
        'last_name' => 'Yusuf',
        'gender' => 'F',
        'date_of_birth' => now()->subYears(12),
        'current_session_id' => $this->session->id,
        'current_term_id' => $this->terms->last()->id,
        'school_class_id' => $this->class->id,
        'class_arm_id' => $this->classArm->id,
        'admission_date' => now()->subYear(),
        'status' => 'active',
    ]);

    $this->subject = Subject::create([
        'id' => (string) Str::uuid(),
        'school_id' => $this->school->id,
        'name' => 'Mathematics',
        'code' => 'MTH',
    ]);

    $this->school->update(['current_session_id' => $this->session->id, 'current_term_id' => $this->terms->last()->id]);

    foreach ([75, 80, 88] as $index => $score) {
        Result::create([
            'id' => (string) Str::uuid(),
            'student_id' => $this->student->id,
            'subject_id' => $this->subject->id,
            'assessment_component_id' => null,
            'session_id' => $this->session->id,
            'term_id' => $this->terms[$index]->id,
            'total_score' => $score,
            'remarks' => 'Pass',
        ]);
    }
});

function reportTestPupil(Student $template, string $admission, array $attributes = []): Student
{
    $student = $template->replicate();
    $student->id = (string) Str::uuid();
    $student->admission_no = $admission;
    $student->fill($attributes);
    $student->save();

    return $student;
}

function reportTestScore(Student $student, Subject $subject, Session $session, Term $term, float $score, array $attributes = []): Result
{
    return Result::create(array_merge([
        'id' => (string) Str::uuid(), 'student_id' => $student->id,
        'subject_id' => $subject->id, 'session_id' => $session->id, 'term_id' => $term->id,
        'assessment_component_id' => null, 'total_score' => $score,
        'school_class_id' => $student->school_class_id, 'class_arm_id' => $student->class_arm_id,
    ], $attributes));
}

it('excludes a different-class pupil with stray score snapshots from term and session exports', function () {
    $otherClass = SchoolClass::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id,
        'name' => 'Primary Five', 'slug' => 'primary-five',
    ]);
    $outsider = reportTestPupil($this->student, 'FIVE-STRAY', [
        'school_class_id' => $otherClass->id, 'class_arm_id' => null,
    ]);
    reportTestScore($outsider, $this->subject, $this->session, $this->terms->last(), 99, [
        'school_class_id' => $this->class->id, 'class_arm_id' => $this->classArm->id,
    ]);
    $otherArm = ClassArm::create([
        'id' => (string) Str::uuid(), 'school_class_id' => $this->class->id, 'name' => 'B', 'slug' => 'b',
    ]);
    $otherArmPupil = reportTestPupil($this->student, 'ARM-B', ['class_arm_id' => $otherArm->id]);
    reportTestScore($otherArmPupil, $this->subject, $this->session, $this->terms->last(), 90);
    $query = http_build_query([
        'session_id' => $this->session->id, 'term_id' => $this->terms->last()->id,
        'school_class_id' => $this->class->id, 'class_arm_id' => $this->classArm->id,
    ]);
    foreach (['bulk', 'session'] as $kind) {
        get("/api/v1/results/{$kind}/print?{$query}")
            ->assertOk()->assertViewHas('pages', fn ($pages) => $pages->count() === 1
                && $pages[0]['student']->id === $this->student->id)
            ->assertDontSeeText('FIVE-STRAY')->assertDontSeeText('ARM-B');
    }
});

it('ranks displayed legacy scores in the enrolled class and recalculates stale stored statistics', function () {
    $otherClass = SchoolClass::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id,
        'name' => 'Primary Five', 'slug' => 'primary-five',
    ]);
    Result::where('student_id', $this->student->id)->update([
        'school_class_id' => $otherClass->id, 'class_arm_id' => null,
        'position_in_subject' => 99, 'class_average' => 99, 'lowest_in_class' => 99, 'highest_in_class' => 99,
    ]);
    $peer = reportTestPupil($this->student, 'PEER');
    reportTestScore($peer, $this->subject, $this->session, $this->terms->last(), 70);
    $outsider = reportTestPupil($this->student, 'OUTSIDER', ['school_class_id' => $otherClass->id, 'class_arm_id' => null]);
    reportTestScore($outsider, $this->subject, $this->session, $this->terms->last(), 100, [
        'school_class_id' => $this->class->id, 'class_arm_id' => $this->classArm->id,
    ]);
    $otherArm = ClassArm::create([
        'id' => (string) Str::uuid(), 'school_class_id' => $this->class->id, 'name' => 'B', 'slug' => 'b',
    ]);
    $otherArmPeer = reportTestPupil($this->student, 'OTHER-ARM', ['class_arm_id' => $otherArm->id]);
    reportTestScore($otherArmPeer, $this->subject, $this->session, $this->terms->last(), 99);
    $legacySubject = Subject::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id, 'name' => 'Legacy Civic', 'code' => 'CIV',
    ]);
    reportTestScore($this->student, $legacySubject, $this->session, $this->terms->last(), 44, [
        'school_class_id' => $otherClass->id, 'class_arm_id' => null,
    ]);
    reportTestScore($peer, $legacySubject, $this->session, $this->terms->last(), 70);
    // Only Maths is assigned; recorded legacy subjects must not get blank stats
    // or disappear from the denominator while remaining in the printed table.
    \App\Models\SubjectAssignment::create([
        'id' => (string) Str::uuid(), 'session_id' => $this->session->id,
        'school_class_id' => $this->class->id, 'class_arm_id' => $this->classArm->id,
        'subject_id' => $this->subject->id,
    ]);
    $unrecordedSubject = Subject::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id, 'name' => 'Unrecorded History', 'code' => 'HIS',
    ]);
    \App\Models\SubjectAssignment::create([
        'id' => (string) Str::uuid(), 'session_id' => $this->session->id,
        'school_class_id' => $this->class->id, 'class_arm_id' => $this->classArm->id,
        'subject_id' => $unrecordedSubject->id,
    ]);
    $url = "/api/v1/students/{$this->student->id}/results/print?session_id={$this->session->id}&term_id={$this->terms->last()->id}";
    get($url)->assertOk()->assertViewHas('studentInfo', fn ($info) => $info['class'] === $this->class->name)
        ->assertViewHas('resultsRows', function ($rows) use ($legacySubject) {
            $maths = collect($rows)->firstWhere('subject_id', $this->subject->id);
            $legacy = collect($rows)->firstWhere('subject_id', $legacySubject->id);
            expect($maths['position'])->toBe(1)->and($maths['class_average'])->toBe(79.0)
                ->and($maths['lowest'])->toBe(70.0)->and($maths['highest'])->toBe(88.0)
                ->and($legacy['position'])->toBe(2)->and($legacy['lowest'])->toBe(44.0)
                ->and($legacy['highest'])->toBe(70.0)->and($legacy['class_average'])->toBe(57.0);

            return true;
        })->assertViewHas('aggregate', fn ($aggregate) => $aggregate['total_possible'] === 300
            && $aggregate['total_obtained'] === 132.0 && $aggregate['average'] === 44.0
            && $aggregate['class_average'] === 45.33);
    // Printing corrects interpretation only, never rewrites or deletes marks.
    expect(Result::where('student_id', $this->student->id)->where('school_class_id', $otherClass->id)->count())->toBe(4);
});

it('uses promotion history for historical class exports instead of current enrolment or stray snapshots', function () {
    $newSession = Session::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id,
        'name' => 'Next Session', 'slug' => 'next-session', 'status' => 'active',
        'start_date' => now()->addYear(), 'end_date' => now()->addYears(2),
    ]);
    $otherClass = SchoolClass::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id, 'name' => 'Primary Five', 'slug' => 'primary-five',
    ]);
    \App\Models\PromotionLog::create([
        'student_id' => $this->student->id, 'from_session_id' => $this->session->id, 'to_session_id' => $newSession->id,
        'from_class_id' => $this->class->id, 'to_class_id' => $otherClass->id,
        'from_class_arm_id' => $this->classArm->id, 'performed_by' => $this->user->id,
    ]);
    $this->student->update(['current_session_id' => $newSession->id, 'school_class_id' => $otherClass->id, 'class_arm_id' => null]);
    $this->school->update(['current_session_id' => $newSession->id]);
    Result::where('student_id', $this->student->id)->update(['school_class_id' => $otherClass->id, 'class_arm_id' => null]);
    get('/api/v1/results/bulk/print?'.http_build_query([
        'session_id' => $this->session->id, 'term_id' => $this->terms->last()->id,
        'school_class_id' => $this->class->id, 'class_arm_id' => $this->classArm->id,
    ]))->assertOk()->assertViewHas('pages', fn ($pages) => $pages->count() === 1
        && $pages[0]['studentInfo']['class'] === $this->class->name
        && $pages[0]['resultsRows'][0]['position'] === 1);
});

it('preserves zero and leaves missing assessment components unrecorded while calculating positions', function () {
    $ca = AssessmentComponent::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id,
        'name' => 'CA', 'label' => 'CA', 'weight' => 40, 'order' => 1,
    ]);
    $exam = AssessmentComponent::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id,
        'name' => 'Exam', 'label' => 'Exam', 'weight' => 60, 'order' => 2,
    ]);
    Result::where('student_id', $this->student->id)->where('term_id', $this->terms->last()->id)->delete();
    reportTestScore($this->student, $this->subject, $this->session, $this->terms->last(), 0, [
        'assessment_component_id' => $ca->id, 'school_class_id' => null, 'class_arm_id' => null,
    ]);
    $peer = reportTestPupil($this->student, 'PEER-ZERO');
    reportTestScore($peer, $this->subject, $this->session, $this->terms->last(), 40, ['assessment_component_id' => $exam->id]);
    get("/api/v1/students/{$this->student->id}/results/print?session_id={$this->session->id}&term_id={$this->terms->last()->id}")
        ->assertOk()->assertViewHas('resultsRows', function ($rows) use ($ca, $exam) {
            expect($rows[0]['component_values'][$ca->id])->toBe(0.0)
                ->and($rows[0]['component_values'][$exam->id] ?? null)->toBeNull()
                ->and($rows[0]['position'])->toBe(2)->and($rows[0]['lowest'])->toBe(0.0)
                ->and($rows[0]['highest'])->toBe(40.0)->and($rows[0]['class_average'])->toBe(20.0);

            return true;
        });
});

it('keeps historical snapshots when promotion logs do not exist', function () {
    $newSession = Session::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id,
        'name' => 'Next Session', 'slug' => 'next-session', 'status' => 'active',
        'start_date' => now()->addYear(), 'end_date' => now()->addYears(2),
    ]);
    $otherClass = SchoolClass::create([
        'id' => (string) Str::uuid(), 'school_id' => $this->school->id, 'name' => 'Primary Five', 'slug' => 'primary-five',
    ]);
    Result::where('student_id', $this->student->id)->update(['school_class_id' => $this->class->id, 'class_arm_id' => $this->classArm->id]);
    $this->student->update(['current_session_id' => $newSession->id, 'school_class_id' => $otherClass->id, 'class_arm_id' => null]);
    $this->school->update(['current_session_id' => $newSession->id]);
    $resolver = app(\App\Services\ReportStudentPlacement::class);
    expect($resolver->resolve($this->student->fresh(), $this->session->id, $this->terms->last()->id)['school_class_id'])->toBe($this->class->id);
});
