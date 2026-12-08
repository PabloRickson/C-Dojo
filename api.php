<?php
/**
 * C Dojo - API de contas (JSON). PHP 7.1+.
 * GET  api.php?a=session
 * POST api.php?a=register|login|logout|change_password|delete_account
 * POST exige Content-Type: application/json e cabeçalho X-CSRF-Token.
 */
require __DIR__ . '/dojo_db.php';
require __DIR__ . '/dojo_challenge.php';

$cfg = dojo_db_config();
date_default_timezone_set('UTC');

function out($data, $code = 200)
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function fail($code, $msg, $status = 400, $extra = array())
{
    out(array_merge(array('ok' => false, 'error' => $code, 'message' => $msg), $extra), $status);
}

ini_set('display_errors', '0');
set_exception_handler(function ($e) {
    error_log('C Dojo api: ' . get_class($e) . ': ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(array('ok' => false, 'error' => 'server', 'message' => 'Erro interno. Tente novamente.'));
});
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

if (!$cfg) {
    fail('not_installed', 'Sistema ainda não instalado.', 503);
}

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('dojo_user');
session_set_cookie_params(0, '/', '', $https, true);
if (PHP_VERSION_ID >= 70300) {
    session_set_cookie_params(array('lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax'));
} else {
    session_set_cookie_params(0, '/; samesite=Lax', '', $https, true);
}
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

try {
    $pdo = dojo_pdo();
} catch (Exception $e) {
    fail('db', 'Banco indisponível.', 503);
}

function now() { return gmdate('Y-m-d H:i:s'); }

function client_ip()
{
    return isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '0';
}
function rate_subject($v)
{
    $cfg = dojo_db_config();
    return hash_hmac('sha256', (string) $v, $cfg['secret']);
}
function rate_count(PDO $pdo, $bucket, $subject, $seconds)
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM rate_events WHERE bucket = ? AND subject = ? AND created_at > ?');
    $st->execute(array($bucket, $subject, gmdate('Y-m-d H:i:s', time() - $seconds)));
    return (int) $st->fetchColumn();
}
function rate_add(PDO $pdo, $bucket, $subject)
{
    $st = $pdo->prepare('INSERT INTO rate_events (bucket, subject, created_at) VALUES (?, ?, ?)');
    $st->execute(array($bucket, $subject, now()));
    if (mt_rand(1, 50) === 1) { // limpeza ocasional
        $pdo->prepare('DELETE FROM rate_events WHERE created_at < ?')->execute(array(gmdate('Y-m-d H:i:s', time() - 86400)));
    }
}

function current_user(PDO $pdo)
{
    if (empty($_SESSION['uid'])) {
        return null;
    }
    $st = $pdo->prepare('SELECT id, username, real_name, status, created_at, pw_changed_at FROM users WHERE id = ?');
    $st->execute(array((int) $_SESSION['uid']));
    $u = $st->fetch();
    if (!$u || $u['status'] !== 'active' || (string) $u['pw_changed_at'] !== (isset($_SESSION['pwv']) ? (string) $_SESSION['pwv'] : '')) {
        unset($_SESSION['uid'], $_SESSION['pwv']);
        return null;
    }
    return $u;
}
function user_json($u)
{
    return array('id' => (int) $u['id'], 'username' => $u['username'], 'real_name' => $u['real_name']);
}

function read_json()
{
    $ct = isset($_SERVER['CONTENT_TYPE']) ? strtolower($_SERVER['CONTENT_TYPE']) : '';
    if (strpos($ct, 'application/json') !== 0) {
        fail('bad_request', 'Content-Type inválido.', 415);
    }
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    if ($raw === false || strlen($raw) > 8192) {
        fail('bad_request', 'Requisição grande demais.', 413);
    }
    $d = json_decode($raw, true);
    if (!is_array($d)) {
        fail('bad_request', 'JSON inválido.');
    }
    return $d;
}
function str_field($d, $k)
{
    return (isset($d[$k]) && is_string($d[$k])) ? $d[$k] : '';
}

