<?php

function config($key = null)
{
    static $config = null;

    if ($config === null) {
        $config = require __DIR__ . '/../config/app.php';
    }

    if ($key === null) {
        return $config;
    }

    $value = $config;
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return null;
        }
        $value = $value[$part];
    }

    return $value;
}

function db()
{
    static $pdo = null;

    if ($pdo !== null) {
        return $pdo;
    }

    $db = config('db');
    $dsn = "pgsql:host={$db['host']};port={$db['port']};dbname={$db['name']}";
    $pdo = new PDO($dsn, $db['user'], $db['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    migrate($pdo);
    seed($pdo);

    return $pdo;
}

function json_response($data, $status = 200)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function csv_response($filename, $headers, $rows)
{
    header('Content-Type: text/tab-separated-values; charset=UTF-16LE');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xFF\xFE";
    echo utf16le_tsv_line($headers);

    foreach ($rows as $row) {
        echo utf16le_tsv_line($row);
    }

    exit;
}

function utf16le_tsv_line($cells)
{
    $prepared = [];

    foreach ($cells as $cell) {
        $cell = str_replace(["\r", "\n", "\t"], ' ', (string)$cell);
        $prepared[] = $cell;
    }

    return iconv('UTF-8', 'UTF-16LE//IGNORE', implode("\t", $prepared) . "\r\n");
}

function pdf_response($filename, $title, $lines)
{
    $fontPath = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';

    if (!is_file($fontPath)) {
        simple_pdf_response($filename, $title, $lines);
    }

    $allText = $title . "\n" . implode("\n", $lines);
    $codes = array_values(array_unique(utf8_codepoints($allText)));
    sort($codes);
    $glyphs = ttf_cmap($fontPath, $codes);
    $maxCid = max($codes ?: [255]);
    $cidMap = str_repeat("\0\0", $maxCid + 1);

    foreach ($codes as $code) {
        $gid = $glyphs[$code] ?? 0;
        $cidMap[$code * 2] = chr(($gid >> 8) & 255);
        $cidMap[$code * 2 + 1] = chr($gid & 255);
    }

    $content = "BT\n/F1 14 Tf\n50 790 Td\n" . pdf_hex_text($title) . " Tj\n/F1 10 Tf\n0 -24 Td\n";

    foreach ($lines as $line) {
        $content .= pdf_hex_text($line) . " Tj\n0 -16 Td\n";
    }

    $content .= "ET";
    $font = file_get_contents($fontPath);
    $objects = [];
    $objects[] = "<< /Type /Catalog /Pages 2 0 R >>";
    $objects[] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
    $objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 10 0 R >>";
    $objects[] = "<< /Type /Font /Subtype /Type0 /BaseFont /DejaVuSans /Encoding /Identity-H /DescendantFonts [5 0 R] /ToUnicode 8 0 R >>";
    $objects[] = "<< /Type /Font /Subtype /CIDFontType2 /BaseFont /DejaVuSans /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor 6 0 R /DW 600 /CIDToGIDMap 9 0 R >>";
    $objects[] = "<< /Type /FontDescriptor /FontName /DejaVuSans /Flags 4 /FontBBox [-1021 -463 1793 1232] /ItalicAngle 0 /Ascent 928 /Descent -236 /CapHeight 928 /StemV 80 /FontFile2 7 0 R >>";
    $objects[] = pdf_stream($font);
    $objects[] = pdf_stream(to_unicode_cmap($codes));
    $objects[] = pdf_stream($cidMap);
    $objects[] = pdf_stream($content);
    $pdf = build_pdf($objects);

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo $pdf;
    exit;
}

function simple_pdf_response($filename, $title, $lines)
{
    $objects = [];
    $content = "BT\n/F1 14 Tf\n50 790 Td\n(" . pdf_text($title) . ") Tj\n/F1 10 Tf\n0 -24 Td\n";

    foreach ($lines as $line) {
        $content .= '(' . pdf_text($line) . ") Tj\n0 -16 Td\n";
    }

    $content .= "ET";
    $objects[] = "<< /Type /Catalog /Pages 2 0 R >>";
    $objects[] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
    $objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>";
    $objects[] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";
    $objects[] = pdf_stream($content);
    $pdf = build_pdf($objects);

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo $pdf;
    exit;
}

function pdf_text($text)
{
    $text = (string)$text;
    $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);

    if ($converted !== false) {
        $text = $converted;
    }

    $text = preg_replace('/[^\x20-\x7E]/', '', $text);
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
}

function pdf_stream($content)
{
    return "<< /Length " . strlen($content) . " >>\nstream\n$content\nendstream";
}

function build_pdf($objects)
{
    $pdf = "%PDF-1.4\n";
    $offsets = [0];

    foreach ($objects as $index => $object) {
        $offsets[] = strlen($pdf);
        $number = $index + 1;
        $pdf .= "$number 0 obj\n$object\nendobj\n";
    }

    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";

    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= str_pad((string)$offsets[$i], 10, '0', STR_PAD_LEFT) . " 00000 n \n";
    }

    return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
}

