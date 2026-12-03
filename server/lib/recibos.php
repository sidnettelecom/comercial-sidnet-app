<?php
/**
 * Recibos num lugar só: comissão de vendas, recolhimento, instalação e RH.
 * Um recibo por pessoa no mês, com tudo somado. Uma via, 4 por folha A4.
 * A pessoa é a mesma quando o nome é igual (sem acento, maiúsculo) em mais de uma origem.
 */
declare(strict_types=1);

require_once __DIR__ . '/base.php';
require_once __DIR__ . '/ixc.php'; // sem_acento()
require_once __DIR__ . '/comissoes.php';
require_once __DIR__ . '/recolhimento.php';
require_once __DIR__ . '/instalacao.php';
require_once __DIR__ . '/rh.php';
require_once __DIR__ . '/servicos.php';

const RECIBO_ORIGENS = ['vendas' => 'Comissão de vendas', 'rec' => 'Recolhimento', 'inst' => 'Instalação', 'rh' => 'RH', 'serv' => 'Serviços em execução'];
/** como cada origem aparece no texto "referente a ..." do recibo */
const RECIBO_REFERENTE = ['vendas' => 'comissão de vendas', 'rec' => 'comissão de recolhimento', 'inst' => 'comissão de instalação', 'rh' => 'lançamentos do RH', 'serv' => 'pagamento de serviços de rede'];

/** CPF de quem recebe (vendedor, técnico, recolhedor, financeiro), pelo nome. Funcionário do RH usa o CPF do cadastro do RH. */
function recibos_tabela(): void
{
    $novo = !db()->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'recibos_cpf'")->fetchColumn();
    db()->exec("CREATE TABLE IF NOT EXISTS recibos_cpf (chave TEXT PRIMARY KEY, nome TEXT NOT NULL, cpf TEXT NOT NULL DEFAULT '')");
    // mesma pessoa com nomes diferentes nas áreas (ex.: "LAIS FREITAS" na comissão e "LAIS GOMES FREITAS" no RH): de => para
    db()->exec("CREATE TABLE IF NOT EXISTS recibos_apelido (de TEXT PRIMARY KEY, para TEXT NOT NULL, nome TEXT NOT NULL)");
    // valor final arredondado à mão: vale só enquanto o total calculado for o mesmo de quando foi digitado (base)
    db()->exec("CREATE TABLE IF NOT EXISTS recibos_ajuste (mes TEXT NOT NULL, chave TEXT NOT NULL, base REAL NOT NULL, final REAL NOT NULL, por TEXT NOT NULL DEFAULT '', em TEXT NOT NULL DEFAULT '', PRIMARY KEY (mes, chave))");
    // o recibo do RH saía do Fechamento: quem tinha esse acesso passa a ter Recibos → RH (uma vez só)
    if ($novo) db()->exec("UPDATE gestores SET permissoes = permissoes || ',recibos.rh' WHERE admin = 0 AND ',' || permissoes || ',' LIKE '%,rh.fecha,%'");
}

function recibo_chave(string $nome): string
{
    return preg_replace('/\s+/', ' ', up(sem_acento(trim($nome))));
}

/** [chave => cpf só dígitos]: primeiro o do RH, por cima o que foi digitado na tela Recibos */
function recibos_cpfs(): array
{
    $out = [];
    foreach (db()->query("SELECT nome, cpf FROM rh_funcionarios WHERE cpf <> ''") as $r) $out[recibo_chave($r['nome'])] = $r['cpf'];
    foreach (db()->query("SELECT chave, cpf FROM recibos_cpf WHERE cpf <> ''") as $r) $out[$r['chave']] = $r['cpf'];
    return $out;
}

/** Grava os CPFs digitados: [chave => ['nome' => ..., 'cpf' => ...]]. Devolve quantos mudaram. */
function recibos_cpf_salvar(array $lista): int
{
    $atual = recibos_cpfs();
    $up = db()->prepare('INSERT INTO recibos_cpf (chave, nome, cpf) VALUES (?,?,?) ON CONFLICT(chave) DO UPDATE SET nome = excluded.nome, cpf = excluded.cpf');
    $n = 0;
    foreach ($lista as $k => $v) {
        $k = recibo_chave((string)$k);
        $cpf = so_digitos((string)($v['cpf'] ?? ''));
        if ($k === '' || $cpf === ($atual[$k] ?? '')) continue;
        if ($cpf !== '' && strlen($cpf) !== 11) throw new RuntimeException('CPF de ' . ($v['nome'] ?? $k) . ' precisa ter 11 números.');
        $up->execute([$k, mb_substr(up((string)($v['nome'] ?? $k)), 0, 80), $cpf]);
        $n++;
    }
    return $n;
}

