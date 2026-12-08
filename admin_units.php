<?php
/**
 * C Dojo - admin: gerenciar unidades (criar, renomear, personalizar cartão, destacar, ordenar, excluir).
 * Os ids (u7, 7.1...) nunca mudam: o histórico dos usuários continua valendo. PHP 7.1+.
 */
function adm_palette()
{
    return array('accent' => '#3b6cf6', 'blue' => '#3b82f6', 'green' => '#22a559', 'orange' => '#f08a24', 'pink' => '#e0529c', 'purple' => '#8b5cf6', 'teal' => '#14a8a0');
}
function adm_palette_names()
{
    return array('accent' => 'Padrão', 'blue' => 'Azul', 'green' => 'Verde', 'orange' => 'Laranja', 'pink' => 'Rosa', 'purple' => 'Roxo', 'teal' => 'Turquesa');
}

function adm_text($v, $max, $label, &$err, $required = true)
{
    $v = is_string($v) ? trim($v) : '';
    if ($v === '') {
        if ($required) {
            $err = "$label: obrigatório.";
        }
        return '';
    }
    if (!preg_match('//u', $v) || mb_strlen($v, 'UTF-8') > $max || preg_match('/[\x00-\x1F\x7F<>]/u', $v)) {
        $err = "$label: até $max caracteres, sem < ou >.";
        return '';
    }
    return $v;
}

/** Valida as unidades de um banco. Retorna lista de mensagens (vazia = ok). */
function adm_units_validate($bank)
{
    $e = array();
    $ids = array();
    $ns = array();
    $subIds = array();
    $pal = adm_palette();
    foreach ($bank['units'] as $i => $u) {
        $w = 'Unidade #' . ($i + 1);
        if (!is_array($u) || !isset($u['id']) || !is_string($u['id']) || !preg_match('/^u\d{1,3}$/D', $u['id'])) {
            $e[] = "$w: id inválido (use u1, u2, ...).";
            continue;
        }
        $w = 'Unidade ' . $u['id'];
        if (isset($ids[$u['id']])) {
            $e[] = "$w: id repetido.";
        }
        $ids[$u['id']] = true;
        if (!isset($u['n']) || !is_int($u['n']) || $u['n'] < 0 || $u['n'] > 999) {
            $e[] = "$w: 'n' deve ser um número inteiro (0 a 999).";
        } elseif (isset($ns[$u['n']])) {
            $e[] = "$w: número $u[n] já usado por outra unidade.";
        } else {
            $ns[$u['n']] = true;
        }
        foreach (array('pt', 'es') as $l) {
            if (!isset($u['t'][$l]) || !is_string($u['t'][$l]) || trim($u['t'][$l]) === '') {
                $e[] = "$w: título em '$l' vazio.";
            }
        }
        if (!isset($u['subs']) || !is_array($u['subs']) || !$u['subs']) {
            $e[] = "$w: precisa de ao menos 1 subtópico.";
        } else {
            foreach ($u['subs'] as $s) {
                if (!isset($s['id']) || !is_string($s['id']) || !preg_match('/^\d{1,3}(\.\d{1,3}){0,2}$/D', $s['id'])) {
                    $e[] = "$w: id de subtópico inválido.";
                    continue;
                }
                if (isset($subIds[$s['id']])) {
                    $e[] = "$w: subtópico {$s['id']} repetido.";
                }
                $subIds[$s['id']] = true;
                foreach (array('pt', 'es') as $l) {
                    if (!isset($s['t'][$l]) || !is_string($s['t'][$l]) || trim($s['t'][$l]) === '') {
                        $e[] = "$w: subtópico {$s['id']} sem nome em '$l'.";
                    }
                }
            }
        }
        if (isset($u['card'])) {
            $c = $u['card'];
            if (!is_array($c)) {
                $e[] = "$w: 'card' inválido.";
            } else {
                if (isset($c['color']) && !isset($pal[$c['color']])) {
                    $e[] = "$w: cor do cartão inválida.";
                }
                if (isset($c['icon']) && (!is_string($c['icon']) || mb_strlen($c['icon'], 'UTF-8') > 4)) {
                    $e[] = "$w: ícone do cartão: até 4 caracteres.";
                }
                if (isset($c['d']) && !is_array($c['d'])) {
                    $e[] = "$w: descrição do cartão inválida.";
                }
            }
        }
    }
    return $e;
}

