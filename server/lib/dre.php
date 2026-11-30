<?php
/**
 * DRE da Sidnet (pedido do ALEX, 2026-11-29): o resultado de cada mês montado com o que o IXC tem,
 * contando o mês PELO PAGAMENTO (o que entrou e saiu do caixa no mês).
 *
 *  - Entradas: contas a receber (fn_areceber) com data de pagamento no mês.
 *  - Saídas:   contas a pagar (fn_apagar) com data de pagamento no mês.
 *  Cada lançamento traz a conta contábil (plano de contas do IXC). Em "Ligar contas" o admin diz em que linha
 *  da DRE cada conta entra. Conta a pagar sem linha aparece em "Sem lugar na DRE" (nada fica de fora).
 *
 * Só LÊ o IXC. Os lançamentos puxados ficam guardados aqui (dre_lanc) para comparar os meses
 * (mês anterior, médias de 3/6/12 meses, mesmo mês do ano passado, meta em % da receita).
 *
 * Conferência: cada linha abre até os lançamentos (com o ID do IXC), o mês baixa em CSV, o gestor digita
 * os totais do relatório do IXC para ver se bate e marca o mês como conferido. Se puxar de novo e o total mudar,
 * o selo avisa.
 */
declare(strict_types=1);

require_once __DIR__ . '/base.php';
require_once __DIR__ . '/comissoes.php'; // mes_nome(), mes_soma(), dinheiro()
require_once __DIR__ . '/rh.php';        // rh_rs()

/** Grupos da DRE, na ordem. sinal: +1 soma no resultado, -1 tira. 'out' fica fora do lucro (só no caixa). */
const DRE_GRUPOS = [
    'rec' => ['Receita bruta', 1],
    'ded' => ['(−) Impostos e deduções', -1],
    'cus' => ['(−) Custos da operação', -1],
    'adm' => ['(−) Despesas administrativas', -1],
    'com' => ['(−) Despesas comerciais', -1],
    'fin' => ['(−) Despesas financeiras', -1],
    'out' => ['Fora do lucro (investimentos, empréstimos, sócios)', -1],
];
/** Subtotal que aparece depois de cada grupo. */
const DRE_SUBTOTAIS = ['ded' => 'Receita líquida', 'cus' => 'Lucro bruto (depois dos custos da operação)', 'com' => 'Resultado operacional (EBITDA)', 'fin' => 'Lucro líquido do mês'];

/** Linhas da DRE: chave => [grupo, nome]. 'sem' = conta sem linha (aparece como aviso). */
const DRE_LINHAS = [
    'rec_mens' => ['rec', 'Mensalidades de internet'],
    'rec_inst' => ['rec', 'Taxas de instalação e serviços'],
    'rec_out' => ['rec', 'Outras receitas (multas, juros recebidos, equipamentos)'],
    'ded_imp' => ['ded', 'Impostos sobre o faturamento'],
    'ded_desc' => ['ded', 'Devoluções e estornos a clientes'],
    'cus_link' => ['cus', 'Link de internet / trânsito IP'],
    'cus_sal' => ['cus', 'Salários técnicos'],
    'cus_com' => ['cus', 'Comissões de instalação e recolhimento'],
    'cus_terc' => ['cus', 'Equipes e serviços de rede (terceiros)'],
    'cus_mat' => ['cus', 'Fibra, conectores e material'],
    'cus_poste' => ['cus', 'Aluguel de postes'],
    'cus_veic' => ['cus', 'Veículos e combustível'],
    'cus_out' => ['cus', 'Outros custos da operação'],
    'adm_sal' => ['adm', 'Salários administrativos'],
    'adm_prolab' => ['adm', 'Pró-labore dos sócios (salário fixo do sócio que trabalha)'],
    'adm_enc' => ['adm', 'Encargos e benefícios (INSS, FGTS, vale)'],
    'adm_alug' => ['adm', 'Aluguel'],
    'adm_ener' => ['adm', 'Energia, água e telefone'],
    'adm_sis' => ['adm', 'Sistemas e softwares'],
    'adm_cont' => ['adm', 'Contabilidade e jurídico'],
    'adm_out' => ['adm', 'Outras despesas administrativas'],
    'com_com' => ['com', 'Comissões de venda'],
    'com_mkt' => ['com', 'Marketing e anúncios'],
    'fin_jur' => ['fin', 'Juros, multas e tarifas bancárias'],
    'out_inv' => ['out', 'Compra de equipamentos e obras de rede (investimento)'],
    'out_emp' => ['out', 'Parcelas de empréstimos e financiamentos'],
    'out_soc' => ['out', 'Distribuição de lucros / dividendos aos sócios'],
    'out_transf' => ['out', 'Transferências entre contas (não é despesa)'],
];

const DRE_CENARIOS = [
    'ant' => 'Mês anterior',
    'm3' => 'Média dos últimos 3 meses',
    'm6' => 'Média dos últimos 6 meses',
    'm12' => 'Média dos últimos 12 meses',
    'ano' => 'Mesmo mês do ano passado',
    'meta' => 'Metas de referência (% da receita)',
];

/** Prováveis nomes dos campos no IXC (o primeiro que existir no registro). Dá para fixar no config.php: ixc.dre_campos. */
const DRE_CAMPOS_PROVAVEIS = [
    'data' => ['pagamento_data', 'data_pagamento', 'baixa_data', 'data_baixa', 'data_recebimento'],
    'valor' => ['pagamento_valor', 'valor_pago', 'valor_recebido', 'valor_total_pago'],
    'conta' => ['id_conta', 'id_planejamento', 'planejamento', 'conta_contabil', 'id_conta_contabil'],
    'quem' => ['id_cliente', 'id_fornecedor'],
    'doc' => ['documento', 'nn_boleto', 'obs'],
];
/**
 * Metas de referência por faixa (% da receita bruta), pedidas pelo ALEX em 2026-11-29 (provedores saudáveis).
 * chave => [nome, linhas da DRE somadas, mínimo %, máximo %]. 'ebitda' é o resultado operacional (quanto maior, melhor).
 * Já entram cadastradas; o admin muda os números em "Ligar contas e metas".
 */
const DRE_METAS_REF = [
    'imp' => ['Impostos', ['ded_imp'], 6, 15],
    'link' => ['Link / trânsito IP', ['cus_link'], 8, 15],
    'folha' => ['Folha total (salários, encargos e pró-labore)', ['cus_sal', 'adm_sal', 'adm_enc', 'adm_prolab'], 20, 30],
    'rede' => ['Rede e manutenção (material, equipes, postes, outros custos)', ['cus_mat', 'cus_terc', 'cus_poste', 'cus_out'], 5, 10],
    'frota' => ['Combustível e frota', ['cus_veic'], 3, 6],
    'ener' => ['Energia, água e telefone', ['adm_ener'], 2, 4],
    'com' => ['Comercial (comissões de venda e marketing)', ['com_com', 'com_mkt'], 3, 8],
    'sis' => ['Sistemas e softwares', ['adm_sis'], 1, 3],
    'adm' => ['Aluguel e administrativo (aluguel, contabilidade, outras)', ['adm_alug', 'adm_cont', 'adm_out'], 3, 6],
    'ebitda' => ['Lucro operacional (EBITDA)', [], 30, 45],
];

const DRE_TABELAS = ['R' => 'fn_areceber', 'P' => 'fn_apagar'];

