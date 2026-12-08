<?php
/**
 * C Dojo - funções do painel admin
 * Compatível com PHP 7.1+ (sem arrow functions / typed properties).
 */

define('DOJO_ROOT', __DIR__);
define('DOJO_DATA', DOJO_ROOT . '/data');
define('DOJO_BANK', DOJO_DATA . '/bank.json');            // banco mestre (privado, com gabarito)
define('DOJO_PUBLIC', DOJO_ROOT . '/bank-public.json');   // cópia pública (sem gabarito)
define('DOJO_LEGACY', DOJO_ROOT . '/bank.json');          // cópia completa temporária (app v2.4.x)
define('DOJO_CONFIG', DOJO_DATA . '/config.php');
define('DOJO_AUTH', DOJO_DATA . '/auth.php');
define('DOJO_BACKUPS', DOJO_DATA . '/backups');
define('DOJO_ATTEMPTS', DOJO_DATA . '/attempts.json');
define('DOJO_DEFAULT_PASS', 'a1s2d3');
define('DOJO_MAX_BACKUPS', 20);

$GLOBALS['DOJO_LEVELS'] = array('easy', 'medium', 'hard');
$GLOBALS['DOJO_TYPES']  = array('mcq', 'fill', 'type', 'read', 'add');

/* ------------------------------------------------------------------ */
/* Setup / auth                                                        */
/* ------------------------------------------------------------------ */

