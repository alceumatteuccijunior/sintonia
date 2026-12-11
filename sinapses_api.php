<?php
session_start();
date_default_timezone_set('America/Sao_Paulo');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

function sinapsesRespond(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!isset($_SESSION['user_id']) || !in_array($_SESSION['user_role'] ?? '', ['admin', 'teacher'], true)) {
    sinapsesRespond(['success' => false, 'error' => 'Acesso restrito a professores e gestores.'], 403);
}

require_once __DIR__ . '/config.php';
$pdo = getPDOConnection(true);
$userId = (int) $_SESSION['user_id'];
$role = (string) $_SESSION['user_role'];
$unitId = (int) ($_SESSION['unit_id'] ?? 0);
$action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? 'overview'));

function sinapsesCanSeeUnit(string $role, int $unitId, int $targetUnitId): bool
{
    return $role === 'admin' || ($unitId > 0 && $unitId === $targetUnitId);
}

function sinapsesRequireCsrf(): void
{
    $expected = (string) ($_SESSION['sinapses_csrf'] ?? '');
    $received = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? '');
    if ($expected === '' || $received === '' || !hash_equals($expected, $received)) {
        sinapsesRespond(['success' => false, 'error' => 'A sessão expirou. Atualize a página e tente novamente.'], 403);
    }
}