function pdf_hex_text($text)
{
    $hex = '';

    foreach (utf8_codepoints((string)$text) as $code) {
        if ($code <= 0xFFFF) {
            $hex .= str_pad(strtoupper(dechex($code)), 4, '0', STR_PAD_LEFT);
        }
    }

    return '<' . $hex . '>';
}

function to_unicode_cmap($codes)
{
    $items = [];

    foreach ($codes as $code) {
        if ($code <= 0xFFFF) {
            $hex = str_pad(strtoupper(dechex($code)), 4, '0', STR_PAD_LEFT);
            $items[] = "<$hex> <$hex>";
        }
    }

    $chunks = array_chunk($items, 80);
    $body = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n/CMapName /PracticePortalUnicode def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";

    foreach ($chunks as $chunk) {
        $body .= count($chunk) . " beginbfchar\n" . implode("\n", $chunk) . "\nendbfchar\n";
    }

    return $body . "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
}

function utf8_codepoints($text)
{
    $codes = [];
    $length = strlen($text);

    for ($i = 0; $i < $length; $i++) {
        $byte = ord($text[$i]);

        if ($byte < 0x80) {
            $codes[] = $byte;
            continue;
        }

        if (($byte & 0xE0) === 0xC0 && $i + 1 < $length) {
            $codes[] = (($byte & 0x1F) << 6) | (ord($text[++$i]) & 0x3F);
            continue;
        }

        if (($byte & 0xF0) === 0xE0 && $i + 2 < $length) {
            $codes[] = (($byte & 0x0F) << 12) | ((ord($text[++$i]) & 0x3F) << 6) | (ord($text[++$i]) & 0x3F);
            continue;
        }

        if (($byte & 0xF8) === 0xF0 && $i + 3 < $length) {
            $codes[] = (($byte & 0x07) << 18) | ((ord($text[++$i]) & 0x3F) << 12) | ((ord($text[++$i]) & 0x3F) << 6) | (ord($text[++$i]) & 0x3F);
        }
    }

    return $codes;
}

function ttf_cmap($fontPath, $codes)
{
    $font = file_get_contents($fontPath);
    $tables = ttf_tables($font);

    if (empty($tables['cmap'])) {
        return [];
    }

    $cmapOffset = $tables['cmap'][0];
    $count = be16($font, $cmapOffset + 2);
    $best = null;

    for ($i = 0; $i < $count; $i++) {
        $record = $cmapOffset + 4 + $i * 8;
        $platform = be16($font, $record);
        $encoding = be16($font, $record + 2);
        $offset = be32($font, $record + 4);
        $format = be16($font, $cmapOffset + $offset);

        if ($format === 4 && (($platform === 3 && in_array($encoding, [1, 10], true)) || $platform === 0)) {
            $best = $cmapOffset + $offset;
            break;
        }
    }

    if ($best === null) {
        return [];
    }

    $map = [];

    foreach ($codes as $code) {
        if ($code <= 0xFFFF) {
            $map[$code] = ttf_format4_gid($font, $best, $code);
        }
    }

    return $map;
}

