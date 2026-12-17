<?php

use App\Models\ClassTeacher;
use App\Models\Staff;
use App\Models\Student;
use App\Models\SubjectTeacherAssignment;
use App\Services\Teachers\TeacherAssignmentScope;
use Illuminate\Support\Str;

it('applies a subject teacher assignment to every term in its session', function () {
    $classId = (string) Str::uuid();
    $sessionId = (string) Str::uuid();
    $firstTermId = (string) Str::uuid();
    $secondTermId = (string) Str::uuid();
    $subjectId = (string) Str::uuid();

    $assignment = new SubjectTeacherAssignment([
        'subject_id' => $subjectId,
        'staff_id' => (string) Str::uuid(),
        'school_class_id' => $classId,
        'session_id' => $sessionId,
        'term_id' => $firstTermId,
    ]);

    $student = new Student([
        'school_class_id' => $classId,
    ]);

    $scope = new TeacherAssignmentScope(
        true,
        new Staff,
        collect([$assignment]),
        collect(),
    );

    expect($scope->allowsStudentSubject(
        $student,
        $subjectId,
        $sessionId,
        $secondTermId,
    ))->toBeTrue();
});

it('does not carry a teacher assignment into another session', function () {
    $classId = (string) Str::uuid();
    $assignedSessionId = (string) Str::uuid();
    $subjectId = (string) Str::uuid();

    $assignment = new SubjectTeacherAssignment([
        'subject_id' => $subjectId,
        'staff_id' => (string) Str::uuid(),
        'school_class_id' => $classId,
        'session_id' => $assignedSessionId,
        'term_id' => (string) Str::uuid(),
    ]);

    $scope = new TeacherAssignmentScope(
        true,
        new Staff,
        collect([$assignment]),
        collect(),
    );

    expect($scope->allowsStudentSubject(
        new Student(['school_class_id' => $classId]),
        $subjectId,
        (string) Str::uuid(),
        (string) Str::uuid(),
    ))->toBeFalse();
});

it('applies a class teacher assignment to every term in its session', function () {
    $classId = (string) Str::uuid();
    $sessionId = (string) Str::uuid();

    $assignment = new ClassTeacher([
        'staff_id' => (string) Str::uuid(),
        'school_class_id' => $classId,
        'session_id' => $sessionId,
        'term_id' => (string) Str::uuid(),
    ]);

    $scope = new TeacherAssignmentScope(
        true,
        new Staff,
        collect(),
        collect([$assignment]),
    );

    expect($scope->allowsStudentSubject(
        new Student(['school_class_id' => $classId]),
        (string) Str::uuid(),
        $sessionId,
        (string) Str::uuid(),
    ))->toBeTrue();
});

it('limits current-session scope to exact dated assignments without changing historical access', function () {
    $oldSession = (string) Str::uuid();
    $currentSession = (string) Str::uuid();
    $oldClass = (string) Str::uuid();
    $currentClass = (string) Str::uuid();
    $old = new SubjectTeacherAssignment(['school_class_id' => $oldClass, 'session_id' => $oldSession]);
    $current = new SubjectTeacherAssignment(['school_class_id' => $currentClass, 'session_id' => $currentSession]);
    $undated = new ClassTeacher(['school_class_id' => (string) Str::uuid()]);
    $scope = new TeacherAssignmentScope(true, new Staff, collect([$old, $current]), collect([$undated]));

    expect($scope->forSession($currentSession)->allowedClassIds()->all())->toBe([$currentClass])
        ->and($scope->forSession('missing-session')->allowedClassIds())->toBeEmpty()
        ->and($scope->forSession(null)->allowedClassIds())->toBeEmpty()
        ->and($scope->allowedClassIds())->toHaveCount(3);
});

it('denies score entry for an unassigned teacher and an undated allocation', function () {
    $currentSession = (string) Str::uuid();
    $classId = (string) Str::uuid();
    $subjectId = (string) Str::uuid();
    $student = new Student(['school_class_id' => $classId]);
    $scope = new TeacherAssignmentScope(true, new Staff, collect(), collect());
    expect($scope->allowsStudentSubject($student, $subjectId, $currentSession))->toBeFalse();

    $scope = new TeacherAssignmentScope(true, new Staff, collect([
        new SubjectTeacherAssignment(['subject_id' => $subjectId, 'school_class_id' => $classId]),
    ]), collect());
    expect($scope->allowsStudentSubject($student, $subjectId, $currentSession))->toBeFalse();
});
