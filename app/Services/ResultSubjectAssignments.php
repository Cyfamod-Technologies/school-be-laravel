<?php

namespace App\Services;

use App\Models\SubjectAssignment;
use Illuminate\Support\Collection;

class ResultSubjectAssignments
{
    public function ids(string $schoolId, ?string $sessionId, ?string $classId, ?string $armId = null, ?string $sectionId = null): Collection
    {
        if (! $sessionId || ! $classId) {
            return collect();
        }

        $query = SubjectAssignment::query()
            ->where('session_id', $sessionId)
            ->where('school_class_id', $classId)
            ->whereHas('subject', fn ($subject) => $subject->where('school_id', $schoolId));

        foreach (['class_arm_id' => $armId, 'class_section_id' => $sectionId] as $column => $value) {
            $specific = $value ? (clone $query)->where($column, $value) : null;
            $query = $specific && $specific->exists() ? $specific : $query->whereNull($column);
        }

        return $query->distinct()->pluck('subject_id')->filter()->values();
    }
}
