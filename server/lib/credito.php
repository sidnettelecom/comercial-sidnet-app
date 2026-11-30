<?php
/**
 * Créditos a receber: algo que a Sidnet vendeu e que o comprador vai pagando aos poucos, em serviço ou dinheiro
 * (ex.: o Gol vendido por R$ 44.000 à Fibra Star, pago em serviços). Cada crédito tem o valor total e uma lista
 * de abatimentos (data, descrição, valor); o saldo é o valor total menos o que já foi abatido, até quitar.
 * Só o admin vê, até ele liberar em Configurações → Permissões.
 */
declare(strict_types=1);

require_once __DIR__ . '/base.php';
require_once __DIR__ . '/comissoes.php'; // dinheiro(), brl()
require_once __DIR__ . '/rh.php';        // rh_rs()

function cred_tabela(): void
{
    db()->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS cred_contas (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        bem TEXT NOT NULL,                     -- o que foi vendido (ex.: "Gol")
        comprador TEXT NOT NULL,               -- quem deve (ex.: "Fibra Star")
        valor TEXT NOT NULL,                   -- valor total da venda
        data_venda TEXT NOT NULL DEFAULT '',   -- "2026-11-30"
        obs TEXT NOT NULL DEFAULT '',
        criado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
    );
    CREATE TABLE IF NOT EXISTS cred_lanc (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        conta_id INTEGER NOT NULL REFERENCES cred_contas(id),
        data TEXT NOT NULL,                    -- "2026-11-30"
        descricao TEXT NOT NULL,
        valor TEXT NOT NULL,
        lancado_por TEXT NOT NULL DEFAULT '',
        lancado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
    );
    CREATE INDEX IF NOT EXISTS cred_lanc_conta ON cred_lanc(conta_id, data);
    SQL);
}

function cred_contas(): array
{
    $r = [];
    foreach (db()->query('SELECT * FROM cred_contas ORDER BY id') as $c) $r[(int)$c['id']] = $c;
    return $r;
}

/** Abatimentos do crédito, do mais antigo para o mais novo, com o saldo depois de cada um. */
function cred_lancamentos(array $c): array
{
    $q = db()->prepare('SELECT * FROM cred_lanc WHERE conta_id = ? ORDER BY data, id');
    $q->execute([(int)$c['id']]);
    $saldo = (float)$c['valor'];
    $r = [];
    foreach ($q as $l) {
        $saldo -= (float)$l['valor'];
        $l['saldo'] = round($saldo, 2);
        $r[] = $l;
    }
    return $r;
}

/** Totais: valor, pago, falta, % pago, quitado. */
function cred_resumo(array $c): array
{
    $q = db()->prepare('SELECT COALESCE(SUM(CAST(valor AS REAL)), 0), COUNT(*), MAX(data) FROM cred_lanc WHERE conta_id = ?');
    $q->execute([(int)$c['id']]);
    [$pago, $n, $ult] = $q->fetch(PDO::FETCH_NUM);
    $valor = (float)$c['valor'];
    $pago = round((float)$pago, 2);
    $falta = round($valor - $pago, 2);
    return ['valor' => $valor, 'pago' => $pago, 'falta' => max(0.0, $falta), 'n' => (int)$n, 'ultimo' => (string)$ult,
        'pct' => $valor > 0 ? min(100, (int)floor(100 * $pago / $valor)) : 0, 'quitado' => $falta < 0.005];
}

function cred_data(string $d): string
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4))) {
        throw new RuntimeException('Data inválida.');
    }
    return $d;
}

