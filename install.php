<?php
/**
 * C Dojo - Instalador do banco. Exige login no admin.php (mesma sessão).
 * Cria data/config.php (se faltar), as tabelas (idempotente) e bank-public.json.
 */
require __DIR__ . '/dojo_db.php';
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
header('Cache-Control: no-store');

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['admin'])) {
    http_response_code(403);
    echo '<!doctype html><meta charset="utf-8"><p>Entre primeiro no <a href="admin.php">admin.php</a> e volte aqui.</p>';
    exit;
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

$msgs = array();
$errs = array();

// Requisitos
$req = array(
    'PHP >= 7.1 (atual ' . PHP_VERSION . ')' => version_compare(PHP_VERSION, '7.1.0', '>='),
    'extensão pdo_mysql' => extension_loaded('pdo_mysql'),
    'extensão mbstring' => extension_loaded('mbstring'),
    'pasta data/ gravável' => is_writable(DOJO_DATA),
    'pasta raiz gravável (bank-public.json)' => is_writable(DOJO_ROOT),
);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf']) || !hash_equals($_SESSION['csrf'], (string) $_POST['csrf'])) {
        $errs[] = 'Token inválido. Recarregue a página.';
    } else {
        $act = isset($_POST['act']) ? $_POST['act'] : '';
        try {
            if ($act === 'config') {
                $c = array(
                    'db_host' => trim((string) $_POST['db_host']),
                    'db_port' => (int) $_POST['db_port'] ?: 3306,
                    'db_name' => trim((string) $_POST['db_name']),
                    'db_user' => trim((string) $_POST['db_user']),
                    'db_pass' => (string) $_POST['db_pass'],
                );
                if ($c['db_host'] === '' || $c['db_name'] === '' || $c['db_user'] === '') {
                    throw new RuntimeException('Preencha servidor, banco e usuário.');
                }
                if (preg_match('/[;\s=]/', $c['db_host'] . $c['db_name'])) {
                    throw new RuntimeException('Servidor/banco com caracteres inválidos.');
                }
                $pdo = dojo_pdo($c); // testa conexão
                $old = dojo_db_config();
                $c['secret'] = ($old && !empty($old['secret'])) ? $old['secret'] : bin2hex(random_bytes(32));
                $c['tz'] = 'America/Sao_Paulo';
                $c['legacy_full_bank'] = ($old && array_key_exists('legacy_full_bank', $old)) ? (bool) $old['legacy_full_bank'] : false;
                $code = "<?php\nreturn " . var_export($c, true) . ";\n";
                if (file_put_contents(DOJO_CONFIG, $code, LOCK_EX) === false) {
                    throw new RuntimeException('Não consegui gravar data/config.php.');
                }
                @chmod(DOJO_CONFIG, 0600);
                $msgs[] = 'Conexão OK e configuração gravada.';
            } elseif ($act === 'install') {
                $pdo = dojo_pdo();
                dojo_install_schema($pdo);
                // App v3 não usa mais bank.json completo na raiz: desliga o modo legado (apaga a cópia pública com gabarito)
                $cur = dojo_db_config();
                if ($cur && !empty($cur['legacy_full_bank'])) {
                    $cur['legacy_full_bank'] = false;
                    file_put_contents(DOJO_CONFIG, "<?php\nreturn " . var_export($cur, true) . ";\n", LOCK_EX);
                    @chmod(DOJO_CONFIG, 0600);
                    dojo_config(true);
                }
                if (!dojo_publish()) {
                    throw new RuntimeException('Tabelas criadas, mas falhei ao gerar bank-public.json.');
                }
                $msgs[] = 'Tabelas criadas/atualizadas e bank-public.json gerado.';
            }
        } catch (Exception $e) {
            $errs[] = 'Erro: ' . ($e instanceof PDOException ? 'banco (' . $e->getCode() . ') ' : '') . $e->getMessage();
        }
    }
}