function dojo_setup()
{
    if (!is_dir(DOJO_DATA)) {
        @mkdir(DOJO_DATA, 0755, true);
    }
    if (!is_dir(DOJO_BACKUPS)) {
        @mkdir(DOJO_BACKUPS, 0755, true);
    }
    $ht = DOJO_DATA . '/.htaccess';
    if (!file_exists($ht)) {
        @file_put_contents($ht, "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    if (!file_exists(DOJO_AUTH)) {
        dojo_write_auth(password_hash(DOJO_DEFAULT_PASS, PASSWORD_DEFAULT));
    }
    // Migração única: banco mestre sai da raiz (pública) para data/ (privada)
    if (!file_exists(DOJO_BANK) && file_exists(DOJO_LEGACY)) {
        @copy(DOJO_LEGACY, DOJO_BANK);
    }
    if (file_exists(DOJO_BANK) && !file_exists(DOJO_PUBLIC)) {
        dojo_publish();
    }
}

/** Config opcional (data/config.php). Sem arquivo = padrões. */
function dojo_config($reset = false)
{
    static $c = null;
    if ($reset) {
        $c = null;
    }
    if ($c === null) {
        $c = array('legacy_full_bank' => false);
        if (file_exists(DOJO_CONFIG)) {
            $x = include DOJO_CONFIG;
            if (is_array($x)) {
                $c = array_merge($c, $x);
            }
        }
    }
    return $c;
}

/** Remove gabarito (a) e explicação (e) de uma pergunta para a cópia pública. */
function dojo_public_bank($bank)
{
    $out = $bank;
    $out['questions'] = array();
    foreach ($bank['questions'] as $q) {
        unset($q['a'], $q['e']);
        $out['questions'][] = $q;
    }
    return $out;
}

function dojo_write_atomic($path, $json)
{
    $tmp = DOJO_DATA . '/tmp-' . getmypid() . '-' . mt_rand();
    if (file_put_contents($tmp, $json) === false) {
        return false;
    }
    if (!@rename($tmp, $path)) {
        $ok = file_put_contents($path, $json) !== false;
        @unlink($tmp);
        return $ok;
    }
    return true;
}

/** Gera bank-public.json (e, enquanto o flag legado estiver ligado, bank.json completo na raiz). */
function dojo_publish()
{
    $bank = dojo_load_bank();
    $pub = dojo_encode(dojo_public_bank($bank));
    if ($pub === false || !dojo_write_atomic(DOJO_PUBLIC, $pub)) {
        return false;
    }
    $cfg = dojo_config();
    if (!empty($cfg['legacy_full_bank'])) {
        $full = dojo_encode($bank);
        return $full !== false && dojo_write_atomic(DOJO_LEGACY, $full);
    }
    if (file_exists(DOJO_LEGACY)) {
        @unlink(DOJO_LEGACY);
    }
    return true;
}

function dojo_write_auth($hash)
{
    $code = "<?php\n// Gerado pelo admin. Não edite à mão.\nreturn " . var_export(array('hash' => $hash, 'updated' => date('c')), true) . ";\n";
    return file_put_contents(DOJO_AUTH, $code, LOCK_EX) !== false;
}

function dojo_auth_hash()
{
    // Lê o arquivo como texto (sem include) para não depender do cache de opcode do PHP:
    // com opcache ativo, um include poderia devolver a senha antiga logo após a troca.
    $src = @file_get_contents(DOJO_AUTH);
    if ($src !== false && preg_match("/'hash'\s*=>\s*'([^']*)'/", $src, $m)) {
        return $m[1];
    }
    return '';
}

function dojo_check_password($pass)
{
    $h = dojo_auth_hash();
    return $h !== '' && password_verify((string) $pass, $h);
}

function dojo_set_password($new)
{
    return dojo_write_auth(password_hash($new, PASSWORD_DEFAULT));
}

/* Bloqueio simples por IP: 5 erros => 5 min */
function dojo_attempts_load()
{
    $d = @json_decode((string) @file_get_contents(DOJO_ATTEMPTS), true);
    return is_array($d) ? $d : array();
}

function dojo_ip_key()
{
    return md5(isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'cli');
}

function dojo_locked_seconds()
{
    $d = dojo_attempts_load();
    $k = dojo_ip_key();
    if (isset($d[$k]) && $d[$k]['n'] >= 5 && $d[$k]['t'] > time()) {
        return $d[$k]['t'] - time();
    }
    return 0;
}

function dojo_attempt_fail()
{
    $d = dojo_attempts_load();
    $k = dojo_ip_key();
    $now = time();
    foreach ($d as $kk => $v) { // limpa expirados
        if ($v['t'] < $now - 3600) {
            unset($d[$kk]);
        }
    }
    $n = (isset($d[$k]) && $d[$k]['t'] > $now) ? $d[$k]['n'] + 1 : 1;
    $d[$k] = array('n' => $n, 't' => $now + 300);
    @file_put_contents(DOJO_ATTEMPTS, json_encode($d), LOCK_EX);
}

function dojo_attempt_clear()
{
    $d = dojo_attempts_load();
    unset($d[dojo_ip_key()]);
    @file_put_contents(DOJO_ATTEMPTS, json_encode($d), LOCK_EX);
}

/* ------------------------------------------------------------------ */
/* Banco (bank.json)                                                   */
/* ------------------------------------------------------------------ */

function dojo_load_bank()
{
    $raw = @file_get_contents(DOJO_BANK);
    $b = json_decode((string) $raw, true);
    if (!is_array($b)) {
        $b = array('version' => '1.0.0', 'units' => array(), 'cards' => array(), 'questions' => array());
    }
    foreach (array('units', 'cards', 'questions') as $k) {
        if (!isset($b[$k]) || !is_array($b[$k])) {
            $b[$k] = array();
        }
    }
    return $b;
}

function dojo_encode($data, $pretty = false)
{
    $f = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    if ($pretty) {
        $f |= JSON_PRETTY_PRINT;
    }
    return json_encode($data, $f);
}

function dojo_backup($note)
{
    if (!file_exists(DOJO_BANK)) {
        return;
    }
    $note = preg_replace('/[^a-z0-9_-]/i', '', $note);
    $base = DOJO_BACKUPS . '/bank-' . date('Ymd-His') . '-' . $note;
    $name = $base . '.json';
    for ($i = 2; file_exists($name) && $i < 100; $i++) { // não sobrescreve backup do mesmo segundo
        $name = $base . '-' . $i . '.json';
    }
    @copy(DOJO_BANK, $name);
    $all = glob(DOJO_BACKUPS . '/bank-*.json');
    if ($all && count($all) > DOJO_MAX_BACKUPS) {
        sort($all);
        $rm = array_slice($all, 0, count($all) - DOJO_MAX_BACKUPS);
        foreach ($rm as $f) {
            @unlink($f);
        }
    }
}

/** Grava com lock + backup + arquivo temporário (atômico). */
function dojo_save_bank($bank, $note, &$err)
{
    $json = dojo_encode($bank);
    if ($json === false) {
        $err = 'Falha ao gerar JSON: ' . json_last_error_msg();
        return false;
    }
    $lock = fopen(DOJO_DATA . '/.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        $err = 'Não consegui travar o arquivo para escrita.';
        return false;
    }
    dojo_backup($note);
    $ok = dojo_write_atomic(DOJO_BANK, $json);
    if ($ok) {
        $ok = dojo_publish();
    }
    flock($lock, LOCK_UN);
    fclose($lock);
    if (!$ok) {
        $err = 'Sem permissão para gravar bank.json. Verifique as permissões da pasta.';
        return false;
    }
    return true;
}

function dojo_list_backups()
{
    $all = glob(DOJO_BACKUPS . '/bank-*.json');
    if (!$all) {
        return array();
    }
    rsort($all);
    $out = array();
    foreach ($all as $f) {
        $out[] = array('name' => basename($f), 'size' => filesize($f), 'time' => filemtime($f));
    }
    return $out;
}

/* ------------------------------------------------------------------ */
/* Validação                                                           */
/* ------------------------------------------------------------------ */

function dojo_unit_map($bank)
{
    $m = array();
    foreach ($bank['units'] as $u) {
        if (!isset($u['id'])) {
            continue;
        }
        $subs = array();
        if (isset($u['subs']) && is_array($u['subs'])) {
            foreach ($u['subs'] as $s) {
                if (isset($s['id'])) {
                    $subs[] = $s['id'];
                }
            }
        }
        $m[$u['id']] = $subs;
    }
    return $m;
}

function dojo_bi($v, $label, &$e, $required)
{
    if ($v === null) {
        if ($required) {
            $e[] = "'$label' é obrigatório";
        }
        return null;
    }
    if (is_string($v)) {
        if (trim($v) === '') {
            $e[] = "'$label' está vazio";
            return null;
        }
        return array('pt' => $v, 'es' => $v);
    }
    if (is_array($v) && isset($v['pt']) && is_string($v['pt']) && trim($v['pt']) !== '') {
        $es = (isset($v['es']) && is_string($v['es']) && trim($v['es']) !== '') ? $v['es'] : $v['pt'];
        return array('pt' => $v['pt'], 'es' => $es);
    }
    $e[] = "'$label' deve ser texto ou {\"pt\":\"...\",\"es\":\"...\"}";
    return null;
}

/** Retorna array(item_normalizado|null, erros[]) */
function dojo_validate_question($q, $units)
{
    $e = array();
    if (!is_array($q) || (array_keys($q) === range(0, count($q) - 1) && count($q) > 0)) {
        return array(null, array('questão deve ser um objeto JSON'));
    }
    foreach (array('u', 's', 'lv', 't') as $k) {
        if (!isset($q[$k]) || !is_string($q[$k]) || $q[$k] === '') {
            $e[] = "campo '$k' é obrigatório (texto)";
        }
    }
    if ($e) {
        return array(null, $e);
    }
    if (!isset($units[$q['u']])) {
        $e[] = "unidade '{$q['u']}' não existe (válidas: " . implode(', ', array_keys($units)) . ')';
    } elseif (!in_array($q['s'], $units[$q['u']], true)) {
        $e[] = "subtópico '{$q['s']}' não pertence à unidade {$q['u']} (válidos: " . implode(', ', $units[$q['u']]) . ')';
    }
    if (!in_array($q['lv'], $GLOBALS['DOJO_LEVELS'], true)) {
        $e[] = "'lv' deve ser: easy, medium ou hard";
    }
    if (!in_array($q['t'], $GLOBALS['DOJO_TYPES'], true)) {
        $e[] = "'t' deve ser: " . implode(', ', $GLOBALS['DOJO_TYPES']);
        return array(null, $e);
    }
    $t = $q['t'];
    $p = dojo_bi(isset($q['p']) ? $q['p'] : null, 'p', $e, $t === 'mcq');
    $expl = dojo_bi(isset($q['e']) ? $q['e'] : null, 'e', $e, true);
    $c = isset($q['c']) ? $q['c'] : null;
    if ($c !== null && !is_string($c)) {
        $e[] = "'c' deve ser texto (código) ou null";
        $c = null;
    }
    if (in_array($t, array('fill', 'type', 'add'), true)) {
        if ($c === null || strpos($c, '___') === false) {
            $e[] = "tipo '$t' exige 'c' com o marcador ___ onde está a lacuna";
        }
    }
    if ($t === 'read' && ($c === null || trim($c) === '')) {
        $e[] = "tipo 'read' exige 'c' (código a ser lido)";
    }

    $o = null;
    $a = isset($q['a']) ? $q['a'] : null;
    if ($t === 'type') {
        if (!is_array($a) || !$a) {
            $e[] = "tipo 'type' exige 'a' como lista de respostas aceitas, ex: [\";\"]";
        } else {
            $na = array();
            foreach ($a as $x) {
                if (!is_string($x) && !is_int($x)) {
                    $e[] = "'a' só aceita textos";
                    break;
                }
                $na[] = (string) $x;
            }
            $a = $na;
        }
    } else {
        if (!isset($q['o']) || !is_array($q['o']) || count($q['o']) < 2) {
            $e[] = "'o' deve ser lista com pelo menos 2 opções";
        } else {
            $o = array();
            foreach ($q['o'] as $i => $op) {
                if ($t === 'mcq' && is_string($op) && trim($op) !== '') {
                    $o[] = $op; // opção em código/símbolo: mantém texto simples (o app mostra em fonte monoespaçada)
                } elseif ($t === 'mcq' || is_array($op)) { // read/fill/add aceitam {pt,es} em casos como mensagens localizadas
                    $b = dojo_bi($op, "o[$i]", $e, true);
                    if ($b !== null) {
                        $o[] = $b;
                    }
                } elseif (is_string($op) || is_int($op) || is_float($op)) {
                    $o[] = (string) $op;
                } else {
                    $e[] = "o[$i] deve ser texto";
                }
            }
        }
        if (!is_int($a)) {
            $e[] = "'a' deve ser o índice (número inteiro, começando em 0) da opção correta";
        } elseif (is_array($o) && ($a < 0 || $a >= count($o))) {
            $e[] = "'a' = $a fora do intervalo (0 a " . (count($o) - 1) . ')';
        }
    }
    if ($e) {
        return array(null, $e);
    }
    $out = array(
        'id' => (isset($q['id']) && is_string($q['id']) && $q['id'] !== '') ? $q['id'] : '',
        'u' => $q['u'], 's' => $q['s'], 'lv' => $q['lv'], 't' => $t,
        'p' => $p, 'c' => $c, 'e' => $expl,
    );
    if ($o !== null) {
        $out['o'] = $o;
    }
    $out['a'] = $a;
    return array($out, array());
}

function dojo_validate_card($c, $units)
{
    $e = array();
    if (!is_array($c)) {
        return array(null, array('cartão deve ser um objeto JSON'));
    }
    foreach (array('u', 's', 'k') as $k) {
        if (!isset($c[$k]) || !is_string($c[$k]) || $c[$k] === '') {
            $e[] = "campo '$k' é obrigatório (texto)";
        }
    }
    if (isset($c['ex']) && !is_string($c['ex'])) {
        $e[] = "campo 'ex' deve ser texto (pode ser vazio)";
    }
    if ($e) {
        return array(null, $e);
    }
    if (!isset($units[$c['u']])) {
        $e[] = "unidade '{$c['u']}' não existe";
    } elseif (!in_array($c['s'], $units[$c['u']], true)) {
        $e[] = "subtópico '{$c['s']}' não pertence à unidade {$c['u']}";
    }
    $d = dojo_bi(isset($c['d']) ? $c['d'] : null, 'd', $e, true);
    if ($e) {
        return array(null, $e);
    }
    return array(array(
        'id' => (isset($c['id']) && is_string($c['id'])) ? $c['id'] : '',
        'u' => $c['u'], 's' => $c['s'], 'k' => $c['k'], 'ex' => isset($c['ex']) ? $c['ex'] : '', 'd' => $d,
    ), array());
}

/** Próximo id livre: "u2-q045" / "u2-c146" */
function dojo_next_id($list, $u, $letter)
{
    $max = 0;
    $prefix = $u . '-' . $letter;
    foreach ($list as $it) {
        if (isset($it['id']) && strpos($it['id'], $prefix) === 0) {
            $n = (int) substr($it['id'], strlen($prefix));
            if ($n > $max) {
                $max = $n;
            }
        }
    }
    return $prefix . sprintf('%03d', $max + 1);
}

/**
 * Processa o texto colado (objeto, lista ou {questions:[], cards:[]}).
 * Retorna array(newQuestions, newCards, errors[], warnings[])
 */
function dojo_parse_insert($text, $bank)
{
    $errors = array();
    $warn = array();
    $text = trim($text);
    if ($text === '') {
        return array(array(), array(), array('Cole o JSON antes de enviar.'), array());
    }
    $data = json_decode($text, true);
    if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
        return array(array(), array(), array('JSON inválido: ' . json_last_error_msg()), array());
    }
    if (!is_array($data)) {
        return array(array(), array(), array('O JSON deve ser um objeto ou lista.'), array());
    }
    $qs = array();
    $cs = array();
    $isList = ($data === array()) || (array_keys($data) === range(0, count($data) - 1));
    if (!$isList && (isset($data['questions']) || isset($data['cards']))) {
        $qs = isset($data['questions']) && is_array($data['questions']) ? $data['questions'] : array();
        $cs = isset($data['cards']) && is_array($data['cards']) ? $data['cards'] : array();
    } elseif ($isList) {
        foreach ($data as $it) {
            if (is_array($it) && isset($it['t'])) {
                $qs[] = $it;
            } elseif (is_array($it) && isset($it['k'])) {
                $cs[] = $it;
            } else {
                $qs[] = $it; // vai gerar erro claro na validação
            }
        }
    } else {
        if (isset($data['t'])) {
            $qs[] = $data;
        } elseif (isset($data['k'])) {
            $cs[] = $data;
        } else {
            $qs[] = $data;
        }
    }

    $units = dojo_unit_map($bank);
    $existingQ = array();
    foreach ($bank['questions'] as $x) {
        $existingQ[$x['id']] = true;
    }
    $existingC = array();
    foreach ($bank['cards'] as $x) {
        $existingC[$x['id']] = true;
    }
    $allQ = $bank['questions'];
    $allC = $bank['cards'];
    $outQ = array();
    $outC = array();

    foreach ($qs as $i => $q) {
        list($v, $ee) = dojo_validate_question($q, $units);
        $label = 'Questão #' . ($i + 1);
        if ($ee) {
            foreach ($ee as $m) {
                $errors[] = "$label: $m";
            }
            continue;
        }
        if ($v['id'] === '') {
            $v['id'] = dojo_next_id($allQ, $v['u'], 'q');
        } elseif (isset($existingQ[$v['id']])) {
            $errors[] = "$label: id '{$v['id']}' já existe (omita o id para gerar automático)";
            continue;
        }
        $existingQ[$v['id']] = true;
        $allQ[] = $v;
        $outQ[] = $v;
        if ($v['t'] !== 'type' && !isset($q['e']['es']) && is_array($q['e'])) {
            $warn[] = "$label: sem tradução 'es' na explicação — copiei o texto em pt.";
        }
    }
    foreach ($cs as $i => $c) {
        list($v, $ee) = dojo_validate_card($c, $units);
        $label = 'Cartão #' . ($i + 1);
        if ($ee) {
            foreach ($ee as $m) {
                $errors[] = "$label: $m";
            }
            continue;
        }
        if ($v['id'] === '') {
            $v['id'] = dojo_next_id($allC, $v['u'], 'c');
        } elseif (isset($existingC[$v['id']])) {
            $errors[] = "$label: id '{$v['id']}' já existe";
            continue;
        }
        $existingC[$v['id']] = true;
        $allC[] = $v;
        $outC[] = $v;
    }
    if (!$errors && !$outQ && !$outC) {
        $errors[] = 'Nada para inserir.';
    }
    return array($outQ, $outC, $errors, $warn);
}