function adm_unit_index($bank, $id)
{
    foreach ($bank['units'] as $i => $u) {
        if (isset($u['id']) && $u['id'] === $id) {
            return $i;
        }
    }
    return -1;
}
function adm_unit_usage($bank, $uid, $sid = null)
{
    $q = 0;
    $c = 0;
    foreach ($bank['questions'] as $x) {
        if (isset($x['u']) && $x['u'] === $uid && ($sid === null || (isset($x['s']) && $x['s'] === $sid))) {
            $q++;
        }
    }
    foreach ($bank['cards'] as $x) {
        if (isset($x['u']) && $x['u'] === $uid && ($sid === null || (isset($x['s']) && $x['s'] === $sid))) {
            $c++;
        }
    }
    return array($q, $c);
}
function adm_all_sub_ids($bank)
{
    $r = array();
    foreach ($bank['units'] as $u) {
        if (isset($u['subs'])) {
            foreach ($u['subs'] as $s) {
                $r[$s['id']] = true;
            }
        }
    }
    return $r;
}
function adm_card_from_post($p, &$err)
{
    $pal = adm_palette();
    $card = array();
    $icon = adm_text(isset($p['icon']) ? $p['icon'] : '', 4, 'Ícone', $err, false);
    if ($err) {
        return null;
    }
    if ($icon !== '') {
        $card['icon'] = $icon;
    }
    $color = isset($p['color']) && is_string($p['color']) ? $p['color'] : 'accent';
    if (!isset($pal[$color])) {
        $err = 'Cor inválida.';
        return null;
    }
    if ($color !== 'accent') {
        $card['color'] = $color;
    }
    $d = array();
    foreach (array('pt', 'es') as $l) {
        $t = adm_text(isset($p['d_' . $l]) ? $p['d_' . $l] : '', 160, 'Descrição (' . $l . ')', $err, false);
        if ($err) {
            return null;
        }
        if ($t !== '') {
            $d[$l] = $t;
        }
    }
    if ($d) {
        // se só um idioma foi preenchido, repete no outro para nunca ficar vazio
        if (!isset($d['pt'])) { $d['pt'] = $d['es']; }
        if (!isset($d['es'])) { $d['es'] = $d['pt']; }
        $card['d'] = $d;
    }
    return $card;
}

/** Cria unidade nova no fim da lista. Retorna id ou ''. */
function adm_unit_new(&$bank, $p, &$err)
{
    $tpt = adm_text(isset($p['t_pt']) ? $p['t_pt'] : '', 80, 'Título (PT)', $err);
    if ($err) { return ''; }
    $tes = adm_text(isset($p['t_es']) ? $p['t_es'] : '', 80, 'Título (ES)', $err);
    if ($err) { return ''; }
    $card = adm_card_from_post($p, $err);
    if ($err) { return ''; }
    $maxId = 0;
    $maxN = 0;
    foreach ($bank['units'] as $u) {
        if (isset($u['id']) && preg_match('/^u(\d+)$/D', $u['id'], $m)) {
            $maxId = max($maxId, (int) $m[1]);
        }
        if (isset($u['n']) && is_int($u['n'])) {
            $maxN = max($maxN, $u['n']);
        }
    }
    if ($maxId >= 999 || $maxN >= 999) {
        $err = 'Limite de unidades atingido.';
        return '';
    }
    $n = $maxN + 1;
    $id = 'u' . ($maxId + 1);
    $subs = adm_all_sub_ids($bank);
    $k = 1;
    while (isset($subs[$n . '.' . $k])) {
        $k++;
    }
    $unit = array('id' => $id, 'n' => $n, 't' => array('pt' => $tpt, 'es' => $tes),
        'subs' => array(array('id' => $n . '.' . $k, 't' => array('pt' => 'Geral', 'es' => 'General'))));
    if ($card) {
        $unit['card'] = $card;
    }
    if (!empty($p['feat'])) {
        $unit['feat'] = true;
    }
    $bank['units'][] = $unit;
    return $id;
}

