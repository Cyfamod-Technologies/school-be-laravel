<?php

use App\Models\School;
use App\Models\Student;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->student = Student::create([
        'id' => (string) Str::uuid(),
        'school_id' => School::factory()->create()->id,
        'admission_no' => 'ACCESS-001',
        'first_name' => 'Ada',
        'last_name' => 'Obi',
        'gender' => 'F',
        'status' => 'active',
        'portal_password' => Hash::make('student-secret'),
    ]);
});

it('allows active students to log in and load their profile', function () {
    $response = $this->postJson('/api/v1/student/login', [
        'admission_no' => $this->student->admission_no,
        'password' => 'student-secret',
    ])->assertOk()->assertJsonStructure(['token', 'student']);

    $this->withToken($response->json('token'))
        ->getJson('/api/v1/student/profile')->assertOk();
});

it('blocks non-active students using either login method', function ($status, $credential) {
    $this->student->update(['status' => $status]);
    $this->postJson('/api/v1/student/login', array_merge([
        'admission_no' => $this->student->admission_no,
    ], $credential))->assertForbidden()->assertJsonPath('code', 'student_inactive');
    expect($this->student->tokens()->count())->toBe(0);
})->with(['inactive', 'graduated', 'withdrawn'])->with([
    ['password' => 'student-secret'],
    ['first_name' => 'Ada'],
]);

it('rejects existing tokens after a student becomes inactive', function ($path) {
    $token = $this->student->createToken('student-portal', ['student'])->plainTextToken;
    $this->student->update(['status' => 'inactive']);

    $this->withToken($token)->getJson($path)
        ->assertForbidden()->assertJsonPath('code', 'student_inactive');
    expect($this->student->tokens()->count())->toBe(0);
})->with(['/api/v1/student/profile', '/api/v1/student/sessions', '/api/v1/cbt/quizzes']);