function dre_tabela(): void
{
    db()->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS dre_lanc (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        mes TEXT NOT NULL,              -- "2026-11" (mês do pagamento)
        origem TEXT NOT NULL,           -- R = recebido (contas a receber), P = pago (contas a pagar)
        ixc_id TEXT NOT NULL,           -- ID do título no IXC
        conta TEXT NOT NULL DEFAULT '', -- código da conta contábil no IXC
        valor REAL NOT NULL,
        data TEXT NOT NULL,             -- data do pagamento (aaaa-mm-dd)
        quem TEXT NOT NULL DEFAULT '',  -- ID do cliente ou fornecedor no IXC
        doc TEXT NOT NULL DEFAULT '',
        UNIQUE (mes, origem, ixc_id)
    );
    CREATE INDEX IF NOT EXISTS dre_lanc_mes ON dre_lanc (mes, origem, conta);
    CREATE TABLE IF NOT EXISTS dre_meses (
        mes TEXT PRIMARY KEY,
        puxado_em TEXT NOT NULL DEFAULT '',
        puxado_por TEXT NOT NULL DEFAULT '',
        n_rec INTEGER NOT NULL DEFAULT 0, tot_rec REAL NOT NULL DEFAULT 0,
        n_pag INTEGER NOT NULL DEFAULT 0, tot_pag REAL NOT NULL DEFAULT 0,
        ixc_rec TEXT NOT NULL DEFAULT '', ixc_pag TEXT NOT NULL DEFAULT '', -- totais digitados do relatório do IXC
        conferido_por TEXT NOT NULL DEFAULT '', conferido_em TEXT NOT NULL DEFAULT '',
        conf_rec REAL NOT NULL DEFAULT 0, conf_pag REAL NOT NULL DEFAULT 0, -- totais do portal na hora da conferência
        obs TEXT NOT NULL DEFAULT ''
    );
    CREATE TABLE IF NOT EXISTS dre_contas (
        codigo TEXT PRIMARY KEY,        -- código da conta contábil no IXC
        linha TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS dre_metas (
        linha TEXT PRIMARY KEY,
        pct REAL NOT NULL               -- % da receita bruta
    );
    CREATE TABLE IF NOT EXISTS dre_cfg (k TEXT PRIMARY KEY, v TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS dre_divididas (codigo TEXT PRIMARY KEY); -- contas separadas por pessoa (ex.: salário de técnico e de escritório na mesma conta)
    CREATE TABLE IF NOT EXISTS dre_divide (
        codigo TEXT NOT NULL,           -- conta contábil
        quem TEXT NOT NULL,             -- ID do fornecedor (a pessoa) no IXC
        linha TEXT NOT NULL,
        PRIMARY KEY (codigo, quem)
    );
    CREATE TABLE IF NOT EXISTS dre_metas_faixa (
        k TEXT PRIMARY KEY,             -- chave de DRE_METAS_REF
        min TEXT NOT NULL DEFAULT '',   -- % da receita ('' = sem)
        max TEXT NOT NULL DEFAULT ''
    );
    SQL);
    $ins = db()->prepare('INSERT OR IGNORE INTO dre_metas_faixa (k, min, max) VALUES (?, ?, ?)');
    foreach (DRE_METAS_REF as $k => [, , $mi, $ma]) $ins->execute([$k, (string)$mi, (string)$ma]);
}

function dre_cfg(string $k, string $padrao = ''): string
{
    $q = db()->prepare('SELECT v FROM dre_cfg WHERE k = ?');
    $q->execute([$k]);
    $v = $q->fetchColumn();
    return $v === false ? $padrao : (string)$v;
}

function dre_cfg_gravar(string $k, string $v): void
{
    db()->prepare('INSERT OR REPLACE INTO dre_cfg (k, v) VALUES (?, ?)')->execute([$k, $v]);
}

/** Linha onde caem as contas a receber cuja conta não foi ligada (no IXC muitas vêm sem conta ou com a conta do cliente). */
function dre_linha_padrao_rec(): string
{
    $l = dre_cfg('rec_padrao', 'rec_mens');
    return isset(DRE_LINHAS[$l]) ? $l : 'rec_mens';
}

function dre_nome_linha(string $l): string
{
    return $l === 'sem' ? 'Sem lugar na DRE (ligue a conta)' : (DRE_LINHAS[$l][1] ?? $l);
}

function dre_grupo_linha(string $l): string
{
    return DRE_LINHAS[$l][0] ?? 'sem';
}

/** "2026-11" válido? */
function dre_mes_ok(string $m): bool
{
    return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m);
}

/**
 * Campos usados de cada tabela: ['tabela', 'data', 'valor', 'conta', 'quem', 'doc'].
 * Descobertos olhando um registro do IXC (os nomes existem mesmo quando vazios) e guardados.
 */
function dre_campos(string $origem, bool $descobrir = false): array
{
    $tab = DRE_TABELAS[$origem] ?? throw new RuntimeException('Origem inválida.');
    $fix = (array)((config()['ixc']['dre_campos'] ?? [])[$origem] ?? []);
    $salvo = json_decode(dre_cfg('campos_' . $origem), true);
    if (!$descobrir && is_array($salvo) && !empty($salvo['data'])) return array_merge($salvo, array_filter($fix, 'is_string'));
    require_once __DIR__ . '/ixc.php';
    $amostra = ixc()->listar($tab, 'id', '0', '>', 1, 'desc')[0] ?? null;
    if (!$amostra) throw new RuntimeException("O IXC não devolveu nenhum registro de $tab. Confira se o usuário do portal no IXC pode ver o financeiro.");
    $c = ['tabela' => $tab];
    foreach (DRE_CAMPOS_PROVAVEIS as $k => $nomes) {
        $c[$k] = '';
        foreach ($nomes as $n) if (array_key_exists($n, $amostra)) { $c[$k] = $n; break; }
    }
    if ($origem === 'P') {
        $c['quem'] = array_key_exists('id_fornecedor', $amostra) ? 'id_fornecedor' : $c['quem'];
        if (function_exists('rixc_campos') && ($cc = rixc_campos()['conta_contabil'] ?? '') !== '' && array_key_exists($cc, $amostra)) $c['conta'] = $cc;
    }
    $c = array_merge($c, array_filter($fix, 'is_string'));
    if ($c['data'] === '') throw new RuntimeException("Não achei em $tab o campo da data de pagamento. Rode no servidor  php server/bin/ixc.php campos $tab  e coloque no config.php: 'dre_campos' => ['$origem' => ['data' => 'NOME_DO_CAMPO']].");
    dre_cfg_gravar('campos_' . $origem, json_encode($c));
    return $c;
}

/** "2026-11-05 10:00:00" / "05/11/2026" -> "2026-11-05" ('' se vazio ou 0000) */
function dre_data(mixed $v): string
{
    $v = trim((string)$v);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m)) return $m[1] === '0000' ? '' : "$m[1]-$m[2]-$m[3]";
    if (preg_match('#^(\d{2})/(\d{2})/(\d{4})#', $v, $m)) return "$m[3]-$m[2]-$m[1]";
    return '';
}

/**
 * Puxa do IXC tudo o que foi recebido e pago no mês e troca o que estava guardado desse mês.
 * Devolve ['R' => [n, total], 'P' => [n, total]].
 */
