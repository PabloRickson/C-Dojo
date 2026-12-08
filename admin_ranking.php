<?php
/** C Dojo - admin: períodos e usuários (funções). PHP 7.1+. Datas no banco em UTC; admin em America/Sao_Paulo. */
require_once __DIR__ . '/dojo_db.php';

function adm_tz() { return new DateTimeZone('America/Sao_Paulo'); }

/** "2026-12-02T10:00" (hora de Brasília) -> "2026-12-02 13:00:00" UTC, ou null. */
function adm_local_to_utc($s)
{
    if (!is_string($s) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})$/D', $s, $m)) {
        return null;
    }
    if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[1] < 2020 || (int) $m[1] > 2100) {
        return null;
    }
    $d = new DateTime($m[1] . '-' . $m[2] . '-' . $m[3] . ' ' . $m[4] . ':' . $m[5] . ':00', adm_tz());
    $d->setTimezone(new DateTimeZone('UTC'));
    return $d->format('Y-m-d H:i:s');
}
function adm_utc_to_local($s, $fmt = 'd/m/Y H:i')
{
    $d = new DateTime($s, new DateTimeZone('UTC'));
    $d->setTimezone(adm_tz());
    return $d->format($fmt);
}

/** Retorna mensagem de erro ou '' (e grava). */
function adm_period_save(PDO $pdo, $id, $name, $start, $end, $public)
{
    $name = trim((string) $name);
    if (!preg_match('//u', $name) || mb_strlen($name, 'UTF-8') < 1 || mb_strlen($name, 'UTF-8') > 80 || preg_match('/[\x00-\x1F\x7F]/u', $name)) {
        return 'Nome do período: 1 a 80 caracteres.';
    }
    $s = adm_local_to_utc($start);
    $e = adm_local_to_utc($end);
    if ($s === null || $e === null) {
        return 'Datas inválidas.';
    }
    if ($e <= $s) {
        return 'O fim precisa ser depois do início.';
    }
    $pub = $public ? 1 : 0;
    if ($id) {
        $st = $pdo->prepare('UPDATE periods SET name = ?, starts_at = ?, ends_at = ?, is_public = ? WHERE id = ?');
        $st->execute(array($name, $s, $e, $pub, (int) $id));
    } else {
        $st = $pdo->prepare('INSERT INTO periods (name, starts_at, ends_at, is_public, created_at) VALUES (?, ?, ?, ?, ?)');
        $st->execute(array($name, $s, $e, $pub, gmdate('Y-m-d H:i:s')));
    }
    return '';
}

function adm_temp_password()
{
    $a = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $p = '';
    for ($i = 0; $i < 10; $i++) {
        $p .= $a[random_int(0, strlen($a) - 1)];
    }
    return $p;
}

function adm_users_search(PDO $pdo, $q)
{
    $sql = 'SELECT u.id, u.username, u.real_name, u.status, u.created_at, u.last_login_at,
                   (SELECT COUNT(*) FROM attempts a WHERE a.user_id = u.id) AS n_att,
                   (SELECT COALESCE(SUM(a.points), 0) FROM attempts a WHERE a.user_id = u.id) AS pts_raw
            FROM users u';
    $args = array();
    if ($q !== '') {
        $like = '%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $q) . '%';
        $sql .= ' WHERE u.username LIKE ? OR u.real_name LIKE ?';
        $args = array($like, $like);
    }
    $sql .= ' ORDER BY u.created_at DESC, u.id DESC LIMIT 200';
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}