/**
 * Partes a receber no mês de referência, uma por pessoa/origem/situação:
 * [['chave', 'nome', 'o' => origem, 'pago' => bool, 'ls' => [[texto, valor, tipo], ...], 'tot' => float], ...]
 * Vendas: comissões com valor, já pagas ou com o cliente tendo pago o 1º boleto.
 * Recolhimento e instalação: O.S conferidas (ou pagas). RH: todos os lançamentos do mês.
 * Serviços em execução: os pagamentos feitos à equipe no mês (cada um numa linha, já pagos).
 */
function recibos_partes(string $mes, array $origens): array
{
    $p = [];
    $ap = recibos_apelidos();
    $add = function (string $nome, string $o, bool $pago, string $texto, float $v) use (&$p, $ap) {
        if ($v <= 0 || trim($nome) === '') return;
        $k = recibo_chave($nome);
        if (isset($ap[$k])) { $nome = $ap[$k]['nome']; $k = $ap[$k]['para']; }
        $x = &$p[$k . '|' . $o . '|' . (int)$pago];
        $x ??= ['chave' => $k, 'nome' => up($nome), 'o' => $o, 'pago' => $pago, 'ls' => [], 'tot' => 0.0];
        $x['ls'][$texto] = ($x['ls'][$texto] ?? [0, 0.0]);
        $x['ls'][$texto][0]++;
        $x['ls'][$texto][1] += $v;
        $x['tot'] += $v;
        unset($x);
    };
    if (in_array('vendas', $origens, true)) {
        foreach (comissoes_do_mes($mes) as $r) {
            if ($r['valor'] === '' || ($r['pago_em'] === '' && $r['cliente_pagou'] !== 'S')) continue;
            $add((string)$r['vendedor'], 'vendas', $r['pago_em'] !== '', COMISSAO_TIPOS[$r['tipo']] ?? $r['tipo'], (float)$r['valor']);
        }
        // supervisor: comissão sobre a soma da equipe (a partir das metas de jan/2027)
        foreach (metas_comissao_mes($mes)['sup'] as $sid => $sp) {
            $nomeS = (string)(db()->query('SELECT nome FROM vendedores WHERE id = ' . (int)$sid)->fetchColumn() ?: '');
            $add($nomeS, 'vendas', $sp['pago_em'] !== '', 'Supervisão da equipe', (float)$sp['valor']);
        }
    }
    if (in_array('rec', $origens, true)) {
        foreach (rec_do_mes($mes) as $r) {
            if (!$r['conferido'] && $r['pago_em'] === '') continue;
            $add((string)$r['tecnico'], 'rec', $r['pago_em'] !== '', 'Recolheu (O.S)', (float)($r['valor_tec'] ?: 0));
            $add((string)$r['lancado_nome'], 'rec', $r['pago_em'] !== '', 'Lançou (O.S)', (float)($r['valor_fin'] ?: 0));
            if ($r['testado_por'] !== '') $add((string)$r['testado_nome'], 'rec', $r['pago_em'] !== '', 'Testou equipamentos (O.S)', (float)($r['valor_teste'] ?: 0));
        }
    }
    if (in_array('inst', $origens, true)) {
        foreach (inst_do_mes($mes) as $r) {
            if (!$r['conferido'] && $r['pago_em'] === '') continue;
            foreach ($r['tecs'] as $t) $add((string)$t['nome'], 'inst', $r['pago_em'] !== '', count($r['tecs']) > 1 ? 'Instalou em dupla (O.S)' : 'Instalou (O.S)', (float)($t['valor'] ?: 0));
            if ($r['agendador_id'] && $r['agendador'] !== '') $add((string)$r['agendador'], 'inst', $r['pago_em'] !== '', 'Agendou (O.S)', (float)($r['valor_agenda'] ?: 0));
        }
    }
    if (in_array('rh', $origens, true)) {
        foreach (rh_totais($mes) as $r) {
            foreach ($r['ls'] as $l) $add((string)$r['f']['nome'], 'rh', $r['pago_em'] !== '', RH_TIPOS[$l['tipo']], (float)$l['valor']);
            if ($r['dsr'] > 0) $add((string)$r['f']['nome'], 'rh', $r['pago_em'] !== '', 'DSR sobre horas informais', (float)$r['dsr']);
        }
    }
    if (in_array('serv', $origens, true)) {
        foreach (serv_pagamentos_do_mes($mes) as $r) {
            $add((string)$r['nome'], 'serv', true, 'Pagamento de ' . rh_dt($r['data']) . ' (' . $r['forma'] . ')' . ($r['descricao'] !== '' ? ' · ' . $r['descricao'] : '') . '#' . $r['id'], (float)$r['valor']);
        }
    }
    // texto final de cada linha: "Venda (14)", "Horas informais 5:30 h", "Sobreaviso 2 dias"
    $horas = $dias = [];
    if (in_array('rh', $origens, true)) {
        foreach (rh_totais($mes) as $r) { $k = recibo_chave((string)$r['f']['nome']); $k = $ap[$k]['para'] ?? $k; $horas[$k] = $r['h']; $dias[$k] = $r['dias']; }
    }
    foreach ($p as &$x) {
        $ls = [];
        foreach ($x['ls'] as $t => [$n, $v]) {
            // tipo da linha (para a conta a pagar no IXC): vendas, rec, inst, serv ou rh.horas, rh.sobre, rh.compl, rh.pag, rh.dsr
            $tipo = $x['o'] === 'rh' ? 'rh.' . (array_search($t, RH_TIPOS, true) ?: 'dsr') : $x['o'];
            if ($x['o'] === 'serv') {
                $t = 'Serviços: ' . preg_replace('/#\d+$/', '', $t); // o #id só separa dois pagamentos iguais no mesmo dia
            } elseif ($x['o'] === 'rh') {
                $t .= $t === RH_TIPOS['horas'] && !empty($horas[$x['chave']]) ? ' ' . rh_hm($horas[$x['chave']]) . ' h'
                    : ($t === RH_TIPOS['sobre'] && !empty($dias[$x['chave']]) ? ' ' . rtrim(rtrim(number_format($dias[$x['chave']], 1, ',', ''), '0'), ',') . ($dias[$x['chave']] == 1 ? ' dia' : ' dias') : '');
            } else {
                $t = RECIBO_ORIGENS[$x['o']] . ': ' . str_replace('(O.S)', "($n O.S)", $x['o'] === 'vendas' ? "$t ($n)" : $t);
            }
            $ls[] = [$x['o'] === 'rh' ? 'RH: ' . $t : $t, $v, $tipo];
        }
        $x['ls'] = $ls;
    }
    unset($x);
    return array_values($p);
}