function dre_puxar(string $mes, string $quem = ''): array
{
    if (!dre_mes_ok($mes)) throw new RuntimeException('Mês inválido.');
    if (destino() !== 'ixc') throw new RuntimeException('A DRE só funciona com o IXC.');
    require_once __DIR__ . '/ixc.php';
    @set_time_limit(600);
    $ini = $mes . '-01';
    $fim = (new DateTimeImmutable($ini))->modify('last day of this month')->format('Y-m-d');
    $antes = (new DateTimeImmutable($ini))->modify('-1 day')->format('Y-m-d');
    $out = [];
    $lotes = [];
    foreach (DRE_TABELAS as $o => $tab) {
        $c = dre_campos($o);
        $linhas = [];
        for ($pg = 1; $pg <= 80; $pg++) {
            $lista = ixc()->listar($tab, $c['data'], $antes, '>', 1000, 'asc', $pg, $c['data']);
            if (!$lista) break;
            $passou = false;
            foreach ($lista as $r) {
                $d = dre_data($r[$c['data']] ?? '');
                if ($d === '' || $d < $ini) continue;
                if ($d > $fim) { $passou = true; continue; }
                if (strtoupper((string)($r['status'] ?? '')) === 'C') continue; // cancelado
                $v = (float)($c['valor'] !== '' ? ($r[$c['valor']] ?? 0) : 0);
                if ($v <= 0) $v = (float)($r['valor'] ?? 0);
                if ($v <= 0) continue;
                $id = (string)($r['id'] ?? '');
                if ($id === '') continue;
                $conta = $c['conta'] !== '' ? trim((string)($r[$c['conta']] ?? '')) : '';
                $linhas[$id] = [$id, $conta === '0' ? '' : $conta, round($v, 2), $d, (string)($c['quem'] !== '' ? ($r[$c['quem']] ?? '') : ''),
                    mb_substr(trim((string)($c['doc'] !== '' ? ($r[$c['doc']] ?? '') : '')), 0, 120)];
            }
            if ($passou || count($lista) < 1000) break;
        }
        $lotes[$o] = $linhas;
        $out[$o] = [count($linhas), round(array_sum(array_column($linhas, 2)), 2)];
    }
    $pdo = db();
    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM dre_lanc WHERE mes = ?')->execute([$mes]);
    $ins = $pdo->prepare('INSERT INTO dre_lanc (mes, origem, ixc_id, conta, valor, data, quem, doc) VALUES (?,?,?,?,?,?,?,?)');
    foreach ($lotes as $o => $linhas) foreach ($linhas as [$id, $conta, $v, $d, $q, $doc]) $ins->execute([$mes, $o, $id, $conta, $v, $d, $q, $doc]);
    $pdo->prepare('INSERT INTO dre_meses (mes) VALUES (?) ON CONFLICT(mes) DO NOTHING')->execute([$mes]);
    $pdo->prepare('UPDATE dre_meses SET puxado_em = ?, puxado_por = ?, n_rec = ?, tot_rec = ?, n_pag = ?, tot_pag = ? WHERE mes = ?')
        ->execute([date('Y-m-d H:i'), $quem, $out['R'][0], $out['R'][1], $out['P'][0], $out['P'][1], $mes]);
    $pdo->commit();
    try { dre_nomes_completar(); } catch (Throwable) { /* nome é só para mostrar; sem nome aparece "Conta 328" */ }
    return $out;
}

/** Meses já puxados: mes => linha de dre_meses (mais novo primeiro) */
function dre_meses(): array
{
    $r = [];
    foreach (db()->query('SELECT * FROM dre_meses ORDER BY mes DESC') as $m) $r[$m['mes']] = $m;
    return $r;
}

/** código => linha */
function dre_mapa(): array
{
    static $m = null;
    if ($m === null) {
        $m = [];
        foreach (db()->query('SELECT codigo, linha FROM dre_contas') as $r) $m[$r['codigo']] = $r['linha'];
    }
    return $m;
}

/** Contas separadas por pessoa: código => [ID do fornecedor => linha] (conta sem ninguém ligado: []) */
function dre_divisao(): array
{
    static $m = null;
    if ($m === null) {
        $m = [];
        foreach (db()->query('SELECT codigo FROM dre_divididas') as $r) $m[$r['codigo']] = [];
        foreach (db()->query('SELECT codigo, quem, linha FROM dre_divide') as $r) if (isset($m[$r['codigo']])) $m[$r['codigo']][$r['quem']] = $r['linha'];
    }
    return $m;
}

/** Chave da conta na DRE: "P|6540"; conta separada por pessoa vira uma chave por linha ("P|6540@cus_sal"). */
function dre_chave(string $origem, string $conta, string $linha): string
{
    return $origem . '|' . $conta . (isset(dre_divisao()[$conta]) ? '@' . $linha : '');
}

/** Metas por faixa: chave => [nome, linhas, min ?float, max ?float] */
function dre_metas(): array
{
    $g = [];
    foreach (db()->query('SELECT k, min, max FROM dre_metas_faixa') as $r) $g[$r['k']] = $r;
    $out = [];
    foreach (DRE_METAS_REF as $k => [$nome, $linhas]) {
        $mi = $g[$k]['min'] ?? '';
        $ma = $g[$k]['max'] ?? '';
        $out[$k] = [$nome, $linhas, $mi === '' ? null : (float)$mi, $ma === '' ? null : (float)$ma];
    }
    return $out;
}

/**
 * Situação de cada meta no mês: [chave => ['nome', 'linhas', 'v' (R$), 'pct' (% da receita), 'min', 'max', 'st']]
 * st: ok (dentro da faixa), acima, abaixo, sem (sem faixa ou sem receita). Em despesa, acima é ruim; no EBITDA, abaixo é ruim.
 */
function dre_metas_status(string $mes): array
{
    $d = dre_mes($mes);
    $t = dre_totais($d['linhas']);
    $out = [];
    foreach (dre_metas() as $k => [$nome, $linhas, $mi, $ma]) {
        $v = $k === 'ebitda' ? $t['sub']['com'] : array_sum(array_map(fn($l) => $d['linhas'][$l] ?? 0, $linhas));
        $pct = $t['receita'] > 0.004 ? $v / $t['receita'] * 100 : null;
        $st = 'sem';
        if ($pct !== null && ($mi !== null || $ma !== null)) $st = $ma !== null && $pct > $ma ? 'acima' : ($mi !== null && $pct < $mi ? 'abaixo' : 'ok');
        $out[$k] = ['nome' => $nome, 'linhas' => $linhas, 'v' => $v, 'pct' => $pct, 'min' => $mi, 'max' => $ma, 'st' => $st, 'receita' => $t['receita']];
    }
    return $out;
}

/** Em que linha cai um lançamento. */
function dre_linha_de(string $origem, string $conta, string $quem = ''): string
{
    $div = dre_divisao();
    if (isset($div[$conta]) && ($l = $div[$conta][$quem] ?? '') !== '' && isset(DRE_LINHAS[$l])) return $l;
    $l = dre_mapa()[$conta] ?? '';
    if ($l !== '' && isset(DRE_LINHAS[$l])) return $l;
    return $origem === 'R' ? dre_linha_padrao_rec() : 'sem';
}

/**
 * Valor que o lançamento soma na linha: recebido em linha de receita e pago em linha de despesa somam;
 * o contrário (ex.: estorno pago ligado à receita) diminui a linha.
 */
function dre_sinal(string $origem, string $linha): int
{
    $rec = dre_grupo_linha($linha) === 'rec';
    return ($origem === 'R') === $rec || $linha === 'sem' ? 1 : -1;
}

/**
 * Números de um mês: ['tem' => bool, 'linhas' => [linha => valor], 'contas' => ["R|328" => [origem, conta, linha, valor, n]]]
 */
function dre_mes(string $mes): array
{
    static $cache = [];
    if (isset($cache[$mes])) return $cache[$mes];
    $tem = (bool)db()->query('SELECT 1 FROM dre_meses WHERE mes = ' . db()->quote($mes))->fetchColumn();
    $q = db()->prepare('SELECT origem, conta, quem, SUM(valor) AS v, COUNT(*) AS n FROM dre_lanc WHERE mes = ? GROUP BY origem, conta, quem');
    $q->execute([$mes]);
    $linhas = $contas = [];
    foreach ($q as $r) {
        $l = dre_linha_de($r['origem'], $r['conta'], (string)$r['quem']);
        $v = (float)$r['v'] * dre_sinal($r['origem'], $l);
        $linhas[$l] = ($linhas[$l] ?? 0) + $v;
        $k = dre_chave($r['origem'], $r['conta'], $l);
        $contas[$k] ??= [$r['origem'], $r['conta'], $l, 0.0, 0];
        $contas[$k][3] += $v;
        $contas[$k][4] += (int)$r['n'];
    }
    return $cache[$mes] = ['tem' => $tem, 'linhas' => $linhas, 'contas' => $contas];
}

/** Totais por grupo, subtotais e indicadores de um conjunto de linhas. */
function dre_totais(array $linhas): array
{
    $g = array_fill_keys(array_keys(DRE_GRUPOS), 0.0);
    $semV = 0.0;
    foreach ($linhas as $l => $v) {
        if ($l === 'sem') { $semV += $v; continue; }
        $g[dre_grupo_linha($l)] += $v;
    }
    $t = ['grupos' => $g, 'sem' => $semV, 'sub' => []];
    $acum = 0.0;
    foreach (DRE_GRUPOS as $k => [, $sinal]) {
        if ($k === 'out') break;
        $acum += $sinal * $g[$k];
        if (isset(DRE_SUBTOTAIS[$k])) $t['sub'][$k] = $acum;
    }
    $t['receita'] = $g['rec'];
    $t['lucro'] = $acum - $semV; // conta sem linha também saiu do caixa: entra no lucro até ser ligada
    $t['despesas'] = $g['ded'] + $g['cus'] + $g['adm'] + $g['com'] + $g['fin'] + $semV;
    $t['caixa'] = $t['lucro'] - $g['out'];
    return $t;
}

