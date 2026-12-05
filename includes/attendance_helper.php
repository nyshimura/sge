<?php
// includes/attendance_helper.php

/**
 * Retorna as datas de aula programadas (nos últimos $daysBack dias até hoje)
 * em que ainda NÃO há chamada registrada para o curso.
 */
function getPendingAttendanceDates(PDO $pdo, array $course, int $daysBack = 30): array {
    $scheduleData = json_decode($course['schedule_json'] ?? '[]', true);
    if (!is_array($scheduleData) || empty($scheduleData)) {
        return [];
    }

    $allowedDays = [];
    foreach ($scheduleData as $s) {
        if (!empty($s['day_id'])) {
            $allowedDays[] = $s['day_id'];
        }
    }
    if (empty($allowedDays)) {
        return [];
    }

    // Só considera datas a partir da criação do curso (ou no máximo $daysBack dias atrás)
    $lookbackStart = date('Y-m-d', strtotime("-{$daysBack} days"));
    $courseCreated = !empty($course['created_at']) ? date('Y-m-d', strtotime($course['created_at'])) : $lookbackStart;
    $startDate = max($lookbackStart, $courseCreated);
    $today = date('Y-m-d');

    if ($startDate > $today) {
        return [];
    }

    // Busca recessos no intervalo
    $recesses = [];
    try {
        $stmtRec = $pdo->prepare("SELECT start_date, end_date FROM school_recess WHERE end_date >= ? AND start_date <= ?");
        $stmtRec->execute([$startDate, $today]);
        $recesses = $stmtRec->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}

    // Busca datas já registradas em attendance
    $recordedDates = [];
    try {
        $stmtAtt = $pdo->prepare("SELECT DISTINCT date FROM attendance WHERE courseId = ? AND date >= ? AND date <= ?");
        $stmtAtt->execute([(int)$course['id'], $startDate, $today]);
        $recordedDates = array_flip($stmtAtt->fetchAll(PDO::FETCH_COLUMN));
    } catch (Exception $e) {}

    $daysMap = [0 => 'dom', 1 => 'seg', 2 => 'ter', 3 => 'qua', 4 => 'qui', 5 => 'sex', 6 => 'sab'];
    $pending = [];

    $cursor = new DateTime($today);
    $limit = new DateTime($startDate);

    while ($cursor >= $limit) {
        $dStr = $cursor->format('Y-m-d');
        $slug = $daysMap[(int)$cursor->format('w')];

        if (in_array($slug, $allowedDays, true) && !isset($recordedDates[$dStr])) {
            $inRecess = false;
            foreach ($recesses as $r) {
                if ($dStr >= $r['start_date'] && $dStr <= $r['end_date']) {
                    $inRecess = true;
                    break;
                }
            }
            if (!$inRecess) {
                $pending[] = $dStr;
            }
        }
        $cursor->modify('-1 day');
    }

    return $pending;
}

/**
 * Retorna as datas de aula programadas em um mês/ano específico (até hoje)
 * em que ainda NÃO há chamada registrada para o curso.
 */
function getPendingAttendanceDatesForMonth(PDO $pdo, array $course, int $month, int $year): array {
    $scheduleData = json_decode($course['schedule_json'] ?? '[]', true);
    if (!is_array($scheduleData) || empty($scheduleData)) {
        return [];
    }

    $allowedDays = [];
    foreach ($scheduleData as $s) {
        if (!empty($s['day_id'])) {
            $allowedDays[] = $s['day_id'];
        }
    }
    if (empty($allowedDays)) {
        return [];
    }

    $monthStart = sprintf('%04d-%02d-01', $year, $month);
    $monthEnd = date('Y-m-t', strtotime($monthStart));
    $today = date('Y-m-d');
    $endDate = ($monthEnd < $today) ? $monthEnd : $today;

    $courseCreated = !empty($course['created_at']) ? date('Y-m-d', strtotime($course['created_at'])) : $monthStart;
    $startDate = max($monthStart, $courseCreated);

    if ($startDate > $endDate) {
        return [];
    }

    $recesses = [];
    try {
        $stmtRec = $pdo->prepare("SELECT start_date, end_date FROM school_recess WHERE end_date >= ? AND start_date <= ?");
        $stmtRec->execute([$startDate, $endDate]);
        $recesses = $stmtRec->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}

    $recordedDates = [];
    try {
        $stmtAtt = $pdo->prepare("SELECT DISTINCT date FROM attendance WHERE courseId = ? AND date >= ? AND date <= ?");
        $stmtAtt->execute([(int)$course['id'], $startDate, $endDate]);
        $recordedDates = array_flip($stmtAtt->fetchAll(PDO::FETCH_COLUMN));
    } catch (Exception $e) {}

    $daysMap = [0 => 'dom', 1 => 'seg', 2 => 'ter', 3 => 'qua', 4 => 'qui', 5 => 'sex', 6 => 'sab'];
    $pending = [];

    $cursor = new DateTime($endDate);
    $limit = new DateTime($startDate);

    while ($cursor >= $limit) {
        $dStr = $cursor->format('Y-m-d');
        $slug = $daysMap[(int)$cursor->format('w')];

        if (in_array($slug, $allowedDays, true) && !isset($recordedDates[$dStr])) {
            $inRecess = false;
            foreach ($recesses as $r) {
                if ($dStr >= $r['start_date'] && $dStr <= $r['end_date']) {
                    $inRecess = true;
                    break;
                }
            }
            if (!$inRecess) {
                $pending[] = $dStr;
            }
        }
        $cursor->modify('-1 day');
    }

    return $pending;
}