/**
 * Junta as partes por pessoa (um recibo por pessoa com tudo somado):
 * [chave => ['chave', 'nome', 'cpf', 'origens' => [o...], 'ls' => [[texto, valor]], 'tot', 'pago' => 'sim'|'nao'|'parte']]
 */
function recibos_por_pessoa(array $partes, array $cpfs, string $mes = ''): array
{
    $out = [];
    foreach ($partes as $x) {
        $r = &$out[$x['chave']];
        $r ??= ['chave' => $x['chave'], 'nome' => $x['nome'], 'cpf' => $cpfs[$x['chave']] ?? '', 'origens' => [], 'ls' => [], 'tot' => 0.0, 'npago' => 0, 'n' => 0];
        if (!in_array($x['o'], $r['origens'], true)) $r['origens'][] = $x['o'];
        array_push($r['ls'], ...$x['ls']);
        $r['tot'] += $x['tot'];
        $r['n']++;
        if ($x['pago']) $r['npago']++;
        unset($r);
    }
    foreach ($out as &$r) {
        $r['pago'] = $r['npago'] === 0 ? 'nao' : ($r['npago'] === $r['n'] ? 'sim' : 'parte');
        $ordem = array_flip(array_keys(RECIBO_ORIGENS));
        usort($r['origens'], fn($a, $b) => $ordem[$a] <=> $ordem[$b]);
    }
    unset($r);
    uasort($out, fn($a, $b) => strcmp($a['chave'], $b['chave'])); // ordem alfabética sem acento e sem maiúscula/minúscula
    return $mes !== '' ? recibos_aplicar_ajuste($mes, $out) : $out;
}

/** [chave de => ['para' => chave, 'nome' => nome que fica]] */
function recibos_apelidos(): array
{
    recibos_tabela();
    $out = [];
    foreach (db()->query('SELECT de, para, nome FROM recibos_apelido') as $r) $out[$r['de']] = ['para' => $r['para'], 'nome' => $r['nome']];
    return $out;
}

