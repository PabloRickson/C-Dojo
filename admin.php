<?php
/**
 * C Dojo - Painel Admin (usuário único)
 * Senha inicial: a1s2d3 (troque na aba "Senha").
 * Compatível com PHP 7.1+
 */
require __DIR__ . '/admin_lib.php';
require __DIR__ . '/admin_ranking.php';
require __DIR__ . '/admin_units.php';
require __DIR__ . '/admin_challenges.php';
date_default_timezone_set('America/Sao_Paulo');
dojo_setup();

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
session_name('dojo_admin');
session_set_cookie_params(0, '/', '', $https, true);
session_start();

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function flash($type, $msg) { $_SESSION['flash'][] = array($type, $msg); }
function go($qs = '') { header('Location: admin.php' . ($qs !== '' ? '?' . $qs : '')); exit; }
function logged() { return !empty($_SESSION['admin']); }

if (isset($_GET['download']) && $_GET['download'] === 'bank' && logged() && file_exists(DOJO_BANK)) {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="bank.json"');
    readfile(DOJO_BANK);
    exit;
}

/* ------------------------------------------------------------------ */
/* POST                                                                */
/* ------------------------------------------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = isset($_POST['action']) ? $_POST['action'] : '';
    if (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf'], (string) $_POST['csrf'])) {
        flash('err', 'Sessão expirada. Tente de novo.');
        go();
    }

    if ($act === 'login') {
        $lock = dojo_locked_seconds();
        if ($lock > 0) {
            flash('err', 'Muitas tentativas. Aguarde ' . ceil($lock / 60) . ' min.');
            go();
        }
        if (dojo_check_password(isset($_POST['password']) ? $_POST['password'] : '')) {
            dojo_attempt_clear();
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            go();
        }
        dojo_attempt_fail();
        flash('err', 'Senha incorreta.');
        go();
    }

    if (!logged()) {
        go();
    }

    if ($act === 'logout') {
        $_SESSION = array();
        session_destroy();
        header('Location: admin.php');
        exit;
    }

    $bank = dojo_load_bank();

    if (in_array($act, array('ch_save', 'ch_delete', 'ch_add_json', 'ch_copy', 'ch_q_move', 'ch_q_delete', 'ch_q_update'), true)) {
        $cid = isset($_POST['cid']) ? (int) $_POST['cid'] : 0;
        $qid = isset($_POST['qid']) && is_string($_POST['qid']) ? $_POST['qid'] : '';
        try {
            $pdo = dojo_pdo();
            if ($act === 'ch_save') {
                list($m, $nid) = adm_ch_save($pdo, $cid, $_POST);
                flash($m === '' ? 'ok' : 'err', $m === '' ? 'Desafio salvo.' : $m);
                go($m === '' ? 'tab=challenges&c=' . $nid : 'tab=challenges' . ($cid ? '&edit=' . $cid : ''));
            }
            $st = $pdo->prepare('SELECT id FROM challenges WHERE id = ?');
            $st->execute(array($cid));
            if (!$st->fetchColumn()) {
                flash('err', 'Desafio não encontrado.');
                go('tab=challenges');
            }
            if ($act === 'ch_delete') {
                $pdo->prepare('DELETE FROM challenges WHERE id = ?')->execute(array($cid));
                flash('ok', 'Desafio excluído com suas questões (os pontos já ganhos no ranking geral continuam).');
                go('tab=challenges');
            }
            if ($act === 'ch_add_json') {
                list($errs, $n) = adm_ch_add_json($pdo, $cid, isset($_POST['json']) ? $_POST['json'] : '');
                if ($errs) { foreach ($errs as $m) { flash('err', $m); } $_SESSION['keep_ch_json'] = isset($_POST['json']) ? $_POST['json'] : ''; }
                else { flash('ok', $n . ' questão(ões) adicionada(s).'); unset($_SESSION['keep_ch_json']); }
            } elseif ($act === 'ch_copy') {
                list($errs, $n) = adm_ch_copy_from_bank($pdo, $cid, $bank, isset($_POST['ids']) && is_array($_POST['ids']) ? $_POST['ids'] : array());
                if ($errs) { foreach ($errs as $m) { flash('err', $m); } } else { flash('ok', $n . ' questão(ões) copiada(s) do banco para o desafio.'); }
            } elseif ($act === 'ch_q_move') {
                if (!adm_ch_move_q($pdo, $cid, $qid, isset($_POST['dir']) && $_POST['dir'] === 'up' ? 'up' : 'down')) { flash('err', 'Não dá para mover nessa direção.'); }
            } elseif ($act === 'ch_q_delete') {
                adm_ch_delete_q($pdo, $cid, $qid);
                flash('ok', 'Questão removida do desafio.');
            } elseif ($act === 'ch_q_update') {
                $m = adm_ch_update_q($pdo, $cid, $qid, isset($_POST['json']) ? $_POST['json'] : '');
                flash($m === '' ? 'ok' : 'err', $m === '' ? 'Questão atualizada.' : $m);
            }
            go('tab=challenges&c=' . $cid . ($act === 'ch_q_update' && isset($m) && $m !== '' ? '&eq=' . urlencode($qid) : ''));
        } catch (Exception $e) {
            flash('err', 'Erro no banco: ' . $e->getMessage());
            go('tab=challenges');
        }
    }

    if ($act === 'unit_new' || $act === 'unit_save' || $act === 'unit_move' || $act === 'unit_delete') {
        $err = '';
        $ok = false;
        $okmsg = 'Salvo.';
        $uid = isset($_POST['uid']) && is_string($_POST['uid']) ? $_POST['uid'] : '';
        if ($act === 'unit_new') {
            $nid = adm_unit_new($bank, $_POST, $err);
            $ok = $nid !== '';
            $okmsg = 'Unidade criada (' . $nid . '). Ela já tem um subtópico "Geral": renomeie e adicione questões na aba Inserir usando u="' . $nid . '".';
        } elseif ($act === 'unit_save') {
            $ok = adm_unit_save($bank, $uid, $_POST, $err);
            $okmsg = 'Unidade salva.';
        } elseif ($act === 'unit_move') {
            $ok = adm_unit_move($bank, $uid, isset($_POST['dir']) && $_POST['dir'] === 'up' ? 'up' : 'down');
            $okmsg = 'Ordem alterada.';
            if (!$ok) { $err = 'Não dá para mover nessa direção.'; }
        } else {
            $ok = adm_unit_delete($bank, $uid, $err);
            $okmsg = 'Unidade excluída.';
        }
        if ($ok) {
            $ve = adm_units_validate($bank);
            if ($ve) { $ok = false; $err = implode(' ', $ve); }
        }
        if ($ok && !dojo_save_bank($bank, 'units', $err)) { $ok = false; }
        flash($ok ? 'ok' : 'err', $ok ? $okmsg : $err);
        go('tab=units');
    }

    if ($act === 'insert') {
        $text = isset($_POST['json']) ? $_POST['json'] : '';
        $_SESSION['keep_insert'] = $text;
        list($nq, $nc, $errs, $warn) = dojo_parse_insert($text, $bank);
        if ($errs) {
            foreach ($errs as $m) { flash('err', $m); }
            go('tab=insert');
        }
        foreach ($warn as $m) { flash('warn', $m); }
        if (!empty($_POST['dry'])) {
            flash('ok', 'Validação OK: ' . count($nq) . ' questão(ões) e ' . count($nc) . ' cartão(ões) prontos para inserir (nada foi salvo).');
            go('tab=insert');
        }
        $bank['questions'] = array_merge($bank['questions'], $nq);
        $bank['cards'] = array_merge($bank['cards'], $nc);
        $err = '';
        if (!dojo_save_bank($bank, 'insert', $err)) {
            flash('err', $err);
            go('tab=insert');
        }
        unset($_SESSION['keep_insert']);
        $ids = array();
        foreach (array_merge($nq, $nc) as $x) { $ids[] = $x['id']; }
        flash('ok', 'Inserido: ' . count($nq) . ' questão(ões), ' . count($nc) . ' cartão(ões). IDs: ' . implode(', ', array_slice($ids, 0, 15)) . (count($ids) > 15 ? '…' : ''));
        go('tab=insert');
    }

    if ($act === 'save_item') {
        $kind = (isset($_POST['kind']) && $_POST['kind'] === 'c') ? 'c' : 'q';
        $orig = isset($_POST['orig_id']) ? $_POST['orig_id'] : '';
        $text = isset($_POST['json']) ? $_POST['json'] : '';
        $key = $kind === 'c' ? 'cards' : 'questions';
        $back = 'tab=edit&kind=' . $kind . '&id=' . urlencode($orig);
        $_SESSION['keep_edit'] = $text;
        $data = json_decode($text, true);
        if (!is_array($data)) {
            flash('err', 'JSON inválido: ' . json_last_error_msg());
            go($back);
        }
        $units = dojo_unit_map($bank);
        list($v, $ee) = $kind === 'c' ? dojo_validate_card($data, $units) : dojo_validate_question($data, $units);
        if ($ee) {
            foreach ($ee as $m) { flash('err', $m); }
            go($back);
        }
        $idx = dojo_find_index($bank[$key], $orig);
        if ($idx < 0) {
            flash('err', 'Item original não encontrado.');
            go('tab=' . ($kind === 'c' ? 'cards' : 'questions'));
        }
        if ($v['id'] === '') { $v['id'] = $orig; }
        if ($v['id'] !== $orig && dojo_find_index($bank[$key], $v['id']) >= 0) {
            flash('err', "O id '{$v['id']}' já existe.");
            go($back);
        }
        $bank[$key][$idx] = $v;
        $err = '';
        if (!dojo_save_bank($bank, 'edit', $err)) {
            flash('err', $err);
            go($back);
        }
        unset($_SESSION['keep_edit']);
        flash('ok', "Item {$v['id']} atualizado.");
        go('tab=' . ($kind === 'c' ? 'cards' : 'questions'));
    }

    if ($act === 'delete') {
        $kind = (isset($_POST['kind']) && $_POST['kind'] === 'c') ? 'c' : 'q';
        $key = $kind === 'c' ? 'cards' : 'questions';
        $id = isset($_POST['id']) ? $_POST['id'] : '';
        $idx = dojo_find_index($bank[$key], $id);
        if ($idx < 0) {
            flash('err', 'Item não encontrado.');
        } else {
            array_splice($bank[$key], $idx, 1);
            $err = '';
            if (dojo_save_bank($bank, 'delete', $err)) {
                flash('ok', "Item $id excluído (backup criado).");
            } else {
                flash('err', $err);
            }
        }
        go('tab=' . ($kind === 'c' ? 'cards' : 'questions'));
    }

    if ($act === 'save_raw') {
        $text = isset($_POST['json']) ? $_POST['json'] : '';
        $_SESSION['keep_raw'] = $text;
        $data = json_decode($text, true);
        if (!is_array($data)) {
            flash('err', 'JSON inválido: ' . json_last_error_msg());
            go('tab=advanced');
        }
        $errs = dojo_validate_bank($data);
        if ($errs) {
            foreach ($errs as $m) { flash('err', $m); }
            go('tab=advanced');
        }
        $err = '';
        if (!dojo_save_bank($data, 'raw', $err)) {
            flash('err', $err);
            go('tab=advanced');
        }
        unset($_SESSION['keep_raw']);
        flash('ok', 'bank.json inteiro substituído (backup criado).');
        go('tab=advanced');
    }

    if ($act === 'restore') {
        $name = isset($_POST['name']) ? basename($_POST['name']) : '';
        $path = DOJO_BACKUPS . '/' . $name;
        if (!preg_match('/^bank-[0-9]{8}-[0-9]{6}-[a-z0-9_-]*\.json$/i', $name) || !is_file($path)) {
            flash('err', 'Backup inválido.');
            go('tab=advanced');
        }
        $data = json_decode(file_get_contents($path), true);
        $err = '';
        if (!is_array($data) || dojo_validate_bank($data) || !dojo_save_bank($data, 'prerestore', $err)) {
            flash('err', 'Não foi possível restaurar. ' . $err);
        } else {
            flash('ok', "Backup $name restaurado.");
        }
        go('tab=advanced');
    }

    if ($act === 'period_save' || $act === 'period_delete' || $act === 'user_status' || $act === 'user_reset' || $act === 'user_delete') {
        try {
            $pdo = dojo_pdo();
            $pid = isset($_POST['id']) ? (int) $_POST['id'] : 0;
            if ($act === 'period_save') {
                $m = adm_period_save($pdo, $pid, isset($_POST['name']) ? $_POST['name'] : '', isset($_POST['starts']) ? $_POST['starts'] : '', isset($_POST['ends']) ? $_POST['ends'] : '', !empty($_POST['is_public']));
                flash($m === '' ? 'ok' : 'err', $m === '' ? 'Período salvo.' : $m);
                go('tab=periods' . ($m !== '' && $pid ? '&edit=' . $pid : ''));
            }
            if ($act === 'period_delete') {
                $pdo->prepare('DELETE FROM periods WHERE id = ?')->execute(array($pid));
                flash('ok', 'Período excluído (as respostas dos usuários não foram apagadas).');
                go('tab=periods');
            }
            $uq = isset($_POST['q']) && is_string($_POST['q']) ? 'tab=users&q=' . urlencode($_POST['q']) : 'tab=users';
            if ($act === 'user_status') {
                $to = (isset($_POST['to']) && $_POST['to'] === 'blocked') ? 'blocked' : 'active';
                $pdo->prepare('UPDATE users SET status = ? WHERE id = ?')->execute(array($to, $pid));
                flash('ok', $to === 'blocked' ? 'Usuário bloqueado (sai do ranking e não consegue entrar).' : 'Usuário desbloqueado.');
                go($uq);
            }
            if ($act === 'user_reset') {
                $tmp = adm_temp_password();
                $st = $pdo->prepare('UPDATE users SET pass_hash = ?, pw_changed_at = ? WHERE id = ?');
                $st->execute(array(password_hash($tmp, PASSWORD_DEFAULT), gmdate('Y-m-d H:i:s'), $pid));
                flash($st->rowCount() ? 'ok' : 'err', $st->rowCount() ? 'Senha temporária (mostrada só agora): ' . $tmp . ' — peça para a pessoa trocá-la no perfil.' : 'Usuário não encontrado.');
                go($uq);
            }
            if ($act === 'user_delete') {
                $pdo->prepare('DELETE FROM users WHERE id = ?')->execute(array($pid));
                flash('ok', 'Usuário excluído com todo o histórico.');
                go($uq);
            }
        } catch (Exception $e) {
            flash('err', 'Erro no banco: ' . $e->getMessage());
            go('tab=periods');
        }
    }

    if ($act === 'change_pw') {
        $cur = isset($_POST['cur']) ? $_POST['cur'] : '';
        $new = isset($_POST['new']) ? $_POST['new'] : '';
        $new2 = isset($_POST['new2']) ? $_POST['new2'] : '';
        if (!dojo_check_password($cur)) {
            flash('err', 'Senha atual incorreta.');
        } elseif (strlen($new) < 6) {
            flash('err', 'A nova senha precisa ter pelo menos 6 caracteres.');
        } elseif ($new !== $new2) {
            flash('err', 'A confirmação não confere.');
        } elseif ($new === $cur) {
            flash('err', 'A nova senha é igual à atual.');
        } elseif (!dojo_set_password($new)) {
            flash('err', 'Não consegui gravar a nova senha (permissão em data/).');
        } else {
            session_regenerate_id(true);
            flash('ok', 'Senha alterada com sucesso.');
        }
        go('tab=password');
    }

    go();
}

/* ------------------------------------------------------------------ */
/* VIEW                                                                */
/* ------------------------------------------------------------------ */
$flashes = isset($_SESSION['flash']) ? $_SESSION['flash'] : array();
unset($_SESSION['flash']);
$csrf = $_SESSION['csrf'];
$tab = isset($_GET['tab']) ? $_GET['tab'] : 'questions';

