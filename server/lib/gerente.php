<?php
/**
 * Índice do Gerente de Operações (pedido do ALEX, 2026-12-05): uma nota de 0 a 100 por mês que junta os setores que o
 * gerente cuida (instalações, suporte interno, agendamentos e estoque) e diz quanto do bônus ele recebe.
 *
 * De onde vem cada número (nada é digitado; o IXC é só leitura):
 * - Instalações: as vendas feitas no portal no mês (venda nova e 2º ponto). Para cada uma o sistema procura no IXC a O.S
 *   de instalação do cliente (assuntos marcados como "Instalação", ex.: 11 e 31), quantos dias levou da venda até a O.S
 *   concluída e, para as instaladas no mês anterior (cujos dias de observação acabam neste mês), se o cliente teve O.S
 *   que conta como retorno. Venda cancelada: o motivo do contrato no IXC diz se conta contra (ex.: inviabilidade técnica)
 *   ou não (ex.: desistência do cliente).
 * - Suporte interno: O.S dos assuntos marcados como "Suporte" abertas no mês: concluída com sucesso (diagnóstico que não
 *   está na lista de "não resolvido"), fechada dentro do prazo em horas e se o mesmo cliente voltou a abrir O.S de suporte
 *   em poucos dias (reincidência).
 * - Agendamentos: O.S dos assuntos marcados "conta no agendamento" com data agendada no mês: feita até o dia agendado ou
 *   atrasada, e reagendamentos. Quem pediu o reagendamento vem do texto "REAGENDADO: CLIENTE" ou "REAGENDADO: EMPRESA"
 *   escrito na O.S (igual ao AJUDANTE); reagendamento a pedido do cliente não conta.
 * - Estoque: os recolhimentos do portal (Recolhimento → Teste de equipamentos): testados em até X dias depois de
 *   recolhidos e quantos estavam parados sem teste no fim do mês.
 * O.S que fazem parte do processo depois da instalação (PÓS VENDA, AUDITORIA PÓS INSTALAÇÃO) ficam como "Processo":
 * não contam como retorno, nem como suporte, nem no agendamento.
 *
 * Nota de cada indicador: meta = 100, piso = 0, em linha reta entre os dois. Setor = média pelos pesos dos indicadores;
 * índice = média pelos pesos dos setores. Faixas: abaixo da 1ª não recebe, entre as duas recebe parte, acima recebe cheio.
 * Trava: setor abaixo do mínimo corta o bônus (metade, zera ou só avisa). O admin pode desconsiderar um item com motivo
 * (fica registrado). Mês fechado congela os números e as regras daquele mês.
 */
declare(strict_types=1);

require_once __DIR__ . '/base.php';
require_once __DIR__ . '/comissoes.php';
require_once __DIR__ . '/recolhimento.php';

const GER_SETORES = ['inst' => 'Instalações', 'sup' => 'Suporte interno', 'ag' => 'Agendamentos', 'est' => 'Estoque'];

/** Indicadores: chave => [setor, nome, unidade, menor é melhor] */
const GER_INDS = [
    'inst.conv' => ['inst', 'Vendas que viraram instalação', '%', false],
    'inst.prazo' => ['inst', 'Instaladas no prazo da venda', '%', false],
    'inst.ret' => ['inst', 'Sem retorno (instaladas no mês anterior)', '%', false],
    'sup.ok' => ['sup', 'O.S concluídas com sucesso', '%', false],
    'sup.tempo' => ['sup', 'Fechadas no prazo', '%', false],
    'sup.reinc' => ['sup', 'Sem reincidência', '%', false],
    'ag.dia' => ['ag', 'Feitas até o dia agendado', '%', false],
    'ag.reag' => ['ag', 'Reagendadas pela empresa', '%', true],
    'est.prazo' => ['est', 'Testados no prazo', '%', false],
    'est.parado' => ['est', 'Parados sem teste no fim do mês', ' un.', true],
];

/** Onde cada assunto de O.S entra */
const GER_TIPO_SETOR = ['nao' => 'Não conta', 'inst' => 'Instalação', 'sup' => 'Suporte', 'est' => 'Estoque (recolhimento)', 'proc' => 'Processo (não conta)'];

/** Assuntos conhecidos (ALEX, 2026-11-24): 11 instalação, 31 mudança de endereço, 22 recolhimento */
const GER_TIPOS_PADRAO = ['11' => ['s' => 'inst', 'r' => 0, 'a' => 1], '31' => ['s' => 'inst', 'r' => 0, 'a' => 1], '22' => ['s' => 'est', 'r' => 0, 'a' => 1]];

const GER_PADRAO = [
    'gerente' => '',
    'bonus' => 1500.0,
    'pesos' => ['inst' => 35, 'sup' => 25, 'ag' => 20, 'est' => 20],
    'minimo' => ['inst' => 60, 'sup' => 60, 'ag' => 60, 'est' => 60],
    'ind' => [
        'inst.conv' => ['peso' => 40, 'meta' => 95, 'piso' => 75],
        'inst.prazo' => ['peso' => 30, 'meta' => 85, 'piso' => 50],
        'inst.ret' => ['peso' => 30, 'meta' => 95, 'piso' => 80],
        'sup.ok' => ['peso' => 40, 'meta' => 95, 'piso' => 80],
        'sup.tempo' => ['peso' => 30, 'meta' => 90, 'piso' => 60],
        'sup.reinc' => ['peso' => 30, 'meta' => 95, 'piso' => 80],
        'ag.dia' => ['peso' => 60, 'meta' => 95, 'piso' => 75],
        'ag.reag' => ['peso' => 40, 'meta' => 3, 'piso' => 12],
        'est.prazo' => ['peso' => 60, 'meta' => 90, 'piso' => 60],
        'est.parado' => ['peso' => 40, 'meta' => 0, 'piso' => 10],
    ],
    'faixa1' => 70, 'faixa2' => 85, 'faixa_pct' => 60,
    'trava' => 0.5,                 // setor abaixo do mínimo: bônus × 0,5 (metade), × 0 (zera) ou × 1 (só avisa)
    'prazo_inst' => 3,              // dias da venda até a instalação concluída
    'dias_ret' => 30,               // dias depois da instalação em que O.S conta como retorno
    'dias_reinc' => 7,              // dias depois de fechar a O.S de suporte em que nova O.S do cliente é reincidência
    'horas_sup' => 24,              // horas para fechar a O.S de suporte
    'dias_teste' => 5,              // dias do recolhimento até o teste
    'vendas_tipos' => ['venda', 'segundo'],
    'tipos' => [],                  // assunto_id => ['s' => setor, 'r' => conta como retorno, 'a' => conta no agendamento]
    'assuntos' => [],               // assunto_id => nome (carregado do IXC)
    'diags' => [],                  // diagnóstico_id => nome (os que apareceram nas O.S de suporte)
    'diag_falha' => [],             // diagnósticos que querem dizer "não resolvido"
    'cancel_contra' => ['INVIABILIDADE', 'VIABILIDADE', 'SEM PORTA', 'SEM CAIXA', 'SEM COBERTURA', 'FORA DA AREA', 'DEMORA', 'ATRASO'],
    'cancel_nao' => ['DESIST', 'CLIENTE', 'CREDITO', 'RESTRICAO', 'MUDOU', 'MUDANCA'],
];