/** Cadastra ou corrige o crédito. No cadastro, "já recebido" entra como o primeiro abatimento. Devolve o id. */
function cred_salvar(array $d, int $id, string $quem): int
{
    $bem = mb_substr(trim((string)($d['bem'] ?? '')), 0, 80);
    if ($bem === '') throw new RuntimeException('Diga o que foi vendido (ex.: Gol).');
    $comprador = mb_substr(trim((string)($d['comprador'] ?? '')), 0, 80);
    if ($comprador === '') throw new RuntimeException('Diga para quem foi vendido (ex.: Fibra Star).');
    $valor = dinheiro((string)($d['valor'] ?? ''));
    if ($valor === '' || (float)$valor <= 0) throw new RuntimeException('Coloque o valor total da venda.');
    $dataV = trim((string)($d['data_venda'] ?? '')) === '' ? '' : cred_data((string)$d['data_venda']);
    $obs = mb_substr(trim((string)($d['obs'] ?? '')), 0, 300);
    if ($id) {
        $c = cred_contas()[$id] ?? throw new RuntimeException('Crédito não encontrado.');
        $pago = cred_resumo($c)['pago'];
        if ((float)$valor + 0.004 < $pago) throw new RuntimeException('O valor total não pode ficar menor que o já recebido (' . rh_rs($pago) . ').');
        db()->prepare('UPDATE cred_contas SET bem=?, comprador=?, valor=?, data_venda=?, obs=? WHERE id=?')->execute([$bem, $comprador, $valor, $dataV, $obs, $id]);
        return $id;
    }
    $ja = dinheiro((string)($d['ja_pago'] ?? ''));
    if ($ja !== '' && (float)$ja > (float)$valor + 0.004) throw new RuntimeException('O já recebido passa do valor total da venda.');
    db()->beginTransaction();
    db()->prepare('INSERT INTO cred_contas (bem, comprador, valor, data_venda, obs) VALUES (?,?,?,?,?)')->execute([$bem, $comprador, $valor, $dataV, $obs]);
    $id = (int)db()->lastInsertId();
    if ($ja !== '' && (float)$ja > 0) {
        db()->prepare('INSERT INTO cred_lanc (conta_id, data, descricao, valor, lancado_por) VALUES (?,?,?,?,?)')
            ->execute([$id, date('Y-m-d'), 'Já recebido antes do controle (serviços anteriores)', $ja, $quem]);
    }
    db()->commit();
    return $id;
}

/** Lança (ou corrige, com $lid) um abatimento. Não deixa passar do saldo. Devolve o lançamento. */
function cred_lanc_salvar(int $cid, array $d, int $lid, string $quem): array
{
    $c = cred_contas()[$cid] ?? throw new RuntimeException('Crédito não encontrado.');
    $data = cred_data((string)($d['data'] ?? ''));
    $desc = mb_substr(trim((string)($d['descricao'] ?? '')), 0, 200);
    if ($desc === '') throw new RuntimeException('Descreva o serviço (ex.: lançamento de fibra no bairro X).');
    $valor = dinheiro((string)($d['valor'] ?? ''));
    if ($valor === '' || (float)$valor <= 0) throw new RuntimeException('Coloque o valor do abatimento.');
    $antes = 0.0;
    if ($lid) {
        $q = db()->prepare('SELECT valor FROM cred_lanc WHERE id = ? AND conta_id = ?');
        $q->execute([$lid, $cid]);
        $v = $q->fetchColumn();
        if ($v === false) throw new RuntimeException('Lançamento não encontrado.');
        $antes = (float)$v;
    }
    $falta = cred_resumo($c)['falta'] + $antes;
    if ((float)$valor > $falta + 0.004) throw new RuntimeException('Esse valor passa do que falta receber (' . rh_rs($falta) . '). Lance no máximo ' . rh_rs($falta) . '.');
    if ($lid) {
        db()->prepare('UPDATE cred_lanc SET data=?, descricao=?, valor=? WHERE id=?')->execute([$data, $desc, $valor, $lid]);
    } else {
        db()->prepare('INSERT INTO cred_lanc (conta_id, data, descricao, valor, lancado_por) VALUES (?,?,?,?,?)')->execute([$cid, $data, $desc, $valor, $quem]);
        $lid = (int)db()->lastInsertId();
    }
    return ['id' => $lid, 'data' => $data, 'descricao' => $desc, 'valor' => $valor];
}

function cred_lanc_excluir(int $lid): ?array
{
    $q = db()->prepare('SELECT * FROM cred_lanc WHERE id = ?');
    $q->execute([$lid]);
    $l = $q->fetch() ?: null;
    if ($l) db()->prepare('DELETE FROM cred_lanc WHERE id = ?')->execute([$lid]);
    return $l;
}