function valid_username($u)
{
    if (!preg_match('/^[A-Za-z0-9_]{3,20}$/D', $u)) {
        return 'Usuário: 3 a 20 caracteres (letras, números e _).';
    }
    $lc = strtolower($u);
    $reserved = array('admin', 'administrador', 'administrator', 'root', 'suporte', 'support', 'moderador', 'mod', 'cdojo', 'dojo', 'sistema', 'system', 'null', 'undefined', 'anonimo', 'anonymous', 'visitante', 'guest');
    if (in_array($lc, $reserved, true)) {
        return 'Esse nome de usuário não está disponível.';
    }
    return '';
}
function valid_real_name($n)
{
    if (!preg_match('//u', $n)) {
        return 'Nome inválido.';
    }
    $len = mb_strlen($n, 'UTF-8');
    if ($len < 2 || $len > 100) {
        return 'Nome real: 2 a 100 caracteres.';
    }
    if (preg_match('/[\x00-\x1F\x7F<>]/u', $n)) {
        return 'Nome real contém caracteres não permitidos.';
    }
    return '';
}
function valid_password($p, $username)
{
    if (strlen($p) < 8) {
        return 'Senha: mínimo 8 caracteres.';
    }
    if (strlen($p) > 72) {
        return 'Senha: máximo 72 bytes.';
    }
    if (strtolower($p) === strtolower($username)) {
        return 'A senha não pode ser igual ao usuário.';
    }
    return '';
}


/* ---------------- banco mestre, correção e ranking ---------------- */
function bank_index()
{
    static $idx = null;
    if ($idx === null) {
        $idx = array();
        $b = dojo_load_bank();
        foreach ($b['questions'] as $q) {
            if (isset($q['id'])) {
                $idx[$q['id']] = $q;
            }
        }
    }
    return $idx;
}
function level_points($lv)
{
    $m = array('easy' => 1, 'medium' => 3, 'hard' => 5);
    return isset($m[$lv]) ? $m[$lv] : 0;
}
function nz($s)
{
    return mb_strtolower(preg_replace('/\s+/u', '', (string) $s), 'UTF-8');
}
function same_text($a, $b)
{
    $a = nz($a);
    $b = nz($b);
    if ($a === $b) {
        return true;
    }
    $a2 = rtrim($a, ';');
    $b2 = rtrim($b, ';');
    return $a2 !== '' && $b2 !== '' && $a2 === $b2;
}
function grade($q, $ans)
{
    if ($q['t'] === 'type') {
        if (!is_string($ans) || strlen($ans) > 200) {
            return false;
        }
        foreach ((array) $q['a'] as $acc) {
            if (same_text($ans, $acc)) {
                return true;
            }
        }
        return false;
    }
    return is_int($ans) && isset($q['a']) && $ans === (int) $q['a'];
}
function iso($dt) { return str_replace(' ', 'T', $dt) . 'Z'; }
function period_status($p)
{
    $n = now();
    return $n < $p['starts_at'] ? 'upcoming' : ($n >= $p['ends_at'] ? 'ended' : 'active');
}
function periods_list(PDO $pdo)
{
    $rows = $pdo->query('SELECT id, name, starts_at, ends_at FROM periods WHERE is_public = 1 ORDER BY starts_at DESC, id DESC LIMIT 100')->fetchAll();
    $out = array();
    foreach ($rows as $p) {
        $out[] = array('id' => (int) $p['id'], 'name' => $p['name'], 'starts_at' => iso($p['starts_at']), 'ends_at' => iso($p['ends_at']), 'status' => period_status($p));
    }
    return $out;
}
function ranking_rows(PDO $pdo, $p)
{
    $sql = "SELECT u.id, u.username, SUM(a.points) AS pts,
                   MAX(CASE WHEN a.points > 0 THEN a.created_at END) AS last_at
            FROM attempts a JOIN users u ON u.id = a.user_id
            WHERE a.created_at >= ? AND a.created_at < ? AND u.status = 'active'
              AND NOT EXISTS (SELECT 1 FROM attempts b
                              WHERE b.user_id = a.user_id AND b.question_id = a.question_id
                                AND b.created_at >= ? AND b.id < a.id)
            GROUP BY u.id, u.username
            HAVING pts > 0
            ORDER BY pts DESC, last_at ASC, u.id ASC
            LIMIT 5000";
    $st = $pdo->prepare($sql);
    $st->execute(array($p['starts_at'], $p['ends_at'], $p['starts_at']));
    return $st->fetchAll();
}