function sinapsesFetchUnit(PDO $pdo, int $unitId): ?array
{
    $stmt = $pdo->prepare('SELECT id, name, regional_id FROM units WHERE id = ?');
    $stmt->execute([$unitId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function sinapsesClassPerformance(PDO $pdo, int $unitId, ?int $courseId = null): array
{
    $sql = "
        SELECT c.id AS class_id, c.name AS class_name, c.unit_id, c.course_id,
               co.name AS course_name,
               COUNT(DISTINCT cs.student_id) AS student_count,
               COUNT(DISTINCT s.id) AS sprint_count,
               COUNT(sa.id) AS answer_count,
               COALESCE(SUM(CASE WHEN sa.is_correct = 1 THEN 1 ELSE 0 END), 0) AS correct_count
        FROM classes c
        JOIN courses co ON co.id = c.course_id
        LEFT JOIN class_students cs ON cs.class_id = c.id
        LEFT JOIN sprints s ON s.class_id = c.id
             AND s.teacher_id IS NOT NULL
             AND s.status <> 'draft'
             AND s.name NOT LIKE 'DUELO|%'
             AND s.name NOT LIKE 'Missão de Treinamento%'
        LEFT JOIN sprint_questions sq ON sq.sprint_id = s.id
        LEFT JOIN student_answers sa ON sa.sprint_id = s.id
             AND sa.question_id = sq.question_id
             AND sa.student_id = cs.student_id
        WHERE 1 = 1
    ";
    $params = [];
    if ($unitId > 0) {
        $sql .= ' AND c.unit_id = ?';
        $params[] = $unitId;
    }
    if ($courseId !== null) {
        $sql .= ' AND c.course_id = ?';
        $params[] = $courseId;
    }
    $sql .= ' GROUP BY c.id, c.name, c.unit_id, c.course_id, co.name ORDER BY co.name, c.name';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['student_count'] = (int) $row['student_count'];
        $row['sprint_count'] = (int) $row['sprint_count'];
        $row['answer_count'] = (int) $row['answer_count'];
        $row['correct_count'] = (int) $row['correct_count'];
        $row['accuracy'] = $row['answer_count'] > 0
            ? round(($row['correct_count'] / $row['answer_count']) * 100, 1)
            : null;
    }
    unset($row);
    return $rows;
}

try {
    if ($role === 'teacher' && $unitId <= 0) {
        sinapsesRespond(['success' => false, 'error' => 'Seu usuário ainda não está vinculado a uma unidade.'], 403);
    }

    if ($action === 'overview') {
        if ($role === 'admin') {
            $stmt = $pdo->query("
                SELECT r.id, r.name,
                       COUNT(DISTINCT u.id) AS unit_count,
                       COUNT(DISTINCT c.id) AS class_count,
                       COUNT(DISTINCT c.course_id) AS course_count,
                       COUNT(DISTINCT cs.student_id) AS student_count
                FROM regionals r
                LEFT JOIN units u ON u.regional_id = r.id
                LEFT JOIN classes c ON c.unit_id = u.id
                LEFT JOIN class_students cs ON cs.class_id = c.id
                GROUP BY r.id, r.name
                ORDER BY r.name
            ");
            $nodes = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($nodes as &$node) {
                $node['id'] = (int) $node['id'];
                $node['unit_count'] = (int) $node['unit_count'];
                $node['class_count'] = (int) $node['class_count'];
                $node['course_count'] = (int) $node['course_count'];
                $node['student_count'] = (int) $node['student_count'];
                $node['type'] = 'regional';
            }
            unset($node);
            sinapsesRespond([
                'success' => true,
                'scope' => 'network',
                'title' => 'Rede SENAI',
                'nodes' => $nodes,
                'summary' => [
                    'regions' => count($nodes),
                    'units' => array_sum(array_column($nodes, 'unit_count')),
                    'classes' => array_sum(array_column($nodes, 'class_count')),
                    'students' => array_sum(array_column($nodes, 'student_count'))
                ]
            ]);
        }

        $stmt = $pdo->prepare("
            SELECT u.id, u.name, u.regional_id, r.name AS regional_name,
                   COUNT(DISTINCT c.id) AS class_count,
                   COUNT(DISTINCT c.course_id) AS course_count,
                   COUNT(DISTINCT cs.student_id) AS student_count
            FROM units u
            JOIN regionals r ON r.id = u.regional_id
            LEFT JOIN classes c ON c.unit_id = u.id
            LEFT JOIN class_students cs ON cs.class_id = c.id
            WHERE u.id = ?
            GROUP BY u.id, u.name, u.regional_id, r.name
        ");
        $stmt->execute([$unitId]);
        $unit = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$unit) {
            sinapsesRespond(['success' => false, 'error' => 'A unidade vinculada ao usuário não foi encontrada.'], 404);
        }
        $node = [
            'id' => (int) $unit['id'],
            'name' => $unit['name'],
            'regional_id' => (int) $unit['regional_id'],
            'regional_name' => $unit['regional_name'],
            'class_count' => (int) $unit['class_count'],
            'course_count' => (int) $unit['course_count'],
            'student_count' => (int) $unit['student_count'],
            'type' => 'unit'
        ];
        sinapsesRespond([
            'success' => true,
            'scope' => 'unit',
            'title' => $unit['name'],
            'nodes' => [$node],
            'summary' => [
                'units' => 1,
                'courses' => (int) $unit['course_count'],
                'classes' => (int) $unit['class_count'],
                'students' => (int) $unit['student_count']
            ]
        ]);
    }

    if ($action === 'regional') {
        $regionalId = (int) ($_GET['id'] ?? 0);
        if ($regionalId <= 0) {
            sinapsesRespond(['success' => false, 'error' => 'Regional inválida.'], 400);
        }
        if ($role !== 'admin') {
            sinapsesRespond(['success' => false, 'error' => 'Visão da rede disponível apenas para gestores.'], 403);
        }
        $stmt = $pdo->prepare("
            SELECT u.id, u.name, u.regional_id,
                   COUNT(DISTINCT c.id) AS class_count,
                   COUNT(DISTINCT c.course_id) AS course_count,
                   COUNT(DISTINCT cs.student_id) AS student_count
            FROM units u
            LEFT JOIN classes c ON c.unit_id = u.id
            LEFT JOIN class_students cs ON cs.class_id = c.id
            WHERE u.regional_id = ?
            GROUP BY u.id, u.name, u.regional_id
            ORDER BY u.name
        ");
        $stmt->execute([$regionalId]);
        $nodes = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($nodes as &$node) {
            $node['id'] = (int) $node['id'];
            $node['regional_id'] = (int) $node['regional_id'];
            $node['class_count'] = (int) $node['class_count'];
            $node['course_count'] = (int) $node['course_count'];
            $node['student_count'] = (int) $node['student_count'];
            $node['type'] = 'unit';
        }
        unset($node);
        $stmtName = $pdo->prepare('SELECT name FROM regionals WHERE id = ?');
        $stmtName->execute([$regionalId]);
        $name = $stmtName->fetchColumn();
        if ($name === false) {
            sinapsesRespond(['success' => false, 'error' => 'Regional não encontrada.'], 404);
        }
        sinapsesRespond([
            'success' => true,
            'scope' => 'regional',
            'title' => $name,
            'parent' => ['type' => 'regional', 'id' => $regionalId, 'name' => $name],
            'nodes' => $nodes,
            'summary' => ['units' => count($nodes), 'classes' => array_sum(array_column($nodes, 'class_count')), 'students' => array_sum(array_column($nodes, 'student_count'))]
        ]);
    }

    if ($action === 'unit') {
        $targetUnitId = (int) ($_GET['id'] ?? 0);
        if ($targetUnitId <= 0 || !sinapsesCanSeeUnit($role, $unitId, $targetUnitId)) {
            sinapsesRespond(['success' => false, 'error' => 'Unidade indisponível.'], 403);
        }
        $unit = sinapsesFetchUnit($pdo, $targetUnitId);
        if (!$unit) {
            sinapsesRespond(['success' => false, 'error' => 'Unidade não encontrada.'], 404);
        }
        $classRows = sinapsesClassPerformance($pdo, $targetUnitId);
        $courses = [];
        foreach ($classRows as $classRow) {
            $courseKey = (string) $classRow['course_id'];
            if (!isset($courses[$courseKey])) {
                $courses[$courseKey] = [
                    'id' => (int) $classRow['course_id'],
                    'name' => $classRow['course_name'],
                    'type' => 'course',
                    'class_count' => 0,
                    'student_count' => 0,
                    'sprint_count' => 0,
                    'answer_count' => 0,
                    'correct_count' => 0,
                    'classes' => []
                ];
            }
            $courses[$courseKey]['class_count']++;
            $courses[$courseKey]['student_count'] += $classRow['student_count'];
            $courses[$courseKey]['sprint_count'] += $classRow['sprint_count'];
            $courses[$courseKey]['answer_count'] += $classRow['answer_count'];
            $courses[$courseKey]['correct_count'] += $classRow['correct_count'];
            $courses[$courseKey]['classes'][] = [
                'id' => (int) $classRow['class_id'],
                'name' => $classRow['class_name'],
                'student_count' => $classRow['student_count'],
                'sprint_count' => $classRow['sprint_count'],
                'answer_count' => $classRow['answer_count'],
                'correct_count' => $classRow['correct_count'],
                'accuracy' => $classRow['accuracy'],
                'type' => 'class'
            ];
        }
        foreach ($courses as &$course) {
            $course['accuracy'] = $course['answer_count'] > 0
                ? round(($course['correct_count'] / $course['answer_count']) * 100, 1)
                : null;
        }
        unset($course);
        $courseList = array_values($courses);
        sinapsesRespond([
            'success' => true,
            'scope' => 'unit',
            'title' => $unit['name'],
            'parent' => ['type' => 'unit', 'id' => $targetUnitId, 'name' => $unit['name']],
            'nodes' => $courseList,
            'summary' => [
                'courses' => count($courseList),
                'classes' => count($classRows),
                'students' => array_sum(array_column($classRows, 'student_count')),
                'answers' => array_sum(array_column($classRows, 'answer_count'))
            ]
        ]);
    }

    if ($action === 'course') {
        $courseId = (int) ($_GET['id'] ?? 0);
        $targetUnitId = $role === 'teacher' ? $unitId : (int) ($_GET['unit_id'] ?? 0);
        if ($courseId <= 0) {
            sinapsesRespond(['success' => false, 'error' => 'Curso inválido.'], 400);
        }
        if ($role === 'teacher' && !sinapsesCanSeeUnit($role, $unitId, $targetUnitId)) {
            sinapsesRespond(['success' => false, 'error' => 'Curso indisponível.'], 403);
        }
        $stmtCourse = $pdo->prepare('SELECT id, name FROM courses WHERE id = ?');
        $stmtCourse->execute([$courseId]);
        $course = $stmtCourse->fetch(PDO::FETCH_ASSOC);
        if (!$course) {
            sinapsesRespond(['success' => false, 'error' => 'Curso não encontrado.'], 404);
        }
        $classRows = sinapsesClassPerformance($pdo, $targetUnitId, $courseId);
        if (!$classRows) {
            sinapsesRespond(['success' => false, 'error' => 'Este curso não tem turmas no escopo selecionado.'], 404);
        }
        $scopeUnitId = $targetUnitId > 0 ? $targetUnitId : null;
        $capacitySql = "
            SELECT COALESCE(NULLIF(TRIM(q.capacity), ''), 'Geral') AS capacity,
                   COUNT(DISTINCT q.id) AS question_count,
                   COUNT(sa.id) AS answer_count,
                   COALESCE(SUM(CASE WHEN sa.is_correct = 1 THEN 1 ELSE 0 END), 0) AS correct_count
            FROM modules m
            JOIN questions q ON q.module_id = m.id
            LEFT JOIN sprint_questions sq ON sq.question_id = q.id
            LEFT JOIN sprints s ON s.id = sq.sprint_id
                 AND s.teacher_id IS NOT NULL
                 AND s.status <> 'draft'
                 AND s.name NOT LIKE 'DUELO|%'
                 AND s.name NOT LIKE 'Missão de Treinamento%'
            LEFT JOIN classes c ON c.id = s.class_id AND c.course_id = m.course_id
            LEFT JOIN class_students cs ON cs.class_id = c.id
            LEFT JOIN student_answers sa ON sa.sprint_id = s.id
                 AND sa.question_id = q.id
                 AND sa.student_id = cs.student_id
            WHERE m.course_id = ?
        ";
        $capacityParams = [$courseId];
        if ($scopeUnitId !== null) {
            $capacitySql = str_replace(
                'LEFT JOIN classes c ON c.id = s.class_id AND c.course_id = m.course_id',
                'LEFT JOIN classes c ON c.id = s.class_id AND c.course_id = m.course_id AND c.unit_id = ?',
                $capacitySql
            );
            array_unshift($capacityParams, $scopeUnitId);
        }
        $capacitySql .= ' GROUP BY COALESCE(NULLIF(TRIM(q.capacity), \'\'), \'Geral\') ORDER BY capacity';
        $stmtCaps = $pdo->prepare($capacitySql);
        $stmtCaps->execute($capacityParams);
        $capacities = $stmtCaps->fetchAll(PDO::FETCH_ASSOC);
        foreach ($capacities as &$capacity) {
            $capacity['question_count'] = (int) $capacity['question_count'];
            $capacity['answer_count'] = (int) $capacity['answer_count'];
            $capacity['correct_count'] = (int) $capacity['correct_count'];
            $capacity['accuracy'] = $capacity['answer_count'] > 0
                ? round(($capacity['correct_count'] / $capacity['answer_count']) * 100, 1)
                : null;
            $capacity['name'] = (string) $capacity['capacity'];
            $capacity['type'] = 'capacity';
        }
        unset($capacity);
        $answerCount = array_sum(array_column($classRows, 'answer_count'));
        $correctCount = array_sum(array_column($classRows, 'correct_count'));
        sinapsesRespond([
            'success' => true,
            'scope' => 'course',
            'title' => $course['name'],
            'parent' => ['type' => 'course', 'id' => $courseId, 'name' => $course['name'], 'unit_id' => $scopeUnitId],
            'nodes' => $capacities,
            'classes' => $classRows,
            'summary' => [
                'classes' => count($classRows),
                'students' => array_sum(array_column($classRows, 'student_count')),
                'sprints' => array_sum(array_column($classRows, 'sprint_count')),
                'answers' => $answerCount,
                'accuracy' => $answerCount > 0 ? round(($correctCount / $answerCount) * 100, 1) : null
            ]
        ]);
    }

    if ($action === 'students') {
        $classId = (int) ($_GET['class_id'] ?? 0);
        if ($classId <= 0) {
            sinapsesRespond(['success' => false, 'error' => 'Turma inválida.'], 400);
        }
        $classStmt = $pdo->prepare('SELECT id, name, unit_id, course_id FROM classes WHERE id = ?');
        $classStmt->execute([$classId]);
        $class = $classStmt->fetch(PDO::FETCH_ASSOC);
        if (!$class || !sinapsesCanSeeUnit($role, $unitId, (int) $class['unit_id'])) {
            sinapsesRespond(['success' => false, 'error' => 'Turma indisponível.'], 403);
        }
        $stmt = $pdo->prepare("
            SELECT u.id AS student_id, u.name AS student_name,
                   COALESCE(NULLIF(TRIM(q.capacity), ''), 'Geral') AS capacity,
                   COUNT(sa.id) AS answer_count,
                   COALESCE(SUM(CASE WHEN sa.is_correct = 1 THEN 1 ELSE 0 END), 0) AS correct_count
            FROM class_students cs
            JOIN users u ON u.id = cs.student_id AND u.role = 'student'
            LEFT JOIN sprints s ON s.class_id = cs.class_id
                 AND s.teacher_id IS NOT NULL
                 AND s.status <> 'draft'
                 AND s.name NOT LIKE 'DUELO|%'
                 AND s.name NOT LIKE 'Missão de Treinamento%'
            LEFT JOIN sprint_questions sq ON sq.sprint_id = s.id
            LEFT JOIN questions q ON q.id = sq.question_id
            LEFT JOIN student_answers sa ON sa.sprint_id = s.id
                 AND sa.question_id = q.id
                 AND sa.student_id = cs.student_id
            WHERE cs.class_id = ?
            GROUP BY u.id, u.name, COALESCE(NULLIF(TRIM(q.capacity), ''), 'Geral')
            ORDER BY u.name, capacity
        ");
        $stmt->execute([$classId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $students = [];
        foreach ($rows as $row) {
            $id = (int) $row['student_id'];
            if (!isset($students[$id])) {
                $students[$id] = [
                    'id' => $id,
                    'name' => $row['student_name'],
                    'type' => 'student',
                    'answer_count' => 0,
                    'correct_count' => 0,
                    'capacities' => []
                ];
            }
            $answerCount = (int) $row['answer_count'];
            $correctCount = (int) $row['correct_count'];
            $students[$id]['answer_count'] += $answerCount;
            $students[$id]['correct_count'] += $correctCount;
            $students[$id]['capacities'][] = [
                'capacity' => $row['capacity'],
                'answer_count' => $answerCount,
                'correct_count' => $correctCount,
                'accuracy' => $answerCount > 0 ? round(($correctCount / $answerCount) * 100, 1) : null
            ];
        }
        foreach ($students as &$student) {
            $student['accuracy'] = $student['answer_count'] > 0
                ? round(($student['correct_count'] / $student['answer_count']) * 100, 1)
                : null;
        }
        unset($student);
        $stmtCourse = $pdo->prepare('SELECT name FROM courses WHERE id = ?');
        $stmtCourse->execute([(int) $class['course_id']]);
        sinapsesRespond([
            'success' => true,
            'scope' => 'class',
            'title' => $class['name'],
            'parent' => [
                'type' => 'class',
                'id' => $classId,
                'name' => $class['name'],
                'course_id' => (int) $class['course_id'],
                'course_name' => (string) $stmtCourse->fetchColumn()
            ],
            'nodes' => array_values($students),
            'summary' => ['students' => count($students)]
        ]);
    }

    if ($action === 'questions') {
        $courseId = (int) ($_GET['course_id'] ?? 0);
        $targetUnitId = $role === 'teacher' ? $unitId : (int) ($_GET['unit_id'] ?? 0);
        $capacity = trim((string) ($_GET['capacity'] ?? ''));
        if ($courseId <= 0 || $capacity === '') {
            sinapsesRespond(['success' => false, 'error' => 'Capacidade inválida.'], 400);
        }
        if ($role === 'teacher' && !sinapsesCanSeeUnit($role, $unitId, $targetUnitId)) {
            sinapsesRespond(['success' => false, 'error' => 'Curso indisponível.'], 403);
        }
        $courseCheck = $pdo->prepare('SELECT COUNT(*) FROM classes WHERE course_id = ?' . ($targetUnitId > 0 ? ' AND unit_id = ?' : ''));
        $courseCheck->execute($targetUnitId > 0 ? [$courseId, $targetUnitId] : [$courseId]);
        if ((int) $courseCheck->fetchColumn() === 0) {
            sinapsesRespond(['success' => false, 'error' => 'Curso fora do escopo disponível.'], 403);
        }
        $activeQuestionColumn = $pdo->query("SHOW COLUMNS FROM questions LIKE 'is_active'")->fetch(PDO::FETCH_ASSOC);
        $activeQuestionFilter = $activeQuestionColumn ? ' AND (q.is_active = 1 OR q.is_active IS NULL)' : '';
        $stmt = $pdo->prepare("
            SELECT q.id, q.command, q.difficulty, m.name AS module_name
            FROM questions q
            JOIN modules m ON m.id = q.module_id
            WHERE m.course_id = ? AND COALESCE(NULLIF(TRIM(q.capacity), ''), 'Geral') = ?
            $activeQuestionFilter
            ORDER BY m.name, q.id
            LIMIT 250
        ");
        $stmt->execute([$courseId, $capacity]);
        $questions = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($questions as &$question) {
            $question['id'] = (int) $question['id'];
        }
        unset($question);
        sinapsesRespond(['success' => true, 'questions' => $questions, 'limit' => 250]);
    }

    if ($action === 'classes') {
        $courseId = (int) ($_GET['course_id'] ?? 0);
        $targetUnitId = $role === 'teacher' ? $unitId : (int) ($_GET['unit_id'] ?? 0);
        if ($courseId <= 0 || ($role === 'teacher' && !sinapsesCanSeeUnit($role, $unitId, $targetUnitId))) {
            sinapsesRespond(['success' => false, 'error' => 'Curso ou unidade inválidos.'], 400);
        }
        $sql = "
            SELECT c.id, c.name, c.unit_id, c.course_id, u.name AS unit_name,
                   c.year, c.semester
            FROM classes c
            LEFT JOIN units u ON u.id = c.unit_id
            WHERE c.course_id = ?
        ";
        $params = [$courseId];
        if ($targetUnitId > 0) {
            $sql .= ' AND c.unit_id = ?';
            $params[] = $targetUnitId;
        }
        $sql .= ' ORDER BY u.name, c.year DESC, c.semester DESC, c.name LIMIT 500';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $classes = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($classes as &$class) {
            $class['id'] = (int) $class['id'];
            $class['unit_id'] = (int) $class['unit_id'];
            $class['course_id'] = (int) $class['course_id'];
        }
        unset($class);
        sinapsesRespond(['success' => true, 'classes' => $classes]);
    }

    if ($action === 'save_draft') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            sinapsesRespond(['success' => false, 'error' => 'Método inválido.'], 405);
        }
        sinapsesRequireCsrf();
        $classId = (int) ($_POST['class_id'] ?? 0);
        $name = trim((string) ($_POST['name'] ?? ''));
        $timeLimit = (int) ($_POST['time_limit_minutes'] ?? 60);
        $questionIds = $_POST['question_ids'] ?? [];
        if (!is_array($questionIds)) {
            sinapsesRespond(['success' => false, 'error' => 'Selecione pelo menos uma questão.'], 400);
        }
        $questionIds = array_values(array_unique(array_filter(array_map('intval', $questionIds), static fn($id) => $id > 0)));
        $nameLength = preg_match_all('/./us', $name, $nameMatches);
        if ($classId <= 0 || $name === '' || $nameLength === false || $nameLength > 180 || preg_match('/[\r\n]/', $name) || $timeLimit < 5 || $timeLimit > 300 || count($questionIds) < 1 || count($questionIds) > 100) {
            sinapsesRespond(['success' => false, 'error' => 'Confira o nome, o tempo e a quantidade de questões (1 a 100).'], 400);
        }
        $classStmt = $pdo->prepare('SELECT id, unit_id, course_id FROM classes WHERE id = ?');
        $classStmt->execute([$classId]);
        $class = $classStmt->fetch(PDO::FETCH_ASSOC);
        if (!$class || !sinapsesCanSeeUnit($role, $unitId, (int) $class['unit_id'])) {
            sinapsesRespond(['success' => false, 'error' => 'Turma fora do seu escopo de acesso.'], 403);
        }
        $placeholders = implode(',', array_fill(0, count($questionIds), '?'));
        $activeQuestionColumn = $pdo->query("SHOW COLUMNS FROM questions LIKE 'is_active'")->fetch(PDO::FETCH_ASSOC);
        $activeQuestionFilter = $activeQuestionColumn ? ' AND (q.is_active = 1 OR q.is_active IS NULL)' : '';
        $questionCheck = $pdo->prepare("
            SELECT q.id
            FROM questions q
            JOIN modules m ON m.id = q.module_id
            WHERE m.course_id = ? AND q.id IN ($placeholders) $activeQuestionFilter
        ");
        $questionCheck->execute(array_merge([(int) $class['course_id']], $questionIds));
        $validQuestionIds = array_map('intval', $questionCheck->fetchAll(PDO::FETCH_COLUMN));
        sort($validQuestionIds);
        $submittedQuestionIds = $questionIds;
        sort($submittedQuestionIds);
        if ($validQuestionIds !== $submittedQuestionIds) {
            sinapsesRespond(['success' => false, 'error' => 'Todas as questões precisam pertencer ao curso da turma selecionada.'], 400);
        }

        try {
            $pdo->beginTransaction();
            $stmtSprint = $pdo->prepare("
                INSERT INTO sprints (class_id, teacher_id, name, status, time_limit_minutes)
                VALUES (?, ?, ?, 'draft', ?)
            ");
            $stmtSprint->execute([$classId, $userId, $name, $timeLimit]);
            $sprintId = (int) $pdo->lastInsertId();
            $orderColumn = $pdo->query("SHOW COLUMNS FROM sprint_questions LIKE 'order_num'")->fetch(PDO::FETCH_ASSOC);
            if ($orderColumn) {
                $stmtQuestion = $pdo->prepare('INSERT INTO sprint_questions (sprint_id, question_id, order_num) VALUES (?, ?, ?)');
                foreach ($questionIds as $index => $questionId) {
                    $stmtQuestion->execute([$sprintId, $questionId, $index + 1]);
                }
            } else {
                $stmtQuestion = $pdo->prepare('INSERT INTO sprint_questions (sprint_id, question_id) VALUES (?, ?)');
                foreach ($questionIds as $questionId) {
                    $stmtQuestion->execute([$sprintId, $questionId]);
                }
            }
            $pdo->commit();
            sinapsesRespond(['success' => true, 'sprint_id' => $sprintId, 'status' => 'draft']);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            sinapsesRespond(['success' => false, 'error' => 'Não foi possível criar o rascunho da avaliação.'], 500);
        }
    }

    if ($action === 'publish_sprint') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            sinapsesRespond(['success' => false, 'error' => 'Método inválido.'], 405);
        }
        sinapsesRequireCsrf();
        $sprintId = (int) ($_POST['sprint_id'] ?? 0);
        if ($sprintId <= 0) {
            sinapsesRespond(['success' => false, 'error' => 'Avaliação inválida.'], 400);
        }
        $sql = "
            UPDATE sprints s
            JOIN classes c ON c.id = s.class_id
            SET s.status = 'active'
            WHERE s.id = ? AND s.status = 'draft'
        ";
        $params = [$sprintId];
        if ($role === 'teacher') {
            $sql .= ' AND c.unit_id = ? AND s.teacher_id = ?';
            $params[] = $unitId;
            $params[] = $userId;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        if ($stmt->rowCount() !== 1) {
            sinapsesRespond(['success' => false, 'error' => 'O rascunho não existe mais ou está fora do seu escopo.'], 404);
        }
        sinapsesRespond(['success' => true, 'sprint_id' => $sprintId, 'status' => 'active']);
    }

    sinapsesRespond(['success' => false, 'error' => 'Ação não reconhecida.'], 400);
} catch (Throwable $e) {
    sinapsesRespond(['success' => false, 'error' => 'Não foi possível carregar a rede agora. Tente novamente.'], 500);
}