function ger_tabela(): void
{
    // só cria quando falta: o painel chama isto em toda página e não pode gravar no banco a cada clique
    // (gravação concorrendo com a leitura automática do cron dava "database is locked")
    static $ok = false;
    if ($ok) return;
    $ok = true;
    $tem = db()->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('ger_cfg', 'ger_fatos', 'ger_lido', 'ger_descons', 'ger_fechado', 'ger_nomes', 'ger_msg')")->fetchAll(PDO::FETCH_COLUMN);
    if ((int)($tem[0] ?? 0) === 7) return;
    db()->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS ger_cfg (id INTEGER PRIMARY KEY CHECK (id = 1), dados TEXT NOT NULL DEFAULT '{}');
    INSERT OR IGNORE INTO ger_cfg (id) VALUES (1);
    -- o que foi lido do IXC para cada mês (vendas, O.S de suporte, O.S agendadas): fatos crus, a nota é calculada na hora
    CREATE TABLE IF NOT EXISTS ger_fatos (mes TEXT NOT NULL, tipo TEXT NOT NULL, chave TEXT NOT NULL, dados TEXT NOT NULL, PRIMARY KEY (mes, tipo, chave));
    CREATE TABLE IF NOT EXISTS ger_lido (mes TEXT PRIMARY KEY, em TEXT NOT NULL, por TEXT NOT NULL DEFAULT '', erro TEXT NOT NULL DEFAULT '');
    -- item que o admin tirou da conta (chuva, cliente ausente...): chave = indicador|referência
    CREATE TABLE IF NOT EXISTS ger_descons (chave TEXT PRIMARY KEY, mes TEXT NOT NULL, motivo TEXT NOT NULL, por TEXT NOT NULL, em TEXT NOT NULL DEFAULT (datetime('now','localtime')));
    -- mês fechado: os números e as regras daquele mês congelados
    CREATE TABLE IF NOT EXISTS ger_fechado (mes TEXT PRIMARY KEY, dados TEXT NOT NULL, indice REAL NOT NULL, valor REAL NOT NULL, por TEXT NOT NULL, em TEXT NOT NULL DEFAULT (datetime('now','localtime')));
    CREATE TABLE IF NOT EXISTS ger_nomes (cli TEXT PRIMARY KEY, nome TEXT NOT NULL);
    -- reagendamento escrito nas mensagens da O.S (só guarda das O.S finalizadas, que não mudam mais)
    CREATE TABLE IF NOT EXISTS ger_msg (os TEXT PRIMARY KEY, emp INTEGER NOT NULL, cli INTEGER NOT NULL);
    SQL);
}

function ger_config(bool $recarregar = false): array
{
    static $c = null;
    if ($c === null || $recarregar) {
        $j = json_decode((string)(db()->query('SELECT dados FROM ger_cfg WHERE id = 1')->fetchAll(PDO::FETCH_COLUMN)[0] ?? ''), true) ?: [];
        $c = array_replace(GER_PADRAO, $j);
        foreach (['pesos', 'minimo'] as $k) $c[$k] = array_replace(GER_PADRAO[$k], (array)($j[$k] ?? []));
        foreach (GER_PADRAO['ind'] as $k => $v) $c['ind'][$k] = array_replace($v, (array)($j['ind'][$k] ?? []));
        if (!$c['tipos']) $c['tipos'] = GER_TIPOS_PADRAO;
        $c['tipos'] = array_map(fn($t) => ['s' => isset(GER_TIPO_SETOR[$t['s'] ?? '']) ? $t['s'] : 'nao', 'r' => (int)!empty($t['r']), 'a' => (int)!empty($t['a'])], (array)$c['tipos']);
        $c['diag_falha'] = array_map('strval', (array)$c['diag_falha']);
    }
    return $c;
}

function ger_config_gravar(array $c): void
{
    db()->prepare('UPDATE ger_cfg SET dados = ? WHERE id = 1')->execute([json_encode($c, JSON_UNESCAPED_UNICODE)]);
    ger_config(true);
}

/** Tipo de um assunto: ['s', 'r', 'a'] (assunto que não está na lista não conta) */
function ger_tipo(string $aid, ?array $c = null): array
{
    $c ??= ger_config();
    return $c['tipos'][$aid] ?? ['s' => 'nao', 'r' => 0, 'a' => 0];
}

function ger_num(mixed $v, float $min, float $max, string $nome): float
{
    $v = preg_replace('/[^\d,.\-]/', '', (string)$v);
    if (str_contains($v, ',')) $v = str_replace(['.', ','], ['', '.'], $v); // "1.500,00" -> "1500.00"
    if (!is_numeric($v) || (float)$v < $min || (float)$v > $max) throw new RuntimeException("$nome: use um número de " . preg_replace('/,?0+$/', '', number_format($min, 2, ',', '')) . ' a ' . preg_replace('/,?0+$/', '', number_format($max, 2, ',', '')) . '.');
    return (float)$v;
}

/** Salva a tela Regras e bônus */
function ger_regras_salvar(array $in): void
{
    $c = ger_config();
    $c['gerente'] = mb_substr(up(trim((string)($in['gerente'] ?? ''))), 0, 80);
    $c['bonus'] = ger_num($in['bonus'] ?? 0, 0, 1000000, 'Bônus cheio');
    foreach (GER_SETORES as $s => $nome) {
        $c['pesos'][$s] = ger_num($in['pesos'][$s] ?? 0, 0, 100, "Peso de $nome");
        $c['minimo'][$s] = ger_num($in['minimo'][$s] ?? 0, 0, 100, "Mínimo de $nome");
    }
    if (array_sum($c['pesos']) <= 0) throw new RuntimeException('Dê peso para pelo menos um setor.');
    foreach (GER_INDS as $k => [, $nome, $u, $menor]) {
        $max = $u === '%' ? 100 : 100000;
        $x = ['peso' => ger_num($in['ind'][$k]['peso'] ?? 0, 0, 100, "Peso de $nome"), 'meta' => ger_num($in['ind'][$k]['meta'] ?? 0, 0, $max, "Meta de $nome"),
            'piso' => ger_num($in['ind'][$k]['piso'] ?? 0, 0, $max, "Piso de $nome")];
        if ($menor ? $x['piso'] <= $x['meta'] : $x['piso'] >= $x['meta']) throw new RuntimeException("$nome: o piso (nota 0) precisa ser " . ($menor ? 'maior' : 'menor') . ' que a meta (nota 100).');
        $c['ind'][$k] = $x;
    }
    $c['faixa1'] = ger_num($in['faixa1'] ?? 0, 0, 100, 'Faixa sem bônus');
    $c['faixa2'] = ger_num($in['faixa2'] ?? 0, 0, 100, 'Faixa do bônus cheio');
    if ($c['faixa1'] > $c['faixa2']) throw new RuntimeException('A nota do bônus cheio precisa ser maior que a do bônus parcial.');
    $c['faixa_pct'] = ger_num($in['faixa_pct'] ?? 0, 0, 100, '% do bônus parcial');
    $c['trava'] = in_array((string)($in['trava'] ?? ''), ['0', '0.5', '1'], true) ? (float)$in['trava'] : 0.5;
    $c['prazo_inst'] = (int)ger_num($in['prazo_inst'] ?? 0, 0, 90, 'Prazo da instalação');
    $c['dias_ret'] = (int)ger_num($in['dias_ret'] ?? 0, 1, 180, 'Dias de retorno');
    $c['dias_reinc'] = (int)ger_num($in['dias_reinc'] ?? 0, 1, 90, 'Dias de reincidência');
    $c['horas_sup'] = (int)ger_num($in['horas_sup'] ?? 0, 1, 720, 'Horas do suporte');
    $c['dias_teste'] = (int)ger_num($in['dias_teste'] ?? 0, 0, 90, 'Dias para testar');
    $c['vendas_tipos'] = array_values(array_intersect(['venda', 'segundo'], (array)($in['vendas_tipos'] ?? [])));
    if (!$c['vendas_tipos']) throw new RuntimeException('Escolha pelo menos um tipo de venda que vira instalação.');
    $pal = fn(string $s) => array_values(array_unique(array_filter(array_map(fn($x) => up(sem_acento(trim($x))), preg_split('/[,\n;]+/', $s)), fn($x) => $x !== '')));
    $c['cancel_contra'] = $pal((string)($in['cancel_contra'] ?? ''));
    $c['cancel_nao'] = $pal((string)($in['cancel_nao'] ?? ''));
    $c['diag_falha'] = array_values(array_intersect(array_map('strval', array_keys(array_filter((array)($in['diag_falha'] ?? [])))), array_map('strval', array_keys($c['diags']))));
    ger_config_gravar($c);
}

