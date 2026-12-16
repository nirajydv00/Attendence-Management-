<?php
require_once __DIR__ . '/../config/portal_auth.php';
require_once __DIR__ . '/../config/attendance_analytics.php';
require_once __DIR__ . '/_layout.php';

$role = $_SESSION['role'] ?? null;
if (!in_array($role, ['admin', 'faculty'], true)) {
    http_response_code(403);
    exit('Dashboard access is not available for this account.');
}

$today = new DateTimeImmutable('today');
$isFaculty = $role === 'faculty';
try {
    $attendanceThreshold = attendance_warning_threshold();
} catch (RuntimeException $e) {
    error_log('Attendance warning threshold configuration is invalid.');
    http_response_code(500);
    exit('Attendance dashboard configuration is invalid.');
}
$dateInput = $_GET['date'] ?? null;
$monthInput = $_GET['month'] ?? null;
$courseInput = $_GET['course_id'] ?? '';
$analyticsFromDefault = $today->modify('first day of -11 months');
$analyticsFromInput = $_GET['from'] ?? $analyticsFromDefault->format('Y-m-d');
$analyticsToInput = $_GET['to'] ?? $today->format('Y-m-d');
$studentInput = $_GET['student_id'] ?? '';
$errors = [];

$selectedDateValue = $dateInput === null ? null : attendance_parse_date($dateInput, 'Y-m-d');
if ($dateInput !== null && $selectedDateValue === false) {
    $errors[] = 'Invalid selected date; showing today instead.';
}
$selectedDate = $selectedDateValue instanceof DateTimeImmutable ? $selectedDateValue : $today;

$selectedMonthValue = $monthInput === null ? null : attendance_parse_date($monthInput, 'Y-m');
if ($monthInput !== null && $selectedMonthValue === false) {
    $errors[] = 'Invalid calendar month; showing the selected date month instead.';
}
if ($selectedMonthValue instanceof DateTimeImmutable) {
    $calendarMonth = $selectedMonthValue;
} elseif ($selectedDateValue instanceof DateTimeImmutable) {
    $calendarMonth = $selectedDate;
} else {
    $calendarMonth = $today;
}
$calendarMonth = $calendarMonth->modify('first day of this month');

$analyticsFromValue = attendance_parse_date($analyticsFromInput, 'Y-m-d');
$analyticsToValue = attendance_parse_date($analyticsToInput, 'Y-m-d');
if ($analyticsFromValue === false) {
    $errors[] = 'Invalid analytics start date; showing the default date range.';
    $analyticsFromValue = $analyticsFromDefault;
}
if ($analyticsToValue === false) {
    $errors[] = 'Invalid analytics end date; showing today instead.';
    $analyticsToValue = $today;
}
if ($analyticsFromValue > $analyticsToValue) {
    $errors[] = 'The analytics start date must not be after the end date; showing the default date range.';
    $analyticsFromValue = $analyticsFromDefault;
    $analyticsToValue = $today;
}
$analyticsFrom = $analyticsFromValue->format('Y-m-d');
$analyticsTo = $analyticsToValue->format('Y-m-d');

$courseId = null;
if ($courseInput !== '') {
    $validatedCourseId = is_string($courseInput) ? filter_var($courseInput, FILTER_VALIDATE_INT) : false;
    if (is_int($validatedCourseId) && $validatedCourseId > 0) {
        $courseId = $validatedCourseId;
    } else {
        $errors[] = 'Invalid course selection; showing all courses.';
    }
}
$studentId = null;
if ($studentInput !== '') {
    $validatedStudentId = is_string($studentInput)
        ? filter_var($studentInput, FILTER_VALIDATE_INT)
        : false;
    if (is_int($validatedStudentId) && $validatedStudentId > 0) {
        $studentId = $validatedStudentId;
    } else {
        $errors[] = 'Invalid student selection; showing all students.';
    }
}

$courses = [];
$studentOptions = [];
$globalStats = null;
$analyticsTotals = null;
$monthlyTrend = [];
$dailyTrend = [];
$dailyTrendHasRecords = false;
$courseAnalytics = [];
$studentAnalytics = [];
$studentsBelowThreshold = [];
$lowAttendanceAlertCount = 0;
$topAttendanceStudents = [];
$calendarRecords = [];
$statusCounts = array_fill_keys(['Present', 'Absent', 'Late', 'Excused'], 0);
$dataError = false;
$facultyStats = [
    'assigned_courses' => 0,
    'enrolled_students' => 0,
    'unmarked_students' => 0,
    'pending_requests' => 0,
];
$recentActivity = [];
$pendingRequestCount = 0;
$pendingRequestsReady = false;
$auditReady = false;
$auditReasonReady = false;

