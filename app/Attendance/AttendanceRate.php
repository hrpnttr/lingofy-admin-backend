<?php

namespace App\Attendance;

/**
 * Present and late count as attended. Absent and rejected excuses count against the student.
 * Pending and accepted excuses are left out of the rate entirely.
 */
class AttendanceRate
{
    /**
     * @param  iterable<array{status: string, excuse_status: ?string}|object{status: string, excuse_status: ?string}>  $records
     * @return array{present: int, late: int, absent: int, excused_pending: int, excused_accepted: int, excused_rejected: int, attended: int, counted: int, rate: ?int}
     */
    public static function summarize(iterable $records): array
    {
        $summary = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused_pending' => 0, 'excused_accepted' => 0, 'excused_rejected' => 0];

        foreach ($records as $record) {
            $record = (array) $record;
            $key = $record['status'] === 'excused' ? 'excused_'.($record['excuse_status'] ?? 'pending') : $record['status'];

            if (array_key_exists($key, $summary)) {
                $summary[$key]++;
            }
        }

        $attended = $summary['present'] + $summary['late'];
        $counted = $attended + $summary['absent'] + $summary['excused_rejected'];

        return [
            ...$summary,
            'attended' => $attended,
            'counted' => $counted,
            'rate' => $counted > 0 ? (int) round($attended / $counted * 100) : null,
        ];
    }
}