/** Salva a tela Tipos de O.S: $in[assunto_id] = ['s' => setor, 'r' => 1, 'a' => 1] */
function ger_tipos_salvar(array $in): int
{
    $c = ger_config();
    $t = [];
    foreach ($in as $aid => $l) {
        $aid = so_digitos((string)$aid);
        if ($aid === '') continue;
        $s = (string)($l['s'] ?? 'nao');
        if (!isset(GER_TIPO_SETOR[$s])) $s = 'nao';
        // processo e "não conta" nunca contam como retorno nem no agendamento
        $conta = !in_array($s, ['nao', 'proc'], true);
        $t[$aid] = ['s' => $s, 'r' => (int)($conta && !empty($l['r'])), 'a' => (int)($conta && !empty($l['a']))];
    }
    $c['tipos'] = $t;
    ger_config_gravar($c);
    return count(array_filter($t, fn($x) => !in_array($x['s'], ['nao', 'proc'], true)));
}

/**
 * Carrega do IXC (só leitura) os assuntos de O.S. Os que ainda não estão na lista entram como "não conta"; PÓS VENDA e
 * AUDITORIA entram como "Processo". Devolve quantos assuntos.
 */
function ger_assuntos_ixc(): int
{
    require_once __DIR__ . '/ixc.php';
    $c = ger_config();
    $lista = [];
    foreach (ixc()->listar('su_oss_assunto', 'id', '0', '>', 1000, 'asc') as $a) {
        $id = (string)($a['id'] ?? '');
        if ($id !== '') $lista[$id] = up((string)($a['assunto'] ?? ''));
    }
    if (!$lista) throw new RuntimeException('O IXC não devolveu nenhum assunto de O.S.');
    asort($lista);
    $c['assuntos'] = $lista;
    foreach ($lista as $id => $nome) {
        if (isset($c['tipos'][$id])) continue;
        $n = up(sem_acento($nome));
        $c['tipos'][$id] = ['s' => preg_match('/POS[ -]?VENDA|AUDITORIA/', $n) ? 'proc' : 'nao', 'r' => 0, 'a' => 0];
    }
    ger_config_gravar($c);
    return count($lista);
}

/**
 * Copia da Análise da instalação: os assuntos marcados lá como "contam" (seguram a comissão) viram Suporte e contam
 * como retorno aqui. Devolve quantos.
 */
function ger_tipos_da_analise(): int
{
    require_once __DIR__ . '/inst_analise.php';
    inst_an_tabela();
    $an = inst_an_config();
    $c = ger_config();
    foreach ($an['assuntos'] as $id => $nome) if (!isset($c['assuntos'][(string)$id])) $c['assuntos'][(string)$id] = $nome;
    asort($c['assuntos']);
    $n = 0;
    foreach (array_keys($an['assuntos']) as $id) {
        $id = (string)$id;
        if (!inst_an_assunto_conta($id, $an)) continue;
        $atual = $c['tipos'][$id] ?? ['s' => 'nao', 'r' => 0, 'a' => 0];
        if (in_array($atual['s'], ['inst', 'est'], true)) continue;
        $c['tipos'][$id] = ['s' => 'sup', 'r' => 1, 'a' => $atual['a'] ?: 1];
        $n++;
    }
    ger_config_gravar($c);
    return $n;
}

/* ---------------------------------------------------------------- leitura do IXC ---------------------------------------------------------------- */

/** "2026-11-11 08:10:00" -> igual; data zerada ou vazia -> '' */
function ger_dt(mixed $v): string
{
    $v = trim((string)$v);
    if (!preg_match('/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2})(?::(\d{2}))?)?/', $v, $m) || $m[1] === '0000-00-00') return '';
    return $m[1] . ' ' . ($m[2] ?? '00:00') . ':' . ($m[3] ?? '00');
}

function ger_dias(string $de, string $ate): int
{
    return (int)round((strtotime(substr($ate, 0, 10)) - strtotime(substr($de, 0, 10))) / 86400);
}

/** Nome do cliente do IXC (guardado para não perguntar de novo) */
function ger_nome_cli(string $cli): string
{
    if ($cli === '') return '';
    static $cache = [];
    if (isset($cache[$cli])) return $cache[$cli];
    $q = db()->prepare('SELECT nome FROM ger_nomes WHERE cli = ?');
    $q->execute([$cli]);
    $n = $q->fetchAll(PDO::FETCH_COLUMN)[0] ?? false;
    if ($n === false) {
        try { $n = up((string)(ixc()->um('cliente', 'id', $cli)['razao'] ?? '')); } catch (Throwable) { $n = ''; }
        if ($n !== '') $GLOBALS['ger_pend']['nomes'][$cli] = $n; // gravado junto com o resto, no fim da leitura
    }
    return $cache[$cli] = (string)$n ?: 'CLIENTE ' . $cli;
}

/**
 * Quem pediu o reagendamento, pelo texto da O.S: linhas "REAGENDADO: CLIENTE" / "REAGENDADO: EMPRESA".
 * Devolve ['emp' => vezes pela empresa, 'cli' => vezes pelo cliente].
 */
function ger_reag_texto(string $txt): array
{
    $txt = up(sem_acento(html_entity_decode(strip_tags(str_ireplace(['<br>', '<br/>', '<br />', '</p>'], "\n", $txt)), ENT_QUOTES, 'UTF-8')));
    $out = ['emp' => 0, 'cli' => 0];
    if (preg_match_all('/REAGEND\w*\s*(?:PELO|PELA|A PEDIDO DO|A PEDIDO DA)?\s*[:=\-]?\s*(CLIENTE|EMPRESA|SIDNET|PROVEDOR|TECNICO|NOS)/u', $txt, $m)) {
        foreach ($m[1] as $q) $out[$q === 'CLIENTE' ? 'cli' : 'emp']++;
    }
    return $out;
}

/** Reagendamentos escritos na O.S e nas mensagens dela (só leitura). Guarda o resultado das O.S finalizadas. */
function ger_reag_os(array $o): array
{
    $os = so_digitos((string)($o['id'] ?? ''));
    $q = db()->prepare('SELECT emp, cli FROM ger_msg WHERE os = ?');
    $q->execute([$os]);
    if ($r = $q->fetchAll()[0] ?? null) return ['emp' => (int)$r['emp'], 'cli' => (int)$r['cli']];
    $txt = '';
    foreach (['mensagem', 'mensagem_resposta', 'obs', 'observacao'] as $c) $txt .= "\n" . (string)($o[$c] ?? '');
    try { foreach (ixc()->listar('su_oss_chamado_mensagem', 'id_chamado', $os, '=', 100, 'asc') as $m) $txt .= "\n" . (string)($m['mensagem'] ?? ''); } catch (Throwable) {}
    $r = ger_reag_texto($txt);
    if (($o['status'] ?? '') === 'F') $GLOBALS['ger_pend']['msg'][$os] = $r; // gravado no fim da leitura
    return $r;
}

/** Diagnóstico de fechamento escrito na própria O.S (campo com "diagnostico" no nome) */
function ger_diag(array $o): string
{
    foreach ($o as $k => $v) {
        if (!preg_match('/diagnostico/i', (string)$k) || preg_match('/detalh/i', (string)$k)) continue;
        $v = so_digitos((string)$v);
        if ($v !== '' && $v !== '0') return $v;
    }
    return '';
}

