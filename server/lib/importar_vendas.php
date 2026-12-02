<?php
/**
 * Importar vendas e upgrades feitos FORA do sistema (planilha do vendedor, antes de usar o app).
 *
 * O cliente já está no IXC: a importação só registra a venda no portal (status "crm" com o texto
 * "Registrado no comercial"), para aparecer em Vendas, Vendas do mês e Comissões. Nada vai para o IXC
 * nem para a fila de repasse.
 *
 * Fluxo: o admin manda o CSV, o portal mostra a conferência (o que já está no sistema, o que é novo)
 * e só grava as linhas que ele deixou marcadas. Os dados dos clientes não ficam no GitHub.
 *
 * CSV (separado por ";" ou ",", 1ª linha = cabeçalho):
 *   tipo (venda|upgrade); ixc_cliente; nome; cidade; plano; valor; condicao; vencimento (AAAA-MM-DD ou DD/MM/AAAA);
 *   pagou (SIM|NÃO|A VENCER); obs; plano_anterior; valor_anterior; data_venda (opcional, AAAA-MM-DD ou DD/MM/AAAA)
 */
declare(strict_types=1);

require_once __DIR__ . '/comissoes.php'; // dinheiro(), up(), so_digitos()
require_once __DIR__ . '/ixc.php';       // sem_acento(), REGISTRO_SO_COMERCIAL, ixc()

/** "2026-11-10", "10/11/2026" ou "10/11/26" -> "2026-11-10"; '' se não for data. */
function imp_data(string $v): string
{
    $v = trim($v);
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m)) return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? "$m[1]-$m[2]-$m[3]" : '';
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4}|\d{2})\b#', $v, $m)) {
        $a = strlen($m[3]) === 2 ? '20' . $m[3] : $m[3];
        return checkdate((int)$m[2], (int)$m[1], (int)$a) ? sprintf('%s-%02d-%02d', $a, $m[2], $m[1]) : '';
    }
    return '';
}

/** Nome para comparar: sem acento, maiúsculo, espaços simples. */
function imp_nome(string $s): string
{
    return trim(preg_replace('/\s+/', ' ', up(sem_acento($s))) ?? '');
}

/** id_app da linha importada: o mesmo cliente e tipo não entram duas vezes. */
function imp_id_app(array $l): string
{
    return 'planilha' . ($l['tipo'] === 'upgrade' ? 'U' : 'V') . ($l['ixc_cliente'] !== '' ? $l['ixc_cliente'] : substr(md5($l['nome']), 0, 12));
}

/** Lê o CSV e devolve as linhas limpas. */
function imp_ler_csv(string $arquivo): array
{
    $f = fopen($arquivo, 'r');
    if (!$f) throw new RuntimeException('Não consegui ler o arquivo.');
    $primeira = (string)fgets($f);
    $primeira = preg_replace('/^\xEF\xBB\xBF/', '', $primeira) ?? $primeira;
    $sep = substr_count($primeira, ';') >= substr_count($primeira, ',') ? ';' : ',';
    $cab = array_map(fn($c) => strtolower(trim((string)$c)), str_getcsv(trim($primeira), $sep, '"', ''));
    $falta = array_diff(['tipo', 'ixc_cliente', 'nome'], $cab);
    if ($falta) throw new RuntimeException('Esse arquivo não é o CSV de vendas para importar (faltam as colunas: ' . implode(', ', $falta) . ').');
    $out = [];
    while (($r = fgetcsv($f, 0, $sep, '"', '')) !== false) {
        if ($r === [null] || count(array_filter($r, fn($c) => trim((string)$c) !== '')) === 0) continue;
        $d = [];
        foreach ($cab as $i => $c) $d[$c] = trim((string)($r[$i] ?? ''));
        $nome = mb_substr(up($d['nome'] ?? ''), 0, 120);
        if ($nome === '') continue;
        $pagou = up(sem_acento($d['pagou'] ?? ''));
        $out[] = [
            'tipo' => strtolower($d['tipo'] ?? '') === 'upgrade' ? 'upgrade' : 'venda',
            'ixc_cliente' => mb_substr(so_digitos($d['ixc_cliente'] ?? ''), 0, 12),
            'nome' => $nome,
            'cidade' => mb_substr(up($d['cidade'] ?? ''), 0, 60),
            'plano' => mb_substr(up($d['plano'] ?? ''), 0, 80),
            'valor' => dinheiro($d['valor'] ?? ''),
            'condicao' => mb_substr(up($d['condicao'] ?? ''), 0, 20),
            'vencimento' => imp_data($d['vencimento'] ?? ''),
            'pagou' => $pagou === 'SIM' ? 'S' : ($pagou === 'NAO' ? 'N' : ''),
            'obs' => mb_substr($d['obs'] ?? '', 0, 200),
            'plano_anterior' => mb_substr(up($d['plano_anterior'] ?? ''), 0, 80),
            'valor_anterior' => dinheiro($d['valor_anterior'] ?? ''),
            'data_venda' => imp_data($d['data_venda'] ?? ''),
        ];
    }
    fclose($f);
    if (!$out) throw new RuntimeException('O arquivo não tem nenhuma venda.');
    if (count($out) > 500) throw new RuntimeException('Linhas demais (máximo 500 por vez).');
    return $out;
}

