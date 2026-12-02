<?php
/**
 * Metas mensais que definem o percentual da comissão de vendas (regra do ALEX, valendo a partir de janeiro/2027).
 *
 * O mês vai do dia 1 ao último dia. Cada vendedor tem meta de vendas (venda nova + 2º ponto) e de upgrades;
 * o supervisor tem a meta da equipe toda. Bateu a meta: ganha o "% bateu"; não bateu: o "% não bateu".
 * - Venda e 2º ponto: % sobre o valor do plano (mensalidade), só nas vendas em que o cliente pagou.
 * - Upgrade: % sobre o valor que subiu (novo valor − valor que o cliente pagava antes).
 * - Supervisor: % sobre a soma das vendas (e dos upgrades) da equipe toda em que o cliente pagou.
 *
 * As metas e percentuais vêm preenchidos pelas regras padrão (META_REGRAS) e o admin pode mudar e salvar
 * na Dashboard → Metas do mês. O valor da comissão é calculado sozinho enquanto ninguém digitar outro.
 */
declare(strict_types=1);

require_once __DIR__ . '/base.php';
require_once __DIR__ . '/comissoes.php';

/** A partir deste mês a comissão das vendas segue as metas. */
const META_REGRAS_DESDE = '2027-01';
/** false: a meta conta todas as vendas do mês; true: só as que o cliente já pagou. */
const META_CONTA_SO_PAGAS = false;

/**
 * Regras padrão, por parte do nome do vendedor (sem acento, maiúsculas). 'SUPERVISOR' = quem está marcado
 * como supervisor em Configurações. v/u = metas de vendas/upgrades; pv/pu = [% bateu, % não bateu].
 */
const META_REGRAS = [
    'SUPERVISOR' => ['v' => 110, 'u' => 40, 'pv' => [7.5, 5], 'pu' => [50, 25]],
    'NICHOLE' => ['v' => 40, 'u' => 20, 'pv' => [8, 5], 'pu' => [50, 25]],
    'HELLEN' => ['v' => 40, 'u' => 20, 'pv' => [8, 5], 'pu' => [50, 25]],
    'LUCAS' => ['v' => 30, 'u' => null, 'pv' => [7.5, 5], 'pu' => [null, null]],
];

function metas_com_tabela(): void
{
    static $feito = false;
    if ($feito) return;
    $feito = true;
    db()->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS metas (
        vendedor_id INTEGER NOT NULL,
        mes TEXT NOT NULL,
        meta_vendas INTEGER,
        meta_upgrades INTEGER,
        atualizado_em TEXT NOT NULL DEFAULT (datetime('now','localtime')),
        por TEXT NOT NULL DEFAULT '',
        PRIMARY KEY (vendedor_id, mes)
    );
    -- comissão do supervisor (soma da equipe): o valor digitado (vazio = o calculado) e o mês em que foi paga
    CREATE TABLE IF NOT EXISTS comissao_sup (
        vendedor_id INTEGER NOT NULL,
        mes TEXT NOT NULL,
        valor TEXT NOT NULL DEFAULT '',
        pago_em TEXT NOT NULL DEFAULT '',
        atualizado_em TEXT,
        por TEXT NOT NULL DEFAULT '',
        PRIMARY KEY (vendedor_id, mes)
    );
    SQL);
    $cols = array_column(db()->query('PRAGMA table_info(metas)')->fetchAll(), 'name');
    foreach (['pct_v_ok', 'pct_v_nao', 'pct_u_ok', 'pct_u_nao'] as $c) {
        if (!in_array($c, $cols, true)) db()->exec("ALTER TABLE metas ADD COLUMN $c REAL");
    }
    $colsV = array_column(db()->query('PRAGMA table_info(vendedores)')->fetchAll(), 'name');
    if (!in_array('supervisor', $colsV, true)) db()->exec('ALTER TABLE vendedores ADD COLUMN supervisor INTEGER NOT NULL DEFAULT 0');
}