/** Meses usados pelo cenário (só os que já foram puxados). */
function dre_meses_cenario(string $mes, string $cen): array
{
    $n = ['ant' => 1, 'm3' => 3, 'm6' => 6, 'm12' => 12][$cen] ?? 0;
    $ms = [];
    if ($cen === 'ano') $ms = [mes_soma($mes, -12)];
    else for ($i = 1; $i <= $n; $i++) $ms[] = mes_soma($mes, -$i);
    return array_values(array_filter($ms, fn($m) => dre_mes($m)['tem']));
}

/**
 * Valor do cenário para uma linha ($chave = 'rec_mens') ou conta ($chave = 'P|328').
 * null = sem dados para comparar (mês ainda não puxado / linha sem meta).
 */
function dre_cmp(string $chave, string $mes, string $cen): ?float
{
    $conta = str_contains($chave, '|');
    if ($cen === 'meta') {
        // a meta é de um grupo de linhas: só dá para comparar a linha que é sozinha no grupo (vale o máximo da faixa)
        if ($conta) return null;
        foreach (dre_metas() as [, $linhas, , $ma]) if ($linhas === [$chave] && $ma !== null) return dre_totais(dre_mes($mes)['linhas'])['receita'] * $ma / 100;
        return null;
    }
    $ms = dre_meses_cenario($mes, $cen);
    if (!$ms) return null;
    $s = 0.0;
    foreach ($ms as $m) {
        $d = dre_mes($m);
        $s += $conta ? ($d['contas'][$chave][3] ?? 0) : ($d['linhas'][$chave] ?? 0);
    }
    return $s / count($ms);
}

/** Totais (receita, lucro...) do cenário, para os cartões de cima. */
function dre_cmp_totais(string $mes, string $cen): ?array
{
    if ($cen === 'meta') return null; // as metas aparecem no quadro "Metas de referência"
    $ms = dre_meses_cenario($mes, $cen);
    if (!$ms) return null;
    $soma = [];
    foreach ($ms as $m) foreach (dre_mes($m)['linhas'] as $k => $v) $soma[$k] = ($soma[$k] ?? 0) + $v / count($ms);
    return dre_totais($soma);
}

/**
 * Despesas acima do limite contra o cenário, da que mais passou em reais para a que menos passou.
 * Por conta do IXC; no cenário "meta", por linha da DRE (a meta é da linha).
 */
function dre_altas(string $mes, string $cen, float $lim): array
{
    $d = dre_mes($mes);
    $out = [];
    if ($cen === 'meta') {
        foreach (dre_metas_status($mes) as $k => $m) {
            if ($k === 'ebitda' || $m['st'] !== 'acima') continue;
            $out[] = ['nome' => $m['nome'] . ' (faixa ' . dre_faixa_txt($m['min'], $m['max']) . ', está em ' . number_format($m['pct'], 1, ',', '.') . '%)', 'linha' => $m['linhas'][0], 'conta' => '', 'v' => $m['v'], 'c' => $m['receita'] * $m['max'] / 100];
        }
    } else {
        foreach ($d['contas'] as $k => [$o, $conta, $l, $v]) {
            if ($o !== 'P' || in_array(dre_grupo_linha($l), ['rec', 'out'], true) || $v <= 0) continue;
            $c = dre_cmp($k, $mes, $cen);
            if ($c === null) continue;
            if ($c <= 0 || ($v - $c) / $c * 100 > $lim) $out[] = ['nome' => dre_nome_conta($k), 'linha' => $l, 'conta' => $k, 'v' => $v, 'c' => $c];
        }
    }
    usort($out, fn($a, $b) => ($b['v'] - $b['c']) <=> ($a['v'] - $a['c']));
    return $out;
}

function dre_arquivo_plano(): string
{
    return dirname((string)config()['banco']) . '/ixc-plano-contas.json';
}

/** Plano de contas lido do IXC: código => nome. */
function dre_plano(): array
{
    return dre_plano_json()['contas'] ?? [];
}

/** O arquivo do plano lido (com cache enquanto o arquivo não muda). */
function dre_plano_json(): array
{
    static $cache = [-1, []];
    $f = dre_arquivo_plano();
    clearstatcache(true, $f);
    $mt = is_file($f) ? (int)filemtime($f) . ':' . (int)filesize($f) : '0';
    if ($cache[0] !== $mt) {
        $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        $cache = [$mt, is_array($j) ? $j : []];
    }
    return $cache[1];
}

function dre_plano_em(): string
{
    $f = dre_arquivo_plano();
    $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    return (string)($j['em'] ?? '');
}

/** "328 Salários ADM" (ou "Conta 328" sem nome; "Sem conta no IXC" vazio) */
function dre_nome_conta(string $chaveOuCodigo): string
{
    $cod = str_contains($chaveOuCodigo, '|') ? explode('|', $chaveOuCodigo, 2)[1] : $chaveOuCodigo;
    $parte = '';
    if (str_contains($cod, '@')) {
        [$cod, $lp] = explode('@', $cod, 2);
        $parte = ' (parte: ' . dre_nome_linha($lp) . ')';
    }
    if ($cod === '') return 'Sem conta contábil no IXC';
    $n = dre_plano()[$cod] ?? '';
    return ($n !== '' ? "$cod $n" : "Conta $cod (sem nome)") . $parte;
}

/**
 * Procura no IXC, uma por uma, o nome das contas que já apareceram nos lançamentos e ainda estão sem nome
 * (sem filtrar o tipo da conta) e guarda junto do plano. Devolve quantos nomes achou.
 */
function dre_nomes_completar(int $max = 300): int
{
    $f = dre_arquivo_plano();
    $j = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    $contas = is_array($j['contas'] ?? null) ? $j['contas'] : [];
    $faltam = [];
    foreach (db()->query("SELECT DISTINCT conta FROM dre_lanc WHERE conta <> ''") as $r) if (($contas[$r['conta']] ?? '') === '') $faltam[] = (string)$r['conta'];
    foreach (dre_mapa() as $cod => $l) if (($contas[$cod] ?? '') === '') $faltam[] = (string)$cod;
    $faltam = array_slice(array_values(array_unique($faltam)), 0, $max);
    if (!$faltam) return 0;
    // 1) nomes que a tela "Contas a pagar no IXC" já leu ("328 Despesas Salários...")
    require_once __DIR__ . '/recibos_ixc.php';
    $rx = rixc_despesas_ixc();
    foreach ($rx['contas'] ?? [] as $c) {
        $nome = trim(preg_replace('/^' . preg_quote((string)$c['id'], '/') . '\s+/', '', (string)$c['nome']) ?? '');
        if ($nome !== '' && in_array((string)$c['id'], $faltam, true)) $contas[(string)$c['id']] = $nome;
    }
    // 2) o resto, direto no IXC pelo código
    require_once __DIR__ . '/ixc.php';
    $tabs = array_values(array_unique(array_filter(array_merge([dre_cfg('tabela_analitica'), $j['tabela'] ?? '', $rx['tabela'] ?? '', rixc_campos()['tabela_contabil'] ?? ''], DRE_TABS_ANALITICA))));
    $achou = 0;
    $tabOk = '';
    foreach ($faltam as $cod) {
        if (($contas[$cod] ?? '') !== '') { $achou++; continue; }
        foreach ($tabOk !== '' ? [$tabOk] : $tabs as $t) {
            try { $r = ixc()->um($t, 'id', $cod); } catch (Throwable) { $r = null; }
            if (!$r) continue;
            if (($nR = dre_nome_de($r)) !== '') { $contas[$cod] = mb_substr($nR, 0, 80); $achou++; $tabOk = $t; break; }
        }
    }
    ksort($contas, SORT_NATURAL);
    $j['em'] ??= date('d/m/Y H:i');
    if (($j['tabela'] ?? '') === '') $j['tabela'] = $tabOk;
    $j['contas'] = $contas;
    file_put_contents($f, json_encode($j, JSON_UNESCAPED_UNICODE));
    return $achou;
}