function ttf_tables($font)
{
    $tables = [];
    $count = be16($font, 4);

    for ($i = 0; $i < $count; $i++) {
        $offset = 12 + $i * 16;
        $tag = substr($font, $offset, 4);
        $tables[$tag] = [be32($font, $offset + 8), be32($font, $offset + 12)];
    }

    return $tables;
}

function ttf_format4_gid($font, $offset, $code)
{
    $segCount = intdiv(be16($font, $offset + 6), 2);
    $endCodes = $offset + 14;
    $startCodes = $endCodes + $segCount * 2 + 2;
    $idDeltas = $startCodes + $segCount * 2;
    $idRangeOffsets = $idDeltas + $segCount * 2;

    for ($i = 0; $i < $segCount; $i++) {
        $end = be16($font, $endCodes + $i * 2);
        $start = be16($font, $startCodes + $i * 2);

        if ($code < $start || $code > $end) {
            continue;
        }

        $delta = be16($font, $idDeltas + $i * 2);

        if ($delta >= 0x8000) {
            $delta -= 0x10000;
        }

        $rangeOffsetPos = $idRangeOffsets + $i * 2;
        $rangeOffset = be16($font, $rangeOffsetPos);

        if ($rangeOffset === 0) {
            return ($code + $delta) & 0xFFFF;
        }

        $glyphPos = $rangeOffsetPos + $rangeOffset + ($code - $start) * 2;
        $glyph = be16($font, $glyphPos);
        return $glyph === 0 ? 0 : ($glyph + $delta) & 0xFFFF;
    }

    return 0;
}

function be16($data, $offset)
{
    return unpack('n', substr($data, $offset, 2))[1];
}

function be32($data, $offset)
{
    return unpack('N', substr($data, $offset, 4))[1];
}

function request_body()
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function base64url_encode($value)
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function base64url_decode($value)
{
    return base64_decode(strtr($value, '-_', '+/'));
}

function jwt_encode($payload)
{
    $header = ['typ' => 'JWT', 'alg' => 'HS256'];
    $parts = [
        base64url_encode(json_encode($header)),
        base64url_encode(json_encode($payload)),
    ];
    $signature = hash_hmac('sha256', implode('.', $parts), config('jwt.secret'), true);
    $parts[] = base64url_encode($signature);

    return implode('.', $parts);
}

function jwt_decode($token)
{
    $parts = explode('.', $token);

    if (count($parts) !== 3) {
        return null;
    }

    [$header, $payload, $signature] = $parts;
    $check = base64url_encode(hash_hmac('sha256', "$header.$payload", config('jwt.secret'), true));

    if (!hash_equals($check, $signature)) {
        return null;
    }

    $data = json_decode(base64url_decode($payload), true);

    if (!$data || empty($data['exp']) || time() > (int)$data['exp']) {
        return null;
    }

    return $data;
}

function current_user()
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

    if (!preg_match('/Bearer\s+(.+)/', $header, $matches)) {
        return null;
    }

    $payload = jwt_decode($matches[1]);

    if (!$payload || empty($payload['sub'])) {
        return null;
    }

    $stmt = db()->prepare('SELECT * FROM users WHERE id = ? AND deleted_at IS NULL');
    $stmt->execute([(int)$payload['sub']]);
    $user = $stmt->fetch();

    if (!$user || (int)$user['is_blocked'] === 1) {
        return null;
    }

    return $user;
}

function require_auth()
{
    $user = current_user();

    if (!$user) {
        json_response(['message' => 'Нужна авторизация'], 401);
    }

    return $user;
}

function require_role($roles)
{
    $user = require_auth();
    $roles = (array)$roles;

    if (!in_array($user['role'], $roles, true)) {
        json_response(['message' => 'Нет доступа'], 403);
    }

    return $user;
}