/**
 * Gera períodos letivos ('aula', 'semanal' ou 'quinzenal') entre $startDate e $endDate
 * excluindo férias e recessos cadastrados em school_recess.
 */
function getAcademicPeriodsExcludingRecess(PDO $pdo, string $startDate, string $endDate, string $mode = 'semanal', ?array $course = null): array {
    $recesses = [];
    try {
        $stmtRec = $pdo->prepare("SELECT start_date, end_date FROM school_recess WHERE end_date >= ? AND start_date <= ?");
        $stmtRec->execute([$startDate, $endDate]);
        $recesses = $stmtRec->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}

    $isRecess = function(string $d) use ($recesses): bool {
        foreach ($recesses as $r) {
            if ($d >= $r['start_date'] && $d <= $r['end_date']) return true;
        }
        return false;
    };

    $periods = [];
    $start = new DateTime($startDate);
    $end = new DateTime($endDate);
    if ($start > $end) return [];

    if ($mode === 'aula') {
        $allowedDays = [];
        if ($course && !empty($course['schedule_json'])) {
            $sched = json_decode($course['schedule_json'], true);
            if (is_array($sched)) {
                foreach ($sched as $s) {
                    if (!empty($s['day_id'])) $allowedDays[] = $s['day_id'];
                }
            }
        }
        $daysMap = [0 => 'dom', 1 => 'seg', 2 => 'ter', 3 => 'qua', 4 => 'qui', 5 => 'sex', 6 => 'sab'];
        $cursor = clone $start;
        while ($cursor <= $end) {
            $dStr = $cursor->format('Y-m-d');
            $slug = $daysMap[(int)$cursor->format('w')];
            if ((empty($allowedDays) || in_array($slug, $allowedDays, true)) && !$isRecess($dStr)) {
                $periods[] = [
                    'label' => 'Aula ' . $cursor->format('d/m'),
                    'start_date' => $dStr,
                    'end_date' => $dStr
                ];
            }
            $cursor->modify('+1 day');
        }
        return $periods;
    }

    $stepDays = ($mode === 'quinzenal') ? 14 : 7;
    $idx = 1;
    $cursor = clone $start;
    while ($cursor <= $end) {
        $pStart = clone $cursor;
        $pEnd = (clone $cursor)->modify('+' . ($stepDays - 1) . ' days');
        if ($pEnd > $end) $pEnd = clone $end;

        // Verifica se há ao menos 1 dia útil (não recesso) no período
        $hasValidDay = false;
        $chk = clone $pStart;
        while ($chk <= $pEnd) {
            if (!$isRecess($chk->format('Y-m-d'))) {
                $hasValidDay = true;
                break;
            }
            $chk->modify('+1 day');
        }

        if ($hasValidDay) {
            $prefix = ($mode === 'quinzenal') ? 'Quinzena ' : 'Semana ';
            $periods[] = [
                'label' => $prefix . $idx . ' (' . $pStart->format('d/m') . ' a ' . $pEnd->format('d/m') . ')',
                'start_date' => $pStart->format('Y-m-d'),
                'end_date' => $pEnd->format('Y-m-d')
            ];
            $idx++;
        }

        $cursor->modify('+' . $stepDays . ' days');
    }

    return $periods;
}
?>