/** Tabelas do IXC onde podem estar as contas contábeis analíticas e as sintéticas (o nome muda de versão para versão). */
const DRE_TABS_ANALITICA = ['contabil_conta_analitica', 'conta_contabil_analitica', 'contabil_analitica', 'contabil_contas_analiticas', 'contas_contabeis_analiticas', 'plano_contas_analitica', 'contabil_plano_contas', 'contabil_conta', 'conta_contabil', 'contas_contabeis', 'planejamento_analitico', 'fn_planejamento_analitico', 'planejamento', 'fn_planejamento', 'plano_contas'];
const DRE_TABS_SINTETICA = ['contabil_conta_sintetica', 'conta_contabil_sintetica', 'contabil_sintetica', 'contabil_contas_sinteticas', 'contas_contabeis_sinteticas', 'plano_contas_sintetica', 'planejamento_sintetico', 'fn_planejamento_sintetico', 'planejamento', 'fn_planejamento', 'plano_contas'];

/** Nome de uma conta no registro do IXC: o primeiro campo de texto com cara de nome. */
function dre_nome_de(array $r): string
{
    $pref = ['descricao', 'planejamento', 'conta', 'nome', 'titulo', 'conta_contabil', 'conta_contabil_analitica', 'conta_contabil_sintetica', 'conta_analitica', 'conta_sintetica', 'descricao_conta', 'nome_conta'];
    $ok = fn($v) => is_string($v) && trim($v) !== '' && !preg_match('/^[\d.,\-\/: ]+$/', $v) && mb_strlen(trim($v)) > 2;
    foreach ($pref as $c) if (isset($r[$c]) && $ok($r[$c])) return trim($r[$c]);
    foreach ($r as $k => $v) {
        if (preg_match('/^(id|tipo|subtipo|status|ativo|regime|data|ultima|classifica|dominio|natureza|cod)/i', (string)$k) || preg_match('/_dominio$|^conta_dominio$/', (string)$k)) continue;
        if ($ok($v) && preg_match('/descri|nome|conta|planej|titulo/i', (string)$k)) return trim($v);
    }
    return '';
}

/** Lê uma tabela inteira do IXC: [registros por id, erro ou ''] */
function dre_ler_tabela(string $t): array
{
    try {
        $rs = ixc()->listar($t, 'id', '0', '>', 20000, 'asc');
    } catch (Throwable $e) {
        return [[], mb_substr($e->getMessage(), 0, 140)];
    }
    $out = [];
    foreach ($rs as $r) if (isset($r['id'])) $out[(string)$r['id']] = $r;
    return [$out, ''];
}

/** "campo=valor; campo=valor" de um registro, curto, para mostrar na tela o que o IXC mandou. */
function dre_registro_txt(array $r): string
{
    $t = [];
    foreach ($r as $k => $v) if (is_scalar($v) && (string)$v !== '') $t[] = $k . '=' . mb_substr((string)$v, 0, 40);
    return mb_substr(implode('; ', $t), 0, 600);
}

/**
 * Lê o plano de contas do IXC. Só leitura.
 * 1) Conta contábil analítica: das tabelas prováveis, fica a que tem mais códigos dos que aparecem nos lançamentos.
 * 2) Conta contábil sintética (o grupo) de cada analítica e o nível superior dela, para mostrar
 *    "Despesas Operacionais > Despesas Água e Energia" e sugerir a linha da DRE.
 * Guarda o que cada tabela respondeu (para conferir na tela). Devolve quantas contas achou.
 */
function dre_plano_buscar(): int
{
    require_once __DIR__ . '/ixc.php';
    require_once __DIR__ . '/recibos_ixc.php';
    $usados = array_map('strval', array_column(db()->query("SELECT DISTINCT conta FROM dre_lanc WHERE conta <> ''")->fetchAll(), 'conta'));
    $usados = array_merge($usados, array_map('strval', array_keys(dre_mapa())));
    $usados = array_values(array_unique($usados));
    $fixa = dre_cfg('tabela_analitica');
    $tabs = $fixa !== '' ? [$fixa] : array_values(array_unique(array_filter(array_merge([rixc_campos()['tabela_contabil'] ?? '', rixc_despesas_ixc()['tabela'] ?? ''], DRE_TABS_ANALITICA))));
    $diag = [];
    $melhor = ['', [], -1];
    foreach ($tabs as $t) {
        [$rs, $erro] = dre_ler_tabela($t);
        if ($erro !== '' || !$rs) { $diag[] = [$t, $erro !== '' ? 'não respondeu: ' . $erro : 'vazia']; continue; }
        $comNome = 0;
        foreach (array_slice($rs, 0, 50, true) as $r) if (dre_nome_de($r) !== '') $comNome++;
        $hits = 0;
        foreach ($usados as $u) if (isset($rs[$u])) $hits++;
        $diag[] = [$t, count($rs) . ' registro(s), ' . $hits . ' de ' . count($usados) . ' código(s) dos lançamentos' . ($comNome ? '' : ', sem campo de nome')];
        $pontos = $comNome ? $hits * 10 + 1 : 0;
        if ($pontos > $melhor[2]) $melhor = [$t, $rs, $pontos];
        if ($usados && $hits === count($usados) && $comNome) break; // achou todas
    }
    [$tab, $rs] = $melhor;
    $contas = [];
    foreach ($rs as $id => $r) {
        $nome = dre_nome_de($r);
        if ($nome === '') continue;
        $usado = in_array((string)$id, $usados, true);
        // a lista do IXC pode ter a conta de cada cliente (tipo A) e fornecedor (tipo P): só entra se foi usada
        if (!$usado && ((isset($r['tipo']) && in_array(up((string)$r['tipo']), ['A', 'P'], true)) || preg_match('/\((cliente|fornecedor)\)\s*$/i', $nome))) continue;
        $contas[(string)$id] = mb_substr($nome, 0, 80);
    }
    ksort($contas, SORT_NATURAL);
    $exemplo = '';
    foreach ($usados as $u) if (isset($rs[$u])) { $exemplo = "$tab, conta $u: " . dre_registro_txt($rs[$u]); break; }
    [$grupos, $diagS] = $rs ? dre_sinteticas($rs, $usados, $tab) : [[], []];
    file_put_contents(dre_arquivo_plano(), json_encode(['em' => date('d/m/Y H:i'), 'tabela' => $tab, 'contas' => $contas, 'grupos' => $grupos,
        'diag' => array_merge($diag, $diagS), 'exemplo' => $exemplo], JSON_UNESCAPED_UNICODE));
    dre_nomes_completar(1000); // as contas usadas que a lista deixou de fora vêm uma por uma
    $n = count(dre_plano());
    if (!$n) throw new RuntimeException('Não consegui ler o plano de contas do IXC. Veja embaixo do botão o que cada tabela do IXC respondeu e mande um print.');
    return $n;
}

/**
 * Grupo de cada conta analítica: o campo que aponta para a conta sintética (ex.: id_conta_sintetica) e, na tabela das
 * sintéticas, o nível superior. Devolve [[código => "Despesas Operacionais > Despesas Água e Energia (4.2.01.018)"], diagnóstico].
 */
