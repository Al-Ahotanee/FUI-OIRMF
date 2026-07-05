<?php
// api.php  —  Refactored for Render (PHP 8.2 + Apache) + Neon (PostgreSQL)
// -----------------------------------------------------------------------------
// All features, endpoints, role-based workflows, CSRF, bcrypt, audit logs and
// seed data preserved 1:1 from the original MySQL version. Only the storage
// layer was migrated: MySQL PDO -> PostgreSQL PDO (Neon).
// -----------------------------------------------------------------------------

declare(strict_types=1);
date_default_timezone_set('UTC');

// --- 0. Database Connection (Neon PostgreSQL via DATABASE_URL or env vars) ---
/**
 * Neon exposes the database as a single connection string, e.g.
 *   postgres://user:pass@ep-xxx.us-east-2.aws.neon.tech/dbname?sslmode=require
 * We honour DATABASE_URL first, then fall back to individual env vars so the
 * app also runs on local Postgres, Render-Postgres, Supabase, etc.
 */
function buildPgDsn(): array {
    $dbUrl = getenv('DATABASE_URL') ?: '';
    if ($dbUrl) {
        $parts = parse_url($dbUrl);
        $host  = $parts['host'] ?? 'localhost';
        $port  = $parts['port'] ?? 5432;
        $user  = isset($parts['user']) ? urldecode($parts['user']) : 'postgres';
        $pass  = isset($parts['pass']) ? urldecode($parts['pass']) : '';
        $path  = ltrim($parts['path'] ?? '/postgres', '/');
        $query = [];
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }
        // Neon REQUIRES sslmode=require. Force it unless explicitly overridden.
        if (!isset($query['sslmode'])) {
            $query['sslmode'] = 'require';
        }
        $dsn = "pgsql:host={$host};port={$port};dbname={$path};" . http_build_query($query, '', ';');
        return [$dsn, $user, $pass];
    }

    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $port = getenv('DB_PORT') ?: '5432';
    $user = getenv('DB_USER') ?: 'postgres';
    $pass = getenv('DB_PASS') ?: '';
    $db   = getenv('DB_NAME') ?: 'fud_ims_spa';
    $ssl  = getenv('DB_SSLMODE') ?: (getenv('RENDER') ? 'require' : 'prefer');
    $dsn  = "pgsql:host={$host};port={$port};dbname={$db};sslmode={$ssl}";
    return [$dsn, $user, $pass];
}

[$dsn, $dbUser, $dbPass] = buildPgDsn();