function can_see_task($user, $task)
{
    if ($user['role'] === 'admin') {
        return true;
    }

    if ($user['role'] === 'mentor') {
        return (int)$task['mentor_id'] === (int)$user['id'] || $task['assigned_to'] === null;
    }

    return (int)$task['assigned_to'] === (int)$user['id'];
}

function can_edit_task($user, $task)
{
    return $user['role'] === 'admin' || ((int)$task['mentor_id'] === (int)$user['id']);
}

function issue_tokens($user)
{
    $now = time();
    $access = jwt_encode([
        'sub' => (int)$user['id'],
        'email' => $user['email'],
        'role' => $user['role'],
        'iat' => $now,
        'exp' => $now + config('jwt.access_ttl'),
    ]);

    $refresh = bin2hex(random_bytes(40));
    $stmt = db()->prepare('INSERT INTO refresh_tokens (user_id, token_hash, expires_at, created_at) VALUES (?, ?, ?, NOW())');
    $stmt->execute([
        $user['id'],
        hash('sha256', $refresh),
        date('Y-m-d H:i:s', $now + config('jwt.refresh_ttl')),
    ]);

    return [
        'access_token' => $access,
        'refresh_token' => $refresh,
        'token_type' => 'Bearer',
        'expires_in' => config('jwt.access_ttl'),
    ];
}

function public_user($user)
{
    return [
        'id' => (int)$user['id'],
        'name' => $user['name'],
        'email' => $user['email'],
        'role' => $user['role'],
        'group_name' => $user['group_name'],
    ];
}

function migrate($db)
{
    $db->exec("
        CREATE TABLE IF NOT EXISTS practice_groups (
            id SERIAL PRIMARY KEY,
            name VARCHAR(120) NOT NULL UNIQUE,
            mentor_id INTEGER,
            created_at TIMESTAMP NOT NULL DEFAULT NOW()
        )
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS users (
            id SERIAL PRIMARY KEY,
            name VARCHAR(160) NOT NULL,
            email VARCHAR(190) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            role VARCHAR(20) NOT NULL CHECK (role IN ('admin', 'mentor', 'intern')),
            group_name VARCHAR(120),
            group_id INTEGER REFERENCES practice_groups(id) ON DELETE SET NULL,
            is_blocked BOOLEAN NOT NULL DEFAULT FALSE,
            deleted_at TIMESTAMP NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW()
        )
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS refresh_tokens (
            id SERIAL PRIMARY KEY,
            user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            token_hash VARCHAR(128) NOT NULL,
            expires_at TIMESTAMP NOT NULL,
            revoked_at TIMESTAMP NULL,
            created_at TIMESTAMP NOT NULL DEFAULT NOW()
        )
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS tasks (
            id SERIAL PRIMARY KEY,
            title VARCHAR(255) NOT NULL,
            description TEXT NOT NULL,
            mentor_id INTEGER NOT NULL REFERENCES users(id),
            assigned_to INTEGER REFERENCES users(id) ON DELETE SET NULL,
            group_id INTEGER REFERENCES practice_groups(id) ON DELETE SET NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'new' CHECK (status IN ('new', 'assigned', 'in_progress', 'done')),
            priority VARCHAR(20) NOT NULL DEFAULT 'medium' CHECK (priority IN ('low', 'medium', 'high')),
            complexity VARCHAR(20) NOT NULL DEFAULT 'junior' CHECK (complexity IN ('junior', 'middle', 'senior')),
            tags TEXT,
            deadline DATE,
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            updated_at TIMESTAMP NULL,
            deleted_at TIMESTAMP NULL
        )
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS task_history (
            id SERIAL PRIMARY KEY,
            task_id INTEGER NOT NULL REFERENCES tasks(id) ON DELETE CASCADE,
            user_id INTEGER NOT NULL REFERENCES users(id),
            action VARCHAR(60) NOT NULL,
            old_status VARCHAR(20),
            new_status VARCHAR(20),
            created_at TIMESTAMP NOT NULL DEFAULT NOW()
        )
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS submissions (
            id SERIAL PRIMARY KEY,
            task_id INTEGER NOT NULL REFERENCES tasks(id) ON DELETE CASCADE,
            intern_id INTEGER NOT NULL REFERENCES users(id),
            github_link VARCHAR(255) NOT NULL,
            comment TEXT,
            status VARCHAR(20) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'approved', 'rejected', 'on_revision')),
            score INTEGER CHECK (score BETWEEN 0 AND 100),
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            reviewed_at TIMESTAMP NULL
        )
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS comments (
            id SERIAL PRIMARY KEY,
            task_id INTEGER NOT NULL REFERENCES tasks(id) ON DELETE CASCADE,
            submission_id INTEGER REFERENCES submissions(id) ON DELETE SET NULL,
            author_id INTEGER NOT NULL REFERENCES users(id),
            parent_id INTEGER REFERENCES comments(id) ON DELETE SET NULL,
            text TEXT NOT NULL,
            rating INTEGER CHECK (rating BETWEEN 1 AND 5),
            created_at TIMESTAMP NOT NULL DEFAULT NOW(),
            deleted_at TIMESTAMP NULL
        )
    ");

    $db->exec('CREATE INDEX IF NOT EXISTS idx_tasks_status ON tasks(status)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_tasks_deadline ON tasks(deadline)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_submissions_status ON submissions(status)');
}

