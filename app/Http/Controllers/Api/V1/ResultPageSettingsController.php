<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\School;
use Illuminate\Http\Request;

class ResultPageSettingsController extends Controller
{
    public function show(Request $request)
    {
        $school = optional($request->user())->school;

        if (! $school) {
            return response()->json([
                'message' => 'Authenticated user is not associated with any school.',
            ], 422);
        }

        return response()->json([
            'data' => $this->resolveSettings($school),
        ]);
    }

    public function update(Request $request)
    {
        $school = optional($request->user())->school;

        if (! $school) {
            return response()->json([
                'message' => 'Authenticated user is not associated with any school.',
            ], 422);
        }

        $validated = $request->validate([
            'show_grade' => ['sometimes', 'boolean'],
            'show_position' => ['sometimes', 'boolean'],
            'show_class_average' => ['sometimes', 'boolean'],
            'show_lowest' => ['sometimes', 'boolean'],
            'show_highest' => ['sometimes', 'boolean'],
            'show_remarks' => ['sometimes', 'boolean'],
            'hide_student_identity' => ['sometimes', 'boolean'],
            'allow_shared_pin_access' => ['sometimes', 'boolean'],
            'require_pin_for_pdf_download' => ['sometimes', 'boolean'],
            'enable_session_result_print' => ['sometimes', 'boolean'],
            'collapse_session_ca' => ['sometimes', 'boolean'],
            'comment_mode' => ['sometimes', 'string', 'in:manual,range'],
            'print_text_percent' => ['sometimes', 'integer', 'between:70,110'],
            'print_spacing_percent' => ['sometimes', 'integer', 'between:40,110'],
            'signatory_title' => ['sometimes', 'string', 'in:principal,director'],
        ]);

        $current = $this->resolveSettings($school);
        $next = array_merge($current, $validated);

        $school->fill([
            'result_show_grade' => $next['show_grade'],
            'result_show_position' => $next['show_position'],
            'result_show_class_average' => $next['show_class_average'],
            'result_show_lowest' => $next['show_lowest'],
            'result_show_highest' => $next['show_highest'],
            'result_show_remarks' => $next['show_remarks'],
            'result_hide_student_identity' => $next['hide_student_identity'],
            'result_allow_shared_pin_access' => $next['allow_shared_pin_access'],
            'result_pdf_requires_pin' => $next['require_pin_for_pdf_download'],
            'result_enable_session_print' => $next['enable_session_result_print'],
            'result_collapse_session_ca' => $next['collapse_session_ca'],
            'result_comment_mode' => $next['comment_mode'],
            'result_print_text_percent' => $next['print_text_percent'],
            'result_print_spacing_percent' => $next['print_spacing_percent'],
            'result_signatory_title' => $next['signatory_title'],
        ]);

        if ($school->isDirty()) {
            $school->save();
        }

        return response()->json([
            'message' => 'Result page settings updated successfully.',
            'data' => $this->resolveSettings($school->fresh()),
        ]);
    }

    private function resolveSettings(School $school): array
    {
        return [
            'show_grade' => $school->result_show_grade ?? true,
            'show_position' => $school->result_show_position ?? true,
            'show_class_average' => $school->result_show_class_average ?? true,
            'show_lowest' => $school->result_show_lowest ?? true,
            'show_highest' => $school->result_show_highest ?? true,
            'show_remarks' => $school->result_show_remarks ?? true,
            'hide_student_identity' => $school->result_hide_student_identity ?? false,
            'allow_shared_pin_access' => $school->result_allow_shared_pin_access ?? false,
            'require_pin_for_pdf_download' => $school->result_pdf_requires_pin ?? true,
            'enable_session_result_print' => $school->result_enable_session_print ?? false,
            'collapse_session_ca' => $school->result_collapse_session_ca ?? false,
            'comment_mode' => $school->result_comment_mode ?? 'manual',
            'print_text_percent' => (int) ($school->result_print_text_percent ?? 100),
            'print_spacing_percent' => (int) ($school->result_print_spacing_percent ?? 100),
            'signatory_title' => $school->result_signatory_title ?? 'principal',
        ];
    }
}