$cfg = dojo_db_config();
$status = array();
if ($cfg) {
    try {
        $pdo = dojo_pdo();
        $ver = $pdo->query('SELECT VERSION()')->fetchColumn();
        $tabs = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $status[] = 'Conectado: ' . $ver;
        $status[] = 'Tabelas: ' . ($tabs ? implode(', ', $tabs) : '(nenhuma)');
    } catch (Exception $e) {
        $errs[] = 'Sem conexão com o banco: ' . $e->getMessage();
    }
}
// Verifica se data/ está exposta na web (só funciona com .htaccess em Apache; Nginx precisa de regra própria)
$expo = array();
$unverified = false;
$scheme = $https ? 'https' : 'http';
$host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
$base = rtrim(dirname(isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/'), '/\\');
if ($host !== '' && preg_match('/^[A-Za-z0-9.\-:]+$/', $host)) {
    $ctx = stream_context_create(array('http' => array('timeout' => 4, 'ignore_errors' => true), 'ssl' => array('verify_peer' => false)));
    foreach (array('data/bank.json', 'data/config.php', 'data/auth.php') as $f) {
        $body = @file_get_contents($scheme . '://' . $host . $base . '/' . $f, false, $ctx);
        $code = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $code = (int) $m[1];
        }
        if ($body === false || $code === 0) {
            $unverified = true;
        } elseif ($code === 200 && $body !== '') {
            $expo[] = $f;
        }
    }
}
$pub = file_exists(DOJO_PUBLIC) ? 'sim (' . filesize(DOJO_PUBLIC) . ' bytes)' : 'não';
?><!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>C Dojo - Instalador</title>
<style>body{font:15px system-ui,sans-serif;max-width:640px;margin:24px auto;padding:0 16px;color:#222}
.ok{color:#0a7a2f}.bad{color:#b00020}input{display:block;width:100%;padding:8px;margin:4px 0 12px;box-sizing:border-box}
button{padding:10px 16px}fieldset{margin:16px 0}</style></head><body>
<h1>C Dojo — Instalador</h1>
<p><a href="admin.php">← voltar ao admin</a></p>
<?php foreach ($msgs as $m): ?><p class="ok"><?= h($m) ?></p><?php endforeach; ?>
<?php foreach ($errs as $m): ?><p class="bad"><?= h($m) ?></p><?php endforeach; ?>
<h2>Requisitos</h2>
<ul><?php foreach ($req as $k => $v): ?><li class="<?= $v ? 'ok' : 'bad' ?>"><?= $v ? '✔' : '✘' ?> <?= h($k) ?></li><?php endforeach; ?></ul>
<?php if ($expo): ?><p class="bad"><b>ATENÇÃO:</b> estes arquivos estão acessíveis pela internet: <?= h(implode(', ', $expo)) ?>. Bloqueie a pasta data/ no servidor (Apache: .htaccess; Nginx: <code>location /data { deny all; }</code>) ou peça ao suporte da hospedagem.</p>
<?php elseif ($unverified || $host === ''): ?><p class="bad">Não consegui testar se a pasta data/ está exposta. Abra <code>seu-site/data/bank.json</code> no navegador: precisa dar erro 403/404.</p>
<?php else: ?><p class="ok">✔ pasta data/ não está acessível pela web (testado agora).</p><?php endif; ?>
<h2>1. Conexão com o banco</h2>
<form method="post"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="act" value="config">
<fieldset><label>Servidor<input name="db_host" value="<?= h($cfg ? $cfg['db_host'] : 'localhost') ?>"></label>
<label>Porta<input name="db_port" value="<?= h($cfg ? $cfg['db_port'] : '3306') ?>"></label>
<label>Banco<input name="db_name" value="<?= h($cfg ? $cfg['db_name'] : '') ?>"></label>
<label>Usuário<input name="db_user" value="<?= h($cfg ? $cfg['db_user'] : '') ?>"></label>
<label>Senha<input name="db_pass" type="password" autocomplete="off"></label></fieldset>
<button>Testar e salvar</button></form>
<h2>2. Criar tabelas</h2>
<?php foreach ($status as $s): ?><p><?= h($s) ?></p><?php endforeach; ?>
<p>bank-public.json gerado: <?= h($pub) ?></p>
<form method="post"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="act" value="install">
<button <?= $cfg ? '' : 'disabled' ?>>Criar / atualizar tabelas</button></form>
<p style="color:#666;font-size:13px">Pode rodar de novo com segurança: não apaga dados.</p>
</body></html>