// --- 1. DB Initialization & Schema (SRS Section 4 & 11) ----------------------
try {
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    // Auto-create all 13 tables (PostgreSQL syntax).
    // Note: Neon already provisions the database; we only need CREATE TABLE.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS faculties (
            id SERIAL PRIMARY KEY,
            name VARCHAR(150) NOT NULL UNIQUE,
            code VARCHAR(20) NOT NULL UNIQUE,
            dean_id INTEGER NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS departments (
            id SERIAL PRIMARY KEY,
            faculty_id INTEGER NOT NULL,
            name VARCHAR(150) NOT NULL,
            code VARCHAR(20) NOT NULL,
            hod_id INTEGER NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (faculty_id) REFERENCES faculties(id) ON DELETE RESTRICT
        );

        CREATE TABLE IF NOT EXISTS courses (
            id SERIAL PRIMARY KEY,
            department_id INTEGER NOT NULL,
            code VARCHAR(20) NOT NULL UNIQUE,
            title VARCHAR(200) NOT NULL,
            credit_units SMALLINT DEFAULT 2,
            level VARCHAR(10) NOT NULL CHECK (level IN ('100','200','300','400','500')),
            semester VARCHAR(10) NOT NULL CHECK (semester IN ('First','Second')),
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE RESTRICT
        );

        CREATE TABLE IF NOT EXISTS users (
            id SERIAL PRIMARY KEY,
            staff_id VARCHAR(20) UNIQUE NOT NULL,
            full_name VARCHAR(150) NOT NULL,
            email VARCHAR(150) UNIQUE NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            role VARCHAR(20) NOT NULL CHECK (role IN ('admin','exam_officer','invigilator','hod','committee')),
            faculty_id INTEGER NULL,
            department_id INTEGER NULL,
            phone VARCHAR(20) NULL,
            is_active BOOLEAN DEFAULT TRUE,
            last_login TIMESTAMP NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (faculty_id) REFERENCES faculties(id) ON DELETE RESTRICT,
            FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE RESTRICT
        );

        CREATE TABLE IF NOT EXISTS incidents (
            id SERIAL PRIMARY KEY,
            reference_no VARCHAR(30) UNIQUE NOT NULL,
            reported_by INTEGER NOT NULL,
            course_id INTEGER NOT NULL,
            exam_date DATE NOT NULL,
            exam_time TIME NOT NULL,
            venue VARCHAR(100) NOT NULL,
            semester VARCHAR(10) NOT NULL CHECK (semester IN ('First','Second')),
            academic_session VARCHAR(20) NOT NULL,
            offence_type VARCHAR(30) NOT NULL CHECK (offence_type IN ('foreign_material','electronic_device','impersonation','collusion','assault','misconduct','other')),
            description TEXT NOT NULL,
            student_name VARCHAR(150) NOT NULL,
            student_matric VARCHAR(30) NOT NULL,
            student_dept_id INTEGER NOT NULL,
            student_level VARCHAR(10) NOT NULL CHECK (student_level IN ('100','200','300','400','500')),
            status VARCHAR(20) DEFAULT 'pending' CHECK (status IN ('pending','reviewed','case_opened','closed')),
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (reported_by) REFERENCES users(id) ON DELETE RESTRICT,
            FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE RESTRICT,
            FOREIGN KEY (student_dept_id) REFERENCES departments(id) ON DELETE RESTRICT
        );

        CREATE TABLE IF NOT EXISTS incident_evidence (
            id SERIAL PRIMARY KEY,
            incident_id INTEGER NOT NULL,
            uploaded_by INTEGER NOT NULL,
            original_name VARCHAR(255) NOT NULL,
            stored_name VARCHAR(255) NOT NULL UNIQUE,
            file_path VARCHAR(500) NOT NULL,
            mime_type VARCHAR(100) NOT NULL,
            file_size INTEGER NOT NULL,
            uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (incident_id) REFERENCES incidents(id) ON DELETE RESTRICT,
            FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE RESTRICT
        );

        CREATE TABLE IF NOT EXISTS cases (
            id SERIAL PRIMARY KEY,
            case_no VARCHAR(30) UNIQUE NOT NULL,
            incident_id INTEGER UNIQUE NOT NULL,
            opened_by INTEGER NOT NULL,
            assigned_officer INTEGER NULL,
            assigned_committee INTEGER NULL,
            stage VARCHAR(20) DEFAULT 'reported' CHECK (stage IN ('reported','under_review','investigation','hearing','resolved','dismissed')),
            priority VARCHAR(10) DEFAULT 'normal' CHECK (priority IN ('low','normal','high','urgent')),
            resolution_summary TEXT NULL,
            opened_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            resolved_at TIMESTAMP NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (incident_id) REFERENCES incidents(id) ON DELETE RESTRICT,
            FOREIGN KEY (opened_by) REFERENCES users(id) ON DELETE RESTRICT,
            FOREIGN KEY (assigned_officer) REFERENCES users(id) ON DELETE RESTRICT,
            FOREIGN KEY (assigned_committee) REFERENCES users(id) ON DELETE RESTRICT
        );

        CREATE TABLE IF NOT EXISTS case_logs (
            id SERIAL PRIMARY KEY,
            case_id INTEGER NOT NULL,
            actor_id INTEGER NOT NULL,
            action VARCHAR(40) NOT NULL CHECK (action IN ('case_opened','stage_advanced','stage_reverted','officer_assigned','committee_assigned','note_added','hearing_scheduled','hearing_updated','hearing_conducted','sanction_recorded','case_resolved','case_dismissed','evidence_added','incident_updated')),
            from_stage VARCHAR(50) NULL,
            to_stage VARCHAR(50) NULL,
            note TEXT NULL,
            logged_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (case_id) REFERENCES cases(id) ON DELETE RESTRICT,
            FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE RESTRICT
        );

        CREATE TABLE IF NOT EXISTS hearings (
            id SERIAL PRIMARY KEY,
            case_id INTEGER NOT NULL,
            scheduled_by INTEGER NOT NULL,
            scheduled_date TIMESTAMP NOT NULL,
            venue VARCHAR(200) NOT NULL,
            status VARCHAR(20) DEFAULT 'scheduled' CHECK (status IN ('scheduled','conducted','adjourned','cancelled')),
            outcome_notes TEXT NULL,
            adjourned_to TIMESTAMP NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (case_id) REFERENCES cases(id) ON DELETE RESTRICT,
            FOREIGN KEY (scheduled_by) REFERENCES users(id) ON DELETE RESTRICT
        );

        CREATE TABLE IF NOT EXISTS sanctions (
            id SERIAL PRIMARY KEY,
            case_id INTEGER UNIQUE NOT NULL,
            recorded_by INTEGER NOT NULL,
            sanction_type VARCHAR(30) NOT NULL CHECK (sanction_type IN ('warning','suspension_semester','suspension_year','expulsion','course_cancellation','other')),
            duration VARCHAR(100) NULL,
            description TEXT NOT NULL,
            effective_date DATE NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (case_id) REFERENCES cases(id) ON DELETE RESTRICT,
            FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE RESTRICT
        );

        CREATE TABLE IF NOT EXISTS notifications (
            id SERIAL PRIMARY KEY,
            user_id INTEGER NOT NULL,
            type VARCHAR(40) NOT NULL CHECK (type IN ('incident_reported','case_opened','stage_advanced','hearing_scheduled','case_resolved','system')),
            title VARCHAR(255) NOT NULL,
            message TEXT NOT NULL,
            link VARCHAR(500) NULL,
            is_read BOOLEAN DEFAULT FALSE,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
        );

        CREATE TABLE IF NOT EXISTS csrf_tokens (
            id SERIAL PRIMARY KEY,
            session_id VARCHAR(128) NOT NULL,
            token VARCHAR(128) NOT NULL UNIQUE,
            expires_at TIMESTAMP NOT NULL,
            used BOOLEAN DEFAULT FALSE,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS sessions (
            id SERIAL PRIMARY KEY,
            session_id VARCHAR(128) NOT NULL UNIQUE,
            session_data TEXT NULL,
            last_activity TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        );

        CREATE INDEX IF NOT EXISTS idx_incidents_reported_by  ON incidents(reported_by);
        CREATE INDEX IF NOT EXISTS idx_incidents_status        ON incidents(status);
        CREATE INDEX IF NOT EXISTS idx_cases_stage             ON cases(stage);
        CREATE INDEX IF NOT EXISTS idx_cases_assigned_committee ON cases(assigned_committee);
        CREATE INDEX IF NOT EXISTS idx_notifications_user_read ON notifications(user_id, is_read);
        CREATE INDEX IF NOT EXISTS idx_csrf_token_expires      ON csrf_tokens(token, expires_at);
    ");

    // Auto-update trigger: keep updated_at in sync on row update for tables
    // that mimic MySQL's "ON UPDATE CURRENT_TIMESTAMP".
    $pdo->exec("
        CREATE OR REPLACE FUNCTION touch_updated_at() RETURNS TRIGGER AS $$
        BEGIN
            NEW.updated_at := CURRENT_TIMESTAMP;
            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        DROP TRIGGER IF EXISTS trg_users_touch     ON users;
        CREATE TRIGGER trg_users_touch     BEFORE UPDATE ON users     FOR EACH ROW EXECUTE FUNCTION touch_updated_at();

        DROP TRIGGER IF EXISTS trg_incidents_touch ON incidents;
        CREATE TRIGGER trg_incidents_touch BEFORE UPDATE ON incidents FOR EACH ROW EXECUTE FUNCTION touch_updated_at();

        DROP TRIGGER IF EXISTS trg_cases_touch     ON cases;
        CREATE TRIGGER trg_cases_touch     BEFORE UPDATE ON cases     FOR EACH ROW EXECUTE FUNCTION touch_updated_at();

        DROP TRIGGER IF EXISTS trg_hearings_touch  ON hearings;
        CREATE TRIGGER trg_hearings_touch  BEFORE UPDATE ON hearings  FOR EACH ROW EXECUTE FUNCTION touch_updated_at();
    ");

    // Seed Data (idempotent)
    if ((int)$pdo->query("SELECT COUNT(*) FROM faculties")->fetchColumn() === 0) {
        $pdo->exec("INSERT INTO faculties (name, code) VALUES ('Faculty of Computing & IT Sciences', 'FCIT'), ('Faculty of Natural & Applied Sciences', 'FNAS')");
        $pdo->exec("INSERT INTO departments (faculty_id, name, code) VALUES (1, 'Computer Science', 'CSC'), (1, 'Information Technology', 'ITN'), (2, 'Mathematics', 'MTH'), (2, 'Physics', 'PHY')");
        $pdo->exec("INSERT INTO courses (department_id, code, title, level, semester) VALUES (1, 'CSC 301', 'Data Structures', '300', 'First'), (1, 'CSC 401', 'Software Engineering', '400', 'First'), (1, 'CSC 201', 'OOP', '200', 'Second'), (2, 'ITN 301', 'Networking', '300', 'First'), (3, 'MTH 301', 'Calculus', '300', 'First'), (4, 'PHY 201', 'Mechanics', '200', 'First')");

        $hashes = [
            password_hash('Admin@1234',    PASSWORD_BCRYPT, ['cost' => 12]),
            password_hash('Officer@1234',  PASSWORD_BCRYPT, ['cost' => 12]),
            password_hash('Invigi@1234',   PASSWORD_BCRYPT, ['cost' => 12]),
            password_hash('Hod@12345',     PASSWORD_BCRYPT, ['cost' => 12]),
            password_hash('Commit@1234',   PASSWORD_BCRYPT, ['cost' => 12]),
        ];

        $stmt = $pdo->prepare("INSERT INTO users (staff_id, full_name, email, password_hash, role, department_id) VALUES
            ('FUD/ADM/001', 'System Admin',      'admin@fud.edu.ng',        :h0, 'admin',        NULL),
            ('FUD/REG/042', 'Dr. Aminu Yusuf',   'officer@fud.edu.ng',      :h1, 'exam_officer', NULL),
            ('FUD/ACA/101', 'Mr. Kabiru Umar',   'invigilator@fud.edu.ng',  :h2, 'invigilator',  1),
            ('FUD/ACA/005', 'Prof. Halima Bello','hod@fud.edu.ng',          :h3, 'hod',          1),
            ('FUD/ACA/088', 'Dr. Fatima Sule',   'committee@fud.edu.ng',    :h4, 'committee',    3)");
        $stmt->bindValue(':h0', $hashes[0]);
        $stmt->bindValue(':h1', $hashes[1]);
        $stmt->bindValue(':h2', $hashes[2]);
        $stmt->bindValue(':h3', $hashes[3]);
        $stmt->bindValue(':h4', $hashes[4]);
        $stmt->execute();
    }

    // Garbage-collect expired CSRF tokens & stale sessions periodically.
    if (random_int(1, 50) === 1) {
        $pdo->exec("DELETE FROM csrf_tokens WHERE expires_at < NOW()");
        $pdo->exec("DELETE FROM sessions WHERE last_activity < (NOW() - INTERVAL '24 hours')");
    }
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'DB Error', 'error' => $e->getMessage()]);
    exit;
}

// --- 1b. Database-backed sessions (Render's filesystem is ephemeral) ---------
// We override PHP's default file-session handler so a logged-in user stays
// logged in across Render instance restarts / sleeps.
function pgSessionOpen($savePath, $sessionName) { return true; }
function pgSessionClose() { return true; }
function pgSessionRead($id) {
    global $pdo;
    $stmt = $pdo->prepare("SELECT session_data FROM sessions WHERE session_id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ? (string)$row['session_data'] : '';
}
function pgSessionWrite($id, $data) {
    global $pdo;
    $stmt = $pdo->prepare("
        INSERT INTO sessions (session_id, session_data, last_activity)
        VALUES (?, ?, NOW())
        ON CONFLICT (session_id) DO UPDATE
        SET session_data = EXCLUDED.session_data, last_activity = NOW()
    ");
    $stmt->execute([$id, $data]);
    return true;
}
function pgSessionDestroy($id) {
    global $pdo;
    $pdo->prepare("DELETE FROM sessions WHERE session_id = ?")->execute([$id]);
    return true;
}
function pgSessionGc($maxlifetime) {
    global $pdo;
    $pdo->exec("DELETE FROM sessions WHERE last_activity < (NOW() - INTERVAL '{$maxlifetime} seconds')");
    return true;
}
session_set_save_handler(
    'pgSessionOpen', 'pgSessionClose', 'pgSessionRead',
    'pgSessionWrite', 'pgSessionDestroy', 'pgSessionGc'
);
register_shutdown_function('session_write_close');

// Now it is safe to start the session.
session_start();

// --- 2. Middleware & Helpers (SRS Section 6.1 & 7.1) -------------------------
function sendJson($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function generateCSRF($pdo) {
    $token = bin2hex(random_bytes(32));
    $sid   = session_id();
    $stmt  = $pdo->prepare("INSERT INTO csrf_tokens (session_id, token, expires_at) VALUES (?, ?, NOW() + INTERVAL '2 hours')");
    $stmt->execute([$sid, $token]);
    return $token;
}

function validateCSRF($pdo) {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

    if (!$token && function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $k => $v) {
            if (strtolower($k) === 'x-csrf-token') { $token = $v; break; }
        }
    }

    if (!$token) {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $token = $input['csrf_token'] ?? $_POST['csrf_token'] ?? '';
    }

    if (!$token) sendJson(['success' => false, 'message' => 'CSRF Token Missing'], 403);

    $stmt = $pdo->prepare("SELECT id FROM csrf_tokens WHERE token = ? AND expires_at > NOW()");
    $stmt->execute([$token]);
    if (!$stmt->fetch()) {
        sendJson(['success' => false, 'message' => 'Invalid or Expired CSRF Token'], 403);
    }
}

function requireRole($roles = []) {
    if (!isset($_SESSION['user'])) sendJson(['success' => false, 'message' => 'Unauthorized'], 401);
    if (!empty($roles) && !in_array($_SESSION['user']['role'], $roles)) sendJson(['success' => false, 'message' => 'Forbidden'], 403);
    return $_SESSION['user'];
}

function notify($pdo, $user_id, $type, $title, $message, $link = null) {
    $stmt = $pdo->prepare("INSERT INTO notifications (user_id, type, title, message, link) VALUES (?, ?, ?, ?, ?)");
    $stmt->execute([$user_id, $type, $title, $message, $link]);
}

/**
 * Return the SERIAL currval after an INSERT.
 * PostgreSQL needs the explicit sequence name (unlike MySQL's lastInsertId()).
 */
function lastPgId($pdo, $table) {
    return (int)$pdo->lastInsertId($table . '_id_seq');
}

// --- 3. Request Router -------------------------------------------------------
$action = $_GET['action'] ?? $_POST['action'] ?? '';
$input  = json_decode(file_get_contents('php://input'), true) ?: [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($input)) $input = $_POST;

try {
    switch ($action) {
        // --- Authentication & Profile ---
        case 'check_auth':
            if (isset($_SESSION['user'])) {
                sendJson(['isAuthenticated' => true, 'user' => $_SESSION['user'], 'csrf_token' => generateCSRF($pdo)]);
            }
            sendJson(['isAuthenticated' => false, 'csrf_token' => generateCSRF($pdo)]);
            break;

        case 'login':
            validateCSRF($pdo);
            $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? AND is_active = TRUE");
            $stmt->execute([$input['email']]);
            $user = $stmt->fetch();

            if ($user && password_verify($input['password'], $user['password_hash'])) {
                session_regenerate_id(true);
                $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);
                $_SESSION['user'] = [
                    'id'            => (int)$user['id'],
                    'role'          => $user['role'],
                    'full_name'     => $user['full_name'],
                    'faculty_id'    => $user['faculty_id']    !== null ? (int)$user['faculty_id']    : null,
                    'department_id' => $user['department_id'] !== null ? (int)$user['department_id'] : null,
                ];
                sendJson(['success' => true, 'data' => $_SESSION['user']]);
            }
            sendJson(['success' => false, 'message' => 'Invalid credentials or inactive account'], 401);
            break;

        case 'logout':
            $_SESSION = [];
            session_destroy();
            sendJson(['success' => true, 'message' => 'Logged out']);
            break;

        case 'update_profile':
            $user = requireRole();
            validateCSRF($pdo);
            if (!empty($input['password'])) {
                $hash = password_hash($input['password'], PASSWORD_BCRYPT, ['cost' => 12]);
                $pdo->prepare("UPDATE users SET full_name = ?, phone = ?, password_hash = ? WHERE id = ?")
                    ->execute([$input['full_name'], $input['phone'] ?? null, $hash, $user['id']]);
            } else {
                $pdo->prepare("UPDATE users SET full_name = ?, phone = ? WHERE id = ?")
                    ->execute([$input['full_name'], $input['phone'] ?? null, $user['id']]);
            }
            $_SESSION['user']['full_name'] = $input['full_name'];
            sendJson(['success' => true, 'message' => 'Profile updated successfully.']);
            break;

        case 'get_notifications':
            $user = requireRole();
            $stmt = $pdo->prepare("SELECT id, user_id, type, title, message, link, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 15");
            $stmt->execute([$user['id']]);
            // Cast Postgres boolean to int for front-end parity with the old MySQL row.
            $rows = array_map(function ($r) {
                $r['is_read'] = $r['is_read'] ? 1 : 0;
                return $r;
            }, $stmt->fetchAll());
            sendJson(['success' => true, 'data' => $rows]);
            break;

        // --- Admin: User Management (SRS 5.6) ---
        case 'get_users':
            requireRole(['admin']);
            $sql = "SELECT u.id, u.staff_id, u.full_name, u.email, u.role, u.is_active, u.last_login, d.name as dept_name
                    FROM users u LEFT JOIN departments d ON u.department_id = d.id
                    ORDER BY u.created_at DESC";
            $rows = array_map(function ($r) {
                $r['is_active'] = $r['is_active'] ? 1 : 0;
                return $r;
            }, $pdo->query($sql)->fetchAll());
            sendJson(['success' => true, 'data' => $rows]);
            break;

        case 'create_user':
            requireRole(['admin']);
            validateCSRF($pdo);
            $hash = password_hash($input['password'], PASSWORD_BCRYPT, ['cost' => 12]);
            $stmt = $pdo->prepare("INSERT INTO users (staff_id, full_name, email, password_hash, role, department_id, faculty_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $input['staff_id'], $input['full_name'], $input['email'], $hash, $input['role'],
                !empty($input['department_id']) ? (int)$input['department_id'] : null,
                !empty($input['faculty_id'])    ? (int)$input['faculty_id']    : null,
            ]);
            sendJson(['success' => true, 'message' => 'User created successfully']);
            break;

        case 'update_user':
            requireRole(['admin']);
            validateCSRF($pdo);
            $id      = (int)$input['id'];
            $dept_id = !empty($input['department_id']) ? (int)$input['department_id'] : null;
            $fac_id  = !empty($input['faculty_id'])    ? (int)$input['faculty_id']    : null;

            if (!empty($input['password'])) {
                $hash = password_hash($input['password'], PASSWORD_BCRYPT, ['cost' => 12]);
                $stmt = $pdo->prepare("UPDATE users SET staff_id=?, full_name=?, email=?, role=?, faculty_id=?, department_id=?, password_hash=? WHERE id=?");
                $stmt->execute([$input['staff_id'], $input['full_name'], $input['email'], $input['role'], $fac_id, $dept_id, $hash, $id]);
            } else {
                $stmt = $pdo->prepare("UPDATE users SET staff_id=?, full_name=?, email=?, role=?, faculty_id=?, department_id=? WHERE id=?");
                $stmt->execute([$input['staff_id'], $input['full_name'], $input['email'], $input['role'], $fac_id, $dept_id, $id]);
            }
            sendJson(['success' => true, 'message' => 'User updated successfully']);
            break;

        case 'toggle_user':
            requireRole(['admin']);
            validateCSRF($pdo);
            if ((int)$input['id'] === (int)$_SESSION['user']['id']) {
                sendJson(['success' => false, 'message' => 'Cannot disable your own account'], 400);
            }
            $pdo->prepare("UPDATE users SET is_active = ? WHERE id = ?")
                ->execute([!empty($input['is_active']) ? 'TRUE' : 'FALSE', (int)$input['id']]);
            sendJson(['success' => true, 'message' => 'User access updated']);
            break;

        case 'delete_user':
            requireRole(['admin']);
            validateCSRF($pdo);
            if ((int)$input['id'] === (int)$_SESSION['user']['id']) sendJson(['success' => false, 'message' => 'Cannot delete your own account'], 400);
            $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([(int)$input['id']]);
            sendJson(['success' => true, 'message' => 'User deleted permanently']);
            break;

        // --- Dashboards & Analytics ---
        case 'get_admin_dashboard':
            requireRole(['admin']);
            $stats = [
                'users'           => (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn(),
                'incidents'       => (int)$pdo->query("SELECT COUNT(*) FROM incidents")->fetchColumn(),
                'active_cases'    => (int)$pdo->query("SELECT COUNT(*) FROM cases WHERE stage NOT IN ('resolved', 'dismissed')")->fetchColumn(),
                'resolved_cases'  => (int)$pdo->query("SELECT COUNT(*) FROM cases WHERE stage IN ('resolved', 'dismissed')")->fetchColumn(),
            ];
            sendJson(['success' => true, 'data' => $stats]);
            break;

        case 'get_eo_dashboard':
            requireRole(['admin', 'exam_officer']);
            $stats = [
                'total_incidents'      => (int)$pdo->query("SELECT COUNT(*) FROM incidents")->fetchColumn(),
                'open_cases'           => (int)$pdo->query("SELECT COUNT(*) FROM cases WHERE stage NOT IN ('resolved', 'dismissed')")->fetchColumn(),
                'under_review'         => (int)$pdo->query("SELECT COUNT(*) FROM cases WHERE stage = 'under_review'")->fetchColumn(),
                'resolved_this_month'  => (int)$pdo->query("SELECT COUNT(*) FROM cases WHERE stage IN ('resolved', 'dismissed') AND DATE_TRUNC('month', resolved_at) = DATE_TRUNC('month', NOW())")->fetchColumn(),
                'pending_incidents'    => (int)$pdo->query("SELECT COUNT(*) FROM incidents WHERE status = 'pending'")->fetchColumn(),
            ];
            sendJson(['success' => true, 'data' => $stats]);
            break;

        case 'get_user_dashboard':
            $user = requireRole(['invigilator', 'hod', 'committee']);
            $stats = [];
            if ($user['role'] === 'invigilator') {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM incidents WHERE reported_by = ?");
                $stmt->execute([$user['id']]); $stats['reports'] = (int)$stmt->fetchColumn();

                $stmt = $pdo->prepare("SELECT COUNT(*) FROM incidents WHERE reported_by = ? AND status = 'pending'");
                $stmt->execute([$user['id']]); $stats['pending'] = (int)$stmt->fetchColumn();
            } elseif ($user['role'] === 'hod') {
                $dept = $user['department_id'];
                $fac  = $user['faculty_id'];
                if ($dept) {
                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM incidents WHERE student_dept_id = ?");
                    $stmt->execute([$dept]); $stats['dept_incidents'] = (int)$stmt->fetchColumn();

                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM cases c JOIN incidents i ON c.incident_id = i.id WHERE i.student_dept_id = ? AND c.stage NOT IN ('resolved', 'dismissed')");
                    $stmt->execute([$dept]); $stats['active_dept_cases'] = (int)$stmt->fetchColumn();
                } elseif ($fac) {
                    $stmt = $pdo->prepare("SELECT COUNT(i.id) FROM incidents i JOIN departments d ON i.student_dept_id = d.id WHERE d.faculty_id = ?");
                    $stmt->execute([$fac]); $stats['dept_incidents'] = (int)$stmt->fetchColumn();

                    $stmt = $pdo->prepare("SELECT COUNT(c.id) FROM cases c JOIN incidents i ON c.incident_id = i.id JOIN departments d ON i.student_dept_id = d.id WHERE d.faculty_id = ? AND c.stage NOT IN ('resolved', 'dismissed')");
                    $stmt->execute([$fac]); $stats['active_dept_cases'] = (int)$stmt->fetchColumn();
                } else {
                    $stats['dept_incidents']    = 0;
                    $stats['active_dept_cases'] = 0;
                }
            } elseif ($user['role'] === 'committee') {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM cases WHERE assigned_committee = ?");
                $stmt->execute([$user['id']]); $stats['assigned'] = (int)$stmt->fetchColumn();

                $stmt = $pdo->prepare("SELECT COUNT(*) FROM cases WHERE assigned_committee = ? AND stage IN ('investigation', 'hearing')");
                $stmt->execute([$user['id']]); $stats['pending_hearings'] = (int)$stmt->fetchColumn();
            }
            sendJson(['success' => true, 'data' => $stats]);
            break;

        case 'get_analytics':
            requireRole(['admin', 'exam_officer', 'hod']);
            $stagesRaw = $pdo->query("SELECT stage, COUNT(*) as count FROM cases GROUP BY stage")->fetchAll();
            $stages = [];
            foreach ($stagesRaw as $row) { $stages[ucfirst(str_replace('_', ' ', $row['stage']))] = (int)$row['count']; }

            // Monthly incident counts for the current year, ordered calendar-wise.
            $monthlyRaw = $pdo->query("
                SELECT TO_CHAR(created_at, 'Mon') AS month, EXTRACT(MONTH FROM created_at) AS mon, COUNT(*) AS count
                FROM incidents
                WHERE EXTRACT(YEAR FROM created_at) = EXTRACT(YEAR FROM NOW())
                GROUP BY month, mon
                ORDER BY mon
            ")->fetchAll();
            $monthly = [];
            foreach ($monthlyRaw as $row) { $monthly[$row['month']] = (int)$row['count']; }

            if (empty($stages))  $stages  = ['Reported' => 0];
            if (empty($monthly)) $monthly = [date('M') => 0];

            sendJson(['success' => true, 'data' => ['stages' => $stages, 'monthly' => $monthly]]);
            break;

        // --- Data Fetching (Incidents, Cases & Details) ---
        case 'get_incidents':
            $user = requireRole(['admin', 'exam_officer', 'invigilator', 'hod']);
            $sql = "SELECT i.*, u.full_name as reporter_name, c.code as course_code
                    FROM incidents i
                    JOIN users u ON i.reported_by = u.id
                    JOIN courses c ON i.course_id = c.id";
            $params = [];

            if ($user['role'] === 'invigilator') {
                $sql .= " WHERE i.reported_by = ?"; $params[] = $user['id'];
            } elseif ($user['role'] === 'hod') {
                if (!empty($user['department_id'])) {
                    $sql .= " WHERE i.student_dept_id = ?"; $params[] = $user['department_id'];
                } elseif (!empty($user['faculty_id'])) {
                    $sql .= " JOIN departments d ON i.student_dept_id = d.id WHERE d.faculty_id = ?"; $params[] = $user['faculty_id'];
                }
            }
            $sql .= " ORDER BY i.created_at DESC";

            $stmt = $pdo->prepare($sql); $stmt->execute($params);
            sendJson(['success' => true, 'data' => $stmt->fetchAll()]);
            break;

        case 'get_cases':
            $user = requireRole(['admin', 'exam_officer', 'invigilator', 'hod', 'committee']);
            $sql = "SELECT c.*, i.reference_no, i.student_name, i.student_matric, i.offence_type
                    FROM cases c
                    JOIN incidents i ON c.incident_id = i.id";

            if ($user['role'] === 'hod' && empty($user['department_id']) && !empty($user['faculty_id'])) {
                $sql .= " JOIN departments d ON i.student_dept_id = d.id";
            }

            $params = [];
            if ($user['role'] === 'invigilator') {
                $sql .= " WHERE i.reported_by = ?"; $params[] = $user['id'];
            } elseif ($user['role'] === 'hod') {
                if (!empty($user['department_id'])) {
                    $sql .= " WHERE i.student_dept_id = ?"; $params[] = $user['department_id'];
                } elseif (!empty($user['faculty_id'])) {
                    $sql .= " WHERE d.faculty_id = ?"; $params[] = $user['faculty_id'];
                }
            } elseif ($user['role'] === 'committee') {
                $sql .= " WHERE c.assigned_committee = ?"; $params[] = $user['id'];
            }
            $sql .= " ORDER BY c.updated_at DESC";

            $stmt = $pdo->prepare($sql); $stmt->execute($params);
            sendJson(['success' => true, 'data' => $stmt->fetchAll()]);
            break;

        case 'get_case_details':
            requireRole(['admin', 'exam_officer', 'committee', 'hod']);
            $case_id = (int)$input['case_id'];

            $case = $pdo->prepare("SELECT * FROM cases WHERE id = ?"); $case->execute([$case_id]);
            $caseData = $case->fetch();

            if (!$caseData) sendJson(['success' => false, 'message' => 'Case not found'], 404);

            $incident = $pdo->prepare("SELECT i.*, c.code as course_code FROM incidents i JOIN courses c ON i.course_id = c.id WHERE i.id = ?");
            $incident->execute([$caseData['incident_id']]);

            $logs = $pdo->prepare("SELECT l.*, u.full_name as actor_name FROM case_logs l JOIN users u ON l.actor_id = u.id WHERE l.case_id = ? ORDER BY l.logged_at ASC");
            $logs->execute([$case_id]);

            $evidence = $pdo->prepare("SELECT * FROM incident_evidence WHERE incident_id = ?");
            $evidence->execute([$caseData['incident_id']]);

            $hearings = $pdo->prepare("SELECT * FROM hearings WHERE case_id = ? ORDER BY scheduled_date DESC");
            $hearings->execute([$case_id]);

            $sanction = $pdo->prepare("SELECT * FROM sanctions WHERE case_id = ?");
            $sanction->execute([$case_id]);

            sendJson(['success' => true, 'data' => [
                'case'     => $caseData,
                'incident' => $incident->fetch(),
                'logs'     => $logs->fetchAll(),
                'evidence' => $evidence->fetchAll(),
                'hearings' => $hearings->fetchAll(),
                'sanction' => $sanction->fetch(),
            ]]);
            break;

        case 'get_sanctions_report':
            requireRole(['admin', 'exam_officer', 'hod']);

            $sql = "SELECT c.id, c.case_no, c.resolution_summary, i.student_name, i.student_matric, i.offence_type, co.code as course_code, s.sanction_type, s.duration, s.description as sanction_description
                    FROM cases c
                    JOIN incidents i ON c.incident_id = i.id
                    JOIN courses co ON i.course_id = co.id
                    LEFT JOIN departments d ON i.student_dept_id = d.id
                    LEFT JOIN sanctions s ON c.id = s.case_id
                    WHERE c.stage IN ('resolved', 'dismissed')";

            $params = [];

            if (!empty($input['academic_session'])) {
                $sql .= " AND i.academic_session = ?"; $params[] = $input['academic_session'];
            }
            if (!empty($input['semester'])) {
                $sql .= " AND i.semester = ?"; $params[] = $input['semester'];
            }
            if (!empty($input['department_id'])) {
                $sql .= " AND i.student_dept_id = ?"; $params[] = (int)$input['department_id'];
            } elseif (!empty($input['faculty_id'])) {
                $sql .= " AND d.faculty_id = ?"; $params[] = (int)$input['faculty_id'];
            }
            if (!empty($input['timeframe']) && $input['timeframe'] === 'recent') {
                $sql .= " AND c.resolved_at >= (NOW() - INTERVAL '30 days')";
            }

            $sql .= " ORDER BY c.updated_at DESC";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            sendJson(['success' => true, 'data' => $stmt->fetchAll()]);
            break;

        // --- Standard System Workflows ---
        case 'report_incident':
            $user = requireRole(['invigilator', 'exam_officer', 'admin']);
            validateCSRF($pdo);

            $evidence = ''; $uploaded_size = 0; $mime_type = ''; $original_name = '';

            if (isset($_FILES['evidence']) && $_FILES['evidence']['error'] === UPLOAD_ERR_OK) {
                $ext = pathinfo($_FILES['evidence']['name'], PATHINFO_EXTENSION);
                $evidence = time() . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
                $original_name = $_FILES['evidence']['name'];
                $mime_type     = $_FILES['evidence']['type'];
                $uploaded_size = (int)$_FILES['evidence']['size'];
                @mkdir(__DIR__ . '/uploads');
                move_uploaded_file($_FILES['evidence']['tmp_name'], __DIR__ . '/uploads/' . $evidence);
            }

            $pdo->beginTransaction();
            $stmt = $pdo->prepare("INSERT INTO incidents (reference_no, reported_by, course_id, exam_date, exam_time, venue, semester, academic_session, offence_type, description, student_name, student_matric, student_dept_id, student_level) VALUES ('TEMP', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $user['id'], (int)$input['course_id'], $input['exam_date'], $input['exam_time'], $input['venue'],
                $input['semester'], $input['academic_session'], $input['offence_type'], $input['description'],
                $input['student_name'], $input['student_matric'], (int)$input['student_dept_id'], $input['student_level'],
            ]);
            $inc_id = lastPgId($pdo, 'incidents');

            $ref = 'INC-' . date('Y') . '-' . str_pad((string)$inc_id, 4, '0', STR_PAD_LEFT);
            $pdo->prepare("UPDATE incidents SET reference_no = ? WHERE id = ?")->execute([$ref, $inc_id]);

            if ($evidence) {
                $pdo->prepare("INSERT INTO incident_evidence (incident_id, uploaded_by, original_name, stored_name, file_path, mime_type, file_size) VALUES (?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$inc_id, $user['id'], $original_name, $evidence, 'uploads/' . $evidence, $mime_type, $uploaded_size]);
            }

            $officers = $pdo->query("SELECT id FROM users WHERE role = 'exam_officer' AND is_active = TRUE")->fetchAll();
            foreach ($officers as $off) {
                notify($pdo, (int)$off['id'], 'incident_reported', 'New Incident Alert', "Incident {$ref} was reported by {$user['full_name']}.");
            }

            $pdo->commit();
            sendJson(['success' => true, 'message' => 'Incident reported successfully']);
            break;

        case 'open_case':
            $user = requireRole(['admin', 'exam_officer']);
            validateCSRF($pdo);
            $inc_id = (int)$input['incident_id'];

            $pdo->beginTransaction();
            $stmt = $pdo->prepare("INSERT INTO cases (case_no, incident_id, opened_by, stage) VALUES ('TEMP', ?, ?, 'reported')");
            $stmt->execute([$inc_id, $user['id']]);
            $case_id = lastPgId($pdo, 'cases');

            $case_no = 'CASE-' . date('Y') . '-' . str_pad((string)$case_id, 4, '0', STR_PAD_LEFT);
            $pdo->prepare("UPDATE cases SET case_no = ? WHERE id = ?")->execute([$case_no, $case_id]);
            $pdo->prepare("UPDATE incidents SET status = 'case_opened' WHERE id = ?")->execute([$inc_id]);
            $pdo->prepare("INSERT INTO case_logs (case_id, actor_id, action, to_stage, note) VALUES (?, ?, 'case_opened', 'reported', 'Case initiated from incident review.')")
                ->execute([$case_id, $user['id']]);

            $inc = $pdo->prepare("SELECT reported_by, reference_no FROM incidents WHERE id = ?");
            $inc->execute([$inc_id]);
            $inc_data = $inc->fetch();
            notify($pdo, (int)$inc_data['reported_by'], 'case_opened', 'Case Opened', "Case {$case_no} was opened for your incident report ({$inc_data['reference_no']}).");

            $pdo->commit();
            sendJson(['success' => true, 'message' => 'Case opened successfully']);
            break;

        case 'advance_case_stage':
            $user = requireRole(['admin', 'exam_officer', 'committee']);
            validateCSRF($pdo);

            $stmt = $pdo->prepare("SELECT stage, case_no FROM cases WHERE id = ?"); $stmt->execute([(int)$input['case_id']]); $case = $stmt->fetch();

            $allowed = false;
            if (in_array($user['role'], ['admin', 'exam_officer'])) {
                if ($case['stage'] === 'reported'    && $input['stage'] === 'under_review')  $allowed = true;
                if ($case['stage'] === 'under_review' && $input['stage'] === 'investigation') $allowed = true;
            }
            if (!$allowed) sendJson(['success' => false, 'message' => 'Unauthorized stage transition.'], 403);

            $pdo->beginTransaction();
            $pdo->prepare("UPDATE cases SET stage = ? WHERE id = ?")->execute([$input['stage'], (int)$input['case_id']]);
            $pdo->prepare("INSERT INTO case_logs (case_id, actor_id, action, from_stage, to_stage, note) VALUES (?, ?, 'stage_advanced', ?, ?, ?)")
                ->execute([(int)$input['case_id'], $user['id'], $case['stage'], $input['stage'], $input['note'] ?? 'Stage advanced.']);
            $pdo->commit();
            sendJson(['success' => true, 'message' => 'Case advanced successfully']);
            break;

        case 'assign_committee':
            $user = requireRole(['admin', 'exam_officer']);
            validateCSRF($pdo);
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE cases SET assigned_committee = ? WHERE id = ?")->execute([(int)$input['committee_id'], (int)$input['case_id']]);
            $pdo->prepare("INSERT INTO case_logs (case_id, actor_id, action, note) VALUES (?, ?, 'committee_assigned', 'Committee member assigned.')")
                ->execute([(int)$input['case_id'], $user['id']]);

            $case_no = $pdo->prepare("SELECT case_no FROM cases WHERE id = ?"); $case_no->execute([(int)$input['case_id']]);
            notify($pdo, (int)$input['committee_id'], 'system', 'Case Assignment', "You have been assigned to handle {$case_no->fetchColumn()}.");

            $pdo->commit();
            sendJson(['success' => true, 'message' => 'Assigned successfully.']);
            break;

        case 'add_case_note':
            $user = requireRole(['hod', 'committee', 'exam_officer', 'admin']);
            validateCSRF($pdo);
            $pdo->prepare("INSERT INTO case_logs (case_id, actor_id, action, note) VALUES (?, ?, 'note_added', ?)")
                ->execute([(int)$input['case_id'], $user['id'], $input['note']]);
            sendJson(['success' => true, 'message' => 'Note added successfully']);
            break;

        case 'schedule_hearing':
            $user = requireRole(['committee', 'admin']);
            validateCSRF($pdo);
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO hearings (case_id, scheduled_by, scheduled_date, venue) VALUES (?, ?, ?, ?)")
                ->execute([(int)$input['case_id'], $user['id'], $input['date'], $input['venue']]);
            $pdo->prepare("UPDATE cases SET stage = 'hearing' WHERE id = ?")->execute([(int)$input['case_id']]);
            $pdo->prepare("INSERT INTO case_logs (case_id, actor_id, action, to_stage, note) VALUES (?, ?, 'hearing_scheduled', 'hearing', 'Hearing officially scheduled')")
                ->execute([(int)$input['case_id'], $user['id']]);
            $pdo->commit();
            sendJson(['success' => true, 'message' => 'Hearing scheduled']);
            break;

        case 'resolve_case':
            $user = requireRole(['committee', 'admin']);
            validateCSRF($pdo);
            $pdo->beginTransaction();
            $status = $input['status'];

            $pdo->prepare("UPDATE cases SET stage = ?, resolution_summary = ?, resolved_at = NOW() WHERE id = ?")
                ->execute([$status, $input['resolution_summary'], (int)$input['case_id']]);
            if ($status === 'resolved') {
                $pdo->prepare("INSERT INTO sanctions (case_id, recorded_by, sanction_type, duration, description, effective_date) VALUES (?, ?, ?, ?, ?, ?)")
                    ->execute([(int)$input['case_id'], $user['id'], $input['sanction_type'], $input['duration'] ?? null, $input['description'], $input['effective_date']]);
            }
            $pdo->prepare("INSERT INTO case_logs (case_id, actor_id, action, to_stage, note) VALUES (?, ?, ?, ?, ?)")
                ->execute([(int)$input['case_id'], $user['id'], $status === 'resolved' ? 'case_resolved' : 'case_dismissed', $status, $input['resolution_summary']]);
            $pdo->commit();

            sendJson(['success' => true, 'message' => 'Case officially closed']);
            break;

        case 'get_lookups':
            sendJson(['success' => true, 'data' => [
                'departments'       => $pdo->query("SELECT id, name, code, faculty_id FROM departments")->fetchAll(),
                'faculties'         => $pdo->query("SELECT id, name, code FROM faculties")->fetchAll(),
                'courses'           => $pdo->query("SELECT id, code, title, department_id FROM courses")->fetchAll(),
                'committee_members' => $pdo->query("SELECT id, full_name, staff_id FROM users WHERE role = 'committee' AND is_active = TRUE")->fetchAll(),
            ]]);
            break;

        default:
            sendJson(['success' => false, 'message' => 'Invalid API Action'], 404);
    }
} catch (PDOException $e) {
    // PostgreSQL unique-violation = 23505. Map to HTTP 422 like the original.
    $code = ($e->getCode() === '23505') ? 422 : 500;
    sendJson(['success' => false, 'message' => 'System Error', 'errors' => $e->getMessage()], $code);
}
?>
