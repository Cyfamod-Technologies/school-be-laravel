<?php

namespace App\Services;

use App\Models\PromotionLog;
use App\Models\Result;
use App\Models\Student;

/** Resolve enrolment independently of individual score-row class snapshots. */
class ReportStudentPlacement
{
    public function resolve(Student $student, string $sessionId, ?string $termId = null): array
    {
        $current = [
            'school_class_id' => $student->getRawOriginal('school_class_id') ?? $student->school_class_id,
            'class_arm_id' => $student->getRawOriginal('class_arm_id'),
            'class_section_id' => $student->getRawOriginal('class_section_id'),
        ];
        if ((string) $student->current_session_id === $sessionId
            || (string) $student->school?->current_session_id === $sessionId) {
            return $current;
        }

        if (PromotionLog::query()->where('student_id', $student->id)
            ->where(fn ($query) => $query->where('from_session_id', $sessionId)->orWhere('to_session_id', $sessionId))
            ->exists()) {
            return app(StudentSessionPlacementResolver::class)->resolve($student, $sessionId);
        }

        // Legacy historical reports may predate promotion logs. Prefer the
        // complete, most common snapshot instead of an arbitrary first row.
        $placement = Result::query()
            ->where('student_id', $student->id)->where('session_id', $sessionId)
            ->when($termId, fn ($query) => $query->where('term_id', $termId))
            ->whereNotNull('school_class_id')
            ->select(['school_class_id', 'class_arm_id', 'class_section_id'])
            ->selectRaw('COUNT(*) as score_count')
            ->groupBy('school_class_id', 'class_arm_id', 'class_section_id')
            ->orderByDesc('score_count')->orderBy('school_class_id')->orderBy('class_arm_id')->orderBy('class_section_id')
            ->first();

        return $placement ? $placement->only(array_keys($current)) : $current;
    }

    public function matches(array $placement, array $context, bool $exact = false): bool
    {
        if ((string) $placement['school_class_id'] !== (string) $context['school_class_id']) {
            return false;
        }
        foreach (['class_arm_id', 'class_section_id'] as $key) {
            if (($exact || ! empty($context[$key])) && ($placement[$key] ?? null) !== ($context[$key] ?? null)) {
                return false;
            }
        }
        return true;
    }
}