try {
    require_once __DIR__ . '/../config/database.php';

    $courseScope = portal_course_scope_clause($conn, 'c.id');
    $courseQuery = $conn->prepare(
        'SELECT c.id, c.course_code, c.course_name
         FROM courses c
         WHERE 1 = 1' . $courseScope['sql'] . '
         ORDER BY c.course_code'
    );
    $courseQuery->execute($courseScope['parameters']);
    $courses = $courseQuery->fetchAll(PDO::FETCH_ASSOC);

    if ($courseId !== null) {
        $courseExists = false;
        foreach ($courses as $course) {
            if ((int) $course['id'] === $courseId) {
                $courseExists = true;
                break;
            }
        }
        if (!$courseExists) {
            if ($isFaculty) {
                http_response_code(403);
                exit('You are not authorized to view this course.');
            }
            $errors[] = 'The selected course was not found; showing all courses.';
            $courseId = null;
        }
    }

    $studentOptionsScope = portal_course_scope_clause($conn, 'ce.course_id');
    $studentOptionsQuery = $conn->prepare(
        'SELECT DISTINCT s.id, s.roll_number, s.first_name, s.last_name
         FROM students s
         JOIN course_enrollments ce ON ce.student_id = s.id
         WHERE 1 = 1' . $studentOptionsScope['sql'] . '
         ORDER BY s.last_name, s.first_name, s.roll_number'
    );
    $studentOptionsQuery->execute($studentOptionsScope['parameters']);
    $studentOptions = $studentOptionsQuery->fetchAll(PDO::FETCH_ASSOC);

    if ($studentId !== null) {
        $studentExists = false;
        foreach ($studentOptions as $studentOption) {
            if ((int) $studentOption['id'] === $studentId) {
                $studentExists = true;
                break;
            }
        }
        if (!$studentExists) {
            if ($isFaculty) {
                http_response_code(403);
                exit('You are not authorized to view this student.');
            }
            $errors[] = 'The selected student was not found or has no course enrollment.';
            $studentId = null;
        }
    }

    $analyticsScope = portal_course_scope_clause($conn, 'a.course_id');
    $attendanceConditions = ['a.attendance_date >= ?', 'a.attendance_date <= ?'];
    $attendanceParameters = [$analyticsFrom, $analyticsTo];
    if ($courseId !== null) {
        $attendanceConditions[] = 'a.course_id = ?';
        $attendanceParameters[] = $courseId;
    }
    if ($studentId !== null) {
        $attendanceConditions[] = 'a.student_id = ?';
        $attendanceParameters[] = $studentId;
    }
    $attendanceWhere = implode(' AND ', $attendanceConditions) . $analyticsScope['sql'];
    $attendanceParameters = array_merge($attendanceParameters, $analyticsScope['parameters']);

    $analyticsTotalsQuery = $conn->prepare(
        "SELECT COUNT(*) AS total_records,
                SUM(CASE WHEN a.status = 'Present' THEN 1 ELSE 0 END) AS present_count,
                SUM(CASE WHEN a.status = 'Absent' THEN 1 ELSE 0 END) AS absent_count,
                SUM(CASE WHEN a.status = 'Late' THEN 1 ELSE 0 END) AS late_count,
                SUM(CASE WHEN a.status = 'Excused' THEN 1 ELSE 0 END) AS excused_count
         FROM attendance a
         WHERE $attendanceWhere"
    );
    $analyticsTotalsQuery->execute($attendanceParameters);
    $analyticsTotalsRow = $analyticsTotalsQuery->fetch(PDO::FETCH_ASSOC);
    if ($analyticsTotalsRow === false) {
        throw new RuntimeException('Attendance analytics summary query returned no result.');
    }
    $analyticsTotals = [
        'total_records' => (int) $analyticsTotalsRow['total_records'],
        'present_count' => (int) ($analyticsTotalsRow['present_count'] ?? 0),
        'absent_count' => (int) ($analyticsTotalsRow['absent_count'] ?? 0),
        'late_count' => (int) ($analyticsTotalsRow['late_count'] ?? 0),
        'excused_count' => (int) ($analyticsTotalsRow['excused_count'] ?? 0),
    ];
    $analyticsTotals['attendance_percentage'] = attendance_percentage_from_counts(
        $analyticsTotals['present_count'],
        $analyticsTotals['absent_count'],
        $analyticsTotals['late_count']
    );

    $monthlyTrendQuery = $conn->prepare(
        "SELECT DATE_FORMAT(a.attendance_date, '%Y-%m') AS month_key,
                COUNT(*) AS total_records,
                SUM(CASE WHEN a.status = 'Present' THEN 1 ELSE 0 END) AS present_count,
                SUM(CASE WHEN a.status = 'Absent' THEN 1 ELSE 0 END) AS absent_count,
                SUM(CASE WHEN a.status = 'Late' THEN 1 ELSE 0 END) AS late_count,
                SUM(CASE WHEN a.status = 'Excused' THEN 1 ELSE 0 END) AS excused_count
         FROM attendance a
         WHERE $attendanceWhere
         GROUP BY month_key
         ORDER BY month_key"
    );
    $monthlyTrendQuery->execute($attendanceParameters);
    $monthlyTrend = $monthlyTrendQuery->fetchAll(PDO::FETCH_ASSOC);
    foreach ($monthlyTrend as &$monthRow) {
        $monthRow['total_records'] = (int) $monthRow['total_records'];
        $monthRow['present_count'] = (int) $monthRow['present_count'];
        $monthRow['absent_count'] = (int) $monthRow['absent_count'];
        $monthRow['late_count'] = (int) $monthRow['late_count'];
        $monthRow['excused_count'] = (int) $monthRow['excused_count'];
        $monthRow['attendance_percentage'] = attendance_percentage_from_counts(
            $monthRow['present_count'],
            $monthRow['absent_count'],
            $monthRow['late_count']
        );
    }
    unset($monthRow);

    if (!$isFaculty) {
        $dailyTrendEnd = $today;
        if ($analyticsToValue < $dailyTrendEnd) {
            $dailyTrendEnd = $analyticsToValue;
        }
        $dailyTrendStart = $today->modify('-13 days');
        if ($analyticsFromValue > $dailyTrendStart) {
            $dailyTrendStart = $analyticsFromValue;
        }

        if ($dailyTrendStart <= $dailyTrendEnd) {
            $dailyConditions = ['a.attendance_date >= ?', 'a.attendance_date <= ?'];
            $dailyParameters = [
                $dailyTrendStart->format('Y-m-d'),
                $dailyTrendEnd->format('Y-m-d'),
            ];
            if ($courseId !== null) {
                $dailyConditions[] = 'a.course_id = ?';
                $dailyParameters[] = $courseId;
            }
            if ($studentId !== null) {
                $dailyConditions[] = 'a.student_id = ?';
                $dailyParameters[] = $studentId;
            }
            $dailyScope = portal_course_scope_clause($conn, 'a.course_id');
            $dailyQuery = $conn->prepare(
                "SELECT a.attendance_date,
                        COUNT(*) AS total_records,
                        SUM(CASE WHEN a.status = 'Present' THEN 1 ELSE 0 END) AS present_count,
                        SUM(CASE WHEN a.status = 'Absent' THEN 1 ELSE 0 END) AS absent_count,
                        SUM(CASE WHEN a.status = 'Late' THEN 1 ELSE 0 END) AS late_count,
                        SUM(CASE WHEN a.status = 'Excused' THEN 1 ELSE 0 END) AS excused_count
                 FROM attendance a
                 WHERE " . implode(' AND ', $dailyConditions) . $dailyScope['sql'] . '
                 GROUP BY a.attendance_date
                 ORDER BY a.attendance_date'
            );
            $dailyQuery->execute(array_merge($dailyParameters, $dailyScope['parameters']));
            $dailyRowsByDate = [];
            foreach ($dailyQuery->fetchAll(PDO::FETCH_ASSOC) as $dailyRow) {
                $dailyRowsByDate[$dailyRow['attendance_date']] = $dailyRow;
                $dailyTrendHasRecords = true;
            }

            $dailyPeriod = new DatePeriod(
                $dailyTrendStart,
                new DateInterval('P1D'),
                $dailyTrendEnd->modify('+1 day')
            );
            foreach ($dailyPeriod as $dailyDate) {
                $dailyKey = $dailyDate->format('Y-m-d');
                $dailyRow = $dailyRowsByDate[$dailyKey] ?? [
                    'total_records' => 0,
                    'present_count' => 0,
                    'absent_count' => 0,
                    'late_count' => 0,
                    'excused_count' => 0,
                ];
                foreach (['total_records', 'present_count', 'absent_count', 'late_count', 'excused_count'] as $countField) {
                    $dailyRow[$countField] = (int) $dailyRow[$countField];
                }
                $dailyRow['attendance_date'] = $dailyKey;
                $dailyRow['attendance_percentage'] = attendance_percentage_from_counts(
                    $dailyRow['present_count'],
                    $dailyRow['absent_count'],
                    $dailyRow['late_count']
                );
                $dailyTrend[] = $dailyRow;
            }
        }
    }

    $courseScope = portal_course_scope_clause($conn, 'c.id');
    $courseAttendanceConditions = ['a.attendance_date >= ?', 'a.attendance_date <= ?'];
    $courseAttendanceParameters = [$analyticsFrom, $analyticsTo];
    if ($studentId !== null) {
        $courseAttendanceConditions[] = 'a.student_id = ?';
        $courseAttendanceParameters[] = $studentId;
    }
    $courseAttendanceJoin = implode(' AND ', $courseAttendanceConditions);
    $courseWhere = '';
    $courseParameters = [];
    if ($courseId !== null) {
        $courseWhere .= ' AND c.id = ?';
        $courseParameters[] = $courseId;
    }
    if ($studentId !== null) {
        $courseWhere .= ' AND EXISTS (
            SELECT 1 FROM course_enrollments ce
            WHERE ce.course_id = c.id AND ce.student_id = ?
        )';
        $courseParameters[] = $studentId;
    }
    $courseAnalyticsQuery = $conn->prepare(
        "SELECT c.id, c.course_code, c.course_name,
                COUNT(a.id) AS total_records,
                SUM(CASE WHEN a.status = 'Present' THEN 1 ELSE 0 END) AS present_count,
                SUM(CASE WHEN a.status = 'Absent' THEN 1 ELSE 0 END) AS absent_count,
                SUM(CASE WHEN a.status = 'Late' THEN 1 ELSE 0 END) AS late_count,
                SUM(CASE WHEN a.status = 'Excused' THEN 1 ELSE 0 END) AS excused_count
         FROM courses c
         LEFT JOIN attendance a
           ON a.course_id = c.id AND $courseAttendanceJoin
         WHERE 1 = 1$courseWhere" . $courseScope['sql'] . '
         GROUP BY c.id, c.course_code, c.course_name
         ORDER BY c.course_code'
    );
    $courseAnalyticsQuery->execute(array_merge(
        $courseAttendanceParameters,
        $courseParameters,
        $courseScope['parameters']
    ));
    $courseAnalytics = $courseAnalyticsQuery->fetchAll(PDO::FETCH_ASSOC);
    foreach ($courseAnalytics as &$courseRow) {
        $courseRow['total_records'] = (int) $courseRow['total_records'];
        $courseRow['present_count'] = (int) $courseRow['present_count'];
        $courseRow['absent_count'] = (int) $courseRow['absent_count'];
        $courseRow['late_count'] = (int) $courseRow['late_count'];
        $courseRow['excused_count'] = (int) $courseRow['excused_count'];
        $courseRow['attendance_percentage'] = attendance_percentage_from_counts(
            $courseRow['present_count'],
            $courseRow['absent_count'],
            $courseRow['late_count']
        );
    }
    unset($courseRow);

    $enrollmentScope = portal_course_scope_clause($conn, 'ce.course_id');
    $studentAttendanceJoin = ['a.attendance_date >= ?', 'a.attendance_date <= ?'];
    $studentAttendanceParameters = [$analyticsFrom, $analyticsTo];
    $studentWhere = '';
    $studentParameters = [];
    if ($courseId !== null) {
        $studentWhere .= ' AND ce.course_id = ?';
        $studentParameters[] = $courseId;
    }
    if ($studentId !== null) {
        $studentWhere .= ' AND s.id = ?';
        $studentParameters[] = $studentId;
    }
    $studentAnalyticsQuery = $conn->prepare(
        "SELECT s.id, s.roll_number, s.first_name, s.last_name,
                COUNT(a.id) AS total_records,
                SUM(CASE WHEN a.status = 'Present' THEN 1 ELSE 0 END) AS present_count,
                SUM(CASE WHEN a.status = 'Absent' THEN 1 ELSE 0 END) AS absent_count,
                SUM(CASE WHEN a.status = 'Late' THEN 1 ELSE 0 END) AS late_count,
                SUM(CASE WHEN a.status = 'Excused' THEN 1 ELSE 0 END) AS excused_count
         FROM course_enrollments ce
         JOIN students s ON s.id = ce.student_id
         LEFT JOIN attendance a
           ON a.student_id = ce.student_id
          AND a.course_id = ce.course_id
          AND " . implode(' AND ', $studentAttendanceJoin) . "
         WHERE 1 = 1$studentWhere" . $enrollmentScope['sql'] . '
         GROUP BY s.id, s.roll_number, s.first_name, s.last_name
         ORDER BY s.last_name, s.first_name, s.roll_number'
    );
    $studentAnalyticsQuery->execute(array_merge(
        $studentAttendanceParameters,
        $studentParameters,
        $enrollmentScope['parameters']
    ));
    $studentAnalytics = $studentAnalyticsQuery->fetchAll(PDO::FETCH_ASSOC);
    foreach ($studentAnalytics as &$studentRow) {
        $studentRow['total_records'] = (int) $studentRow['total_records'];
        $studentRow['present_count'] = (int) $studentRow['present_count'];
        $studentRow['absent_count'] = (int) $studentRow['absent_count'];
        $studentRow['late_count'] = (int) $studentRow['late_count'];
        $studentRow['excused_count'] = (int) $studentRow['excused_count'];
        $studentRow['attendance_percentage'] = attendance_percentage_from_counts(
            $studentRow['present_count'],
            $studentRow['absent_count'],
            $studentRow['late_count']
        );
    }
    unset($studentRow);

    $studentsBelowThreshold = array_values(array_filter(
        $studentAnalytics,
        static fn (array $studentRow): bool => $studentRow['attendance_percentage'] !== null
            && $studentRow['attendance_percentage'] < $attendanceThreshold
    ));
    $lowAttendanceAlertCount = count($studentsBelowThreshold);
    usort(
        $studentsBelowThreshold,
        static fn (array $left, array $right): int => ($left['attendance_percentage']
            <=> $right['attendance_percentage'])
            ?: strcmp($left['roll_number'], $right['roll_number'])
    );
    $studentsBelowThreshold = array_slice($studentsBelowThreshold, 0, 10);

    $topAttendanceStudents = array_values(array_filter(
        $studentAnalytics,
        static fn (array $studentRow): bool => $studentRow['attendance_percentage'] !== null
    ));
    usort(
        $topAttendanceStudents,
        static fn (array $left, array $right): int => ($right['attendance_percentage']
            <=> $left['attendance_percentage'])
            ?: strcmp($left['roll_number'], $right['roll_number'])
    );
    $topAttendanceStudents = array_slice($topAttendanceStudents, 0, 5);

    if (!$isFaculty) {
        $globalStatsQuery = $conn->prepare(
            'SELECT
                (SELECT COUNT(*) FROM students) AS total_students,
                (SELECT COUNT(*) FROM users WHERE role = ?) AS total_faculty,
                (SELECT COUNT(*) FROM courses) AS total_courses,
                (SELECT COUNT(*) FROM attendance) AS total_attendance'
        );
        $globalStatsQuery->execute(['faculty']);
        $globalStats = $globalStatsQuery->fetch(PDO::FETCH_ASSOC);
        if ($globalStats === false) {
            throw new RuntimeException('Dashboard overview query returned no result.');
        }

        $requestTableCheck = $conn->prepare(
            'SELECT COUNT(*)
             FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $requestTableCheck->execute(['student_requests']);
        $pendingRequestsReady = (int) $requestTableCheck->fetchColumn() === 1;
        if ($pendingRequestsReady) {
            $pendingRequestQuery = $conn->prepare(
                "SELECT COUNT(*)
                 FROM student_requests
                 WHERE status = 'Pending'"
            );
            $pendingRequestQuery->execute();
            $pendingRequestCount = (int) $pendingRequestQuery->fetchColumn();
        }
    } else {
        $facultyUserId = (int) $_SESSION['user_id'];
        $assignedCountQuery = $conn->prepare(
            "SELECT COUNT(*)
             FROM faculty_course_assignments a
             JOIN users u ON u.id = a.faculty_user_id
             WHERE a.faculty_user_id = ? AND u.role = 'faculty' AND u.is_active = 1"
        );
        $assignedCountQuery->execute([$facultyUserId]);
        $facultyStats['assigned_courses'] = (int) $assignedCountQuery->fetchColumn();

        $enrolledCountQuery = $conn->prepare(
            "SELECT COUNT(DISTINCT ce.student_id)
             FROM faculty_course_assignments a
             JOIN users u ON u.id = a.faculty_user_id
             JOIN course_enrollments ce ON ce.course_id = a.course_id
             WHERE a.faculty_user_id = ? AND u.role = 'faculty' AND u.is_active = 1"
        );
        $enrolledCountQuery->execute([$facultyUserId]);
        $facultyStats['enrolled_students'] = (int) $enrolledCountQuery->fetchColumn();

        $unmarkedCountQuery = $conn->prepare(
            "SELECT COUNT(*)
             FROM faculty_course_assignments a
             JOIN users u ON u.id = a.faculty_user_id
             JOIN course_enrollments ce ON ce.course_id = a.course_id
             LEFT JOIN attendance att
               ON att.student_id = ce.student_id
              AND att.course_id = ce.course_id
              AND att.attendance_date = ?
             WHERE a.faculty_user_id = ? AND u.role = 'faculty'
               AND u.is_active = 1 AND att.id IS NULL"
        );
        $unmarkedCountQuery->execute([$today->format('Y-m-d'), $facultyUserId]);
        $facultyStats['unmarked_students'] = (int) $unmarkedCountQuery->fetchColumn();

        $pendingRequestQuery = $conn->prepare(
            "SELECT COUNT(*)
             FROM student_requests r
             JOIN faculty_course_assignments a ON a.course_id = r.course_id
             JOIN users u ON u.id = a.faculty_user_id
             WHERE a.faculty_user_id = ? AND u.role = 'faculty'
               AND u.is_active = 1 AND r.status = 'Pending'"
        );
        $pendingRequestQuery->execute([$facultyUserId]);
        $facultyStats['pending_requests'] = (int) $pendingRequestQuery->fetchColumn();

        $auditCheck = $conn->prepare(
            'SELECT COUNT(*)
             FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $auditCheck->execute(['attendance_audit']);
        $auditReady = (int) $auditCheck->fetchColumn() === 1;
        if ($auditReady) {
            $reasonCheck = $conn->prepare(
                'SELECT COUNT(*)
                 FROM information_schema.columns
                 WHERE table_schema = DATABASE()
                   AND table_name = ? AND column_name = ?'
            );
            $reasonCheck->execute(['attendance_audit', 'change_reason']);
            $auditReasonReady = (int) $reasonCheck->fetchColumn() === 1;
            $reasonSelection = $auditReasonReady
                ? 'h.change_reason'
                : 'NULL AS change_reason';
            $activityQuery = $conn->prepare(
                'SELECT h.attendance_date, h.previous_status, h.new_status,
                        h.action_type, h.changed_at, ' . $reasonSelection . ',
                        s.first_name, s.last_name, c.course_code
                 FROM attendance_audit h
                 JOIN students s ON s.id = h.student_id
                 JOIN courses c ON c.id = h.course_id
                 WHERE h.course_id IN (
                     SELECT course_id
                     FROM faculty_course_assignments
                     WHERE faculty_user_id = ?
                 )
                 ORDER BY h.changed_at DESC, h.id DESC
                 LIMIT 5'
            );
            $activityQuery->execute([$facultyUserId]);
            $recentActivity = $activityQuery->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    $monthStart = $calendarMonth->format('Y-m-01');
    $nextMonthStart = $calendarMonth->modify('first day of next month')->format('Y-m-d');
    $calendarScope = portal_course_scope_clause($conn, 'course_id');
    $courseClause = ($courseId === null ? '' : ' AND course_id = ?') . $calendarScope['sql'];
    $calendarQuery = $conn->prepare(
        'SELECT attendance_date, COUNT(*) AS record_count
         FROM attendance
         WHERE attendance_date >= ? AND attendance_date < ?' . $courseClause . '
         GROUP BY attendance_date'
    );
    $calendarParameters = [$monthStart, $nextMonthStart];
    if ($courseId !== null) {
        $calendarParameters[] = $courseId;
    }
    $calendarParameters = array_merge($calendarParameters, $calendarScope['parameters']);
    $calendarQuery->execute($calendarParameters);
    foreach ($calendarQuery->fetchAll(PDO::FETCH_ASSOC) as $record) {
        $calendarRecords[$record['attendance_date']] = (int) $record['record_count'];
    }

    $summaryScope = portal_course_scope_clause($conn, 'course_id');
    $summaryClause = ($courseId === null ? '' : ' AND course_id = ?') . $summaryScope['sql'];
    $summaryQuery = $conn->prepare(
        'SELECT status, COUNT(*) AS status_count
         FROM attendance
         WHERE attendance_date = ?' . $summaryClause . '
         GROUP BY status'
    );
    $summaryParameters = [$selectedDate->format('Y-m-d')];
    if ($courseId !== null) {
        $summaryParameters[] = $courseId;
    }
    $summaryParameters = array_merge($summaryParameters, $summaryScope['parameters']);
    $summaryQuery->execute($summaryParameters);
    foreach ($summaryQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (array_key_exists($row['status'], $statusCounts)) {
            $statusCounts[$row['status']] = (int) $row['status_count'];
        }
    }
} catch (PDOException $e) {
    log_database_failure($e, 'Dashboard attendance data');
    $dataError = true;
} catch (RuntimeException $e) {
    error_log('Dashboard attendance data is unavailable.');
    $dataError = true;
}

$selectedCourseName = $isFaculty ? 'All assigned courses' : 'All courses';
if ($courseId !== null) {
    foreach ($courses as $course) {
        if ((int) $course['id'] === $courseId) {
            $selectedCourseName = $course['course_code'] . ' - ' . $course['course_name'];
            break;
        }
    }
}

$buildDashboardUrl = static function (
    string $month,
    string $date,
    ?int $selectedCourseId
) use ($analyticsFrom, $analyticsTo, $studentId): string {
    $parameters = [
        'month' => $month,
        'date' => $date,
        'from' => $analyticsFrom,
        'to' => $analyticsTo,
    ];
    if ($selectedCourseId !== null) {
        $parameters['course_id'] = $selectedCourseId;
    }
    if ($studentId !== null) {
        $parameters['student_id'] = $studentId;
    }
    return 'dashboard.php?' . http_build_query($parameters);
};

$firstDay = $calendarMonth->modify('first day of this month');
$daysInMonth = (int) $firstDay->format('t');
$leadingDays = (int) $firstDay->format('N') - 1;
$calendarCells = array_fill(0, $leadingDays, null);
for ($day = 1; $day <= $daysInMonth; $day++) {
    $calendarCells[] = $day;
}
while (count($calendarCells) % 7 !== 0) {
    $calendarCells[] = null;
}

render_admin_page_start($isFaculty ? 'Faculty Dashboard' : 'Admin Dashboard', 'dashboard');
?>
<?php foreach ($errors as $error): ?>
    <div class="notice info" role="status"><?= portal_escape($error) ?></div>
<?php endforeach; ?>
<?php if ($dataError): ?>
    <div class="notice error" role="alert">
        Dashboard data is temporarily unavailable. Please try again later.
    </div>
<?php endif; ?>

<section class="welcome-banner">
    <div>
        <p class="eyebrow"><?= portal_escape($today->format('l, F j, Y')) ?></p>
        <h2><?= $isFaculty ? 'Your attendance workspace' : 'College attendance overview' ?></h2>
        <p>Review daily attendance, explore the calendar, and open a course roster.</p>
    </div>
    <a class="button button-light" href="attendance.php?date=<?= portal_escape($selectedDate->format('Y-m-d')) ?><?= $courseId === null ? '' : '&amp;course_id=' . $courseId ?>">
        Manage attendance
    </a>
</section>

<?php if (!$isFaculty): ?>
<section class="overview-strip" aria-label="System totals">
    <article class="overview-card">
        <span class="overview-label">Students</span>
        <strong><?= $dataError || $globalStats === null ? 'Unavailable' : number_format((int) $globalStats['total_students']) ?></strong>
        <span class="overview-caption">Registered records</span>
    </article>
    <article class="overview-card">
        <span class="overview-label">Faculty</span>
        <strong><?= $dataError || $globalStats === null ? 'Unavailable' : number_format((int) $globalStats['total_faculty']) ?></strong>
        <span class="overview-caption">Enabled accounts</span>
    </article>
    <article class="overview-card">
        <span class="overview-label">Total attendance records</span>
        <strong><?= $dataError || $globalStats === null ? 'Unavailable' : number_format((int) $globalStats['total_attendance']) ?></strong>
        <span class="overview-caption">All saved records</span>
    </article>
    <article class="overview-card">
        <span class="overview-label">Courses</span>
        <strong><?= $dataError || $globalStats === null ? 'Unavailable' : number_format((int) $globalStats['total_courses']) ?></strong>
        <span class="overview-caption">Course catalog</span>
    </article>
</section>
<?php else: ?>
<section class="overview-strip faculty-overview" aria-label="Faculty summary">
    <article class="overview-card">
        <span class="overview-label">Assigned courses</span>
        <strong><?= $dataError ? 'Unavailable' : number_format($facultyStats['assigned_courses']) ?></strong>
        <span class="overview-caption">Admin-assigned courses</span>
    </article>
    <article class="overview-card">
        <span class="overview-label">Enrolled students</span>
        <strong><?= $dataError ? 'Unavailable' : number_format($facultyStats['enrolled_students']) ?></strong>
        <span class="overview-caption">Across assigned courses</span>
    </article>
    <article class="overview-card">
        <span class="overview-label">Today's unmarked</span>
        <strong><?= $dataError ? 'Unavailable' : number_format($facultyStats['unmarked_students']) ?></strong>
        <span class="overview-caption">Enrolled students without a mark</span>
    </article>
    <article class="overview-card">
        <span class="overview-label">Pending requests</span>
        <strong><?= $dataError ? 'Unavailable' : number_format($facultyStats['pending_requests']) ?></strong>
        <span class="overview-caption">Awaiting Admin review</span>
    </article>
</section>
<?php endif; ?>

<?php if (!$isFaculty): ?>
    <section class="dashboard-notifications" aria-label="Dashboard notifications">
        <a class="dashboard-notification" href="requests.php">
            <span>Pending student requests</span>
            <strong class="notification-badge">
                <?= $dataError || !$pendingRequestsReady ? '—' : number_format($pendingRequestCount) ?>
            </strong>
        </a>
        <a class="dashboard-notification" href="#low-attendance-alerts">
            <span>Low-attendance alerts</span>
            <strong class="notification-badge">
                <?= $dataError ? '—' : number_format($lowAttendanceAlertCount) ?>
            </strong>
        </a>
    </section>
<?php endif; ?>

<section class="panel analytics-panel">
    <div class="panel-heading">
        <div>
            <p class="eyebrow">Advanced analytics</p>
            <h2>Attendance overview</h2>
            <p class="muted">
                Recorded attendance from <?= portal_escape($analyticsFrom) ?> to <?= portal_escape($analyticsTo) ?>.
                Semester filters are not available because no semester relationship is defined.
            </p>
        </div>
    </div>
    <form class="filters analytics-filters" method="get" action="dashboard.php">
        <input type="hidden" name="date" value="<?= portal_escape($selectedDate->format('Y-m-d')) ?>">
        <input type="hidden" name="month" value="<?= portal_escape($calendarMonth->format('Y-m')) ?>">
        <div class="analytics-filter-field">
            <label for="analytics_from">From</label>
            <input id="analytics_from" type="date" name="from" value="<?= portal_escape($analyticsFrom) ?>" required>
        </div>
        <div class="analytics-filter-field">
            <label for="analytics_to">To</label>
            <input id="analytics_to" type="date" name="to" value="<?= portal_escape($analyticsTo) ?>" required>
        </div>
        <div class="analytics-filter-field">
            <label for="analytics_course">Course</label>
            <select id="analytics_course" name="course_id">
                <option value="">All <?= $isFaculty ? 'assigned courses' : 'courses' ?></option>
                <?php foreach ($courses as $course): ?>
                    <option value="<?= (int) $course['id'] ?>" <?= $courseId === (int) $course['id'] ? 'selected' : '' ?>>
                        <?= portal_escape($course['course_code'] . ' - ' . $course['course_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="analytics-filter-field">
            <label for="analytics_student">Student</label>
            <select id="analytics_student" name="student_id">
                <option value="">All students</option>
                <?php foreach ($studentOptions as $studentOption): ?>
                    <option value="<?= (int) $studentOption['id'] ?>" <?= $studentId === (int) $studentOption['id'] ? 'selected' : '' ?>>
                        <?= portal_escape($studentOption['roll_number'] . ' - ' . $studentOption['first_name'] . ' ' . $studentOption['last_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="button" type="submit">Apply filters</button>
        <a class="button secondary" href="dashboard.php">Clear</a>
    </form>
    <p class="muted analytics-threshold">
        Low-attendance threshold: <strong><?= portal_escape(number_format($attendanceThreshold, 1)) ?>%</strong>.
        Configure <code>ATTENDANCE_WARNING_THRESHOLD</code>; the default is 75%.
    </p>

    <?php if ($dataError || $analyticsTotals === null): ?>
        <div class="notice error" role="alert">Analytics are temporarily unavailable.</div>
    <?php else: ?>
        <div class="analytics-highlight">
            <div>
                <span class="overview-label">Overall attendance</span>
                <strong>
                    <?= $analyticsTotals['attendance_percentage'] === null
                        ? 'N/A'
                        : portal_escape(number_format($analyticsTotals['attendance_percentage'], 1)) . '%' ?>
                </strong>
            </div>
            <p class="muted">
                <?= number_format($analyticsTotals['total_records']) ?> records match the selected filters.
                Present and Late count as attended. Excused records are excluded from the denominator.
                Missing attendance records are not treated as absent.
            </p>
        </div>
        <div class="status-cards analytics-status-cards" aria-label="Attendance status breakdown">
            <?php foreach ([
                'Present' => ['present', 'present_count'],
                'Absent' => ['absent', 'absent_count'],
                'Late' => ['late', 'late_count'],
                'Excused' => ['excused', 'excused_count'],
            ] as $status => [$tone, $field]): ?>
                <article class="status-card status-<?= $tone ?>">
                    <span class="status-label"><?= $status ?></span>
                    <strong><?= number_format($analyticsTotals[$field]) ?></strong>
                    <span class="status-caption">of <?= number_format($analyticsTotals['total_records']) ?> records</span>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<div class="analytics-grid">
    <section class="panel">
        <h2>Monthly attendance trend</h2>
        <p class="muted">Attendance rate by month within the selected filters.</p>
        <?php if ($dataError): ?>
            <p class="notice error" role="alert">Monthly trend is unavailable.</p>
        <?php elseif ($monthlyTrend === []): ?>
            <p class="muted top-gap">No recorded attendance matches this date range.</p>
        <?php else: ?>
            <div class="analytics-chart" role="list" aria-label="Monthly attendance percentage trend">
                <?php foreach ($monthlyTrend as $monthRow): ?>
                    <?php
                    $monthRate = $monthRow['attendance_percentage'];
                    $monthLabel = DateTimeImmutable::createFromFormat('!Y-m-d', $monthRow['month_key'] . '-01')
                        ->format('M Y');
                    ?>
                    <div class="analytics-chart-column" role="listitem">
                        <div class="analytics-chart-track">
                            <?php if ($monthRate !== null): ?>
                                <span class="analytics-chart-bar"
                                    style="height: <?= portal_escape((string) $monthRate) ?>%"
                                    title="<?= portal_escape(number_format($monthRate, 1)) ?>%"></span>
                            <?php endif; ?>
                        </div>
                        <strong><?= $monthRate === null ? 'N/A' : portal_escape(number_format($monthRate, 1)) . '%' ?></strong>
                        <span><?= portal_escape($monthLabel) ?></span>
                        <small><?= number_format($monthRow['total_records']) ?> records</small>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="panel">
        <h2>Course-wise comparison</h2>
        <p class="muted">Attendance percentages are based on recorded statuses.</p>
        <?php if ($dataError): ?>
            <p class="notice error" role="alert">Course analytics are unavailable.</p>
        <?php elseif ($courseAnalytics === []): ?>
            <p class="muted top-gap">No courses are available for this account.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead>
                        <tr><th>Course</th><th>Records</th><th>Present</th><th>Absent</th><th>Late</th><th>Excused</th><th>Attendance</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($courseAnalytics as $courseRow): ?>
                            <tr>
                                <td><?= portal_escape($courseRow['course_code'] . ' - ' . $courseRow['course_name']) ?></td>
                                <td><?= number_format($courseRow['total_records']) ?></td>
                                <td><?= number_format($courseRow['present_count']) ?></td>
                                <td><?= number_format($courseRow['absent_count']) ?></td>
                                <td><?= number_format($courseRow['late_count']) ?></td>
                                <td><?= number_format($courseRow['excused_count']) ?></td>
                                <td>
                                    <?php if ($courseRow['attendance_percentage'] === null): ?>
                                        N/A
                                    <?php else: ?>
                                        <?= portal_escape(number_format($courseRow['attendance_percentage'], 1)) ?>%
                                        <progress max="100" value="<?= portal_escape((string) $courseRow['attendance_percentage']) ?>"
                                            aria-label="<?= portal_escape($courseRow['course_code']) ?> attendance rate"></progress>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php if (!$isFaculty): ?>
    <section class="panel">
        <div class="panel-heading">
            <div>
                <p class="eyebrow">Daily trend</p>
                <h2>Attendance over the last 14 days</h2>
                <p class="muted">Uses the selected course, student, and date filters.</p>
            </div>
        </div>
        <?php if ($dataError): ?>
            <p class="notice error" role="alert">Daily attendance trend is temporarily unavailable.</p>
        <?php elseif (!$dailyTrendHasRecords): ?>
            <p class="muted">No attendance records match this period and filter.</p>
        <?php else: ?>
            <div class="analytics-chart daily-attendance-chart" role="list" aria-label="Daily attendance percentage for up to 14 days">
                <?php foreach ($dailyTrend as $dailyRow): ?>
                    <?php
                    $dailyRate = $dailyRow['attendance_percentage'];
                    $dailyDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dailyRow['attendance_date']);
                    $dailyLabel = $dailyDate->format('M j');
                    ?>
                    <div class="analytics-chart-column" role="listitem">
                        <div class="analytics-chart-track">
                            <?php if ($dailyRate !== null): ?>
                                <span class="analytics-chart-bar"
                                    style="height: <?= portal_escape((string) $dailyRate) ?>%"
                                    title="<?= portal_escape(number_format($dailyRate, 1)) ?>%"></span>
                            <?php endif; ?>
                        </div>
                        <strong><?= $dailyRate === null ? 'N/A' : portal_escape(number_format($dailyRate, 1)) . '%' ?></strong>
                        <span><?= portal_escape($dailyLabel) ?></span>
                        <small><?= number_format($dailyRow['total_records']) ?> records</small>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>

<div class="analytics-grid">
    <section class="panel" id="low-attendance-alerts">
        <h2>Students below <?= portal_escape(number_format($attendanceThreshold, 1)) ?>%</h2>
        <p class="muted">Students with recorded, non-excused attendance in the selected range.</p>
        <?php if ($dataError): ?>
            <p class="notice error" role="alert">Student analytics are unavailable.</p>
        <?php elseif ($studentsBelowThreshold === []): ?>
            <p class="muted top-gap">No students with recorded attendance are below this threshold.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead><tr><th>Student</th><th>Present</th><th>Absent</th><th>Late</th><th>Excused</th><th>Attendance</th></tr></thead>
                    <tbody>
                        <?php foreach ($studentsBelowThreshold as $studentRow): ?>
                            <tr>
                                <td><?= portal_escape($studentRow['first_name'] . ' ' . $studentRow['last_name']) ?><br><?= portal_escape($studentRow['roll_number']) ?></td>
                                <td><?= number_format($studentRow['present_count']) ?></td>
                                <td><?= number_format($studentRow['absent_count']) ?></td>
                                <td><?= number_format($studentRow['late_count']) ?></td>
                                <td><?= number_format($studentRow['excused_count']) ?></td>
                                <td><?= portal_escape(number_format($studentRow['attendance_percentage'], 1)) ?>%</td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="panel">
        <h2>Top attendance students</h2>
        <p class="muted">Ranked by recorded attendance rate in the selected range.</p>
        <?php if ($dataError): ?>
            <p class="notice error" role="alert">Student analytics are unavailable.</p>
        <?php elseif ($topAttendanceStudents === []): ?>
            <p class="muted top-gap">No students have recorded attendance in this date range.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="admin-table">
                    <thead><tr><th>Student</th><th>Records</th><th>Attendance</th></tr></thead>
                    <tbody>
                        <?php foreach ($topAttendanceStudents as $studentRow): ?>
                            <tr>
                                <td><?= portal_escape($studentRow['first_name'] . ' ' . $studentRow['last_name']) ?><br><?= portal_escape($studentRow['roll_number']) ?></td>
                                <td><?= number_format($studentRow['total_records']) ?></td>
                                <td><?= portal_escape(number_format($studentRow['attendance_percentage'], 1)) ?>%</td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<section class="panel dashboard-panel">
    <div class="panel-heading">
        <div>
            <p class="eyebrow">Daily attendance</p>
            <h2>Attendance summary</h2>
            <p class="muted"><?= portal_escape($selectedDate->format('l, F j, Y')) ?> <span class="dot-separator">•</span> <?= portal_escape($selectedCourseName) ?></p>
        </div>
        <form class="course-filter" method="get" action="dashboard.php">
            <input type="hidden" name="month" value="<?= portal_escape($calendarMonth->format('Y-m')) ?>">
            <input type="hidden" name="date" value="<?= portal_escape($selectedDate->format('Y-m-d')) ?>">
            <input type="hidden" name="from" value="<?= portal_escape($analyticsFrom) ?>">
            <input type="hidden" name="to" value="<?= portal_escape($analyticsTo) ?>">
            <?php if ($studentId !== null): ?>
                <input type="hidden" name="student_id" value="<?= $studentId ?>">
            <?php endif; ?>
            <label class="sr-only" for="dashboard_course">Filter by course</label>
            <select id="dashboard_course" name="course_id" aria-label="Filter dashboard by course">
                <option value=""><?= $isFaculty ? 'All assigned courses' : 'All courses' ?></option>
                <?php foreach ($courses as $course): ?>
                    <option value="<?= (int) $course['id'] ?>" <?= $courseId === (int) $course['id'] ? 'selected' : '' ?>>
                        <?= portal_escape($course['course_code'] . ' - ' . $course['course_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="button">Apply</button>
        </form>
    </div>
    <div class="status-cards">
        <?php foreach ([
            'Present' => 'present',
            'Absent' => 'absent',
            'Late' => 'late',
            'Excused' => 'excused',
        ] as $status => $tone): ?>
            <article class="status-card status-<?= $tone ?>">
                <span class="status-label"><?= $status ?></span>
                <strong><?= $dataError ? '—' : number_format($statusCounts[$status]) ?></strong>
                <span class="status-caption">records</span>
            </article>
        <?php endforeach; ?>
    </div>
</section>

<div class="dashboard-columns">
    <section class="panel calendar-panel">
        <div class="panel-heading calendar-heading">
            <div>
                <p class="eyebrow">Monthly view</p>
                <h2><?= portal_escape($calendarMonth->format('F Y')) ?></h2>
            </div>
            <nav class="calendar-nav" aria-label="Calendar month navigation">
                <a href="<?= portal_escape($buildDashboardUrl(
                    $calendarMonth->modify('-1 month')->format('Y-m'),
                    $calendarMonth->modify('-1 month')->format('Y-m-01'),
                    $courseId
                )) ?>" aria-label="Previous month">‹</a>
                <a href="<?= portal_escape($buildDashboardUrl(
                    $calendarMonth->modify('+1 month')->format('Y-m'),
                    $calendarMonth->modify('+1 month')->format('Y-m-01'),
                    $courseId
                )) ?>" aria-label="Next month">›</a>
            </nav>
        </div>
        <div class="calendar-grid" role="grid" aria-label="<?= portal_escape($calendarMonth->format('F Y')) ?>">
            <?php foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $weekday): ?>
                <span class="calendar-weekday" role="columnheader"><?= $weekday ?></span>
            <?php endforeach; ?>
            <?php foreach ($calendarCells as $day): ?>
                <?php if ($day === null): ?>
                    <span class="calendar-empty" aria-hidden="true"></span>
                <?php else: ?>
                    <?php
                    $dateValue = $calendarMonth->setDate(
                        (int) $calendarMonth->format('Y'),
                        (int) $calendarMonth->format('n'),
                        $day
                    )->format('Y-m-d');
                    $recordCount = $calendarRecords[$dateValue] ?? 0;
                    $classes = ['calendar-day'];
                    if ($dateValue === $today->format('Y-m-d')) {
                        $classes[] = 'is-today';
                    }
                    if ($dateValue === $selectedDate->format('Y-m-d')) {
                        $classes[] = 'is-selected';
                    }
                    if ($recordCount > 0) {
                        $classes[] = 'has-attendance';
                    }
                    ?>
                    <a
                        class="<?= implode(' ', $classes) ?>"
                        href="<?= portal_escape($buildDashboardUrl($calendarMonth->format('Y-m'), $dateValue, $courseId)) ?>"
                        role="gridcell"
                        <?= $dateValue === $today->format('Y-m-d') ? 'aria-current="date"' : '' ?>
                        aria-label="<?= portal_escape($calendarMonth->setDate(
                            (int) $calendarMonth->format('Y'),
                            (int) $calendarMonth->format('n'),
                            $day
                        )->format('l, F j, Y')) ?>, <?= $recordCount ?> attendance records"
                    >
                        <span><?= $day ?></span>
                        <?php if ($recordCount > 0): ?>
                            <span class="calendar-indicator"><?= number_format($recordCount) ?></span>
                        <?php endif; ?>
                    </a>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <div class="calendar-legend">
            <span><i class="legend-dot today-dot"></i> Today</span>
            <span><i class="legend-dot attendance-dot"></i> Attendance records</span>
        </div>
    </section>

    <section class="panel selected-date-panel">
        <p class="eyebrow">Selected day</p>
        <h2><?= portal_escape($selectedDate->format('F j')) ?></h2>
        <p class="muted"><?= portal_escape($selectedDate->format('l, Y')) ?></p>
        <div class="date-detail">
            <span>Attendance records</span>
            <strong><?= $dataError ? 'Unavailable' : number_format(array_sum($statusCounts)) ?></strong>
        </div>
        <p class="date-note">
            Calendar markers and summary counts are read from saved attendance records for the selected course and date.
        </p>
        <div class="form-actions">
            <a class="button" href="attendance.php?date=<?= portal_escape($selectedDate->format('Y-m-d')) ?><?= $courseId === null ? '' : '&amp;course_id=' . $courseId ?>">Open roster</a>
            <a class="button secondary" href="reports.php?report=monthly&amp;month=<?= portal_escape($calendarMonth->format('Y-m')) ?><?= $courseId === null ? '' : '&amp;course_id=' . $courseId ?>">Monthly report</a>
        </div>
    </section>
</div>
<?php if ($isFaculty): ?>
<section class="panel">
    <div class="panel-heading">
        <div>
            <p class="eyebrow">Recent changes</p>
            <h2>Attendance activity</h2>
        </div>
        <a class="button secondary" href="reports.php?report=daily">Open reports</a>
    </div>
    <?php if (!$auditReady): ?>
        <p class="muted">Activity history will be available after the approved attendance-audit migration is applied.</p>
    <?php elseif ($recentActivity === []): ?>
        <p class="muted">No attendance changes have been recorded for your assigned courses.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="admin-table">
                <thead>
                    <tr><th>Date</th><th>Student</th><th>Course</th><th>Change</th><th>Reason</th><th>Recorded</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($recentActivity as $activity): ?>
                        <tr>
                            <td><?= portal_escape($activity['attendance_date']) ?></td>
                            <td><?= portal_escape($activity['first_name'] . ' ' . $activity['last_name']) ?></td>
                            <td><?= portal_escape($activity['course_code']) ?></td>
                            <td>
                                <?= portal_escape($activity['previous_status'] ?? '—') ?>
                                →
                                <?= portal_escape($activity['new_status'] ?? '—') ?>
                                <small><?= portal_escape(ucwords(str_replace('_', ' ', $activity['action_type']))) ?></small>
                            </td>
                            <td><?= portal_escape($activity['change_reason'] ?? '—') ?></td>
                            <td><?= portal_escape($activity['changed_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php endif; ?>
<?php render_admin_page_end(); ?>
