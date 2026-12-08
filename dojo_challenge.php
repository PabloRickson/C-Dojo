<?php
/**
 * C Dojo - modo desafio: regras de pontuação e acesso aos dados. PHP 7.1+.
 * Regras do ranking do desafio (pontos DOBRADOS em relação ao ranking geral):
 *  - 1º acerto da questão: 2x pontos do nível (fácil 2, médio 6, difícil 10)
 *  - cada erro antes de acertar: -1 (não dobra)
 *  - acertar repetidamente uma questão já acertada: +1 por resposta correta
 *  - errar uma questão que já tinha acertado: 0 (sem penalidade)
 *  - total do desafio nunca fica abaixo de zero
 */
require_once __DIR__ . '/dojo_db.php';

function ch_level_points($lv)
{
    $m = array('easy' => 1, 'medium' => 3, 'hard' => 5);
    return isset($m[$lv]) ? $m[$lv] : 0;
}

/** Pontos do desafio de UMA resposta, dado o nível, se acertou e se já tinha acertado antes. */
function ch_delta($lv, $correct, $hadCorrect)
{
    if ($correct) {
        return $hadCorrect ? 1 : 2 * ch_level_points($lv);
    }
    return $hadCorrect ? 0 : -1;
}

function ch_status($row, $nowUtc)
{
    return $nowUtc < $row['starts_at'] ? 'upcoming' : ($nowUtc >= $row['ends_at'] ? 'ended' : 'active');
}

/**
 * Valida/normaliza uma questão de desafio (mesmo formato do banco, sem u/s).
 * Retorna array(questao|null, erros[]).
 */
function ch_normalize_question($q)
{
    if (!is_array($q)) {
        return array(null, array('questão deve ser um objeto JSON'));
    }
    $q['u'] = 'x';
    $q['s'] = 'x';
    unset($q['id']);
    list($v, $e) = dojo_validate_question($q, array('x' => array('x')));
    if ($v === null) {
        return array(null, $e);
    }
    unset($v['u'], $v['s'], $v['id']);
    return array($v, array());
}

function ch_next_qid(PDO $pdo, $cid)
{
    $st = $pdo->prepare('SELECT id FROM challenge_questions WHERE challenge_id = ?');
    $st->execute(array((int) $cid));
    $max = 0;
    foreach ($st->fetchAll() as $r) {
        if (preg_match('/-q(\d+)$/D', $r['id'], $m)) {
            $max = max($max, (int) $m[1]);
        }
    }
    return 'c' . (int) $cid . '-q' . sprintf('%03d', $max + 1);
}

/** Acrescenta uma questão ao desafio. Retorna id ou '' (com $err). */
function ch_add_question(PDO $pdo, $cid, $q, &$err)
{
    list($v, $e) = ch_normalize_question($q);
    if ($v === null) {
        $err = implode('; ', $e);
        return '';
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM challenge_questions WHERE challenge_id = ?');
    $st->execute(array((int) $cid));
    $n = (int) $st->fetchColumn();
    if ($n >= 200) {
        $err = 'Limite de 200 questões por desafio.';
        return '';
    }
    $id = ch_next_qid($pdo, $cid);
    $body = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $pdo->prepare('INSERT INTO challenge_questions (id, challenge_id, pos, lv, body) VALUES (?, ?, ?, ?, ?)')
        ->execute(array($id, (int) $cid, $n + 1, $v['lv'], $body));
    return $id;
}

/** Todas as questões do desafio (com gabarito), na ordem. Cada item inclui 'id'. */
function ch_questions(PDO $pdo, $cid)
{
    $st = $pdo->prepare('SELECT id, body FROM challenge_questions WHERE challenge_id = ? ORDER BY pos, id');
    $st->execute(array((int) $cid));
    $out = array();
    foreach ($st->fetchAll() as $r) {
        $q = json_decode($r['body'], true);
        if (is_array($q)) {
            $q['id'] = $r['id'];
            $out[] = $q;
        }
    }
    return $out;
}

function ch_public_question($q)
{
    unset($q['a'], $q['e']);
    return $q;
}

function ch_get_question(PDO $pdo, $qid)
{
    $st = $pdo->prepare('SELECT id, challenge_id, body FROM challenge_questions WHERE id = ?');
    $st->execute(array($qid));
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $q = json_decode($r['body'], true);
    if (!is_array($q)) {
        return null;
    }
    $q['id'] = $r['id'];
    $q['_cid'] = (int) $r['challenge_id'];
    return $q;
}

/** Ranking do desafio: lista [id, username, pts, last_at] só com pts > 0. */
function ch_ranking_rows(PDO $pdo, $ch)
{
    $st = $pdo->prepare("SELECT u.id, u.username, SUM(a.cpoints) AS pts,
                MAX(CASE WHEN a.cpoints > 0 THEN a.created_at END) AS last_at
            FROM attempts a JOIN users u ON u.id = a.user_id
            WHERE a.challenge_id = ? AND a.created_at >= ? AND a.created_at < ? AND u.status = 'active'
            GROUP BY u.id, u.username
            HAVING pts > 0
            ORDER BY pts DESC, last_at ASC, u.id ASC
            LIMIT 5000");
    $st->execute(array((int) $ch['id'], $ch['starts_at'], $ch['ends_at']));
    return $st->fetchAll();
}

/** Pontos do usuário no desafio (>= 0) e ids das questões já acertadas. */
function ch_user_state(PDO $pdo, $ch, $uid)
{
    $st = $pdo->prepare('SELECT COALESCE(SUM(cpoints), 0) FROM attempts WHERE challenge_id = ? AND user_id = ? AND created_at >= ? AND created_at < ?');
    $st->execute(array((int) $ch['id'], (int) $uid, $ch['starts_at'], $ch['ends_at']));
    $score = max(0, (int) $st->fetchColumn());
    $st = $pdo->prepare('SELECT DISTINCT question_id FROM attempts WHERE challenge_id = ? AND user_id = ? AND correct = 1');
    $st->execute(array((int) $ch['id'], (int) $uid));
    return array($score, $st->fetchAll(PDO::FETCH_COLUMN));
}