function seed($db)
{
    $count = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();

    if ($count > 0) {
        return;
    }

    $groupStmt = $db->prepare('INSERT INTO practice_groups (name) VALUES (?) RETURNING id');
    $groupStmt->execute(['И-323']);
    $groupId = (int)$groupStmt->fetchColumn();

    $users = [
        ['Администратор', 'admin@example.com', 'admin12345', 'admin', null, null],
        ['Ирина Менторова', 'mentor@example.com', 'mentor12345', 'mentor', null, null],
        ['Алексей Практикант', 'intern@example.com', 'intern12345', 'intern', 'И-323', $groupId],
        ['Мария Практикант', 'maria@example.com', 'intern12345', 'intern', 'И-323', $groupId],
    ];

    $stmt = $db->prepare('
        INSERT INTO users (name, email, password_hash, role, group_name, group_id)
        VALUES (?, ?, ?, ?, ?, ?)
    ');

    foreach ($users as $user) {
        $stmt->execute([
            $user[0],
            $user[1],
            password_hash($user[2], PASSWORD_BCRYPT),
            $user[3],
            $user[4],
            $user[5],
        ]);
    }

    $mentorId = (int)$db->query("SELECT id FROM users WHERE role = 'mentor' LIMIT 1")->fetchColumn();
    $internId = (int)$db->query("SELECT id FROM users WHERE email = 'intern@example.com'")->fetchColumn();

    $db->prepare('UPDATE practice_groups SET mentor_id = ? WHERE id = ?')->execute([$mentorId, $groupId]);

    $tasks = [
        ['CRUD для блога', 'Сделать REST API для записей блога: создание, просмотр, изменение и удаление.', $mentorId, $internId, $groupId, 'assigned', 'high', 'middle', 'php,api,crud', date('Y-m-d', strtotime('+7 days'))],
        ['Страница портфолио', 'Сверстать страницу с работами практиканта и кратким описанием каждого проекта.', $mentorId, $internId, $groupId, 'in_progress', 'medium', 'junior', 'frontend,portfolio', date('Y-m-d', strtotime('+4 days'))],
        ['Форма обратной связи', 'Сделать форму с валидацией и сохранением заявок в базу.', $mentorId, null, $groupId, 'new', 'low', 'junior', 'forms,validation', date('Y-m-d', strtotime('+10 days'))],
    ];

    $stmt = $db->prepare('
        INSERT INTO tasks (title, description, mentor_id, assigned_to, group_id, status, priority, complexity, tags, deadline)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ');

    foreach ($tasks as $task) {
        $stmt->execute($task);
    }
}