/** Id do cliente no IXC de uma venda do portal (o que a Comissões já achou, o do app, o prospect ou pelo CPF) */
function ger_cli_venda(array $v): string
{
    $dados = json_decode((string)$v['dados'], true) ?: [];
    $passos = json_decode((string)$v['ixc_passos'], true) ?: [];
    $cli = so_digitos((string)($v['ixc_cliente'] ?? ''));
    if ($cli === '') $cli = so_digitos((string)($dados['ixcCliente'] ?? ''));
    if ($cli === '') $cli = so_digitos((string)($passos['prospect'] ?? ''));
    if ($cli === '' && ($cpf = so_digitos((string)($dados['cpf'] ?? ''))) !== '') {
        try { $cli = so_digitos((string)(ixc_cliente_por_cpf($cpf)['id'] ?? '')); } catch (Throwable) {}
    }
    return $cli;
}

/** Motivo do cancelamento do contrato no IXC (texto), procurando os campos com "motivo" ou "obs_cancel" */
function ger_motivo_contrato(array $ct): string
{
    static $nomes = [];
    $txt = [];
    foreach ($ct as $k => $v) {
        $k = (string)$k;
        if (!preg_match('/motivo|obs_cancel|obs_desist/i', $k)) continue;
        $v = trim((string)$v);
        if ($v === '' || $v === '0') continue;
        if (ctype_digit($v)) {
            // id de um cadastro de motivos: tenta as tabelas conhecidas do IXC
            $ck = $k . ':' . $v;
            if (!isset($nomes[$ck])) {
                $nomes[$ck] = '';
                foreach (['fn_motivo_cancelamento', 'cliente_contrato_motivo_cancelamento', 'motivo_cancelamento', 'su_motivo_cancelamento', 'cliente_contrato_motivo'] as $tab) {
                    try {
                        $d = ixc()->um($tab, 'id', $v);
                        $n = (string)($d['motivo'] ?? ($d['descricao'] ?? ($d['nome'] ?? '')));
                        if ($n !== '') { $nomes[$ck] = up($n); break; }
                    } catch (Throwable) {}
                }
            }
            if ($nomes[$ck] !== '') $txt[] = $nomes[$ck];
        } else {
            $txt[] = up(mb_substr(strip_tags($v), 0, 120));
        }
    }
    return implode(' · ', array_unique($txt));
}

/** O motivo conta contra o gerente? 'S' (palavra da lista "conta"), 'N' (palavra da lista "não conta") ou '?' (sem motivo/sem palavra: conta) */
function ger_motivo_conta(string $motivo, ?array $c = null): string
{
    $c ??= ger_config();
    $m = up(sem_acento($motivo));
    foreach ($c['cancel_contra'] as $p) if ($p !== '' && str_contains($m, $p)) return 'S';
    foreach ($c['cancel_nao'] as $p) if ($p !== '' && str_contains($m, $p)) return 'N';
    return '?';
}

/**
 * Lê do IXC (só leitura) tudo o que o índice do mês usa e guarda em ger_fatos. Devolve quantos itens de cada tipo.
 */