function ch_row(PDO $pdo, $id, $publicOnly = true)
{
    $st = $pdo->prepare('SELECT id, name, description, starts_at, ends_at, is_public FROM challenges WHERE id = ?' . ($publicOnly ? ' AND is_public = 1' : ''));
    $st->execute(array((int) $id));
    return $st->fetch();
}
function ch_json($r, $nq = null)
{
    $o = array('id' => (int) $r['id'], 'name' => $r['name'], 'description' => $r['description'],
        'starts_at' => iso($r['starts_at']), 'ends_at' => iso($r['ends_at']), 'status' => ch_status($r, now()));
    if ($nq !== null) {
        $o['questions'] = (int) $nq;
    }
    return $o;
}

$act = isset($_GET['a']) ? (string) $_GET['a'] : '';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($act === 'session') {
        $u = current_user($pdo);
        out(array('ok' => true, 'csrf' => $_SESSION['csrf'], 'user' => $u ? user_json($u) : null));
    }
    if ($act === 'periods') {
        out(array('ok' => true, 'now' => iso(now()), 'periods' => periods_list($pdo)));
    }
    if ($act === 'ranking') {
        $id = isset($_GET['period']) ? (int) $_GET['period'] : 0;
        $st = $pdo->prepare('SELECT id, name, starts_at, ends_at FROM periods WHERE id = ? AND is_public = 1');
        $st->execute(array($id));
        $p = $st->fetch();
        if (!$p) {
            fail('not_found', 'Período inexistente.', 404);
        }
        $rows = ranking_rows($pdo, $p);
        $u = current_user($pdo);
        $top = array();
        $me = null;
        foreach ($rows as $i => $r) {
            $item = array('pos' => $i + 1, 'username' => $r['username'], 'points' => (int) $r['pts']);
            if ($i < 50) {
                $top[] = $item;
            }
            if ($u && (int) $r['id'] === (int) $u['id']) {
                $me = $item;
            }
        }
        out(array('ok' => true, 'period' => array('id' => (int) $p['id'], 'name' => $p['name'], 'starts_at' => iso($p['starts_at']), 'ends_at' => iso($p['ends_at']), 'status' => period_status($p)),
            'total' => count($rows), 'top' => $top, 'me' => $me));
    }
    if ($act === 'challenges') {
        $rows = $pdo->query('SELECT c.id, c.name, c.description, c.starts_at, c.ends_at, (SELECT COUNT(*) FROM challenge_questions q WHERE q.challenge_id = c.id) AS nq FROM challenges c WHERE c.is_public = 1 ORDER BY c.starts_at DESC, c.id DESC LIMIT 100')->fetchAll();
        $list = array();
        foreach ($rows as $r) {
            $list[] = ch_json($r, $r['nq']);
        }
        out(array('ok' => true, 'challenges' => $list));
    }
    if ($act === 'challenge') {
        $r = ch_row($pdo, isset($_GET['id']) ? (int) $_GET['id'] : 0);
        if (!$r) {
            fail('not_found', 'Desafio inexistente.', 404);
        }
        $qs = ch_questions($pdo, $r['id']);
        $res = array('ok' => true, 'challenge' => ch_json($r, count($qs)));
        $u = current_user($pdo);
        if (ch_status($r, now()) === 'active' && $u) {
            $res['questions'] = array_map('ch_public_question', $qs);
        }
        if ($u) {
            list($sc, $solved) = ch_user_state($pdo, $r, $u['id']);
            $res['mine'] = array('score' => $sc, 'solved' => $solved);
        }
        out($res);
    }
    if ($act === 'challenge_ranking') {
        $r = ch_row($pdo, isset($_GET['id']) ? (int) $_GET['id'] : 0);
        if (!$r) {
            fail('not_found', 'Desafio inexistente.', 404);
        }
        $rows = ch_ranking_rows($pdo, $r);
        $u = current_user($pdo);
        $top = array();
        $me = null;
        foreach ($rows as $i => $x) {
            $item = array('pos' => $i + 1, 'username' => $x['username'], 'points' => (int) $x['pts']);
            if ($i < 50) {
                $top[] = $item;
            }
            if ($u && (int) $x['id'] === (int) $u['id']) {
                $me = $item;
            }
        }
        out(array('ok' => true, 'challenge' => ch_json($r), 'total' => count($rows), 'top' => $top, 'me' => $me));
    }
    if ($act === 'seen') {
        $u = current_user($pdo);
        if (!$u) {
            fail('auth', 'Faça login.', 401);
        }
        $st = $pdo->prepare('SELECT question_id, tries, wrong, last_at FROM user_seen WHERE user_id = ?');
        $st->execute(array($u['id']));
        $m = array();
        foreach ($st->fetchAll() as $r) {
            $m[$r['question_id']] = array((int) $r['tries'], (int) $r['wrong'], iso($r['last_at']));
        }
        out(array('ok' => true, 'seen' => (object) $m));
    }
    fail('not_found', 'Ação inexistente.', 404);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('method', 'Método não permitido.', 405);
}