function dre_sinteticas(array $analiticas, array $usados, string $tabA = ''): array
{
    $diag = [];
    // campo da analítica que aponta para a sintética: o que tem "sintetic" no nome, ou o que mais parece um id de outra tabela
    $campo = '';
    $amostra = reset($analiticas) ?: [];
    foreach ($amostra as $k => $v) if (preg_match('/sintetic/i', (string)$k) && preg_match('/^id|_id$|^id_/i', (string)$k)) { $campo = (string)$k; break; }
    if ($campo === '') foreach ($amostra as $k => $v) if (preg_match('/sintetic|superior|pai|grupo/i', (string)$k)) { $campo = (string)$k; break; }
    if ($campo === '') {
        // sem campo da sintética: talvez a mesma tabela tenha o pai (planejamento com id_pai)
        $todos = [];
        foreach ($analiticas as $id => $r) if (($n = dre_nome_de($r)) !== '') $todos[(string)$id] = [$n, $r];
        $g = dre_grupos_de($todos);
        $diag[] = ['grupo', $g ? 'grupo achado dentro da própria tabela' : 'não achei o campo da conta sintética (campos: ' . implode(', ', array_keys($amostra)) . ')'];
        return [$g, $diag];
    }
    $ids = [];
    foreach ($analiticas as $r) if (($v = (string)($r[$campo] ?? '')) !== '' && $v !== '0') $ids[$v] = 1;
    $fixa = dre_cfg('tabela_sintetica');
    $melhor = ['', [], -1];
    // por último a própria tabela das analíticas (plano em que o grupo é outra linha da mesma tabela)
    foreach ($fixa !== '' ? [$fixa] : array_values(array_unique(array_merge(DRE_TABS_SINTETICA, [$tabA]))) as $t) {
        if ($t === '') continue;
        [$rs, $erro] = $t === $tabA ? [$analiticas, ''] : dre_ler_tabela($t);
        if ($erro !== '' || !$rs) { $diag[] = [$t, $erro !== '' ? 'não respondeu: ' . $erro : 'vazia']; continue; }
        $hits = count(array_intersect_key($ids, $rs));
        $diag[] = [$t, count($rs) . ' registro(s), ' . $hits . ' de ' . count($ids) . ' conta(s) sintética(s) usadas'];
        if ($hits > $melhor[2]) $melhor = [$t, $rs, $hits];
        if ($hits === count($ids)) break;
        if ($melhor[2] >= count($ids) / 2) break; // já achou uma boa; não testa a própria tabela
    }
    [$tabS, $sint] = $melhor;
    if (!$sint || $melhor[2] <= 0) { $diag[] = ['grupo', "campo $campo achado, mas nenhuma tabela de contas sintéticas respondeu"]; return [[], $diag]; }
    // campo da sintética que aponta para o nível superior (na mesma tabela)
    $sup = '';
    $pts = [];
    foreach ($sint as $id => $r) foreach ($r as $k => $v) {
        if ($k === 'id' || !is_scalar($v) || (string)$v === '' || (string)$v === '0' || (string)$v === (string)$id) continue;
        if (preg_match('/superior|pai|nivel|sintetic|grupo/i', (string)$k) && isset($sint[(string)$v])) $pts[$k] = ($pts[$k] ?? 0) + 1;
    }
    if ($pts) { arsort($pts); $sup = (string)array_key_first($pts); }
    $out = [];
    foreach ($analiticas as $id => $r) {
        $p = (string)($r[$campo] ?? '');
        if (!isset($sint[$p])) continue;
        $nomes = [];
        $clas = trim((string)($sint[$p]['classificacao'] ?? ''));
        for ($i = 0; $i < 5 && $p !== '' && isset($sint[$p]); $i++) {
            $n = dre_nome_de($sint[$p]);
            if ($n !== '') array_unshift($nomes, $n);
            $p = $sup !== '' ? (string)($sint[$p][$sup] ?? '') : '';
        }
        if ($nomes) $out[(string)$id] = mb_substr(implode(' > ', $nomes) . ($clas !== '' ? " ($clas)" : ''), 0, 160);
    }
    $exS = '';
    foreach ($usados as $u) if (isset($analiticas[$u]) && isset($sint[(string)($analiticas[$u][$campo] ?? '')])) { $exS = dre_registro_txt($sint[(string)$analiticas[$u][$campo]]); break; }
    $diag[] = ['grupo', "conta sintética pelo campo $campo na tabela $tabS" . ($sup !== '' ? ", nível superior pelo campo $sup" : '') . ': ' . count($out) . ' conta(s) com grupo' . ($exS !== '' ? ". Exemplo: $exS" : '')];
    return [$out, $diag];
}

/** Grava as linhas das contas: [código => linha ('' apaga)] e a linha padrão das contas a receber. Devolve quantas mudaram. */
function dre_contas_salvar(array $linhas, string $recPadrao): int
{
    $n = 0;
    $del = db()->prepare('DELETE FROM dre_contas WHERE codigo = ?');
    $ins = db()->prepare('INSERT OR REPLACE INTO dre_contas (codigo, linha) VALUES (?, ?)');
    $atual = dre_mapa();
    foreach ($linhas as $cod => $l) {
        $cod = preg_replace('/\D/', '', (string)$cod) ?? '';
        $l = (string)$l;
        if ($cod === '' || ($atual[$cod] ?? '') === $l) continue;
        if ($l === '') $del->execute([$cod]);
        elseif (isset(DRE_LINHAS[$l])) $ins->execute([$cod, $l]);
        else continue;
        $n++;
    }
    if (isset(DRE_LINHAS[$recPadrao]) && dre_grupo_linha($recPadrao) === 'rec') dre_cfg_gravar('rec_padrao', $recPadrao);
    return $n;
}

/** Metas por faixa: $min/$max = [chave => "6,5"] (vazio = sem). Devolve quantas ficaram com faixa. */
function dre_metas_salvar(array $min, array $max): int
{
    $num = function (mixed $v): string {
        $v = str_replace(',', '.', preg_replace('/[^\d,.]/', '', (string)$v) ?? '');
        return $v !== '' && is_numeric($v) ? (string)round((float)$v, 2) : '';
    };
    $up = db()->prepare('INSERT OR REPLACE INTO dre_metas_faixa (k, min, max) VALUES (?, ?, ?)');
    $n = 0;
    foreach (DRE_METAS_REF as $k => $_) {
        $mi = $num($min[$k] ?? '');
        $ma = $num($max[$k] ?? '');
        if ($mi !== '' && $ma !== '' && (float)$mi > (float)$ma) [$mi, $ma] = [$ma, $mi];
        $up->execute([$k, $mi, $ma]);
        if ($mi !== '' || $ma !== '') $n++;
    }
    return $n;
}

/** Guarda os totais do relatório do IXC e (se $marcar) marca o mês como conferido. */
function dre_conferir(string $mes, string $ixcRec, string $ixcPag, string $obs, string $quem, bool $marcar): void
{
    $m = dre_meses()[$mes] ?? throw new RuntimeException('Puxe o mês do IXC antes de conferir.');
    $obs = mb_substr(trim($obs), 0, 300);
    db()->prepare('UPDATE dre_meses SET ixc_rec = ?, ixc_pag = ?, obs = ? WHERE mes = ?')->execute([dinheiro($ixcRec), dinheiro($ixcPag), $obs, $mes]);
    if ($marcar) db()->prepare('UPDATE dre_meses SET conferido_por = ?, conferido_em = ?, conf_rec = ?, conf_pag = ? WHERE mes = ?')
        ->execute([$quem, date('Y-m-d H:i'), $m['tot_rec'], $m['tot_pag'], $mes]);
}

function dre_desconferir(string $mes): void
{
    db()->prepare("UPDATE dre_meses SET conferido_por = '', conferido_em = '' WHERE mes = ?")->execute([$mes]);
}

/** O mês conferido mudou depois (puxou de novo e os totais não são mais os mesmos)? */
function dre_mudou_depois(array $m): bool
{
    return $m['conferido_em'] !== '' && (abs((float)$m['tot_rec'] - (float)$m['conf_rec']) > 0.009 || abs((float)$m['tot_pag'] - (float)$m['conf_pag']) > 0.009);
}

/** Lançamentos de uma linha (e, se vier, só de uma conta "P|328"). */
function dre_lancamentos(string $mes, string $linha, string $chave = '', int $limite = 500): array
{
    $q = db()->prepare('SELECT * FROM dre_lanc WHERE mes = ? ORDER BY valor DESC');
    $q->execute([$mes]);
    $out = [];
    foreach ($q as $r) {
        $l = dre_linha_de($r['origem'], $r['conta'], (string)$r['quem']);
        if ($l !== $linha) continue;
        if ($chave !== '' && dre_chave($r['origem'], $r['conta'], $l) !== $chave) continue;
        $out[] = $r;
        if (count($out) >= $limite) break;
    }
    return $out;
}