function ger_atualizar(string $mes, string $quem = 'automático'): array
{
    if (destino() !== 'ixc') throw new RuntimeException('O índice do gerente lê as O.S do IXC: só funciona com o IXC.');
    if (!preg_match('/^\d{4}-\d{2}$/', $mes) || $mes > date('Y-m')) throw new RuntimeException('Escolha o mês.');
    require_once __DIR__ . '/ixc.php';
    // um de cada vez (o cron e o botão "Atualizar do IXC" ao mesmo tempo travavam o banco)
    $trava = fopen(dirname((string)config()['banco']) . '/gerente.trava', 'c');
    if (!$trava || !flock($trava, LOCK_EX | LOCK_NB)) throw new RuntimeException('O índice já está sendo atualizado com o IXC (leitura automática). Espere 1 ou 2 minutos e veja de novo.');
    $GLOBALS['ger_pend'] = ['nomes' => [], 'msg' => []];
    $c = ger_config();
    $ini = $mes . '-01';
    $fim = date('Y-m-t', strtotime($ini));
    $nomesA = $c['assuntos'];
    $out = ['venda' => 0, 'sup' => 0, 'ag' => 0];
    try {
        $fatos = ['venda' => [], 'sup' => [], 'ag' => []];
        // ---- vendas do portal no mês (e do mês anterior, para o retorno) -> O.S de instalação do cliente
        $tipos = $c['vendas_tipos'];
        $mesAnt = date('Y-m', strtotime($ini . ' -1 month'));
        $q = db()->prepare("SELECT v.id, v.tipo, v.nome, v.dados, v.ixc_passos, v.recebido_em, d.nome AS vendedor, c.ixc_cliente
            FROM vendas v JOIN vendedores d ON d.id = v.vendedor_id LEFT JOIN comissoes c ON c.venda_id = v.id
            WHERE v.status <> 'descartada' AND v.tipo IN (" . implode(',', array_fill(0, count($tipos), '?')) . ")
              AND strftime('%Y-%m', v.recebido_em, 'localtime') IN (?, ?) ORDER BY v.recebido_em");
        $q->execute([...$tipos, $mesAnt, $mes]);
        foreach ($q->fetchAll() as $v) {
            $dia = substr((string)$v['recebido_em'], 0, 10);
            $cli = ger_cli_venda($v);
            $f = ['id' => (int)$v['id'], 'mesv' => substr($dia, 0, 7), 'tipo' => $v['tipo'], 'nome' => up((string)$v['nome']), 'vendedor' => (string)$v['vendedor'], 'dia' => $dia,
                'cli' => $cli, 'inst' => null, 'os' => [], 'cancel' => null];
            if ($cli !== '') {
                $lista = ixc()->listar('su_oss_chamado', 'id_cliente', $cli, '=', 200, 'desc');
                $inst = null;
                foreach ($lista as $o) {
                    $ab = ger_dt($o['data_abertura'] ?? '');
                    if ($ab === '' || substr($ab, 0, 10) < date('Y-m-d', strtotime($dia . ' -2 day'))) continue;
                    $aid = (string)($o['id_assunto'] ?? '');
                    $x = ['id' => (string)$o['id'], 'a' => $aid, 'ab' => $ab, 'fe' => ger_dt($o['data_fechamento'] ?? ''), 'st' => (string)($o['status'] ?? '')];
                    if ($aid !== '' && !isset($nomesA[$aid])) $nomesA[$aid] = '';
                    $f['os'][] = $x;
                    if (ger_tipo($aid, $c)['s'] === 'inst' && ($inst === null || $x['ab'] < $inst['ab'])) $inst = $x;
                }
                usort($f['os'], fn($a, $b) => strcmp($a['ab'], $b['ab']));
                $f['inst'] = $inst;
                if (!$inst || $inst['st'] !== 'F') {
                    foreach (ixc_contratos($cli) as $ct) {
                        $st = (string)($ct['status'] ?? '');
                        if (!in_array($st, ['C', 'D'], true)) continue;
                        $dc = ger_dt($ct['data_cancelamento'] ?? '') ?: ger_dt($ct['data_desistencia'] ?? '');
                        if ($dc !== '' && substr($dc, 0, 10) < $dia) continue; // contrato antigo do cliente
                        $f['cancel'] = ['st' => $st, 'dia' => substr($dc, 0, 10), 'motivo' => ger_motivo_contrato($ct), 'ct' => (string)($ct['id'] ?? '')];
                        break;
                    }
                }
                $f['cliente'] = ger_nome_cli($cli);
            }
            $fatos['venda'][(string)$v['id']] = $f;
        }
        // ---- O.S de suporte e O.S agendadas: lista por assunto, das mais novas para as mais velhas
        $limite = date('Y-m-d', strtotime($ini . ' -45 day'));
        $todas = [];
        foreach ($c['tipos'] as $aid => $t) {
            if ($t['s'] !== 'sup' && !$t['a']) continue;
            for ($pg = 1; $pg <= 20; $pg++) {
                $lista = ixc()->listar('su_oss_chamado', 'id_assunto', (string)$aid, '=', 500, 'desc', $pg);
                if (!$lista) break;
                $velhas = 0;
                foreach ($lista as $o) {
                    $ab = ger_dt($o['data_abertura'] ?? '');
                    if ($ab !== '' && substr($ab, 0, 10) < $limite) { $velhas++; continue; }
                    $todas[(string)$o['id']] = $o + ['_a' => (string)$aid, '_ab' => $ab];
                }
                if ($velhas === count($lista) || count($lista) < 500) break;
            }
        }
        // O.S de suporte de cada cliente, para achar a reincidência
        $porCli = [];
        foreach ($todas as $id => $o) if (ger_tipo($o['_a'], $c)['s'] === 'sup' && $o['_ab'] !== '') $porCli[so_digitos((string)($o['id_cliente'] ?? ''))][] = [(string)$id, $o['_a'], $o['_ab']];
        $diags = $c['diags'];
        foreach ($todas as $id => $o) {
            $aid = $o['_a'];
            $t = ger_tipo($aid, $c);
            $cli = so_digitos((string)($o['id_cliente'] ?? ''));
            $ab = $o['_ab'];
            $fe = ger_dt($o['data_fechamento'] ?? '');
            $st = (string)($o['status'] ?? '');
            if ($t['s'] === 'sup' && substr($ab, 0, 7) === $mes) {
                $dg = ger_diag($o);
                if ($dg !== '' && !isset($diags[$dg])) {
                    $diags[$dg] = '';
                    foreach (['su_diagnostico', 'su_oss_diagnostico'] as $tab) {
                        try { $d = ixc()->um($tab, 'id', $dg); $n = up((string)($d['descricao'] ?? ($d['diagnostico'] ?? ($d['nome'] ?? '')))); if ($n !== '') { $diags[$dg] = $n; break; } } catch (Throwable) {}
                    }
                }
                $prox = array_values(array_filter($porCli[$cli] ?? [], fn($x) => $x[0] !== (string)$id && $x[2] > $ab));
                $fatos['sup'][(string)$id] = ['os' => (string)$id, 'a' => $aid, 'cli' => $cli, 'cliente' => ger_nome_cli($cli), 'ab' => $ab, 'fe' => $fe, 'st' => $st, 'dg' => $dg,
                    'prox' => array_map(fn($x) => ['id' => $x[0], 'a' => $x[1], 'ab' => $x[2]], $prox)];
            }
            $ag = ger_dt($o['data_agenda'] ?? '');
            if ($t['a'] && $ag !== '' && substr($ag, 0, 7) === $mes) {
                $r = ger_reag_os($o);
                $fatos['ag'][(string)$id] = ['os' => (string)$id, 'a' => $aid, 'cli' => $cli, 'cliente' => ger_nome_cli($cli), 'ag' => $ag, 'fe' => $fe, 'st' => $st, 'emp' => $r['emp'], 'rcli' => $r['cli']];
            }
        }
        // tudo o que foi lido entra no banco de uma vez só, numa gravação curta (tenta de novo se outra parte do sistema estiver gravando)
        ger_gravar(function (PDO $db) use ($mes, $quem, $fatos, &$out) {
            $out = ['venda' => 0, 'sup' => 0, 'ag' => 0];
            $db->prepare('DELETE FROM ger_fatos WHERE mes = ?')->execute([$mes]);
            $ins = $db->prepare('INSERT INTO ger_fatos (mes, tipo, chave, dados) VALUES (?, ?, ?, ?)');
            foreach ($fatos as $tp => $l) foreach ($l as $k => $f) { $ins->execute([$mes, $tp, (string)$k, json_encode($f, JSON_UNESCAPED_UNICODE)]); $out[$tp]++; }
            $insN = $db->prepare('INSERT OR REPLACE INTO ger_nomes (cli, nome) VALUES (?, ?)');
            foreach ($GLOBALS['ger_pend']['nomes'] as $cli => $n) $insN->execute([(string)$cli, $n]);
            $insM = $db->prepare('INSERT OR REPLACE INTO ger_msg (os, emp, cli) VALUES (?, ?, ?)');
            foreach ($GLOBALS['ger_pend']['msg'] as $os => $r) $insM->execute([(string)$os, $r['emp'], $r['cli']]);
            $db->prepare("INSERT OR REPLACE INTO ger_lido (mes, em, por, erro) VALUES (?, datetime('now','localtime'), ?, '')")->execute([$mes, $quem]);
        });
        $GLOBALS['ger_pend'] = ['nomes' => [], 'msg' => []];
        // nomes de assuntos e diagnósticos novos que apareceram
        $c = ger_config();
        $mudou = false;
        foreach ($nomesA as $aid => $n) if (!isset($c['assuntos'][$aid])) {
            try { $n = up((string)(ixc()->um('su_oss_assunto', 'id', (string)$aid)['assunto'] ?? '')); } catch (Throwable) {}
            $c['assuntos'][$aid] = $n;
            $mudou = true;
        }
        if ($diags != $c['diags']) { $c['diags'] = $diags; $mudou = true; }
        if ($mudou) { asort($c['assuntos']); ger_config_gravar($c); }
    } catch (Throwable $e) {
        try {
            db()->prepare("INSERT INTO ger_lido (mes, em, por, erro) VALUES (?, '', ?, ?) ON CONFLICT(mes) DO UPDATE SET erro = excluded.erro")->execute([$mes, $quem, mb_substr($e->getMessage(), 0, 300)]);
        } catch (Throwable) {}
        throw $e;
    } finally {
        flock($trava, LOCK_UN);
        fclose($trava);
    }
    return $out;
}

/**
 * Grava no banco dentro de uma transação que já pega a vez de gravar (BEGIN IMMEDIATE). Se outra parte do sistema
 * estiver gravando (cron de vendas, recolhimento, instalações), espera e tenta de novo até 6 vezes (~30 s).
 */
function ger_gravar(callable $f): void
{
    $db = db();
    for ($i = 1; ; $i++) {
        try {
            $db->exec('BEGIN IMMEDIATE');
            $f($db);
            $db->exec('COMMIT');
            return;
        } catch (PDOException $e) {
            try { $db->exec('ROLLBACK'); } catch (Throwable) {}
            if ($i >= 6 || !str_contains($e->getMessage(), 'locked')) throw $e;
            sleep(1 + $i);
        }
    }
}

/** Quando o mês foi lido do IXC: ['em', 'por', 'erro'] ou null */
function ger_lido(string $mes): ?array
{
    $q = db()->prepare('SELECT em, por, erro FROM ger_lido WHERE mes = ?');
    $q->execute([$mes]);
    return $q->fetchAll()[0] ?? null;
}

function ger_fatos(string $mes, string $tipo): array
{
    $q = db()->prepare('SELECT dados FROM ger_fatos WHERE mes = ? AND tipo = ? ORDER BY chave');
    $q->execute([$mes, $tipo]);
    return array_map(fn($d) => json_decode((string)$d, true) ?: [], $q->fetchAll(PDO::FETCH_COLUMN));
}

/* ---------------------------------------------------------------- cálculo ---------------------------------------------------------------- */

function ger_descons(string $mes): array
{
    $q = db()->prepare('SELECT chave, motivo, por, em FROM ger_descons WHERE mes = ?');
    $q->execute([$mes]);
    $out = [];
    foreach ($q->fetchAll() as $r) $out[$r['chave']] = $r;
    return $out;
}

function ger_descons_salvar(string $mes, string $chave, string $motivo, string $quem, bool $tirar): void
{
    if (!preg_match('/^\d{4}-\d{2}$/', $mes) || !preg_match('/^[a-z]+\.[a-z]+\|[\w-]+$/', $chave)) throw new RuntimeException('Item inválido.');
    if (ger_fechado($mes)) throw new RuntimeException('Esse mês já foi fechado. Reabra para mudar.');
    if ($tirar) { db()->prepare('DELETE FROM ger_descons WHERE chave = ?')->execute([$chave]); return; }
    $motivo = mb_substr(trim($motivo), 0, 300);
    if ($motivo === '') throw new RuntimeException('Escreva o motivo para desconsiderar (ex.: chuva, cliente ausente, falta de material).');
    db()->prepare("INSERT OR REPLACE INTO ger_descons (chave, mes, motivo, por, em) VALUES (?, ?, ?, ?, datetime('now','localtime'))")->execute([$chave, $mes, $motivo, $quem]);
}

/** Nota de 0 a 100 entre o piso (0) e a meta (100) */
function ger_nota(float $res, float $meta, float $piso, bool $menor): float
{
    if ($meta == $piso) return ($menor ? $res <= $meta : $res >= $meta) ? 100.0 : 0.0;
    $n = $menor ? ($piso - $res) / ($piso - $meta) : ($res - $piso) / ($meta - $piso);
    return max(0.0, min(100.0, $n * 100));
}

/**
 * Calcula o índice do mês com os fatos lidos e a regra atual. $hoje para teste.
 * Devolve ['mes', 'ind' => [chave => ['ok', 'base', 'res', 'nota', 'det', 'fora']], 'setores' => [s => ['nota'|null, 'abaixo']],
 *  'indice'|null, 'faixa' => 'cheio'|'parcial'|'sem', 'pct', 'trava' => [setores], 'valor', 'itens' => [...], 'cfg']
 */
function ger_calcular(string $mes, ?string $hoje = null): array
{
    $c = ger_config();
    $hoje ??= date('Y-m-d H:i:s');
    $dHoje = substr($hoje, 0, 10);
    $fimMes = date('Y-m-t', strtotime($mes . '-01'));
    $ref = min($dHoje, $fimMes); // "fim do mês" para os parados: hoje, se o mês ainda não acabou
    $desc = ger_descons($mes);
    $I = [];
    foreach (GER_INDS as $k => $x) $I[$k] = ['ok' => 0, 'base' => 0, 'fora' => 0, 'desc' => 0, 'det' => []];
    $itens = [];
    $item = function (string $ind, string $ref, string $titulo, string $cliente, string $txt, bool $ruim, string $selo = '') use (&$itens, &$I, $desc): bool {
        $ch = "$ind|$ref";
        if (isset($desc[$ch])) {
            $I[$ind]['desc']++;
            $itens[] = ['ind' => $ind, 'chave' => $ch, 'titulo' => $titulo, 'cliente' => $cliente, 'txt' => $txt, 'selo' => 'desconsiderado', 'desc' => $desc[$ch]];
            return false;
        }
        if ($ruim || $selo !== '') $itens[] = ['ind' => $ind, 'chave' => $ch, 'titulo' => $titulo, 'cliente' => $cliente, 'txt' => $txt, 'selo' => $selo ?: 'conta', 'desc' => null];
        return true;
    };
    $dt = fn(string $d) => $d === '' ? '' : date('d/m', strtotime($d));
    $nomeA = fn(string $aid) => ($c['assuntos'][$aid] ?? '') ?: 'assunto ' . $aid;

    // ---- Instalações
    // retorno: das instalações concluídas no mês ANTERIOR (os dias de observação terminam dentro deste mês)
    $todasV = ger_fatos($mes, 'venda');
    $vendas = array_values(array_filter($todasV, fn($v) => ($v['mesv'] ?? $mes) === $mes));
    $mesAnt = date('Y-m', strtotime($mes . '-01 -1 month'));
    $observ = $nRet = 0;
    foreach ($todasV as $v) {
        $inst = $v['inst'];
        if (!$inst || $inst['st'] !== 'F' || substr($inst['fe'], 0, 7) !== $mesAnt) continue;
        $nRet++;
        $quem = ($v['cliente'] ?? '') ?: $v['nome'];
        $lim = date('Y-m-d', strtotime(substr($inst['fe'], 0, 10) . ' +' . $c['dias_ret'] . ' day'));
        $ret = null;
        foreach ($v['os'] as $o) {
            if ($o['id'] === $inst['id'] || $o['ab'] <= $inst['fe'] || substr($o['ab'], 0, 10) > $lim) continue;
            if (ger_tipo($o['a'], $c)['r']) { $ret = $o; break; }
        }
        if ($ret || $dHoje > $lim) {
            $dr = $ret ? ger_dias($inst['fe'], $ret['ab']) : 0;
            if ($item('inst.ret', 'v' . $v['id'], 'O.S ' . $inst['id'] . ' (instalada ' . $dt($inst['fe']) . ')', $quem, $ret ? "Retorno em $dr dia" . ($dr === 1 ? '' : 's') . ": O.S {$ret['id']} " . $nomeA($ret['a']) : '', (bool)$ret)) {
                $I['inst.ret']['base']++; if (!$ret) $I['inst.ret']['ok']++;
            }
        } else {
            $observ++;
        }
    }
    foreach ($vendas as $v) {
        $ref1 = 'v' . $v['id'];
        $quem = ($v['cliente'] ?? '') ?: $v['nome'];
        $tit = ($v['tipo'] === 'segundo' ? '2º ponto ' : 'Venda ') . $dt($v['dia']) . ' (' . $v['vendedor'] . ')';
        $inst = $v['inst'];
        $feito = $inst && $inst['st'] === 'F' && $inst['fe'] !== '';
        $prazo = date('Y-m-d', strtotime($v['dia'] . ' +' . $c['prazo_inst'] . ' day'));
        if ($feito) {
            if ($item('inst.conv', $ref1, $tit, $quem, '', false)) { $I['inst.conv']['base']++; $I['inst.conv']['ok']++; }
            $dias = ger_dias($v['dia'], $inst['fe']);
            $ok = $dias <= $c['prazo_inst'];
            if ($item('inst.prazo', $ref1, 'O.S ' . $inst['id'], $quem, "Venda {$dt($v['dia'])} → instalada {$dt($inst['fe'])} ($dias dia" . ($dias === 1 ? '' : 's') . ", prazo {$c['prazo_inst']})", !$ok)) {
                $I['inst.prazo']['base']++; if ($ok) $I['inst.prazo']['ok']++;
                $I['inst.prazo']['dias'][] = $dias;
            }
        } elseif ($v['cancel']) {
            $conta = ger_motivo_conta($v['cancel']['motivo'], $c);
            $txt = ($v['cancel']['st'] === 'D' ? 'Desistiu' : 'Cancelada') . ($v['cancel']['dia'] ? ' em ' . $dt($v['cancel']['dia']) : '') . ': ' . ($v['cancel']['motivo'] ?: 'sem motivo no IXC');
            if ($conta === 'N') { $item('inst.conv', $ref1, $tit, $quem, $txt, false, 'não conta'); $I['inst.conv']['fora']++; }
            elseif ($item('inst.conv', $ref1, $tit, $quem, $txt . ($conta === '?' ? ' (motivo não reconhecido: conta)' : ''), true)) $I['inst.conv']['base']++;
        } elseif ($dHoje > $prazo) {
            $dd = ger_dias($v['dia'], $dHoje);
            $txt = $v['cli'] === '' ? 'Cliente não achado no IXC (confira o CPF da venda)' : ($inst ? "O.S {$inst['id']} aberta e não concluída" : 'Sem O.S de instalação') . " · vendida há $dd dias";
            if ($item('inst.conv', $ref1, $tit, $quem, $txt, true)) $I['inst.conv']['base']++;
        } else {
            $I['inst.conv']['fora']++; // ainda dentro do prazo
        }
    }
    $I['inst.conv']['det'] = [count($vendas) . ' vendas', $I['inst.conv']['ok'] . ' instaladas', $I['inst.conv']['fora'] ? $I['inst.conv']['fora'] . ' fora da conta (no prazo ou desistência)' : ''];
    $md = $I['inst.prazo']['dias'] ?? [];
    $I['inst.prazo']['det'] = [$md ? 'média ' . number_format(array_sum($md) / count($md), 1, ',', '') . ' dias da venda até a O.S concluída' : ''];
    unset($I['inst.prazo']['dias']);
    $I['inst.ret']['det'] = ["$nRet instalações de " . MESES_PT[(int)substr($mesAnt, 5, 2)] . " (vendas do portal), olhando {$c['dias_ret']} dias depois", $observ ? "$observ ainda em observação" : '', 'O.S de processo (PÓS VENDA, AUDITORIA) não contam'];

    // ---- Suporte
    $sups = ger_fatos($mes, 'sup');
    $horas = [];
    foreach ($sups as $s) {
        $t = ger_tipo($s['a'], $c);
        if ($t['s'] !== 'sup') continue; // mudou o tipo depois de ler
        $tit = 'O.S ' . $s['os'] . ' · ' . $nomeA($s['a']);
        $feito = $s['st'] === 'F' && $s['fe'] !== '';
        $h = $feito ? (strtotime($s['fe']) - strtotime($s['ab'])) / 3600 : (strtotime($hoje) - strtotime($s['ab'])) / 3600;
        if ($feito) {
            $falha = $s['dg'] !== '' && in_array($s['dg'], $c['diag_falha'], true);
            if ($item('sup.ok', $s['os'], $tit, $s['cliente'], $falha ? 'Fechada como ' . (($c['diags'][$s['dg']] ?? '') ?: 'diagnóstico ' . $s['dg']) : '', $falha)) {
                $I['sup.ok']['base']++; if (!$falha) $I['sup.ok']['ok']++;
            }
            $ok = $h <= $c['horas_sup'];
            if ($item('sup.tempo', $s['os'], $tit, $s['cliente'], 'Aberta ' . date('d/m H:i', strtotime($s['ab'])) . ', fechada ' . date('d/m H:i', strtotime($s['fe'])) . ' (' . round($h) . "h, prazo {$c['horas_sup']}h)", !$ok)) {
                $I['sup.tempo']['base']++; if ($ok) $I['sup.tempo']['ok']++;
                $horas[] = $h;
            }
            $lim = date('Y-m-d H:i:s', strtotime($s['fe'] . ' +' . $c['dias_reinc'] . ' day'));
            $re = null;
            foreach ($s['prox'] as $p) if ($p['ab'] > $s['fe'] && $p['ab'] <= $lim && ger_tipo($p['a'], $c)['s'] === 'sup') { $re = $p; break; }
            if ($re || $hoje > $lim) {
                $dr = $re ? ger_dias($s['fe'], $re['ab']) : 0;
                if ($item('sup.reinc', $s['os'], $tit, $s['cliente'], $re ? "Nova O.S {$re['id']} " . $nomeA($re['a']) . " $dr dia" . ($dr === 1 ? '' : 's') . ' depois' : '', (bool)$re)) {
                    $I['sup.reinc']['base']++; if (!$re) $I['sup.reinc']['ok']++;
                }
            }
        } elseif ($h > $c['horas_sup']) {
            $txt = 'Ainda aberta, desde ' . date('d/m H:i', strtotime($s['ab'])) . ' (' . round($h) . 'h)';
            if ($item('sup.ok', $s['os'], $tit, $s['cliente'], $txt, true)) $I['sup.ok']['base']++;
            if ($item('sup.tempo', $s['os'], $tit, $s['cliente'], $txt, true)) $I['sup.tempo']['base']++;
        }
    }
    $I['sup.ok']['det'] = [count($sups) . ' O.S de suporte abertas no mês'];
    $I['sup.tempo']['det'] = [$horas ? 'tempo médio ' . round(array_sum($horas) / count($horas)) . 'h' : ''];
    $I['sup.reinc']['det'] = ["mesmo cliente com nova O.S de suporte em até {$c['dias_reinc']} dias"];

    // ---- Agendamentos
    $ags = ger_fatos($mes, 'ag');
    $nCli = 0;
    foreach ($ags as $g) {
        if (!ger_tipo($g['a'], $c)['a']) continue;
        $tit = 'O.S ' . $g['os'] . ' · ' . $nomeA($g['a']);
        $dAg = substr($g['ag'], 0, 10);
        $feito = $g['st'] === 'F' && $g['fe'] !== '';
        if ($feito || $dAg < $dHoje) {
            $atraso = $feito ? ger_dias($dAg, $g['fe']) : ger_dias($dAg, $dHoje);
            $ok = $feito && $atraso <= 0;
            $txt = $feito ? "Agendada {$dt($dAg)}, feita {$dt($g['fe'])} (atrasou $atraso dia" . ($atraso === 1 ? '' : 's') . ')' : "Agendada {$dt($dAg)} e ainda não feita";
            if ($item('ag.dia', $g['os'], $tit, $g['cliente'], $txt, !$ok)) { $I['ag.dia']['base']++; if ($ok) $I['ag.dia']['ok']++; }
        }
        // reagendada: conta pela O.S (com pelo menos um reagendamento pedido pela empresa)
        if ($g['rcli'] && !$g['emp']) {
            $itens[] = ['ind' => 'ag.reag', 'chave' => 'ag.reag|' . $g['os'], 'titulo' => $tit, 'cliente' => $g['cliente'], 'txt' => 'Reagendada a pedido do cliente' . ($g['rcli'] > 1 ? " ({$g['rcli']}x)" : ''), 'selo' => 'não conta', 'desc' => null];
            $nCli++;
        }
        if ($item('ag.reag', $g['os'], $tit, $g['cliente'], $g['emp'] ? 'Reagendada pela empresa' . ($g['emp'] > 1 ? " ({$g['emp']}x)" : '') : '', $g['emp'] > 0)) {
            $I['ag.reag']['base']++; if ($g['emp']) $I['ag.reag']['ok']++; // aqui "ok" = reagendadas pela empresa (menor é melhor)
        }
    }
    $I['ag.dia']['det'] = [count($ags) . ' O.S agendadas no mês'];
    $I['ag.reag']['det'] = [$I['ag.reag']['ok'] . ' pela empresa', $nCli ? "$nCli a pedido do cliente (não contam)" : '', 'pelo texto REAGENDADO: CLIENTE / EMPRESA na O.S'];

    // ---- Estoque (recolhimentos do portal)
    $recs = array_filter(rec_do_mes($mes), fn($r) => $r['testes'] !== '-');
    $dTeste = [];
    foreach ($recs as $r) {
        $eq = implode(', ', array_filter(array_map(fn($e) => trim($e['modelo'] . ' ' . $e['mac']), rec_equipamentos($r))));
        $tit = 'O.S ' . ($r['os'] ?: '#' . $r['id']) . ($eq !== '' ? ' · ' . $eq : '');
        $recolhido = substr((string)$r['fechamento'], 0, 10);
        $testado = substr((string)$r['testado_em'], 0, 10);
        $lim = date('Y-m-d', strtotime($recolhido . ' +' . $c['dias_teste'] . ' day'));
        if ($r['testes'] !== '' && $testado !== '') {
            $d = ger_dias($recolhido, $testado);
            $ok = $d <= $c['dias_teste'];
            if ($item('est.prazo', 'r' . $r['id'], $tit, (string)$r['cliente'], "Recolhido {$dt($recolhido)}, testado {$dt($testado)} ($d dia" . ($d === 1 ? '' : 's') . ", prazo {$c['dias_teste']})", !$ok)) {
                $I['est.prazo']['base']++; if ($ok) $I['est.prazo']['ok']++;
                $dTeste[] = $d;
            }
        } elseif ($dHoje > $lim) {
            if ($item('est.prazo', 'r' . $r['id'], $tit, (string)$r['cliente'], "Recolhido {$dt($recolhido)} e ainda sem teste (" . ger_dias($recolhido, $dHoje) . ' dias)', true)) $I['est.prazo']['base']++;
        }
    }
    $I['est.prazo']['det'] = [count($recs) . ' O.S recolhidas no mês', $dTeste ? 'média ' . number_format(array_sum($dTeste) / count($dTeste), 1, ',', '') . ' dias até o teste' : ''];
    // parados: recolhidos até (ref − dias) que no dia ref ainda não tinham teste (de qualquer mês)
    $corte = date('Y-m-d', strtotime($ref . ' -' . $c['dias_teste'] . ' day'));
    $q = db()->prepare("SELECT r.*, t.nome AS tecnico FROM recolhimentos r JOIN rec_tecnicos t ON t.id = r.tecnico_id
        WHERE r.situacao = 'ok' AND r.testes <> '-' AND substr(r.fechamento, 1, 10) <= ? AND (r.testes = '' OR substr(r.testado_em, 1, 10) > ?)");
    $q->execute([$corte, $ref]);
    $parados = 0;
    foreach ($q->fetchAll() as $r) {
        $recolhido = substr((string)$r['fechamento'], 0, 10);
        if ($item('est.parado', 'p' . $r['id'], 'O.S ' . ($r['os'] ?: '#' . $r['id']), (string)$r['cliente'], "Recolhido {$dt($recolhido)}, parado sem teste há " . ger_dias($recolhido, $ref) . " dias em {$dt($ref)}", true)) $parados++;
    }
    $I['est.parado'] += ['valor' => $parados];
    $I['est.parado']['base'] = 1; // sempre tem resultado (um número, não %)
    $I['est.parado']['det'] = ["equipamentos sem teste há mais de {$c['dias_teste']} dias em " . $dt($ref)];

    // ---- notas
    $set = [];
    foreach (GER_SETORES as $s => $nome) $set[$s] = ['soma' => 0.0, 'peso' => 0.0];
    foreach (GER_INDS as $k => [$s, , $u, $menor]) {
        $x = &$I[$k];
        $r = $c['ind'][$k];
        if ($k === 'est.parado') $x['res'] = (float)$x['valor'];
        else $x['res'] = $x['base'] ? round($x['ok'] / $x['base'] * 100, 1) : null;
        $x['nota'] = $x['res'] === null ? null : round(ger_nota($x['res'], (float)$r['meta'], (float)$r['piso'], $menor), 1);
        $x['det'] = array_values(array_filter($x['det']));
        if ($x['desc']) $x['det'][] = $x['desc'] . ' desconsiderado' . ($x['desc'] === 1 ? '' : 's');
        if ($x['nota'] !== null && $r['peso'] > 0) { $set[$s]['soma'] += $x['nota'] * $r['peso']; $set[$s]['peso'] += $r['peso']; }
        unset($x);
    }
    $soma = $pesoT = 0.0;
    $trava = [];
    foreach ($set as $s => &$x) {
        $x['nota'] = $x['peso'] > 0 ? round($x['soma'] / $x['peso'], 1) : null;
        $x['abaixo'] = $x['nota'] !== null && $c['pesos'][$s] > 0 && $x['nota'] < $c['minimo'][$s];
        if ($x['abaixo']) $trava[] = $s;
        if ($x['nota'] !== null && $c['pesos'][$s] > 0) { $soma += $x['nota'] * $c['pesos'][$s]; $pesoT += $c['pesos'][$s]; }
    }
    unset($x);
    $indice = $pesoT > 0 ? round($soma / $pesoT, 1) : null;
    $faixa = $indice === null ? 'sem' : ($indice >= $c['faixa2'] ? 'cheio' : ($indice >= $c['faixa1'] ? 'parcial' : 'sem'));
    $pct = ['cheio' => 100.0, 'parcial' => (float)$c['faixa_pct'], 'sem' => 0.0][$faixa];
    $valorFaixa = round($c['bonus'] * $pct / 100, 2);
    $valor = $trava ? round($valorFaixa * $c['trava'], 2) : $valorFaixa;
    // itens que tiraram pontos primeiro (por setor), depois os informativos
    $ordS = array_flip(array_keys(GER_INDS));
    usort($itens, fn($a, $b) => [$a['selo'] !== 'conta', $ordS[$a['ind']], $a['titulo']] <=> [$b['selo'] !== 'conta', $ordS[$b['ind']], $b['titulo']]);
    return ['mes' => $mes, 'ind' => $I, 'setores' => $set, 'indice' => $indice, 'faixa' => $faixa, 'pct' => $pct, 'valor_faixa' => $valorFaixa,
        'trava' => $trava, 'valor' => $valor, 'itens' => $itens, 'cfg' => $c, 'calculado_em' => $hoje, 'fechado' => null];
}

/* ---------------------------------------------------------------- fechar o mês ---------------------------------------------------------------- */

function ger_fechado(string $mes): ?array
{
    $q = db()->prepare('SELECT * FROM ger_fechado WHERE mes = ?');
    $q->execute([$mes]);
    $r = $q->fetchAll()[0] ?? null;
    if (!$r) return null;
    $d = json_decode((string)$r['dados'], true) ?: [];
    $d['fechado'] = ['por' => $r['por'], 'em' => $r['em']];
    return $d;
}

/** O resultado do mês: o congelado (mês fechado) ou o calculado agora */
function ger_resultado(string $mes): array
{
    return ger_fechado($mes) ?? ger_calcular($mes);
}

function ger_fechar(string $mes, string $quem): array
{
    if (!preg_match('/^\d{4}-\d{2}$/', $mes)) throw new RuntimeException('Escolha o mês.');
    if (ger_fechado($mes)) throw new RuntimeException('Esse mês já está fechado.');
    if ($mes >= date('Y-m')) throw new RuntimeException('Só dá para fechar um mês que já acabou.');
    if (!ger_lido($mes) || ger_lido($mes)['em'] === '') throw new RuntimeException('Atualize o mês com o IXC antes de fechar.');
    $r = ger_calcular($mes);
    if ($r['indice'] === null) throw new RuntimeException('Sem números para esse mês.');
    db()->prepare('INSERT INTO ger_fechado (mes, dados, indice, valor, por) VALUES (?, ?, ?, ?, ?)')
        ->execute([$mes, json_encode($r, JSON_UNESCAPED_UNICODE), $r['indice'], $r['valor'], $quem]);
    return $r;
}

function ger_reabrir(string $mes): void
{
    db()->prepare('DELETE FROM ger_fechado WHERE mes = ?')->execute([$mes]);
}

/** Meses fechados: [mes => ['indice', 'valor', 'setores', 'faixa', 'trava']] */
function ger_historico(): array
{
    $out = [];
    foreach (db()->query('SELECT mes, dados FROM ger_fechado ORDER BY mes DESC') as $r) {
        $d = json_decode((string)$r['dados'], true) ?: [];
        $out[$r['mes']] = ['indice' => $d['indice'] ?? null, 'valor' => $d['valor'] ?? 0, 'setores' => array_map(fn($s) => $s['nota'], $d['setores'] ?? []),
            'faixa' => $d['faixa'] ?? 'sem', 'trava' => $d['trava'] ?? [], 'fechado' => true];
    }
    return $out;
}