/** Salva edição de uma unidade (nomes, número, cartão, destaque, subtópicos). */
function adm_unit_save(&$bank, $id, $p, &$err)
{
    $i = adm_unit_index($bank, $id);
    if ($i < 0) {
        $err = 'Unidade não encontrada.';
        return false;
    }
    $u = $bank['units'][$i];
    $tpt = adm_text(isset($p['t_pt']) ? $p['t_pt'] : '', 80, 'Título (PT)', $err);
    if ($err) { return false; }
    $tes = adm_text(isset($p['t_es']) ? $p['t_es'] : '', 80, 'Título (ES)', $err);
    if ($err) { return false; }
    $n = isset($p['n']) && is_string($p['n']) && preg_match('/^\d{1,3}$/D', $p['n']) ? (int) $p['n'] : -1;
    if ($n < 0) {
        $err = 'Número da unidade: inteiro de 0 a 999.';
        return false;
    }
    foreach ($bank['units'] as $j => $o) {
        if ($j !== $i && isset($o['n']) && $o['n'] === $n) {
            $err = "O número $n já é de outra unidade.";
            return false;
        }
    }
    $card = adm_card_from_post($p, $err);
    if ($err) { return false; }
    // subtópicos existentes
    $subs = array();
    foreach ($u['subs'] as $s) {
        $sid = $s['id'];
        if (!empty($p['sub_del'][$sid])) {
            list($q, $c) = adm_unit_usage($bank, $id, $sid);
            if ($q || $c) {
                $err = "O subtópico $sid tem $q questão(ões) e $c cartão(ões): mova ou apague antes de remover.";
                return false;
            }
            continue;
        }
        $pt = adm_text(isset($p['sub_pt'][$sid]) ? $p['sub_pt'][$sid] : '', 80, "Subtópico $sid (PT)", $err);
        if ($err) { return false; }
        $es = adm_text(isset($p['sub_es'][$sid]) ? $p['sub_es'][$sid] : '', 80, "Subtópico $sid (ES)", $err);
        if ($err) { return false; }
        $subs[] = array('id' => $sid, 't' => array('pt' => $pt, 'es' => $es));
    }
    // subtópico novo
    $npt = isset($p['new_sub_pt']) && is_string($p['new_sub_pt']) ? trim($p['new_sub_pt']) : '';
    $nes = isset($p['new_sub_es']) && is_string($p['new_sub_es']) ? trim($p['new_sub_es']) : '';
    if ($npt !== '' || $nes !== '') {
        $npt = adm_text($npt !== '' ? $npt : $nes, 80, 'Novo subtópico (PT)', $err);
        if ($err) { return false; }
        $nes = adm_text($nes !== '' ? $nes : $npt, 80, 'Novo subtópico (ES)', $err);
        if ($err) { return false; }
        $all = adm_all_sub_ids($bank);
        $k = 1;
        while (isset($all[$n . '.' . $k])) {
            $k++;
        }
        $subs[] = array('id' => $n . '.' . $k, 't' => array('pt' => $npt, 'es' => $nes));
    }
    if (!$subs) {
        $err = 'A unidade precisa de ao menos 1 subtópico.';
        return false;
    }
    $u['n'] = $n;
    $u['t'] = array('pt' => $tpt, 'es' => $tes);
    $u['subs'] = $subs;
    unset($u['card'], $u['feat']);
    if ($card) {
        $u['card'] = $card;
    }
    if (!empty($p['feat'])) {
        $u['feat'] = true;
    }
    $bank['units'][$i] = $u;
    return true;
}

function adm_unit_move(&$bank, $id, $dir)
{
    $i = adm_unit_index($bank, $id);
    $j = $dir === 'up' ? $i - 1 : $i + 1;
    if ($i < 0 || $j < 0 || $j >= count($bank['units'])) {
        return false;
    }
    $t = $bank['units'][$i];
    $bank['units'][$i] = $bank['units'][$j];
    $bank['units'][$j] = $t;
    return true;
}

function adm_unit_delete(&$bank, $id, &$err)
{
    $i = adm_unit_index($bank, $id);
    if ($i < 0) {
        $err = 'Unidade não encontrada.';
        return false;
    }
    list($q, $c) = adm_unit_usage($bank, $id);
    if ($q || $c) {
        $err = "A unidade tem $q questão(ões) e $c cartão(ões). Só dá para excluir unidade vazia.";
        return false;
    }
    if (count($bank['units']) <= 1) {
        $err = 'Não dá para excluir a última unidade.';
        return false;
    }
    array_splice($bank['units'], $i, 1);
    return true;
}
