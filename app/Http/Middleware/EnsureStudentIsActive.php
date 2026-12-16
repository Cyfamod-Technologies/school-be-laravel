<?php

namespace App\Http\Middleware;

use App\Models\Student;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureStudentIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $student = $request->user();

        if ($student instanceof Student && $student->status !== 'active') {
            $student->tokens()->delete();

            return response()->json([
                'message' => 'Your student account is inactive. Please contact your school administrator.',
                'code' => 'student_inactive',
            ], 403);
        }

        return $next($request);
    }
}