/** Valida o banco inteiro (editor avançado). */
function dojo_validate_bank($b)
{
    $errors = array();
    if (!is_array($b)) {
        return array('O JSON raiz deve ser um objeto.');
    }
    foreach (array('units', 'cards', 'questions') as $k) {
        if (!isset($b[$k]) || !is_array($b[$k])) {
            $errors[] = "Faltou a lista '$k'.";
        }
    }
    if ($errors) {
        return $errors;
    }
    $units = dojo_unit_map($b);
    if (!$units) {
        $errors[] = "'units' está vazio ou sem ids.";
    }
    if (function_exists('adm_units_validate')) {
        foreach (adm_units_validate($b) as $m) {
            $errors[] = $m;
        }
    }
    $seen = array();
    foreach ($b['questions'] as $i => $q) {
        list($v, $ee) = dojo_validate_question($q, $units);
        $id = is_array($q) && isset($q['id']) ? $q['id'] : "#" . ($i + 1);
        foreach ($ee as $m) {
            $errors[] = "questão $id: $m";
        }
        if (is_array($q) && (!isset($q['id']) || $q['id'] === '')) {
            $errors[] = "questão #" . ($i + 1) . ": sem id";
        } elseif (is_array($q) && isset($seen['q' . $q['id']])) {
            $errors[] = "questão $id: id duplicado";
        }
        if (is_array($q) && isset($q['id'])) {
            $seen['q' . $q['id']] = true;
        }
        if (count($errors) > 30) {
            $errors[] = '… (mais erros omitidos)';
            return $errors;
        }
    }
    foreach ($b['cards'] as $i => $c) {
        list($v, $ee) = dojo_validate_card($c, $units);
        $id = is_array($c) && isset($c['id']) ? $c['id'] : "#" . ($i + 1);
        foreach ($ee as $m) {
            $errors[] = "cartão $id: $m";
        }
        if (is_array($c) && isset($c['id'])) {
            if (isset($seen['c' . $c['id']])) {
                $errors[] = "cartão $id: id duplicado";
            }
            $seen['c' . $c['id']] = true;
        }
        if (count($errors) > 30) {
            $errors[] = '… (mais erros omitidos)';
            return $errors;
        }
    }
    return $errors;
}

function dojo_find_index($list, $id)
{
    foreach ($list as $i => $it) {
        if (isset($it['id']) && $it['id'] === $id) {
            return $i;
        }
    }
    return -1;
}