function page_head($title)
{
    ?><!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= h($title) ?> · C Dojo Admin</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=JetBrains+Mono:wght@400;600&family=Space+Grotesk:wght@500;700&display=swap">
<style>
:root{--bg:#f2f5fa;--surface:#fff;--ink:#14213d;--muted:#586177;--line:#d8dfec;--accent:#2f5bea;--accent-ink:#fff;--accent-soft:#e3eaff;--good:#1a8049;--good-soft:#dcf4e7;--bad:#c2372e;--bad-soft:#fde3e0;--warn:#a85d00;--warn-soft:#fdeccf;--code-bg:#0f172a;--code-fg:#e2e8f0;
--fd:"Space Grotesk",system-ui,sans-serif;--fb:"Inter",system-ui,sans-serif;--fm:"JetBrains Mono",ui-monospace,Menlo,Consolas,monospace}
@media(prefers-color-scheme:dark){:root{--bg:#0b1020;--surface:#141b30;--ink:#e8ecf6;--muted:#9aa4bd;--line:#27314f;--accent:#7894ff;--accent-ink:#0b1020;--accent-soft:#1b2650;--good:#4cc38a;--good-soft:#12301f;--bad:#ff7a70;--bad-soft:#3a1b1b;--warn:#f0b35a;--warn-soft:#3a2a10;--code-bg:#070b17;color-scheme:dark}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 var(--fb);padding:20px max(16px,env(safe-area-inset-right)) 48px max(16px,env(safe-area-inset-left))}
.wrap{max-width:1000px;margin:0 auto;display:flex;flex-direction:column;gap:16px}
h1,h2,h3{font-family:var(--fd);margin:0}
h1{font-size:22px}h2{font-size:18px}h3{font-size:15px}
.top{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.nav{display:flex;gap:6px;flex-wrap:wrap}
.nav a{padding:8px 14px;border:1px solid var(--line);border-radius:10px;background:var(--surface);color:var(--ink);text-decoration:none;font-weight:500}
.nav a.on{background:var(--accent);color:var(--accent-ink);border-color:var(--accent)}
.card{background:var(--surface);border:1px solid var(--line);border-radius:14px;padding:18px}
.msg{padding:10px 14px;border-radius:10px;border:1px solid;font-size:14px;white-space:pre-wrap}
.msg.ok{background:var(--good-soft);color:var(--good);border-color:var(--good)}
.msg.err{background:var(--bad-soft);color:var(--bad);border-color:var(--bad)}
.msg.warn{background:var(--warn-soft);color:var(--warn);border-color:var(--warn)}
label{display:block;font-weight:500;margin:10px 0 4px;font-size:14px}
input[type=text],input[type=password],input[type=search],select,textarea{width:100%;padding:10px 12px;border:1px solid var(--line);border-radius:10px;background:var(--bg);color:var(--ink);font:inherit}
textarea{font-family:var(--fm);font-size:13px;line-height:1.45;min-height:320px;background:var(--code-bg);color:var(--code-fg);tab-size:2;white-space:pre}
input:focus-visible,select:focus-visible,textarea:focus-visible,button:focus-visible,a:focus-visible{outline:3px solid var(--accent);outline-offset:2px}
.btn{display:inline-block;padding:9px 16px;border-radius:10px;border:1px solid var(--accent);background:var(--accent);color:var(--accent-ink);font:600 14px var(--fb);cursor:pointer;text-decoration:none}
.btn.sec{background:transparent;color:var(--accent)}
.btn.danger{background:transparent;color:var(--bad);border-color:var(--bad)}
.btn.sm{padding:5px 10px;font-size:13px}
.row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.row>*{flex:0 0 auto}.grow{flex:1 1 200px!important}
table{width:100%;border-collapse:collapse;font-size:14px}
th,td{text-align:left;padding:8px 10px;border-bottom:1px solid var(--line);vertical-align:top}
th{color:var(--muted);font-weight:500;font-size:13px}
td.q{max-width:380px;overflow:hidden;text-overflow:ellipsis}
.tbl{overflow-x:auto}
.mono{font-family:var(--fm);font-size:13px}
.pill{display:inline-block;padding:1px 8px;border-radius:99px;background:var(--accent-soft);color:var(--accent);font-size:12px;font-weight:600}
.pill.easy{background:var(--good-soft);color:var(--good)}.pill.medium{background:var(--warn-soft);color:var(--warn)}.pill.hard{background:var(--bad-soft);color:var(--bad)}
.muted{color:var(--muted);font-size:13px}
pre.ref{background:var(--code-bg);color:var(--code-fg);padding:12px;border-radius:10px;overflow:auto;font:12.5px/1.45 var(--fm);margin:8px 0}
details{margin:8px 0}summary{cursor:pointer;font-weight:600}
form.inline{display:inline}
.stats{display:flex;gap:10px;flex-wrap:wrap}
.stat{background:var(--accent-soft);border-radius:10px;padding:8px 14px;font-size:13px}.stat b{font-size:18px;display:block;font-family:var(--fd)}
</style></head><body><div class="wrap">
<?php
}

function page_foot() { echo "</div></body></html>"; }

function show_flashes($fl)
{
    foreach ($fl as $f) {
        echo '<div class="msg ' . h($f[0]) . '" role="alert">' . h($f[1]) . '</div>';
    }
}

/* ---------------- Login ---------------- */
if (!logged()) {
    page_head('Login');
    ?>
    <div class="card" style="max-width:380px;margin:8vh auto 0;width:100%">
        <h1>C Dojo · Admin</h1>
        <p class="muted">Acesso restrito.</p>
        <?php show_flashes($flashes); ?>
        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="login">
            <label for="pw">Senha</label>
            <input id="pw" type="password" name="password" autofocus required>
            <p><button class="btn" type="submit">Entrar</button></p>
        </form>
    </div>
    <?php
    page_foot();
    exit;
}

/* ---------------- Logado ---------------- */
$bank = dojo_load_bank();
$units = dojo_unit_map($bank);

$tabs = array(
    'questions' => 'Questões',
    'cards'     => 'Cartões',
    'insert'    => 'Inserir código',
    'units'     => 'Unidades',
    'challenges' => 'Desafios',
    'periods'   => 'Períodos',
    'users'     => 'Usuários',
    'advanced'  => 'Avançado',
    'password'  => 'Senha',
);
if ($tab === 'edit') { $tabs['edit'] = 'Editar'; }
if (!isset($tabs[$tab])) { $tab = 'questions'; }

page_head('Painel');
?>
<div class="top">
    <h1>C Dojo · Admin</h1>
    <div class="row">
        <a class="btn sec sm" href="index.html" target="_blank" rel="noopener">Ver app ↗</a>
        <form method="post" class="inline">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="logout">
            <button class="btn sec sm" type="submit">Sair</button>
        </form>
    </div>
</div>
<nav class="nav">
<?php foreach ($tabs as $k => $label): ?>
    <a href="admin.php?tab=<?= h($k) ?>" class="<?= $tab === $k ? 'on' : '' ?>"><?= h($label) ?></a>
<?php endforeach; ?>
</nav>
<?php show_flashes($flashes); ?>

<div class="stats">
    <div class="stat"><b><?= count($bank['questions']) ?></b>questões</div>
    <div class="stat"><b><?= count($bank['cards']) ?></b>cartões</div>
    <div class="stat"><b><?= count($bank['units']) ?></b>unidades</div>
    <div class="stat"><b><?= h(isset($bank['version']) ? $bank['version'] : '-') ?></b>versão do banco</div>
</div>

<?php if ($tab === 'questions' || $tab === 'cards'):
    $isQ = ($tab === 'questions');
    $list = $isQ ? $bank['questions'] : $bank['cards'];
    $kind = $isQ ? 'q' : 'c';
    ?>
    <div class="card">
        <div class="row" style="margin-bottom:12px">
            <input class="grow" type="search" id="f-text" placeholder="Buscar por id ou texto…" aria-label="Buscar">
            <select id="f-u" aria-label="Unidade"><option value="">Todas as unidades</option>
                <?php foreach ($units as $uid => $subs): ?><option value="<?= h($uid) ?>"><?= h($uid) ?></option><?php endforeach; ?>
            </select>
            <?php if ($isQ): ?>
            <select id="f-t" aria-label="Tipo"><option value="">Todos os tipos</option>
                <?php foreach ($GLOBALS['DOJO_TYPES'] as $t): ?><option><?= h($t) ?></option><?php endforeach; ?>
            </select>
            <select id="f-lv" aria-label="Nível"><option value="">Todos os níveis</option>
                <?php foreach ($GLOBALS['DOJO_LEVELS'] as $t): ?><option><?= h($t) ?></option><?php endforeach; ?>
            </select>
            <?php endif; ?>
            <span class="muted" id="f-count"></span>
        </div>
        <div class="tbl"><table id="tbl">
            <thead><tr><th>ID</th><th>Sub</th><?= $isQ ? '<th>Tipo</th><th>Nível</th>' : '<th>Termo</th>' ?><th>Conteúdo</th><th></th></tr></thead>
            <tbody>
            <?php foreach (array_reverse($list, true) as $it):
                if ($isQ) {
                    $txt = (isset($it['p']['pt']) ? $it['p']['pt'] : '') ;
                    if ($txt === '' && !empty($it['c'])) { $txt = $it['c']; }
                } else {
                    $txt = isset($it['d']['pt']) ? $it['d']['pt'] : '';
                }
                $txt1 = preg_replace('/\s+/', ' ', $txt);
                if (mb_strlen($txt1) > 110) { $txt1 = mb_substr($txt1, 0, 110) . '…'; }
                ?>
                <tr data-u="<?= h($it['u']) ?>" data-t="<?= h($isQ ? $it['t'] : '') ?>" data-lv="<?= h($isQ ? $it['lv'] : '') ?>"
                    data-s="<?= h(mb_strtolower($it['id'] . ' ' . $txt . ' ' . (isset($it['k']) ? $it['k'] : ''))) ?>">
                    <td class="mono"><?= h($it['id']) ?></td>
                    <td><?= h($it['s']) ?></td>
                    <?php if ($isQ): ?>
                        <td><span class="pill"><?= h($it['t']) ?></span></td>
                        <td><span class="pill <?= h($it['lv']) ?>"><?= h($it['lv']) ?></span></td>
                    <?php else: ?>
                        <td class="mono"><?= h($it['k']) ?></td>
                    <?php endif; ?>
                    <td class="q"><?= h($txt1) ?></td>
                    <td style="white-space:nowrap">
                        <a class="btn sec sm" href="admin.php?tab=edit&kind=<?= $kind ?>&id=<?= h(urlencode($it['id'])) ?>">Editar</a>
                        <form method="post" class="inline" onsubmit="return confirm('Excluir <?= h($it['id']) ?>? Um backup será criado.')">
                            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="kind" value="<?= $kind ?>">
                            <input type="hidden" name="id" value="<?= h($it['id']) ?>">
                            <button class="btn danger sm" type="submit">Excluir</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </div>
    <script>
    (function(){
      var rows=[].slice.call(document.querySelectorAll('#tbl tbody tr'));
      var ft=document.getElementById('f-text'),fu=document.getElementById('f-u'),ftp=document.getElementById('f-t'),flv=document.getElementById('f-lv'),cnt=document.getElementById('f-count');
      function run(){
        var q=ft.value.toLowerCase().trim(),n=0;
        rows.forEach(function(r){
          var ok=(!q||r.dataset.s.indexOf(q)>-1)&&(!fu.value||r.dataset.u===fu.value)&&(!ftp||!ftp.value||r.dataset.t===ftp.value)&&(!flv||!flv.value||r.dataset.lv===flv.value);
          r.hidden=!ok;if(ok)n++;
        });
        cnt.textContent=n+' de '+rows.length;
      }
      [ft,fu,ftp,flv].forEach(function(e){if(e)e.addEventListener('input',run);});run();
    })();
    </script>

<?php elseif ($tab === 'insert'):
    $keep = isset($_SESSION['keep_insert']) ? $_SESSION['keep_insert'] : '';
    ?>
    <div class="card">
        <h2>Inserir código no banco</h2>
        <p class="muted">Cole um objeto JSON, uma lista, ou <span class="mono">{"questions":[…],"cards":[…]}</span>. O <span class="mono">id</span> é opcional (gerado automático). Se faltar tradução <span class="mono">es</span>, copio o <span class="mono">pt</span>. Tudo é validado antes de gravar; se um item falhar, nenhum é salvo. Backup automático a cada gravação.</p>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="insert">
            <div class="row">
                <label for="tpl" style="margin:0">Modelo:</label>
                <select id="tpl" style="width:auto" aria-label="Modelo">
                    <option value="">— escolher —</option>
                    <option value="mcq">mcq (conceito)</option>
                    <option value="fill">fill (completar)</option>
                    <option value="type">type (digitar)</option>
                    <option value="read">read (ler código)</option>
                    <option value="add">add (escolher a linha)</option>
                    <option value="card">cartão</option>
                </select>
            </div>
            <label for="json">JSON</label>
            <textarea id="json" name="json" spellcheck="false" placeholder='{ "u":"u2", "s":"2.1", "lv":"easy", "t":"mcq", ... }'><?= h($keep) ?></textarea>
            <p class="row">
                <button class="btn" type="submit">Inserir</button>
                <button class="btn sec" type="submit" name="dry" value="1">Só validar</button>
            </p>
        </form>
        <details><summary>Referência dos campos</summary>
<pre class="ref">u   unidade ......... <?= h(implode(', ', array_keys($units))) ?>

s   subtópico ........ <?php foreach ($units as $uid => $subs) { echo h($uid . ': ' . implode(' ', $subs) . '  '); } ?>

lv  nível ............ easy | medium | hard
t   tipo ............. mcq | fill | type | read | add
p   enunciado ........ {"pt":"...","es":"..."}  (obrigatório no mcq; null nos demais usa o texto padrão)
c   código ........... texto ou null. fill/type/add exigem ___ na lacuna
e   explicação ....... {"pt":"...","es":"..."}
o   opções ........... mcq: [{"pt","es"},…]  | fill/read/add: ["texto",…]  | type: não usa
a   resposta ......... mcq/fill/read/add: índice da opção certa (começa em 0)
                       type: lista de respostas aceitas, ex: [";"]
Cartão: {"u","s","k":"termo","ex":"exemplo (opcional)","d":{"pt","es"}}</pre>
        </details>
    </div>
    <script>
    (function(){
      var T={
        mcq:{u:"u2",s:"2.1",lv:"easy",t:"mcq",p:{pt:"Pergunta aqui?",es:"¿Pregunta aquí?"},c:null,e:{pt:"Explicação.",es:"Explicación."},o:[{pt:"Opção A",es:"Opción A"},{pt:"Opção B",es:"Opción B"},{pt:"Opção C",es:"Opción C"},{pt:"Opção D",es:"Opción D"}],a:0},
        fill:{u:"u4",s:"4.1",lv:"easy",t:"fill",p:null,c:"#include <stdio.h>\nint main(void) {\n    int n;\n    ___(\"%d\", &n);\n    return 0;\n}",e:{pt:"scanf lê o valor digitado.",es:"scanf lee el valor digitado."},o:["printf","scanf","puts","read"],a:1},
        type:{u:"u2",s:"2.1",lv:"easy",t:"type",p:{pt:"Qual símbolo falta?",es:"¿Qué símbolo falta?"},c:"#include <stdio.h>\nint main(void) {\n    printf(\"Hello\\n\")___\n    return 0;\n}",e:{pt:"Todo comando termina com ;",es:"Todo comando termina con ;"},a:[";"]},
        read:{u:"u3",s:"3.4",lv:"medium",t:"read",p:null,c:"int a = 7, b = 2;\nprintf(\"%d\\n\", a / b);",e:{pt:"Divisão inteira: 7/2 = 3.",es:"División entera: 7/2 = 3."},o:["3","3.5","4","2"],a:0},
        add:{u:"u2",s:"2.1",lv:"medium",t:"add",p:{pt:"Qual linha falta?",es:"¿Qué línea falta?"},c:"#include <stdio.h>\nint main(void) {\n    int total = 10;\n    ___\n    return 0;\n}",e:{pt:"printf mostra o total.",es:"printf muestra el total."},o:["printf(\"%d\\n\", total);","scanf(\"%d\", &total);","total = 0;","return total;"],a:0},
        card:{u:"u2",s:"2.1",k:"Termo",ex:"scanf(\"%d\", &n);",d:{pt:"Descrição curta.",es:"Descripción corta."}}
      };
      document.getElementById('tpl').addEventListener('change',function(){
        if(!this.value)return;var ta=document.getElementById('json');
        if(ta.value.trim()&&!confirm('Substituir o texto atual pelo modelo?'))return;
        ta.value=JSON.stringify(T[this.value],null,2);
      });
      document.getElementById('json').addEventListener('keydown',function(e){
        if(e.key==='Tab'){e.preventDefault();var s=this.selectionStart;this.value=this.value.slice(0,s)+'  '+this.value.slice(this.selectionEnd);this.selectionStart=this.selectionEnd=s+2;}
      });
    })();
    </script>

<?php elseif ($tab === 'edit'):
    $kind = (isset($_GET['kind']) && $_GET['kind'] === 'c') ? 'c' : 'q';
    $key = $kind === 'c' ? 'cards' : 'questions';
    $id = isset($_GET['id']) ? $_GET['id'] : '';
    $idx = dojo_find_index($bank[$key], $id);
    ?>
    <div class="card">
        <?php if ($idx < 0): ?>
            <p>Item não encontrado. <a href="admin.php?tab=<?= $kind === 'c' ? 'cards' : 'questions' ?>">Voltar</a></p>
        <?php else:
            $txt = isset($_SESSION['keep_edit']) ? $_SESSION['keep_edit'] : dojo_encode($bank[$key][$idx], true);
            unset($_SESSION['keep_edit']);
            ?>
            <h2>Editar <span class="mono"><?= h($id) ?></span></h2>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <input type="hidden" name="action" value="save_item">
                <input type="hidden" name="kind" value="<?= $kind ?>">
                <input type="hidden" name="orig_id" value="<?= h($id) ?>">
                <textarea name="json" spellcheck="false" aria-label="JSON do item"><?= h($txt) ?></textarea>
                <p class="row">
                    <button class="btn" type="submit">Salvar</button>
                    <a class="btn sec" href="admin.php?tab=<?= $kind === 'c' ? 'cards' : 'questions' ?>">Cancelar</a>
                </p>
            </form>
        <?php endif; ?>
    </div>

<?php elseif ($tab === 'challenges'):
    $pdo = null;
    try { $pdo = dojo_pdo(); } catch (Exception $e) { $pdo = null; }
    if (!$pdo): ?>
    <div class="card"><p>Banco não configurado ou indisponível. <a class="btn sm" href="install.php">Abrir install.php</a></p></div>
<?php else:
    try { $pdo->query('SELECT 1 FROM challenges LIMIT 1'); $pdo->query('SELECT challenge_id, cpoints FROM attempts LIMIT 1'); $pdo->query('SELECT 1 FROM challenge_questions LIMIT 1'); $chOk = true; } catch (Exception $e) { $chOk = false; }
    if (!$chOk): ?>
    <div class="card"><p>As tabelas de desafio ainda não existem ou estão desatualizadas. Suba o dojo_db.php novo, abra o instalador e clique em <b>Criar / atualizar tabelas</b>. <a class="btn sm" href="install.php">Abrir install.php</a></p></div>
<?php elseif (isset($_GET['c'])):
    $st = $pdo->prepare('SELECT * FROM challenges WHERE id = ?');
    $st->execute(array((int) $_GET['c']));
    $ch = $st->fetch();
    if (!$ch): ?>
    <div class="card"><p>Desafio não encontrado. <a class="btn sm" href="admin.php?tab=challenges">Voltar</a></p></div>
<?php else:
    $cq = ch_questions($pdo, $ch['id']);
    $nowu = gmdate('Y-m-d H:i:s');
    $stt = $nowu < $ch['starts_at'] ? 'futuro' : ($nowu >= $ch['ends_at'] ? 'encerrado' : 'ATIVO');
    $sst = $pdo->prepare('SELECT COUNT(DISTINCT user_id) AS u, COUNT(*) AS n FROM attempts WHERE challenge_id = ?');
    $sst->execute(array($ch['id']));
    $stats = $sst->fetch();
    $rk = $pdo->prepare("SELECT u.username, u.real_name, SUM(a.cpoints) AS pts, COUNT(*) AS n
        FROM attempts a JOIN users u ON u.id = a.user_id
        WHERE a.challenge_id = ? AND a.created_at >= ? AND a.created_at < ? AND u.status = 'active'
        GROUP BY u.id, u.username, u.real_name HAVING pts > 0
        ORDER BY pts DESC, MAX(CASE WHEN a.cpoints > 0 THEN a.created_at END) ASC, u.id ASC LIMIT 50");
    $rk->execute(array($ch['id'], $ch['starts_at'], $ch['ends_at']));
    $rkRows = $rk->fetchAll();
    $editQ = isset($_GET['eq']) && is_string($_GET['eq']) ? $_GET['eq'] : '';
    // filtros do banco
    $bu = isset($_GET['bu']) && is_string($_GET['bu']) ? $_GET['bu'] : '';
    $blv = isset($_GET['blv']) && is_string($_GET['blv']) ? $_GET['blv'] : '';
    $bt = isset($_GET['bt']) && is_string($_GET['bt']) ? $_GET['bt'] : '';
    $bq = isset($_GET['bq']) && is_string($_GET['bq']) ? mb_strtolower(trim($_GET['bq']), 'UTF-8') : '';
    $bres = array();
    if (isset($_GET['bsearch'])) {
        foreach ($bank['questions'] as $q) {
            if ($bu !== '' && (!isset($q['u']) || $q['u'] !== $bu)) { continue; }
            if ($blv !== '' && (!isset($q['lv']) || $q['lv'] !== $blv)) { continue; }
            if ($bt !== '' && (!isset($q['t']) || $q['t'] !== $bt)) { continue; }
            if ($bq !== '') {
                $hay = mb_strtolower((isset($q['p']['pt']) ? $q['p']['pt'] : '') . ' ' . (isset($q['c']) && is_string($q['c']) ? $q['c'] : ''), 'UTF-8');
                if (mb_strpos($hay, $bq, 0, 'UTF-8') === false) { continue; }
            }
            $bres[] = $q;
            if (count($bres) >= 100) { break; }
        }
    }
?>
    <p><a class="btn sec sm" href="admin.php?tab=challenges">← Desafios</a></p>
    <div class="card">
        <h2><?= h($ch['name']) ?> <span class="muted">(<?= h($stt) ?>)</span></h2>
        <p><?= nl2br(h($ch['description'])) ?></p>
        <p class="muted"><?= h(adm_utc_to_local($ch['starts_at'])) ?> → <?= h(adm_utc_to_local($ch['ends_at'])) ?> (Brasília) · <?= $ch['is_public'] ? 'visível no app' : 'oculto' ?> · <?= count($cq) ?> questões · <?= (int) $stats['u'] ?> jogadores · <?= (int) $stats['n'] ?> respostas</p>
        <p><a class="btn sec sm" href="admin.php?tab=challenges&edit=<?= (int) $ch['id'] ?>">Editar nome, descrição e datas</a></p>
    </div>

    <div class="card" style="margin-top:14px">
        <h2>Questões do desafio</h2>
        <p class="muted">Exclusivas do desafio: não aparecem no treino normal. Pontos no ranking do desafio: acerto 2/6/10 (fácil/médio/difícil), erro −1, repetição certa +1.</p>
        <?php if (!$cq): ?><p class="muted">Nenhuma questão ainda. Copie do banco ou cole JSON abaixo.</p><?php else: ?>
        <div class="tbl"><table><thead><tr><th>#</th><th>Id</th><th>Nível</th><th>Tipo</th><th>Enunciado / código</th><th></th></tr></thead><tbody>
        <?php foreach ($cq as $i => $q): ?>
            <tr>
                <td><?= $i + 1 ?></td><td><?= h($q['id']) ?></td><td><?= h($q['lv']) ?></td><td><?= h($q['t']) ?></td><td><?= h(adm_ch_preview($q)) ?></td>
                <td class="row">
                    <form method="post" class="inline"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="ch_q_move"><input type="hidden" name="cid" value="<?= (int) $ch['id'] ?>"><input type="hidden" name="qid" value="<?= h($q['id']) ?>"><input type="hidden" name="dir" value="up"><button class="btn sec sm" <?= $i === 0 ? 'disabled' : '' ?>>↑</button></form>
                    <form method="post" class="inline"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="ch_q_move"><input type="hidden" name="cid" value="<?= (int) $ch['id'] ?>"><input type="hidden" name="qid" value="<?= h($q['id']) ?>"><input type="hidden" name="dir" value="down"><button class="btn sec sm" <?= $i === count($cq) - 1 ? 'disabled' : '' ?>>↓</button></form>
                    <a class="btn sec sm" href="admin.php?tab=challenges&c=<?= (int) $ch['id'] ?>&eq=<?= urlencode($q['id']) ?>#editq">Editar</a>
                    <form method="post" class="inline" onsubmit="return confirm('Remover esta questão do desafio? As respostas já dadas continuam registradas.')"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="ch_q_delete"><input type="hidden" name="cid" value="<?= (int) $ch['id'] ?>"><input type="hidden" name="qid" value="<?= h($q['id']) ?>"><button class="btn danger sm">Remover</button></form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
    </div>

    <?php if ($editQ !== ''):
        $eqq = null;
        foreach ($cq as $q) { if ($q['id'] === $editQ) { $eqq = $q; } }
        if ($eqq): $eid = $eqq['id']; unset($eqq['id']); ?>
    <div class="card" style="margin-top:14px" id="editq">
        <h2>Editar questão <?= h($eid) ?></h2>
        <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="ch_q_update"><input type="hidden" name="cid" value="<?= (int) $ch['id'] ?>"><input type="hidden" name="qid" value="<?= h($eid) ?>">
            <textarea name="json" rows="14" style="width:100%;font-family:monospace" spellcheck="false"><?= h(json_encode($eqq, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)) ?></textarea>
            <p><button class="btn" type="submit">Salvar questão</button> <a class="btn sec" href="admin.php?tab=challenges&c=<?= (int) $ch['id'] ?>">Cancelar</a></p>
        </form>
    </div>
    <?php endif; endif; ?>

    <div class="card" style="margin-top:14px">
        <h2>Copiar do banco</h2>
        <p class="muted">Cria uma <b>cópia exclusiva</b> no desafio; a original continua no treino normal.</p>
        <form method="get" class="row" autocomplete="off">
            <input type="hidden" name="tab" value="challenges"><input type="hidden" name="c" value="<?= (int) $ch['id'] ?>"><input type="hidden" name="bsearch" value="1">
            <select name="bu"><option value="">Todas as unidades</option><?php foreach ($bank['units'] as $u): ?><option value="<?= h($u['id']) ?>"<?= $bu === $u['id'] ? ' selected' : '' ?>><?= h($u['id'] . ' · ' . $u['t']['pt']) ?></option><?php endforeach; ?></select>
            <select name="blv"><option value="">Todos os níveis</option><?php foreach (array('easy', 'medium', 'hard') as $l): ?><option<?= $blv === $l ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
            <select name="bt"><option value="">Todos os tipos</option><?php foreach (array('mcq', 'fill', 'read', 'add', 'type') as $l): ?><option<?= $bt === $l ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
            <input name="bq" value="<?= h($bq) ?>" placeholder="Buscar no enunciado/código" style="max-width:260px">
            <button class="btn sec sm" type="submit">Buscar</button>
        </form>
        <?php if (isset($_GET['bsearch'])): ?>
            <?php if (!$bres): ?><p class="muted">Nada encontrado.</p><?php else: ?>
            <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="ch_copy"><input type="hidden" name="cid" value="<?= (int) $ch['id'] ?>">
            <p class="muted"><?= count($bres) ?> resultado(s)<?= count($bres) >= 100 ? ' (mostrando os 100 primeiros; refine o filtro)' : '' ?>. <label><input type="checkbox" onclick="document.querySelectorAll('.bk').forEach(function(c){c.checked=this.checked}.bind(this))"> marcar todas</label></p>
            <div class="tbl"><table><thead><tr><th></th><th>Id</th><th>Nível</th><th>Tipo</th><th>Enunciado / código</th></tr></thead><tbody>
            <?php foreach ($bres as $q): ?><tr><td><input class="bk" type="checkbox" name="ids[]" value="<?= h($q['id']) ?>"></td><td><?= h($q['id']) ?></td><td><?= h($q['lv']) ?></td><td><?= h($q['t']) ?></td><td><?= h(adm_ch_preview($q)) ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
            <p><button class="btn" type="submit">Copiar selecionadas para o desafio</button></p></form>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <div class="card" style="margin-top:14px">
        <h2>Criar questões novas (JSON)</h2>
        <p class="muted">Mesmo formato da aba Inserir, mas <b>sem u e s</b>. Aceita um objeto, uma lista ou {"questions":[...]}. Máx. 50 por envio. Dá para pedir ao Claude para gerar neste formato.</p>
        <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="ch_add_json"><input type="hidden" name="cid" value="<?= (int) $ch['id'] ?>">
            <textarea name="json" rows="10" style="width:100%;font-family:monospace" spellcheck="false" placeholder='[{"lv":"easy","t":"mcq","p":{"pt":"...","es":"..."},"o":[{"pt":"a","es":"a"},{"pt":"b","es":"b"}],"a":0,"e":{"pt":"...","es":"..."}}]'><?= h(isset($_SESSION['keep_ch_json']) ? $_SESSION['keep_ch_json'] : '') ?></textarea>
            <p><button class="btn" type="submit">Adicionar ao desafio</button></p>
        </form>
    </div>

    <div class="card" style="margin-top:14px">
        <h2>Resultado do desafio</h2>
        <?php if (!$rkRows): ?><p class="muted">Ninguém pontuou ainda.</p><?php else: ?>
        <div class="tbl"><table><thead><tr><th>#</th><th>Usuário</th><th>Nome real</th><th>Pontos</th><th>Respostas</th></tr></thead><tbody>
        <?php foreach ($rkRows as $i => $r): ?><tr><td><?= $i + 1 ?></td><td><b><?= h($r['username']) ?></b></td><td><?= h($r['real_name']) ?></td><td><?= (int) $r['pts'] ?></td><td><?= (int) $r['n'] ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
    </div>
<?php endif; else:
    $edit = null;
    if (isset($_GET['edit'])) {
        $st = $pdo->prepare('SELECT * FROM challenges WHERE id = ?');
        $st->execute(array((int) $_GET['edit']));
        $edit = $st->fetch();
    }
    $rows = $pdo->query('SELECT c.*, (SELECT COUNT(*) FROM challenge_questions q WHERE q.challenge_id = c.id) AS nq, (SELECT COUNT(DISTINCT a.user_id) FROM attempts a WHERE a.challenge_id = c.id) AS nu FROM challenges c ORDER BY c.starts_at DESC, c.id DESC LIMIT 200')->fetchAll();
    $nowu = gmdate('Y-m-d H:i:s');
    $f_name = $edit ? $edit['name'] : '';
    $f_desc = $edit ? $edit['description'] : '';
    $f_s = $edit ? adm_utc_to_local($edit['starts_at'], 'Y-m-d\TH:i') : '';
    $f_e = $edit ? adm_utc_to_local($edit['ends_at'], 'Y-m-d\TH:i') : '';
    $f_pub = $edit ? (int) $edit['is_public'] : 1;
?>
    <div class="card">
        <h2><?= $edit ? 'Editar desafio #' . (int) $edit['id'] : 'Novo desafio' ?></h2>
        <p class="muted">Horário de Brasília. Fora do prazo ninguém pontua; o ranking final fica guardado. As questões você adiciona depois de salvar.</p>
        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="ch_save"><input type="hidden" name="cid" value="<?= $edit ? (int) $edit['id'] : 0 ?>">
            <label for="chname">Nome</label><input id="chname" name="name" maxlength="80" required value="<?= h($f_name) ?>" placeholder="Ex.: Desafio dos Laços">
            <label for="chdesc">Descrição (aparece para os alunos)</label><textarea id="chdesc" name="description" rows="4" maxlength="1000" style="width:100%"><?= h($f_desc) ?></textarea>
            <label for="chs">Início</label><input id="chs" type="datetime-local" name="starts" required value="<?= h($f_s) ?>">
            <label for="che">Fim</label><input id="che" type="datetime-local" name="ends" required value="<?= h($f_e) ?>">
            <label><input type="checkbox" name="is_public" value="1" <?= $f_pub ? 'checked' : '' ?>> Visível no app</label>
            <?php if ($edit): ?><p class="muted">Se já houver respostas, mudar as datas muda quais respostas contam no ranking do desafio.</p><?php endif; ?>
            <p><button class="btn" type="submit">Salvar desafio</button> <?php if ($edit): ?><a class="btn sec" href="admin.php?tab=challenges">Cancelar</a><?php endif; ?></p>
        </form>
    </div>
    <div class="card" style="margin-top:14px">
        <h2>Desafios</h2>
        <?php if (!$rows): ?><p class="muted">Nenhum desafio ainda.</p><?php else: ?>
        <div class="tbl"><table><thead><tr><th>Nome</th><th>Início</th><th>Fim</th><th>Estado</th><th>Questões</th><th>Jogadores</th><th></th></tr></thead><tbody>
        <?php foreach ($rows as $r): $stt = $nowu < $r['starts_at'] ? 'futuro' : ($nowu >= $r['ends_at'] ? 'encerrado' : 'ATIVO'); ?>
            <tr><td><a href="admin.php?tab=challenges&c=<?= (int) $r['id'] ?>"><?= h($r['name']) ?></a><?= $r['is_public'] ? '' : ' <span class="muted">(oculto)</span>' ?></td>
            <td><?= h(adm_utc_to_local($r['starts_at'])) ?></td><td><?= h(adm_utc_to_local($r['ends_at'])) ?></td><td><?= h($stt) ?></td><td><?= (int) $r['nq'] ?></td><td><?= (int) $r['nu'] ?></td>
            <td class="row"><a class="btn sec sm" href="admin.php?tab=challenges&c=<?= (int) $r['id'] ?>">Abrir</a> <a class="btn sec sm" href="admin.php?tab=challenges&edit=<?= (int) $r['id'] ?>">Editar</a>
            <form method="post" class="inline" onsubmit="return confirm('Excluir este desafio e todas as suas questões? Os pontos já ganhos no ranking geral continuam.')"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="ch_delete"><input type="hidden" name="cid" value="<?= (int) $r['id'] ?>"><button class="btn danger sm">Excluir</button></form></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
    </div>
<?php endif; endif; ?>
<?php elseif ($tab === 'units'):
    $ub = dojo_load_bank();
    $pal = adm_palette();
    $palNames = adm_palette_names();
    $nUnits = count($ub['units']);
?>
    <div class="card">
        <h2>Nova unidade</h2>
        <p class="muted">A unidade nasce no fim da lista com um subtópico "Geral". Depois você pode renomear, mudar a cor, destacar e reordenar. Os ids (u7, 7.1…) nunca mudam, então o histórico dos alunos continua válido ao renomear.</p>
        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="unit_new">
            <div class="row"><div style="flex:1;min-width:220px"><label>Título (PT)</label><input name="t_pt" maxlength="80" required placeholder="Ex.: Ponteiros"></div>
            <div style="flex:1;min-width:220px"><label>Título (ES)</label><input name="t_es" maxlength="80" required placeholder="Ej.: Punteros"></div></div>
            <div class="row"><div style="width:90px"><label>Ícone</label><input name="icon" maxlength="4" placeholder="🚀"></div>
            <div style="min-width:160px"><label>Cor</label><select name="color"><?php foreach ($palNames as $k => $nm): ?><option value="<?= h($k) ?>"><?= h($nm) ?></option><?php endforeach; ?></select></div></div>
            <div class="row"><div style="flex:1;min-width:220px"><label>Descrição do cartão (PT)</label><input name="d_pt" maxlength="160"></div>
            <div style="flex:1;min-width:220px"><label>Descrição do cartão (ES)</label><input name="d_es" maxlength="160"></div></div>
            <label><input type="checkbox" name="feat" value="1"> Destacar no app</label>
            <p><button class="btn" type="submit">Criar unidade</button></p>
        </form>
    </div>
    <?php foreach ($ub['units'] as $idx => $u):
        $uq = adm_unit_usage($ub, $u['id']);
        $card = isset($u['card']) && is_array($u['card']) ? $u['card'] : array();
        $col = isset($card['color']) && isset($pal[$card['color']]) ? $card['color'] : 'accent';
        $icon = isset($card['icon']) ? $card['icon'] : (string) $u['n'];
        $dpt = isset($card['d']['pt']) ? $card['d']['pt'] : '';
        $des = isset($card['d']['es']) ? $card['d']['es'] : '';
        $feat = !empty($u['feat']);
    ?>
    <div class="card" style="margin-top:14px;border-left:6px solid <?= h($pal[$col]) ?>">
        <h2><span style="display:inline-block;min-width:2em;text-align:center;background:<?= h($pal[$col]) ?>;color:#fff;border-radius:8px;padding:2px 8px"><?= h($icon) ?></span>
            <?= h($u['t']['pt']) ?> <span class="muted">(<?= h($u['id']) ?> · <?= (int) $uq[0] ?> questões · <?= (int) $uq[1] ?> cartões)</span><?= $feat ? ' ⭐' : '' ?></h2>
        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="unit_save"><input type="hidden" name="uid" value="<?= h($u['id']) ?>">
            <div class="row"><div style="flex:1;min-width:220px"><label>Título (PT)</label><input name="t_pt" maxlength="80" required value="<?= h($u['t']['pt']) ?>"></div>
            <div style="flex:1;min-width:220px"><label>Título (ES)</label><input name="t_es" maxlength="80" required value="<?= h($u['t']['es']) ?>"></div>
            <div style="width:90px"><label>Número</label><input name="n" inputmode="numeric" pattern="\d{1,3}" required value="<?= (int) $u['n'] ?>"></div></div>
            <div class="row"><div style="width:90px"><label>Ícone</label><input name="icon" maxlength="4" value="<?= h(isset($card['icon']) ? $card['icon'] : '') ?>" placeholder="<?= (int) $u['n'] ?>"></div>
            <div style="min-width:160px"><label>Cor</label><select name="color"><?php foreach ($palNames as $k => $nm): ?><option value="<?= h($k) ?>"<?= $k === $col ? ' selected' : '' ?>><?= h($nm) ?></option><?php endforeach; ?></select></div></div>
            <div class="row"><div style="flex:1;min-width:220px"><label>Descrição do cartão (PT)</label><input name="d_pt" maxlength="160" value="<?= h($dpt) ?>"></div>
            <div style="flex:1;min-width:220px"><label>Descrição do cartão (ES)</label><input name="d_es" maxlength="160" value="<?= h($des) ?>"></div></div>
            <label><input type="checkbox" name="feat" value="1"<?= $feat ? ' checked' : '' ?>> Destacar no app (aparece no topo, com selo)</label>
            <h3 style="margin:14px 0 4px">Subtópicos</h3>
            <div class="tbl"><table><thead><tr><th>Id</th><th>Nome (PT)</th><th>Nome (ES)</th><th>Uso</th><th>Remover</th></tr></thead><tbody>
            <?php foreach ($u['subs'] as $s): $su = adm_unit_usage($ub, $u['id'], $s['id']); ?>
                <tr><td><?= h($s['id']) ?></td>
                <td><input name="sub_pt[<?= h($s['id']) ?>]" maxlength="80" required value="<?= h($s['t']['pt']) ?>"></td>
                <td><input name="sub_es[<?= h($s['id']) ?>]" maxlength="80" required value="<?= h($s['t']['es']) ?>"></td>
                <td><?= (int) $su[0] ?> q · <?= (int) $su[1] ?> c</td>
                <td><?php if ($su[0] || $su[1]): ?><span class="muted">em uso</span><?php else: ?><input type="checkbox" name="sub_del[<?= h($s['id']) ?>]" value="1"><?php endif; ?></td></tr>
            <?php endforeach; ?>
                <tr><td>novo</td><td><input name="new_sub_pt" maxlength="80" placeholder="Novo subtópico (PT)"></td><td><input name="new_sub_es" maxlength="80" placeholder="Novo subtópico (ES)"></td><td></td><td></td></tr>
            </tbody></table></div>
            <p><button class="btn" type="submit">Salvar unidade</button></p>
        </form>
        <div class="row">
            <form method="post" class="inline"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="unit_move"><input type="hidden" name="uid" value="<?= h($u['id']) ?>"><input type="hidden" name="dir" value="up"><button class="btn sec sm" type="submit"<?= $idx === 0 ? ' disabled' : '' ?>>↑ Subir</button></form>
            <form method="post" class="inline"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="unit_move"><input type="hidden" name="uid" value="<?= h($u['id']) ?>"><input type="hidden" name="dir" value="down"><button class="btn sec sm" type="submit"<?= $idx === $nUnits - 1 ? ' disabled' : '' ?>>↓ Descer</button></form>
            <?php if (!$uq[0] && !$uq[1]): ?>
            <form method="post" class="inline" onsubmit="return confirm('Excluir esta unidade vazia?')"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="unit_delete"><input type="hidden" name="uid" value="<?= h($u['id']) ?>"><button class="btn danger sm" type="submit">Excluir</button></form>
            <?php else: ?><span class="muted">Só unidades vazias podem ser excluídas.</span><?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>
<?php elseif ($tab === 'periods' || $tab === 'users'):
    $pdo = null;
    $dberr = '';
    try { $pdo = dojo_pdo(); } catch (Exception $e) { $dberr = 'Banco não configurado ou indisponível. Abra o instalador.'; }
    if (!$pdo): ?>
    <div class="card"><p><?= h($dberr) ?> <a class="btn sm" href="install.php">Abrir install.php</a></p></div>
<?php elseif ($tab === 'periods'):
    $edit = null;
    if (isset($_GET['edit'])) {
        $st = $pdo->prepare('SELECT * FROM periods WHERE id = ?');
        $st->execute(array((int) $_GET['edit']));
        $edit = $st->fetch();
    }
    $rows = $pdo->query('SELECT p.*, (SELECT COUNT(DISTINCT a.user_id) FROM attempts a WHERE a.created_at >= p.starts_at AND a.created_at < p.ends_at) AS n_users FROM periods p ORDER BY p.starts_at DESC, p.id DESC LIMIT 200')->fetchAll();
    $nowu = gmdate('Y-m-d H:i:s');
    $f_name = $edit ? $edit['name'] : '';
    $f_s = $edit ? adm_utc_to_local($edit['starts_at'], 'Y-m-d\TH:i') : '';
    $f_e = $edit ? adm_utc_to_local($edit['ends_at'], 'Y-m-d\TH:i') : '';
    $f_pub = $edit ? (int) $edit['is_public'] : 1;
?>
    <div class="card">
        <h2><?= $edit ? 'Editar período #' . (int) $edit['id'] : 'Novo período' ?></h2>
        <p class="muted">Horário de Brasília. O ranking soma só as respostas entre início (inclusive) e fim (exclusive). Vários períodos podem estar ativos ao mesmo tempo.</p>
        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="period_save">
            <input type="hidden" name="id" value="<?= $edit ? (int) $edit['id'] : 0 ?>">
            <label for="pname">Nome</label>
            <input id="pname" name="name" maxlength="80" required value="<?= h($f_name) ?>" placeholder="Ex.: Semana 49 / Dezembro 2026">
            <label for="pstart">Início</label>
            <input id="pstart" type="datetime-local" name="starts" required value="<?= h($f_s) ?>">
            <label for="pend">Fim</label>
            <input id="pend" type="datetime-local" name="ends" required value="<?= h($f_e) ?>">
            <p class="row">
                <button type="button" class="btn sec sm" id="presetWeek">Preencher: semana (segunda a segunda)</button>
                <button type="button" class="btn sec sm" id="presetMonth">Preencher: mês atual</button>
            </p>
            <label><input type="checkbox" name="is_public" value="1" <?= $f_pub ? 'checked' : '' ?>> Visível no app (ranking público)</label>
            <p><button class="btn" type="submit">Salvar período</button>
            <?php if ($edit): ?><a class="btn sec" href="admin.php?tab=periods">Cancelar</a><?php endif; ?></p>
        </form>
    </div>
    <div class="card" style="margin-top:14px">
        <h2>Períodos</h2>
        <?php if (!$rows): ?><p class="muted">Nenhum período ainda.</p><?php else: ?>
        <div class="tbl"><table><thead><tr><th>Nome</th><th>Início</th><th>Fim</th><th>Estado</th><th>Jogadores</th><th></th></tr></thead><tbody>
        <?php foreach ($rows as $p):
            $stt = $nowu < $p['starts_at'] ? 'futuro' : ($nowu >= $p['ends_at'] ? 'encerrado' : 'ATIVO'); ?>
            <tr>
                <td><?= h($p['name']) ?><?= $p['is_public'] ? '' : ' <span class="muted">(oculto)</span>' ?></td>
                <td><?= h(adm_utc_to_local($p['starts_at'])) ?></td>
                <td><?= h(adm_utc_to_local($p['ends_at'])) ?></td>
                <td><?= h($stt) ?></td>
                <td><?= (int) $p['n_users'] ?></td>
                <td class="row">
                    <a class="btn sec sm" href="admin.php?tab=periods&edit=<?= (int) $p['id'] ?>">Editar</a>
                    <form method="post" class="inline" onsubmit="return confirm('Excluir este período? O ranking dele deixa de existir (as respostas ficam).')">
                        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="period_delete"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                        <button class="btn danger sm" type="submit">Excluir</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
    </div>
    <script>
    (function(){
        function pad(n){return (n<10?'0':'')+n}
        function fmt(d){return d.getFullYear()+'-'+pad(d.getMonth()+1)+'-'+pad(d.getDate())+'T'+pad(d.getHours())+':'+pad(d.getMinutes())}
        function name(d,t){return t+' '+pad(d.getDate())+'/'+pad(d.getMonth()+1)}
        document.getElementById('presetWeek').onclick=function(){
            var d=new Date();d.setHours(0,0,0,0);var back=(d.getDay()+6)%7;d.setDate(d.getDate()-back);
            var e=new Date(d);e.setDate(e.getDate()+7);
            document.getElementById('pstart').value=fmt(d);document.getElementById('pend').value=fmt(e);
            var n=document.getElementById('pname');if(!n.value)n.value=name(d,'Semana de');
        };
        document.getElementById('presetMonth').onclick=function(){
            var d=new Date();var s=new Date(d.getFullYear(),d.getMonth(),1);var e=new Date(d.getFullYear(),d.getMonth()+1,1);
            document.getElementById('pstart').value=fmt(s);document.getElementById('pend').value=fmt(e);
            var n=document.getElementById('pname');if(!n.value)n.value=pad(s.getMonth()+1)+'/'+s.getFullYear();
        };
    })();
    </script>
<?php else:
    $q = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
    $users = adm_users_search($pdo, mb_substr($q, 0, 60, 'UTF-8')); ?>
    <div class="card">
        <h2>Usuários</h2>
        <form method="get" class="row"><input type="hidden" name="tab" value="users">
            <input name="q" value="<?= h($q) ?>" placeholder="Buscar por usuário ou nome real" maxlength="60" style="max-width:320px">
            <button class="btn sec sm" type="submit">Buscar</button>
        </form>
        <p class="muted">O nome real é privado: só aparece aqui. Pontos = soma bruta de todas as respostas (o ranking considera só a 1ª tentativa dentro de cada período).</p>
        <?php if (!$users): ?><p class="muted">Nenhum usuário.</p><?php else: ?>
        <div class="tbl"><table><thead><tr><th>Usuário</th><th>Nome real</th><th>Cadastro</th><th>Último login</th><th>Resp.</th><th>Estado</th><th></th></tr></thead><tbody>
        <?php foreach ($users as $u): ?>
            <tr>
                <td><b><?= h($u['username']) ?></b></td>
                <td><?= h($u['real_name']) ?></td>
                <td><?= h(adm_utc_to_local($u['created_at'])) ?></td>
                <td><?= $u['last_login_at'] ? h(adm_utc_to_local($u['last_login_at'])) : '-' ?></td>
                <td><?= (int) $u['n_att'] ?></td>
                <td><?= $u['status'] === 'blocked' ? 'bloqueado' : 'ativo' ?></td>
                <td class="row">
                    <form method="post" class="inline">
                        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="user_status"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><input type="hidden" name="q" value="<?= h($q) ?>">
                        <input type="hidden" name="to" value="<?= $u['status'] === 'blocked' ? 'active' : 'blocked' ?>">
                        <button class="btn sec sm" type="submit"><?= $u['status'] === 'blocked' ? 'Desbloquear' : 'Bloquear' ?></button>
                    </form>
                    <form method="post" class="inline" onsubmit="return confirm('Gerar nova senha temporária para este usuário?')">
                        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="user_reset"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><input type="hidden" name="q" value="<?= h($q) ?>">
                        <button class="btn sec sm" type="submit">Resetar senha</button>
                    </form>
                    <form method="post" class="inline" onsubmit="return confirm('Excluir este usuário e TODO o histórico dele? Não dá para desfazer.')">
                        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="user_delete"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><input type="hidden" name="q" value="<?= h($q) ?>">
                        <button class="btn danger sm" type="submit">Excluir</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php elseif ($tab === 'advanced'):
    $raw = isset($_SESSION['keep_raw']) ? $_SESSION['keep_raw'] : dojo_encode($bank, true);
    unset($_SESSION['keep_raw']);
    $bks = dojo_list_backups();
    ?>
    <div class="card">
        <h2>Banco completo (bank.json)</h2>
        <p class="muted">Edita tudo, inclusive unidades e subtópicos. Valida o banco inteiro antes de gravar. <a href="admin.php?download=bank">Baixar bank.json (mestre)</a></p>
        <form method="post" onsubmit="return confirm('Substituir o bank.json inteiro? Um backup será criado.')">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="save_raw">
            <textarea name="json" spellcheck="false" style="min-height:420px" aria-label="bank.json"><?= h($raw) ?></textarea>
            <p><button class="btn" type="submit">Salvar banco inteiro</button></p>
        </form>
    </div>
    <div class="card">
        <h2>Backups (últimos <?= DOJO_MAX_BACKUPS ?>)</h2>
        <?php if (!$bks): ?><p class="muted">Nenhum backup ainda. Eles são criados a cada gravação.</p><?php else: ?>
        <div class="tbl"><table>
            <thead><tr><th>Arquivo</th><th>Data</th><th>Tamanho</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($bks as $b): ?>
                <tr>
                    <td class="mono"><?= h($b['name']) ?></td>
                    <td><?= h(date('d/m/Y H:i:s', $b['time'])) ?></td>
                    <td><?= h(number_format($b['size'] / 1024, 1, ',', '.')) ?> KB</td>
                    <td>
                        <form method="post" class="inline" onsubmit="return confirm('Restaurar este backup? O estado atual também será salvo em backup.')">
                            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                            <input type="hidden" name="action" value="restore">
                            <input type="hidden" name="name" value="<?= h($b['name']) ?>">
                            <button class="btn sec sm" type="submit">Restaurar</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </div>

<?php elseif ($tab === 'password'): ?>
    <div class="card" style="max-width:440px">
        <h2>Alterar senha</h2>
        <form method="post" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="change_pw">
            <label for="cur">Senha atual</label>
            <input id="cur" type="password" name="cur" required>
            <label for="new">Nova senha (mín. 6 caracteres)</label>
            <input id="new" type="password" name="new" minlength="6" required>
            <label for="new2">Confirmar nova senha</label>
            <input id="new2" type="password" name="new2" minlength="6" required>
            <p><button class="btn" type="submit">Alterar senha</button></p>
        </form>
        <p class="muted">A senha fica salva como hash em <span class="mono">data/auth.php</span>. Para resetar para <span class="mono">a1s2d3</span>, apague esse arquivo.</p>
    </div>
<?php endif; ?>

<?php page_foot();