/** Nome do fornecedor (lista guardada pela tela Contas a pagar no IXC) ou "#id". */
function dre_quem(string $origem, string $id): string
{
    static $f = null;
    if ($id === '' || $id === '0') return '';
    if ($origem === 'R') return 'Cliente #' . $id;
    if ($f === null) {
        $f = [];
        if (function_exists('rixc_despesas_ixc')) foreach (rixc_despesas_ixc()['forns'] ?? [] as $o) $f[$o['id']] = $o['nome'];
    }
    return $f[$id] ?? 'Fornecedor #' . $id;
}

/** CSV do mês para abrir no Excel (separado por ; e com vírgula decimal). */
function dre_csv(string $mes): string
{
    $q = db()->prepare('SELECT * FROM dre_lanc WHERE mes = ? ORDER BY origem DESC, conta, data');
    $q->execute([$mes]);
    $o = fopen('php://temp', 'w+');
    fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, ['Tipo', 'ID no IXC', 'Data do pagamento', 'Conta contábil', 'Linha da DRE', 'Cliente / fornecedor', 'Documento', 'Valor'], ';');
    foreach ($q as $r) {
        $l = dre_linha_de($r['origem'], $r['conta'], (string)$r['quem']);
        fputcsv($o, [$r['origem'] === 'R' ? 'Recebido' : 'Pago', $r['ixc_id'], date('d/m/Y', strtotime($r['data'])), dre_nome_conta($r['conta']), dre_nome_linha($l),
            dre_quem($r['origem'], $r['quem']), $r['doc'], number_format((float)$r['valor'], 2, ',', '')], ';');
    }
    rewind($o);
    return (string)stream_get_contents($o);
}

/** Contas que já apareceram nos lançamentos puxados (com total dos últimos meses), para ligar na tela. */
function dre_contas_usadas(): array
{
    $out = [];
    foreach (db()->query("SELECT origem, conta, SUM(valor) AS v, COUNT(*) AS n, MAX(mes) AS ult FROM dre_lanc GROUP BY origem, conta ORDER BY origem DESC, v DESC") as $r) {
        $out[] = $r;
    }
    return $out;
}

/** "+12,5%" */
function dre_pct(float $v): string
{
    return ($v > 0 ? '+' : ($v < 0 ? '−' : '')) . number_format(abs($v), 1, ',', '.') . '%';
}

/** R$ com sinal de menos bonito */
function dre_rs(float $v): string
{
    return ($v < -0.004 ? '−' : '') . rh_rs(abs($v));
}

/** Texto com os campos do IXC que a DRE está lendo (para conferir na tela). */
function dre_campos_usados(): string
{
    $t = [];
    foreach (DRE_TABELAS as $o => $tab) {
        $c = json_decode(dre_cfg('campos_' . $o), true);
        if (!is_array($c)) continue;
        $t[] = "$tab (data do pagamento: {$c['data']}, valor: " . ($c['valor'] ?: 'valor') . ', conta: ' . ($c['conta'] ?: 'nenhuma') . ')';
    }
    return implode('; ', $t);
}

/** Exemplos do que caiu numa conta (os maiores lançamentos): "FORNECEDOR X · NF 123", para saber o que ela é. */
function dre_exemplos(string $origem, string $conta, int $n = 3): array
{
    $q = db()->prepare('SELECT quem, doc, valor FROM dre_lanc WHERE origem = ? AND conta = ? ORDER BY mes DESC, valor DESC LIMIT 40');
    $q->execute([$origem, $conta]);
    $out = [];
    foreach ($q as $r) {
        $t = trim(dre_quem($origem, (string)$r['quem']) . ($r['doc'] !== '' ? ' · ' . mb_substr((string)$r['doc'], 0, 50) : ''));
        if ($t === '' || isset($out[$t])) continue;
        $out[$t] = $t . ' (' . rh_rs((float)$r['valor']) . ')';
        if (count($out) >= $n) break;
    }
    return array_values($out);
}

/** "6% a 15%", "até 5%", "a partir de 30%" */
function dre_faixa_txt(?float $mi, ?float $ma): string
{
    $f = fn(float $v) => rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',') . '%';
    if ($mi !== null && $ma !== null) return $f($mi) . ' a ' . $f($ma);
    if ($ma !== null) return 'até ' . $f($ma);
    if ($mi !== null) return 'a partir de ' . $f($mi);
    return 'sem meta';
}

/** Palavras do nome da conta (e do grupo dela no IXC) => linha sugerida. A primeira regra que bater vale. */
const DRE_SUGESTOES = [
    ['P', '/dividend|distribuic\w* de lucro|lucros? distribu/', 'out_soc'],
    ['P', '/pro.?labore/', 'adm_prolab'],
    ['P', '/emprestim|financiament|consorcio|parcelamento bancar/', 'out_emp'],
    ['P', '/transferencia/', 'out_transf'],
    ['P', '/\bonus?\b|roteador|equipamento|imobilizad|\bobras?\b|investiment|\bolt\b|switch|servidor/', 'out_inv'],
    ['P', '/\bdas\b|simples nacional|impost|icms|\biss\b|\bpis\b|cofins|irpj|csll|tribut|fust|funttel|anatel|fistel/', 'ded_imp'],
    ['P', '/\blink|transito|banda|dedicado|operadora|backbone|\bip\b/', 'cus_link'],
    ['P', '/combust|gasolina|diesel|etanol|veicul|frota|pneu|oficina|ipva|licenciament|mecanic|pedagio/', 'cus_veic'],
    ['P', '/poste|compartilhament/', 'cus_poste'],
    ['P', '/energia|eletric|\bluz\b|\bagua\b|telefon|celular/', 'adm_ener'],
    ['P', '/fibra|\bcabos?\b|conector|material|ferrament|emenda|\bcto\b|splitter|drop/', 'cus_mat'],
    ['P', '/terceir|empreit|servicos? de rede|prestador/', 'cus_terc'],
    ['P', '/comiss\w*.*(instal|recolh|tecnic)/', 'cus_com'],
    ['P', '/comiss/', 'com_com'],
    ['P', '/marketing|publicidad|propaganda|anuncio|impulsion|brinde|patrocin/', 'com_mkt'],
    ['P', '/(salario|ordenado|folha).*(operac|tecnic|campo)|(operac|tecnic|campo).*(salario|ordenado|folha)/', 'cus_sal'],
    ['P', '/salario|ordenado|folha de pag/', 'adm_sal'],
    ['P', '/\binss\b|fgts|ferias|13|decimo|\bvale\b|beneficio|plano de saude|encargo|rescis|aliment|transporte/', 'adm_enc'],
    ['P', '/aluguel|locacao/', 'adm_alug'],
    ['P', '/sistema|software|licenca|\bixc\b|hospedagem|dominio|nuvem|assinatura/', 'adm_sis'],
    ['P', '/contab|juridic|advoga|honorario/', 'adm_cont'],
    ['P', '/juro|multa|tarifa|banc|\biof\b|cartorio/', 'fin_jur'],
    ['P', '/manutenc/', 'cus_out'],
    // só pelo grupo (conta sintética / nível superior), quando o nome não disse nada
    ['P', '/financeir/', 'fin_jur', 'geral'],
    ['P', '/comercia|vendas/', 'com_mkt', 'geral'],
    ['P', '/custo|rede|operacao|tecnic/', 'cus_out', 'geral'],
    ['P', '/administrativ|operacionais|gerais|despesas/', 'adm_out', 'geral'],
    ['R', '/instalac|ativac|habilitac/', 'rec_inst'],
    ['R', '/mensalidad|plano|assinatura|comunicac|\bscm\b|internet|servico/', 'rec_mens'],
    ['R', '/juro|multa|venda|equipamento|outras/', 'rec_out'],
];