$tok = isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? (string) $_SERVER['HTTP_X_CSRF_TOKEN'] : '';
if (!hash_equals($_SESSION['csrf'], $tok)) {
    fail('csrf', 'Sessão expirada. Recarregue a página.', 403);
}
$d = read_json();
$ip = rate_subject(client_ip());

if ($act === 'register') {
    if (rate_count($pdo, 'reg', $ip, 3600) >= 5) {
        fail('rate', 'Muitos cadastros deste endereço. Tente mais tarde.', 429);
    }
    $username = str_field($d, 'username');
    $real = trim(str_field($d, 'real_name'));
    $pass = str_field($d, 'password');
    foreach (array(valid_username($username), valid_real_name($real), valid_password($pass, $username)) as $m) {
        if ($m !== '') {
            fail('invalid', $m, 422);
        }
    }
    rate_add($pdo, 'reg', $ip);
    try {
        $st = $pdo->prepare('INSERT INTO users (username, username_lc, real_name, pass_hash, created_at, pw_changed_at) VALUES (?, ?, ?, ?, ?, ?)');
        $pwv = now();
        $st->execute(array($username, strtolower($username), $real, password_hash($pass, PASSWORD_DEFAULT), $pwv, $pwv));
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            fail('taken', 'Esse nome de usuário já está em uso.', 409);
        }
        throw $e;
    }
    $id = (int) $pdo->lastInsertId();
    session_regenerate_id(true);
    $_SESSION['uid'] = $id;
    $_SESSION['pwv'] = $pwv;
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
    out(array('ok' => true, 'csrf' => $_SESSION['csrf'], 'user' => array('id' => $id, 'username' => $username, 'real_name' => $real)));
}

if ($act === 'login') {
    $username = str_field($d, 'username');
    $pass = str_field($d, 'password');
    $sub_u = rate_subject('u:' . strtolower($username));
    if (rate_count($pdo, 'logfail', $ip, 600) >= 10 || rate_count($pdo, 'logfail_u', $sub_u, 600) >= 8) {
        fail('rate', 'Muitas tentativas. Aguarde alguns minutos.', 429);
    }
    $row = false;
    if (strlen($username) <= 20 && strlen($pass) <= 200) {
        $st = $pdo->prepare('SELECT id, username, real_name, pass_hash, status, pw_changed_at FROM users WHERE username_lc = ?');
        $st->execute(array(strtolower($username)));
        $row = $st->fetch();
    }
    // hash fictício evita diferença de tempo quando o usuário não existe
    $hash = $row ? $row['pass_hash'] : '$2y$10$Bee4eWQ06SVzS9sHqLz0XOWjwsMawmAJqYqAxB/wL8TRWTDfPs/HK';
    $good = password_verify($pass, $hash) && $row;
    if (!$good) {
        rate_add($pdo, 'logfail', $ip);
        rate_add($pdo, 'logfail_u', $sub_u);
        fail('credentials', 'Usuário ou senha incorretos.', 401);
    }
    if ($row['status'] !== 'active') {
        fail('blocked', 'Conta bloqueada. Fale com o administrador.', 403);
    }
    if (password_needs_rehash($row['pass_hash'], PASSWORD_DEFAULT)) {
        $pdo->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')->execute(array(password_hash($pass, PASSWORD_DEFAULT), $row['id']));
    }
    $pdo->prepare('UPDATE users SET last_login_at = ? WHERE id = ?')->execute(array(now(), $row['id']));
    session_regenerate_id(true);
    $_SESSION['uid'] = (int) $row['id'];
    $_SESSION['pwv'] = (string) $row['pw_changed_at'];
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
    out(array('ok' => true, 'csrf' => $_SESSION['csrf'], 'user' => user_json($row)));
}