/** O mês segue as metas para a comissão? */
function metas_valem(string $mes): bool
{
    return $mes >= META_REGRAS_DESDE;
}

/** Regra padrão do vendedor (ou null se não tem). Formato igual ao de metas_efetivas(). */
function meta_regra_padrao(string $nome, bool $supervisor): ?array
{
    $n = up(sem_acento($nome));
    $r = null;
    if ($supervisor) $r = META_REGRAS['SUPERVISOR'];
    else foreach (META_REGRAS as $k => $x) if ($k !== 'SUPERVISOR' && str_contains($n, $k)) { $r = $x; break; }
    if (!$r) return null;
    return ['v' => $r['v'], 'u' => $r['u'], 'pv_ok' => $r['pv'][0], 'pv_nao' => $r['pv'][1], 'pu_ok' => $r['pu'][0], 'pu_nao' => $r['pu'][1], 'auto' => true];
}

/**
 * Metas do mês por vendedor (supervisor incluído): as salvas e, a partir de META_REGRAS_DESDE, as das regras
 * padrão para quem ainda não tem nada salvo ('auto' => true).
 * [vendedor_id => ['v', 'u', 'pv_ok', 'pv_nao', 'pu_ok', 'pu_nao', 'auto']]
 */
function metas_efetivas(string $mes): array
{
    metas_com_tabela();
    $q = db()->prepare('SELECT * FROM metas WHERE mes = ?');
    $q->execute([$mes]);
    $f = fn($x) => $x === null ? null : (float)$x;
    $out = [];
    foreach ($q as $r) {
        $out[(int)$r['vendedor_id']] = [
            'v' => $r['meta_vendas'] === null ? null : (int)$r['meta_vendas'],
            'u' => $r['meta_upgrades'] === null ? null : (int)$r['meta_upgrades'],
            'pv_ok' => $f($r['pct_v_ok']), 'pv_nao' => $f($r['pct_v_nao']), 'pu_ok' => $f($r['pct_u_ok']), 'pu_nao' => $f($r['pct_u_nao']),
            'auto' => false,
        ];
    }
    if (metas_valem($mes)) {
        foreach (db()->query('SELECT id, nome, ativo, supervisor FROM vendedores') as $vd) {
            $vid = (int)$vd['id'];
            if (isset($out[$vid]) || (!$vd['ativo'] && !$vd['supervisor'])) continue;
            $p = meta_regra_padrao((string)$vd['nome'], (bool)$vd['supervisor']);
            if ($p) $out[$vid] = $p;
        }
    }
    return $out;
}

/** "7,5%" */
function pct_txt(?float $p): string
{
    return $p === null ? '—' : rtrim(rtrim(number_format($p, 2, ',', ''), '0'), ',') . '%';
}

/**
 * Vendas, 2º ponto e upgrades do mês com o que a comissão precisa (sem os descartados):
 * [['id', 'vendedor_id', 'tipo', 'pagou' (S|N|''), 'base' => valor do plano ou o que subiu no upgrade ('' se não sabe)]]
 */