/** Junta o nome $de no nome $para: o recibo sai num só, com o nome $para. */
function recibos_juntar(string $de, string $para): void
{
    recibos_tabela();
    $kd = recibo_chave($de);
    $kp = recibo_chave($para);
    if ($kd === '' || $kp === '' || $kd === $kp) throw new RuntimeException('Escolha dois nomes diferentes.');
    $ap = recibos_apelidos();
    if (isset($ap[$kp])) { $para = $ap[$kp]['nome']; $kp = $ap[$kp]['para']; } // o destino já foi juntado em outro
    if ($kd === $kp) throw new RuntimeException('Esses nomes já estão juntos.');
    $up = db()->prepare('INSERT INTO recibos_apelido (de, para, nome) VALUES (?,?,?) ON CONFLICT(de) DO UPDATE SET para = excluded.para, nome = excluded.nome');
    $up->execute([$kd, $kp, up($para)]);
    // quem apontava para $de passa a apontar para $para
    db()->prepare('UPDATE recibos_apelido SET para = ?, nome = ? WHERE para = ?')->execute([$kp, up($para), $kd]);
}

function recibos_separar(string $de): void
{
    recibos_tabela();
    db()->prepare('DELETE FROM recibos_apelido WHERE de = ?')->execute([recibo_chave($de)]);
}

/** [chave => ['base', 'final']] do mês */
function recibos_ajustes(string $mes): array
{
    recibos_tabela();
    $q = db()->prepare('SELECT chave, base, final FROM recibos_ajuste WHERE mes = ?');
    $q->execute([$mes]);
    $out = [];
    foreach ($q as $r) $out[$r['chave']] = ['base' => (float)$r['base'], 'final' => (float)$r['final']];
    return $out;
}

/**
 * Valor final arredondado: se o total calculado ainda é o "base" de quando o gestor digitou, o recibo sai com o valor final
 * e uma linha "Arredondamento" com a diferença (no tipo da maior linha, para a conta a pagar no IXC fechar).
 * 'calc' = total calculado; 'ajuste' = 'ok' (aplicado) | 'mudou' (o total mudou depois: vale o calculado) | ''.
 */
function recibos_aplicar_ajuste(string $mes, array $pessoas): array
{
    $aj = recibos_ajustes($mes);
    foreach ($pessoas as $k => &$r) {
        $r['calc'] = $r['tot'];
        $r['ajuste'] = '';
        if (!isset($aj[$k])) continue;
        if (abs($aj[$k]['base'] - $r['tot']) > 0.009) { $r['ajuste'] = 'mudou'; continue; }
        $dif = round($aj[$k]['final'] - $r['tot'], 2);
        $r['ajuste'] = 'ok';
        if (abs($dif) < 0.005) continue;
        $maior = $r['ls'] ? array_reduce($r['ls'], fn($c, $l) => $c === null || abs((float)$l[1]) > abs((float)$c[1]) ? $l : $c) : null;
        $r['ls'][] = ['Arredondamento', $dif, (string)($maior[2] ?? '')];
        $r['tot'] = round($aj[$k]['final'], 2);
    }
    unset($r);
    return $pessoas;
}

/** Grava os valores finais digitados: [chave => ['base' => '123.45', 'final' => '120,00']]. Final vazio ou igual ao calculado apaga o ajuste. */
function recibos_ajuste_salvar(string $mes, array $lista, string $quem): int
{
    recibos_tabela();
    $atual = recibos_ajustes($mes);
    $up = db()->prepare('INSERT INTO recibos_ajuste (mes, chave, base, final, por, em) VALUES (?,?,?,?,?,?) ON CONFLICT(mes, chave) DO UPDATE SET base = excluded.base, final = excluded.final, por = excluded.por, em = excluded.em');
    $del = db()->prepare('DELETE FROM recibos_ajuste WHERE mes = ? AND chave = ?');
    $n = 0;
    foreach ($lista as $k => $v) {
        $k = (string)$k;
        $base = round((float)($v['base'] ?? 0), 2);
        $txt = trim((string)($v['final'] ?? ''));
        if ($txt !== '' && dinheiro($txt) === '') throw new RuntimeException('Valor final inválido: ' . $txt);
        $final = $txt === '' ? null : round((float)dinheiro($txt), 2);
        if ($final !== null && $final < 0) throw new RuntimeException('Valor final não pode ser negativo.');
        if ($final === null || abs($final - $base) < 0.005) {
            if (isset($atual[$k])) { $del->execute([$mes, $k]); $n++; }
            continue;
        }
        if (isset($atual[$k]) && abs($atual[$k]['base'] - $base) < 0.005 && abs($atual[$k]['final'] - $final) < 0.005) continue;
        $up->execute([$mes, $k, $base, $final, $quem, date('Y-m-d H:i')]);
        $n++;
    }
    return $n;
}