if ($act === 'logout') {
    $_SESSION = array();
    session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
    out(array('ok' => true, 'csrf' => $_SESSION['csrf']));
}

if ($act === 'answer') {
    $qid = str_field($d, 'question_id');
    $idx = bank_index();
    if (!isset($idx[$qid])) {
        fail('invalid', 'Questão inexistente.', 422);
    }
    $q = $idx[$qid];
    $u = current_user($pdo);
    $subj = $u ? rate_subject('ans:' . $u['id']) : $ip;
    $bucket = $u ? 'ans_u' : 'ans_g';
    if ($u ? rate_count($pdo, $bucket, $subj, 60) >= 90 : rate_count($pdo, $bucket, $subj, 3600) >= 300) {
        fail('rate', 'Muitas respostas em pouco tempo. Aguarde um pouco.', 429);
    }
    rate_add($pdo, $bucket, $subj);
    $ans = isset($d['answer']) ? $d['answer'] : null;
    $ok = grade($q, $ans);
    $pts = $ok ? level_points($q['lv']) : 0;
    $res = array('ok' => true, 'correct' => $ok, 'answer' => $q['a'], 'explanation' => isset($q['e']) ? $q['e'] : null,
        'recorded' => false, 'points' => 0, 'counted_periods' => array());
    if ($u) {
        $n = now();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO attempts (user_id, question_id, lv, correct, points, created_at) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute(array($u['id'], $qid, $q['lv'], $ok ? 1 : 0, $pts, $n));
            $aid = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO user_seen (user_id, question_id, tries, wrong, last_at, imported) VALUES (?, ?, 1, ?, ?, 0)
                           ON DUPLICATE KEY UPDATE tries = tries + 1, wrong = wrong + VALUES(wrong), last_at = VALUES(last_at), imported = 0')
                ->execute(array($u['id'], $qid, $ok ? 0 : 1, $n));
            // períodos ativos em que esta é a primeira tentativa da questão
            $st = $pdo->prepare('SELECT p.id FROM periods p WHERE p.starts_at <= ? AND p.ends_at > ?
                AND NOT EXISTS (SELECT 1 FROM attempts b WHERE b.user_id = ? AND b.question_id = ? AND b.created_at >= p.starts_at AND b.id < ?)');
            $st->execute(array($n, $n, $u['id'], $qid, $aid));
            $cp = array();
            foreach ($st->fetchAll() as $r) {
                $cp[] = (int) $r['id'];
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
        $res['recorded'] = true;
        $res['counted_periods'] = $cp;
        $res['points'] = $cp ? $pts : 0;
    }
    out($res);
}

$u = current_user($pdo);
if (!$u) {
    fail('auth', 'Faça login.', 401);
}

if ($act === 'challenge_answer') {
    $cid = isset($d['challenge_id']) && is_int($d['challenge_id']) ? $d['challenge_id'] : 0;
    $qid = str_field($d, 'question_id');
    $ch = ch_row($pdo, $cid);
    $q = $ch ? ch_get_question($pdo, $qid) : null;
    if (!$ch || !$q || $q['_cid'] !== (int) $ch['id']) {
        fail('invalid', 'Questão ou desafio inexistente.', 422);
    }
    if (ch_status($ch, now()) !== 'active') {
        fail('closed', 'Este desafio não está ativo agora.', 403);
    }
    $sub = rate_subject('ans:' . $u['id']);
    if (rate_count($pdo, 'ans_u', $sub, 60) >= 90) {
        fail('rate', 'Muitas respostas em pouco tempo. Aguarde um pouco.', 429);
    }
    rate_add($pdo, 'ans_u', $sub);
    $ans = isset($d['answer']) ? $d['answer'] : null;
    $ok = grade($q, $ans);
    $base = $ok ? level_points($q['lv']) : 0;
    $n = now();
    $pdo->beginTransaction();
    try {
        // serializa as respostas do mesmo usuário (evita contar o 1º acerto duas vezes em requisições paralelas)
        $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute(array($u['id']));
        $st = $pdo->prepare('SELECT 1 FROM attempts WHERE user_id = ? AND question_id = ? AND challenge_id = ? AND correct = 1 LIMIT 1');
        $st->execute(array($u['id'], $qid, $ch['id']));
        $had = (bool) $st->fetchColumn();
        $delta = ch_delta($q['lv'], $ok, $had);
        $pdo->prepare('INSERT INTO attempts (user_id, question_id, lv, correct, points, created_at, challenge_id, cpoints) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute(array($u['id'], $qid, $q['lv'], $ok ? 1 : 0, $base, $n, $ch['id'], $delta));
        $aid = (int) $pdo->lastInsertId();
        $st = $pdo->prepare('SELECT p.id FROM periods p WHERE p.starts_at <= ? AND p.ends_at > ?
            AND NOT EXISTS (SELECT 1 FROM attempts b WHERE b.user_id = ? AND b.question_id = ? AND b.created_at >= p.starts_at AND b.id < ?)');
        $st->execute(array($n, $n, $u['id'], $qid, $aid));
        $cp = array();
        foreach ($st->fetchAll() as $r2) {
            $cp[] = (int) $r2['id'];
        }
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
    list($score, $solved) = ch_user_state($pdo, $ch, $u['id']);
    out(array('ok' => true, 'correct' => $ok, 'answer' => $q['a'], 'explanation' => isset($q['e']) ? $q['e'] : null,
        'delta' => $delta, 'score' => $score, 'solved' => $solved,
        'points' => $cp ? $base : 0, 'counted_periods' => $cp));
}

if ($act === 'import_seen') {
    $ids = isset($d['ids']) && is_array($d['ids']) ? $d['ids'] : array();
    if (count($ids) > 3000) {
        fail('invalid', 'Lista grande demais.', 422);
    }
    $idx = bank_index();
    $n = now();
    $st = $pdo->prepare('INSERT IGNORE INTO user_seen (user_id, question_id, tries, wrong, last_at, imported) VALUES (?, ?, 1, 0, ?, 1)');
    $added = 0;
    $pdo->beginTransaction();
    foreach (array_unique($ids) as $id) {
        if (is_string($id) && isset($idx[$id])) {
            $st->execute(array($u['id'], $id, $n));
            $added += $st->rowCount();
        }
    }
    $pdo->commit();
    out(array('ok' => true, 'imported' => $added));
}

if ($act === 'change_password' || $act === 'delete_account') {
    $sub = rate_subject('pw:' . $u['id']);
    if (rate_count($pdo, 'pwfail', $sub, 600) >= 5) {
        fail('rate', 'Muitas tentativas. Aguarde alguns minutos.', 429);
    }
    $st = $pdo->prepare('SELECT pass_hash FROM users WHERE id = ?');
    $st->execute(array($u['id']));
    $h = $st->fetchColumn();
    $cur = str_field($d, $act === 'change_password' ? 'old_password' : 'password');
    if (strlen($cur) > 200 || !password_verify($cur, (string) $h)) {
        rate_add($pdo, 'pwfail', $sub);
        fail('credentials', 'Senha atual incorreta.', 401);
    }
    if ($act === 'change_password') {
        $new = str_field($d, 'new_password');
        $m = valid_password($new, $u['username']);
        if ($m !== '') {
            fail('invalid', $m, 422);
        }
        $pwv = now();
        $pdo->prepare('UPDATE users SET pass_hash = ?, pw_changed_at = ? WHERE id = ?')->execute(array(password_hash($new, PASSWORD_DEFAULT), $pwv, $u['id']));
        $_SESSION['pwv'] = $pwv;
        session_regenerate_id(true);
        out(array('ok' => true));
    }
    // delete_account: attempts e user_seen saem por ON DELETE CASCADE
    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute(array($u['id']));
    $_SESSION = array();
    session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
    out(array('ok' => true, 'csrf' => $_SESSION['csrf']));
}

fail('not_found', 'Ação inexistente.', 404);