function metas_vendas_do_mes(string $mes): array
{
    $q = db()->prepare("SELECT v.id, v.vendedor_id, v.tipo, v.dados, c.valor_plano, c.cliente_pagou
        FROM vendas v LEFT JOIN comissoes c ON c.venda_id = v.id
        WHERE v.status <> 'descartada' AND v.tipo IN ('venda','upgrade','segundo')
          AND strftime('%Y-%m', v.recebido_em, 'localtime') = ?");
    $q->execute([$mes]);
    $precos = null;
    $out = [];
    foreach ($q as $r) {
        $d = json_decode((string)$r['dados'], true) ?: [];
        $vp = (string)($r['valor_plano'] ?? '');
        if ($r['tipo'] === 'upgrade') {
            $novo = $vp !== '' ? $vp : dinheiro((string)($d['valNovo'] ?? ''));
            $antes = dinheiro((string)($d['valAtual'] ?? ''));
            $base = $novo !== '' && $antes !== '' ? number_format(max(0, (float)$novo - (float)$antes), 2, '.', '') : '';
        } else {
            if ($vp === '') {
                $precos ??= comissoes_precos_planos();
                $vp = (string)($precos[up(sem_acento((string)($d['plano'] ?? '')))] ?? '');
            }
            $base = $vp;
        }
        $out[] = ['id' => (int)$r['id'], 'vendedor_id' => (int)$r['vendedor_id'], 'tipo' => $r['tipo'], 'pagou' => (string)($r['cliente_pagou'] ?? ''), 'base' => $base];
    }
    return $out;
}

/**
 * Situação das metas do mês e o percentual que vale para cada um.
 * ['vend' => [vendedor_id => ['nome', 'sup' => bool, 'meta' => metas_efetivas(), 'feito_v', 'feito_u', 'bateu_v', 'bateu_u', 'pct_v', 'pct_u']],
 *  'venda' => [venda_id => ['pct' => float|null, 'valor' => '12.34'|'']],
 *  'sup' => [vendedor_id => ['base_v_pago', 'base_u_pago', 'base_v_espera', 'base_u_espera', 'calc', 'espera', 'valor', 'manual', 'pago_em']]]
 * Vazio antes de META_REGRAS_DESDE.
 */
function metas_comissao_mes(string $mes, bool $deNovo = false): array
{
    static $cache = [];
    if (isset($cache[$mes]) && !$deNovo) return $cache[$mes];
    if (!metas_valem($mes)) return $cache[$mes] = ['vend' => [], 'venda' => [], 'sup' => []];
    metas_com_tabela();
    $metas = metas_efetivas($mes);
    $vendas = metas_vendas_do_mes($mes);
    $vend = [];
    $supIds = [];
    foreach (db()->query('SELECT id, nome, ativo, supervisor FROM vendedores ORDER BY nome') as $vd) {
        $vid = (int)$vd['id'];
        if ($vd['supervisor']) $supIds[] = $vid;
        $vend[$vid] = ['nome' => (string)$vd['nome'], 'sup' => (bool)$vd['supervisor'], 'ativo' => (bool)$vd['ativo'], 'meta' => $metas[$vid] ?? null, 'feito_v' => 0, 'feito_u' => 0];
    }
    $equipe = ['v' => 0, 'u' => 0];
    foreach ($vendas as $x) {
        if (META_CONTA_SO_PAGAS && $x['pagou'] !== 'S') continue;
        if (!isset($vend[$x['vendedor_id']])) continue;
        $k = $x['tipo'] === 'upgrade' ? 'u' : 'v';
        $vend[$x['vendedor_id']]['feito_' . $k]++;
        $equipe[$k]++;
    }
    foreach ($vend as $vid => &$v) {
        if ($v['sup']) { $v['feito_v'] = $equipe['v']; $v['feito_u'] = $equipe['u']; } // o supervisor conta a equipe toda
        $m = $v['meta'];
        foreach (['v', 'u'] as $k) {
            $meta = $m[$k] ?? null;
            $v['bateu_' . $k] = $meta !== null && $meta > 0 && $v['feito_' . $k] >= $meta;
            $v['pct_' . $k] = $m === null ? null : ($v['bateu_' . $k] ? $m['p' . $k . '_ok'] : $m['p' . $k . '_nao']);
        }
        if (!$v['meta'] && !$v['sup'] && !$v['feito_v'] && !$v['feito_u']) unset($vend[$vid]);
    }
    unset($v);
    // comissão de cada venda pelo percentual do vendedor
    $porVenda = [];
    foreach ($vendas as $x) {
        $v = $vend[$x['vendedor_id']] ?? null;
        $pct = $v ? $v[$x['tipo'] === 'upgrade' ? 'pct_u' : 'pct_v'] : null;
        $porVenda[$x['id']] = ['pct' => $pct, 'valor' => $pct !== null && $x['base'] !== '' ? number_format(round((float)$x['base'] * $pct / 100, 2), 2, '.', '') : ''];
    }
    // supervisor: % sobre a soma da equipe
    $sup = [];
    if ($supIds) {
        $q = db()->prepare('SELECT vendedor_id, valor, pago_em FROM comissao_sup WHERE mes = ?');
        $q->execute([$mes]);
        $salvo = [];
        foreach ($q as $r) $salvo[(int)$r['vendedor_id']] = $r;
        foreach ($supIds as $sid) {
            $s = ['base_v_pago' => 0.0, 'base_u_pago' => 0.0, 'base_v_espera' => 0.0, 'base_u_espera' => 0.0, 'n_pago' => 0, 'n_espera' => 0];
            foreach ($vendas as $x) {
                if ($x['base'] === '' || $x['pagou'] === 'N') continue;
                $k = ($x['tipo'] === 'upgrade' ? 'base_u_' : 'base_v_') . ($x['pagou'] === 'S' ? 'pago' : 'espera');
                $s[$k] += (float)$x['base'];
                $s[$x['pagou'] === 'S' ? 'n_pago' : 'n_espera']++;
            }
            $pv = (float)($vend[$sid]['pct_v'] ?? 0);
            $pu = (float)($vend[$sid]['pct_u'] ?? 0);
            $s['calc'] = round($s['base_v_pago'] * $pv / 100 + $s['base_u_pago'] * $pu / 100, 2);
            $s['espera'] = round($s['base_v_espera'] * $pv / 100 + $s['base_u_espera'] * $pu / 100, 2);
            $s['manual'] = (string)($salvo[$sid]['valor'] ?? '');
            $s['valor'] = $s['manual'] !== '' ? (float)$s['manual'] : $s['calc'];
            $s['pago_em'] = (string)($salvo[$sid]['pago_em'] ?? '');
            $sup[$sid] = $s;
        }
    }
    return $cache[$mes] = ['vend' => $vend, 'venda' => $porVenda, 'sup' => $sup];
}

/** Grava a comissão do supervisor (valor digitado e mês pago). Pago sem valor digitado = guarda o calculado. */
function comissao_sup_salvar(string $mes, array $linhas, string $por): int
{
    metas_com_tabela();
    if (!preg_match('/^\d{4}-\d{2}$/', $mes)) throw new RuntimeException('Mês inválido.');
    $mc = metas_comissao_mes($mes, true);
    $ins = db()->prepare("INSERT INTO comissao_sup (vendedor_id, mes, valor, pago_em, atualizado_em, por) VALUES (?, ?, ?, ?, datetime('now','localtime'), ?)
        ON CONFLICT(vendedor_id, mes) DO UPDATE SET valor = excluded.valor, pago_em = excluded.pago_em, atualizado_em = excluded.atualizado_em, por = excluded.por");
    $n = 0;
    foreach ($linhas as $sid => $l) {
        $s = $mc['sup'][(int)$sid] ?? null;
        if (!$s || !is_array($l)) continue;
        $valor = dinheiro((string)($l['valor'] ?? ''));
        $calc = number_format($s['calc'], 2, '.', '');
        if ($valor === $calc) $valor = ''; // igual ao calculado: continua automático
        $pago = (string)($l['pago_em'] ?? '');
        if ($pago !== '' && (!preg_match('/^\d{4}-\d{2}$/', $pago) || $pago < $mes)) $pago = '';
        if ($pago !== '' && $valor === '') $valor = $calc; // pagou: o valor não muda mais
        $ins->execute([(int)$sid, $mes, $valor, $pago, $por]);
        $n++;
    }
    metas_comissao_mes($mes, true);
    return $n;
}
