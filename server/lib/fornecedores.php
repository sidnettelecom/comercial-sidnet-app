<?php
/**
 * Fornecedores: agenda de quem vende para a Sidnet. Empresa, segmento, no que é bom de preço (principais materiais),
 * vendedor e telefone de contato. Serve para achar rápido para quem ligar na hora de comprar.
 * Só o admin vê, até ele liberar em Configurações → Permissões.
 */
declare(strict_types=1);

require_once __DIR__ . '/base.php';

function forn_tabela(): void
{
    db()->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS fornecedores (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        empresa TEXT NOT NULL,
        segmento TEXT NOT NULL DEFAULT '',     -- ex.: "Material de rede", "Ferragens"
        materiais TEXT NOT NULL DEFAULT '',    -- no que é bom de preço (principais materiais)
        vendedor TEXT NOT NULL DEFAULT '',
        telefone TEXT NOT NULL DEFAULT '',     -- só os números
        email TEXT NOT NULL DEFAULT '',
        obs TEXT NOT NULL DEFAULT '',
        cadastrado_por TEXT NOT NULL DEFAULT '',
        criado_em TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
        alterado_em TEXT NOT NULL DEFAULT ''
    );
    SQL);
    $cols = array_column(db()->query('PRAGMA table_info(fornecedores)')->fetchAll(), 'name');
    if (!in_array('email', $cols, true)) db()->exec("ALTER TABLE fornecedores ADD COLUMN email TEXT NOT NULL DEFAULT ''"); // desde 2026-12-02
}

/** Tira acento e põe em minúsculas, para a busca achar "cabo" em "CABO" e "conector" em "Conectôr". */
function forn_norm(string $s): string
{
    $s = mb_strtolower(trim($s), 'UTF-8');
    return strtr($s, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'ê' => 'e', 'è' => 'e', 'í' => 'i', 'î' => 'i',
        'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c']);
}

/**
 * Lista em ordem de empresa. $busca procura em todos os campos (cada palavra precisa aparecer em algum);
 * $segmento filtra pelo segmento exato.
 */
function forn_lista(string $busca = '', string $segmento = ''): array
{
    $palavras = array_filter(preg_split('/\s+/', forn_norm($busca)) ?: []);
    $r = [];
    foreach (db()->query('SELECT * FROM fornecedores ORDER BY empresa COLLATE NOCASE, id') as $f) {
        if ($segmento !== '' && forn_norm($f['segmento']) !== forn_norm($segmento)) continue;
        $tudo = forn_norm(implode(' ', [$f['empresa'], $f['segmento'], $f['materiais'], $f['vendedor'], $f['telefone'], $f['email'], $f['obs']]));
        foreach ($palavras as $p) if (!str_contains($tudo, $p)) continue 2;
        $r[] = $f;
    }
    return $r;
}

function forn_um(int $id): ?array
{
    $q = db()->prepare('SELECT * FROM fornecedores WHERE id = ?');
    $q->execute([$id]);
    return $q->fetch() ?: null;
}

/** Segmentos já usados, para o filtro e para sugerir ao digitar. */
function forn_segmentos(): array
{
    $r = [];
    foreach (db()->query("SELECT segmento FROM fornecedores WHERE segmento <> ''") as $l) $r[forn_norm($l['segmento'])] ??= trim($l['segmento']);
    natcasesort($r);
    return array_values($r);
}

/** Telefone só com números; aceita 8 a 13 dígitos (com DDD e até com 55). */
function forn_fone(string $t): string
{
    $d = preg_replace('/\D/', '', $t);
    if ($d === '') return '';
    if (strlen($d) < 8 || strlen($d) > 13) throw new RuntimeException('Telefone inválido. Digite com DDD, ex.: (31) 99999-9999.');
    return $d;
}

/** (31) 99999-9999, (31) 3333-4444 ou como veio. */
function forn_fone_txt(string $d): string
{
    if (strlen($d) >= 12 && str_starts_with($d, '55')) $d = substr($d, 2);
    if (strlen($d) === 11) return '(' . substr($d, 0, 2) . ') ' . substr($d, 2, 5) . '-' . substr($d, 7);
    if (strlen($d) === 10) return '(' . substr($d, 0, 2) . ') ' . substr($d, 2, 4) . '-' . substr($d, 6);
    if (strlen($d) === 9) return substr($d, 0, 5) . '-' . substr($d, 5);
    if (strlen($d) === 8) return substr($d, 0, 4) . '-' . substr($d, 4);
    return $d;
}

/** Link do WhatsApp (só para número com DDD). */
function forn_whats(string $d): string
{
    if (strlen($d) === 10 || strlen($d) === 11) $d = '55' . $d;
    return strlen($d) >= 12 ? 'https://wa.me/' . $d : '';
}

/** E-mail em minúsculas; vazio é aceito. */
function forn_email(string $e): string
{
    $e = mb_strtolower(trim($e), 'UTF-8');
    if ($e === '') return '';
    if (strlen($e) > 120 || !filter_var($e, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('E-mail inválido. Ex.: vendas@empresa.com.br');
    return $e;
}

/** Cadastra (id 0) ou corrige. Devolve o id. */
function forn_salvar(array $f, int $id, string $quem): int
{
    $empresa = trim((string)($f['empresa'] ?? ''));
    if ($empresa === '') throw new RuntimeException('Digite o nome da empresa.');
    $v = [
        'empresa' => mb_substr($empresa, 0, 100),
        'segmento' => mb_substr(trim((string)($f['segmento'] ?? '')), 0, 80),
        'materiais' => mb_substr(trim((string)($f['materiais'] ?? '')), 0, 500),
        'vendedor' => mb_substr(trim((string)($f['vendedor'] ?? '')), 0, 80),
        'telefone' => forn_fone((string)($f['telefone'] ?? '')),
        'email' => forn_email((string)($f['email'] ?? '')),
        'obs' => mb_substr(trim((string)($f['obs'] ?? '')), 0, 300),
    ];
    if ($id) {
        if (!forn_um($id)) throw new RuntimeException('Fornecedor não encontrado.');
        db()->prepare("UPDATE fornecedores SET empresa = ?, segmento = ?, materiais = ?, vendedor = ?, telefone = ?, email = ?, obs = ?, alterado_em = datetime('now', 'localtime') WHERE id = ?")
            ->execute([...array_values($v), $id]);
        return $id;
    }
    db()->prepare('INSERT INTO fornecedores (empresa, segmento, materiais, vendedor, telefone, email, obs, cadastrado_por) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([...array_values($v), $quem]);
    return (int)db()->lastInsertId();
}

/** Exclui e devolve o que foi excluído (para o histórico). */
function forn_excluir(int $id): ?array
{
    $f = forn_um($id);
    if ($f) db()->prepare('DELETE FROM fornecedores WHERE id = ?')->execute([$id]);
    return $f;
}