/** Linha sugerida para uma conta pelo nome dela (e do grupo no IXC, quando houver). '' = sem palpite. */
function dre_sugerir_linha(string $origem, string $codigo): string
{
    require_once __DIR__ . '/ixc.php'; // sem_acento()
    $nome = mb_strtolower(sem_acento(dre_plano()[$codigo] ?? ''));
    $grupo = mb_strtolower(sem_acento(dre_plano_grupos()[$codigo] ?? ''));
    // primeiro só o nome da conta; depois o grupo (mais genérico) de baixo para cima
    $partes = array_reverse(array_map('trim', explode('>', preg_replace('/\([\d.]+\)\s*$/', '', $grupo) ?? '')));
    foreach ([false, true] as $geral) foreach (array_merge([$nome], $partes) as $txt) {
        if (trim($txt) === '') continue;
        foreach (DRE_SUGESTOES as $r) if ($r[0] === $origem && isset($r[3]) === $geral && preg_match($r[1], $txt)) return $r[2];
    }
    return '';
}

/** Nome do grupo (conta-pai) de cada conta, quando o IXC devolve: código => nome do grupo. */
function dre_plano_grupos(): array
{
    $g = dre_plano_json()['grupos'] ?? [];
    return is_array($g) ? $g : [];
}

/**
 * Grupo (conta-pai) de cada conta: procura no registro um campo que aponte para outra conta da lista
 * (ex.: id_pai, id_superior, id_planejamento_sintetico) e monta "AVÔ > PAI". Sem campo assim, devolve [].
 */
function dre_grupos_de(array $todos): array
{
    if (!$todos) return [];
    $pontos = [];
    foreach ($todos as $id => [, $r]) foreach ($r as $k => $v) {
        if ($k === 'id' || !is_scalar($v) || (string)$v === '' || (string)$v === '0' || (string)$v === (string)$id) continue;
        if (!preg_match('/pai|superior|sintetic|grupo|nivel|planejamento|conta/i', (string)$k)) continue;
        if (isset($todos[(string)$v])) $pontos[$k] = ($pontos[$k] ?? 0) + 1;
    }
    if (!$pontos) return [];
    arsort($pontos);
    $campo = (string)array_key_first($pontos);
    if ($pontos[$campo] < max(3, count($todos) / 20)) return [];
    $out = [];
    foreach ($todos as $id => [, $r]) {
        $nomes = [];
        $p = (string)($r[$campo] ?? '');
        for ($i = 0; $i < 4 && $p !== '' && isset($todos[$p]); $i++) {
            array_unshift($nomes, $todos[$p][0]);
            $p = (string)($todos[$p][1][$campo] ?? '');
        }
        if ($nomes) $out[(string)$id] = mb_substr(implode(' > ', $nomes), 0, 120);
    }
    return $out;
}

/**
 * Pessoas (fornecedores do IXC) que receberam numa conta, com total e a linha de cada uma:
 * [quem => ['nome', 'v', 'n', 'linha' (ligada), 'palpite' => [linha, motivo]]], do maior para o menor.
 */
function dre_divisao_pessoas(string $conta): array
{
    $q = db()->prepare("SELECT quem, SUM(valor) AS v, COUNT(*) AS n, MAX(mes) AS ult FROM dre_lanc WHERE origem = 'P' AND conta = ? GROUP BY quem ORDER BY v DESC");
    $q->execute([$conta]);
    $lig = dre_divisao()[$conta] ?? [];
    $out = [];
    foreach ($q as $r) {
        $quem = (string)$r['quem'];
        $nome = dre_quem('P', $quem);
        $out[$quem] = ['nome' => $nome, 'v' => (float)$r['v'], 'n' => (int)$r['n'], 'ult' => $r['ult'], 'linha' => $lig[$quem] ?? '', 'palpite' => dre_palpite_pessoa($nome)];
    }
    return $out;
}

/**
 * Palpite de técnico ou escritório pelo que o portal já sabe da pessoa: [linha, motivo] ou ['', ''].
 * Ordem: conta de salário escolhida nos Recibos, técnico de instalação/recolhimento, função no RH, quem agenda/vende.
 */
function dre_palpite_pessoa(string $nome): array
{
    static $ctx = null;
    require_once __DIR__ . '/recibos.php';
    if ($ctx === null) {
        $ctx = ['desp' => [], 'tec' => [], 'func' => [], 'esc' => []];
        $lista = fn(string $sql) => array_column(db()->query($sql)->fetchAll(), 'nome');
        try {
            require_once __DIR__ . '/recibos_ixc.php';
            $cfgR = rixc_config();
            foreach (rixc_desp_pessoas() as $ch => $d) {
                $cod = (string)($cfgR['despesas'][$d]['conta'] ?? '');
                $l = $cod !== '' ? (dre_mapa()[$cod] ?? '') : '';
                if ($l !== '') $ctx['desp'][$ch] = [$l, 'conta de salário dele nos Recibos (' . $cod . ')'];
            }
        } catch (Throwable) {}
        foreach (['inst_tecnicos' => 'técnico de instalação', 'rec_tecnicos' => 'recolhimento'] as $t => $txt) {
            try { foreach ($lista("SELECT nome FROM $t") as $n) $ctx['tec'][recibo_chave($n)] = $txt; } catch (Throwable) {}
        }
        foreach (['inst_agendadores' => 'agenda instalação', 'vendedores' => 'vendedor'] as $t => $txt) {
            try { foreach ($lista("SELECT nome FROM $t") as $n) $ctx['esc'][recibo_chave($n)] = $txt; } catch (Throwable) {}
        }
        try { foreach (db()->query('SELECT nome, funcao FROM rh_funcionarios') as $r) $ctx['func'][recibo_chave((string)$r['nome'])] = (string)$r['funcao']; } catch (Throwable) {}
    }
    $ch = recibo_chave($nome);
    if ($ch === '' || str_starts_with($nome, 'Fornecedor #')) return ['', ''];
    if (isset($ctx['desp'][$ch])) return $ctx['desp'][$ch];
    if (isset($ctx['tec'][$ch])) return ['cus_sal', 'cadastrado como ' . $ctx['tec'][$ch]];
    $f = mb_strtolower(sem_acento($ctx['func'][$ch] ?? ''));
    if ($f !== '') {
        if (preg_match('/tecn|instal|campo|rede|fibra|emend|ajudante|motorista|recolh|suporte externo/', $f)) return ['cus_sal', 'função no RH: ' . $ctx['func'][$ch]];
        if (preg_match('/adm|escrit|financ|atend|recep|vend|comerc|gerent|auxiliar adm|cobranc|rh|contab|suporte/', $f)) return ['adm_sal', 'função no RH: ' . $ctx['func'][$ch]];
    }
    if (isset($ctx['esc'][$ch])) return ['adm_sal', 'cadastrado como ' . $ctx['esc'][$ch]];
    return ['', ''];
}

/** Liga (ou desliga) a separação por pessoa de uma conta e grava a linha de cada pessoa. Devolve quantas pessoas ficaram ligadas. */
function dre_divisao_salvar(string $conta, bool $ligar, array $linhas): int
{
    $conta = preg_replace('/\D/', '', $conta) ?? '';
    if ($conta === '') throw new RuntimeException('Conta inválida.');
    $pdo = db();
    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM dre_divide WHERE codigo = ?')->execute([$conta]);
    if (!$ligar) {
        $pdo->prepare('DELETE FROM dre_divididas WHERE codigo = ?')->execute([$conta]);
        $pdo->commit();
        return 0;
    }
    $pdo->prepare('INSERT OR IGNORE INTO dre_divididas (codigo) VALUES (?)')->execute([$conta]);
    $ins = $pdo->prepare('INSERT INTO dre_divide (codigo, quem, linha) VALUES (?, ?, ?)');
    $n = 0;
    foreach ($linhas as $quem => $l) {
        $l = (string)$l;
        if ($l === '' || !isset(DRE_LINHAS[$l])) continue;
        $ins->execute([$conta, (string)$quem, $l]);
        $n++;
    }
    $pdo->commit();
    return $n;
}
