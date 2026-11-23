<?php
// api/krum.php
session_start();
require_once __DIR__ . '/../config/db.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'teacher') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

// Auto-heal: Ensure default subject and score structure exist
try {
    $checkSubject = $pdo->query("SELECT id FROM subjects WHERE id = 1")->fetch();
    if (!$checkSubject) {
        $tStmt = $pdo->query("SELECT id FROM users WHERE role = 'teacher' ORDER BY id ASC LIMIT 1");
        $teacherId = $tStmt ? $tStmt->fetchColumn() : null;
        if (!$teacherId) {
            $teacherId = $_SESSION['user_id'] ?? 1;
        }
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
        $pdo->exec("INSERT INTO subjects (id, subject_code, subject_name, teacher_id) VALUES (1, 'GEN', 'วิชาทั่วไป', " . (int)$teacherId . ") ON DUPLICATE KEY UPDATE id=id");
        $pdo->exec("INSERT INTO score_structures (id, subject_id, title, max_raw_score, max_net_score, order_index) VALUES (1, 1, 'ทั่วไป', 100, 100.00, 1) ON DUPLICATE KEY UPDATE id=id");
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
    }
} catch (Exception $e) {
    // Fail silently if DB permission prevents check
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

if ($action === 'add_question') {
    $subject_id = $_POST['subject_id'] ?? 1; // Default to subject 1
    $unit = trim($_POST['unit'] ?? 'ทั่วไป');
    $topic = trim($_POST['topic'] ?? 'ทั่วไป');
    $points = (int)($_POST['points'] ?? 1);
    $text = trim($_POST['question_text'] ?? '');
    $optA = trim($_POST['option_a'] ?? '');
    $optB = trim($_POST['option_b'] ?? '');
    $optC = trim($_POST['option_c'] ?? '');
    $optD = trim($_POST['option_d'] ?? '');
    $optE = trim($_POST['option_e'] ?? '');
    $correct = trim($_POST['correct_option'] ?? 'A');

    if (empty($text) || empty($optA)) {
        echo json_encode(['success' => false, 'message' => 'ข้อมูลไม่ครบถ้วน']);
        exit;
    }

    $stmt = $pdo->prepare("INSERT INTO questions (subject_id, unit, topic, question_text, option_a, option_b, option_c, option_d, option_e, correct_option, points) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([$subject_id, $unit, $topic, $text, $optA, $optB, $optC, $optD, $optE, $correct, $points]);
    
    echo json_encode(['success' => true, 'message' => 'เพิ่มข้อสอบสำเร็จ']);

} elseif ($action === 'import_questions') {
    if (!isset($_FILES['csv_file']) || $_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'message' => 'เกิดข้อผิดพลาดในการอัปโหลดไฟล์']);
        exit;
    }

    $file = $_FILES['csv_file']['tmp_name'];
    
    // จับ Warning/Notice ทั้งหมดไม่ให้พิมพ์ออกมาปนกับ JSON
    ob_start();
    
    $handle = fopen($file, "r");
    if ($handle !== FALSE) {
        // Skip header row
        fgetcsv($handle, 0, ",");
        
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("INSERT INTO questions (subject_id, unit, topic, question_text, option_a, option_b, option_c, option_d, option_e, correct_option, points) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            
            $count = 0;
            while (($data = fgetcsv($handle, 0, ",")) !== FALSE) {
                // Ensure we have enough columns (at least up to Correct Option)
                if (count($data) >= 10) {
                    $unit = trim($data[0] ?: 'ทั่วไป');
                    $topic = trim($data[1] ?: 'ทั่วไป');
                    $points = (int)($data[2] ?: 1);
                    $text = trim($data[3]);
                    $optA = trim($data[4]);
                    $optB = trim($data[5]);
                    $optC = trim($data[6]);
                    $optD = trim($data[7]);
                    $optE = trim($data[8] ?? '');
                    $correct = strtoupper(trim($data[9]));
                    
                    // Basic validation
                    if (empty($text) || empty($optA) || empty($correct)) continue;
                    
                    $stmt->execute([1, $unit, $topic, $text, $optA, $optB, $optC, $optD, $optE, $correct, $points]);
                    $count++;
                }
            }
            $pdo->commit();
            ob_end_clean(); // เคลียร์ขยะ (Warnings)
            echo json_encode(['success' => true, 'message' => "นำเข้าข้อสอบสำเร็จจำนวน $count ข้อ"]);
        } catch (Exception $e) {
            $pdo->rollBack();
            ob_end_clean();
            echo json_encode(['success' => false, 'message' => 'เกิดข้อผิดพลาด: ' . $e->getMessage()]);
        }
        fclose($handle);
    } else {
        echo json_encode(['success' => false, 'message' => 'ไม่สามารถอ่านไฟล์ได้']);
    }

} elseif ($action === 'list_questions') {
    $stmt = $pdo->query("SELECT * FROM questions ORDER BY topic, id DESC");
    echo json_encode(['success' => true, 'questions' => $stmt->fetchAll()]);

} elseif ($action === 'get_form_options') {
    $stmt1 = $pdo->query("SELECT unit, topic, SUM(points) as available_points FROM questions GROUP BY unit, topic ORDER BY unit, topic");
    $unit_topics = $stmt1->fetchAll(PDO::FETCH_ASSOC);
    
    // Group topics by unit with points
    $hierarchy = [];
    foreach($unit_topics as $row) {
        $u = $row['unit'] ?: 'ทั่วไป';
        $t = $row['topic'] ?: 'ทั่วไป';
        $p = $row['available_points'] ?: 0;
        
        if (!isset($hierarchy[$u])) {
            $hierarchy[$u] = [];
        }
        // Instead of string, we'll keep it as object {name, points}
        $hierarchy[$u][] = ['name' => $t, 'points' => $p];
    }

    $stmt2 = $pdo->query("SELECT DISTINCT class_level, room FROM users WHERE role='student' AND class_level != '' ORDER BY class_level, room");
    $rooms = $stmt2->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode(['success' => true, 'blueprint_hierarchy' => $hierarchy, 'rooms' => $rooms]);

} elseif ($action === 'create_exam') {
    $subject_id = 1;
    $score_structure_id = 1; // Default to 1, no longer used in UI
    
    $topic = trim($_POST['topic_blueprint'] ?? $_POST['topic'] ?? '');
    $title = trim($_POST['title'] ?? 'การสอบใหม่');
    $target_raw_score = (int)($_POST['target_raw_score'] ?? 10);
    $time_limit = (int)($_POST['time_limit_minutes'] ?? 30);
    
    $target_room_val = trim($_POST['target_room'] ?? '');
    if ($target_room_val === '' || $target_room_val === 'all') {
        $target_class_level = '';
        $target_room = '';
    } else {
        $parts = explode('/', $target_room_val);
        $target_class_level = $parts[0] ?? '';
        $target_room = $parts[1] ?? '';
        if ($target_room === 'all') {
            $target_room = ''; // So it matches any room for this class
        }
    }
    
    $is_active = isset($_POST['is_active']) ? 1 : 0;

    try {
        $stmt = $pdo->prepare("INSERT INTO exams (subject_id, score_structure_id, topic, title, target_raw_score, time_limit_minutes, target_class_level, target_room, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$subject_id, $score_structure_id, $topic, $title, $target_raw_score, $time_limit, $target_class_level, $target_room, $is_active]);
        echo json_encode(['success' => true, 'message' => 'เปิดการสอบสำเร็จ']);
    } catch (PDOException $e) {
        echo json_encode(['success' => false, 'message' => 'Database Error: ' . $e->getMessage()]);
    }

} elseif ($action === 'list_exams') {
    $stmt = $pdo->query("SELECT e.*, s.title as slot_name FROM exams e JOIN score_structures s ON e.score_structure_id = s.id ORDER BY e.id DESC");
    echo json_encode(['success' => true, 'exams' => $stmt->fetchAll()]);

} elseif ($action === 'toggle_exam') {
    $exam_id = (int)$_POST['exam_id'];
    $is_active = (int)$_POST['is_active'];
    $stmt = $pdo->prepare("UPDATE exams SET is_active = ? WHERE id = ?");
    $stmt->execute([$is_active, $exam_id]);
    echo json_encode(['success' => true]);

} elseif ($action === 'delete_exam') {
    $exam_id = (int)$_POST['exam_id'];
    try {
        $pdo->beginTransaction();
        // Delete related student answers first
        $pdo->prepare("DELETE FROM student_answers WHERE attempt_id IN (SELECT id FROM exam_attempts WHERE exam_id = ?)")->execute([$exam_id]);
        $pdo->prepare("DELETE FROM exam_attempts WHERE exam_id = ?")->execute([$exam_id]);
        $pdo->prepare("DELETE FROM exams WHERE id = ?")->execute([$exam_id]);
        $pdo->commit();
        echo json_encode(['success' => true, 'message' => 'ลบการสอบสำเร็จ']);
    } catch (Exception $e) {
        $pdo->rollBack();
        echo json_encode(['success' => false, 'message' => 'เกิดข้อผิดพลาด: ' . $e->getMessage()]);
    }

} elseif ($action === 'delete_questions') {
    $ids_str = $_POST['ids'] ?? '';
    if (empty($ids_str)) {
        echo json_encode(['success' => false, 'message' => 'ไม่มีข้อสอบที่ถูกเลือก']);
        exit;
    }
    
    // Sanitize to integers
    $ids = array_map('intval', explode(',', $ids_str));
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    
    try {
        $stmt = $pdo->prepare("DELETE FROM questions WHERE id IN ($placeholders)");
        $stmt->execute($ids);
        echo json_encode(['success' => true, 'message' => 'ลบข้อสอบสำเร็จแล้ว']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
    }

} elseif ($action === 'get_score_structures') {
    $stmt = $pdo->query("SELECT * FROM score_structures WHERE subject_id = 1 ORDER BY order_index ASC");
    echo json_encode(['success' => true, 'structures' => $stmt->fetchAll()]);

} elseif ($action === 'export_scores') {
    $exam_id = (int)$_GET['exam_id'];
    $room = trim($_GET['room'] ?? 'all');
    
    // Fetch exam info
    $stmt = $pdo->prepare("SELECT title FROM exams WHERE id = ?");
    $stmt->execute([$exam_id]);
    $exam = $stmt->fetch();
    
    if (!$exam) {
        die("Exam not found");
    }
    
    // Fetch scores
    $query = "
        SELECT u.student_number, u.first_name, u.last_name, u.class_level, u.room, MAX(ea.raw_score) as raw_score 
        FROM users u 
        JOIN exam_attempts ea ON u.id = ea.student_id 
        WHERE ea.exam_id = ? AND u.role = 'student' AND ea.status = 'submitted'
    ";
    
    $params = [$exam_id];
    
    if ($room !== 'all' && $room !== '') {
        $parts = explode('/', $room);
        $cls = $parts[0] ?? '';
        $rm = $parts[1] ?? '';
        
        $query .= " AND u.class_level = ?";
        $params[] = $cls;
        
        if ($rm !== 'all' && $rm !== '') {
            $query .= " AND u.room = ?";
            $params[] = $rm;
        }
    }
    
    $query .= " GROUP BY u.id ORDER BY u.class_level, u.room, CAST(u.student_number AS UNSIGNED)";
    
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Generate CSV
    $filename = "คะแนน_" . $exam['title'] . ($room !== 'all' ? "_$room" : "") . ".csv";
    
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=' . $filename);
    
    // Add UTF-8 BOM for Excel compatibility
    echo "\xEF\xBB\xBF";
    
    $output = fopen('php://output', 'w');
    fputcsv($output, ['เลขที่', 'ชื่อ-สกุล', 'ชั้น', 'ห้อง', 'คะแนน']);
    
    foreach ($results as $row) {
        fputcsv($output, [
            $row['student_number'],
            $row['first_name'] . ' ' . $row['last_name'],
            $row['class_level'],
            $row['room'],
            $row['raw_score']
        ]);
    }
    fclose($output);
    exit;

} elseif ($action === 'allow_retake') {
    $exam_id = (int)($_POST['exam_id'] ?? 0);
    $student_id = (int)($_POST['student_id'] ?? 0);
    $allow = isset($_POST['allow']) ? (int)$_POST['allow'] : 1;
    
    if (!$exam_id || !$student_id) {
        echo json_encode(['success' => false, 'message' => 'ข้อมูลไม่ครบถ้วน']);
        exit;
    }
    
    $stmt = $pdo->prepare("UPDATE exam_attempts SET is_retake_allowed = ? WHERE exam_id = ? AND student_id = ?");
    $stmt->execute([$allow, $exam_id, $student_id]);
    
    $msg = $allow ? 'อนุญาตให้นักเรียนสอบใหม่เรียบร้อยแล้ว' : 'ยกเลิกสิทธิ์สอบใหม่เรียบร้อยแล้ว';
    echo json_encode(['success' => true, 'message' => $msg]);

} elseif ($action === 'export_scores_json') {
    $exam_id = (int)$_GET['exam_id'];
    $room = trim($_GET['room'] ?? 'all');
    
    $stmt = $pdo->prepare("SELECT title, target_class_level, target_room FROM exams WHERE id = ?");
    $stmt->execute([$exam_id]);
    $exam = $stmt->fetch();
    
    if (!$exam) {
        echo json_encode(['success' => false, 'message' => 'Exam not found']);
        exit;
    }
    
    $query = "
        SELECT 
            u.id as _user_id, 
            CAST(u.roll_number AS UNSIGNED) as 'เลขที่', 
            u.username as 'รหัสนักเรียน', 
            CONCAT(u.first_name, ' ', u.last_name) as 'ชื่อ-สกุล', 
            CONCAT(u.class_level, '/', u.room) as 'ชั้น', 
            COALESCE(CAST(sub_ea.raw_score AS CHAR), 'ยังไม่ได้เข้าสอบ') as 'คะแนนรวม',
            COALESCE(latest_ea.is_retake_allowed, 0) as _is_retake_allowed,
            latest_ea.status as _attempt_status
        FROM users u
        LEFT JOIN (
            SELECT ea.student_id, ea.raw_score
            FROM exam_attempts ea
            JOIN (
                SELECT student_id, MAX(id) as max_sub_id
                FROM exam_attempts
                WHERE exam_id = ? AND status = 'submitted'
                GROUP BY student_id
            ) lsub ON ea.id = lsub.max_sub_id
        ) sub_ea ON u.id = sub_ea.student_id
        LEFT JOIN (
            SELECT ea.student_id, ea.is_retake_allowed, ea.status
            FROM exam_attempts ea
            JOIN (
                SELECT student_id, MAX(id) as max_id
                FROM exam_attempts
                WHERE exam_id = ?
                GROUP BY student_id
            ) lall ON ea.id = lall.max_id
        ) latest_ea ON u.id = latest_ea.student_id
        WHERE u.role = 'student'
    ";
    
    $params = [$exam_id, $exam_id];
    
    if ($room !== 'all' && $room !== '') {
        $parts = explode('/', $room);
        $cls = $parts[0] ?? '';
        $rm = $parts[1] ?? '';
        
        $query .= " AND u.class_level = ?";
        $params[] = $cls;
        
        if ($rm !== 'all' && $rm !== '') {
            $query .= " AND u.room = ?";
            $params[] = $rm;
        }
    } else {
        if ($exam['target_class_level'] !== 'all' && !empty($exam['target_class_level'])) {
            $query .= " AND u.class_level = ?";
            $params[] = $exam['target_class_level'];
        }
        if ($exam['target_room'] !== 'all' && !empty($exam['target_room'])) {
            $query .= " AND u.room = ?";
            $params[] = $exam['target_room'];
        }
    }
    
    $query .= " ORDER BY u.class_level, u.room, CAST(u.roll_number AS UNSIGNED)";
    
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Fetch Topic Scores
    $topicStmt = $pdo->prepare("
        SELECT ea.student_id, q.topic, SUM(sa.points_earned) as topic_score
        FROM exam_attempts ea
        JOIN (
            SELECT student_id, MAX(id) as max_sub_id
            FROM exam_attempts
            WHERE exam_id = ? AND status = 'submitted'
            GROUP BY student_id
        ) latest ON ea.id = latest.max_sub_id
        JOIN student_answers sa ON ea.id = sa.attempt_id
        JOIN questions q ON sa.question_id = q.id
        GROUP BY ea.student_id, q.topic
    ");
    $topicStmt->execute([$exam_id]);
    $topicScoresData = $topicStmt->fetchAll(PDO::FETCH_ASSOC);
    
    $student_topics = [];
    $all_topics = [];
    foreach ($topicScoresData as $row) {
        $sid = $row['student_id'];
        $t = $row['topic'] ?: 'ทั่วไป';
        $student_topics[$sid][$t] = $row['topic_score'];
        $all_topics[$t] = true;
    }
    $all_topics = array_keys($all_topics);
    sort($all_topics);
    
    // Append topics to results
    $final_results = [];
    foreach ($results as $row) {
        $uid = $row['_user_id'];
        $is_retake = $row['_is_retake_allowed'];
        $attempt_status = $row['_attempt_status'];
        unset($row['_user_id']); // Remove internal ID
        unset($row['_is_retake_allowed']);
        unset($row['_attempt_status']);
        
        $total_score = $row['คะแนนรวม'];
        unset($row['คะแนนรวม']);
        
        foreach ($all_topics as $t) {
            if ($total_score === 'ยังไม่ได้เข้าสอบ') {
                $row["คะแนน $t"] = '-';
            } else {
                $row["คะแนน $t"] = $student_topics[$uid][$t] ?? 0;
            }
        }
        
        $row['คะแนนรวม'] = $total_score;
        $row['_student_id'] = $uid;
        $row['_is_retake_allowed'] = (int)$is_retake;
        $row['_attempt_status'] = $attempt_status;
        
        $final_results[] = $row;
    }
    
    echo json_encode(['success' => true, 'exam_title' => $exam['title'], 'data' => $final_results]);

} elseif ($action === 'reset_password') {
    $student_id = (int)$_POST['student_id'];
    $hash = password_hash('1234', PASSWORD_BCRYPT);
    $stmt = $pdo->prepare("UPDATE users SET password_hash = ?, is_first_login = TRUE WHERE id = ? AND role = 'student'");
    $stmt->execute([$hash, $student_id]);
    echo json_encode(['success' => true, 'message' => 'รีเซ็ตรหัสผ่านเป็น 1234 สำเร็จ']);

} else {
    echo json_encode(['success' => false, 'message' => 'Invalid action']);
}
