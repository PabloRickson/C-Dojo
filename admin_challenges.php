<?php
/** C Dojo - admin: desafios (criar/editar, montar lista de questões, resultados). PHP 7.1+. */
require_once __DIR__ . '/dojo_challenge.php';
require_once __DIR__ . '/admin_ranking.php';

/** Cria/edita desafio. Retorna array(erro, id). */
function adm_ch_save(PDO $pdo, $id, $p)
{
    $name = isset($p['name']) && is_string($p['name']) ? trim($p['name']) : '';
    $desc = isset($p['description']) && is_string($p['description']) ? trim(str_replace("\r", '', $p['description'])) : '';
    if ($name === '' || !preg_match('//u', $name) || mb_strlen($name, 'UTF-8') > 80 || preg_match('/[\x00-\x1F\x7F<>]/u', $name)) {
        return array('Nome do desafio: 1 a 80 caracteres, sem < ou >.', 0);
    }
    if (!preg_match('//u', $desc) || mb_strlen($desc, 'UTF-8') > 1000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F<>]/u', $desc)) {
        return array('Descrição: até 1000 caracteres, sem < ou >.', 0);
    }
    $s = adm_local_to_utc(isset($p['starts']) ? $p['starts'] : '');
    $e = adm_local_to_utc(isset($p['ends']) ? $p['ends'] : '');
    if ($s === null || $e === null) {
        return array('Datas inválidas.', 0);
    }
    if ($e <= $s) {
        return array('O fim precisa ser depois do início.', 0);
    }
    $pub = !empty($p['is_public']) ? 1 : 0;
    if ($id) {
        $st = $pdo->prepare('UPDATE challenges SET name = ?, description = ?, starts_at = ?, ends_at = ?, is_public = ? WHERE id = ?');
        $st->execute(array($name, $desc, $s, $e, $pub, (int) $id));
        return array('', (int) $id);
    }
    $st = $pdo->prepare('INSERT INTO challenges (name, description, starts_at, ends_at, is_public, created_at) VALUES (?, ?, ?, ?, ?, ?)');
    $st->execute(array($name, $desc, $s, $e, $pub, gmdate('Y-m-d H:i:s')));
    return array('', (int) $pdo->lastInsertId());
}

/** Adiciona questões coladas em JSON (objeto, lista ou {"questions":[...]}). Retorna array(erros[], qtd). */
function adm_ch_add_json(PDO $pdo, $cid, $text)
{
    $data = json_decode((string) $text, true);
    if ($data === null) {
        return array(array('JSON inválido: ' . json_last_error_msg()), 0);
    }
    if (isset($data['questions']) && is_array($data['questions'])) {
        $data = $data['questions'];
    } elseif (is_array($data) && array_keys($data) !== range(0, count($data) - 1)) {
        $data = array($data);
    }
    if (!is_array($data) || !$data) {
        return array(array('Nenhuma questão encontrada.'), 0);
    }
    if (count($data) > 50) {
        return array(array('Máximo de 50 questões por envio.'), 0);
    }
    $clean = array();
    $errs = array();
    foreach ($data as $i => $q) {
        list($v, $e) = ch_normalize_question($q);
        if ($v === null) {
            $errs[] = 'Questão ' . ($i + 1) . ': ' . implode('; ', $e);
        } else {
            $clean[] = $v;
        }
    }
    if ($errs) {
        return array($errs, 0);
    }
    $pdo->beginTransaction();
    try {
        foreach ($clean as $v) {
            $err = '';
            if (ch_add_question($pdo, $cid, $v, $err) === '') {
                throw new RuntimeException($err);
            }
        }
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        return array(array($e->getMessage()), 0);
    }
    return array(array(), count($clean));
}

/** Copia questões do banco (por id) para o desafio. */
function adm_ch_copy_from_bank(PDO $pdo, $cid, $bank, $ids)
{
    $idx = array();
    foreach ($bank['questions'] as $q) {
        if (isset($q['id'])) {
            $idx[$q['id']] = $q;
        }
    }
    $list = array();
    foreach ((array) $ids as $id) {
        if (is_string($id) && isset($idx[$id])) {
            $list[] = $idx[$id];
        }
    }
    if (!$list) {
        return array(array('Nenhuma questão válida selecionada.'), 0);
    }
    return adm_ch_add_json($pdo, $cid, json_encode($list, JSON_UNESCAPED_UNICODE));
}

function adm_ch_move_q(PDO $pdo, $cid, $qid, $dir)
{
    $st = $pdo->prepare('SELECT id FROM challenge_questions WHERE challenge_id = ? ORDER BY pos, id');
    $st->execute(array((int) $cid));
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    $i = array_search($qid, $ids, true);
    $j = $dir === 'up' ? $i - 1 : $i + 1;
    if ($i === false || $j < 0 || $j >= count($ids)) {
        return false;
    }
    $t = $ids[$i];
    $ids[$i] = $ids[$j];
    $ids[$j] = $t;
    $up = $pdo->prepare('UPDATE challenge_questions SET pos = ? WHERE id = ? AND challenge_id = ?');
    foreach ($ids as $k => $id) {
        $up->execute(array($k + 1, $id, (int) $cid));
    }
    return true;
}

function adm_ch_delete_q(PDO $pdo, $cid, $qid)
{
    $pdo->prepare('DELETE FROM challenge_questions WHERE id = ? AND challenge_id = ?')->execute(array($qid, (int) $cid));
    $st = $pdo->prepare('SELECT id FROM challenge_questions WHERE challenge_id = ? ORDER BY pos, id');
    $st->execute(array((int) $cid));
    $up = $pdo->prepare('UPDATE challenge_questions SET pos = ? WHERE id = ?');
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $k => $id) {
        $up->execute(array($k + 1, $id));
    }
}

/** Substitui o conteúdo de uma questão (mesmo id). Retorna mensagem de erro ou ''. */
function adm_ch_update_q(PDO $pdo, $cid, $qid, $json)
{
    $data = json_decode((string) $json, true);
    if (!is_array($data)) {
        return 'JSON inválido.';
    }
    list($v, $e) = ch_normalize_question($data);
    if ($v === null) {
        return implode('; ', $e);
    }
    $st = $pdo->prepare('UPDATE challenge_questions SET lv = ?, body = ? WHERE id = ? AND challenge_id = ?');
    $st->execute(array($v['lv'], json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $qid, (int) $cid));
    return '';
}

function adm_ch_preview($q)
{
    $t = '';
    if (isset($q['p']['pt']) && is_string($q['p']['pt'])) {
        $t = $q['p']['pt'];
    } elseif (isset($q['c']) && is_string($q['c'])) {
        $t = $q['c'];
    }
    $t = preg_replace('/\s+/u', ' ', $t);
    return mb_strlen($t, 'UTF-8') > 90 ? mb_substr($t, 0, 90, 'UTF-8') . '…' : $t;
}