/**
 * Confere cada linha com o que já está no sistema (qualquer vendedor): mesmo cliente do IXC
 * ou mesmo nome. Preenche 'situacao' (nova | importada | conferir), 'achou' (texto) e 'data' (dia da venda).
 * $dataPadrao: dia usado quando a linha não tem data. $usarIxc: nas vendas sem data, usa o dia em que o
 * cliente foi cadastrado no IXC.
 */
function imp_conferir(array $linhas, string $dataPadrao, bool $usarIxc): array
{
    $sis = db()->query("SELECT v.id, v.id_app, v.tipo, v.nome, v.dados, v.ixc_passos, v.crm_id, v.recebido_em, d.nome AS vendedor, c.ixc_cliente
        FROM vendas v JOIN vendedores d ON d.id = v.vendedor_id LEFT JOIN comissoes c ON c.venda_id = v.id
        WHERE v.status <> 'descartada'")->fetchAll();
    $porId = $porNome = $porApp = [];
    foreach ($sis as $v) {
        $dados = json_decode((string)$v['dados'], true) ?: [];
        $passos = json_decode((string)$v['ixc_passos'], true) ?: [];
        $ids = array_filter([(string)$v['ixc_cliente'], so_digitos((string)($dados['ixcCliente'] ?? '')), (string)($passos['prospect'] ?? ''),
            preg_match('/cliente IXC #(\d+)/', (string)$v['crm_id'], $m) ? $m[1] : '']);
        $txt = '#' . $v['id'] . ' ' . (COMISSAO_TIPOS[$v['tipo']] ?? $v['tipo']) . ' de ' . $v['vendedor'] . ' em ' . substr((string)$v['recebido_em'], 0, 10);
        foreach (array_unique($ids) as $i) $porId[$i][] = $txt;
        $porNome[imp_nome((string)$v['nome'])][] = $txt;
        $porApp[$v['id_app']] = $txt;
    }
    $cad = [];
    foreach ($linhas as &$l) {
        $achou = [];
        if (isset($porApp[imp_id_app($l)])) {
            $l['situacao'] = 'importada';
            $achou[] = 'já importada: ' . $porApp[imp_id_app($l)];
        } else {
            if ($l['ixc_cliente'] !== '') foreach ($porId[$l['ixc_cliente']] ?? [] as $t) $achou[] = 'mesmo cliente IXC: ' . $t;
            foreach ($porNome[imp_nome($l['nome'])] ?? [] as $t) if (!in_array('mesmo cliente IXC: ' . $t, $achou, true)) $achou[] = 'mesmo nome: ' . $t;
            $l['situacao'] = $achou ? 'conferir' : 'nova';
        }
        $l['achou'] = implode(' · ', $achou);
        $data = $l['data_venda'];
        if ($data === '' && $usarIxc && $l['tipo'] === 'venda' && $l['ixc_cliente'] !== '' && destino() === 'ixc') {
            if (!array_key_exists($l['ixc_cliente'], $cad)) {
                try {
                    $cli = ixc()->um('cliente', 'id', $l['ixc_cliente']);
                    $cad[$l['ixc_cliente']] = imp_data((string)($cli['data_cadastro'] ?? ''));
                } catch (Throwable $e) {
                    $cad[$l['ixc_cliente']] = '';
                }
            }
            $data = $cad[$l['ixc_cliente']];
            if ($data !== '') $l['data_origem'] = 'cadastro no IXC';
        }
        if ($data === '') { $data = $dataPadrao; $l['data_origem'] = 'data escolhida'; }
        elseif (!isset($l['data_origem'])) $l['data_origem'] = 'planilha';
        $l['data'] = $data;
    }
    unset($l);
    return $linhas;
}

/** Grava as linhas escolhidas como vendas já registradas (sem IXC). Devolve quantas entraram. */
function imp_gravar(array $linhas, int $vendedorId, string $quem): int
{
    $q = db()->prepare('SELECT id FROM vendedores WHERE id = ?');
    $q->execute([$vendedorId]);
    if (!$q->fetchColumn()) throw new RuntimeException('Escolha o vendedor.');
    $insV = db()->prepare("INSERT OR IGNORE INTO vendas (id_app, vendedor_id, tipo, nome, dados, status, crm_id, recebido_em, atualizado_em, enviado_crm_em)
        VALUES (?, ?, ?, ?, ?, 'crm', ?, ?, datetime('now','localtime'), ?)");
    $insC = db()->prepare("INSERT OR IGNORE INTO comissoes (venda_id, ixc_cliente, vencimento, valor_plano, cliente_pagou, obs, atualizado_em, por)
        VALUES (?, ?, ?, ?, ?, ?, datetime('now','localtime'), ?)");
    $n = 0;
    db()->beginTransaction();
    try {
        foreach ($linhas as $l) {
            if (($l['data'] ?? '') === '' || ($l['situacao'] ?? '') === 'importada') continue;
            $dia = $l['vencimento'] !== '' ? (int)substr($l['vencimento'], 8, 2) : 0;
            $obs = trim('Importada da planilha' . ($l['condicao'] !== '' ? ' · ' . $l['condicao'] : '') . ($l['obs'] !== '' ? ' · ' . $l['obs'] : ''));
            $reg = ['tipo' => $l['tipo'], 'nome' => $l['nome'], 'cidade' => $l['cidade'], 'ixcCliente' => $l['ixc_cliente'], 'obs' => $obs, 'importada' => 'planilha'];
            if ($dia) $reg['venc'] = (string)$dia;
            if ($l['tipo'] === 'upgrade') {
                $reg += ['planoAtual' => $l['plano_anterior'], 'valAtual' => $l['valor_anterior'] !== '' ? brl($l['valor_anterior']) : '',
                    'velNova' => $l['plano'], 'valNovo' => $l['valor'] !== '' ? brl($l['valor']) : ''];
            } else {
                $reg['plano'] = $l['plano'];
            }
            $quando = $l['data'] . ' 12:00:00';
            $crm = REGISTRO_SO_COMERCIAL . ' · planilha' . ($l['ixc_cliente'] !== '' ? ' · cliente IXC #' . $l['ixc_cliente'] : '');
            $insV->execute([imp_id_app($l), $vendedorId, $l['tipo'], $l['nome'], json_encode($reg, JSON_UNESCAPED_UNICODE), $crm, $quando, $quando]);
            if (!$insV->rowCount()) continue;
            $vid = (int)db()->lastInsertId();
            $insC->execute([$vid, $l['ixc_cliente'], $l['vencimento'], $l['valor'], $l['pagou'], mb_substr($obs, 0, 300), $quem]);
            $n++;
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    return $n;
}
