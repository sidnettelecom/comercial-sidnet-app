<?php
/**
 * Portal Sidnet (antes "Comercial + Sidnet"): vendas recebidas dos celulares, situação no CRM, usuários (vendedores),
 * gestores, recolhimento de equipamentos, instalações concluídas e RH (horas informais, sobreaviso, recibos).
 * Entrada com usuário e senha do gestor; 5 senhas erradas travam o usuário por 15 minutos.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../lib/repasse.php';
require_once __DIR__ . '/../../lib/vendedores.php';
require_once __DIR__ . '/../../lib/comissoes.php';
require_once __DIR__ . '/../../lib/comissoes_planilha.php'; // PLANILHA-TEMP
require_once __DIR__ . '/../../lib/importar_vendas.php';
require_once __DIR__ . '/../../lib/dashboard.php';
require_once __DIR__ . '/../../lib/permissoes.php';
require_once __DIR__ . '/../../lib/recolhimento.php';
require_once __DIR__ . '/../../lib/instalacao.php';
require_once __DIR__ . '/../../lib/inst_rank.php';
require_once __DIR__ . '/../../lib/rh.php';
require_once __DIR__ . '/../../lib/recibos.php';
require_once __DIR__ . '/../../lib/servicos.php';
require_once __DIR__ . '/../../lib/colaboradores.php';
require_once __DIR__ . '/../../lib/recibos_ixc.php';
require_once __DIR__ . '/../../lib/auditoria.php';
require_once __DIR__ . '/../../lib/aluguel.php';
require_once __DIR__ . '/../../lib/credito.php';
require_once __DIR__ . '/../../lib/fornecedores.php';
require_once __DIR__ . '/../../lib/dre.php';
require_once __DIR__ . '/../../lib/gerente.php';
dash_tabela();
perm_tabela();
rec_tabela();
inst_tabela();
rh_tabela();
serv_tabela();
aluguel_tabela();
cred_tabela();
forn_tabela();
dre_tabela();
recibos_tabela();
rh_compl_auto(date('Y-m')); // complemento fixo do mês entra sozinho
colab_tabela();
rixc_tabela();
audit_tabela();
ger_tabela();

const PAINEL_INATIVO_MAX = 8 * 3600; // sai sozinho depois de 8 horas sem uso

// O PHP do Debian apaga as sessões com mais de 24 min sem uso (session.gc_maxlifetime = 1440, limpeza pelo cron
// em /var/lib/php/sessions), o que derrubava o login bem antes das 8 horas. Por isso as sessões do painel ficam numa
// pasta própria, ao lado do banco, onde a limpeza do Debian não mexe, e só são apagadas depois de 8 horas paradas.
$pastaSessoes = dirname((string)config()['banco']) . '/sessoes';
if (!is_dir($pastaSessoes)) @mkdir($pastaSessoes, 0700, true);
if (is_dir($pastaSessoes) && is_writable($pastaSessoes)) {
    ini_set('session.save_path', $pastaSessoes);
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
}
ini_set('session.gc_maxlifetime', (string)PAINEL_INATIVO_MAX);

session_name('painel_app');
session_start(['cookie_httponly' => true, 'cookie_secure' => conexao_https(), 'cookie_samesite' => 'Strict', 'use_strict_mode' => true]);
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
// script-src 'wasm-unsafe-eval' e img-src blob: são para ler o MAC pela foto da etiqueta (mac-foto.js: OCR em WebAssembly e prévia da foto)
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'wasm-unsafe-eval'; img-src 'self' blob: data:; style-src 'self' 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'");

$cfg = config();
$DEST = nome_destino();                                          // "IXC" ou "CRM"
$colV = destino() === 'ixc' ? 'ixc_vendedor_id' : 'crm_vendedor_id'; // id do vendedor no sistema de destino
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$msg = '';
$novaSenha = null; // ['quem' => ..., 'usuario' => ..., 'senha' => ...] mostrada uma vez

function confere_csrf(): void
{
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Formulário expirado. Volte e tente de novo.');
    }
}
function csrf_campo(): string
{
    return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}

// ---- entrada ----
if (isset($_POST['entrar'])) {
    confere_csrf();
    $u = strtolower(trim((string)($_POST['usuario'] ?? '')));
    $ip = ip_cliente();
    if ($min = travado('painel:u:' . $u . '|' . $ip, 'painel:ip:' . $ip)) {
        $msg = "Muitas tentativas erradas. Tente de novo em $min min.";
    } else {
        $q = db()->prepare('SELECT * FROM gestores WHERE usuario = ?');
        $q->execute([$u]);
        $g = $q->fetch();
        $hash = $g['senha_hash'] ?? password_hash(gerar_chave(), PASSWORD_DEFAULT);
        if ($g && $g['ativo'] && password_verify((string)($_POST['senha'] ?? ''), $hash)) {
            limpar_falhas('painel:u:' . $u . '|' . $ip);
            session_regenerate_id(true);
            $_SESSION['gestor'] = ['id' => (int)$g['id'], 'usuario' => $g['usuario'], 'nome' => $g['nome']];
            $_SESSION['visto'] = time();
            db()->prepare("UPDATE gestores SET ultimo_acesso = datetime('now','localtime') WHERE id = ?")->execute([$g['id']]);
            registrar($g['usuario'], 'entrou', $ip);
            header('Location: ./');
            exit;
        }
        anotar_falha('painel:u:' . $u . '|' . $ip, 5);
        anotar_falha('painel:ip:' . $ip, 20);
        sleep(1);
        $msg = 'Usuário ou senha incorretos.';
    }
}
if (isset($_GET['sair'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: ./');
    exit;
}
$gestor = $_SESSION['gestor'] ?? null;
if ($gestor) {
    // sessão parada há muito tempo, ou gestor bloqueado/apagado depois que entrou
    $q = db()->prepare('SELECT ativo, admin, trocar_senha, permissoes FROM gestores WHERE id = ?');
    $q->execute([$gestor['id']]);
    $gq = $q->fetch() ?: ['ativo' => 0, 'admin' => 0, 'trocar_senha' => 0, 'permissoes' => ''];
    $gestor['admin'] = (bool)$gq['admin'];
    $gestor['perms'] = perm_lista($gq['permissoes']);
    $gestor['trocar'] = (bool)$gq['trocar_senha']; // senha provisória: só deixa trocar a senha
    if (time() - (int)($_SESSION['visto'] ?? 0) > PAINEL_INATIVO_MAX || !$gq['ativo']) {
        $_SESSION = [];
        session_destroy();
        session_start(['cookie_httponly' => true, 'cookie_secure' => conexao_https(), 'cookie_samesite' => 'Strict', 'use_strict_mode' => true]);
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
        $gestor = null;
        $msg = 'Sua sessão terminou. Entre de novo.';
    } else {
        $_SESSION['visto'] = time();
    }
}
$logado = (bool)$gestor;
$admin = $logado && !empty($gestor['admin']); // só o admin vê e mexe nas comissões
// o que este gestor pode abrir (o admin pode tudo; os outros, o que o admin liberou em Configurações)
// $area pode ser uma subopção ("rh.lanc.compl") ou um grupo inteiro ("rh.lanc", "rh"): o grupo vale se alguma subopção estiver liberada
$pode = fn(string $area): bool => $admin || ($logado && perm_tem($gestor['perms'] ?? [], $area));
// tipos de lançamento do RH que este gestor pode ver e lançar
$rhTipos = array_values(array_filter(array_keys(RH_TIPOS), fn($t) => $pode('rh.lanc.' . $t)));
$rhTudo = count($rhTipos) === count(RH_TIPOS); // vê todos os tipos: pode imprimir recibo e marcar pago
const PERM_ACOES = [
    'tentar' => 'vendas.lista', 'forcar' => 'vendas.lista', 'descartar' => 'vendas.lista', 'excluir' => 'vendas.lista', 'enviar_agora' => 'vendas.lista',
    'vend_novo' => 'cfg.users', 'vend_senha' => 'cfg.users', 'vend_crm' => 'cfg.users', 'vend_ativo' => 'cfg.users', 'crm_vendedores' => 'cfg.users',
    'plano_salvar' => 'cfg.planos', 'plano_novo' => 'cfg.planos', 'plano_ativo' => 'cfg.planos', 'plano_excluir' => 'cfg.planos', 'plano_mover' => 'cfg.planos', 'planos_ixc' => 'cfg.planos',
    'comissoes_salvar' => 'com.lista', 'comissoes_ixc' => 'com.lista', 'comsup_salvar' => 'com.lista', 'planilha_importar' => 'com.planilha', 'planilha_salvar' => 'com.planilha',
    'rec_salvar' => 'rec.lista', 'rec_excluir' => 'rec.lista', 'rec_buscar' => 'rec.lista', 'rec_mais' => 'rec.lista',
    'rec_teste_salvar' => 'rec.teste', 'rec_tipos_salvar' => 'rec.dash', 'rec_imp_puxar' => 'rec.lista', 'rec_marcar' => 'rec.lista', 'rec_imp_cfg' => 'rec.lista', 'rec_imp_assuntos' => 'rec.lista',
    'rec_regra_salvar' => 'rec.com', 'rec_com_salvar' => 'rec.com', 'rec_pagar' => 'rec.com',
    'inst_salvar' => 'inst.lista', 'inst_excluir' => 'inst.lista', 'inst_buscar' => 'inst.lista', 'inst_mais' => 'inst.lista', 'inst_mais_tec' => 'inst.lista',
    'inst_servicos_salvar' => 'inst.com', 'inst_com_salvar' => 'inst.com', 'inst_pagar' => 'inst.com',
    'inst_imp_puxar' => 'inst.lista', 'inst_imp_cfg' => 'inst.lista', 'inst_ajudante' => 'inst.analise', 'inst_an_decidir' => 'inst.analise', 'inst_an_consultar' => 'inst.analise', 'inst_an_cfg' => 'inst.analise', 'inst_an_assuntos' => '',
    'rh_lanc_salvar' => 'rh.lanc', 'rh_lanc_excluir' => 'rh.lanc', 'rh_func_salvar' => 'rh.func', 'rh_func_ativo' => 'rh.func', 'rh_pagar' => 'rh.fecha', 'rh_sobre_salvar' => 'rh.lanc',
    'recibos_cpf' => 'recibos', 'recibos_ajuste' => 'recibos', 'recibos_juntar' => 'recibos', 'recibos_separar' => 'recibos', 'recibos_ixc' => 'recibos.ixc', 'audit_ok' => 'recibos.audit',
    'colab_buscar' => 'cfg.colab', 'colab_salvar' => 'cfg.colab', 'colab_unir' => 'cfg.colab', 'colab_mostrar' => 'cfg.colab',
    'serv_servico' => 'serv.lanc', 'serv_pagamento' => 'serv.pag', 'serv_excluir' => 'serv', 'serv_audit' => 'serv.audit', 'serv_audit_ok' => 'serv.audit',
    'serv_equipe_salvar' => 'serv.cad', 'serv_equipe_ativo' => 'serv.cad', 'serv_obra_salvar' => 'serv.cad', 'serv_obra_concluir' => 'serv.cad', 'serv_precos_salvar' => 'serv.cad', 'serv_cabos_salvar' => 'serv.cad',
    'aluguel_salvar' => 'aluguel.cad', 'aluguel_ipca' => 'aluguel.cad', 'aluguel_bc' => 'aluguel.cad',
    'cred_salvar' => 'cred.cad', 'cred_lanc' => 'cred.lanc', 'cred_excluir' => 'cred.lanc',
    'forn_salvar' => 'forn.cad', 'forn_excluir' => 'forn.cad',
    'ger_atualizar' => 'ger.ver',
    'dre_puxar' => 'dre.cfg', 'dre_puxar13' => 'dre.cfg', 'dre_conferir_marcar' => 'dre.cfg', 'dre_plano' => 'dre.cfg', 'dre_contas_salvar' => 'dre.cfg', 'dre_metas_salvar' => 'dre.cfg', 'dre_conferir' => 'dre.cfg', 'dre_desconferir' => 'dre.cfg', 'dre_divisao_salvar' => 'dre.cfg', 'dre_divisao_parar' => 'dre.cfg',
];
$fornForm = null; // fornecedor recusado (ex.: telefone inválido): mostra o formulário de novo com o que foi digitado
$recForm = null; // formulário de O.S de recolhimento para mostrar de novo (erro ou "Buscar nome")
$instForm = null; // o mesmo para a O.S de instalação
$rhForm = null; // lançamento do RH que deu erro, para mostrar de novo
$servForm = null; // serviço/pagamento de serviços em execução para mostrar de novo
$rixcRes = null; // resultado do lançamento das contas a pagar no IXC (tela Recibos)
$quem = $gestor['usuario'] ?? '';

// ---- ações ----
/** "109,90", "R$ 109.90", "109" -> "109.90" ('' se vazio) */
function plano_valor(string $v): string
{
    $v = preg_replace('/[^\d,.]/', '', $v);
    if ($v === '') return '';
    if (str_contains($v, ',')) $v = str_replace(['.', ','], ['', '.'], $v);
    return is_numeric($v) && (float)$v > 0 ? number_format((float)$v, 2, '.', '') : '';
}
/** Planos de venda do IXC carregados pelo botão, por nome. */
function planos_ixc_ler(string $arq): array
{
    $out = [];
    if (is_file($arq)) {
        foreach (json_decode((string)file_get_contents($arq), true) ?: [] as $o) $out[$o['nome']] = $o;
    }
    return $out;
}
$arqPlanosIxc = dirname($cfg['banco']) . '/ixc-planos.json';
$ixcPlanos = destino() === 'ixc' ? planos_ixc_ler($arqPlanosIxc) : [];

if ($logado && $_SERVER['REQUEST_METHOD'] === 'POST') {
    confere_csrf();
    $a = $_POST['acao'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    if (!empty($gestor['trocar']) && $a !== 'minha_senha') $a = '';
    if (isset(PERM_ACOES[$a]) && !$pode(PERM_ACOES[$a])) {
        $msg = 'Você não tem permissão para isso. Peça ao admin para liberar em Configurações.';
        $a = '';
    }
    try {
        if ($a === 'tentar') {
            db()->prepare("UPDATE vendas SET status='fila', erro='', tentativas=0 WHERE id=? AND status<>'crm'")->execute([$id]);
            $msg = 'Venda #' . $id . ' voltou para a fila.';
        } elseif ($a === 'forcar') {
            db()->prepare("UPDATE vendas SET status='forcar', erro='', tentativas=0 WHERE id=? AND status<>'crm'")->execute([$id]);
            $msg = 'Venda #' . $id . ' vai ser enviada mesmo com aviso de duplicado.';
        } elseif ($a === 'descartar') {
            db()->prepare("UPDATE vendas SET status='descartada' WHERE id=? AND status<>'crm'")->execute([$id]);
            $msg = 'Venda #' . $id . " descartada (não vai para o $DEST).";
        } elseif ($a === 'excluir') {
            $q = db()->prepare('SELECT v.*, d.nome AS vendedor FROM vendas v JOIN vendedores d ON d.id = v.vendedor_id WHERE v.id = ?');
            $q->execute([$id]);
            if ($v = $q->fetch()) {
                $pdo = db();
                $pdo->beginTransaction();
                $pdo->prepare('INSERT OR REPLACE INTO excluidas (id_app, nome, por) VALUES (?, ?, ?)')->execute([$v['id_app'], $v['nome'], $quem]);
                $pdo->prepare('DELETE FROM vendas WHERE id = ?')->execute([$id]);
                $pdo->commit();
                registrar($quem, 'excluiu venda', "#{$v['id']} {$v['nome']} (vendedor {$v['vendedor']}, situação {$v['status']}" . ($v['crm_id'] ? ", {$v['crm_id']} no $DEST" : '') . ')');
                $msg = "Venda #{$v['id']} de {$v['nome']} excluída do painel." . ($v['status'] === 'crm' && !registro_so_comercial($v['crm_id']) ? " Ela já tinha entrado no $DEST ({$v['crm_id']}): apague lá também, se for o caso." : '');
            }
        } elseif ($a === 'enviar_agora') {
            $r = processar_fila_com_trava(true);
            $msg = $r ? implode(' | ', $r) : 'Nada na fila.';
        } elseif ($a === 'vend_novo') {
            $senha = gerar_senha();
            $novoId = vendedor_novo((string)($_POST['nome'] ?? ''), destino() === 'crm' ? (string)($_POST['crm_vendedor_id'] ?? '') : '', (string)($_POST['usuario'] ?? ''), $senha);
            if (destino() === 'ixc') {
                db()->prepare('UPDATE vendedores SET ixc_vendedor_id=?, ixc_colaborador_id=? WHERE id=?')->execute([trim((string)($_POST['crm_vendedor_id'] ?? '')), so_digitos((string)($_POST['ixc_colaborador_id'] ?? '')), $novoId]);
            }
            $novaSenha = ['quem' => up($_POST['nome'] ?? ''), 'usuario' => usuario_valido((string)$_POST['usuario']), 'senha' => $senha];
            registrar($quem, 'criou vendedor', up($_POST['nome'] ?? '') . ' (' . $novaSenha['usuario'] . ')');
        } elseif ($a === 'vend_senha') {
            $senha = gerar_senha();
            vendedor_definir_acesso($id, (string)($_POST['usuario'] ?? ''), $senha);
            $n = db()->query('SELECT nome FROM vendedores WHERE id=' . $id)->fetchColumn();
            $novaSenha = ['quem' => $n, 'usuario' => usuario_valido((string)$_POST['usuario']), 'senha' => $senha];
            registrar($quem, 'nova senha de vendedor', (string)$n);
        } elseif ($a === 'vend_crm') {
            db()->prepare("UPDATE vendedores SET $colV=? WHERE id=?")->execute([trim((string)$_POST['crm_vendedor_id']), $id]);
            if (destino() === 'ixc' && isset($_POST['ixc_colaborador_id'])) {
                db()->prepare('UPDATE vendedores SET ixc_colaborador_id=? WHERE id=?')->execute([so_digitos((string)$_POST['ixc_colaborador_id']), $id]);
            }
            $msg = 'Vendedor atualizado.';
        } elseif ($a === 'vend_ativo') {
            db()->prepare('UPDATE vendedores SET ativo = 1 - ativo WHERE id=?')->execute([$id]);
            vendedor_derrubar_sessoes($id);
            registrar($quem, 'bloqueou/liberou vendedor', '#' . $id);
            $msg = 'Acesso do vendedor alterado. Se foi bloqueio, o celular dele sai na próxima conexão.';
        } elseif ($a === 'crm_vendedores') {
            if (destino() === 'ixc') {
                $lista = [];
                foreach (ixc()->listar('vendedor', 'id', '0', '>', 500, 'asc') as $o) {
                    if (($o['status'] ?? $o['ativo'] ?? 'A') !== 'I' && ($o['ativo'] ?? 'S') !== 'N') $lista[] = ['valor' => (string)$o['id'], 'texto' => up($o['nome'] ?? '')];
                }
                file_put_contents(dirname($cfg['banco']) . '/ixc-vendedores.json', json_encode($lista, JSON_UNESCAPED_UNICODE));
                $cols = [];
                foreach (ixc()->listar('funcionarios', 'id', '0', '>', 1000, 'asc') as $o) {
                    if (($o['ativo'] ?? 'S') === 'N') continue;
                    $cols[] = ['valor' => (string)$o['id'], 'texto' => up($o['funcionario'] ?? ($o['nome'] ?? ''))];
                }
                file_put_contents(dirname($cfg['banco']) . '/ixc-colaboradores.json', json_encode($cols, JSON_UNESCAPED_UNICODE));
                // liga sozinho quem ainda não tem colaborador e tem o mesmo nome no IXC
                $porNome = [];
                foreach ($cols as $c) $porNome[up(sem_acento($c['texto']))][] = $c['valor'];
                $ligados = 0;
                foreach (db()->query("SELECT id, nome FROM vendedores WHERE ixc_colaborador_id = ''")->fetchAll() as $vd) {
                    $ids = $porNome[up(sem_acento((string)$vd['nome']))] ?? [];
                    if (count($ids) === 1) {
                        db()->prepare('UPDATE vendedores SET ixc_colaborador_id=? WHERE id=?')->execute([$ids[0], $vd['id']]);
                        $ligados++;
                    }
                }
                $msg = count($lista) . ' vendedores e ' . count($cols) . ' colaboradores carregados do IXC' . ($ligados ? "; $ligados ligados pelo nome" : '') . '.';
            } else {
                $lista = Crm::opcoes(crm()->abrir('/novo-lead.php'), 'vendedor_id');
                file_put_contents(dirname($cfg['banco']) . '/crm-vendedores.json', json_encode($lista, JSON_UNESCAPED_UNICODE));
            }
            $msg = $msg ?: count($lista) . " vendedores carregados do $DEST.";
        } elseif ($a === 'plano_novo' || $a === 'plano_salvar') {
            $nome = up(preg_replace('/\s+/', ' ', trim((string)($_POST['nome'] ?? ''))));
            if ($nome === '') throw new RuntimeException('Digite o nome do plano.');
            $valor = plano_valor((string)($_POST['valor'] ?? ''));
            if ($valor === '' && isset($ixcPlanos[$nome]) && $ixcPlanos[$nome]['valor'] !== '') $valor = $ixcPlanos[$nome]['valor'];
            $q = db()->prepare('SELECT id FROM planos WHERE nome = ? AND id <> ?');
            $q->execute([$nome, $a === 'plano_novo' ? 0 : $id]);
            if ($q->fetchColumn()) throw new RuntimeException("O plano \"$nome\" já está na lista.");
            if ($a === 'plano_novo') {
                $ordem = (int)db()->query('SELECT COALESCE(MAX(ordem), 0) + 1 FROM planos')->fetchColumn();
                db()->prepare('INSERT INTO planos (nome, valor, ordem) VALUES (?, ?, ?)')->execute([$nome, $valor, $ordem]);
                registrar($quem, 'criou plano', $nome);
                $msg = "Plano $nome criado. Os celulares recebem a lista nova na próxima vez que abrirem o app com internet.";
            } else {
                db()->prepare('UPDATE planos SET nome = ?, valor = ? WHERE id = ?')->execute([$nome, $valor, $id]);
                registrar($quem, 'alterou plano', $nome);
                $msg = "Plano $nome salvo.";
            }
            if ($ixcPlanos && !isset($ixcPlanos[$nome])) $msg .= " Atenção: não achei um plano de venda com esse nome no IXC.";
        } elseif ($a === 'plano_ativo') {
            db()->prepare('UPDATE planos SET ativo = 1 - ativo WHERE id = ?')->execute([$id]);
            registrar($quem, 'escondeu/mostrou plano', '#' . $id);
            $msg = 'Plano alterado.';
        } elseif ($a === 'plano_excluir') {
            db()->prepare('DELETE FROM planos WHERE id = ?')->execute([$id]);
            registrar($quem, 'excluiu plano', '#' . $id);
            $msg = 'Plano excluído. As vendas antigas com ele não mudam.';
        } elseif ($a === 'plano_mover') {
            $ids = db()->query('SELECT id FROM planos ORDER BY ordem, nome')->fetchAll(PDO::FETCH_COLUMN);
            $i = array_search($id, array_map('intval', $ids), true);
            $j = $i === false ? false : $i + (($_POST['dir'] ?? '') === 'cima' ? -1 : 1);
            if ($i !== false && isset($ids[$j])) {
                [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
                $up = db()->prepare('UPDATE planos SET ordem = ? WHERE id = ?');
                foreach ($ids as $n => $pid) $up->execute([$n + 1, $pid]);
            }
        } elseif ($a === 'planos_ixc') {
            $lista = [];
            foreach (ixc()->listar('vd_contratos', 'id', '0', '>', 1000, 'asc') as $o) {
                if (($o['Ativo'] ?? $o['ativo'] ?? 'S') === 'N') continue;
                $lista[] = ['id' => (string)$o['id'], 'nome' => up($o['nome'] ?? ''), 'valor' => plano_valor((string)($o['valor_contrato'] ?? ''))];
            }
            file_put_contents($arqPlanosIxc, json_encode($lista, JSON_UNESCAPED_UNICODE));
            $ixcPlanos = planos_ixc_ler($arqPlanosIxc);
            $msg = count($lista) . ' planos de venda ativos carregados do IXC. Escolha abaixo quais aparecem no app.';
        } elseif ($a === 'gest_novo') {
            if (!$admin) throw new RuntimeException('Só um gestor admin pode criar gestores.');
            $u = usuario_valido((string)($_POST['usuario'] ?? ''));
            if ($u === '' || up($_POST['nome'] ?? '') === '') throw new RuntimeException('Preencha nome e usuário (3 a 40 letras minúsculas, números, ponto ou hífen).');
            $q = db()->prepare('SELECT 1 FROM gestores WHERE usuario = ?');
            $q->execute([$u]);
            if ($q->fetchColumn()) throw new RuntimeException("Já existe o gestor \"$u\".");
            $senha = gerar_senha();
            db()->prepare('INSERT INTO gestores (usuario, nome, senha_hash, trocar_senha, permissoes) VALUES (?, ?, ?, 1, ?)')->execute([$u, up($_POST['nome']), password_hash($senha, PASSWORD_DEFAULT), PERM_PADRAO_NOVO]);
            $novaSenha = ['quem' => up($_POST['nome']), 'usuario' => $u, 'senha' => $senha];
            registrar($quem, 'criou gestor', $u);
            $msg = 'Gestor criado só com acesso a Vendas. Libere o resto em Configurações.';
        } elseif ($a === 'comissoes_salvar') {
            $n = comissoes_salvar((array)($_POST['c'] ?? []), $quem);
            registrar($quem, 'salvou comissões', $n . ' venda(s)');
            $msg = "Comissões salvas ($n venda" . ($n === 1 ? '' : 's') . ').';
        } elseif ($a === 'comsup_salvar') {
            $mesS = (string)($_POST['mes'] ?? '');
            $n = comissao_sup_salvar($mesS, (array)($_POST['sup'] ?? []), $quem);
            registrar($quem, 'salvou comissão do supervisor', mes_nome($mesS));
            $msg = 'Comissão do supervisor de ' . mes_nome($mesS) . ' salva.';
        } elseif ($a === 'comissoes_ixc') {
            $n = comissoes_atualizar_ixc(300);
            registrar($quem, 'atualizou comissões do IXC', (string)$n);
            $msg = $n ? "$n venda(s) atualizadas com dados do IXC." : 'Nada novo no IXC: o que dava para achar já está preenchido.';
        } elseif ($a === 'imp_conferir' || $a === 'imp_gravar') {
            if (!$admin) throw new RuntimeException('Só o admin importa vendas.');
            if ($a === 'imp_conferir') {
                $arq = $_FILES['csv'] ?? null;
                if (!$arq || ($arq['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$arq['tmp_name'])) throw new RuntimeException('Escolha o arquivo CSV.');
                $dp = imp_data((string)($_POST['data_padrao'] ?? ''));
                if ($dp === '') throw new RuntimeException('Escolha a data da venda para as linhas sem data.');
                $_SESSION['imp_vendas'] = ['vend' => (int)($_POST['vend'] ?? 0), 'linhas' => imp_conferir(imp_ler_csv((string)$arq['tmp_name']), $dp, !empty($_POST['usar_ixc']))];
                $msg = 'Confira a lista abaixo e importe as linhas marcadas.';
            } else {
                $imp = $_SESSION['imp_vendas'] ?? null;
                if (!$imp) throw new RuntimeException('Mande o arquivo de novo.');
                $marc = array_map('intval', (array)($_POST['linha'] ?? []));
                $sel = array_values(array_intersect_key($imp['linhas'], array_flip($marc)));
                $n = imp_gravar($sel, (int)($_POST['vend'] ?? $imp['vend']), $quem);
                unset($_SESSION['imp_vendas']);
                registrar($quem, 'importou vendas de fora do sistema', $n . ' linha(s)');
                $msg = "$n venda(s)/upgrade(s) importada(s). Elas aparecem em Vendas e Comissões, sem nada no IXC.";
            }
        } elseif ($a === 'imp_cancelar') {
            unset($_SESSION['imp_vendas']);
        } elseif ($a === 'planilha_importar') { // PLANILHA-TEMP
            $arq = $_FILES['csv'] ?? null;
            if (!$arq || ($arq['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$arq['tmp_name'])) throw new RuntimeException('Escolha o arquivo CSV da planilha.');
            if (planilha_qtd() > 0 && empty($_POST['substituir'])) throw new RuntimeException('Já tem uma planilha importada. Marque "trocar tudo" para importar de novo (o que você marcou aqui se perde).');
            $n = planilha_importar((string)$arq['tmp_name'], $quem);
            registrar($quem, 'importou comissões da planilha', $n . ' linha(s)');
            $msg = "Planilha importada: $n linhas.";
        } elseif ($a === 'planilha_salvar') { // PLANILHA-TEMP
            $n = planilha_salvar((array)($_POST['pl'] ?? []), $quem);
            registrar($quem, 'salvou comissões da planilha', $n . ' linha(s)');
            $msg = $n ? "Comissões da planilha salvas ($n linha" . ($n === 1 ? '' : 's') . ' alterada' . ($n === 1 ? '' : 's') . ').' : 'Nada mudou.';
            if (empty($_POST['pl_fim'])) $msg .= ' Atenção: a tela era grande demais e parte não chegou ao servidor. Filtre por vendedor e salve de novo o que faltou.';
        } elseif ($a === 'gest_admin' && $id !== $gestor['id']) {
            if (!$admin) throw new RuntimeException('Só um gestor admin pode dar ou tirar admin.');
            db()->prepare('UPDATE gestores SET admin = 1 - admin WHERE id = ?')->execute([$id]);
            registrar($quem, 'deu/tirou admin', '#' . $id);
            $msg = 'Permissão de admin alterada.';
        } elseif ($a === 'supervisor_salvar') {
            if (!$admin) throw new RuntimeException('Só o gestor admin define o supervisor.');
            $sid = (int)($_POST['supervisor'] ?? 0);
            db()->exec('UPDATE vendedores SET supervisor = 0');
            if ($sid) db()->prepare('UPDATE vendedores SET supervisor = 1 WHERE id = ?')->execute([$sid]);
            $nomeS = $sid ? (string)db()->query('SELECT nome FROM vendedores WHERE id = ' . $sid)->fetchColumn() : '';
            registrar($quem, 'definiu supervisor', $nomeS ?: 'nenhum');
            $msg = $nomeS ? "$nomeS agora é o supervisor: a meta e o resultado dele são a soma dos outros vendedores." : 'Sem supervisor.';
        } elseif ($a === 'perm_salvar') {
            if (!$admin) throw new RuntimeException('Só o gestor admin mexe nas permissões.');
            $ids = array_map('intval', (array)($_POST['ids'] ?? []));
            perm_salvar((array)($_POST['perm'] ?? []), $ids);
            $resumo = [];
            $qn = db()->prepare('SELECT usuario, permissoes FROM gestores WHERE id = ? AND admin = 0');
            foreach ($ids as $gid) { $qn->execute([$gid]); if ($r = $qn->fetch()) $resumo[] = $r['usuario'] . ' = ' . ($r['permissoes'] ?: 'nada'); }
            registrar($quem, 'alterou permissões', implode('; ', $resumo));
            $msg = 'Permissões salvas.';
        } elseif ($a === 'gest_senha' && $id !== $gestor['id']) {
            if (!$admin) throw new RuntimeException('Só um gestor admin pode trocar a senha de outro gestor.');
            $g = db()->query('SELECT nome, usuario FROM gestores WHERE id = ' . $id)->fetch();
            if (!$g) throw new RuntimeException('Gestor não encontrado.');
            $senha = gerar_senha();
            db()->prepare('UPDATE gestores SET senha_hash = ?, trocar_senha = 1 WHERE id = ?')->execute([password_hash($senha, PASSWORD_DEFAULT), $id]);
            $novaSenha = ['quem' => $g['nome'], 'usuario' => $g['usuario'], 'senha' => $senha];
            registrar($quem, 'nova senha de gestor', $g['usuario']);
        } elseif ($a === 'gest_ativo' && $id !== $gestor['id']) {
            if (!$admin) throw new RuntimeException('Só um gestor admin pode bloquear ou liberar gestores.');
            db()->prepare('UPDATE gestores SET ativo = 1 - ativo WHERE id = ?')->execute([$id]);
            registrar($quem, 'bloqueou/liberou gestor', '#' . $id);
            $msg = 'Acesso do gestor alterado.';
        } elseif ($a === 'metas_salvar' && $admin) { // só o admin define as metas
            $mesMeta = (string)($_POST['mes'] ?? '');
            $n = dash_metas_salvar($mesMeta, (array)($_POST['meta'] ?? []), $quem);
            registrar($quem, 'salvou metas', mes_nome($mesMeta) . " ($n vendedores)");
            $msg = 'Metas de ' . mes_nome($mesMeta) . ' salvas.';
        } elseif ($a === 'metas_copiar' && $admin) {
            $mesMeta = (string)($_POST['mes'] ?? '');
            $n = dash_metas_copiar($mesMeta, $quem);
            if ($n) registrar($quem, 'copiou metas', mes_nome($mesMeta) . " ($n vendedores)");
            $msg = $n ? "Metas de " . mes_nome(mes_soma($mesMeta, -1)) . " copiadas para $n vendedores. Confira e salve se mudar algo." : 'Nada para copiar: o mês anterior não tem metas, ou este mês já tem meta para todos.';
        } elseif ($a === 'rec_mais') { // + Adicionar equipamento: mostra o formulário de novo com uma linha a mais
            $recForm = (array)($_POST['r'] ?? []);
            $recForm['id'] = $id;
            $recForm['linhas_eq'] = count((array)($recForm['eq'] ?? [])) + 1;
        } elseif ($a === 'rec_buscar') {
            $recForm = (array)($_POST['r'] ?? []);
            $recForm['id'] = $id;
            if (destino() !== 'ixc') throw new RuntimeException('A busca só funciona com o IXC. Preencha à mão.');
            if (so_digitos((string)($recForm['os'] ?? '')) !== '') {
                $o = rec_os_ixc((string)$recForm['os']);
                if (!$o) throw new RuntimeException('Não achei a O.S nº ' . so_digitos((string)$recForm['os']) . ' no IXC. Confira o número.');
                foreach (['cliente', 'contrato', 'abertura', 'fechamento'] as $k) if ($o[$k] !== '') $recForm[$k] = $o[$k];
                $avisos = [];
                if ($o['tecnico'] !== '') {
                    if ($tid = rec_tecnico_por_nome($o['tecnico'])) $recForm['tecnico_id'] = $tid;
                }
                if (empty($recForm['tecnico_id']) && count($soAtivos = rec_tecnicos(true)) === 1) $recForm['tecnico_id'] = $soAtivos[0]['id']; // um recolhedor só: já vem escolhido
                if (!$o['finalizada'] || $o['fechamento'] === '') $avisos[] = 'a O.S ainda não está finalizada no IXC, então o fechamento não veio';
                $msg = 'O.S ' . so_digitos((string)$recForm['os']) . ($o['assunto'] !== '' ? " ({$o['assunto']})" : '') . ' carregada do IXC (só leitura, nada foi gravado lá). Confira e preencha MAC e modelo dos equipamentos.' . ($avisos ? ' Atenção: ' . implode('; ', $avisos) . '.' : '');
            } else {
                $nomeIxc = rec_nome_ixc((string)($recForm['contrato'] ?? ''));
                if ($nomeIxc === '') throw new RuntimeException('Não achei esse contrato no IXC. Confira o número ou digite o nome do cliente.');
                $recForm['cliente'] = $nomeIxc;
                $msg = 'Nome do cliente preenchido pelo IXC (só leitura, nada foi gravado lá).';
            }
        } elseif ($a === 'rec_salvar') {
            $recForm = (array)($_POST['r'] ?? []);
            $recForm['id'] = $id;
            $antes = $id ? rec_um($id) : null;
            [$rid, $aviso] = rec_salvar($recForm, $id, $quem);
            $rr = rec_um($rid);
            registrar($quem, $id ? 'corrigiu O.S de recolhimento' : 'lançou O.S de recolhimento', "#$rid {$rr['cliente']} contrato {$rr['contrato']} ({$rr['qtd']} equip.)");
            $msg = ($antes && $antes['situacao'] !== 'ok' ? "Equipamentos de {$rr['cliente']} salvos ({$rr['qtd']} equip.): a O.S foi para Recolhidos." : ($id ? 'O.S corrigida.' : "O.S de {$rr['cliente']} lançada ({$rr['qtd']} equipamento" . ($rr['qtd'] == 1 ? '' : 's') . ').')) . ($aviso ? ' ' . $aviso : '');
            $recForm = null;
            $_GET['mes'] = substr($rr['fechamento'], 0, 7);
        } elseif ($a === 'rec_teste_salvar') {
            $rr = rec_teste_salvar($id, (array)($_POST['t'] ?? []), $quem);
            $tsR = rec_testes($rr);
            $nOk = count(array_filter($tsR, fn($x) => $x['r'] === 'ok'));
            $faltaEst = count(array_filter($tsR, fn($x) => $x['r'] === 'ok' && !$x['est']));
            registrar($quem, 'testou equipamentos do recolhimento', "#$id {$rr['cliente']} O.S {$rr['os']} ($nOk de " . count($tsR) . ' OK)');
            $msg = "Teste da O.S de {$rr['cliente']} salvo: $nOk de " . count($tsR) . ' OK.' . ($faltaEst ? " Falta dar entrada de $faltaEst no estoque do IXC (à mão) e marcar aqui." : '');
        } elseif ($a === 'rec_tipos_salvar') {
            $n = rec_tipos_salvar((array)($_POST['tipo'] ?? []), $quem);
            if ($n) registrar($quem, 'marcou tipo dos modelos de equipamento', "$n modelo(s)");
            $msg = $n ? "Tipo de $n modelo" . ($n === 1 ? '' : 's') . ' salvo. O relatório já conta com ele.' : 'Nada mudou.';
        } elseif ($a === 'rec_imp_puxar') {
            $mesR = (string)($_POST['mes'] ?? '');
            $r = rec_imp_puxar($mesR);
            registrar($quem, 'puxou O.S de recolhimento do IXC', mes_nome($mesR) . " ({$r['novas']} novas)");
            $msg = $r['novas'] ? "{$r['novas']} O.S de recolhimento fechadas em " . mes_nome($mesR) . ' puxadas do IXC (só leitura). As recolhidas estão em "A preencher": falta colocar os equipamentos.' . ($r['ja'] ? " {$r['ja']} já estavam aqui." : '') . ($r['nao'] ? " {$r['nao']} delas fecharam como não recolhido e foram para \"Fechadas sem recolher\"." : '')
                : 'Nenhuma O.S de recolhimento nova fechada em ' . mes_nome($mesR) . ($r['ja'] ? " ({$r['ja']} já estavam aqui)." : '.');
        } elseif ($a === 'rec_marcar') {
            $sit = (string)($_POST['sit'] ?? '');
            $rr = rec_marcar($id, $sit, (string)($_POST['motivo'] ?? ''), $quem);
            registrar($quem, $sit === 'nao' ? 'marcou O.S de recolhimento como fechada sem recolher' : 'voltou O.S de recolhimento para a preencher', "#$id {$rr['cliente']} O.S {$rr['os']}");
            $msg = $sit === 'nao' ? "O.S de {$rr['cliente']} foi para \"Fechadas sem recolher\". Se o equipamento chegar depois, use Preencher." : "O.S de {$rr['cliente']} voltou para \"A preencher\".";
        } elseif ($a === 'rec_imp_cfg' || $a === 'rec_imp_assuntos') {
            if (!$admin) throw new RuntimeException('Só o gestor admin escolhe os assuntos.');
            if ($a === 'rec_imp_assuntos') {
                $n = inst_an_assuntos_ixc();
                registrar($quem, 'carregou assuntos de O.S do IXC (recolhimento)', (string)$n);
                $msg = "$n assuntos de O.S carregados do IXC. Marque os que são recolhimento e salve.";
            } else {
                $n = rec_imp_config_salvar(array_keys(array_filter((array)($_POST['ass'] ?? []))));
                registrar($quem, 'escolheu assuntos de recolhimento para puxar do IXC', (string)$n);
                $msg = "$n assunto(s) de O.S marcados como recolhimento.";
            }
        } elseif ($a === 'rec_excluir') {
            $rr = rec_um($id);
            rec_excluir($id);
            if ($rr) registrar($quem, 'excluiu O.S de recolhimento', "#$id {$rr['cliente']} contrato {$rr['contrato']}");
            $msg = 'O.S excluída.';
        } elseif ($a === 'rec_tec_novo') {
            if (!$admin) throw new RuntimeException('Só o gestor admin mexe na lista de recolhedores.');
            $nt = up(preg_replace('/\s+/', ' ', trim((string)($_POST['nome'] ?? ''))) ?? '');
            if ($nt === '') throw new RuntimeException('Digite o nome do recolhedor.');
            db()->prepare('INSERT OR IGNORE INTO rec_tecnicos (nome) VALUES (?)')->execute([$nt]);
            registrar($quem, 'cadastrou recolhedor', $nt);
            $msg = "Recolhedor $nt na lista.";
        } elseif ($a === 'rec_tec_ativo') {
            if (!$admin) throw new RuntimeException('Só o gestor admin mexe na lista de recolhedores.');
            db()->prepare('UPDATE rec_tecnicos SET ativo = 1 - ativo WHERE id = ?')->execute([$id]);
            registrar($quem, 'escondeu/mostrou recolhedor', '#' . $id);
            $msg = 'Recolhedor alterado. As O.S antigas dele não mudam.';
        } elseif ($a === 'rec_regra_salvar') {
            $fixoN = fn(string $c) => up(preg_replace('/\s+/', ' ', trim((string)($_POST[$c] ?? ''))) ?? '');
            db()->prepare('UPDATE rec_regra SET valor_fin = ?, valor_tec = ?, valor_teste = ?, base = ?, so_funcionando = ?, fixo_fin = ?, fixo_tec = ?, fixo_teste = ?, exige_teste = ? WHERE id = 1')
                ->execute([dinheiro((string)($_POST['valor_fin'] ?? '')), dinheiro((string)($_POST['valor_tec'] ?? '')), dinheiro((string)($_POST['valor_teste'] ?? '')), ($_POST['base'] ?? '') === 'os' ? 'os' : 'eq', empty($_POST['so_funcionando']) ? 0 : 1, $fixoN('fixo_fin'), $fixoN('fixo_tec'), $fixoN('fixo_teste'), empty($_POST['pagar_sem_teste']) ? 1 : 0]);
            $mesR = preg_match('/^\d{4}-\d{2}$/', (string)($_POST['mes'] ?? '')) ? (string)$_POST['mes'] : date('Y-m');
            $n = rec_aplicar_regra($mesR, !empty($_POST['sobrescrever']));
            registrar($quem, 'salvou valor padrão do recolhimento', mes_nome($mesR) . " ($n O.S preenchidas)");
            $msg = 'Valor padrão salvo.' . ($n ? " $n O.S de " . mes_nome($mesR) . ' preenchidas com ele.' : '');
        } elseif ($a === 'rec_com_salvar' || $a === 'rec_pagar') {
            $n = rec_comissao_salvar((array)($_POST['c'] ?? []), $quem);
            if ($n) registrar($quem, 'salvou comissão do recolhimento', "$n O.S");
            $msg = $n ? "Comissão salva ($n O.S alterada" . ($n === 1 ? '' : 's') . ').' : 'Nada mudou.';
            if ($a === 'rec_pagar') {
                $mesR = (string)($_POST['mes'] ?? '');
                $pg = (string)($_POST['pago_em'] ?? '');
                $n = rec_pagar($mesR, $pg, $quem);
                registrar($quem, 'pagou comissão do recolhimento', mes_nome($mesR) . " ($n O.S, pago em " . mes_nome($pg) . ')');
                $msg = $n ? "$n O.S conferidas marcadas como pagas em " . mes_nome($pg) . '.' : 'Nenhuma O.S conferida (✔) e ainda não paga neste mês.';
            }
        } elseif ($a === 'inst_mais' || $a === 'inst_mais_tec') { // + Adicionar equipamento / técnico: mostra o formulário de novo com uma linha a mais
            $instForm = (array)($_POST['r'] ?? []);
            $instForm['id'] = $id;
            if ($a === 'inst_mais') $instForm['linhas_eq'] = count((array)($instForm['eq'] ?? [])) + 1;
            else $instForm['linhas_tec'] = min(INST_MAX_TEC, count((array)($instForm['tec'] ?? [])) + 1);
            $instForm['linhas_eq'] ??= count((array)($instForm['eq'] ?? []));
            $instForm['linhas_tec'] ??= count((array)($instForm['tec'] ?? []));
        } elseif ($a === 'inst_buscar') {
            $instForm = (array)($_POST['r'] ?? []);
            $instForm['id'] = $id;
            $instForm['linhas_eq'] = count((array)($instForm['eq'] ?? []));
            $instForm['linhas_tec'] = count((array)($instForm['tec'] ?? []));
            if (destino() !== 'ixc') throw new RuntimeException('A busca só funciona com o IXC. Preencha à mão.');
            if (so_digitos((string)($instForm['os'] ?? '')) !== '') {
                $o = rec_os_ixc((string)$instForm['os']);
                if (!$o) throw new RuntimeException('Não achei a O.S nº ' . so_digitos((string)$instForm['os']) . ' no IXC. Confira o número.');
                foreach (['cliente', 'contrato', 'abertura', 'fechamento', 'assunto'] as $k) if ($o[$k] !== '') $instForm[$k] = $o[$k];
                if (empty($instForm['servico_id']) && ($sid = inst_lista_por_nome('servico', $o['assunto']))) $instForm['servico_id'] = $sid; // assunto da O.S com o mesmo nome de um serviço
                $avisos = [];
                if ($o['tecnico'] !== '') {
                    // técnico da O.S no IXC: entra como o primeiro (e vai para a lista de técnicos se ainda não estiver)
                    $tid = inst_tecnico_por_nome($o['tecnico'], true);
                    $ja = array_values(array_filter(array_map('intval', (array)($instForm['tec'] ?? []))));
                    if ($tid && !in_array($tid, $ja, true)) array_unshift($ja, $tid);
                    $instForm['tec'] = $ja;
                    $instForm['linhas_tec'] = count($ja);
                } else {
                    $avisos[] = 'a O.S não tem técnico no IXC, escolha quem fez';
                }
                if (!$o['finalizada'] || $o['fechamento'] === '') $avisos[] = 'a O.S ainda não está finalizada no IXC, então o fechamento não veio';
                $msg = 'O.S ' . so_digitos((string)$instForm['os']) . ($o['assunto'] !== '' ? " ({$o['assunto']})" : '') . ' carregada do IXC (só leitura, nada foi gravado lá). Confira, acrescente o outro técnico se foram dois e os equipamentos recolhidos, se teve.' . ($avisos ? ' Atenção: ' . implode('; ', $avisos) . '.' : '');
            } else {
                $nomeIxc = rec_nome_ixc((string)($instForm['contrato'] ?? ''));
                if ($nomeIxc === '') throw new RuntimeException('Não achei esse contrato no IXC. Confira o número ou digite o nome do cliente.');
                $instForm['cliente'] = $nomeIxc;
                $msg = 'Nome do cliente preenchido pelo IXC (só leitura, nada foi gravado lá).';
            }
        } elseif ($a === 'inst_salvar') {
            $instForm = (array)($_POST['r'] ?? []);
            $instForm['id'] = $id;
            $instForm['linhas_eq'] = count((array)($instForm['eq'] ?? []));
            $instForm['linhas_tec'] = count((array)($instForm['tec'] ?? []));
            [$iid, $aviso] = inst_salvar($instForm, $id, $quem);
            $ii = inst_um($iid);
            $nomesT = implode(' e ', array_column($ii['tecs'], 'nome'));
            registrar($quem, $id ? 'corrigiu O.S de instalação' : 'lançou O.S de instalação', "#$iid {$ii['cliente']} contrato {$ii['contrato']} ($nomesT)");
            $msg = ($id ? 'O.S corrigida.' : "Instalação de {$ii['cliente']} lançada ($nomesT).") . ($aviso ? ' ' . $aviso : '');
            $instForm = null;
            $_GET['mes'] = substr($ii['fechamento'], 0, 7);
        } elseif ($a === 'inst_excluir') {
            $ii = inst_um($id);
            inst_excluir($id);
            if ($ii) registrar($quem, 'excluiu O.S de instalação', "#$id {$ii['cliente']} contrato {$ii['contrato']}");
            $msg = 'O.S excluída.';
        } elseif ($a === 'inst_lista_novo' || $a === 'inst_lista_ativo') {
            $tl = (string)($_POST['tipo'] ?? '');
            if ($tl === 'servico' ? !$pode('inst.com') : !$admin) throw new RuntimeException($tl === 'servico' ? 'Você não tem permissão para a comissão da instalação.' : 'Só o gestor admin mexe nas listas da instalação.');
            if (!isset(INST_LISTAS[$tl])) throw new RuntimeException('Lista desconhecida.');
            $rot = ['tec' => 'técnico', 'agenda' => 'quem agenda', 'servico' => 'tipo de serviço'][$tl];
            if ($a === 'inst_lista_novo') {
                $nt = up(preg_replace('/\s+/', ' ', trim((string)($_POST['nome'] ?? ''))) ?? '');
                if ($nt === '') throw new RuntimeException('Digite o nome.');
                inst_lista_por_nome($tl, $nt, true);
                registrar($quem, "cadastrou $rot (instalação)", $nt);
                $msg = "$nt na lista.";
            } else {
                inst_lista_ativo($tl, $id);
                registrar($quem, "escondeu/mostrou $rot (instalação)", '#' . $id);
                $msg = 'Lista alterada. As O.S antigas não mudam.';
            }
        } elseif ($a === 'inst_servicos_salvar') {
            inst_servicos_salvar((array)($_POST['sv'] ?? []));
            $mesI = preg_match('/^\d{4}-\d{2}$/', (string)($_POST['mes'] ?? '')) ? (string)$_POST['mes'] : date('Y-m');
            $n = inst_aplicar_regra($mesI, !empty($_POST['sobrescrever']));
            registrar($quem, 'salvou valores por serviço da instalação', mes_nome($mesI) . " ($n O.S preenchidas)");
            $msg = 'Valores por serviço salvos.' . ($n ? " $n O.S de " . mes_nome($mesI) . ' preenchidas com eles.' : '');
        } elseif ($a === 'inst_com_salvar' || $a === 'inst_pagar') {
            $n = inst_comissao_salvar((array)($_POST['c'] ?? []), $quem);
            if ($n) registrar($quem, 'salvou comissão da instalação', "$n O.S");
            $msg = $n ? "Comissão salva ($n O.S alterada" . ($n === 1 ? '' : 's') . ').' : 'Nada mudou.';
            if ($a === 'inst_pagar') {
                $mesI = (string)($_POST['mes'] ?? '');
                $pg = (string)($_POST['pago_em'] ?? '');
                $n = inst_pagar($mesI, $pg, $quem);
                registrar($quem, 'pagou comissão da instalação', mes_nome($mesI) . " ($n O.S, pago em " . mes_nome($pg) . ')');
                $msg = $n ? "$n O.S conferidas marcadas como pagas em " . mes_nome($pg) . '.' : 'Nenhuma O.S conferida (✔) e ainda não paga neste mês.';
            }
        } elseif ($a === 'inst_imp_puxar') {
            $mesI = (string)($_POST['mes'] ?? '');
            $r = inst_imp_puxar($mesI);
            registrar($quem, 'puxou instalações concluídas do IXC', mes_nome($mesI) . " ({$r['novas']} novas)");
            $msg = $r['novas'] ? "{$r['novas']} instalação(ões) de " . mes_nome($mesI) . ' puxadas do IXC (só leitura) e colocadas na análise de 30 dias.' . ($r['sem_tec'] ? " {$r['sem_tec']} sem técnico no IXC: use Corrigir para escolher quem fez." : '') . ($r['ja'] ? " {$r['ja']} já estavam aqui." : '') . ($r['ajudantes'] ? " Ajudante lido da O.S em {$r['ajudantes']}." : '')
                : ($r['ajudantes'] ? "Ajudante lido da O.S (linha AJUDANTE:) em {$r['ajudantes']} instalação(ões). " : '') . 'Nenhuma O.S nova finalizada em ' . mes_nome($mesI) . ' com esses assuntos' . ($r['ja'] ? " ({$r['ja']} já estavam aqui)." : '.');
            if ($r['novas']) inst_an_atualizar(300, $mesI);
        } elseif ($a === 'inst_imp_cfg') {
            if (!$admin) throw new RuntimeException('Só o gestor admin escolhe os assuntos.');
            $n = inst_imp_config_salvar((array)($_POST['imp'] ?? []));
            registrar($quem, 'escolheu assuntos de instalação para puxar do IXC', (string)$n);
            $msg = "$n assunto(s) de O.S marcados como instalação.";
        } elseif ($a === 'inst_ajudante') {
            $ii = inst_ajudante_salvar($id, (string)($_POST['ajudante'] ?? ''), $quem, (int)($_POST['tecnico'] ?? 0));
            $nomesT = implode(' e ', array_column($ii['tecs'], 'nome'));
            registrar($quem, 'informou ajudante da instalação', "#$id {$ii['cliente']}: " . ($ii['ajudante'] === 'N' ? 'sem ajudante' : 'equipe ' . $nomesT));
            $msg = "{$ii['cliente']}: " . ($ii['ajudante'] === 'N' ? "sem ajudante ($nomesT sozinho)." : "equipe $nomesT (fica em dupla na comissão).");
        } elseif ($a === 'inst_an_decidir') {
            $dec = (string)($_POST['decisao'] ?? '');
            inst_an_decidir($id, $dec, (string)($_POST['motivo'] ?? ''), $quem);
            $ii = inst_um($id);
            $rotDec = ['pagar' => 'pagar a comissão', 'nao_pagar' => 'não pagar os técnicos', '' => 'voltar para analisar'][$dec];
            registrar($quem, 'decidiu análise da instalação', "#$id {$ii['cliente']}: $rotDec" . ($dec === 'nao_pagar' ? ' (' . $ii['an_motivo'] . ')' : ''));
            $msg = "{$ii['cliente']}: " . ($dec === 'pagar' ? 'comissão liberada. Agora é só conferir (✔) na Comissão da instalação.' : ($dec === 'nao_pagar' ? 'técnicos não recebem por esta instalação (quem agendou continua recebendo). Confira (✔) na Comissão da instalação para fechar.' : 'voltou para analisar.'));
        } elseif ($a === 'inst_an_consultar') {
            if (destino() !== 'ixc') throw new RuntimeException('A análise da instalação só funciona com o IXC.');
            $mesI = preg_match('/^\d{4}-\d{2}$/', (string)($_POST['mes'] ?? '')) ? (string)$_POST['mes'] : '';
            $n = inst_an_atualizar(300, $mesI);
            registrar($quem, 'consultou O.S da análise da instalação no IXC', ($mesI !== '' ? mes_nome($mesI) : 'todas') . " ($n)");
            $msg = $n ? "$n instalação(ões) consultadas no IXC (só leitura, nada foi gravado lá)." : 'Nada para consultar: as instalações deste mês já têm resultado final, decisão ou estão fora da regra.';
        } elseif ($a === 'inst_an_cfg' || $a === 'inst_an_assuntos') {
            if (!$admin) throw new RuntimeException('Só o gestor admin muda a regra da análise da instalação.');
            if ($a === 'inst_an_assuntos') {
                $n = inst_an_assuntos_ixc();
                registrar($quem, 'carregou assuntos de O.S do IXC (análise da instalação)', (string)$n);
                $msg = "$n assuntos de O.S carregados do IXC. Desmarque os que não contam e salve.";
            } else {
                inst_an_config_salvar($_POST);
                $c = inst_an_config();
                registrar($quem, 'salvou regra da análise da instalação', "{$c['dias']} dias, desde {$c['desde']}, " . count($c['contam']) . ' assunto(s) contam');
                $msg = 'Regra da análise salva. ' . ($c['contam'] ? count($c['contam']) . ' tipo(s) de O.S seguram a comissão; os outros não contam.' : 'Nenhum tipo de O.S marcado: nada segura a comissão. Marque os tipos que contam.');
            }
        } elseif ($a === 'ger_atualizar') {
            $mesX = (string)($_POST['mes'] ?? '');
            if (ger_fechado($mesX)) throw new RuntimeException('Esse mês está fechado. Reabra para ler de novo.');
            $r = ger_atualizar($mesX, $quem);
            registrar($quem, 'atualizou o índice do gerente do IXC', mes_nome($mesX) . " ({$r['venda']} vendas, {$r['sup']} O.S de suporte, {$r['ag']} O.S agendadas)");
            $msg = mes_nome($mesX) . " lido do IXC (só leitura): {$r['venda']} vendas (deste mês e do anterior), {$r['sup']} O.S de suporte e {$r['ag']} O.S agendadas.";
        } elseif (in_array($a, ['ger_regras', 'ger_tipos', 'ger_assuntos', 'ger_tipos_analise', 'ger_descons', 'ger_descons_tirar', 'ger_fechar', 'ger_reabrir'], true)) {
            if (!$admin) throw new RuntimeException('Só o gestor admin muda as regras, desconsidera itens e fecha o mês do índice do gerente.');
            $mesX = (string)($_POST['mes'] ?? '');
            if ($a === 'ger_regras') {
                ger_regras_salvar($_POST);
                registrar($quem, 'salvou regras do índice do gerente');
                $msg = 'Regras salvas. O índice dos meses abertos já usa a regra nova.';
            } elseif ($a === 'ger_tipos') {
                $n = ger_tipos_salvar((array)($_POST['t'] ?? []));
                registrar($quem, 'salvou tipos de O.S do índice do gerente', "$n assunto(s) contam");
                $msg = "Tipos salvos: $n assunto(s) contam. Clique em \"Atualizar do IXC\" para ler as O.S dos assuntos que você mudou.";
            } elseif ($a === 'ger_assuntos') {
                $n = ger_assuntos_ixc();
                registrar($quem, 'carregou assuntos de O.S do IXC (índice do gerente)', (string)$n);
                $msg = "$n assuntos carregados do IXC. Escolha o setor de cada um e salve.";
            } elseif ($a === 'ger_tipos_analise') {
                $n = ger_tipos_da_analise();
                registrar($quem, 'copiou tipos de O.S da análise da instalação (índice do gerente)', (string)$n);
                $msg = $n ? "$n assunto(s) da Análise da instalação viraram Suporte e contam como retorno. Confira e salve se quiser mudar." : 'Nenhum assunto marcado como "conta" na Análise da instalação.';
            } elseif ($a === 'ger_descons' || $a === 'ger_descons_tirar') {
                $ch = (string)($_POST['chave'] ?? '');
                ger_descons_salvar($mesX, $ch, (string)($_POST['motivo'] ?? ''), $quem, $a === 'ger_descons_tirar');
                registrar($quem, $a === 'ger_descons' ? 'desconsiderou item do índice do gerente' : 'voltou a contar item do índice do gerente', mes_nome($mesX) . " $ch" . ($a === 'ger_descons' ? ': ' . (string)($_POST['motivo'] ?? '') : ''));
                $msg = $a === 'ger_descons' ? 'Item desconsiderado. A nota já foi recalculada.' : 'O item voltou a contar.';
            } elseif ($a === 'ger_fechar') {
                $r = ger_fechar($mesX, $quem);
                registrar($quem, 'fechou o índice do gerente', mes_nome($mesX) . ': nota ' . $r['indice'] . ', bônus R$ ' . brl(number_format($r['valor'], 2, '.', '')));
                $msg = mes_nome($mesX) . ' fechado: nota ' . str_replace('.', ',', (string)$r['indice']) . ', bônus R$ ' . brl(number_format($r['valor'], 2, '.', '')) . '.';
            } else {
                ger_reabrir($mesX);
                registrar($quem, 'reabriu o índice do gerente', mes_nome($mesX));
                $msg = mes_nome($mesX) . ' reaberto.';
            }
        } elseif ($a === 'rh_lanc_salvar') {
            $rhForm = (array)($_POST['l'] ?? []);
            if (!in_array((string)($rhForm['tipo'] ?? ''), $rhTipos, true)) throw new RuntimeException('Você não tem permissão para esse tipo de lançamento.');
            $lid = rh_lanc_salvar($rhForm, $quem);
            $ll = rh_lanc_um($lid);
            registrar($quem, 'lançou no RH', "#$lid {$ll['nome']} " . RH_TIPOS[$ll['tipo']] . ' ' . mes_nome($ll['mes']) . ' R$ ' . brl($ll['valor']));
            $msg = 'Lançado: ' . mb_strtolower(RH_TIPOS[$ll['tipo']]) . " de {$ll['nome']}, R$ " . brl($ll['valor']) . ' (' . mes_nome($ll['mes']) . ').';
            $rhForm = ['funcionario_id' => $ll['funcionario_id'], 'tipo' => $ll['tipo'], 'mes' => $ll['mes'], 'data' => $ll['data']]; // próximo lançamento já vem com o mesmo funcionário
        } elseif ($a === 'rh_sobre_salvar') {
            if (!in_array('sobre', $rhTipos, true)) throw new RuntimeException('Você não tem permissão para lançar sobreaviso.');
            $mesP = (string)($_POST['mes'] ?? '');
            $r = rh_sobre_salvar($id, $mesP, (array)($_POST['d'] ?? []), (array)($_POST['h'] ?? []), $quem, in_array('horas', $rhTipos, true));
            registrar($quem, 'salvou sobreaviso no RH', "{$r['nome']} " . mes_nome($mesP) . ": {$r['dias']} dia(s), " . rh_hm($r['h']) . ' h');
            $msg = "Sobreaviso de {$r['nome']} em " . mes_nome($mesP) . " salvo: {$r['dias']} dia(s)" . ($r['h'] ? ', ' . rh_hm($r['h']) . ' h trabalhadas' : '') . '.';
        } elseif ($a === 'rh_cfg_salvar') {
            if (!$admin) throw new RuntimeException('Só o gestor admin muda os valores do RH.');
            rh_config_salvar((array)($_POST['c'] ?? []));
            $c = rh_config();
            registrar($quem, 'alterou valores do RH', "sobreaviso R$ {$c['sobre_dia']}, jornada {$c['jornada']} h, adicional {$c['adic_util']}%/{$c['adic_desc']}%, DSR " . ($c['dsr'] ? 'sim' : 'não'));
            $msg = 'Valores do RH salvos. Valem para os próximos lançamentos.';
        } elseif ($a === 'rh_feriado_salvar') {
            if (!$admin) throw new RuntimeException('Só o gestor admin muda os feriados.');
            rh_feriado_salvar((string)($_POST['data'] ?? ''), (string)($_POST['nome'] ?? ''));
            registrar($quem, 'salvou feriado', rh_dt((string)$_POST['data']) . ' ' . (string)($_POST['nome'] ?? ''));
            $msg = 'Feriado salvo.';
        } elseif ($a === 'rh_feriado_excluir') {
            if (!$admin) throw new RuntimeException('Só o gestor admin muda os feriados.');
            rh_feriado_excluir((string)($_POST['data'] ?? ''));
            registrar($quem, 'excluiu feriado', rh_dt((string)($_POST['data'] ?? '')));
            $msg = 'Feriado excluído.';
        } elseif ($a === 'rh_lanc_excluir') {
            if (($lx = rh_lanc_um($id)) && !in_array($lx['tipo'], $rhTipos, true)) throw new RuntimeException('Você não tem permissão para esse tipo de lançamento.');
            if ($ll = rh_lanc_excluir($id)) {
                registrar($quem, 'excluiu lançamento do RH', "#$id {$ll['nome']} " . RH_TIPOS[$ll['tipo']] . ' ' . mes_nome($ll['mes']) . ' R$ ' . brl($ll['valor']));
                $msg = 'Lançamento excluído.';
            }
        } elseif ($a === 'rh_func_salvar') {
            $fid = rh_func_salvar((array)($_POST['f'] ?? []), $id, $pode('rh.lanc.compl'));
            $ff = rh_funcionario($fid);
            registrar($quem, $id ? 'corrigiu funcionário do RH' : 'cadastrou funcionário do RH', "#$fid {$ff['nome']}");
            $msg = $id ? "Cadastro de {$ff['nome']} salvo." : "{$ff['nome']} cadastrado.";
        } elseif ($a === 'rh_func_ativo') {
            db()->prepare('UPDATE rh_funcionarios SET ativo = 1 - ativo WHERE id = ?')->execute([$id]);
            $ff = rh_funcionario($id);
            if ($ff) registrar($quem, $ff['ativo'] ? 'reativou funcionário do RH' : 'desativou funcionário do RH', "#$id {$ff['nome']}");
            $msg = $ff ? ($ff['ativo'] ? "{$ff['nome']} voltou para a lista de lançamentos." : "{$ff['nome']} saiu da lista de lançamentos (o histórico continua).") : '';
        } elseif ($a === 'rh_pagar') {
            if (!$rhTudo) throw new RuntimeException('Para marcar pago é preciso ver todos os tipos de lançamento do RH. Peça ao admin.');
            $mesP = (string)($_POST['mes'] ?? '');
            rh_pagar($id, $mesP, (string)($_POST['pago_em'] ?? ''), $quem);
            $ff = rh_funcionario($id);
            registrar($quem, 'marcou pago no RH', "{$ff['nome']} " . mes_nome($mesP) . ' em ' . rh_dt((string)$_POST['pago_em']));
            $msg = "{$ff['nome']}: " . mes_nome($mesP) . ' marcado como pago.';
        } elseif ($a === 'rh_desfazer') {
            if (!$admin) throw new RuntimeException('Só o gestor admin desfaz um pagamento do RH.');
            $mesP = (string)($_POST['mes'] ?? '');
            rh_desfazer($id, $mesP);
            $ff = rh_funcionario($id);
            registrar($quem, 'desfez pagamento do RH', ($ff['nome'] ?? "#$id") . ' ' . mes_nome($mesP));
            $msg = 'Pagamento desfeito: os lançamentos de ' . mes_nome($mesP) . ' podem ser mudados de novo.';
        } elseif ($a === 'recibos_ajuste') {
            $mesAj = rh_mes_ok((string)($_POST['mes'] ?? ''));
            if ($mesAj === '') throw new RuntimeException('Mês inválido.');
            $n = recibos_ajuste_salvar($mesAj, (array)($_POST['aj'] ?? []), $quem);
            if ($n) registrar($quem, 'arredondou valor final de recibo', mes_nome($mesAj) . " ($n pessoa(s))");
            $msg = $n ? "Valor final salvo ($n). O recibo sai com esse valor e uma linha \"Arredondamento\"." : 'Nenhum valor final mudou.';
        } elseif ($a === 'recibos_juntar') {
            $deJ = (string)($_POST['de'] ?? ''); $paraJ = (string)($_POST['para'] ?? '');
            recibos_juntar($deJ, $paraJ);
            registrar($quem, 'juntou nomes nos recibos', up($deJ) . ' → ' . up($paraJ));
            $msg = up($deJ) . ' agora sai no recibo de ' . up($paraJ) . '.';
        } elseif ($a === 'recibos_separar') {
            recibos_separar((string)($_POST['de'] ?? ''));
            registrar($quem, 'separou nome nos recibos', up((string)($_POST['de'] ?? '')));
            $msg = 'Nome separado de novo.';
        } elseif ($a === 'recibos_cpf') {
            $n = recibos_cpf_salvar((array)($_POST['cpf'] ?? []));
            if ($n) registrar($quem, 'salvou CPF nos recibos', "$n pessoa(s)");
            $msg = $n ? "CPF salvo ($n)." : 'Nenhum CPF mudou.';
        } elseif ($a === 'audit_ok') {
            $mesA = rh_mes_ok((string)($_POST['mes'] ?? ''));
            if ($mesA === '') throw new RuntimeException('Mês inválido.');
            audit_assinar($mesA, array_values(array_filter(array_keys(RECIBO_ORIGENS), fn($o) => $pode('recibos.' . $o))), rixc_ligado(), (string)($_POST['obs'] ?? ''), $quem);
            registrar($quem, 'auditou recibos', mes_nome($mesA));
            $msg = mes_nome($mesA) . ' marcado como auditado.';
        } elseif ($a === 'audit_desfazer') {
            if (!$admin) throw new RuntimeException('Só o gestor admin desfaz uma auditoria.');
            $mesA = rh_mes_ok((string)($_POST['mes'] ?? ''));
            audit_desfazer($mesA);
            registrar($quem, 'desfez auditoria dos recibos', mes_nome($mesA));
            $msg = 'Auditoria de ' . mes_nome($mesA) . ' desfeita: o mês volta a ser conferido.';
        } elseif ($a === 'recibos_ixc') {
            // mesmas contas da tela Recibos (mês, áreas que este gestor vê, situação), só as pessoas marcadas
            $mesX = rh_mes_ok((string)($_POST['mes'] ?? ''));
            if ($mesX === '') throw new RuntimeException('Mês inválido.');
            $oX = array_values(array_intersect(array_filter(array_keys(RECIBO_ORIGENS), fn($o) => $pode('recibos.' . $o)), (array)($_POST['o'] ?? [])));
            $sitX = in_array($_POST['sit'] ?? '', ['apagar', 'pagos'], true) ? $_POST['sit'] : 'todos';
            $partesX = array_filter(recibos_partes($mesX, $oX), fn($x) => $sitX === 'todos' || ($sitX === 'pagos') === $x['pago']);
            $pessoasX = array_intersect_key(recibos_por_pessoa($partesX, recibos_cpfs(), $mesX), array_flip(array_map('strval', (array)($_POST['s'] ?? []))));
            if (!$pessoasX) throw new RuntimeException('Marque pelo menos uma pessoa.');
            $rixcRes = rixc_lancar($mesX, array_values($pessoasX), $quem);
            registrar($quem, 'lançou contas a pagar no IXC', mes_nome($mesX) . ': ' . count($rixcRes['ok']) . ' conta(s), ' . count($rixcRes['erro']) . ' erro(s)');
            $msg = count($rixcRes['ok']) . ' conta(s) a pagar criada(s) no IXC' . ($rixcRes['ja'] ? ', ' . count($rixcRes['ja']) . ' recibo(s) já estavam lançados' : '') . ($rixcRes['erro'] ? ', ' . count($rixcRes['erro']) . ' com problema (veja abaixo)' : '') . '.';
        } elseif ($a === 'rixc_cfg') {
            if (!$admin) throw new RuntimeException('Só o gestor admin muda as contas a pagar do IXC.');
            rixc_config_salvar($_POST);
            registrar($quem, 'alterou contas a pagar do IXC');
            $msg = 'Configuração das contas a pagar salva.';
            // código digitado que não estava na lista: confere direto no IXC
            if ((config()['destino'] ?? '') === 'ixc') {
                try {
                    foreach (rixc_conferir_codigos(array_column(rixc_config()['despesas'], 'conta')) as $cod => $nm) {
                        $msg .= $nm !== null ? " Conta $cod achada no IXC: $nm." : " Atenção: não achei a conta contábil $cod no IXC, confira o código.";
                    }
                } catch (Throwable) {
                }
            }
        } elseif ($a === 'rixc_pessoas') {
            if (!$admin) throw new RuntimeException('Só o gestor admin muda as contas a pagar do IXC.');
            $n = rixc_pessoas_salvar((array)($_POST['pg'] ?? []));
            if ($n) registrar($quem, 'alterou grupo/fornecedor das pessoas (contas a pagar IXC)', "$n");
            $msg = $n ? "Salvo ($n pessoa(s))." : 'Nada mudou.';
        } elseif ($a === 'rixc_buscar') {
            if (!$admin) throw new RuntimeException('Só o gestor admin.');
            $nd = rixc_buscar_despesas();
            registrar($quem, 'leu despesas do IXC', "$nd");
            $nf = count(rixc_despesas_ixc()['forns']);
            $msg = ($nd ? "Achei $nd conta(s) contábil(eis) analítica(s) e $nf fornecedor(es) no IXC. Escolha a conta de cada despesa e o fornecedor de cada pessoa, e salve." : "Achei $nf fornecedor(es), mas o IXC não devolveu a lista de contas contábeis: dá para usar o nº de uma conta a pagar modelo em cada linha.") . ' Nada foi gravado no IXC.';
        } elseif ($a === 'rixc_liberar') {
            // conta excluída à mão no IXC: tira o registro para o recibo poder ser lançado de novo
            if (!$admin) throw new RuntimeException('Só o gestor admin.');
            $lid = (int)($_POST['id'] ?? 0);
            $lr = db()->prepare('SELECT * FROM recibos_ixc WHERE id = ?');
            $lr->execute([$lid]);
            $lr = $lr->fetch();
            if (!$lr) throw new RuntimeException('Lançamento não encontrado.');
            db()->prepare('DELETE FROM recibos_ixc WHERE id = ?')->execute([$lid]);
            registrar($quem, 'liberou recibo para lançar de novo no IXC', $lr['nome'] . ' ' . $lr['mes'] . ' ' . $lr['despesa_nome'] . ' (IXC #' . $lr['ixc_id'] . ')');
            $msg = 'Liberado: o recibo de ' . $lr['nome'] . ' (' . $lr['despesa_nome'] . ') pode ser lançado de novo. A conta #' . $lr['ixc_id'] . ' do IXC precisa estar excluída lá, senão fica em dobro.';
        } elseif ($a === 'rixc_modelo') {
            if (!$admin) throw new RuntimeException('Só o gestor admin.');
            $mid = so_digitos((string)($_POST['modelo'] ?? ''));
            if ($mid === '') throw new RuntimeException('Digite o número da conta modelo.');
            $mx = rixc_modelo($mid);
            $msg = 'Conta modelo #' . $mid . ' achada no IXC. O portal vai copiar: ' . ($mx ? implode(', ', array_map(fn($k, $v) => "$k = $v", array_keys($mx), $mx)) : 'nada (confira com o suporte)') . '.';
        } elseif (($a === 'serv_servico' || $a === 'serv_pagamento') && ($eid = (int)($_POST['l']['id'] ?? 0))) {
            $servForm = (array)($_POST['l'] ?? []);
            $antes = serv_lanc_um($eid);
            if (!$antes) throw new RuntimeException('Esse lançamento não existe mais.');
            $a === 'serv_servico' ? serv_servico_salvar($servForm, $quem, $eid) : serv_pagamento_salvar($servForm, $quem, $eid);
            $ll = array_values(array_filter(serv_lancamentos(), fn($x) => (int)$x['id'] === $eid))[0];
            registrar($quem, 'corrigiu lançamento de serviço em execução', "#$eid antes: {$antes['equipe']} " . rh_dt($antes['data']) . ' R$ ' . brl($antes['valor']) . ' · ' . $antes['descricao'] . " | agora: {$ll['equipe']} " . rh_dt($ll['data']) . ' R$ ' . brl($ll['valor']) . ' · ' . $ll['descricao']);
            $msg = ($ll['k'] === 's' ? 'Serviço' : 'Pagamento') . ' corrigido: ' . $ll['equipe'] . ', ' . rh_dt($ll['data']) . ', ' . rh_rs((float)$ll['valor']) . ($ll['k'] === 's' && (int)$ll['preco_id'] ? ' (' . serv_qtd($ll) . ')' : '') . '.';
            $servForm = null;
            $volta = (string)($_POST['volta'] ?? '');
            if (preg_match('/^p=serv_(lista|extrato)\b/', $volta)) { $_GET = []; parse_str($volta, $_GET); } else $_GET = ['p' => 'serv_lista'];
        } elseif ($a === 'serv_servico') {
            $servForm = (array)($_POST['l'] ?? []);
            $lid = serv_servico_salvar($servForm, $quem);
            $ll = serv_lancamentos((int)$servForm['equipe_id']);
            $ll = array_values(array_filter($ll, fn($x) => (int)$x['id'] === $lid))[0];
            registrar($quem, 'lançou serviço em execução', "#$lid {$ll['equipe']} " . serv_oque($ll) . ' R$ ' . brl($ll['valor']));
            $sd = serv_saldos()[(int)$ll['equipe_id']];
            $msg = "Lançado: {$ll['equipe']}, " . rh_rs((float)$ll['valor']) . ($ll['k'] === 's' && (int)$ll['preco_id'] ? ' (' . serv_qtd($ll) . ')' : '') . '. Falta pagar para a equipe: ' . rh_rs($sd['falta']) . '.';
            $servForm = ['equipe_id' => $ll['equipe_id'], 'obra_id' => $ll['obra_id'], 'preco_id' => $ll['preco_id'], 'data' => $ll['data'], 'cabo_id' => $ll['cabo_id']]; // o próximo já vem com a mesma equipe e obra
        } elseif ($a === 'serv_pagamento') {
            $servForm = (array)($_POST['l'] ?? []);
            $lid = serv_pagamento_salvar($servForm, $quem);
            $ll = serv_lanc_um($lid);
            registrar($quem, 'lançou pagamento de serviço em execução', "#$lid {$ll['equipe']} R$ " . brl($ll['valor']) . " ({$ll['forma']})");
            $sd = serv_saldos()[(int)$ll['equipe_id']];
            $msg = "Pagamento lançado: {$ll['equipe']}, " . rh_rs((float)$ll['valor']) . '. ' . ($sd['falta'] > 0.004 ? 'Ainda falta pagar ' . rh_rs($sd['falta']) . '.' : ($sd['falta'] < -0.004 ? 'A equipe ficou com crédito (adiantamento) de ' . rh_rs(-$sd['falta']) . '.' : 'Tudo acertado com esta equipe.'));
            $servForm = null;
        } elseif ($a === 'serv_excluir') {
            $lx = serv_lanc_um($id);
            if ($lx && !$pode($lx['k'] === 's' ? 'serv.lanc' : 'serv.pag')) throw new RuntimeException('Você não tem permissão para excluir esse lançamento.');
            if ($lx = serv_excluir($id)) {
                registrar($quem, 'excluiu lançamento de serviço em execução', "#$id {$lx['equipe']} " . ($lx['k'] === 's' ? 'serviço' : 'pagamento') . ' ' . rh_dt($lx['data']) . ' R$ ' . brl($lx['valor']));
                $msg = ($lx['k'] === 's' ? 'Serviço' : 'Pagamento') . ' de ' . rh_dt($lx['data']) . ' (' . rh_rs((float)$lx['valor']) . ') excluído.';
            }
        } elseif ($a === 'serv_audit' || $a === 'serv_audit_ok') {
            $la = $a === 'serv_audit_ok' ? serv_audit_ok($id, $quem) : serv_audit_salvar($id, (array)($_POST['au'] ?? []), $quem);
            $sa = SERV_AUDIT[$la['audit']][0];
            registrar($quem, 'auditou serviço em execução', "#$id {$la['equipe']} " . rh_dt($la['data']) . " $sa" . ($la['audit_obs'] !== '' ? ': ' . $la['audit_obs'] : ''));
            $msg = 'Serviço de ' . rh_dt($la['data']) . ' (' . $la['equipe'] . ', ' . rh_rs((float)$la['valor']) . '): ' . mb_strtolower($sa) . '.';
        } elseif ($a === 'serv_equipe_salvar') {
            $eid = serv_equipe_salvar((array)($_POST['e'] ?? []), $id);
            $ee = serv_equipe($eid);
            registrar($quem, $id ? 'corrigiu equipe de serviços' : 'cadastrou equipe de serviços', "#$eid {$ee['nome']}");
            $msg = $id ? "Equipe {$ee['nome']} salva." : "Equipe {$ee['nome']} cadastrada.";
        } elseif ($a === 'serv_equipe_ativo') {
            db()->prepare('UPDATE serv_equipes SET ativo = 1 - ativo WHERE id = ?')->execute([$id]);
            if ($ee = serv_equipe($id)) {
                registrar($quem, $ee['ativo'] ? 'reativou equipe de serviços' : 'desativou equipe de serviços', "#$id {$ee['nome']}");
                $msg = $ee['ativo'] ? "{$ee['nome']} voltou para a lista de lançamentos." : "{$ee['nome']} saiu da lista de lançamentos de serviço (o extrato e os pagamentos continuam).";
            }
        } elseif ($a === 'serv_obra_salvar') {
            $oid = serv_obra_salvar((array)($_POST['o'] ?? []), $id);
            $oo = serv_obras()[$oid];
            registrar($quem, $id ? 'corrigiu obra de serviços' : 'cadastrou obra de serviços', "#$oid {$oo['nome']}");
            $msg = $id ? "Obra {$oo['nome']} salva." : "Obra {$oo['nome']} cadastrada.";
        } elseif ($a === 'serv_obra_concluir') {
            db()->prepare('UPDATE serv_obras SET concluida = 1 - concluida WHERE id = ?')->execute([$id]);
            if ($oo = serv_obras()[$id] ?? null) {
                registrar($quem, $oo['concluida'] ? 'concluiu obra de serviços' : 'reabriu obra de serviços', "#$id {$oo['nome']}");
                $msg = $oo['concluida'] ? "{$oo['nome']} marcada como concluída (some da lista de lançamentos)." : "{$oo['nome']} voltou para em execução.";
            }
        } elseif ($a === 'serv_cabos_salvar') {
            $n = serv_cabos_salvar((array)($_POST['cb'] ?? []), (string)($_POST['cb_novo'] ?? ''));
            registrar($quem, 'salvou tipos de cabo de serviços', implode(', ', array_map(fn($c) => $c['nome'] . ($c['ativo'] ? '' : ' (sem usar)'), serv_cabos())));
            $msg = 'Tipos de cabo salvos.';
        } elseif ($a === 'serv_precos_salvar') {
            $n = serv_precos_salvar((array)($_POST['pr'] ?? []), (array)($_POST['novo'] ?? []));
            registrar($quem, 'salvou tabela de preços de serviços', "$n linha(s)");
            $msg = 'Tabela de preços salva.';
        } elseif ($a === 'aluguel_salvar') {
            $cidA = aluguel_salvar((array)($_POST['c'] ?? []), $id);
            $cA = aluguel_contratos()[$cidA];
            registrar($quem, $id ? 'corrigiu contrato de aluguel' : 'cadastrou contrato de aluguel', "#$cidA {$cA['nome']} R$ " . brl($cA['valor']));
            $msg = ($id ? 'Contrato corrigido: ' : 'Contrato cadastrado: ') . $cA['nome'] . '.';
            $_GET['c'] = $cidA;
        } elseif ($a === 'cred_salvar') {
            $cidC = cred_salvar((array)($_POST['c'] ?? []), $id, $quem);
            $cC = cred_contas()[$cidC];
            registrar($quem, $id ? 'corrigiu crédito a receber' : 'cadastrou crédito a receber', "#$cidC {$cC['bem']} / {$cC['comprador']} R$ " . brl($cC['valor']));
            $msg = ($id ? 'Crédito corrigido: ' : 'Crédito cadastrado: ') . "{$cC['bem']} ({$cC['comprador']}).";
            $_GET['c'] = $cidC;
        } elseif ($a === 'cred_lanc') {
            $cidC = (int)($_POST['conta'] ?? 0);
            $lC = cred_lanc_salvar($cidC, (array)($_POST['l'] ?? []), $id, $quem);
            $cC = cred_contas()[$cidC];
            $rC = cred_resumo($cC);
            registrar($quem, $id ? 'corrigiu abatimento de crédito' : 'lançou abatimento de crédito', "#$cidC {$cC['bem']}: {$lC['descricao']} R$ " . brl($lC['valor']));
            $msg = ($id ? 'Abatimento corrigido. ' : 'Abatimento de ' . rh_rs((float)$lC['valor']) . ' lançado. ') . ($rC['quitado'] ? "{$cC['bem']} QUITADO." : 'Falta receber ' . rh_rs($rC['falta']) . '.');
            $_GET['c'] = $cidC;
        } elseif ($a === 'forn_salvar') {
            $fidF = forn_salvar((array)($_POST['f'] ?? []), $id, $quem);
            $fF = forn_um($fidF);
            registrar($quem, $id ? 'corrigiu fornecedor' : 'cadastrou fornecedor', "#$fidF {$fF['empresa']}");
            $msg = ($id ? 'Fornecedor corrigido: ' : 'Fornecedor cadastrado: ') . $fF['empresa'] . '.';
        } elseif ($a === 'forn_excluir') {
            if ($fF = forn_excluir($id)) {
                registrar($quem, 'excluiu fornecedor', "#{$fF['id']} {$fF['empresa']} / {$fF['vendedor']} {$fF['telefone']}");
                $msg = 'Fornecedor excluído: ' . $fF['empresa'] . '.';
            }
        } elseif ($a === 'cred_excluir') {
            if ($lC = cred_lanc_excluir($id)) {
                $cC = cred_contas()[(int)$lC['conta_id']] ?? ['bem' => '?'];
                registrar($quem, 'excluiu abatimento de crédito', "#{$lC['conta_id']} {$cC['bem']}: {$lC['data']} {$lC['descricao']} R$ " . brl($lC['valor']));
                $msg = 'Abatimento excluído. O valor voltou para o saldo.';
                $_GET['c'] = (int)$lC['conta_id'];
            }
        } elseif ($a === 'dre_puxar' || $a === 'dre_puxar13') {
            $mesP = (string)($_POST['mes'] ?? '');
            if (!dre_mes_ok($mesP)) throw new RuntimeException('Escolha o mês.');
            $qtosP = $a === 'dre_puxar13' ? 13 : 1;
            $tR = $tP = $nR = $nP = 0;
            for ($i = 0; $i < $qtosP; $i++) {
                $rP = dre_puxar(mes_soma($mesP, -$i), $quem);
                $nR += $rP['R'][0]; $tR += $rP['R'][1]; $nP += $rP['P'][0]; $tP += $rP['P'][1];
            }
            $txtP = $qtosP > 1 ? mes_nome(mes_soma($mesP, -12)) . ' a ' . mes_nome($mesP) : mes_nome($mesP);
            registrar($quem, 'puxou a DRE do IXC', "$txtP: $nR recebimento(s) " . rh_rs($tR) . ", $nP pagamento(s) " . rh_rs($tP));
            $msg = "Puxado do IXC ($txtP): $nR recebimento(s) somando " . rh_rs($tR) . " e $nP pagamento(s) somando " . rh_rs($tP) . '. Nada foi gravado no IXC.';
        } elseif ($a === 'dre_plano') {
            foreach (['tab_ana' => 'tabela_analitica', 'tab_sin' => 'tabela_sintetica'] as $campoT => $kT) {
                if (!isset($_POST[$campoT])) continue;
                $vT = strtolower(trim((string)$_POST[$campoT]));
                if ($vT !== '' && !preg_match('/^[a-z0-9_]+$/', $vT)) throw new RuntimeException('Nome de tabela inválido.');
                dre_cfg_gravar($kT, $vT);
            }
            $nPl = dre_plano_buscar();
            registrar($quem, 'leu o plano de contas do IXC', "$nPl conta(s)");
            $msg = "$nPl contas lidas do plano de contas do IXC. Nada foi gravado no IXC.";
        } elseif ($a === 'dre_contas_salvar') {
            $lsC = (array)($_POST['l'] ?? []);
            foreach ((array)($_POST['novo_cod'] ?? []) as $iC => $codC) {
                $codC = preg_replace('/\D/', '', (string)$codC) ?? '';
                if ($codC !== '') $lsC[$codC] = (string)($_POST['novo_linha'][$iC] ?? '');
            }
            $nC = dre_contas_salvar($lsC, (string)($_POST['rec_padrao'] ?? ''));
            registrar($quem, 'ligou contas do IXC na DRE', "$nC conta(s) mudada(s)");
            $msg = $nC ? "Pronto: $nC conta(s) ligada(s) ou mudada(s). A DRE de todos os meses já usa as linhas novas." : 'Nada mudou.';
        } elseif ($a === 'dre_divisao_salvar' || $a === 'dre_divisao_parar') {
            $codV = preg_replace('/\D/', '', (string)($_POST['conta'] ?? '')) ?? '';
            $nV = dre_divisao_salvar($codV, $a === 'dre_divisao_salvar', (array)($_POST['pl'] ?? []));
            registrar($quem, $a === 'dre_divisao_salvar' ? 'separou conta da DRE por pessoa' : 'parou de separar conta da DRE por pessoa', "conta $codV" . ($nV ? ", $nV pessoa(s)" : ''));
            $msg = $a === 'dre_divisao_salvar' ? "Conta $codV separada por pessoa: $nV pessoa(s) com linha escolhida. Quem ficou sem linha continua na linha da conta. A DRE de todos os meses já usa isso." : "A conta $codV voltou a entrar inteira numa linha só.";
        } elseif ($a === 'dre_metas_salvar') {
            $nM = dre_metas_salvar((array)($_POST['mmin'] ?? []), (array)($_POST['mmax'] ?? []));
            registrar($quem, 'salvou metas da DRE', "$nM meta(s)");
            $msg = "Metas salvas ($nM com faixa).";
        } elseif ($a === 'dre_conferir' || $a === 'dre_conferir_marcar' || $a === 'dre_desconferir') {
            $mesC = (string)($_POST['mes'] ?? '');
            if (!dre_mes_ok($mesC)) throw new RuntimeException('Mês inválido.');
            if ($a === 'dre_desconferir') {
                dre_desconferir($mesC);
                registrar($quem, 'desmarcou a DRE conferida', $mesC);
                $msg = mes_nome($mesC) . ' voltou para "não conferido".';
            } else {
                $marcarC = $a === 'dre_conferir_marcar';
                dre_conferir($mesC, (string)($_POST['ixc_rec'] ?? ''), (string)($_POST['ixc_pag'] ?? ''), (string)($_POST['obs'] ?? ''), $quem, $marcarC);
                registrar($quem, $marcarC ? 'marcou a DRE como conferida' : 'salvou totais do IXC na DRE', $mesC);
                $msg = $marcarC ? mes_nome($mesC) . ' marcado como conferido.' : 'Totais do IXC guardados.';
            }
        } elseif ($a === 'aluguel_ipca') {
            $cA = aluguel_contratos()[$id] ?? throw new RuntimeException('Contrato não encontrado.');
            $n = aluguel_ipca_salvar($id, (array)($_POST['ipca'] ?? []));
            registrar($quem, 'salvou IPCA do aluguel', "#$id {$cA['nome']} ($n reajuste(s))");
            $msg = 'IPCA salvo. Os anos sem IPCA continuam com o estimado (' . aluguel_pct_txt((float)$cA['ipca_est']) . ').';
            $_GET['c'] = $id;
        } elseif ($a === 'aluguel_bc') {
            $cA = aluguel_contratos()[$id] ?? throw new RuntimeException('Contrato não encontrado.');
            $_GET['c'] = $id;
            $feito = aluguel_ipca_bc($cA);
            registrar($quem, 'buscou IPCA do aluguel no Banco Central', "#$id " . json_encode($feito));
            $msg = $feito ? 'IPCA do Banco Central gravado: ' . implode(', ', array_map(fn($ano, $p) => 'reajuste de ' . aluguel_mes_curto(mes_soma($cA['inicio'], 12 * ($ano - 1))) . ' ' . aluguel_pct_txt((float)$p), array_keys($feito), $feito)) . '.'
                : 'O Banco Central ainda não tem os 12 meses de IPCA do próximo reajuste. Os anos futuros continuam com o estimado.';
        } elseif ($a === 'colab_buscar') {
            if (destino() !== 'ixc') throw new RuntimeException('O portal não está ligado ao IXC (destino no config.php).');
            $nc = colab_buscar_ixc();
            registrar($quem, 'leu colaboradores do IXC', "$nc");
            $msg = "$nc colaboradores lidos do IXC. Nada foi gravado no IXC.";
        } elseif ($a === 'colab_salvar') {
            $rc = colab_salvar((array)($_POST['c'] ?? []));
            registrar($quem, 'cadastrou colaboradores do IXC', "{$rc['novos']} cadastro(s), {$rc['escondidos']} escondido(s), {$rc['cpf']} CPF(s), {$rc['ign']} não colaborador(es)");
            $msg = "Pronto: {$rc['novos']} cadastro(s) nas áreas" . ($rc['escondidos'] ? ", {$rc['escondidos']} tirado(s) da lista da área" : '') . ($rc['cpf'] ? ", {$rc['cpf']} CPF(s) gravado(s)" : '') . ($rc['ign'] ? ", {$rc['ign']} marcado(s) como não colaborador" : '') . '.';
        } elseif ($a === 'colab_unir') {
            $pU = (string)($_POST['papel'] ?? '');
            $ficouU = colab_unir($pU, (int)($_POST['fica'] ?? 0), (int)($_POST['sai'] ?? 0));
            registrar($quem, 'juntou cadastro repetido', (COLAB_PAPEIS[$pU][1] ?? $pU) . ": ficou $ficouU");
            $msg = "Pronto: ficou um cadastro só, $ficouU (" . (COLAB_PAPEIS[$pU][1] ?? $pU) . '). Tudo que era do outro passou para ele.';
        } elseif ($a === 'colab_mostrar') {
            colab_mostrar((string)($_POST['ixc_id'] ?? ''));
            $msg = 'Voltou para a lista.';
        } elseif ($a === 'rh_empresa_salvar') {
            if (!$admin) throw new RuntimeException('Só o gestor admin muda os dados do recibo.');
            $cn = so_digitos((string)($_POST['cnpj'] ?? ''));
            if ($cn !== '' && strlen($cn) !== 14) throw new RuntimeException('O CNPJ precisa ter 14 números.');
            db()->prepare('UPDATE rh_empresa SET nome = ?, cnpj = ?, cidade = ? WHERE id = 1')
                ->execute([mb_substr(up((string)($_POST['nome'] ?? '')) ?: 'SIDNET TELECOM', 0, 80), $cn, mb_substr(trim((string)($_POST['cidade'] ?? '')), 0, 60)]);
            registrar($quem, 'alterou dados do recibo do RH');
            $msg = 'Dados do recibo salvos.';
        } elseif ($a === 'minha_senha') {
            $q = db()->prepare('SELECT senha_hash FROM gestores WHERE id = ?');
            $q->execute([$gestor['id']]);
            $nova = (string)($_POST['nova'] ?? '');
            if (!password_verify((string)($_POST['atual'] ?? ''), (string)$q->fetchColumn())) throw new RuntimeException('A senha atual não confere.');
            if ($p = problema_senha($nova)) throw new RuntimeException($p);
            if ($nova !== (string)($_POST['nova2'] ?? '')) throw new RuntimeException('A confirmação não é igual à senha nova.');
            if ($nova === (string)($_POST['atual'] ?? '')) throw new RuntimeException('A senha nova precisa ser diferente da atual.');
            db()->prepare('UPDATE gestores SET senha_hash = ?, trocar_senha = 0 WHERE id = ?')->execute([password_hash($nova, PASSWORD_DEFAULT), $gestor['id']]);
            $gestor['trocar'] = false;
            registrar($quem, 'trocou a própria senha');
            $msg = 'Senha trocada.';
        }
    } catch (Throwable $e) {
        $msg = $e instanceof ErroCrm ? "Não consegui falar com o $DEST: " . $e->getMessage() : $e->getMessage();
        if ($a === 'forn_salvar') $fornForm = ['id' => $id] + (array)($_POST['f'] ?? []); // mostra de novo o que foi digitado
    }
}

$p = !empty($gestor['trocar']) ? 'trocar' : ($_GET['p'] ?? '');
$AREA_PAG = ['vendas' => 'vendas.lista', 'excluir' => 'vendas.lista', 'mes' => 'vendas.mes', 'dash' => 'dash', 'vendedores' => 'cfg.users', 'planos' => 'cfg.planos',
    'comissoes' => 'com.lista', 'planilha' => 'com.planilha', 'importar' => 'admin', 'gestores' => 'cfg.gest', 'config' => 'admin', 'senha' => '', 'trocar' => '',
    'recolhimentos' => 'rec.lista', 'rec_teste' => 'rec.teste', 'rec_dash' => 'rec.dash', 'rec_comissao' => 'rec.com', 'instalacoes' => 'inst.lista', 'inst_comissao' => 'inst.com', 'inst_analise' => 'inst.analise', 'inst_rank' => 'inst.rank',
    'rh_lancar' => 'rh.lanc', 'rh_fecha' => 'rh.fecha', 'rh_func' => 'rh.func', 'rh_cfg' => 'admin', 'recibos' => 'recibos', 'auditoria' => 'recibos.audit',
    'serv' => 'serv.saldo', 'serv_extrato' => 'serv.saldo', 'serv_lista' => 'serv.saldo', 'serv_lancar' => 'serv', 'serv_cad' => 'serv.cad', 'colab' => 'cfg.colab', 'rixc' => 'admin', 'aluguel' => 'aluguel.ver', 'credito' => 'cred.ver', 'fornecedores' => 'forn.ver',
    'gerente' => 'ger.ver',
    'dre' => 'dre.ver', 'dre_altas' => 'dre.ver', 'dre_sim' => 'dre.ver', 'dre_cfg' => 'dre.cfg'];
if (!isset($AREA_PAG[$p])) $p = 'vendas';
if ($logado && $p !== 'trocar' && ($_GET['p'] ?? '') === '' && !$pode('vendas.lista')) {
    // tela inicial: a primeira opção liberada, na ordem do menu
    foreach (['dash', 'mes', 'comissoes', 'planilha', 'recolhimentos', 'rec_teste', 'rec_dash', 'rec_comissao', 'instalacoes', 'inst_analise', 'inst_rank', 'inst_comissao', 'gerente', 'rh_lancar', 'rh_fecha', 'rh_func', 'serv', 'serv_lancar', 'serv_cad', 'aluguel', 'credito', 'fornecedores', 'dre', 'recibos', 'auditoria', 'gestores', 'vendedores', 'planos', 'colab'] as $pg)
        if ($pode($AREA_PAG[$pg])) { $p = $pg; break; }
}
if ($logado && $AREA_PAG[$p] !== '' && !($AREA_PAG[$p] === 'admin' ? $admin : $pode($AREA_PAG[$p]))) $p = 'sem';
// DRE: baixar o mês em CSV (antes de qualquer HTML)
if ($logado && $p === 'dre' && isset($_GET['csv']) && dre_mes_ok((string)($_GET['m'] ?? ''))) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="dre-' . $_GET['m'] . '.csv"');
    echo dre_csv((string)$_GET['m']);
    exit;
}
$NOMES = ['venda' => 'Venda', 'segundo' => '2º plano', 'upgrade' => 'Upgrade'];
$SITUACAO = ['fila' => ['Na fila', 'q'], 'forcar' => ['Na fila', 'q'], 'tentar' => ['Tentando de novo', 'q'], 'crm' => ['No ' . $DEST, 'ok'], 'erro' => ['Erro', 'er'], 'descartada' => ['Descartada', 'mu']];
$crmVend = [];
$arqV = dirname($cfg['banco']) . (destino() === 'ixc' ? '/ixc-vendedores.json' : '/crm-vendedores.json');
if (is_file($arqV)) {
    foreach (json_decode((string)file_get_contents($arqV), true) ?: [] as $o) {
        $crmVend[$o['valor']] = $o['texto'];
    }
}
$ixcCol = [];
if (destino() === 'ixc' && is_file(dirname($cfg['banco']) . '/ixc-colaboradores.json')) {
    foreach (json_decode((string)file_get_contents(dirname($cfg['banco']) . '/ixc-colaboradores.json'), true) ?: [] as $o) {
        $ixcCol[$o['valor']] = $o['texto'];
    }
}
$selCol = function (string $atual, string $id = '') use ($ixcCol): string {
    if (!$ixcCol) {
        return '<input' . ($id ? ' id="' . $id . '"' : '') . ' name="ixc_colaborador_id" value="' . h($atual) . '" size="6" placeholder="id" aria-label="Colaborador no IXC (responsável)">';
    }
    $o = '<select' . ($id ? ' id="' . $id . '"' : '') . ' name="ixc_colaborador_id" aria-label="Colaborador no IXC (responsável)"><option value="">padrão do config</option>';
    foreach ($ixcCol as $v => $t) $o .= '<option value="' . h((string)$v) . '"' . ((string)$v === $atual ? ' selected' : '') . '>' . h($t) . '</option>';
    return $o . '</select>';
};
$ICONES = [
    'vendas' => '<path d="M4 6h16M4 12h16M4 18h10"/>',
    'vendedores' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.6 3.4-5.5 6.5-5.5s5.7 1.9 6.5 5.5"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14.8c2 .7 3.2 2.4 3.6 5.2"/>',
    'planos' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M7 10h6M7 14h10"/>',
    'planilha' => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M4 9h16M4 15h16M10 3v18"/>', // PLANILHA-TEMP
    'comissoes' => '<circle cx="12" cy="12" r="9"/><path d="M15 9.5c-.5-1-1.6-1.5-3-1.5-1.8 0-3 .9-3 2.1 0 2.9 6 1.6 6 4.6 0 1.3-1.3 2.3-3 2.3-1.5 0-2.7-.6-3.2-1.7M12 6.5V8m0 9v1.5"/>',
    'mes' => '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 9h18M8 2.5v3M16 2.5v3M7.5 13.5h3M7.5 17h6"/>',
    'dash' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
    'config' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
    'gestores' => '<path d="M12 3l8 3v6c0 4.5-3.4 8.2-8 9-4.6-.8-8-4.5-8-9V6z"/><path d="M9 12l2 2 4-4"/>',
    'recolhimento' => '<path d="M3 7l9-4 9 4-9 4z"/><path d="M3 7v10l9 4 9-4V7M12 11v10"/>',
    'recolhimentos' => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/>',
    'rec_teste' => '<path d="M9 3h6M10 3v6l-5 9a2 2 0 0 0 1.7 3h10.6a2 2 0 0 0 1.7-3l-5-9V3"/><path d="M7.5 15h9"/>',
    'rec_comissao' => '<circle cx="12" cy="12" r="9"/><path d="M15 9.5c-.5-1-1.6-1.5-3-1.5-1.8 0-3 .9-3 2.1 0 2.9 6 1.6 6 4.6 0 1.3-1.3 2.3-3 2.3-1.5 0-2.7-.6-3.2-1.7M12 6.5V8m0 9v1.5"/>',
    'instalacao' => '<path d="M3 10l9-7 9 7v10a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
    'oper' => '<path d="M12 14l4-4"/><path d="M3.3 19a10 10 0 1 1 17.4 0"/><circle cx="12" cy="14" r="1.5"/>',
    'permissoes' => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
    'recibos' => '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6M9 16h3"/>',
    'serv' => '<path d="M2 21h20M5 21V9l3-2v14M16 21V9l3-2v14M8 10h8M8 14h8"/>',
    'aluguel' => '<path d="M3 9l1.5-5h15L21 9M3 9v11h18V9M3 9c0 1.7 1.3 3 3 3s3-1.3 3-3c0 1.7 1.3 3 3 3s3-1.3 3-3c0 1.7 1.3 3 3 3s3-1.3 3-3M10 20v-5h4v5"/>',
    'credito' => '<path d="M5 17h14v-5l-2-5H7l-2 5z"/><path d="M5 12h14"/><circle cx="8" cy="17" r="2"/><circle cx="16" cy="17" r="2"/>',
    'fornecedores' => '<path d="M3 7h11v10H3zM14 10h4l3 3v4h-7"/><circle cx="7" cy="18" r="2"/><circle cx="17" cy="18" r="2"/>',
    'dre' => '<path d="M4 4v16h16"/><path d="M8 15l3-4 3 2 5-6"/><path d="M15 7h4v4"/>',
    'rh' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.6 3.4-5.5 6.5-5.5s5.7 1.9 6.5 5.5"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14.8c2 .7 3.2 2.4 3.6 5.2"/>',
];
$svg = fn(string $k) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $ICONES[$k] . '</svg>';
$aba = fn(string $k, string $t, string $ic = '') => '<a href="?p=' . $k . '"' . (($p === $k || ($k === 'vendas' && $p === 'excluir')) ? ' aria-current="page"' : '') . '>' . $svg($ic ?: $k) . $t . '</a>';
/** Grupo do menu que abre e fecha (sem JavaScript); fica aberto quando a página atual está nele. Some se não tiver nada liberado. */
$grupo = function (string $ic, string $t, array $itens) use ($p, $svg): string {
    $itens = array_filter($itens, fn($i) => $i[2]);
    if (!$itens) return '';
    $aberto = in_array($p, array_merge(...array_map(fn($i) => $i[3] ?? [$i[0]], $itens)), true);
    $h = '';
    foreach ($itens as $i) $h .= '<a href="?p=' . $i[0] . '"' . (in_array($p, $i[3] ?? [$i[0]], true) ? ' aria-current="page"' : '') . '>' . h($i[1]) . '</a>';
    return '<details class="grupo"' . ($aberto ? ' open' : '') . '><summary>' . $svg($ic) . $t . '<svg class="seta" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg></summary><div class="sub">' . $h . '</div></details>';
};
?>
<!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Portal Sidnet</title>
<link rel="icon" href="/app/icon-192.png">
<style>
/* Painel de operação: barra no topo, uma tabela por tela, estado em selos coloridos */
:root{--bg:#eef3f4;--surface:#fff;--ink:#122a30;--muted:#5b7177;--line:#d3dfe2;--brand:#0a6fa3;--brand-ink:#fff;
--q:#f2a516;--ok:#1d7a46;--ok-bg:#e3f3e9;--er:#b42318;--er-bg:#fdecea;
--f:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;--mono:ui-monospace,Menlo,Consolas,monospace}
@media (prefers-color-scheme:dark){:root{--bg:#0c1719;--surface:#14252a;--ink:#e4eef0;--muted:#93aab0;--line:#27414a;--brand:#3fb3c8;--brand-ink:#06272e;
--q:#f5b73d;--ok:#5fd393;--ok-bg:#12321f;--er:#ff8a7a;--er-bg:#3a1714;color-scheme:dark}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:14px/1.45 var(--f)}
header{background:var(--brand);color:var(--brand-ink);padding:12px max(16px,env(safe-area-inset-left))}
header .in{max-width:1200px;margin:0 auto;display:flex;gap:16px;align-items:center;flex-wrap:wrap}
header b{font-size:16px;margin-right:auto}header .marca{display:flex;align-items:center;gap:10px}header .marca img{background:#fff;border-radius:12px;padding:2px}header a{color:inherit;text-decoration:none;opacity:.85;font-weight:600}header a[aria-current]{opacity:1;text-decoration:underline}
main{max-width:1200px;margin:0 auto;padding:16px max(16px,env(safe-area-inset-right)) 40px max(16px,env(safe-area-inset-left));display:grid;gap:14px}
.card{background:var(--surface);border:1px solid var(--line);border-radius:10px;padding:14px}
.msg{background:var(--surface);border:1px solid var(--line);border-left:4px solid var(--brand);border-radius:8px;padding:10px 12px;overflow-wrap:anywhere}
.chave{font:600 18px/1.3 var(--mono);letter-spacing:.04em;background:var(--bg);padding:8px 10px;border-radius:6px;user-select:all;display:inline-block;margin:6px 0}
.tw{overflow-x:auto}table{border-collapse:collapse;width:100%;min-width:760px}
th,td{text-align:left;padding:8px 10px;border-bottom:1px solid var(--line);vertical-align:top}th{font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:var(--muted)}
td.n{font-variant-numeric:tabular-nums;white-space:nowrap}
.pill{display:inline-block;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;padding:3px 8px;border-radius:20px;white-space:nowrap}
.pill.q{background:color-mix(in srgb,var(--q) 25%,var(--surface))}.pill.ok{background:var(--ok-bg);color:var(--ok)}.pill.er{background:var(--er-bg);color:var(--er)}.pill.mu{background:var(--bg);color:var(--muted)}
.err{color:var(--er);font-size:12.5px;max-width:380px}
button,input,select{font:inherit;color:inherit}input,select{padding:7px 9px;border:1px solid var(--line);border-radius:6px;background:var(--bg)}
button{padding:6px 11px;border-radius:6px;border:1px solid var(--line);background:var(--surface);cursor:pointer;font-weight:600}
button.pri{background:var(--brand);color:var(--brand-ink);border-color:var(--brand)}button:focus-visible,input:focus-visible,select:focus-visible{outline:3px solid color-mix(in srgb,var(--brand) 45%,transparent)}
form.in{display:inline}.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
details summary{cursor:pointer;color:var(--brand);font-size:12.5px}pre{white-space:pre-wrap;font:12px/1.4 var(--mono);max-width:420px;overflow-wrap:anywhere}
.small{color:var(--muted);font-size:12.5px}
a.bt{display:inline-block;padding:6px 11px;border-radius:6px;border:1px solid var(--line);background:var(--surface);font-weight:600;text-decoration:none}
button.del,a.bt.del{color:var(--er);border-color:color-mix(in srgb,var(--er) 40%,var(--line))}button.del.pri{background:var(--er);color:#fff;border-color:var(--er)}
.login{max-width:380px;display:grid;gap:8px}.login input{width:100%}h2{margin:0 0 8px;font-size:16px}

/* ===== versão viva: menu lateral em degradê, cartões arredondados, cores por tipo ===== */
:root{--bg:#f3f6fc;--surface:#fff;--ink:#0f1b3d;--muted:#56627d;--line:#e1e7f2;--brand:#1d4ed8;--brand-ink:#fff;
--q:#f59e0b;--ok:#047857;--ok-bg:#dcfce7;--er:#be123c;--er-bg:#ffe4e6;--sombra:0 6px 20px rgba(15,27,61,.07);
--g-lado:linear-gradient(180deg,#0b1e5b 0%,#102a7a 60%,#0e7490 100%);--g-btn:linear-gradient(90deg,#1d4ed8,#0891b2);--g-cta:linear-gradient(90deg,#f59e0b,#f97316)}
@media (prefers-color-scheme:dark){:root{--bg:#0a1330;--surface:#111d42;--ink:#e7ecfb;--muted:#a3b0d0;--line:#24315c;--brand:#7aa2ff;--brand-ink:#0a1330;
--ok:#6ee7a8;--ok-bg:#0f3326;--er:#fda4af;--er-bg:#3b1220;--sombra:0 6px 20px rgba(0,0,0,.35)}}
body.dentro{display:flex;flex-wrap:wrap;min-height:100vh}
body.fora{min-height:100vh;background:linear-gradient(165deg,#0b1e5b 0%,#1d4ed8 48%,#0891b2 100%);display:grid;place-items:center}
body.fora main{width:100%;max-width:420px}
.lado{flex:1 1 230px;max-width:100%;box-sizing:border-box;background:var(--g-lado);color:#fff;padding:22px 16px;display:flex;flex-direction:column;gap:24px}
.lado .marca{display:flex;align-items:center;gap:12px}
.lado .marca img{background:#fff;border-radius:14px;padding:2px;flex:none}
.lado .marca .sair{margin-left:auto;flex:none;color:#fff;text-decoration:none;font-weight:700;font-size:13px;padding:8px 14px;border-radius:12px;background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.35)}.lado .marca .sair:hover,.lado .marca .sair:focus-visible{background:rgba(255,255,255,.28)}
.lado .marca b{display:block;font-size:15.5px}.lado .marca span{font-size:12px;color:#bfdbfe}
.lado nav{display:flex;flex-direction:column;gap:4px}
.lado nav a{display:flex;align-items:center;gap:12px;height:44px;padding:0 12px;border-radius:14px;color:#dbeafe;text-decoration:none;font-weight:700}
.lado nav a svg{width:20px;height:20px}
.lado nav a[aria-current]{background:rgba(255,255,255,.16);color:#fff}
/* opções que envolvem dinheiro (comissões e recibos) em verde */
.lado nav a:is([href="?p=comissoes"],[href="?p=planilha"],[href="?p=rec_comissao"],[href="?p=inst_comissao"],[href="?p=recibos"],[href="?p=auditoria"]){color:#4ade80}
.lado nav a:hover{background:rgba(255,255,255,.1)}
.lado .status{margin-top:auto;background:rgba(255,255,255,.12);border-radius:16px;padding:14px;display:grid;gap:6px;font-size:13px}
.lado .status div{display:flex;align-items:center;gap:8px;font-weight:700}
.lado .status i{width:8px;height:8px;border-radius:50%;background:#4ade80;box-shadow:0 0 0 4px rgba(74,222,128,.25)}
.lado .status span{font-size:12px;color:#bfdbfe}.lado .status a{color:#fff;font-weight:700}
body.dentro main{flex:999 1 560px;min-width:0;max-width:none;margin:0;padding:26px clamp(16px,3vw,32px) 40px;align-content:start}
.topo{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px}
.topo h1{margin:0;font-size:28px;letter-spacing:-.02em}.topo p{margin:2px 0 0}
button.cta{background:var(--g-cta);color:#1c1203;border:0;height:46px;padding:0 18px;border-radius:14px;font-weight:800;box-shadow:0 10px 22px rgba(249,115,22,.35)}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px}
.kpi{background:var(--surface);border-radius:20px;padding:16px 18px;box-shadow:var(--sombra);display:grid;gap:4px}
.kpi span{font-size:13px;font-weight:700;color:var(--muted)}.kpi b{font-size:32px;line-height:1.1}.kpi small{font-size:12px;color:var(--muted)}
.kpi b.q{color:#b45309}.kpi b.er{color:var(--er)}.kpi b.ok{color:var(--ok)}
.kpi.forte{background:var(--g-btn);color:#fff;box-shadow:0 12px 28px rgba(29,78,216,.28)}.kpi.forte span,.kpi.forte small{color:#dbeafe}
.card{border:0;border-radius:20px;box-shadow:var(--sombra)}
.msg{border:0;border-left:5px solid var(--brand);border-radius:14px;box-shadow:var(--sombra)}
.pill{border-radius:10px;padding:6px 11px;font-size:12px}
.acoes{display:flex;gap:6px;flex-wrap:nowrap;align-items:center}.acoes form{margin:0}
.pill.q{background:#fef3c7;color:#92400e}
button{border-radius:10px}button.pri{background:var(--g-btn);border:0;color:#fff}
input,select{border-radius:10px}
th{background:transparent}tr:hover td{background:color-mix(in srgb,var(--brand) 4%,transparent)}
.tp{display:inline-block;padding:4px 10px;border-radius:10px;font-size:12px;font-weight:800;white-space:nowrap}
.tp-venda{background:#dbeafe;color:#1e40af}.tp-upgrade{background:#ede9fe;color:#5b21b6}.tp-segundo{background:#d1fae5;color:#065f46}
.filtros{align-items:center}.filtros a{border-radius:12px;padding:2px;border:2px solid transparent;text-decoration:none}.filtros a.on{border-color:var(--brand)}.filtros .sep{width:1px;height:24px;background:var(--line);margin:0 4px}.filtros select{min-width:200px}
.plv{min-width:130px}.plv b{font-size:14px}
.entrada{max-width:420px;margin:0 auto;border-radius:26px;padding:26px 22px;text-align:left}
.entrada .logo-entrada{display:block;margin:0 auto;border-radius:32px}
.entrada h2{text-align:center;font-size:22px;margin:4px 0 6px}.entrada h2 span{display:block;font-size:13px;color:var(--muted);font-weight:600}
.entrada button.pri{background:var(--g-cta);color:#1c1203;height:48px;font-weight:800;font-size:16px;margin-top:6px}


/* comissões */
.filtros{gap:8px}.filtros label{font-weight:600}
.kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}
.kpis div{background:var(--surface);border:1px solid var(--line);border-radius:14px;padding:12px 14px}
.kpis b{display:block;font-size:20px;font-variant-numeric:tabular-nums}.kpis span{font-size:12.5px;color:var(--muted)}
.kpis .ok b{color:var(--ok)}.kpis .q b{color:#b45309}
@media (max-width:800px){.kpis{grid-template-columns:repeat(2,minmax(0,1fr))}}
.com table{min-width:1260px}.com th,.com td{padding:8px 6px}.com td{vertical-align:middle}.com input,.com select{height:34px;padding:0 8px;font-size:13px}.com input{width:82px}.com input[type=date]{width:136px}.com td.small{max-width:130px}
.com input.forte{font-weight:700}.com .prev{color:#b45309;font-weight:600}
.com tr.vend-h td{background:var(--bg);border-top:2px solid var(--line);padding:10px 8px}.com tr.vend-h b{font-size:15px;margin-right:10px}.com tr.vend-h span{font-size:12.5px;color:var(--muted);font-variant-numeric:tabular-nums}.com tr.vend-h a{margin-left:12px;font-size:13px;font-weight:600;color:#1d4ed8}
.vds h2 .small{font-weight:400}.vds td a{color:#1d4ed8;text-decoration:none}.vds td a:hover{text-decoration:underline}.vds td.n,.vds th.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}.vds tr.sel td{background:var(--bg)}.vds tr.sel td:first-child{box-shadow:inset 3px 0 0 #2563eb}
.navv{display:flex;align-items:center;gap:12px;flex-wrap:wrap}.navv .quem{display:grid;flex:1;min-width:160px}.navv .quem b{font-size:18px}.navv .setas{display:flex;gap:8px;flex-wrap:wrap}
.navv a.bt{display:inline-flex;align-items:center;height:38px;padding:0 14px;border:1px solid var(--line);border-radius:10px;text-decoration:none;color:var(--fg);font-weight:600;background:var(--surface)}.navv a.bt.pri{background:var(--g-btn);border:0;color:#fff}
.com .rs{position:relative;display:inline-block}.com .rs::before{content:"R$";position:absolute;left:9px;top:50%;transform:translateY(-50%);font-size:12px;color:var(--muted);pointer-events:none}.com .rs input{padding-left:30px;width:100px}
.mes{display:grid;gap:0;padding-top:6px}.mes>*{min-width:0}
.mes-l{display:grid;grid-template-columns:minmax(200px,2fr) repeat(5,minmax(60px,.7fr)) repeat(3,minmax(96px,1fr));gap:10px;align-items:center;padding:12px 8px;border-bottom:1px solid var(--line);font-variant-numeric:tabular-nums}
.mes-l>span:not(.quem){text-align:right}.mes-l>span:first-child{text-align:left}.mes-h{font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--muted)}
.mes-v>summary{cursor:pointer;list-style:none;border-radius:10px;color:var(--fg)}.mes-v>summary::-webkit-details-marker{display:none}.mes-v>summary:hover{background:var(--bg)}
.mes-v .quem{display:grid;gap:6px}.mes-v .quem b::before{content:"▸ ";color:var(--muted)}.mes-v[open] .quem b::before{content:"▾ "}
.mes-v[open]>summary{background:var(--bg)}.mes-v small{color:var(--muted)}
.mes .barra-m{display:block;height:6px;border-radius:3px;background:var(--line)}.mes .barra-m i{display:block;height:100%;border-radius:3px;background:linear-gradient(90deg,#2563eb,#0891b2)}
.mes table.det{margin:6px 0 14px;font-size:13px;min-width:640px}.mes table.det td,.mes table.det th{padding:7px 8px}
.mes-t{font-weight:700;border-top:2px solid var(--line);border-bottom:0}
@media (max-width:900px){.mes-h{display:none}.mes-l{grid-template-columns:1fr 1fr;row-gap:4px}.mes-l>.quem,.mes-t>span:first-child{grid-column:1/-1}.mes-l>span[data-r]{text-align:left;font-size:13px}.mes-l>span[data-r]::before{content:attr(data-r) ": ";color:var(--muted)}}
.com tr.paga td{background:#dcfce7}.com tr.mes2 td{background:#dbeafe}.com tr.atrasou td{background:#e5e7eb}.com tr.naopagou td{background:#ffedd5}
.com tr.naopagou td b,.com tr.naopagou td.small,.com tr.naopagou td .small,.com tr.naopagou td input:not([type=date]){text-decoration:line-through;text-decoration-color:#c2410c}
@media (prefers-color-scheme:dark){.com tr.paga td{background:#12321f}.com tr.mes2 td{background:#172a46}.com tr.atrasou td{background:#2b2f36}.com tr.naopagou td{background:#3b2412}}
.com label.sub:has(input:disabled){display:none}.com label.sub{display:flex;align-items:center;gap:6px;margin-top:4px;font-size:11.5px;color:var(--muted);white-space:nowrap}.com label.sub input[type=date]{width:128px;height:28px}
.com .legenda{display:flex;flex-wrap:wrap;gap:6px 8px;align-items:center;margin-bottom:10px}.com .lg{font-size:12px;padding:3px 9px;border-radius:999px;border:1px solid var(--line);background:var(--surface)}
.com .lg.mes2{background:#dbeafe}.com .lg.paga{background:#dcfce7}.com .lg.atrasou{background:#e5e7eb}.com .lg.apagar{background:#fef9c3}.com .lg.naopagou{background:#ffedd5;text-decoration:line-through;text-decoration-color:#c2410c}
@media (prefers-color-scheme:dark){.com .lg.mes2{background:#172a46}.com .lg.paga{background:#12321f}.com .lg.atrasou{background:#2b2f36}.com .lg.apagar{background:#3a3210}.com .lg.naopagou{background:#3b2412}}
/* PLANILHA-TEMP */ .pl table{min-width:1150px}.pl select{min-width:140px}.pl input.obs{width:180px}
.com tr.apagar td{background:#fef9c3}
.com tr.duplicada td{background:#ede9fe}.com .lg.duplicada{background:#ede9fe;color:#5b21b6;font-weight:600}.com tr.duplicada .dup{color:#5b21b6}
@media (prefers-color-scheme:dark){.com tr.duplicada td{background:#2e2350}.com .lg.duplicada{background:#2e2350;color:#ddd6fe}.com tr.duplicada .dup{color:#ddd6fe}}
.com .dup{display:block;margin-top:4px;font-size:12px;line-height:1.35}.com .dup label{display:inline-flex;gap:4px;align-items:center;margin-top:2px;font-weight:600;cursor:pointer}
@media (prefers-color-scheme:dark){.com tr.apagar td{background:#3a3210}}
.com .salvar{position:sticky;bottom:0;display:flex;gap:12px;justify-content:flex-end;align-items:center;padding:12px 0 2px;background:var(--surface)}
tr.soma td{font-weight:700;border-top:2px solid var(--line)}
/* entrada do painel: logo animada à esquerda, formulário à direita */
body.fora main{max-width:none;margin:0;padding:0;min-height:100vh;display:grid;grid-template-columns:minmax(0,1.15fr) minmax(400px,1fr);gap:0;background:#f8fafc}
.entra-arte{display:grid;place-items:center;position:relative;overflow:hidden;background:#0a1430}
.entrada{align-self:center;justify-self:center;width:100%;max-width:400px;padding:24px;display:grid;gap:8px;background:transparent;border:0;box-shadow:none;animation:rise .7s ease-out both;color:#0f1b3d}
.entrada .sobre{font-size:12px;font-weight:800;letter-spacing:.12em;text-transform:uppercase;color:#2563eb}
.entrada h1{font-size:32px;line-height:1.1;margin:0;color:#0f1b3d;letter-spacing:-.02em}
.entrada .small{margin:0 0 8px;color:#475569}
.entrada label{font-weight:600;color:#0f1b3d}
.entrada input{background:#fff;border:1.5px solid #cbd5e1;color:#0f1b3d;height:46px;padding:0 12px}
.entrada input:focus{outline:0;border-color:#2563eb;box-shadow:0 0 0 3px rgba(37,99,235,.2)}
.entrada .msg{margin:0 0 4px}
@media (max-width:899px){body.fora main{grid-template-columns:1fr;grid-template-rows:auto 1fr}.entra-arte{height:300px}.entra-arte .lg-wrap{width:260px;height:260px}.entra-arte .lg{transform:scale(.5)}}
.fx{position:absolute;inset:0}
.fx i{position:absolute;border-radius:50%;filter:blur(60px);opacity:.75;animation:drift 18s ease-in-out infinite alternate}
.fx .b1{width:420px;height:420px;background:#2563eb;left:-120px;top:-100px}
.fx .b2{width:360px;height:360px;background:#7c3aed;right:-120px;top:30%;animation-duration:22s;animation-delay:-6s}
.fx .b3{width:380px;height:380px;background:#0891b2;left:20%;bottom:-160px;animation-duration:26s;animation-delay:-12s}
.fx canvas{position:absolute;inset:0;width:100%;height:100%}
@keyframes drift{0%{transform:translate(0,0) scale(1)}50%{transform:translate(60px,40px) scale(1.15)}100%{transform:translate(-40px,70px) scale(.95)}}
.lg-wrap{position:relative;width:420px;height:420px}
.lg{transform:scale(.8077);transform-origin:0 0}
.lg-ring{animation:spin 40s linear infinite}
.lg-conic{position:absolute;inset:-30%;background:conic-gradient(from 0deg,#2563eb,#7c3aed,#e11d48,#d97706,#059669,#0891b2,#2563eb);animation:spin 6s linear infinite;z-index:0}
.lg-glow{animation:breathe 3.2s ease-in-out infinite}
.lg-sat{animation:bob 3.4s ease-in-out infinite;animation-delay:var(--d)}
.lg-spoke::after{content:"";position:absolute;top:-2px;left:0;width:12px;height:12px;border-radius:50%;background:#fff;box-shadow:0 0 12px 4px #ffffffaa;animation:packet 2.4s ease-in infinite}
.lg-spoke:nth-of-type(2n)::after{animation-delay:-.8s}.lg-spoke:nth-of-type(3n)::after{animation-delay:-1.6s}
@keyframes spin{to{transform:rotate(360deg)}}
@keyframes breathe{0%,100%{transform:scale(.92);opacity:.55}50%{transform:scale(1.08);opacity:1}}
@keyframes bob{0%,100%{translate:0 0}50%{translate:0 -10px}}
@keyframes packet{0%{transform:translateX(0);opacity:0}15%{opacity:1}100%{transform:translateX(56px);opacity:0}}
@keyframes rise{from{opacity:.001;transform:translateY(14px)}to{opacity:1;transform:none}}
@media (prefers-reduced-motion:reduce){.fx i,.lg-ring,.lg-conic,.lg-glow,.lg-sat,.lg-spoke::after,.entra form{animation:none!important}}


td.row{display:table-cell;white-space:nowrap;text-align:right}td.row>*{margin:2px 0 2px 4px;vertical-align:middle}
/* dashboard comercial (só admin) */
main>*{min-width:0}
.dh-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px}
.dh-kpis .kpi b.dh-r{font-size:24px}.dh-kpis .kpi small{font-weight:700}
.dh-up{color:var(--ok)}.dh-dn{color:var(--er)}.dh-eq{color:var(--muted)}
.kpi.forte .dh-up,.kpi.forte .dh-dn,.kpi.forte .dh-eq{color:#fff}
.dh-2{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(380px,100%),1fr));gap:14px}
.dh-card h2{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap}.dh-card h2 small{font-weight:600;color:var(--muted);font-size:12.5px}
.dh-rank{display:grid;gap:10px;margin-top:6px}
.dh-rk{display:grid;grid-template-columns:34px 1fr auto;gap:10px;align-items:center}
.dh-rk .pos{width:30px;height:30px;border-radius:50%;display:grid;place-items:center;font-weight:800;background:var(--bg);color:var(--muted)}
.dh-rk:nth-child(1) .pos{background:#fde68a;color:#78350f}.dh-rk:nth-child(2) .pos{background:#e2e8f0;color:#334155}.dh-rk:nth-child(3) .pos{background:#fed7aa;color:#7c2d12}
.dh-rk .nm{font-weight:700;display:flex;gap:6px;align-items:baseline;flex-wrap:wrap}.dh-rk .nm small{color:var(--muted);font-weight:600}
.dh-bar{height:10px;border-radius:6px;background:var(--bg);overflow:hidden;margin-top:5px;position:relative}.dh-bar i{display:block;height:100%;border-radius:6px}
.dh-bar.v i{background:linear-gradient(90deg,#1d4ed8,#0891b2)}.dh-bar.u i{background:linear-gradient(90deg,#7c3aed,#c026d3)}
.dh-bar.ok i{background:linear-gradient(90deg,#059669,#10b981)}.dh-bar.mid i{background:linear-gradient(90deg,#f59e0b,#f97316)}.dh-bar.low i{background:linear-gradient(90deg,#e11d48,#f43f5e)}
.dh-bar .ritmo{position:absolute;top:-2px;bottom:-2px;width:2px;background:var(--ink);opacity:.55}
.dh-rk .num{text-align:right;font-variant-numeric:tabular-nums}.dh-rk .num b{font-size:20px;display:block;line-height:1.1}.dh-rk .num span{font-size:12px;font-weight:800}
.dh-seg{display:inline-flex;background:var(--bg);border-radius:12px;padding:3px;gap:2px}
.dh-seg a{padding:5px 12px;border-radius:9px;font-size:13px;font-weight:600;text-decoration:none;color:inherit}.dh-seg a[aria-current]{background:var(--surface);box-shadow:0 1px 4px rgba(15,27,61,.12);color:var(--brand)}
.dh-chart{width:100%;height:auto;display:block}.dh-chart text{font:12px var(--f);fill:var(--muted)}.dh-chart text.on{font-weight:800;fill:var(--ink)}
.dh-leg{display:flex;flex-wrap:wrap;gap:12px;font-size:12.5px;font-weight:700;margin-top:6px}.dh-leg span{display:flex;align-items:center;gap:6px}.dh-leg i{width:12px;height:12px;border-radius:4px;display:inline-block}
.dh-prog{display:flex;align-items:center;gap:8px;min-width:170px}.dh-prog .dh-bar{flex:1;margin:0;height:12px}.dh-prog b{font-size:12.5px;min-width:42px;text-align:right}
.dh-metas table{min-width:860px}.dh-metas td{vertical-align:middle}.dh-metas input{width:76px;text-align:center;font-weight:700}.dh-metas .dh-pct{white-space:nowrap}.dh-metas .dh-pct input{width:52px}.dh-regra{margin:0 0 8px;padding:8px 10px;border-radius:8px;background:var(--bg)}
.dh-chip{display:inline-block;white-space:nowrap;font-size:11.5px;font-weight:800;padding:3px 8px;border-radius:8px}.dh-chip.ok{background:var(--ok-bg);color:var(--ok)}.dh-chip.q{background:#fef3c7;color:#92400e}.dh-chip.er{background:var(--er-bg);color:var(--er)}
.rk-podio{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(220px,100%),1fr));gap:12px;margin:14px 0}
.rk-p{background:var(--surface);border:1px solid var(--line);border-radius:16px;padding:14px 16px;display:grid;gap:6px;position:relative}
.rk-p1{border-color:#f59e0b;box-shadow:0 0 0 2px #fde68a inset}.rk-p2{border-color:#94a3b8}.rk-p3{border-color:#fb923c}
.rk-med{width:38px;height:38px;border-radius:50%;display:grid;place-items:center;font-weight:800;font-size:15px;background:#e2e8f0;color:#334155}
.rk-p1 .rk-med{background:#fde68a;color:#78350f}.rk-p3 .rk-med{background:#fed7aa;color:#7c2d12}
.rk-nm{font-size:16px}.rk-big{font-size:28px;font-weight:800;line-height:1.1}.rk-big small{font-size:13px;color:var(--muted);font-weight:700}
.rk-det{display:flex;flex-wrap:wrap;gap:6px;align-items:center;font-size:12.5px;font-weight:700;color:var(--muted)}
.rk-chips{display:flex;flex-wrap:wrap;gap:5px;margin-top:5px}
.rk-mes td,.rk-mes th{text-align:center}.rk-mes td:first-child,.rk-mes th:first-child{text-align:left}
td.dlt{font-weight:800;white-space:nowrap}
.perm{min-width:760px}.perm td,.perm th{vertical-align:middle}.perm th:not(:first-child),.perm td:not(:first-child){text-align:center}.perm .ck input{width:20px;height:20px;cursor:pointer}
.lado .status a+a{margin-top:-2px}
.lado nav details.grupo summary{list-style:none;display:flex;align-items:center;gap:12px;height:44px;padding:0 12px;border-radius:14px;color:#dbeafe;font-weight:700;font-size:14px;cursor:pointer}
.lado nav details.grupo summary::-webkit-details-marker{display:none}
.lado nav details.grupo summary:hover{background:rgba(255,255,255,.1)}.lado nav details.grupo summary svg{width:20px;height:20px;flex:none}
.lado nav details.grupo summary .seta{margin-left:auto;width:16px;height:16px;transition:transform .15s}.lado nav details.grupo[open] summary .seta{transform:rotate(180deg)}
.lado nav .sub{display:flex;flex-direction:column;gap:2px;margin:2px 0 4px 21px;padding-left:12px;border-left:2px solid rgba(255,255,255,.18)}
.lado nav .sub a{height:38px;font-size:13.5px}
.rec-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(200px,100%),1fr));gap:10px 12px;align-items:end}
.rec-form label{display:grid;gap:4px;font-size:12.5px;font-weight:700;color:var(--muted);min-width:0}
.rec-form input,.rec-form select,.rec-form textarea{width:100%;min-width:0;font:inherit;color:var(--ink);padding:8px 10px;border:1px solid var(--line);border-radius:10px;background:var(--bg)}
.rec-form .larga{grid-column:1/-1}.rec-form textarea{min-height:64px;font-family:var(--mono);font-size:13px;text-transform:uppercase}
.rec-form .comb{display:flex;gap:6px}.rec-form .comb input{flex:1}
.abas{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 14px}.abas a{padding:9px 14px;border-radius:12px;border:1px solid var(--line);color:var(--muted);text-decoration:none;font-weight:700;font-size:14px}.abas a.on{background:var(--surface);color:var(--ink);border-color:var(--brand)}
.rec-eqs{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px 12px;margin:6px 0 4px;max-width:760px}.rec-eqs input{font-family:var(--mono);text-transform:uppercase}
.mac{display:inline-block;font:600 12px/1.2 var(--mono);background:var(--bg);border-radius:6px;padding:3px 6px;margin:1px 2px 1px 0;white-space:nowrap}
.rec tfoot td{font-weight:800;border-bottom:0}.rec td{vertical-align:middle}
.rec input.val{width:96px;text-align:right;font-weight:700}.rec .ck input{width:18px;height:18px}
.inst-tecs{display:grid;gap:6px}.inst-tecs label{display:flex;align-items:center;justify-content:space-between;gap:10px;font-weight:600}
.rec-pes{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(240px,100%),1fr));gap:12px}
.rec-pes .card{display:grid;gap:4px}.rec-pes .papel{font-size:12.5px;color:var(--muted);font-weight:700}.rec-pes .tot{font-size:26px;font-weight:800}
.tp.pago{background:#ede9fe;color:#5b21b6}
.perm-gestores a.bt.on{background:var(--g-btn);color:#fff;border-color:transparent}.perm-gestores a.bt.on .small{color:#dbeafe}
.perm-arvore{display:grid;gap:2px;max-width:640px}
.pn{display:flex;align-items:center;gap:8px;padding:6px 8px;border-radius:10px;font-size:13.5px;cursor:pointer}.pn:hover{background:var(--bg)}.pn input{width:18px;height:18px;flex:none}
.pn0{font-weight:800;margin-top:6px;border-top:1px solid var(--line);border-radius:0;padding-top:10px}.pn1{padding-left:32px;font-weight:600}.pn2{padding-left:58px;font-weight:500;font-size:13px}.pn.off{color:var(--muted);cursor:default}
.vista>*,main>*{min-width:0}
.rh-tipos{display:flex;gap:6px;flex-wrap:wrap}.rh-tipos a{display:inline-block;padding:8px 14px;border-radius:12px;border:1px solid var(--line);background:var(--surface);font-weight:700;text-decoration:none;color:var(--ink)}
.rh-tipos a[aria-current]{background:var(--g-btn);color:#fff;border-color:transparent}
.tp-horas{background:#dbeafe;color:#1e40af}.tp-sobre{background:#ede9fe;color:#5b21b6}.tp-compl{background:#d1fae5;color:#065f46}.tp-pag{background:#fef3c7;color:#92400e}
td.r,th.r{text-align:right}
.cal{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:6px;margin-top:12px;max-width:820px}
.cal-s{font-size:11.5px;font-weight:800;color:var(--muted);text-align:center}
.cal-d{min-height:72px;border:1px solid var(--line);border-radius:12px;padding:6px;display:grid;align-content:start;gap:4px;font-size:12px;background:var(--surface)}
.cal-d.util{color:var(--muted)}.cal-d.fds{background:var(--bg)}.cal-d.fer{background:#fff7ed;border-color:#fdba74}
.cal-d label{display:grid;gap:2px;cursor:pointer}.cal-d label input{position:absolute;opacity:0;pointer-events:none}.cal-d label span{font-size:11px;color:#9a3412;font-weight:700}.cal-d.fds label span{visibility:hidden;color:#5b21b6}
.cal-d:has(label input:checked){background:#ede9fe;border-color:#7c3aed;box-shadow:inset 0 0 0 1px #7c3aed}.cal-d:has(label input:checked) label span{visibility:visible;color:#5b21b6}
.cal-d:has(label input:focus-visible){outline:2px solid #2563eb;outline-offset:2px}
.cal-d input[name^="h["]{width:100%;box-sizing:border-box;padding:4px 6px;font-size:12px;border-radius:8px}
.cal-leg{display:flex;gap:14px;flex-wrap:wrap;margin-top:8px}.cal-leg span::before{content:"";display:inline-block;width:11px;height:11px;border-radius:3px;margin-right:5px;vertical-align:-1px;border:1px solid var(--line);background:var(--bg)}
.cal-leg .fer::before{background:#fff7ed;border-color:#fdba74}.cal-leg .on::before{background:#ede9fe;border-color:#7c3aed}
.cal-tot{background:var(--bg);border-radius:12px;padding:10px 14px;margin-top:12px;display:grid;gap:4px;font-size:13px;max-width:820px;box-sizing:border-box}.cal-tot div{display:flex;justify-content:space-between;gap:10px}.cal-tot .t{border-top:1px solid var(--line);padding-top:6px;font-weight:800}
@media (max-width:560px){.cal{gap:3px}.cal-d{min-height:58px;padding:4px;font-size:11px}.cal-d label span{font-size:9.5px}.cal-d input[name^="h["]{font-size:11px;padding:3px}}
.rcb-filtro{display:grid;gap:12px}.rcb-filtro .row{align-items:center}
.og{display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border-radius:12px;border:1px solid var(--line);background:var(--surface);font-weight:700;font-size:13px;cursor:pointer}.og input{width:16px;height:16px}
.op{display:inline-flex;align-items:center;gap:6px;font-weight:700;font-size:13px}
.o-vendas{background:#dbeafe;color:#1e40af}.o-rec{background:#e0f2fe;color:#075985}.o-inst{background:#fce7f3;color:#9d174d}.o-rh{background:#ede9fe;color:#5b21b6}
.rcb-cpfs{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(260px,100%),1fr));gap:10px}.rcb-cpfs label{display:grid;gap:4px;font-weight:700;font-size:13px}
.rfolhas{display:grid;gap:18px;justify-items:start;overflow-x:auto}
.rfolha{width:210mm;height:297mm;background:#fff;color:#111;box-shadow:var(--sombra);padding:8mm 10mm;box-sizing:border-box;display:grid;grid-template-rows:repeat(4,minmax(0,1fr));font:11px/1.35 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
.rc{border-bottom:1px dashed #999;padding:4mm 2mm;display:grid;grid-template-rows:auto auto 1fr auto;gap:2mm;overflow:hidden}
.rc:last-child,.rc.vazio{border-bottom:0}
.rc .cab{display:flex;justify-content:space-between;gap:8px;border-bottom:1.5px solid #111;padding-bottom:1.5mm}.rc .cab b{font-size:12.5px}.rc .cab .t{font-weight:800;letter-spacing:.06em;font-size:12px;white-space:nowrap}
.rc .txt{font-size:11.5px}
.rc table{align-self:start;min-width:0;width:100%;border-collapse:collapse}.rc td{padding:.5mm 1mm;border:0;border-bottom:1px dotted #ccc;color:#111;background:none!important;font-size:10.5px}
.rc td.r{text-align:right;white-space:nowrap}.rc tr.tot td{font-weight:800;border-bottom:0;font-size:11.5px}
.rc .ass{display:flex;justify-content:space-between;align-items:end;gap:8mm}.rc .ass .lin{flex:1;border-top:1px solid #111;text-align:center;padding-top:1mm;font-size:10px}.rc .ass .dt{white-space:nowrap;font-size:10.5px}
@media screen and (max-width:1100px){.rfolha{zoom:.6}}
@media screen and (max-width:560px){.rfolha{zoom:.42}}
@media print{.lado,.noprint,main>.msg{display:none!important}body.dentro{display:block;background:#fff}body.dentro main{padding:0}
  @page{size:A4;margin:0}.rfolhas{display:block;overflow:visible}.rfolha{box-shadow:none;zoom:1!important;break-after:page}.rfolha:last-child{break-after:auto}}
.serv-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(280px,100%),1fr));gap:14px}
.kpis.serv-kpis{grid-template-columns:repeat(auto-fit,minmax(170px,1fr))}@media (max-width:800px){.kpis.serv-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}}
.serv-tp{text-decoration:none;color:inherit}.serv-tp.sel{outline:2px solid var(--brand)}
.tps{margin-top:4px}.tp{display:inline-block;font-size:11px;font-weight:700;padding:2px 7px;border-radius:8px;margin:2px 4px 0 0;background:var(--bg);border:1px solid var(--line);white-space:nowrap}
.tp.auto{border-style:dashed}.tp-c0{background:#dbeafe;color:#1e40af}.tp-c1{background:#ede9fe;color:#5b21b6}.tp-c2{background:#cffafe;color:#155e75}.tp-c3{background:#fce7f3;color:#9d174d}.tp-tocos{background:#dcfce7;color:#166534}.tp-sem{background:#fef3c7;color:#92400e}
td.aud{min-width:150px}td.aud>*{margin-bottom:3px}.chk{display:inline-flex;align-items:center;gap:6px;font:inherit;font-size:12.5px;font-weight:700;padding:6px 12px;border-radius:10px;border:1.5px solid var(--line);background:var(--surface);color:var(--muted);cursor:pointer}
.chk span{display:inline-grid;place-items:center;width:16px;height:16px;border-radius:5px;border:1.5px solid var(--muted);font-size:11px;color:transparent}
.chk.on{background:var(--ok-bg);border-color:var(--ok);color:var(--ok)}.chk.on span{background:var(--ok);border-color:var(--ok);color:#fff}
tr.aud-ok td{background:color-mix(in srgb,var(--ok-bg) 45%,transparent)}tr.aud-sel td{background:color-mix(in srgb,var(--brand) 8%,transparent)}
.serv-eq{display:grid;gap:10px}.serv-eq .quem{font-size:15px}.serv-eq .tot{font-size:26px;font-weight:800}.serv-eq .tot.er{color:var(--er)}.serv-eq .tot.ok{color:var(--ok)}
.al-linha{display:grid;gap:8px}.al-ref{margin:4px 0 0;padding:10px 12px;border-radius:12px;background:color-mix(in srgb,#2563eb 7%,var(--surface));font-size:14px}.al-barra{height:12px;border-radius:6px;background:var(--line);overflow:hidden}.al-barra i{display:block;height:100%;background:linear-gradient(90deg,#2563eb,#0891b2)}
.al-anos tr.al-agora td,.rec tr.al-agora td{background:color-mix(in srgb,#2563eb 8%,var(--surface))}.al-tot td{border-top:2px solid var(--line)}td.ok-t{color:var(--ok)}td.nw{white-space:nowrap}
.serv-cad{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(380px,100%),1fr));gap:14px}
td.ok{color:var(--ok)}a.bt.pri{background:var(--g-btn);color:#fff;border:0}a.bt.cta{background:var(--g-cta);color:#1c1203;border:0}
.o-serv{background:#ffedd5;color:#9a3412}
.aud td.r,.aud th.r{text-align:right}.aud tr.sel td{background:color-mix(in srgb,var(--brand) 7%,var(--surface))}.ok-ck{color:var(--ok);font-weight:800}.aud a.mes{font-weight:800;color:inherit}
.aud td.et{font-size:12.5px;min-width:120px}.aud td.et span{display:block}.aud td.et.sim{color:var(--ok)}.aud td.et.nao span{color:var(--er);font-weight:700}.aud td.et.na{color:var(--muted)}.aud td.et-cpf span{white-space:nowrap}
.aud td.et a{display:inline-block;margin:3px 8px 0 0;font-weight:700;color:var(--brand);text-decoration:none}
.aud-fim{margin-top:12px;display:grid;gap:8px}.aud-fim p{margin:0}.aud-fim .q{color:#b45309}
.rec-form [hidden]{display:none}
.forn-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(300px,100%),1fr));gap:12px}.forn{display:grid;gap:8px;align-content:start}.forn p{margin:0}.forn-nome{font-size:16px}.forn-mail{overflow-wrap:anywhere}
input.val{width:96px;text-align:right}
th.c,td.c{text-align:center}
.dre-t tr.grp td{font-weight:700}.dre-t tr.sub td:first-child{padding-left:28px}.dre-t tr.sub td{color:var(--muted)}.dre-t tr.sub td a{color:var(--ink);text-decoration:none}.dre-t tr.sub td a:hover{text-decoration:underline}
.dre-t tr.tot td{font-weight:800;background:var(--bg)}.dre-t tr.sem-l td{color:var(--er)}.dre-t tr.sem-l a{color:var(--er)}td.r,th.r{text-align:right}
.er-t,.kpis span.er-t{color:var(--er)}.ok-t,.kpis span.ok-t{color:var(--ok);font-weight:700}.kpi.forte span.ok-t,.kpi.forte span.er-t{color:#fff}tr.sug td{background:color-mix(in srgb,#fef3c7 55%,transparent)}tr.aviso td{background:color-mix(in srgb,var(--er-bg) 55%,transparent)}
.dre-ex{display:block;margin-top:2px}tr.dre-eb td{font-weight:700;border-top:2px solid var(--line)}.dre-barra{display:block;height:10px;border-radius:5px;background:var(--line);overflow:hidden}.dre-barra i{display:block;height:100%;background:var(--er)}
.dre-sim{display:grid;gap:2px}.dre-sim .sl{display:grid;grid-template-columns:minmax(160px,2fr) minmax(120px,2fr) 60px minmax(90px,1fr);gap:10px;align-items:center;padding:6px 0;border-bottom:1px solid var(--line)}.dre-sim .sl b{text-align:right;font-variant-numeric:tabular-nums}.dre-sim .sl small{color:var(--muted);text-align:right}
@media (max-width:700px){.dre-sim .sl{grid-template-columns:1fr 60px}.dre-sim .sl input{grid-column:1/-1;grid-row:2}.dre-sim .sl small{display:none}}
.dre-conf .kpis{grid-template-columns:repeat(auto-fit,minmax(220px,1fr))}.dre-conf .kpis b{font-size:22px}.dre-conf .kpis small{display:block;font-size:12.5px;color:var(--muted)}
@media print{.lado,.noprint{display:none!important}}
/* relatório dos testes (Recolhimento) */
.rd-filtro{display:flex;flex-wrap:wrap;gap:8px;align-items:end}.rd-filtro label{display:grid;gap:2px;font-size:12.5px;color:var(--muted)}
.rd-atalhos{display:flex;flex-wrap:wrap;gap:6px;margin:10px 0}.rd-atalhos a{padding:6px 12px;border-radius:999px;border:1px solid var(--line);background:var(--surface);color:var(--ink);text-decoration:none;font-size:13px;font-weight:600}.rd-atalhos a.on{background:#1d4ed8;border-color:#1d4ed8;color:#fff}
.rd-tipos{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:12px}
.rd-tipo h3{margin:0 0 2px;font-size:16px;display:flex;justify-content:space-between;align-items:baseline}.rd-tipo h3 span{font-size:13px;color:var(--muted);font-weight:600}
.rd-barra{display:flex;height:12px;border-radius:6px;overflow:hidden;background:var(--line);margin:10px 0}.rd-barra i{display:block;height:100%}
.rd-ok{background:#16a34a}.rd-def{background:#f59e0b}.rd-des{background:#dc2626}
.rd-leg{display:grid;gap:4px;font-size:13.5px}.rd-leg div{display:flex;justify-content:space-between;gap:8px}.rd-leg b{font-variant-numeric:tabular-nums}
.rd-leg b .small{margin-left:6px;font-weight:600}
.rd-leg i{display:inline-block;width:10px;height:10px;border-radius:3px;margin-right:6px;vertical-align:-1px}
table.rd td.n,table.rd th.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
.kpi b.rd-a{color:#b45309}
</style>
<style>.senha-box{position:relative;display:block}.senha-box input{width:100%;box-sizing:border-box;padding-right:48px}.olho{position:absolute;right:4px;top:50%;transform:translateY(-50%);width:40px;height:40px;border:0!important;background:transparent!important;box-shadow:none!important;color:#475569;display:flex;align-items:center;justify-content:center;border-radius:8px;cursor:pointer;padding:0}.olho:hover{background:#eef2ff}.olho .risco{display:none}.olho[aria-pressed="true"] .risco{display:inline}</style>
<script src="/painel/olho.js?v=6" defer></script>
<script src="/painel/mac-foto.js?v=1" defer></script>
</head>
<body class="<?= $logado ? 'dentro' : 'fora' ?>">
<?php if ($logado):
    $ultimo = db()->query("SELECT MAX(enviado_crm_em) FROM vendas")->fetchColumn(); ?>
<aside class="lado">
  <div class="marca"><img src="/app/logo-96.png" alt="" width="48" height="48"><div><b>Portal Sidnet</b><span>Comercial, financeiro e campo</span></div><a class="sair" href="?sair=1" title="Sair (<?= h($quem) ?>)">Sair</a></div>
  <nav aria-label="Seções"><?= ($pode('dash') ? $aba('dash', 'Dashboard') : '')
    . $grupo('vendas', 'Vendas', [['vendas', 'Vendas', $pode('vendas.lista'), ['vendas', 'excluir']], ['mes', 'Vendas do mês', $pode('vendas.mes')], ['comissoes', 'Comissões', $pode('com.lista')], ['planilha', 'Comissões planilha', $pode('com.planilha')] /* PLANILHA-TEMP */, ['importar', 'Importar vendas', $admin]])
    . $grupo('recolhimento', 'Recolhimento', [['recolhimentos', 'Recolhimentos', $pode('rec.lista')], ['rec_teste', 'Teste de equipamentos', $pode('rec.teste')], ['rec_dash', 'Relatório dos testes', $pode('rec.dash')], ['rec_comissao', 'Comissão', $pode('rec.com')]])
    . $grupo('instalacao', 'Instalação', [['instalacoes', 'Instalações concluídas', $pode('inst.lista')], ['inst_analise', 'Análise da instalação', $pode('inst.analise')], ['inst_rank', 'Melhores técnicos', $pode('inst.rank')], ['inst_comissao', 'Comissões', $pode('inst.com')]])
    . $grupo('oper', 'Operações', [['gerente', 'Índice do gerente', $pode('ger.ver')]])
    . $grupo('rh', 'RH', [['rh_lancar', 'Lançamentos', $pode('rh.lanc')], ['rh_fecha', 'Fechamento do mês', $pode('rh.fecha')], ['rh_func', 'Funcionários', $pode('rh.func')], ['rh_cfg', 'Feriados e valores', $admin]])
    . $grupo('serv', 'Serviços em execução', [['serv', 'Saldos', $pode('serv.saldo'), ['serv', 'serv_extrato']], ['serv_lancar', 'Lançar', $pode('serv.lanc') || $pode('serv.pag')], ['serv_lista', 'Serviços lançados', $pode('serv.saldo')], ['serv_cad', 'Equipes, obras, cabos e preços', $pode('serv.cad')]])
    . ($pode('aluguel.ver') ? $aba('aluguel', 'Controle de aluguel') : '')
    . ($pode('cred.ver') ? $aba('credito', 'Créditos a receber') : '')
    . ($pode('forn.ver') ? $aba('fornecedores', 'Fornecedores') : '')
    . $grupo('dre', 'DRE e despesas', [['dre', 'DRE do mês', $pode('dre.ver')], ['dre_altas', 'Despesas altas', $pode('dre.ver')], ['dre_sim', 'E se...?', $pode('dre.ver')], ['dre_cfg', 'Ligar contas e metas', $pode('dre.cfg')]])
    . $grupo('recibos', 'Recibos', [['recibos', 'Gerar recibos', (bool)array_filter(array_keys(RECIBO_ORIGENS), fn($o) => $pode('recibos.' . $o))], ['auditoria', 'Auditoria', $pode('recibos.audit')]])
    . $grupo('config', 'Configurações', [['config', 'Permissões', $admin], ['gestores', 'Gestores', $pode('cfg.gest')], ['vendedores', 'Usuários', $pode('cfg.users')], ['planos', 'Planos', $pode('cfg.planos')], ['colab', 'Colaboradores do IXC', $pode('cfg.colab')], ['rixc', 'Contas a pagar no IXC', $admin && destino() === 'ixc']]) ?></nav>
  <div class="status"><div><i></i>Servidor no ar</div><span>Último envio ao <?= $DEST ?>: <?= h($ultimo ?: 'nenhum ainda') ?></span><a href="?p=senha">Trocar minha senha</a><a href="?sair=1">Sair (<?= h($quem) ?>)</a></div>
</aside>
<?php endif ?>
<main>
<?php if ($msg && $logado): ?><div class="msg" role="status"><?= h($msg) ?></div><?php endif ?>
<?php if ($novaSenha): ?>
  <div class="card"><b>Acesso de <?= h($novaSenha['quem']) ?></b><br>
    Usuário: <span class="chave"><?= h($novaSenha['usuario']) ?></span> Senha: <span class="chave"><?= h($novaSenha['senha']) ?></span><br>
    <span class="small">Anote e entregue agora: a senha não aparece de novo. Se perder, gere outra.</span></div>
<?php endif ?>

<?php if (!$logado): ?>
  <div class="entra-arte" aria-hidden="true"><div class="fx" aria-hidden="true"><i class="b1"></i><i class="b2"></i><i class="b3"></i></div>
      <div class="lg-wrap"><div class="lg" data-x="Ícone Portal Sidnet: robô da Sidnet ligado a www, navegação, wi-fi, localização, roteador e internet" style="width: 520px; height: 520px; position: relative; background: transparent">
  <div class="lg-ring" style="position: absolute; left: 70px; top: 70px; width: 380px; height: 380px; box-sizing: border-box; border-radius: 50%; border: 3px dashed #c7d2fe; "></div>

  <div class="lg-spoke" style="position: absolute; left: 260px; top: 256px; width: 60px; height: 8px; border-radius: 4px; background: linear-gradient(90deg, rgba(255,255,255,0), #2563eb); transform-origin: 0 4px; transform: rotate(-90deg) translateX(100px)"></div>
  <div class="lg-spoke" style="position: absolute; left: 260px; top: 256px; width: 60px; height: 8px; border-radius: 4px; background: linear-gradient(90deg, rgba(255,255,255,0), #7c3aed); transform-origin: 0 4px; transform: rotate(-30deg) translateX(100px)"></div>
  <div class="lg-spoke" style="position: absolute; left: 260px; top: 256px; width: 60px; height: 8px; border-radius: 4px; background: linear-gradient(90deg, rgba(255,255,255,0), #0891b2); transform-origin: 0 4px; transform: rotate(30deg) translateX(100px)"></div>
  <div class="lg-spoke" style="position: absolute; left: 260px; top: 256px; width: 60px; height: 8px; border-radius: 4px; background: linear-gradient(90deg, rgba(255,255,255,0), #e11d48); transform-origin: 0 4px; transform: rotate(90deg) translateX(100px)"></div>
  <div class="lg-spoke" style="position: absolute; left: 260px; top: 256px; width: 60px; height: 8px; border-radius: 4px; background: linear-gradient(90deg, rgba(255,255,255,0), #d97706); transform-origin: 0 4px; transform: rotate(150deg) translateX(100px)"></div>
  <div class="lg-spoke" style="position: absolute; left: 260px; top: 256px; width: 60px; height: 8px; border-radius: 4px; background: linear-gradient(90deg, rgba(255,255,255,0), #059669); transform-origin: 0 4px; transform: rotate(210deg) translateX(100px)"></div>

  <div class="lg-glow" style="position: absolute; left: 132px; top: 132px; width: 256px; height: 256px; border-radius: 50%; background: radial-gradient(circle,#22d3ee99,#22d3ee00 70%)"></div>
  <div style="position: absolute; left: 152px; top: 152px; width: 216px; height: 216px; box-sizing: border-box; border-radius: 50%; padding: 10px; background: transparent; --cg: conic-gradient(from 0deg, #2563eb, #7c3aed, #e11d48, #d97706, #059669, #0891b2, #2563eb); box-shadow: 0 16px 40px rgba(37,99,235,0.35); overflow:hidden" class="lg-core"><div class="lg-conic"></div>
    <div style="position:relative; width: 196px; height: 196px; border-radius: 50%; background: #ffffff; overflow: hidden; display: flex; align-items: center; justify-content: center">
      <img src="/app/robo.jpg" alt="" style="width: 196px; height: 196px; object-fit: cover; object-position: 50% 30%; mix-blend-mode: multiply; filter: contrast(1.08) brightness(1.04)">
    </div>
  </div>

  <div class="lg-sat" style="--d:0.35s; position: absolute; left: 218px; top: 26px; width: 84px; height: 84px; border-radius: 26px; background: linear-gradient(145deg, #3b82f6, #1d4ed8); box-shadow: 0 10px 24px rgba(37,99,235,0.45); color: #ffffff; display: flex; align-items: center; justify-content: center; font: 900 22px/1 'Arial Black', Arial, sans-serif; letter-spacing: -0.03em; ">www</div>

  <div class="lg-sat" style="--d:0.7s; position: absolute; left: 384px; top: 122px; width: 84px; height: 84px; border-radius: 26px; background: linear-gradient(145deg, #8b5cf6, #6d28d9); box-shadow: 0 10px 24px rgba(124,58,237,0.45); display: flex; align-items: center; justify-content: center; ">
    <svg width="42" height="42" viewBox="0 0 24 24" fill="#ffffff" aria-hidden="true"><path d="M20.5 3.5 3.8 10.3c-.8.3-.7 1.4.1 1.6l6.6 1.6 1.6 6.6c.2.8 1.3.9 1.6.1z"/></svg>
  </div>

  <div class="lg-sat" style="--d:1.0499999999999998s; position: absolute; left: 384px; top: 314px; width: 84px; height: 84px; border-radius: 26px; background: linear-gradient(145deg, #22d3ee, #0e7490); box-shadow: 0 10px 24px rgba(8,145,178,0.45); display: flex; align-items: center; justify-content: center; ">
    <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="#ffffff" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><path d="M2.5 9a14 14 0 0 1 19 0"/><path d="M5.8 12.6a9 9 0 0 1 12.4 0"/><path d="M9.1 16.1a4.2 4.2 0 0 1 5.8 0"/><circle cx="12" cy="19.6" r="1.3" fill="#ffffff" stroke="none"/></svg>
  </div>

  <div class="lg-sat" style="--d:1.4s; position: absolute; left: 218px; top: 410px; width: 84px; height: 84px; border-radius: 26px; background: linear-gradient(145deg, #fb7185, #be123c); box-shadow: 0 10px 24px rgba(225,29,72,0.45); display: flex; align-items: center; justify-content: center; ">
    <svg width="42" height="42" viewBox="0 0 24 24" fill="#ffffff" aria-hidden="true"><path d="M12 2a7 7 0 0 0-7 7c0 5.2 7 13 7 13s7-7.8 7-13a7 7 0 0 0-7-7zm0 9.6A2.6 2.6 0 1 1 12 6.4a2.6 2.6 0 0 1 0 5.2z"/></svg>
  </div>

  <div class="lg-sat" style="--d:1.75s; position: absolute; left: 52px; top: 314px; width: 84px; height: 84px; border-radius: 26px; background: linear-gradient(145deg, #fbbf24, #b45309); box-shadow: 0 10px 24px rgba(217,119,6,0.45); display: flex; align-items: center; justify-content: center; ">
    <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="#ffffff" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 13V5M17 13V5"/><rect x="2.5" y="13" width="19" height="7" rx="2"/><circle cx="7" cy="16.5" r="1" fill="#ffffff" stroke="none"/><circle cx="10.5" cy="16.5" r="1" fill="#ffffff" stroke="none"/><path d="M15 16.5h3.5"/></svg>
  </div>

  <div class="lg-sat" style="--d:2.0999999999999996s; position: absolute; left: 52px; top: 122px; width: 84px; height: 84px; border-radius: 26px; background: linear-gradient(145deg, #34d399, #047857); box-shadow: 0 10px 24px rgba(5,150,105,0.45); display: flex; align-items: center; justify-content: center; ">
    <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="#ffffff" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9.5"/><path d="M2.5 12h19"/><path d="M12 2.5c2.6 2.6 3.9 5.8 3.9 9.5s-1.3 6.9-3.9 9.5c-2.6-2.6-3.9-5.8-3.9-9.5S9.4 5.1 12 2.5z"/></svg>
  </div>
</div></div></div>
  <form method="post" class="login entrada">
    <?= csrf_campo() ?>
    <span class="sobre">Portal Sidnet</span>
    <h1>Entrar no portal</h1>
    <p class="small">Entre com seu usuário e senha do painel.</p>
    <?php if ($msg): ?><div class="msg" role="status"><?= h($msg) ?></div><?php endif ?>
    <label for="usuario">Usuário</label><input id="usuario" name="usuario" autocomplete="username" autocapitalize="none" autofocus required>
    <label for="senha">Senha</label><input id="senha" type="password" name="senha" autocomplete="current-password" required>
    <button class="pri" name="entrar" value="1">Entrar</button>
  </form>

<?php elseif ($p === 'excluir'):
    $q = db()->prepare('SELECT v.*, d.nome AS vendedor FROM vendas v JOIN vendedores d ON d.id = v.vendedor_id WHERE v.id = ?');
    $q->execute([(int)($_GET['id'] ?? 0)]);
    $v = $q->fetch(); ?>
  <?php if (!$v): ?><div class="msg">Essa venda não existe mais.</div><p><a href="?p=vendas">Voltar às vendas</a></p>
  <?php else: [$rot] = $v['status'] === 'crm' && registro_so_comercial($v['crm_id']) ? ['Registrado'] : ($SITUACAO[$v['status']] ?? [$v['status']]); ?>
  <form method="post" action="?p=vendas" class="card" style="max-width:560px;display:grid;gap:10px">
    <?= csrf_campo() ?><input type="hidden" name="acao" value="excluir"><input type="hidden" name="id" value="<?= (int)$v['id'] ?>">
    <h2>Excluir a venda #<?= (int)$v['id'] ?>?</h2>
    <p style="margin:0"><b><?= h($v['nome']) ?></b> · <?= h($NOMES[$v['tipo']] ?? $v['tipo']) ?> · vendedor <?= h($v['vendedor']) ?> · recebida em <?= h($v['recebido_em']) ?> · <?= h($rot) ?> <?= h($v['crm_id']) ?></p>
    <p class="small" style="margin:0">Ela some do painel e o celular do vendedor passa a mostrar "Excluída pelo gestor". Não dá para desfazer.
      <?php if ($v['status'] === 'crm' && !registro_so_comercial($v['crm_id'])): ?><br><b>Ela já entrou no <?= $DEST ?> (<?= h($v['crm_id']) ?>).</b> Excluir aqui não apaga lá: apague no <?= $DEST ?> também, se for o caso.<?php endif ?></p>
    <div class="row"><button class="del pri">Excluir venda</button><a href="?p=vendas">Cancelar</a></div>
  </form>
  <?php endif ?>

<?php elseif ($p === 'mes'):
    $mesAtualM = date('Y-m');
    $mesM = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['mes'] ?? '')) ? (string)$_GET['mes'] : $mesAtualM;
    $precosM = comissoes_precos_planos();
    $qM = db()->prepare("SELECT v.id, v.tipo, v.nome, v.dados, v.status, v.crm_id, v.recebido_em, d.nome AS vendedor, c.valor_plano
        FROM vendas v JOIN vendedores d ON d.id = v.vendedor_id LEFT JOIN comissoes c ON c.venda_id = v.id
        WHERE v.status <> 'descartada' AND v.tipo IN ('venda','upgrade','segundo') AND strftime('%Y-%m', v.recebido_em, 'localtime') = ?
        ORDER BY d.nome, v.recebido_em");
    $qM->execute([$mesM]);
    $porV = [];
    $totM = ['venda' => 0, 'upgrade' => 0, 'segundo' => 0, 'n' => 0, 'ixc' => 0, 'pend' => 0, 'inst' => 0.0, 'rot' => 0.0, 'plano' => 0.0];
    foreach ($qM as $r) {
        $dd = json_decode((string)$r['dados'], true) ?: [];
        $vp = (string)($r['valor_plano'] ?? '');
        if ($vp === '') $vp = $r['tipo'] === 'upgrade' ? dinheiro((string)($dd['valNovo'] ?? '')) : (string)($precosM[up(sem_acento((string)($dd['plano'] ?? '')))] ?? '');
        $r['plano'] = $r['tipo'] === 'upgrade' ? up((string)($dd['velNova'] ?? '')) : up((string)($dd['plano'] ?? ''));
        $r['vp'] = (float)($vp ?: 0);
        $r['inst'] = (float)(dinheiro((string)($dd['valInst'] ?? '')) ?: 0);
        $r['rot'] = (float)(dinheiro((string)($dd['valRot'] ?? '')) ?: 0);
        $r['cidade'] = up((string)($dd['cidade'] ?? ''));
        $g = &$porV[$r['vendedor']];
        $g ??= ['venda' => 0, 'upgrade' => 0, 'segundo' => 0, 'n' => 0, 'ixc' => 0, 'pend' => 0, 'inst' => 0.0, 'rot' => 0.0, 'plano' => 0.0, 'linhas' => []];
        foreach ([&$g, &$totM] as &$t) {
            $t[$r['tipo']]++; $t['n']++;
            $r['status'] === 'crm' ? $t['ixc']++ : $t['pend']++;
            $t['inst'] += $r['inst']; $t['rot'] += $r['rot']; $t['plano'] += $r['vp'];
        }
        unset($t);
        $g['linhas'][] = $r;
        unset($g);
    }
    uasort($porV, fn($a, $b) => $b['n'] <=> $a['n']);
    $maxM = max([1, ...array_values(array_map(fn($g) => $g['n'], $porV))]);
    $R = fn(float $v) => 'R$ ' . brl(number_format($v, 2, '.', ''));
?>
  <div class="card"><form method="get" class="row"><input type="hidden" name="p" value="mes">
      <h2 style="margin:0">Vendas do mês por vendedor</h2>
      <select name="mes" aria-label="Mês" data-auto><?php for ($i = -1; $i <= 12; $i++): $om = mes_soma($mesAtualM, -$i); ?><option value="<?= $om ?>" <?= $om === $mesM ? 'selected' : '' ?>><?= h(mes_nome($om)) ?></option><?php endfor ?></select>
      <button>Ver</button></form>
    <p class="small" style="margin:8px 0 0">Tudo o que os vendedores cadastraram no mês (vendas novas, upgrades e 2º ponto), mais vendidos primeiro. Clique no vendedor para ver os clientes.</p>
  </div>
  <div class="kpis">
    <div><b><?= $totM['n'] ?></b><span>cadastros em <?= h(mes_nome($mesM)) ?></span></div>
    <div><b><?= $totM['venda'] ?> · <?= $totM['upgrade'] ?> · <?= $totM['segundo'] ?></b><span>vendas novas · upgrades · 2º ponto</span></div>
    <div class="ok"><b><?= $totM['ixc'] ?></b><span>concluídos (no <?= $DEST ?> ou registrados)<?= $totM['pend'] ? ' · ' . $totM['pend'] . ' pendentes' : '' ?></span></div>
    <div><b><?= $R($totM['plano']) ?></b><span>em mensalidades vendidas</span></div>
  </div>
  <div class="card mes">
    <div class="mes-l mes-h"><span>Vendedor</span><span>Vendas novas</span><span>Upgrades</span><span>2º ponto</span><span>Total</span><span>Concluídos</span><span>Mensalidades</span><span>Instalação</span><span>Roteador</span></div>
    <?php foreach ($porV as $nomeV => $g): ?>
    <details class="mes-v"><summary class="mes-l">
        <span class="quem"><b><?= h($nomeV) ?></b><span class="barra-m"><i style="width:<?= round($g['n'] / $maxM * 100) ?>%"></i></span></span>
        <span data-r="Vendas novas"><?= $g['venda'] ?></span><span data-r="Upgrades"><?= $g['upgrade'] ?></span><span data-r="2º ponto"><?= $g['segundo'] ?></span><span data-r="Total"><b><?= $g['n'] ?></b></span>
        <span data-r="Concluídos"><?= $g['ixc'] ?><?= $g['pend'] ? ' <small>(' . $g['pend'] . ' pend.)</small>' : '' ?></span>
        <span data-r="Mensalidades"><?= $R($g['plano']) ?></span><span data-r="Instalação"><?= $R($g['inst']) ?></span><span data-r="Roteador"><?= $R($g['rot']) ?></span></summary>
      <div class="tw"><table class="det"><tr><th>Dia</th><th>Cliente</th><th>Cidade</th><th>Tipo</th><th>Plano</th><th>Mensalidade</th><th>Situação</th></tr>
      <?php foreach ($g['linhas'] as $l): $sit = $l['status'] === 'crm' && registro_so_comercial($l['crm_id']) ? ['Registrado', 'ok'] : ($SITUACAO[$l['status']] ?? [$l['status'], 'mu']); ?>
        <tr><td><?= h(date('d/m', strtotime($l['recebido_em']))) ?></td><td><?= h($l['nome']) ?></td><td class="small"><?= h($l['cidade']) ?></td>
          <td><span class="tp tp-<?= h($l['tipo']) ?>"><?= h(COMISSAO_TIPOS[$l['tipo']] ?? $l['tipo']) ?></span></td>
          <td class="small"><?= h($l['plano']) ?></td><td class="n"><?= $l['vp'] ? $R($l['vp']) : '—' ?></td>
          <td><span class="pill <?= $sit[1] ?>"><?= h($sit[0]) ?></span></td></tr>
      <?php endforeach ?></table></div></details>
    <?php endforeach ?>
    <?php if ($porV): ?><div class="mes-l mes-t"><span>Total</span><span data-r="Vendas novas"><?= $totM['venda'] ?></span><span data-r="Upgrades"><?= $totM['upgrade'] ?></span><span data-r="2º ponto"><?= $totM['segundo'] ?></span><span data-r="Total"><?= $totM['n'] ?></span><span data-r="Concluídos"><?= $totM['ixc'] ?></span><span data-r="Mensalidades"><?= $R($totM['plano']) ?></span><span data-r="Instalação"><?= $R($totM['inst']) ?></span><span data-r="Roteador"><?= $R($totM['rot']) ?></span></div>
    <?php else: ?><p class="small">Nenhum cadastro em <?= h(mes_nome($mesM)) ?>.</p><?php endif ?>
  </div>
<?php elseif ($p === 'dash'):
    // ---- dashboard comercial: ranking, mês a mês e metas ----
    $mesHoje = date('Y-m');
    // dá para abrir o mês que vem, para deixar as metas prontas antes do dia 1
    $mesD = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['mes'] ?? '')) && (string)$_GET['mes'] <= mes_soma($mesHoje, 1) ? (string)$_GET['mes'] : $mesHoje;
    $futuro = $mesD > $mesHoje;
    $antD = mes_soma($mesD, -1);
    $corrente = $mesD === $mesHoje;
    $diasMes = (int)date('t', strtotime($mesD . '-01'));
    $diaHoje = (int)date('j');
    $esperado = $corrente ? $diaHoje / $diasMes : ($futuro ? 0.0 : 1.0);         // quanto do mês já passou
    $mesesG = array_map(fn($i) => mes_soma($mesD, $i), range(-5, 0)); // 6 meses do gráfico
    $num = dash_numeros($mesesG[0], $mesD);
    // mês corrente: compara com o mesmo período do mês anterior (dia 1 até hoje)
    $numAnt = $corrente ? dash_numeros($antD, $antD, $diaHoje) : $num;
    $metasD = dash_metas($mesD);
    $metasG = dash_metas_periodo($mesesG[0], $mesD);
    $vz = ['nova' => 0, 'seg' => 0, 'v' => 0, 'u' => 0, 'r' => 0.0];
    $de = fn(array $n, int $vid, string $m) => $n[$vid][$m] ?? $vz;
    // vendedores: ativos, mais quem teve movimento no período ou tem meta no mês
    // o supervisor não entra como vendedor: a meta e o resultado dele são a soma dos outros
    $vendD = [];
    $supNome = '';
    $supId = 0;
    foreach (db()->query('SELECT id, nome, ativo, supervisor FROM vendedores ORDER BY nome') as $vd) {
        $vid = (int)$vd['id'];
        if ($vd['supervisor']) { if (!$supId) { $supNome = (string)$vd['nome']; $supId = $vid; } continue; }
        if ($vd['ativo'] || isset($num[$vid]) || isset($metasD[$vid])) $vendD[$vid] = $vd['nome'];
    }
    $metaSup = $supId ? ($metasD[$supId] ?? null) : null; // meta própria do supervisor (vazia = soma dos vendedores)
    $metasD = array_intersect_key($metasD, $vendD);
    $pctMetas = metas_valem($mesD); // a partir de jan/2027 a meta define o percentual da comissão
    $rotEquipe = $supNome !== '' ? h($supNome) . ' <span class="small">supervisor · soma da equipe</span>' : 'EQUIPE';
    $CORES = ['#2563eb', '#db2777', '#059669', '#d97706', '#7c3aed', '#0891b2', '#dc2626', '#65a30d', '#c026d3', '#475569'];
    $corV = [];
    $iC = 0;
    foreach ($vendD as $vid => $_) $corV[$vid] = $CORES[$iC++ % count($CORES)];
    $tot = function (array $n, string $m) use ($vendD, $de, $vz) {
        $t = $vz;
        foreach ($vendD as $vid => $_) foreach ($de($n, $vid, $m) as $k => $x) $t[$k] += $x;
        return $t;
    };
    $tA = $tot($num, $mesD);
    $tB = $tot($numAnt, $antD);
    $metaTV = $metaSup['v'] ?? null ?: array_sum(array_map(fn($m) => (int)$m['v'], $metasD));
    $metaTU = $metaSup['u'] ?? null ?: array_sum(array_map(fn($m) => (int)$m['u'], $metasD));
    $proj = $corrente ? (int)round($tA['v'] / max(1, $diaHoje) * $diasMes) : $tA['v'];
    $cmpTxt = $corrente ? "vs. dia 1 a $diaHoje de " . mes_nome($antD) : 'vs. ' . mes_nome($antD);
    $R = fn(float $v) => 'R$ ' . brl(number_format($v, 2, '.', ''));
    $g = in_array($_GET['g'] ?? '', ['v', 'u', 't'], true) ? (string)$_GET['g'] : 'v';
    $gv = isset($vendD[(int)($_GET['gv'] ?? 0)]) ? (int)$_GET['gv'] : 0;
    $lnkD = fn(array $mais) => '?' . h(http_build_query(array_merge(['p' => 'dash', 'mes' => $mesD, 'g' => $g, 'gv' => $gv ?: null], $mais)));
    $ranking = function (string $campo) use ($vendD, $num, $numAnt, $de, $mesD, $antD, $metasD) {
        $l = [];
        foreach ($vendD as $vid => $nome) {
            $a = $de($num, $vid, $mesD);
            $b = $de($numAnt, $vid, $antD);
            if ($a[$campo] || $b[$campo]) $l[] = ['id' => $vid, 'nome' => $nome, 'a' => $a, 'b' => $b[$campo], 'meta' => $metasD[$vid][$campo] ?? null];
        }
        usort($l, fn($x, $y) => [$y['a'][$campo], $x['nome']] <=> [$x['a'][$campo], $y['nome']]);
        return $l;
    };
?>
  <div class="topo">
    <div><h1>Dashboard comercial</h1><p class="small"><?= h(mes_nome($mesD)) ?><?= $corrente ? ", dia $diaHoje de $diasMes" : ($futuro ? ', ainda não começou' : ', mês fechado') ?>. Vendas = venda nova + 2º ponto; upgrades contam à parte.</p></div>
    <form method="get" class="row"><input type="hidden" name="p" value="dash"><input type="hidden" name="g" value="<?= h($g) ?>"><?php if ($gv): ?><input type="hidden" name="gv" value="<?= $gv ?>"><?php endif ?>
      <select name="mes" aria-label="Mês" data-auto><?php for ($i = -1; $i <= 12; $i++): $om = mes_soma($mesHoje, -$i); ?><option value="<?= $om ?>" <?= $om === $mesD ? 'selected' : '' ?>><?= h(mes_nome($om)) ?><?= $i === 0 ? ' (até hoje)' : ($i < 0 ? ' (próximo, para as metas)' : '') ?></option><?php endfor ?></select>
      <noscript><button>Ver</button></noscript></form>
  </div>

  <section class="dh-kpis" aria-label="Resumo do mês">
    <div class="kpi forte"><span>Vendas no mês</span><b><?= $tA['v'] ?></b><small><?= dash_delta($tA['v'], $tB['v']) ?> <?= h($cmpTxt) ?></small></div>
    <div class="kpi"><span>Upgrades no mês</span><b style="color:#6d28d9"><?= $tA['u'] ?></b><small><?= dash_delta($tA['u'], $tB['u']) ?> <span class="small"><?= h($cmpTxt) ?></span></small></div>
    <div class="kpi"><span>Mensalidades novas</span><b class="dh-r"><?= $R($tA['r']) ?></b><small><?= dash_delta($tA['r'], $tB['r']) ?> <span class="small"><?= h($cmpTxt) ?></span></small></div>
    <div class="kpi"><span><?= $supNome !== '' ? 'Meta do supervisor ' . h($supNome) : 'Meta da equipe' ?> (vendas)</span><b class="<?= $metaTV && $tA['v'] >= $metaTV * $esperado ? 'ok' : 'q' ?>"><?= $metaTV ? round($tA['v'] / $metaTV * 100) . '%' : '—' ?></b><small class="small"><?= $metaTV ? $tA['v'] . ' de ' . $metaTV : 'sem meta' ?> · upgrades <?= $metaTU ? $tA['u'] . ' de ' . $metaTU : 'sem meta' ?></small></div>
    <?php if ($corrente): ?><div class="kpi"><span>Projeção do mês</span><b><?= $proj ?></b><small class="small">vendas no ritmo atual<?= $metaTV ? ($proj >= $metaTV ? ', bate a meta de ' : ', abaixo da meta de ') . $metaTV : '' ?></small></div><?php endif ?>
  </section>

  <div class="dh-2">
  <?php foreach (['v' => ['Quem mais vendeu', 'vendas novas + 2º ponto'], 'u' => ['Quem mais fez upgrade', 'upgrades cadastrados no app']] as $campo => [$tit, $sub]): $lista = $ranking($campo); $mx = max([1, ...array_map(fn($x) => $x['a'][$campo], $lista)]); ?>
    <section class="card dh-card"><h2><?= $tit ?> <small><?= $sub ?></small></h2>
      <div class="dh-rank">
      <?php foreach ($lista as $i => $x): $det = $campo === 'v' ? $x['a']['nova'] . ' novas · ' . $x['a']['seg'] . ' 2º ponto' : ''; ?>
        <div class="dh-rk"><div class="pos"><?= $i + 1 ?>º</div>
          <div><div class="nm"><?= h($x['nome']) ?> <small><?= h(implode(' · ', array_filter([$det, $x['meta'] ? 'meta ' . $x['meta'] : '']))) ?></small></div>
            <div class="dh-bar <?= $campo ?>"><i style="width:<?= round($x['a'][$campo] / $mx * 100) ?>%"></i></div></div>
          <div class="num"><b><?= $x['a'][$campo] ?></b><?= dash_delta($x['a'][$campo], $x['b']) ?></div></div>
      <?php endforeach ?>
      <?php if (!$lista): ?><p class="small">Nada em <?= h(mes_nome($mesD)) ?>.</p><?php endif ?>
      </div></section>
  <?php endforeach ?>
  </div>

  <?php // ---- gráfico mês a mês (SVG feito aqui, o painel não roda script dentro da página) ----
    $val = fn(array $o) => $g === 't' ? $o['v'] + $o['u'] : $o[$g];
    $metaDe = function (int $vid, string $m) use ($metasG, $g) {
        $mt = $metasG[$m][$vid] ?? null;
        if (!$mt) return 0;
        return $g === 't' ? (int)$mt['v'] + (int)$mt['u'] : (int)$mt[$g];
    };
    $series = $gv ? [$gv => $vendD[$gv]] : array_filter($vendD, fn($vid) => array_sum(array_map(fn($m) => $val($de($num, $vid, $m)), $mesesG)) > 0, ARRAY_FILTER_USE_KEY);
    $mx = 0;
    foreach ($series as $vid => $_) foreach ($mesesG as $m) $mx = max($mx, $val($de($num, $vid, $m)), $gv ? $metaDe($vid, $m) : 0);
    $mx = (int)ceil($mx * 1.08);
    $mx = $mx > 20 ? (int)ceil($mx / 20) * 20 : max(4, (int)ceil($mx / 4) * 4);
    [$W, $H, $L, $Rm, $T, $B] = [900, 300, 44, 16, 16, 34];
    $x = fn(int $i) => $L + ($W - $L - $Rm) * ($i + .5) / count($mesesG);
    $y = fn(float $v) => $T + ($H - $T - $B) * (1 - $v / $mx);
    $svg = '';
    for ($k = 0; $k <= 4; $k++) { $yy = round($y($mx * $k / 4), 1); $svg .= "<line x1=\"$L\" x2=\"" . ($W - $Rm) . "\" y1=\"$yy\" y2=\"$yy\" stroke=\"var(--line)\"/><text x=\"" . ($L - 8) . '" y="' . ($yy + 4) . '" text-anchor="end">' . round($mx * $k / 4) . '</text>'; }
    foreach ($mesesG as $i => $m) $svg .= '<text x="' . round($x($i), 1) . '" y="' . ($H - 10) . '" text-anchor="middle"' . ($m === $mesD ? ' class="on"' : '') . '>' . h(substr(MESES_PT[(int)substr($m, 5)], 0, 3) . '/' . substr($m, 2, 2)) . ($m === $mesHoje ? '*' : '') . '</text>';
    if ($gv) {
        foreach ($mesesG as $i => $m) {
            $v = $val($de($num, $gv, $m)); $xx = round($x($i), 1); $yv = round($y($v), 1); $mv = $metaDe($gv, $m);
            $svg .= '<rect x="' . ($xx - 22) . "\" y=\"$yv\" width=\"44\" height=\"" . round($y(0) - $y($v), 1) . '" rx="6" fill="' . $corV[$gv] . '"' . ($m === $mesD ? '' : ' opacity=".7"') . '><title>' . h(mes_nome($m)) . ": $v</title></rect>";
            $svg .= "<text x=\"$xx\" y=\"" . ($yv - 6) . "\" text-anchor=\"middle\" class=\"on\">$v</text>";
            if ($mv) { $ym = round($y($mv), 1); $svg .= '<line x1="' . ($xx - 32) . "\" x2=\"" . ($xx + 32) . "\" y1=\"$ym\" y2=\"$ym\" stroke=\"var(--ink)\" stroke-width=\"2.5\" stroke-dasharray=\"5 4\"><title>meta $mv</title></line>"; }
        }
    } else {
        $nS = max(1, count($series));
        $bw = min(26, ($W - $L - $Rm) / count($mesesG) / ($nS + 1));
        foreach ($mesesG as $i => $m) { $j = 0; foreach ($series as $vid => $nome) {
            $v = $val($de($num, $vid, $m)); $xx = round($x($i) - $bw * $nS / 2 + $j++ * $bw, 1);
            $svg .= '<rect x="' . ($xx + 1) . '" y="' . round($y($v), 1) . '" width="' . round($bw - 2, 1) . '" height="' . round($y(0) - $y($v), 1) . '" rx="3" fill="' . $corV[$vid] . '"' . ($m === $mesD ? '' : ' opacity=".75"') . '><title>' . h($nome . ' · ' . mes_nome($m) . ": $v") . '</title></rect>';
        } }
    }
  ?>
  <section class="card dh-card">
    <h2>Mês a mês
      <span class="row">
        <span class="dh-seg"><?php foreach (['v' => 'Vendas', 'u' => 'Upgrades', 't' => 'Total'] as $k => $tx): ?><a href="<?= $lnkD(['g' => $k]) ?>"<?= $g === $k ? ' aria-current="true"' : '' ?>><?= $tx ?></a><?php endforeach ?></span>
        <form method="get" class="in"><input type="hidden" name="p" value="dash"><input type="hidden" name="mes" value="<?= h($mesD) ?>"><input type="hidden" name="g" value="<?= h($g) ?>">
          <select name="gv" aria-label="Vendedor" data-auto><option value="">Equipe toda (por vendedor)</option><?php foreach ($vendD as $vid => $nome): ?><option value="<?= $vid ?>" <?= $gv === $vid ? 'selected' : '' ?>><?= h($nome) ?></option><?php endforeach ?></select>
          <noscript><button>Ver</button></noscript></form>
      </span>
    </h2>
    <?php if ($series): ?>
    <svg class="dh-chart" viewBox="0 0 <?= $W ?> <?= $H ?>" role="img" aria-label="Gráfico mês a mês"><?= $svg ?></svg>
    <div class="dh-leg"><?php foreach ($series as $vid => $nome): ?><span><i style="background:<?= $corV[$vid] ?>"></i><?= h($nome) ?></span><?php endforeach ?>
      <?php if ($gv): ?><span><i style="background:none;border-top:2.5px dashed var(--ink);height:0;border-radius:0"></i>meta</span><?php endif ?>
      <span class="small"><?= in_array($mesHoje, $mesesG, true) ? '* mês em andamento · ' : '' ?>passe o mouse nas barras para ver o número</span></div>
    <?php else: ?><p class="small">Sem cadastros de <?= h(mes_nome($mesesG[0])) ?> a <?= h(mes_nome($mesD)) ?>.</p><?php endif ?>
  </section>

  <?php $ate = $corrente ? " 1-$diaHoje" : ''; $mc = fn(string $m) => substr(MESES_PT[(int)substr($m, 5)], 0, 3) . '/' . substr($m, 2, 2); ?>
  <section class="card dh-card">
    <h2>Comparativo com o mês anterior <small><?= h(mes_nome($mesD) . ' x ' . mes_nome($antD)) ?><?= $corrente ? " (mesmo período: dia 1 ao $diaHoje dos dois meses)" : '' ?></small></h2>
    <div class="tw"><table>
      <tr><th>Vendedor</th><th>Vendas <?= h($mc($antD) . $ate) ?></th><th>Vendas <?= h($mc($mesD) . $ate) ?></th><th>Variação</th><th>Upgrades <?= h($mc($antD) . $ate) ?></th><th>Upgrades <?= h($mc($mesD) . $ate) ?></th><th>Variação</th><th>Mensalidades <?= h($mc($mesD)) ?></th></tr>
      <?php foreach ($vendD as $vid => $nome): $a = $de($num, $vid, $mesD); $b = $de($numAnt, $vid, $antD); if (!$a['v'] && !$a['u'] && !$b['v'] && !$b['u']) continue; ?>
      <tr><td><b><?= h($nome) ?></b></td><td class="n"><?= $b['v'] ?></td><td class="n"><b><?= $a['v'] ?></b></td><td class="dlt"><?= dash_delta($a['v'], $b['v']) ?></td>
        <td class="n"><?= $b['u'] ?></td><td class="n"><b><?= $a['u'] ?></b></td><td class="dlt"><?= dash_delta($a['u'], $b['u']) ?></td><td class="n"><?= $R($a['r']) ?></td></tr>
      <?php endforeach ?>
      <tr class="soma"><td><?= $rotEquipe ?></td><td class="n"><?= $tB['v'] ?></td><td class="n"><?= $tA['v'] ?></td><td class="dlt"><?= dash_delta($tA['v'], $tB['v']) ?></td>
        <td class="n"><?= $tB['u'] ?></td><td class="n"><?= $tA['u'] ?></td><td class="dlt"><?= dash_delta($tA['u'], $tB['u']) ?></td><td class="n"><?= $R($tA['r']) ?></td></tr>
    </table></div>
  </section>

  <section class="card dh-card dh-metas" id="metas">
    <h2>Metas de <?= h(mes_nome($mesD)) ?>
      <?php if ($admin): ?><form method="post" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="metas_copiar"><input type="hidden" name="mes" value="<?= h($mesD) ?>"><button>Copiar metas de <?= h(mes_nome($antD)) ?></button></form><?php endif ?>
    </h2>
    <p class="small" style="margin:0 0 8px"><?= $admin ? 'Digite a meta de cada vendedor e clique em Salvar. Campo vazio = sem meta.' : 'As metas são definidas pelo gestor admin.' ?> A barra mostra quanto já foi feito<?= $corrente ? '; o tracinho preto marca onde ele deveria estar hoje, pelo dia do mês' : '' ?>.</p>
    <?php if ($pctMetas): ?><p class="small dh-regra">O mês vai do dia 1 ao último dia. <b>Bateu a meta</b>: ganha o primeiro percentual; <b>não bateu</b>: o segundo. Vendas e 2º ponto: % do valor do plano, só quando o cliente paga. Upgrades: % do valor que subiu no plano. O supervisor ganha sobre a soma das vendas e upgrades da equipe toda. Linha em <span class="dh-chip q">regra padrão</span> ainda não foi salva: já vale assim, e você pode mudar e salvar.</p><?php endif ?>
    <?php if ($admin): ?><form method="post"><?= csrf_campo() ?><input type="hidden" name="acao" value="metas_salvar"><?php endif ?><input type="hidden" name="mes" value="<?= h($mesD) ?>">
    <div class="tw"><table>
      <tr><th>Vendedor</th><th>Meta vendas</th><th>Vendas feitas</th><th>Progresso vendas</th><?php if ($pctMetas): ?><th>Comissão vendas<br><span class="small">bateu · não bateu</span></th><?php endif ?><th>Meta upgrades</th><th>Upgrades feitos</th><th>Progresso upgrades</th><?php if ($pctMetas): ?><th>Comissão upgrades<br><span class="small">bateu · não bateu</span></th><?php endif ?><th>Situação</th></tr>
      <?php $situacao = function (array $a, ?int $mv, ?int $mu) use ($admin, $esperado, $corrente, $diasMes, $diaHoje): string {
          if (!$mv && !$mu) return '<span class="dh-chip q">' . ($admin ? 'definir meta' : 'sem meta') . '</span>';
          if ($esperado <= 0) return '<span class="dh-chip q">começa dia 1</span>';
          $ok = (!$mv || $a['v'] >= $mv * $esperado) && (!$mu || $a['u'] >= $mu * $esperado);
          if (!$corrente) return $ok ? '<span class="dh-chip ok">bateu a meta</span>' : '<span class="dh-chip er">não bateu</span>';
          if ($ok) return '<span class="dh-chip ok">no ritmo</span>';
          $falta = implode(' e ', array_filter([$mv && $a['v'] < $mv ? ($mv - $a['v']) . ' vendas' : '', $mu && $a['u'] < $mu ? ($mu - $a['u']) . ' upgrades' : '']));
          return '<span class="dh-chip er">abaixo do ritmo</span><div class="small">faltam ' . h($falta) . ' em ' . ($diasMes - $diaHoje) . ' dias</div>';
      };
      $fmtP = fn($p) => $p === null ? '' : rtrim(rtrim(number_format((float)$p, 2, ',', ''), '0'), ',');
      // campos de meta (número) e percentuais (bateu · não bateu) de um vendedor
      $cMeta = fn(int $vid, string $k, ?int $v, string $nome) => $admin
          ? '<input type="number" min="0" inputmode="numeric" name="meta[' . $vid . '][' . $k . ']" value="' . ($v ?? '') . '" aria-label="Meta de ' . ($k === 'v' ? 'vendas' : 'upgrades') . ' de ' . h($nome) . '">'
          : '<b>' . ($v ?? '—') . '</b>';
      $cPct = function (int $vid, string $k, ?array $m, string $nome) use ($admin, $fmtP): string {
          $ok = $m['p' . $k . '_ok'] ?? null; $nao = $m['p' . $k . '_nao'] ?? null;
          if (!$admin) return '<b>' . h(pct_txt($ok)) . '</b> · ' . h(pct_txt($nao));
          $tp = $k === 'v' ? 'vendas' : 'upgrades';
          return '<span class="dh-pct"><input name="meta[' . $vid . '][p' . $k . '_ok]" value="' . h($fmtP($ok)) . '" inputmode="decimal" aria-label="% das ' . $tp . ' de ' . h($nome) . ' se bater a meta">%'
              . ' · <input name="meta[' . $vid . '][p' . $k . '_nao]" value="' . h($fmtP($nao)) . '" inputmode="decimal" aria-label="% das ' . $tp . ' de ' . h($nome) . ' se não bater">%</span>';
      };
      foreach ($vendD as $vid => $nome): $a = $de($num, $vid, $mesD); $m = $metasD[$vid] ?? null; $mv = $m['v'] ?? null; $mu = $m['u'] ?? null; $sit = $situacao($a, $mv, $mu); ?>
      <tr><td><b><?= h($nome) ?></b><?= $pctMetas && !empty($m['auto']) ? '<br><span class="dh-chip q">regra padrão</span>' : '' ?></td>
        <td><?= $cMeta($vid, 'v', $mv, $nome) ?></td>
        <td class="n"><b><?= $a['v'] ?></b></td><td><?= dash_barra($a['v'], $mv, $esperado) ?></td>
        <?php if ($pctMetas): ?><td><?= $cPct($vid, 'v', $m, $nome) ?></td><?php endif ?>
        <td><?= $cMeta($vid, 'u', $mu, $nome) ?></td>
        <td class="n"><b><?= $a['u'] ?></b></td><td><?= dash_barra($a['u'], $mu, $esperado) ?></td>
        <?php if ($pctMetas): ?><td><?= $cPct($vid, 'u', $m, $nome) ?></td><?php endif ?>
        <td><?= $sit ?></td></tr>
      <?php endforeach ?>
      <tr class="soma"><td><?= $rotEquipe ?><?= $pctMetas && !empty($metaSup['auto']) ? '<br><span class="dh-chip q">regra padrão</span>' : '' ?></td>
        <td class="n"><?= $supId && $pctMetas ? $cMeta($supId, 'v', $metaSup['v'] ?? null, $supNome) : ($metaTV ?: '—') ?></td><td class="n"><?= $tA['v'] ?></td><td><?= dash_barra($tA['v'], $metaTV ?: null, $esperado) ?></td>
        <?php if ($pctMetas): ?><td><?= $supId ? $cPct($supId, 'v', $metaSup, $supNome) : '' ?></td><?php endif ?>
        <td class="n"><?= $supId && $pctMetas ? $cMeta($supId, 'u', $metaSup['u'] ?? null, $supNome) : ($metaTU ?: '—') ?></td><td class="n"><?= $tA['u'] ?></td><td><?= dash_barra($tA['u'], $metaTU ?: null, $esperado) ?></td>
        <?php if ($pctMetas): ?><td><?= $supId ? $cPct($supId, 'u', $metaSup, $supNome) : '' ?></td><?php endif ?>
        <td><?= $supNome !== '' && ($metaTV || $metaTU) ? $situacao($tA, $metaTV ?: null, $metaTU ?: null) : '' ?></td></tr>
    </table></div>
    <?php if ($pctMetas && $supId && !$metaSup): ?><p class="small">Sem meta própria do supervisor: a meta dele é a soma das metas dos vendedores, e ele fica sem comissão automática.</p><?php endif ?>
    <?php if ($admin): ?><div class="row" style="justify-content:flex-end;margin-top:10px"><button class="pri">Salvar metas</button></div>
    </form><?php endif ?>
  </section>
<?php elseif ($p === 'vendedores'): ?>
  <form method="post" class="card row">
    <?= csrf_campo() ?><input type="hidden" name="acao" value="vend_novo">
    <label for="nome">Novo vendedor</label><input id="nome" name="nome" placeholder="NOME COMPLETO" required>
    <label for="nusu">Usuário</label><input id="nusu" name="usuario" placeholder="ex.: hellen" autocapitalize="none" size="12" required pattern="[a-z0-9._-]{3,40}">
    <label for="crmv">Vendedor no <?= $DEST ?></label>
    <?php if ($crmVend): ?><select id="crmv" name="crm_vendedor_id"><option value="">escolha</option><?php foreach ($crmVend as $v => $t): ?><option value="<?= h((string)$v) ?>"><?= h($t) ?></option><?php endforeach ?></select>
    <?php else: ?><input id="crmv" name="crm_vendedor_id" placeholder="id no <?= $DEST ?>" size="8"><?php endif ?>
    <?php if (destino() === 'ixc'): ?><label for="ncol">Responsável no IXC</label><?= $selCol('', 'ncol') ?><?php endif ?>
    <button class="pri">Criar e gerar senha</button>
  </form>
  <form method="post" class="row"><?= csrf_campo() ?><input type="hidden" name="acao" value="crm_vendedores">
    <button>Carregar vendedores do <?= $DEST ?></button><span class="small">Só lê a lista de vendedores<?= destino() === 'ixc' ? ' e colaboradores' : '' ?>. Não grava nada no <?= $DEST ?>.</span></form>
  <?php if (destino() === 'ixc'): ?><p class="small">"Vendedor no IXC" vai no contrato. "Responsável no IXC" é o colaborador que aparece como responsável no lead, no prospect e na negociação das vendas que ele cadastra.</p><?php endif ?>
  <div class="card tw"><table>
    <tr><th>Vendedor</th><th>Usuário e senha</th><th>No <?= $DEST ?><?= destino() === 'ixc' ? ' (vendedor · responsável)' : '' ?></th><th>Acesso</th><th>Último uso</th><th></th></tr>
    <?php foreach (db()->query('SELECT * FROM vendedores ORDER BY ativo DESC, nome') as $v): ?>
    <tr><td><?= h($v['nome']) ?></td>
      <td><form method="post" class="row"><?= csrf_campo() ?><input type="hidden" name="acao" value="vend_senha"><input type="hidden" name="id" value="<?= (int)$v['id'] ?>">
        <input name="usuario" value="<?= h($v['usuario'] ?? '') ?>" placeholder="usuário" size="10" autocapitalize="none" required aria-label="Usuário de <?= h($v['nome']) ?>">
        <button><?= ($v['usuario'] ?? '') === '' ? 'Criar acesso' : 'Gerar senha nova' ?></button></form>
        <?php if (($v['usuario'] ?? '') === ''): ?><span class="small">Ainda usa a chave antiga. Crie usuário e senha.</span><?php endif ?></td>
      <td><form method="post" class="row"><?= csrf_campo() ?><input type="hidden" name="acao" value="vend_crm"><input type="hidden" name="id" value="<?= (int)$v['id'] ?>">
        <?php if ($crmVend): ?><select name="crm_vendedor_id" aria-label="Vendedor no <?= $DEST ?>"><option value="">não ligado</option><?php foreach ($crmVend as $cv => $t): ?><option value="<?= h((string)$cv) ?>" <?= (string)$cv === (string)$v[$colV] ? 'selected' : '' ?>><?= h($t) ?></option><?php endforeach ?></select>
        <?php else: ?><input name="crm_vendedor_id" value="<?= h($v[$colV]) ?>" size="8" aria-label="id no <?= $DEST ?>"><?php endif ?>
        <?php if (destino() === 'ixc'): ?><?= $selCol((string)($v['ixc_colaborador_id'] ?? '')) ?><?php endif ?>
        <button>Salvar</button></form></td>
      <td><?= $v['ativo'] ? '<span class="pill ok">Ativo</span>' : '<span class="pill er">Bloqueado</span>' ?></td>
      <td class="n"><?= h($v['ultimo_uso'] ?? '—') ?></td>
      <td><form method="post" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="vend_ativo"><input type="hidden" name="id" value="<?= (int)$v['id'] ?>"><button class="<?= $v['ativo'] ? 'del' : '' ?>"><?= $v['ativo'] ? 'Bloquear' : 'Liberar' ?></button></form></td></tr>
    <?php endforeach ?>
  </table></div>
  <p class="small">Senha gerada aqui é provisória e aparece uma vez só: no primeiro login o vendedor é obrigado a criar a dele. Gerar senha nova tira o vendedor de todos os celulares em que ele estava logado.</p>

<?php elseif ($p === 'planos'):
    $planos = db()->query('SELECT * FROM planos ORDER BY ordem, nome')->fetchAll();
    $ativos = count(array_filter($planos, fn($x) => $x['ativo']));
    $jaTem = array_column($planos, 'nome'); ?>
  <div class="card"><h2>Planos do app</h2>
    <p class="small">Estes planos aparecem na lista "Plano selecionado" de todos os vendedores, no celular e na versão web. O app busca a lista ao entrar e sempre que abre com internet.
    <?= $ativos ? '' : '<br><b>Nenhum plano ativo ainda:</b> enquanto a lista estiver vazia, cada celular continua usando a lista que tem em Ajustes.' ?>
    <?php if (destino() === 'ixc'): ?><br>O nome precisa ser igual ao do plano de venda no IXC, senão a negociação entra sem plano.<?php endif ?></p></div>
  <div class="card tw"><table>
    <tr><th>Ordem</th><th>Plano</th><th>Valor mensal (R$)</th><?= destino() === 'ixc' ? '<th>No IXC</th>' : '' ?><th>No app</th><th></th></tr>
    <?php foreach ($planos as $n => $pl): $fid = 'pl' . (int)$pl['id']; ?>
    <tr>
      <td class="n"><form method="post" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="plano_mover"><input type="hidden" name="id" value="<?= (int)$pl['id'] ?>">
        <button name="dir" value="cima" aria-label="Subir" <?= $n === 0 ? 'disabled' : '' ?>>↑</button><button name="dir" value="baixo" aria-label="Descer" <?= $n === count($planos) - 1 ? 'disabled' : '' ?>>↓</button></form></td>
      <td><form method="post" id="<?= $fid ?>"><?= csrf_campo() ?><input type="hidden" name="acao" value="plano_salvar"><input type="hidden" name="id" value="<?= (int)$pl['id'] ?>"></form>
        <input form="<?= $fid ?>" name="nome" value="<?= h($pl['nome']) ?>" aria-label="Nome do plano" size="22" style="width:100%;min-width:290px" list="ixcpl" required></td>
      <td><input form="<?= $fid ?>" name="valor" value="<?= $pl['valor'] !== '' ? h(number_format((float)$pl['valor'], 2, ',', '')) : '' ?>" aria-label="Valor mensal" size="7" style="width:90px" inputmode="decimal" placeholder="0,00"></td>
      <?php if (destino() === 'ixc'): ?><td><?= !$ixcPlanos ? '<span class="small">carregue do IXC</span>' : (isset($ixcPlanos[$pl['nome']]) ? '<span class="pill ok">Achado #' . h($ixcPlanos[$pl['nome']]['id']) . '</span>' : '<span class="pill er">Nome não existe</span>') ?></td><?php endif ?>
      <td><?= $pl['ativo'] ? '<span class="pill ok">Aparece</span>' : '<span class="pill mu">Escondido</span>' ?></td>
      <td><div class="acoes"><button form="<?= $fid ?>">Salvar</button>
        <form method="post" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="plano_ativo"><input type="hidden" name="id" value="<?= (int)$pl['id'] ?>"><button><?= $pl['ativo'] ? 'Esconder' : 'Mostrar' ?></button></form>
        <form method="post" class="in" onsubmit="return confirm('Excluir o plano <?= h(addslashes($pl['nome'])) ?>?')"><?= csrf_campo() ?><input type="hidden" name="acao" value="plano_excluir"><input type="hidden" name="id" value="<?= (int)$pl['id'] ?>"><button class="del">Excluir</button></form></div></td>
    </tr>
    <?php endforeach ?>
    <?php if (!$planos): ?><tr><td colspan="6" class="small">Nenhum plano cadastrado.</td></tr><?php endif ?>
  </table></div>
  <form method="post" class="card row"><?= csrf_campo() ?><input type="hidden" name="acao" value="plano_novo">
    <label for="pnome">Novo plano</label><input id="pnome" name="nome" placeholder="NOME IGUAL AO DO IXC" size="34" list="ixcpl" required>
    <label for="pval">Valor mensal</label><input id="pval" name="valor" size="8" inputmode="decimal" placeholder="<?= $ixcPlanos ? 'do IXC' : '0,00' ?>">
    <button class="pri">Adicionar</button></form>
  <?php if (destino() === 'ixc'): ?>
  <form method="post" class="row"><?= csrf_campo() ?><input type="hidden" name="acao" value="planos_ixc">
    <button>Carregar planos de venda do IXC</button><span class="small">Só lê os planos de venda ativos. Não grava nada no IXC.</span></form>
  <?php if ($ixcPlanos): ?>
  <div class="card tw"><h2>Planos de venda ativos no IXC</h2><table>
    <tr><th>ID</th><th>Plano de venda</th><th>Valor</th><th></th></tr>
    <?php foreach ($ixcPlanos as $ip): ?>
    <tr><td class="n"><?= h($ip['id']) ?></td><td><?= h($ip['nome']) ?></td><td class="n"><?= $ip['valor'] !== '' ? 'R$ ' . h(number_format((float)$ip['valor'], 2, ',', '.')) : '—' ?></td>
      <td><?php if (in_array($ip['nome'], $jaTem, true)): ?><span class="small">já está no app</span><?php else: ?><form method="post" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="plano_novo"><input type="hidden" name="nome" value="<?= h($ip['nome']) ?>"><button>Pôr no app</button></form><?php endif ?></td></tr>
    <?php endforeach ?>
  </table></div>
  <?php endif ?>
  <?php endif ?>
  <datalist id="ixcpl"><?php foreach ($ixcPlanos as $ip): ?><option value="<?= h($ip['nome']) ?>"><?php endforeach ?></datalist>

<?php elseif ($p === 'trocar'): ?>
  <form method="post" class="card login"><?= csrf_campo() ?><input type="hidden" name="acao" value="minha_senha">
    <h2>Crie a sua senha</h2>
    <p class="small">Você entrou com uma senha provisória. Para continuar, crie uma senha só sua.</p>
    <label for="atual">Senha provisória</label><input id="atual" name="atual" type="password" autocomplete="current-password" required>
    <label for="nova">Senha nova (8+ caracteres, letras e números)</label><input id="nova" name="nova" type="password" autocomplete="new-password" minlength="8" required>
    <label for="nova2">Repita a senha nova</label><input id="nova2" name="nova2" type="password" autocomplete="new-password" minlength="8" required>
    <button class="pri">Criar senha e entrar</button></form>

<?php elseif ($p === 'comissoes'):
    $meses = comissoes_meses();
    $mesAtual = date('Y-m');
    $mes = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['mes'] ?? '')) ? $_GET['mes'] : (array_key_first($meses) ?? $mesAtual);
    if (!isset($meses[$mes])) $meses[$mes] = ['n' => 0, 'abertas' => 0, 'dup' => 0];
    krsort($meses);
    $filtro = ['vend' => (int)($_GET['vend'] ?? 0), 'tipo' => (string)($_GET['tipo'] ?? ''), 'pagou' => (string)($_GET['pagou'] ?? ''), 'paga' => (string)($_GET['paga'] ?? '')];
    // todas as vendas do mês (com os outros filtros), separadas por vendedor para conferir um de cada vez
    $todas = comissoes_do_mes($mes, ['vend' => 0] + $filtro);
    $porVend = comissoes_por_vendedor($todas);
    $linhas = $filtro['vend'] ? array_values(array_filter($todas, fn($l) => (int)$l['vendedor_id'] === $filtro['vend'])) : $todas;
    $tot = comissoes_totais($linhas);
    $ids = array_keys($porVend);
    $pos = $filtro['vend'] ? array_search($filtro['vend'], $ids, true) : false;
    $antes = $pos !== false && $pos > 0 ? $ids[$pos - 1] : null;
    $depois = $pos !== false && $pos < count($ids) - 1 ? $ids[$pos + 1] : null;
    $grupos = [];
    foreach ($linhas as $l) $grupos[(int)$l['vendedor_id']][] = $l;
    $opMeses = [];
    for ($m = $mes; $m <= mes_soma($mesAtual, 1); $m = mes_soma($m, 1)) $opMeses[] = $m;
    $pagoMes = (string)($_GET['pago'] ?? $mesAtual);
    if (!preg_match('/^\d{4}-\d{2}$/', $pagoMes)) $pagoMes = $mesAtual;
    $pagas = comissoes_pagas_em($pagoMes);
    $vendList = db()->query('SELECT id, nome FROM vendedores ORDER BY nome')->fetchAll();
    $vendNome = '';
    foreach ($vendList as $vd) if ((int)$vd['id'] === $filtro['vend']) $vendNome = $vd['nome'];
    $qs = fn(array $mais) => '?' . http_build_query(array_merge(['p' => 'comissoes', 'mes' => $mes], array_filter($filtro), $mais)); ?>
  <div class="card"><h2>Comissões</h2>
    <p class="small"><b>Automático do IXC</b> (a cada 30 minutos): ID do cliente, valor do plano (pelo plano de venda no IXC), vencimento do primeiro boleto depois da venda e "Cliente pagou" (Sim quando o boleto é recebido, Não quando vence em aberto). Instalação e roteador vêm do que o vendedor preencheu no app. No upgrade, o valor do plano é o novo valor informado pelo vendedor.<br>Cada comissão fica no mês da venda e é paga uma vez só. Quando o cliente pagar, marque "Cliente pagou: Sim"; quando você pagar o vendedor, escolha o mês em "Comissão paga em". O que ficar sem pagar continua aqui no mês da venda: volte nele para conferir.</p>
    <form method="get" class="row filtros"><input type="hidden" name="p" value="comissoes">
      <label for="cmes">Vendas de</label>
      <select id="cmes" name="mes"><?php foreach ($meses as $m => $i): ?><option value="<?= h($m) ?>" <?= $m === $mes ? 'selected' : '' ?>><?= h(mes_nome($m)) ?> · <?= $i['abertas'] ? $i['abertas'] . ' em aberto' : 'tudo pago' ?><?= !empty($i['dup']) ? ' · ' . $i['dup'] . ' possível duplicada' . ($i['dup'] > 1 ? 's' : '') : '' ?></option><?php endforeach ?></select>
      <select name="vend" aria-label="Vendedor"><option value="">Todos os vendedores</option><?php foreach ($vendList as $vd): ?><option value="<?= (int)$vd['id'] ?>" <?= $filtro['vend'] === (int)$vd['id'] ? 'selected' : '' ?>><?= h($vd['nome']) ?></option><?php endforeach ?></select>
      <select name="tipo" aria-label="Tipo"><option value="">Todos os tipos</option><?php foreach (COMISSAO_TIPOS as $k => $t): ?><option value="<?= $k ?>" <?= $filtro['tipo'] === $k ? 'selected' : '' ?>><?= $t ?></option><?php endforeach ?></select>
      <select name="pagou" aria-label="Cliente pagou"><option value="">Cliente pagou: todos</option><option value="S" <?= $filtro['pagou'] === 'S' ? 'selected' : '' ?>>Cliente pagou</option><option value="N" <?= $filtro['pagou'] === 'N' ? 'selected' : '' ?>>Cliente não pagou</option><option value="V" <?= $filtro['pagou'] === 'V' ? 'selected' : '' ?>>A vencer</option></select>
      <select name="paga" aria-label="Comissão paga"><option value="">Comissão: todas</option><option value="nao" <?= $filtro['paga'] === 'nao' ? 'selected' : '' ?>>Ainda não paga</option><option value="sim" <?= $filtro['paga'] === 'sim' ? 'selected' : '' ?>>Já paga</option></select>
      <button class="pri">Filtrar</button></form>
    <?php if (destino() === 'ixc'): ?><form method="post" class="row" style="margin-top:8px"><?= csrf_campo() ?><input type="hidden" name="acao" value="comissoes_ixc"><button>Atualizar do IXC agora</button><span class="small">Só lê o IXC.</span></form><?php endif ?>
  </div>
  <div class="card tw vds"><h2>Por vendedor <span class="small">· clique para conferir um de cada vez</span></h2>
    <table>
      <tr><th>Vendedor</th><th class="n">Vendas</th><th class="n">Upgrades</th><th class="n">2º ponto</th><th class="n">Comissão total</th><th class="n">Já paga</th><th class="n">A pagar</th><th class="n">Esperando o cliente</th><th>Situação</th></tr>
      <?php foreach ($porVend as $vid => $pv): $t = $pv['tot']; ?>
      <tr class="<?= $vid === $filtro['vend'] ? 'sel' : '' ?>">
        <td><a href="<?= h($qs(['vend' => $vid])) ?>"><b><?= h($pv['nome']) ?></b></a></td>
        <?php foreach (['venda', 'upgrade', 'segundo'] as $tp): ?><td class="n"><?= $pv['tipos'][$tp] ?? 0 ?></td><?php endforeach ?>
        <td class="n"><b>R$ <?= brl(number_format($t['total'], 2, '.', '')) ?></b></td>
        <td class="n">R$ <?= brl(number_format($t['paga'], 2, '.', '')) ?></td>
        <td class="n">R$ <?= brl(number_format($t['apagar'], 2, '.', '')) ?></td>
        <td class="n">R$ <?= brl(number_format($t['espera'], 2, '.', '')) ?></td>
        <td class="small"><?= $t['abertas'] ? $t['abertas'] . ' em aberto' : 'tudo pago' ?><?= $t['semvalor'] ? ' · ' . $t['semvalor'] . ' sem valor' : '' ?><?= $t['dup'] ? ' · <b style="color:#6d28d9">' . $t['dup'] . ' possível duplicada' . ($t['dup'] > 1 ? 's' : '') . '</b>' : '' ?></td>
      </tr>
      <?php endforeach ?>
      <?php if (!$porVend): ?><tr><td colspan="9" class="small">Nenhuma venda nesse mês com esses filtros.</td></tr><?php endif ?>
    </table></div>
  <?php if (metas_valem($mes)): $mcM = metas_comissao_mes($mes); $Rm = fn(float $v) => 'R$ ' . brl(number_format($v, 2, '.', '')); ?>
  <div class="card tw"><h2>Metas de <?= h(mes_nome($mes)) ?> <span class="small">· definem o percentual da comissão<?= $admin ? ' · <a href="?p=dash&amp;mes=' . h($mes) . '#metas">mudar metas e percentuais</a>' : '' ?></span></h2>
    <p class="small">Bateu a meta de vendas: ganha o % maior sobre o valor do plano de cada venda e 2º ponto com o cliente pagando; não bateu: o menor. Upgrade: % do valor que subiu no plano. O valor da comissão de cada venda vem calculado; se você digitar outro, vale o digitado. <?= META_CONTA_SO_PAGAS ? 'Para a meta, só contam as vendas em que o cliente já pagou.' : 'Para a meta, contam todas as vendas do mês (dia 1 ao último dia).' ?></p>
    <table>
      <tr><th>Vendedor</th><th class="n">Vendas</th><th>Meta</th><th>% vendas</th><th class="n">Upgrades</th><th>Meta</th><th>% upgrades</th></tr>
      <?php foreach ($mcM['vend'] as $vid => $x): $m = $x['meta']; ?>
      <tr<?= $x['sup'] ? ' class="soma"' : '' ?>><td><b><?= h($x['nome']) ?></b><?= $x['sup'] ? ' <span class="small">supervisor · equipe toda</span>' : '' ?><?= !empty($m['auto']) ? ' <span class="small">(regra padrão)</span>' : '' ?></td>
        <td class="n"><?= $x['feito_v'] ?></td><td><?= isset($m['v']) && $m['v'] ? $m['v'] . ' ' . ($x['bateu_v'] ? '<span class="pill ok">bateu</span>' : '<span class="pill q">faltam ' . ($m['v'] - $x['feito_v']) . '</span>') : '<span class="small">sem meta</span>' ?></td>
        <td><b><?= h(pct_txt($x['pct_v'])) ?></b></td>
        <td class="n"><?= $x['feito_u'] ?></td><td><?= isset($m['u']) && $m['u'] ? $m['u'] . ' ' . ($x['bateu_u'] ? '<span class="pill ok">bateu</span>' : '<span class="pill q">faltam ' . ($m['u'] - $x['feito_u']) . '</span>') : '<span class="small">sem meta</span>' ?></td>
        <td><b><?= h(pct_txt($x['pct_u'])) ?></b><?= $x['pct_u'] !== null ? ' <span class="small">do que subiu</span>' : '' ?></td></tr>
      <?php endforeach ?>
    </table>
    <?php if ($mcM['sup']): $opSup = []; for ($mm = $mes; $mm <= mes_soma($mesAtual, 1); $mm = mes_soma($mm, 1)) $opSup[] = $mm; ?>
    <form method="post" style="margin-top:12px"><?= csrf_campo() ?><input type="hidden" name="acao" value="comsup_salvar"><input type="hidden" name="mes" value="<?= h($mes) ?>">
      <h3 style="margin:0 0 6px">Comissão do supervisor</h3>
      <table>
        <tr><th>Supervisor</th><th class="n">Vendas da equipe pagas</th><th class="n">Upgrades pagos (o que subiu)</th><th class="n">Calculado</th><th>Comissão</th><th class="n">Esperando o cliente</th><th>Paga em</th></tr>
        <?php foreach ($mcM['sup'] as $sid => $sp): $x = $mcM['vend'][$sid]; ?>
        <tr class="<?= $sp['pago_em'] !== '' ? 'paga' : '' ?>"><td><b><?= h($x['nome']) ?></b></td>
          <td class="n"><?= $Rm($sp['base_v_pago']) ?> <span class="small">× <?= h(pct_txt($x['pct_v'])) ?></span></td>
          <td class="n"><?= $Rm($sp['base_u_pago']) ?> <span class="small">× <?= h(pct_txt($x['pct_u'])) ?></span></td>
          <td class="n"><?= $Rm($sp['calc']) ?></td>
          <td><span class="rs"><input name="sup[<?= $sid ?>][valor]" value="<?= h(brl(number_format($sp['valor'], 2, '.', ''))) ?>" size="7" inputmode="decimal" class="forte" aria-label="Comissão do supervisor"></span><?= $sp['manual'] !== '' && $sp['pago_em'] === '' ? '<br><span class="small">digitado</span>' : '' ?></td>
          <td class="n"><?= $Rm($sp['espera']) ?></td>
          <td><select name="sup[<?= $sid ?>][pago_em]" aria-label="Comissão do supervisor paga em"><option value="">Não paga</option><?php foreach ($opSup as $om): ?><option value="<?= $om ?>" <?= $sp['pago_em'] === $om ? 'selected' : '' ?>><?= h(mes_nome($om)) ?></option><?php endforeach ?></select></td></tr>
        <?php endforeach ?>
      </table>
      <p class="small">Só entra o que o cliente já pagou; o resto aparece em "esperando o cliente" e entra sozinho quando o IXC mostrar o pagamento. Depois de marcar como paga, o valor fica fixo.</p>
      <div class="row" style="justify-content:flex-end"><button class="pri">Salvar comissão do supervisor</button></div>
    </form>
    <?php endif ?>
  </div>
  <?php endif ?>
  <?php if ($filtro['vend']): ?>
  <div class="card navv">
    <a class="bt" href="<?= h($qs(['vend' => null])) ?>">Todos os vendedores</a>
    <div class="quem"><span class="small">Conferindo<?= $pos !== false ? ' · ' . ($pos + 1) . ' de ' . count($ids) : '' ?></span><b><?= h($vendNome ?: 'Vendedor') ?></b></div>
    <span class="setas"><?php if ($antes): ?><a class="bt" href="<?= h($qs(['vend' => $antes])) ?>">← <?= h($porVend[$antes]['nome']) ?></a><?php endif ?><?php if ($depois): ?><a class="bt pri" href="<?= h($qs(['vend' => $depois])) ?>"><?= h($porVend[$depois]['nome']) ?> →</a><?php endif ?></span>
  </div>
  <?php endif ?>
  <div class="kpis">
    <div><b><?= $tot['n'] ?></b><span>vendas em <?= h(mes_nome($mes)) ?><?= $filtro['vend'] ? ' · ' . h($vendNome) : '' ?></span></div>
    <div class="ok"><b>R$ <?= brl(number_format($tot['paga'], 2, '.', '')) ?></b><span>comissão já paga</span></div>
    <div class="q"><b>R$ <?= brl(number_format($tot['apagar'], 2, '.', '')) ?></b><span>a pagar (cliente já pagou)</span></div>
    <div><b>R$ <?= brl(number_format($tot['espera'], 2, '.', '')) ?></b><span>esperando o cliente<?= $tot['semvalor'] ? ' · ' . $tot['semvalor'] . ' sem valor' : '' ?></span></div>
  </div>
  <form method="post" class="card tw com"><?= csrf_campo() ?><input type="hidden" name="acao" value="comissoes_salvar">
    <div class="legenda"><span class="small">Cores (quando vale mais de uma, ganha a primeira):</span><?php foreach (COMISSAO_SITUACOES as $sk => $st): ?><span class="lg <?= $sk ?>"><?= h($st) ?></span><?php endforeach ?><span class="lg">Branco: boleto a vencer</span></div>
    <table>
      <tr><th>ID cliente IXC</th><th>Cliente</th><th>Tipo</th><th>Plano</th><th>Valor do plano</th><th>Vencimento do boleto</th><th>Instalação</th><th>Roteador</th><th>Comissão</th><th>Cliente pagou?</th><th>Comissão paga em</th></tr>
      <?php foreach ($grupos as $vid => $doVend): $gt = comissoes_totais($doVend); ?>
      <tr class="vend-h"><td colspan="11"><b><?= h($doVend[0]['vendedor']) ?></b>
        <span><?= $gt['n'] ?> venda<?= $gt['n'] === 1 ? '' : 's' ?> · comissão R$ <?= brl(number_format($gt['total'], 2, '.', '')) ?> · paga R$ <?= brl(number_format($gt['paga'], 2, '.', '')) ?> · a pagar R$ <?= brl(number_format($gt['apagar'], 2, '.', '')) ?> · esperando R$ <?= brl(number_format($gt['espera'], 2, '.', '')) ?></span>
        <?php if (!$filtro['vend']): ?><a href="<?= h($qs(['vend' => $vid])) ?>">Conferir só este vendedor</a><?php endif ?></td></tr>
      <?php foreach ($doVend as $l): $k = 'c[' . (int)$l['id'] . ']'; $cls = $l['situacao']; ?>
      <tr class="<?= $cls ?>"<?= $cls !== '' ? ' title="' . h(COMISSAO_SITUACOES[$cls]) . '"' : '' ?>>
        <td><input name="<?= $k ?>[ixc_cliente]" value="<?= h($l['ixc_cliente']) ?>" size="7" inputmode="numeric" aria-label="ID do cliente no IXC"></td>
        <td><b><?= h($l['nome']) ?></b><br><span class="small">venda <?= h(date('d/m', strtotime($l['recebido_em']))) ?> · <?= h($l['cpf']) ?></span>
          <?php if ($l['dup']): ?><span class="dup small">Mesmo cliente em: <?= h(implode(' · ', $l['dup'])) ?><br><label><input type="checkbox" name="<?= $k ?>[dup_ok]" value="1" <?= $l['dup_ok'] ? 'checked' : '' ?>> Conferido: não é duplicada</label></span><?php endif ?></td>
        <td><span class="tp tp-<?= h($l['tipo']) ?>"><?= h(COMISSAO_TIPOS[$l['tipo']] ?? $l['tipo']) ?></span></td>
        <td class="small"><?= h($l['plano']) ?></td>
        <td><span class="rs"><input name="<?= $k ?>[valor_plano]" value="<?= h(brl($l['valor_plano'])) ?>" size="6" inputmode="decimal" placeholder="0,00" aria-label="Valor mensal do plano"></span></td>
        <td><input type="date" name="<?= $k ?>[vencimento]" value="<?= h($l['vencimento']) ?>" aria-label="Vencimento do boleto"><?= $l['vencimento'] === '' && $l['venc_previsto'] !== '' ? '<br><span class="small prev" title="O IXC ainda não tem o boleto. A data real entra sozinha quando ele for gerado.">previsto ' . h(date('d/m/Y', strtotime($l['venc_previsto']))) . '</span>' : ($l['dia_venc'] !== '' && $l['vencimento'] === '' ? '<br><span class="small">dia ' . h($l['dia_venc']) . '</span>' : '') ?></td>
        <td><span class="rs"><input name="<?= $k ?>[instalacao]" value="<?= h(brl($l['instalacao'])) ?>" size="6" inputmode="decimal" placeholder="0,00" aria-label="Valor da instalação"></span></td>
        <td><span class="rs"><input name="<?= $k ?>[roteador]" value="<?= h(brl($l['roteador'])) ?>" size="6" inputmode="decimal" placeholder="0,00" aria-label="Valor do roteador"></span></td>
        <td><span class="rs"><input name="<?= $k ?>[valor]" value="<?= h(brl($l['valor'])) ?>" size="6" inputmode="decimal" placeholder="0,00" aria-label="Valor da comissão" class="forte"></span><?php if ($l['valor_auto'] !== ''): ?><input type="hidden" name="<?= $k ?>[valor_auto]" value="<?= h($l['valor_auto']) ?>"><?php endif ?>
          <?php if ($l['pct'] !== null): ?><br><span class="small" title="<?= $l['auto'] ? 'Calculado pela meta do mês. Muda sozinho se a meta mudar, até ser paga.' : 'Valor digitado. Pela meta seria R$ ' . h(brl($l['valor_auto'])) ?>"><?= h(pct_txt($l['pct'])) ?><?= $l['tipo'] === 'upgrade' ? ' do que subiu' : '' ?><?= $l['auto'] ? ' · meta' : ' · digitado' ?></span><?php endif ?></td>
        <?php $cpEm = preg_match('/^\d{4}-\d{2}-\d{2}$/', $l['cliente_pagou_em']) ? $l['cliente_pagou_em'] : ''; ?>
        <td><select name="<?= $k ?>[cliente_pagou]" aria-label="Cliente pagou"><option value="">A vencer</option><option value="S" <?= $l['cliente_pagou'] === 'S' ? 'selected' : '' ?>>Sim</option><option value="N" <?= $l['cliente_pagou'] === 'N' ? 'selected' : '' ?>>Não</option></select>
          <label class="sub">pagou em <input type="date" class="pg-em" name="<?= $k ?>[cliente_pagou_em]" value="<?= h($cpEm) ?>" <?= $l['cliente_pagou'] === 'S' ? '' : 'disabled' ?> title="Dia em que o cliente pagou (vem do IXC). Pagou 2 meses depois da venda: azul; 3 meses ou mais: cinza." aria-label="Dia em que o cliente pagou"></label></td>
        <td><select name="<?= $k ?>[pago_em]" aria-label="Comissão paga em"><option value="">Não paga</option><?php foreach ($opMeses as $om): ?><option value="<?= $om ?>" <?= $l['pago_em'] === $om ? 'selected' : '' ?>><?= h(mes_nome($om)) ?></option><?php endforeach ?></select>
          <input type="hidden" name="<?= $k ?>[obs]" value="<?= h($l['obs']) ?>"></td>
      </tr>
      <?php endforeach ?>
      <?php endforeach ?>
      <?php if (!$linhas): ?><tr><td colspan="11" class="small">Nenhuma venda nesse mês com esses filtros.</td></tr><?php endif ?>
    </table>
    <?php if ($linhas): ?><div class="salvar"><span class="small">Mudou alguma coisa? Salve antes de trocar de mês ou de vendedor.</span><button class="pri">Salvar comissões</button></div><?php endif ?>
  </form>
  <script src="/painel/comissoes.js?v=1" defer></script>
  <div class="card tw"><form method="get" class="row"><input type="hidden" name="p" value="comissoes"><input type="hidden" name="mes" value="<?= h($mes) ?>">
      <h2 style="margin:0">Pago aos vendedores em</h2>
      <select name="pago" aria-label="Mês do pagamento"><?php for ($i = -1; $i <= 12; $i++): $om = mes_soma($mesAtual, -$i); ?><option value="<?= $om ?>" <?= $om === $pagoMes ? 'selected' : '' ?>><?= h(mes_nome($om)) ?></option><?php endfor ?></select>
      <button>Ver</button></form>
    <table>
      <tr><th>Vendedor</th><th>Vendas</th><th>Upgrades</th><th>2º ponto</th><th>Total</th><th>Inclui vendas de outros meses</th></tr>
      <?php $g = ['venda' => 0, 'upgrade' => 0, 'segundo' => 0, 'total' => 0]; foreach ($pagas as $nome => $pg): foreach (['venda', 'upgrade', 'segundo'] as $t) $g[$t] += $pg['tipos'][$t] ?? 0; $g['total'] += $pg['total']; ?>
      <tr><td><?= h($nome) ?></td>
        <?php foreach (['venda', 'upgrade', 'segundo'] as $t): ?><td class="n">R$ <?= brl(number_format($pg['tipos'][$t] ?? 0, 2, '.', '')) ?></td><?php endforeach ?>
        <td class="n"><b>R$ <?= brl(number_format($pg['total'], 2, '.', '')) ?></b></td>
        <td class="small"><?= h(implode(', ', array_unique($pg['atrasadas'] ?? [])) ?: '—') ?></td></tr>
      <?php endforeach ?>
      <?php if ($pagas): ?><tr class="soma"><td>Total</td><?php foreach (['venda', 'upgrade', 'segundo'] as $t): ?><td class="n">R$ <?= brl(number_format($g[$t], 2, '.', '')) ?></td><?php endforeach ?><td class="n"><b>R$ <?= brl(number_format($g['total'], 2, '.', '')) ?></b></td><td></td></tr>
      <?php else: ?><tr><td colspan="6" class="small">Nenhuma comissão marcada como paga em <?= h(mes_nome($pagoMes)) ?>.</td></tr><?php endif ?>
    </table></div>

<?php elseif ($p === 'importar'):
    $imp = $_SESSION['imp_vendas'] ?? null;
    $vends = db()->query('SELECT id, nome FROM vendedores ORDER BY ativo DESC, nome')->fetchAll(); ?>
  <div class="card"><h2>Importar vendas feitas fora do sistema</h2>
    <p class="small">Para vendas e upgrades que o vendedor anotou na planilha antes de usar o app. O cliente já está no IXC: aqui a venda só entra no portal (Vendas, Vendas do mês e Comissões). <b>Nada é enviado ao IXC.</b> Antes de gravar, o portal mostra o que já existe no sistema para não duplicar.</p>
    <?php if (!$imp): ?>
    <form method="post" enctype="multipart/form-data" class="row" style="margin-top:8px"><?= csrf_campo() ?><input type="hidden" name="acao" value="imp_conferir">
      <label>Vendedor <select name="vend" required><option value="">escolha</option><?php foreach ($vends as $vd): ?><option value="<?= (int)$vd['id'] ?>"><?= h($vd['nome']) ?></option><?php endforeach ?></select></label>
      <label>Arquivo <input type="file" name="csv" accept=".csv,text/csv" required></label>
      <label>Data da venda (linhas sem data) <input type="date" name="data_padrao" required value="<?= h(date('Y-m-01', strtotime('first day of last month'))) ?>"></label>
      <label><input type="checkbox" name="usar_ixc" value="1" checked> nas vendas, usar o dia do cadastro do cliente no IXC</label>
      <button class="pri">Conferir</button></form>
    <?php endif ?>
  </div>
  <?php if ($imp):
    $impSit = ['nova' => ['Nova', 'ok'], 'conferir' => ['Já tem algo parecido', 'er'], 'importada' => ['Já importada', 'mu']];
    $impN = array_count_values(array_column($imp['linhas'], 'situacao')); ?>
  <form method="post" class="card tw"><?= csrf_campo() ?><input type="hidden" name="acao" value="imp_gravar">
    <h2>Conferência: <?= count($imp['linhas']) ?> linha(s) · <?= (int)($impN['nova'] ?? 0) ?> nova(s) · <?= (int)($impN['conferir'] ?? 0) ?> para conferir · <?= (int)($impN['importada'] ?? 0) ?> já importada(s)</h2>
    <p class="small">As novas já vêm marcadas. As vermelhas têm o mesmo cliente ou nome no sistema: veja ao lado e marque só se for outra venda.</p>
    <p><label>Vendedor <select name="vend"><?php foreach ($vends as $vd): ?><option value="<?= (int)$vd['id'] ?>" <?= (int)$vd['id'] === (int)$imp['vend'] ? 'selected' : '' ?>><?= h($vd['nome']) ?></option><?php endforeach ?></select></label></p>
    <table>
      <tr><th></th><th>Tipo</th><th>Cliente IXC</th><th>Nome</th><th>Cidade</th><th>Plano</th><th class="n">Valor</th><th>Vencimento</th><th>Pagou</th><th>Data da venda</th><th>No sistema</th></tr>
      <?php foreach ($imp['linhas'] as $i => $l): [$st, $cls] = $impSit[$l['situacao']]; ?>
      <tr><td><input type="checkbox" name="linha[]" value="<?= $i ?>" <?= $l['situacao'] === 'nova' ? 'checked' : '' ?> <?= $l['situacao'] === 'importada' ? 'disabled' : '' ?> aria-label="Importar <?= h($l['nome']) ?>"></td>
        <td><?= h(COMISSAO_TIPOS[$l['tipo']]) ?></td><td><?= h($l['ixc_cliente']) ?></td><td><?= h($l['nome']) ?></td><td><?= h($l['cidade']) ?></td>
        <td><?= h($l['plano']) ?><?= $l['tipo'] === 'upgrade' && $l['plano_anterior'] !== '' ? '<br><span class="small">antes: ' . h($l['plano_anterior']) . ($l['valor_anterior'] !== '' ? ' · R$ ' . h(brl($l['valor_anterior'])) : '') . '</span>' : '' ?></td>
        <td class="n"><?= h(brl($l['valor'])) ?></td><td><?= h($l['vencimento'] ? date('d/m/Y', strtotime($l['vencimento'])) : '') ?></td>
        <td><?= ['S' => 'sim', 'N' => 'não', '' => ''][$l['pagou']] ?></td>
        <td><?= h(date('d/m/Y', strtotime($l['data']))) ?><br><span class="small"><?= h($l['data_origem']) ?></span></td>
        <td><span class="pill <?= $cls ?>"><?= h($st) ?></span><?php if ($l['achou'] !== ''): ?><div class="small"><?= h($l['achou']) ?></div><?php endif ?></td></tr>
      <?php endforeach ?>
    </table>
    <p class="row"><button class="pri">Importar as marcadas</button></p>
  </form>
  <form method="post" class="card"><?= csrf_campo() ?><input type="hidden" name="acao" value="imp_cancelar"><button>Cancelar e mandar outro arquivo</button></form>
  <?php endif ?>

<?php /* ---- PLANILHA-TEMP: comissões da planilha do Excel (apagar este bloco inteiro quando quitar tudo) ---- */ ?>

<?php elseif ($p === 'planilha'):
    $plVend = (string)($_GET['vend'] ?? '');
    // mês do pagamento que está sendo conferido: AAAA-MM, 'aberto' (ainda não paga) ou 'todos'; padrão = mês atual
    $plMes = (string)($_GET['mes'] ?? (!empty($_GET['abertas']) ? 'aberto' : date('Y-m')));
    if ($plMes !== 'aberto' && $plMes !== 'todos' && !preg_match('/^\d{4}-\d{2}$/', $plMes)) $plMes = date('Y-m');
    $plFiltra = fn(array $ls) => $plMes === 'todos' ? $ls : array_values(array_filter($ls, fn($l) => $plMes === 'aberto' ? $l['pago_em'] === '' : $l['pago_em'] === $plMes));
    $plTodas = planilha_linhas();
    $plPorVend = [];
    foreach ($plTodas as $l) $plPorVend[$l['vendedor']][] = $l;
    // um vendedor por vez: com todos juntos o formulário passa do limite do PHP (max_input_vars)
    if (!isset($plPorVend[$plVend])) $plVend = (string)(array_key_first($plPorVend) ?? '');
    $plLinhas = $plFiltra(planilha_linhas($plVend));
    $plGrupos = [];
    foreach ($plLinhas as $l) $plGrupos[$l['vendedor']][] = $l;
    $plTot = planilha_totais($plFiltra($plVend !== '' ? ($plPorVend[$plVend] ?? []) : $plTodas));
    $plMesTxt = $plMes === 'todos' ? 'todos os meses' : ($plMes === 'aberto' ? 'ainda não paga' : 'paga em ' . mes_nome($plMes));
    $plMesesPagos = array_unique(array_merge([date('Y-m')], array_filter(array_column($plTodas, 'pago_em'))));
    rsort($plMesesPagos);
    $plIni = min(array_merge([date('Y-m')], array_filter(array_column($plTodas, 'pago_em'))));
    $plOp = [];
    for ($m = mes_soma($plIni, -1); $m <= mes_soma(date('Y-m'), 1); $m = mes_soma($m, 1)) $plOp[] = $m;
    $plPagas = planilha_pagas_por_mes();
    $plQs = fn(array $mais) => '?' . http_build_query(array_filter(array_merge(['p' => 'planilha', 'vend' => $plVend, 'mes' => $plMes], $mais), fn($v) => $v !== null && $v !== ''));
    $plSelPaga = function (string $nome, string $atual) use ($plOp): string {
        $o = '<select name="' . $nome . '" aria-label="Comissão paga em"><option value="">Não paga</option>';
        foreach ($plOp as $om) $o .= '<option value="' . $om . '"' . ($atual === $om ? ' selected' : '') . '>' . h(mes_nome($om)) . '</option>';
        return $o . '</select>';
    }; ?>
  <div class="card"><h2>Comissões planilha <span class="pill q">temporário</span></h2>
    <p class="small">Comissões que estavam na planilha do Excel, até pagar todas. Cada comissão é paga uma vez só: quando pagar o vendedor, escolha o mês em "Comissão paga em" e salve. O que já estava pago na planilha entrou com o mês da planilha. Linha sem valor é porque a planilha não tinha: digite quando souber.</p>
    <?php if ($plTodas): ?>
    <form method="get" class="row filtros"><input type="hidden" name="p" value="planilha">
      <select name="vend" aria-label="Vendedor"><?php foreach (array_keys($plPorVend) as $vn): ?><option value="<?= h($vn) ?>" <?= $vn === $plVend ? 'selected' : '' ?>><?= h($vn) ?></option><?php endforeach ?></select>
      <label>Comissão <select name="mes" aria-label="Mês do pagamento"><?php foreach ($plMesesPagos as $om): ?><option value="<?= h($om) ?>" <?= $plMes === $om ? 'selected' : '' ?>>paga em <?= h(mes_nome($om)) ?></option><?php endforeach ?>
        <option value="aberto" <?= $plMes === 'aberto' ? 'selected' : '' ?>>ainda não paga</option><option value="todos" <?= $plMes === 'todos' ? 'selected' : '' ?>>todos os meses</option></select></label>
      <button class="pri">Filtrar</button></form>
    <?php endif ?>
    <details <?= $plTodas ? '' : 'open' ?> style="margin-top:10px"><summary><b><?= $plTodas ? 'Importar de novo' : 'Importar a planilha' ?></b></summary>
      <form method="post" enctype="multipart/form-data" class="row" style="margin-top:8px"><?= csrf_campo() ?><input type="hidden" name="acao" value="planilha_importar">
        <input type="file" name="csv" accept=".csv,text/csv" required aria-label="Arquivo CSV">
        <?php if ($plTodas): ?><label><input type="checkbox" name="substituir" value="1" required> trocar tudo (perde o que foi marcado aqui)</label><?php endif ?>
        <button class="pri">Importar</button><span class="small">Arquivo comissoes-planilha.csv, feito a partir do CONTROLE_COMERCIAL.xlsm.</span></form></details>
  </div>
  <?php if ($plTodas): ?>
  <div class="card tw vds"><h2>Por vendedor <span class="small">· comissão <?= h($plMesTxt) ?></span></h2>
    <table>
      <tr><th>Vendedor</th><th class="n">Vendas</th><th class="n">Upgrades</th><th class="n">Comissão total</th><th class="n">Já paga</th><th class="n">Falta pagar</th><th>Situação</th></tr>
      <?php foreach ($plPorVend as $vn => $lsTudo): $ls = $plFiltra($lsTudo); $t = planilha_totais($ls); $nv = count(array_filter($ls, fn($l) => $l['tipo'] === 'venda')); ?>
      <tr class="<?= $vn === $plVend ? 'sel' : '' ?>"><td><a href="<?= h($plQs(['vend' => $vn])) ?>"><b><?= h($vn) ?></b></a></td>
        <td class="n"><?= $nv ?></td><td class="n"><?= count($ls) - $nv ?></td>
        <td class="n"><b>R$ <?= brl(number_format($t['total'], 2, '.', '')) ?></b></td>
        <td class="n">R$ <?= brl(number_format($t['pago'], 2, '.', '')) ?></td>
        <td class="n">R$ <?= brl(number_format($t['falta'], 2, '.', '')) ?></td>
        <td class="small"><?= $t['abertas'] ? $t['abertas'] . ' em aberto' : 'tudo pago' ?><?= $t['semvalor'] ? ' · ' . $t['semvalor'] . ' sem valor' : '' ?></td></tr>
      <?php endforeach ?>
    </table></div>
  <div class="kpis">
    <div><b><?= $plTot['n'] ?></b><span>linhas<?= $plVend !== '' ? ' · ' . h($plVend) : '' ?> · <?= h($plMesTxt) ?></span></div>
    <div class="ok"><b>R$ <?= brl(number_format($plTot['pago'], 2, '.', '')) ?></b><span>já pago</span></div>
    <div class="q"><b>R$ <?= brl(number_format($plTot['falta'], 2, '.', '')) ?></b><span>falta pagar · <?= $plTot['abertas'] ?> em aberto</span></div>
    <div><b><?= $plTot['semvalor'] ?></b><span>sem valor na planilha</span></div>
  </div>
  <form method="post" class="card tw com pl"><?= csrf_campo() ?><input type="hidden" name="acao" value="planilha_salvar">
    <table>
      <tr><th>Tipo</th><th>ID IXC</th><th>Cliente</th><th>Valor</th><th>1ª mensalidade</th><th>Mensalidade paga?</th>
        <th>Comissão</th><th>Comissão paga em</th><th>Observação</th></tr>
      <?php foreach ($plGrupos as $vn => $ls): $gt = planilha_totais($ls); ?>
      <tr class="vend-h"><td colspan="10"><b><?= h($vn) ?></b>
        <span><?= count($ls) ?> linha<?= count($ls) === 1 ? '' : 's' ?> · comissão R$ <?= brl(number_format($gt['total'], 2, '.', '')) ?> · paga R$ <?= brl(number_format($gt['pago'], 2, '.', '')) ?> · falta R$ <?= brl(number_format($gt['falta'], 2, '.', '')) ?></span>
        </td></tr>
      <?php foreach ($ls as $l): $k = 'pl[' . (int)$l['id'] . ']'; ?>
      <tr class="<?= $l['pago_em'] !== '' ? 'paga' : '' ?>">
        <td><span class="tp tp-<?= h($l['tipo']) ?>"><?= $l['tipo'] === 'upgrade' ? 'Upgrade' : 'Venda' ?></span></td>
        <td class="n"><?= h($l['ixc_cliente']) ?></td>
        <td><b><?= h($l['nome']) ?></b><?= $l['condicao'] !== '' ? '<br><span class="small">' . h($l['condicao']) . '</span>' : '' ?></td>
        <td class="n"><?= $l['tipo'] === 'upgrade' ? 'R$ ' . h(brl($l['valor_antigo'])) . ' → ' . h(brl($l['valor_plano'])) : ($l['valor_plano'] !== '' ? 'R$ ' . h(brl($l['valor_plano'])) : '—') ?>
          <?= ($l['instalacao'] !== '' || $l['roteador'] !== '') ? '<br><span class="small">taxas R$ ' . h(brl(number_format((float)$l['instalacao'] + (float)$l['roteador'], 2, '.', ''))) . '</span>' : '' ?></td>
        <td class="n"><?= $l['vencimento'] !== '' ? h(date('d/m/Y', strtotime($l['vencimento']))) : '—' ?></td>
        <td><?php if ($l['tipo'] === 'venda'): ?><select name="<?= $k ?>[mensalidade]" aria-label="Mensalidade paga"><option value="">—</option><?php foreach (PLANILHA_MENSALIDADE as $o): ?><option <?= $l['mensalidade'] === $o ? 'selected' : '' ?>><?= $o ?></option><?php endforeach ?></select><?php else: ?><span class="small">—</span><?php endif ?></td>
        <td><span class="rs"><input name="<?= $k ?>[valor]" value="<?= h(brl($l['valor'])) ?>" inputmode="decimal" placeholder="0,00" aria-label="Valor da comissão" class="forte"></span></td>
        <td><?= $plSelPaga($k . '[pago_em]', $l['pago_em']) ?>
          <?php if ($l['pago_em'] !== ''): ?><br><span class="small"><?= ($l['pago_marcado_em'] ?? '') !== ''
            ? 'marcada em ' . h(date('d/m/Y H:i', strtotime($l['pago_marcado_em']))) . ' por ' . h($l['pago_marcado_por'])
            : (($l['por'] ?? '') !== '' && ($l['atualizado_em'] ?? '') !== '' ? 'última alteração da linha: ' . h(date('d/m/Y H:i', strtotime($l['atualizado_em']))) . ' por ' . h($l['por']) : '') ?></span><?php endif ?></td>
        <td><input name="<?= $k ?>[obs]" value="<?= h($l['obs']) ?>" class="obs" aria-label="Observação" title="<?= h($l['obs']) ?>"></td>
      </tr>
      <?php endforeach ?>
      <?php endforeach ?>
      <?php if (!$plLinhas): ?><tr><td colspan="10" class="small">Nada com esse filtro.</td></tr><?php endif ?>
    </table>
    <?php if ($plLinhas): ?><div class="salvar"><span class="small">Mudou alguma coisa? Salve antes de trocar de vendedor.</span><input type="hidden" name="pl_fim" value="1"><button class="pri">Salvar</button></div><?php endif ?>
  </form>
  <div class="card tw"><h2>Marcado como pago, por mês (planilha)</h2>
    <p class="small">O portal só guarda o mês que alguém escolheu em "Comissão paga em"; ele não sabe se o dinheiro já saiu. Clique em "ver" para abrir as comissões daquele mês e vendedor e ver quando e por quem cada uma foi marcada.</p>
    <table><tr><th>Mês do pagamento</th><th>Vendedor</th><th class="n">Total</th><th></th></tr>
      <?php foreach ($plPagas as $pm => $porV): foreach ($porV as $vn => $v): ?>
      <tr><td><?= h(mes_nome((string)$pm)) ?></td><td><?= h($vn) ?></td><td class="n">R$ <?= brl(number_format($v, 2, '.', '')) ?></td><td><a href="<?= h($plQs(['vend' => $vn, 'mes' => $pm])) ?>">ver</a></td></tr>
      <?php endforeach; ?><tr class="soma"><td><?= h(mes_nome((string)$pm)) ?></td><td>Total do mês</td><td class="n">R$ <?= brl(number_format(array_sum($porV), 2, '.', '')) ?></td><td></td></tr><?php endforeach ?>
      <?php if (!$plPagas): ?><tr><td colspan="4" class="small">Nenhuma comissão marcada como paga.</td></tr><?php endif ?>
    </table></div>
  <?php endif ?>
<?php /* ---- fim PLANILHA-TEMP ---- */ ?>

<?php elseif ($p === 'recolhimentos'):
    $mesesR = rec_meses();
    $mesR = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['mes'] ?? '')) ? (string)$_GET['mes'] : date('Y-m');
    if (!in_array($mesR, $mesesR, true)) { $mesesR[] = $mesR; rsort($mesesR); }
    $buscaR = trim((string)($_GET['q'] ?? ''));
    // a tela abre em "A preencher": as O.S vêm sozinhas do IXC (pedido do ALEX, 2026-11-24); Recolhidos é aba=ok
    $abaR = in_array($_GET['aba'] ?? '', ['pendente', 'ok', 'nao'], true) ? (string)$_GET['aba'] : (isset($_GET['novo']) || isset($_GET['editar']) ? 'ok' : 'pendente');
    // abriu a tela: se faz mais de 30 minutos que não puxa, puxa o mês atual do IXC agora (além do automático de 6 em 6 horas)
    $marcaR = dirname(config()['banco']) . '/rec-puxar.ultima';
    if (destino() === 'ixc' && $_SERVER['REQUEST_METHOD'] === 'GET' && (!is_file($marcaR) || time() - (int)filemtime($marcaR) >= 1800)) {
        @touch($marcaR);
        try { rec_imp_puxar(date('Y-m')); } catch (Throwable) {}
    }
    $linR = rec_do_mes($abaR === 'ok' ? $mesR : '', $buscaR, $abaR);
    $contR = rec_contagem();
    $tecsR = rec_tecnicos();
    $edit = $recForm;
    if ($edit === null && ($eid = (int)($_GET['editar'] ?? 0)) && ($er = rec_um($eid)) && $er['pago_em'] === '') {
        $edit = $er + ['id' => $eid];
        $edit['eq'] = array_map(fn($e) => ['mac' => $e['mac'], 'modelo' => $e['modelo']], rec_equipamentos($er));
    }
    $abrirForm = $edit !== null || isset($_GET['novo']);
    $edit ??= ['id' => 0, 'funcionando' => 'SIM'];
    $eqForm = (array)($edit['eq'] ?? []);
    if (empty($edit['linhas_eq'])) $eqForm = array_filter($eqForm, fn($e) => trim((string)($e['mac'] ?? '')) !== '' || trim((string)($e['modelo'] ?? '')) !== '');
    $eqForm = array_values($eqForm);
    // começa com 1 equipamento; "+ Adicionar equipamento" põe mais uma linha (a corrigir mostra as que já tem)
    $nLinhasEq = max(1, count($eqForm), min(50, (int)($edit['linhas_eq'] ?? 0)));
    while (count($eqForm) < $nLinhasEq) $eqForm[] = ['mac' => '', 'modelo' => ''];
    $modelosUsados = rec_modelos_usados();
    $eqR = array_sum(array_map(fn($r) => (int)$r['qtd'], $linR));
    $eqF = array_sum(array_map(fn($r) => $r['funcionando'] === 'SIM' ? (int)$r['qtd'] : 0, $linR));
    $vR = fn(string $k) => h((string)($edit[$k] ?? ''));
    $linkMes = '?p=recolhimentos&amp;mes=' . h($mesR) . '&amp;aba=' . $abaR;
    $preencher = !empty($edit['id']) && ($edit['situacao'] ?? 'ok') !== 'ok';
    if ($preencher && $recForm === null && empty($edit['tecnico_ixc']) && count(rec_tecnicos(true)) > 1) $edit['tecnico_id'] = 0; // mais de um recolhedor e não veio da O.S: o financeiro escolhe
?>
  <div class="topo"><div><h1>Recolhimentos</h1><p class="small">As O.S de recolhimento fechadas no IXC chegam sozinhas em "A preencher" (o sistema confere a cada 6 horas). O financeiro só coloca os equipamentos recolhidos. O sistema não abre nem fecha O.S e não grava nada no IXC: serve só para a comissão.</p></div>
</div>
  <nav class="abas" aria-label="Situação">
    <?php foreach (REC_SIT as $sk => $sn): $nS = $sk === 'ok' ? null : $contR[$sk]; ?> <a href="?p=recolhimentos&amp;mes=<?= h($mesR) ?>&amp;aba=<?= $sk ?>" class="<?= $abaR === $sk ? 'on' : '' ?>"><?= h($sn) ?><?= $nS ? ' <span class="pill ' . ($sk === 'pendente' ? 'q' : 'mu') . '">' . $nS . '</span>' : '' ?></a><?php endforeach ?>
  </nav>
  <?php if ($abaR === 'pendente'): $impR = rec_imp_assuntos(); $nomesAR = inst_an_config()['assuntos']; ?>
  <div class="card"><h2>Puxar do IXC</h2>
    <p class="small" style="margin:0 0 8px">Traz as O.S de recolhimento <b>finalizadas</b> no mês (só leitura, nada é gravado no IXC). As que já estão aqui não repetem. O sistema também puxa sozinho o mês atual a cada 6 horas.</p>
    <div class="row"><span class="small">Assuntos:</span><?php foreach ($impR as $aid): ?><span class="pill mu"><?= h(($nomesAR[(string)$aid] ?? '') ?: 'assunto ' . $aid) ?></span><?php endforeach ?><?= $impR ? '' : '<span class="small er">nenhum achado: ' . ($admin ? 'escolha abaixo' : 'peça ao admin para escolher') . '</span>' ?>
      <?php if (destino() === 'ixc'): ?><form method="post" action="<?= $linkMes ?>" class="in"><?= csrf_campo() ?><select name="mes" aria-label="Mês do fechamento"><?php foreach (array_unique([date('Y-m'), date('Y-m', strtotime('first day of last month'))]) as $om): ?><option value="<?= h($om) ?>"><?= h(mes_nome($om)) ?></option><?php endforeach ?></select><button class="pri" name="acao" value="rec_imp_puxar">Puxar agora</button></form><?php endif ?>
      <a class="small" href="?p=recolhimentos&amp;mes=<?= h($mesR) ?>&amp;aba=ok&amp;novo=1#form-rec">Alguma O.S não veio? Lançar à mão</a></div>
    <?php if ($admin): ?><details style="margin-top:10px"><summary>Escolher os assuntos que são recolhimento</summary>
      <form method="post" action="<?= $linkMes ?>" style="margin-top:8px"><?= csrf_campo() ?><input type="hidden" name="acao" value="rec_imp_cfg">
        <?php if ($nomesAR): ?><div style="columns:300px;column-gap:16px"><?php foreach ($nomesAR as $aid => $an): ?>
          <label style="display:block;break-inside:avoid;padding:2px 0"><input type="checkbox" name="ass[<?= h((string)$aid) ?>]" value="1" <?= in_array((string)$aid, $impR, true) ? 'checked' : '' ?>> <?= h($an ?: '#' . $aid) ?> <span class="small">(<?= h((string)$aid) ?>)</span></label>
        <?php endforeach ?></div><?php else: ?><p class="small">Carregue a lista de assuntos do IXC primeiro.</p><?php endif ?>
        <div class="row" style="margin-top:8px"><button class="pri" <?= $nomesAR ? '' : 'disabled' ?>>Salvar assuntos</button><button name="acao" value="rec_imp_assuntos" formnovalidate>Carregar assuntos do IXC</button></div>
      </form></details><?php endif ?>
  </div>
  <?php endif ?>
  <?php if ($abaR === 'ok'): ?>
  <form method="get" class="row"><input type="hidden" name="p" value="recolhimentos"><input type="hidden" name="aba" value="ok">
    <select name="mes" aria-label="Mês do fechamento" data-auto><?php foreach ($mesesR as $om): ?><option value="<?= h($om) ?>" <?= $om === $mesR ? 'selected' : '' ?>><?= h(mes_nome($om)) ?></option><?php endforeach ?></select>
    <input name="q" value="<?= h($buscaR) ?>" placeholder="Buscar nome, contrato, O.S, MAC ou modelo" aria-label="Buscar"><button>Buscar</button>
    <?php if ($buscaR !== ''): ?><a href="<?= $linkMes ?>">limpar</a><?php endif ?></form>
  <div class="kpis">
    <div class="kpi forte"><span>Equipamentos em <?= h(mes_nome($mesR)) ?></span><b><?= $eqR ?></b><small>pela data de fechamento da O.S</small></div>
    <div class="kpi"><span>O.S lançadas</span><b><?= count($linR) ?></b><small><?= $buscaR !== '' ? 'na busca' : 'no mês' ?></small></div>
    <div class="kpi"><span>Funcionando</span><b class="ok"><?= $eqF ?></b><small>equipamentos</small></div>
    <div class="kpi"><span>Sem funcionar</span><b class="er"><?= $eqR - $eqF ?></b><small>equipamentos</small></div>
  </div>
  <?php endif ?>
  <?php if ($abrirForm): ?>
  <form method="post" action="<?= $linkMes ?>" class="card" id="form-rec"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
    <button name="acao" value="rec_salvar" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px">Salvar</button><?php /* Enter salva (não busca o nome) */ ?>
    <h2><?= $preencher ? 'Preencher os equipamentos da O.S ' . h((string)$edit['os']) : ($edit['id'] ? 'Corrigir O.S de recolhimento' : 'Lançar O.S de recolhimento') ?></h2>
    <?php if ($preencher): ?><p class="small" style="margin:0 0 8px">Cliente, contrato e datas vieram do IXC. Coloque o MAC e o modelo de cada equipamento recolhido, confira quem recolheu e salve: a O.S vai para Recolhidos e entra na comissão.</p><?php endif ?>
    <?php if (!$tecsR): ?><div class="msg">Ainda não tem recolhedor cadastrado. <?= $admin ? 'Cadastre em Configurações → Permissões, no fim da página.' : 'Peça ao admin para cadastrar em Configurações.' ?></div><?php endif ?>
    <div class="rec-form">
      <label>Nº da O.S no IXC<span class="comb"><input name="r[os]" value="<?= $vR('os') ?>" inputmode="numeric" placeholder="ex.: 104532">
        <?php if (destino() === 'ixc'): ?><button name="acao" value="rec_buscar" formnovalidate title="Só lê a O.S no IXC: cliente, contrato, abertura e fechamento">Buscar O.S</button><?php endif ?></span></label>
      <label>ID do contrato<input name="r[contrato]" value="<?= $vR('contrato') ?>" inputmode="numeric" placeholder="vem da O.S" required></label>
      <label>Nome do cliente<input name="r[cliente]" value="<?= $vR('cliente') ?>" placeholder="vem da O.S" required></label>
      <label>Abertura da O.S<input type="date" name="r[abertura]" value="<?= $vR('abertura') ?>" max="<?= date('Y-m-d') ?>"></label>
      <label>Fechamento da O.S<input type="date" name="r[fechamento]" value="<?= $vR('fechamento') ?>" max="<?= date('Y-m-d') ?>" required></label>
      <label>Funcionando?<select name="r[funcionando]"><option>SIM</option><option <?= ($edit['funcionando'] ?? '') === 'NÃO' ? 'selected' : '' ?>>NÃO</option></select></label>
      <label>Quem recolheu<select name="r[tecnico_id]" required><option value="">escolha</option><?php foreach ($tecsR as $tc): if (!$tc['ativo'] && (int)$tc['id'] !== (int)($edit['tecnico_id'] ?? 0)) continue; ?><option value="<?= (int)$tc['id'] ?>" <?= (int)$tc['id'] === (int)($edit['tecnico_id'] ?? 0) ? 'selected' : '' ?>><?= h($tc['nome']) ?></option><?php endforeach ?></select></label>
      <div class="larga"><b class="small" style="font-weight:700">Equipamentos recolhidos (o nº de equipamentos é contado sozinho; linha vazia é ignorada)</b>
        <div class="rec-eqs"><?php foreach ($eqForm as $n => $e): ?>
          <label>MAC <?= $n + 1 ?><input name="r[eq][<?= $n ?>][mac]" value="<?= h((string)($e['mac'] ?? '')) ?>" placeholder="CCB1822D48C7" autocapitalize="characters" <?= $n === 0 ? 'required' : '' ?>></label>
          <label>Modelo <?= $n + 1 ?><input name="r[eq][<?= $n ?>][modelo]" value="<?= h((string)($e['modelo'] ?? '')) ?>" list="rec-modelos" placeholder="ex.: ONU ZTE F670L" <?= $n === 0 ? 'required' : '' ?>></label>
        <?php endforeach ?></div>
        <datalist id="rec-modelos"><?php foreach ($modelosUsados as $mu): ?><option value="<?= h($mu) ?>"><?php endforeach ?></datalist>
        <button id="eq-fim" name="acao" value="rec_mais" formnovalidate formaction="<?= $linkMes ?>#eq-fim">+ Adicionar equipamento</button></div>
      <label class="larga">Observação<input name="r[obs]" value="<?= $vR('obs') ?>" maxlength="300"></label>
    </div>
    <div class="row" style="margin-top:10px"><button class="pri" name="acao" value="rec_salvar"><?= $preencher ? 'Salvar como recolhido' : ($edit['id'] ? 'Salvar correção' : 'Salvar O.S') ?></button><a href="<?= $linkMes ?>">Cancelar</a>
      <span class="small">Quem lançou fica gravado. Depois que a comissão é paga, a O.S não muda mais.</span></div>
  </form>
  <?php endif ?>
  <?php if ($abaR !== 'ok'): ?>
  <div class="card tw"><h2><?= $abaR === 'pendente' ? 'O.S fechadas no IXC esperando os equipamentos' : 'O.S fechadas sem recolher o equipamento' ?></h2>
    <p class="small" style="margin:0 0 8px"><?= $abaR === 'pendente' ? 'Use "Preencher" para colocar os equipamentos. Se a O.S fechou sem recolher nada, use "Sem recolher" e escreva o motivo.' : 'O.S que fecharam no IXC com diagnóstico de não recolhido (ou que o financeiro marcou). Não entram na comissão. Se o equipamento chegar depois, use "Preencher".' ?></p>
    <table class="rec">
    <thead><tr><th>Cliente</th><th>Contrato</th><th>O.S</th><th>Abertura O.S</th><th>Fechamento O.S</th><th>Diagnóstico no IXC</th><th><?= $abaR === 'nao' ? 'Motivo' : 'Veio de' ?></th><th></th></tr></thead>
    <?php foreach ($linR as $r): ?>
    <tr><td><b><?= h($r['cliente']) ?></b></td><td class="n"><?= h($r['contrato']) ?></td><td class="n"><?= h($r['os']) ?></td>
      <td class="n"><?= h(rec_dt($r['abertura']) ?: '—') ?></td><td class="n"><?= h(rec_dt($r['fechamento'])) ?></td>
      <td class="small"><?= h($r['diagnostico'] ?: '—') ?></td>
      <td class="small"><?= $abaR === 'nao' ? h($r['obs'] ?: '—') . ($r['alterado_por'] !== '' ? '<br>marcado por ' . h($r['alterado_por']) : '') : h($r['lancado_nome']) ?></td>
      <td><div class="acoes"><a class="bt pri" href="?p=recolhimentos&amp;mes=<?= h(substr($r['fechamento'], 0, 7)) ?>&amp;aba=<?= $abaR ?>&amp;editar=<?= (int)$r['id'] ?>#form-rec">Preencher</a>
        <?php if ($abaR === 'pendente'): ?><form method="post" action="<?= $linkMes ?>" class="in"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="sit" value="nao"><input name="motivo" placeholder="motivo (ex.: cliente não entregou)" aria-label="Motivo" maxlength="300" required><button name="acao" value="rec_marcar">Sem recolher</button></form>
        <?php else: ?><form method="post" action="<?= $linkMes ?>" class="in"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="sit" value="pendente"><button name="acao" value="rec_marcar" title="Volta para A preencher">Voltar</button></form><?php endif ?></div></td></tr>
    <?php endforeach ?>
    <?php if (!$linR): ?><tr><td colspan="8" class="small"><?= $abaR === 'pendente' ? 'Nenhuma O.S esperando. As novas chegam sozinhas quando fecham no IXC.' : 'Nenhuma O.S fechada sem recolher.' ?></td></tr><?php endif ?>
  </table></div>
  <?php else: ?>
  <div class="card tw"><table class="rec">
    <thead><tr><th>Cliente</th><th>Contrato</th><th>Nº equip.</th><th>MAC e modelo</th><th>Abertura O.S</th><th>Fechamento O.S</th><th>Funcionando</th><th>Recolhedor</th><th>Lançado por</th><th></th></tr></thead>
    <?php foreach ($linR as $r): ?>
    <tr><td><b><?= h($r['cliente']) ?></b><?php if ($r['os'] !== ''): ?><br><span class="small">O.S <?= h($r['os']) ?></span><?php endif ?><?php if ($r['obs'] !== ''): ?><br><span class="small"><?= h($r['obs']) ?></span><?php endif ?></td>
      <td class="n"><?= h($r['contrato']) ?></td><td class="n"><?= (int)$r['qtd'] ?></td>
      <td><?php foreach (rec_equipamentos($r) as $e): ?><span class="mac"><?= h($e['mac']) ?></span> <span class="small"><?= h($e['modelo'] ?: 'sem modelo') ?></span><br><?php endforeach ?></td>
      <td class="n"><?= h(rec_dt($r['abertura']) ?: '—') ?></td><td class="n"><?= h(rec_dt($r['fechamento'])) ?></td>
      <td><?= $r['funcionando'] === 'SIM' ? '<span class="pill ok">Sim</span>' : '<span class="pill er">Não</span>' ?></td>
      <td><?= h($r['tecnico']) ?></td><td class="small"><?= h($r['lancado_nome']) ?></td>
      <td><div class="acoes"><?= $r['testes'] === '' ? '<span class="pill q">aguardando teste</span>' : ($r['testes'] !== '-' ? '<span class="pill ok">testado</span>' : '') ?><?php if ($r['pago_em'] !== ''): ?><span class="tp pago">pago</span>
        <?php else: ?><a class="bt" href="<?= $linkMes ?>&amp;editar=<?= (int)$r['id'] ?>#form-rec">Corrigir</a>
        <form method="post" action="<?= $linkMes ?>" class="in"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="del" name="acao" value="rec_excluir" title="Excluir esta O.S">Excluir</button></form><?php endif ?></div></td></tr>
    <?php endforeach ?>
    <?php if (!$linR): ?><tr><td colspan="10" class="small">Nenhuma O.S <?= $buscaR !== '' ? 'nessa busca' : 'fechada em ' . h(mes_nome($mesR)) ?>.</td></tr><?php endif ?>
    <tfoot><tr><td colspan="2">TOTAL</td><td class="n"><?= $eqR ?></td><td colspan="7" class="small">equipamentos nas O.S listadas</td></tr></tfoot>
  </table></div>
  <?php endif ?>

<?php elseif ($p === 'rec_teste'):
    $abaT = ($_GET['aba'] ?? '') === 'feitos' ? 'feitos' : 'fila';
    $mesesT = rec_meses();
    $mesT = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['mes'] ?? '')) ? (string)$_GET['mes'] : date('Y-m');
    $filaT = rec_para_teste(false);
    $linT = $abaT === 'fila' ? $filaT : rec_para_teste(true, $mesT);
    $linkT = '?p=rec_teste' . ($abaT === 'feitos' ? '&amp;aba=feitos&amp;mes=' . h($mesT) : '');
    $abrirT = (int)($_GET['testar'] ?? 0);
    // deu erro ao salvar: mostra de novo o que foi digitado
    $postT = ($_POST['acao'] ?? '') === 'rec_teste_salvar' ? (array)($_POST['t'] ?? []) : null;
    if ($postT !== null) $abrirT = (int)($_POST['id'] ?? 0);
    $faltaEstT = 0;
    foreach (rec_para_teste(true) as $r) foreach (rec_testes($r) as $x) if ($x['r'] === 'ok' && !$x['est']) $faltaEstT++;
?>
  <div class="topo"><div><h1>Teste de equipamentos</h1><p class="small">Os equipamentos recolhidos chegam aqui depois que o financeiro preenche a O.S. Teste cada um, marque o resultado e, quando der a entrada no estoque <b>no IXC (à mão)</b>, marque "voltou ao estoque". O portal não grava nada no IXC. Quem testa também recebe comissão.</p></div></div>
  <nav class="abas" aria-label="Situação do teste">
    <a href="?p=rec_teste" class="<?= $abaT === 'fila' ? 'on' : '' ?>">Aguardando teste<?= $filaT ? ' <span class="pill q">' . count($filaT) . '</span>' : '' ?></a>
    <a href="?p=rec_teste&amp;aba=feitos" class="<?= $abaT === 'feitos' ? 'on' : '' ?>">Testados<?= $faltaEstT ? ' <span class="pill mu">' . $faltaEstT . ' fora do estoque</span>' : '' ?></a>
  </nav>
  <?php if ($abaT === 'feitos'): ?><form method="get" class="row"><input type="hidden" name="p" value="rec_teste"><input type="hidden" name="aba" value="feitos"><select name="mes" aria-label="Mês do fechamento" data-auto><?php foreach ($mesesT as $om): ?><option value="<?= h($om) ?>" <?= $om === $mesT ? 'selected' : '' ?>><?= h(mes_nome($om)) ?></option><?php endforeach ?></select><noscript><button>Ver</button></noscript></form><?php endif ?>
  <?php foreach ($linT as $r): $tsT = rec_testes($r);
    if ($postT !== null && $abrirT === (int)$r['id']) foreach ($tsT as $n => $x) $tsT[$n] = ['r' => (string)($postT[$n]['r'] ?? ''), 'obs' => (string)($postT[$n]['obs'] ?? ''), 'est' => !empty($postT[$n]['est'])] + $x;
    $aberto = $abrirT === (int)$r['id'] || ($abaT === 'fila' && !$abrirT && $r === $linT[0]); ?>
  <form method="post" action="<?= $linkT ?>" class="card rec-teste" id="t<?= (int)$r['id'] ?>"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
    <div class="row" style="justify-content:space-between"><div><b><?= h($r['cliente']) ?></b> <span class="small">O.S <?= h($r['os'] ?: '—') ?> · contrato <?= h($r['contrato']) ?> · fechou <?= h(rec_dt($r['fechamento'])) ?> · recolheu <?= h($r['tecnico']) ?> · lançou <?= h($r['lancado_nome']) ?></span>
      <?php if ($r['testado_por'] !== ''): ?><br><span class="small">testado por <?= h($r['testado_nome']) ?> em <?= h(rec_dt($r['testado_em']) . substr($r['testado_em'], 10, 6)) ?></span><?php endif ?></div>
      <?php if (!$aberto): ?><a class="bt" href="<?= $linkT ?>&amp;testar=<?= (int)$r['id'] ?>#t<?= (int)$r['id'] ?>"><?= $r['testado_por'] !== '' ? 'Ver / corrigir' : 'Testar' ?></a><?php endif ?></div>
    <table class="rec" style="margin-top:8px"><thead><tr><th>MAC</th><th>Modelo</th><th>Resultado</th><th>Defeito / observação</th><th>Voltou ao estoque no IXC</th></tr></thead>
    <?php foreach ($tsT as $n => $x): $dis = !$aberto || $r['pago_em'] !== '' ? 'disabled' : ''; ?>
      <tr><td><span class="mac"><?= h($x['mac']) ?></span></td><td><?= h($x['modelo'] ?: 'sem modelo') ?></td>
        <td><?php if ($dis): ?><?= $x['r'] !== '' ? '<span class="pill ' . ($x['r'] === 'ok' ? 'ok' : 'er') . '">' . h(REC_TESTE_RES[$x['r']] ?? $x['r']) . '</span>' : '<span class="small">—</span>' ?>
          <?php else: ?><select name="t[<?= $n ?>][r]" required aria-label="Resultado <?= h($x['mac']) ?>"><option value="">escolha</option><?php foreach (REC_TESTE_RES as $rk => $rn): ?><option value="<?= $rk ?>" <?= $x['r'] === $rk ? 'selected' : '' ?>><?= h($rn) ?></option><?php endforeach ?></select><?php endif ?></td>
        <td><?php if ($dis): ?><span class="small"><?= h($x['obs'] ?: '—') ?></span><?php else: ?><input name="t[<?= $n ?>][obs]" value="<?= h($x['obs']) ?>" maxlength="200" placeholder="obrigatório se não for OK" aria-label="Observação <?= h($x['mac']) ?>"><?php endif ?></td>
        <td class="c"><?php if ($dis): ?><?= $x['r'] === 'ok' ? ($x['est'] ? '<span class="pill ok">Sim</span>' : '<span class="pill q">Ainda não</span>') : '<span class="small">—</span>' ?><?php else: ?><input type="checkbox" name="t[<?= $n ?>][est]" value="1" <?= $x['est'] ? 'checked' : '' ?> aria-label="Voltou ao estoque <?= h($x['mac']) ?>"><?php endif ?></td></tr>
    <?php endforeach ?></table>
    <?php if ($aberto && $r['pago_em'] === ''): ?><div class="row" style="margin-top:8px"><button class="pri" name="acao" value="rec_teste_salvar">Salvar teste</button><?php if ($abrirT): ?><a href="<?= $linkT ?>">Fechar</a><?php endif ?>
      <span class="small">"Voltou ao estoque" só vale para equipamento OK. Dar a entrada no estoque é feito à mão no IXC.</span></div>
    <?php elseif ($r['pago_em'] !== ''): ?><p class="small">Comissão já paga: o teste não muda mais.</p><?php endif ?>
  </form>
  <?php endforeach ?>
  <?php if (!$linT): ?><div class="card small"><?= $abaT === 'fila' ? 'Nenhum equipamento esperando teste.' : 'Nenhuma O.S testada com fechamento em ' . h(mes_nome($mesT)) . '.' ?></div><?php endif ?>

<?php elseif ($p === 'rec_dash'):
    $atD = (string)($_GET['at'] ?? '');
    [$deD, $ateD] = rec_dash_periodo($atD, (string)($_GET['de'] ?? ''), (string)($_GET['ate'] ?? ''));
    if ($atD === '' && !isset($_GET['de']) && !isset($_GET['ate'])) $atD = 'mes';
    $dd = rec_dash_dados($deD, $ateD);
    $totD = $dd['tot'];
    $pct = fn(int $n, int $t): string => $t ? number_format($n * 100 / $t, 0, ',', '.') . '%' : '—';
    $dtD = fn(string $d): string => $d === '2000-01-01' ? 'o começo' : date('d/m/Y', strtotime($d));
    $linkD = '?p=rec_dash&amp;' . ($atD !== '' && $atD !== 'mes' ? 'at=' . h($atD) : 'de=' . h($deD) . '&amp;ate=' . h($ateD));
    $tiposD = rec_tipos();
    $todosModD = rec_modelos_com_tipo();
    foreach (array_keys($dd['modelo']) as $m) if ($m !== 'SEM MODELO' && !isset($todosModD[$m])) $todosModD[$m] = '';
    $nSemTipoD = count(array_filter($todosModD, fn($t) => $t === ''));
?>
  <div class="topo"><div><h1>Relatório dos testes</h1><p class="small">Quantos equipamentos recolhidos foram testados e como ficaram: funcionando, com defeito ou descarte, separados por ONU, Roteador e ONT. Conta pela <b>data do teste</b>. O tipo vem do modelo: marque uma vez o tipo de cada modelo no fim da página.</p></div></div>
  <div class="card">
    <nav class="rd-atalhos" aria-label="Período" style="margin-top:0">
      <?php foreach (['mes' => 'Este mês', 'mes_passado' => 'Mês passado', '3meses' => 'Últimos 3 meses', 'ano' => 'Este ano', 'tudo' => 'Tudo'] as $ak => $an): ?>
        <a href="?p=rec_dash<?= $ak === 'mes' ? '' : '&amp;at=' . $ak ?>" class="<?= $atD === $ak ? 'on' : '' ?>"><?= h($an) ?></a>
      <?php endforeach ?>
    </nav>
    <form method="get" class="rd-filtro"><input type="hidden" name="p" value="rec_dash">
      <label>De<input type="date" name="de" value="<?= h($deD === '2000-01-01' ? '' : $deD) ?>"></label>
      <label>Até<input type="date" name="ate" value="<?= h($ateD) ?>"></label>
      <button>Ver período</button>
      <span class="small">Mostrando testes de <b><?= h($dtD($deD)) ?></b> até <b><?= h($dtD($ateD)) ?></b>.</span>
    </form>
  </div>

  <div class="kpis" style="margin-top:12px">
    <div class="kpi forte"><span>Equipamentos testados</span><b><?= $totD['total'] ?></b><small><?= $totD['estoque'] ?> já voltaram ao estoque no IXC</small></div>
    <div class="kpi"><span>Funcionando</span><b class="ok"><?= $totD['ok'] ?></b><small><?= $pct($totD['ok'], $totD['total']) ?> dos testados</small></div>
    <div class="kpi"><span>Com defeito</span><b class="rd-a"><?= $totD['defeito'] ?></b><small><?= $pct($totD['defeito'], $totD['total']) ?> dos testados</small></div>
    <div class="kpi"><span>Descarte</span><b class="er"><?= $totD['descarte'] ?></b><small><?= $pct($totD['descarte'], $totD['total']) ?> dos testados</small></div>
  </div>

  <h2 style="margin:20px 0 10px">Por tipo de equipamento</h2>
  <div class="rd-tipos">
  <?php foreach (REC_TIPOS + ['' => 'Sem tipo'] as $tk => $tn): $c = $dd['tipo'][$tk];
    if ($tk === '' && !$c['total']) continue; ?>
    <div class="card rd-tipo">
      <h3><?= h($tn) ?> <span><?= $c['total'] ?> testado<?= $c['total'] === 1 ? '' : 's' ?></span></h3>
      <div class="rd-barra" role="img" aria-label="<?= h("$tn: {$c['ok']} funcionando, {$c['defeito']} com defeito, {$c['descarte']} descarte") ?>">
        <?php if ($c['total']): foreach (['ok' => 'rd-ok', 'defeito' => 'rd-def', 'descarte' => 'rd-des'] as $rk => $cl): if ($c[$rk]): ?><i class="<?= $cl ?>" style="width:<?= round($c[$rk] * 100 / $c['total'], 2) ?>%"></i><?php endif; endforeach; endif ?>
      </div>
      <div class="rd-leg">
        <div><span><i class="rd-ok"></i>Funcionando</span><b><?= $c['ok'] ?> <span class="small"><?= $pct($c['ok'], $c['total']) ?></span></b></div>
        <div><span><i class="rd-def"></i>Com defeito</span><b><?= $c['defeito'] ?> <span class="small"><?= $pct($c['defeito'], $c['total']) ?></span></b></div>
        <div><span><i class="rd-des"></i>Descarte</span><b><?= $c['descarte'] ?> <span class="small"><?= $pct($c['descarte'], $c['total']) ?></span></b></div>
      </div>
      <?php if ($tk === ''): ?><p class="small" style="margin:8px 0 0">Modelos sem tipo marcado. <a href="<?= $linkD ?>#tipos">Marcar agora</a></p><?php endif ?>
    </div>
  <?php endforeach ?>
  </div>

  <?php if ($dd['modelo']): ?>
  <h2 style="margin:20px 0 10px">Por modelo</h2>
  <div class="card tw"><table class="rec rd">
    <thead><tr><th>Modelo</th><th>Tipo</th><th class="n">Funcionando</th><th class="n">Com defeito</th><th class="n">Descarte</th><th class="n">Total</th><th class="n">% funcionando</th></tr></thead>
    <?php foreach ($dd['modelo'] as $m => $c): ?>
      <tr><td><?= h($m) ?></td><td><?= $c['tipo'] !== '' ? h(REC_TIPOS[$c['tipo']]) : '<span class="pill q">sem tipo</span>' ?></td>
        <td class="n"><?= $c['ok'] ?></td><td class="n"><?= $c['defeito'] ?></td><td class="n"><?= $c['descarte'] ?></td><td class="n"><b><?= $c['total'] ?></b></td><td class="n"><?= $pct($c['ok'], $c['total']) ?></td></tr>
    <?php endforeach ?>
  </table></div>
  <?php endif ?>

  <?php if ($dd['ruins']): ?>
  <h2 style="margin:20px 0 10px">Com defeito e descarte <span class="small"><?= count($dd['ruins']) ?> no período</span></h2>
  <div class="card tw"><table class="rec rd">
    <thead><tr><th>Testado em</th><th>Resultado</th><th>Tipo</th><th>Modelo</th><th>MAC</th><th>Defeito / observação</th><th>Cliente</th><th>O.S</th><th>Quem testou</th></tr></thead>
    <?php foreach ($dd['ruins'] as $x): ?>
      <tr><td><?= h(rec_dt($x['testado_em'])) ?></td><td><span class="pill <?= $x['r'] === 'descarte' ? 'er' : 'q' ?>"><?= h(REC_TESTE_RES[$x['r']]) ?></span></td>
        <td><?= $x['tipo'] !== '' ? h(REC_TIPOS[$x['tipo']]) : '<span class="small">sem tipo</span>' ?></td><td><?= h($x['modelo'] ?: 'sem modelo') ?></td><td><span class="mac"><?= h($x['mac']) ?></span></td>
        <td><?= h($x['obs'] ?: '—') ?></td><td><?= h($x['cliente']) ?></td><td><?= h($x['os'] ?: '—') ?></td><td><?= h($x['testado_nome']) ?></td></tr>
    <?php endforeach ?>
  </table></div>
  <?php endif ?>

  <?php if (!$totD['total']): ?><div class="card small" style="margin-top:12px">Nenhum equipamento testado de <?= h($dtD($deD)) ?> até <?= h($dtD($ateD)) ?>. Os testes são feitos em Recolhimento → Teste de equipamentos.</div><?php endif ?>

  <h2 id="tipos" style="margin:24px 0 10px">Tipo de cada modelo <?= $nSemTipoD ? '<span class="pill q">' . $nSemTipoD . ' sem tipo</span>' : '' ?></h2>
  <?php if ($todosModD): ?>
  <form method="post" action="<?= $linkD ?>#tipos" class="card">
    <?= csrf_campo() ?>
    <p class="small" style="margin-top:0">Marque uma vez se cada modelo é ONU, Roteador ou ONT: vale para todos os equipamentos daquele modelo, inclusive os já testados. Os que estão em amarelo ainda não foram salvos: o sistema deu um palpite pelo nome; confira e clique em Salvar.</p>
    <div class="tw"><table class="rec rd">
      <thead><tr><th>Modelo</th><th>Tipo</th></tr></thead>
      <?php foreach ($todosModD as $m => $t): $pal = $t === '' ? rec_tipo_palpite($m) : ''; ?>
        <tr class="<?= $t === '' ? 'sug' : '' ?>"><td><?= h($m) ?></td>
          <td><select name="tipo[<?= h($m) ?>]" aria-label="Tipo do modelo <?= h($m) ?>"><option value="">sem tipo</option><?php foreach (REC_TIPOS as $tk => $tn): ?><option value="<?= $tk ?>" <?= ($t ?: $pal) === $tk ? 'selected' : '' ?>><?= h($tn) ?></option><?php endforeach ?></select>
          <?= $pal !== '' ? ' <span class="small">palpite</span>' : '' ?></td></tr>
      <?php endforeach ?>
    </table></div>
    <div class="row" style="margin-top:10px"><button class="pri" name="acao" value="rec_tipos_salvar">Salvar tipos</button></div>
  </form>
  <?php else: ?><div class="card small">Nenhum modelo de equipamento cadastrado ainda. Os modelos aparecem aqui quando o financeiro preenche as O.S de recolhimento.</div><?php endif ?>

<?php elseif ($p === 'rec_comissao'):
    $mesesR = rec_meses();
    $mesR = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['mes'] ?? '')) ? (string)$_GET['mes'] : date('Y-m');
    if (!in_array($mesR, $mesesR, true)) { $mesesR[] = $mesR; rsort($mesesR); }
    $linR = rec_do_mes($mesR);
    $regraR = rec_regra();
    $pesR = rec_por_pessoa($linR);
    $vR3 = fn($r) => (float)($r['valor_fin'] ?: 0) + (float)($r['valor_tec'] ?: 0) + (float)($r['valor_teste'] ?: 0);
    $totR = array_sum(array_map($vR3, $linR));
    $faltaR = array_sum(array_map(fn($r) => $r['pago_em'] === '' ? $vR3($r) : 0, $linR));
    $semTesteR = count(array_filter($linR, fn($r) => $r['testes'] === ''));
    $confR = count(array_filter($linR, fn($r) => $r['conferido']));
    $semValor = count(array_filter($linR, fn($r) => $r['pago_em'] === '' && ($r['valor_fin'] === '' || $r['valor_tec'] === '')));
    $Rr = fn(float $v) => 'R$ ' . brl(number_format($v, 2, '.', ''));
    $linkMes = '?p=rec_comissao&amp;mes=' . h($mesR);
    $modR = rec_por_modelo($linR);
?>
  <div class="topo"><div><h1>Comissão do recolhimento</h1><p class="small">Só o admin e quem tem a permissão "Comissão do recolhimento". Confira cada O.S lançada pelo financeiro, ajuste o valor linha por linha, marque ✔ e registre o mês em que pagou. Paga uma vez só.</p></div>
    <form method="get" class="in"><input type="hidden" name="p" value="rec_comissao"><select name="mes" aria-label="Mês do fechamento" data-auto><?php foreach ($mesesR as $om): ?><option value="<?= h($om) ?>" <?= $om === $mesR ? 'selected' : '' ?>><?= h(mes_nome($om)) ?></option><?php endforeach ?></select><noscript><button>Ver</button></noscript></form></div>
  <form method="post" action="<?= $linkMes ?>" class="card"><?= csrf_campo() ?><input type="hidden" name="acao" value="rec_regra_salvar"><input type="hidden" name="mes" value="<?= h($mesR) ?>">
    <h2>Valor padrão</h2>
    <p class="small" style="margin:0 0 8px">Sugestão que já vem preenchida nas linhas sem valor. Você muda o que precisar linha por linha.</p>
    <div class="row">
      <label>Financeiro (lançou a O.S) R$ <input name="valor_fin" value="<?= h(brl($regraR['valor_fin'])) ?>" size="7" inputmode="decimal"></label>
      <label>Recolhedor R$ <input name="valor_tec" value="<?= h(brl($regraR['valor_tec'])) ?>" size="7" inputmode="decimal"></label>
      <label>Quem testou R$ <input name="valor_teste" value="<?= h(brl($regraR['valor_teste'] ?? '')) ?>" size="7" inputmode="decimal"></label>
      <select name="base" aria-label="Como conta"><option value="eq">por equipamento</option><option value="os" <?= $regraR['base'] === 'os' ? 'selected' : '' ?>>por O.S</option></select>
      <label><input type="checkbox" name="so_funcionando" value="1" <?= $regraR['so_funcionando'] ? 'checked' : '' ?>> recolhedor não recebe O.S sem funcionar</label>
      <label><input type="checkbox" name="sobrescrever" value="1"> trocar também os valores já digitados (não conferidos)</label>
      <label><input type="checkbox" name="pagar_sem_teste" value="1" <?= (int)($regraR['exige_teste'] ?? 1) ? '' : 'checked' ?>> pagar sem esperar o teste (quem lançou e recolhedor recebem; o teste não é pago)</label></div>
    <h2 style="margin-top:14px">Quem faz cada função</h2>
    <p class="small" style="margin:0 0 8px">Cadastre antes quem recebe cada parte. A comissão das O.S ainda não pagas vai para essa pessoa, não importa quem lançou, recolheu ou testou no sistema. Em branco = quem fez no sistema (ou o técnico da O.S no IXC).</p>
    <datalist id="rec-pessoas"><?php foreach (rec_pessoas_nomes() as $pn): ?><option value="<?= h($pn) ?>"><?php endforeach ?></datalist>
    <div class="row">
      <label>Lança a O.S (financeiro) <input name="fixo_fin" value="<?= h($regraR['fixo_fin'] ?? '') ?>" list="rec-pessoas" size="22" placeholder="quem lançou"></label>
      <label>Recolhe <input name="fixo_tec" value="<?= h($regraR['fixo_tec'] ?? '') ?>" list="rec-pessoas" size="22" placeholder="técnico da O.S"></label>
      <label>Testa <input name="fixo_teste" value="<?= h($regraR['fixo_teste'] ?? '') ?>" list="rec-pessoas" size="22" placeholder="quem testou"></label>
    </div>
    <div class="row" style="margin-top:10px"><button class="pri">Salvar e preencher <?= h(mes_nome($mesR)) ?></button></div>
  </form>
  <div class="kpis">
    <div class="kpi forte"><span>Total de <?= h(mes_nome($mesR)) ?></span><b><?= $Rr($totR) ?></b><small><?= count($linR) ?> O.S lançadas</small></div>
    <div class="kpi"><span>Conferidas</span><b class="ok"><?= $confR ?> de <?= count($linR) ?></b><small>marcadas com ✔</small></div>
    <div class="kpi"><span>Falta pagar</span><b class="q"><?= $Rr($faltaR) ?></b><small><?= $semValor ? "$semValor O.S ainda sem valor" : 'sem mês de pagamento' ?></small></div>
  </div>
  <?php if ($pode('recibos.rec')): ?><div class="card row" style="justify-content:space-between"><span><b>Recibo:</b> marque ✔ nas O.S e clique em "Salvar valores e conferência" (lá embaixo). Só as O.S com ✔ entram no recibo.<?= $confR < count($linR) ? ' Faltam ' . (count($linR) - $confR) . ' sem ✔ em ' . h(mes_nome($mesR)) . '.' : '' ?></span>
    <a class="bt" href="?p=recibos&amp;f=1&amp;mes=<?= h($mesR) ?>&amp;o[]=rec" style="background:var(--g-cta);border:0;color:#1c1203;height:42px;display:inline-flex;align-items:center;padding:0 16px;border-radius:12px;font-weight:800">Gerar recibo de <?= h(mes_nome($mesR)) ?> →</a></div><?php endif ?>
  <?php if ($modR): ?><div class="card"><h2>Modelos recolhidos em <?= h(mes_nome($mesR)) ?></h2><div class="row"><?php foreach ($modR as $mn => $mq): ?><span class="pill mu"><?= h($mn) ?>: <?= (int)$mq ?></span><?php endforeach ?></div></div><?php endif ?>
  <?php if ($pesR): ?><div class="rec-pes"><?php foreach ($pesR as $pp): ?>
    <div class="card"><b><?= h($pp['nome']) ?></b><span class="papel"><?= h($pp['papel']) ?></span><span class="tot"><?= $Rr($pp['valor']) ?></span>
      <span class="small"><?= $pp['os'] ?> O.S · <?= $pp['eq'] ?> equipamentos<?= $pp['falta'] > 0 && $pp['falta'] < $pp['valor'] ? ' · falta pagar ' . $Rr($pp['falta']) : ($pp['falta'] <= 0 && $pp['valor'] > 0 ? ' · pago' : '') ?></span>
      <span class="small" style="display:block;margin-top:4px">No recibo: <b><?= $Rr($pp['no_recibo']) ?></b> (<?= $pp['conf'] ?> de <?= $pp['os'] ?> O.S com ✔)<?= $pp['valor'] <= 0 ? ' · <span class="q">sem valor: preencha o valor padrão</span>' : '' ?></span>
      <?php if ($pode('recibos.rec') && trim((string)$pp['nome']) !== '' && $pp['conf'] === 0): ?><span class="small q" style="display:block;margin-top:8px">Para gerar o recibo, marque ✔ nas O.S e clique em "Salvar valores e conferência" lá embaixo.</span>
      <?php elseif ($pode('recibos.rec') && trim((string)$pp['nome']) !== ''): ?><a class="bt" style="margin-top:8px;display:inline-flex;align-items:center;height:38px;padding:0 14px;border-radius:12px;font-weight:800;background:var(--g-cta);border:0;color:#1c1203" href="?p=recibos&amp;f=1&amp;mes=<?= h($mesR) ?>&amp;o[]=rec&amp;g=1&amp;s[]=<?= h(urlencode(recibo_chave((string)$pp['nome']))) ?>" title="Só entram as O.S com ✔ salvas">Gerar recibo</a><?php endif ?></div>
  <?php endforeach ?></div><?php endif ?>
  <form method="post" action="<?= $linkMes ?>" class="card"><?= csrf_campo() ?><input type="hidden" name="mes" value="<?= h($mesR) ?>">
    <h2>Conferência linha por linha</h2>
    <div class="tw"><table class="rec">
      <thead><tr><th>✔</th><th>Cliente</th><th>Equipamentos (modelo)</th><th>Fechou</th><th>Func.</th><th>Quem lançou</th><th>R$ quem lançou</th><th>Recolhedor</th><th>R$ recolhedor</th><th>Quem testou</th><th>R$ teste</th><th>Pago em</th></tr></thead>
      <?php foreach ($linR as $r): $i = (int)$r['id']; $dis = $r['pago_em'] !== '' ? 'disabled' : '';
          [$sf, $st, $ste] = rec_sugestao($r, $regraR); ?>
      <tr><td class="ck"><?php if (!$dis): ?><input type="hidden" name="c[<?= $i ?>][ok]" value="0"><?php endif ?><input type="checkbox" name="c[<?= $i ?>][ok]" value="1" <?= $r['conferido'] ? 'checked' : '' ?> <?= $dis ?> aria-label="Conferido <?= h($r['cliente']) ?>"></td>
        <td><b><?= h($r['cliente']) ?></b><br><span class="small">contrato <?= h($r['contrato']) ?><?= $r['os'] !== '' ? ' · O.S ' . h($r['os']) : '' ?></span></td>
        <td><?php foreach (rec_equipamentos($r) as $e): ?><?= h($e['modelo'] ?: 'sem modelo') ?><br><?php endforeach ?><span class="small"><?= (int)$r['qtd'] ?> equip.</span></td><td class="n"><?= h(rec_dt($r['fechamento'])) ?></td>
        <td><?= $r['funcionando'] === 'SIM' ? '<span class="pill ok">Sim</span>' : '<span class="pill er">Não</span>' ?></td>
        <td class="small"><?= h($r['lancado_nome']) ?></td>
        <td><input class="val" name="c[<?= $i ?>][vf]" value="<?= h(brl($r['valor_fin'])) ?>" placeholder="<?= h(brl($sf)) ?>" inputmode="decimal" <?= $dis ?> aria-label="Valor do financeiro"></td>
        <td class="small"><?= h($r['tecnico']) ?></td>
        <td><input class="val" name="c[<?= $i ?>][vt]" value="<?= h(brl($r['valor_tec'])) ?>" placeholder="<?= h(brl($st)) ?>" inputmode="decimal" <?= $dis ?> aria-label="Valor do recolhedor"></td>
        <td class="small"><?= $r['testes'] === '' ? '<span class="pill q">aguardando teste</span>' : ($r['testes'] === '-' ? '—' : h($r['testado_nome'])) ?></td>
        <td><?php if ($r['testes'] !== '' && $r['testes'] !== '-'): ?><input class="val" name="c[<?= $i ?>][vte]" value="<?= h(brl($r['valor_teste'])) ?>" placeholder="<?= h(brl($ste)) ?>" inputmode="decimal" <?= $dis ?> aria-label="Valor de quem testou"><?php else: ?><input type="hidden" name="c[<?= $i ?>][vte]" value="<?= h(brl($r['valor_teste'])) ?>"><span class="small">—</span><?php endif ?></td>
        <td><?= $r['pago_em'] !== '' ? '<span class="tp pago">' . h(mes_nome($r['pago_em'])) . '</span>' : '<span class="small">—</span>' ?></td></tr>
      <?php endforeach ?>
      <?php if (!$linR): ?><tr><td colspan="12" class="small">Nenhuma O.S fechada em <?= h(mes_nome($mesR)) ?>.</td></tr><?php endif ?>
    </table></div>
    <div class="row" style="margin-top:10px;justify-content:space-between">
      <button name="acao" value="rec_com_salvar">Salvar valores e conferência</button>
      <span class="row"><button class="pri" name="acao" value="rec_pagar">Salvar e marcar conferidas como pagas em</button>
        <select name="pago_em" aria-label="Mês do pagamento"><?php for ($k = -1; $k <= 2; $k++): $om = mes_soma(date('Y-m'), $k); ?><option value="<?= $om ?>" <?= $k === 0 ? 'selected' : '' ?>><?= h(mes_nome($om)) ?></option><?php endfor ?></select></span>
    </div>
    <p class="small">Valor em cinza é a sugestão do valor padrão: só vale depois de salvo (use "Salvar e preencher" acima). Linha corrigida pelo financeiro depois de conferida volta sem ✔ se mudar equipamentos, recolhedor ou funcionando. <?= (int)($regraR['exige_teste'] ?? 1) ? 'O.S <b>aguardando teste</b> não é marcada como paga: ela espera o teste para pagar todo mundo junto' . ($semTesteR ? " ($semTesteR neste mês)" : '') . '. Para pagar sem esperar, marque "pagar sem esperar o teste" no Valor padrão.' : 'Pagando sem esperar o teste: O.S <b>aguardando teste</b> também é marcada como paga (o teste dela não é pago).' ?></p>
  </form>

<?php elseif ($p === 'instalacoes'):
    $mesesI = inst_meses();
    $mesI = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['mes'] ?? '')) ? (string)$_GET['mes'] : date('Y-m');
    if (!in_array($mesI, $mesesI, true)) { $mesesI[] = $mesI; rsort($mesesI); }
    $buscaI = trim((string)($_GET['q'] ?? ''));
    $linI = inst_do_mes($mesI, $buscaI);
    $tecsI = inst_tecnicos();
    $servI = inst_lista('servico');
    $agsI = inst_lista('agenda');
    $edit = $instForm;
    if ($edit === null && ($eid = (int)($_GET['editar'] ?? 0)) && ($er = inst_um($eid)) && $er['pago_em'] === '') {
        $edit = $er + ['id' => $eid];
        $edit['eq'] = array_map(fn($e) => ['mac' => $e['mac'], 'modelo' => $e['modelo']], rec_equipamentos($er));
        $edit['tec'] = array_column($er['tecs'], 'id');
    }
    $abrirForm = $edit !== null || isset($_GET['novo']);
    $edit ??= ['id' => 0];
    // equipamentos recolhidos: começa com 1 linha (pode ficar vazia); "+ Adicionar equipamento" põe mais uma
    $eqForm = array_values((array)($edit['eq'] ?? []));
    if (!isset($edit['linhas_eq'])) $eqForm = array_values(array_filter($eqForm, fn($e) => trim((string)($e['mac'] ?? '')) !== '' || trim((string)($e['modelo'] ?? '')) !== ''));
    $nLinhasEq = max(1, count($eqForm), min(50, (int)($edit['linhas_eq'] ?? 0)));
    while (count($eqForm) < $nLinhasEq) $eqForm[] = ['mac' => '', 'modelo' => ''];
    // técnicos: começa com 1; "+ Adicionar técnico" põe mais um
    $tecForm = array_values(array_map('intval', (array)($edit['tec'] ?? [])));
    if (empty($edit['agendador_id']) && empty($edit['id']) && $instForm === null && count($soAg = inst_lista('agenda', true)) === 1) $edit['agendador_id'] = (int)$soAg[0]['id']; // um só agenda: já vem escolhido
    if (!$tecForm && count($soAtivosI = inst_tecnicos(true)) === 1) $tecForm = [(int)$soAtivosI[0]['id']]; // um técnico só: já vem escolhido
    $nLinhasTec = max(1, count($tecForm), min(INST_MAX_TEC, (int)($edit['linhas_tec'] ?? 0)));
    while (count($tecForm) < $nLinhasTec) $tecForm[] = 0;
    $modelosUsados = rec_modelos_usados();
    $eqI = array_sum(array_map(fn($r) => (int)$r['qtd'], $linI));
    $duplaI = count(array_filter($linI, fn($r) => count($r['tecs']) > 1));
    $vI = fn(string $k) => h((string)($edit[$k] ?? ''));
    $linkMes = '?p=instalacoes&amp;mes=' . h($mesI);
?>
  <div class="topo"><div><h1>Instalações concluídas</h1><p class="small">Lance aqui as O.S de instalação que já foram feitas no IXC, com o tipo de serviço, os técnicos que fizeram, quem agendou e os equipamentos recolhidos na instalação. O sistema não abre nem fecha O.S e não grava nada no IXC: serve só para a comissão.</p></div>
    <a class="bt" href="<?= $linkMes ?>&amp;novo=1#form-inst" style="background:var(--g-cta);border:0;color:#1c1203;height:46px;display:inline-flex;align-items:center;padding:0 18px;border-radius:14px;font-weight:800">+ Lançar O.S de instalação</a></div>
  <form method="get" class="row"><input type="hidden" name="p" value="instalacoes">
    <select name="mes" aria-label="Mês do fechamento" data-auto><?php foreach ($mesesI as $om): ?><option value="<?= h($om) ?>" <?= $om === $mesI ? 'selected' : '' ?>><?= h(mes_nome($om)) ?></option><?php endforeach ?></select>
    <input name="q" value="<?= h($buscaI) ?>" placeholder="Buscar nome, contrato, O.S, técnico ou MAC" aria-label="Buscar"><button>Buscar</button>
    <?php if ($buscaI !== ''): ?><a href="<?= $linkMes ?>">limpar</a><?php endif ?></form>
  <div class="kpis">
    <div class="kpi forte"><span>Instalações em <?= h(mes_nome($mesI)) ?></span><b><?= count($linI) ?></b><small><?= $buscaI !== '' ? 'na busca' : 'pela data de fechamento da O.S' ?></small></div>
    <div class="kpi"><span>Feitas em dupla</span><b><?= $duplaI ?></b><small>2 ou mais técnicos</small></div>
    <div class="kpi"><span>Equipamentos recolhidos</span><b><?= $eqI ?></b><small>nas instalações</small></div>
  </div>
  <?php if (destino() === 'ixc'): $impI = inst_imp_assuntos(); $cfgAI = inst_an_config(); $servPorId = array_column($servI, 'nome', 'id'); ?>
  <div class="card"><h2>Puxar do IXC</h2>
    <p class="small" style="margin:0 0 8px">Traz todas as O.S <b>finalizadas</b> em <?= h(mes_nome($mesI)) ?> com os assuntos abaixo (só leitura, nada é gravado no IXC). As que já estão aqui não repetem. Cada uma entra na Análise da instalação (30 dias). O sistema também puxa sozinho o mês atual a cada 6 horas. Quem agendou e o 2º técnico você completa em "Corrigir".</p>
    <div class="row"><span class="small">Assuntos:</span><?php foreach ($impI as $aid => $sid): ?><span class="pill mu"><?= h(($cfgAI['assuntos'][(string)$aid] ?? '') ?: 'assunto ' . $aid) ?> → <?= h($sid ? ($servPorId[$sid] ?? '?') : 'serviço pelo nome') ?></span><?php endforeach ?><?= $impI ? '' : '<span class="small er">nenhum escolhido</span>' ?>
      <form method="post" action="<?= $linkMes ?>" class="in"><?= csrf_campo() ?><input type="hidden" name="mes" value="<?= h($mesI) ?>"><button class="pri" name="acao" value="inst_imp_puxar" <?= $impI ? '' : 'disabled' ?>>Puxar O.S concluídas de <?= h(mes_nome($mesI)) ?></button></form></div>
    <?php if ($admin): ?><details style="margin-top:10px"><summary>Escolher os assuntos que são instalação</summary>
      <form method="post" action="<?= $linkMes ?>" style="margin-top:8px"><?= csrf_campo() ?><input type="hidden" name="acao" value="inst_imp_cfg">
        <?php if ($cfgAI['assuntos']): ?><div style="columns:340px;column-gap:16px"><?php foreach ($cfgAI['assuntos'] as $aid => $an): $on = isset($impI[(int)$aid]) || isset($impI[(string)$aid]); $sid = (int)($impI[$aid] ?? 0); ?>
          <div style="break-inside:avoid;display:flex;gap:8px;align-items:center;padding:2px 0"><label style="flex:1"><input type="checkbox" name="imp[<?= h((string)$aid) ?>][on]" value="1" <?= $on ? 'checked' : '' ?>> <?= h($an ?: '#' . $aid) ?> <span class="small">(<?= h((string)$aid) ?>)</span></label>
            <select name="imp[<?= h((string)$aid) ?>][servico]" aria-label="Serviço de <?= h($an) ?>"><option value="0">serviço pelo nome</option><?php foreach ($servI as $sv): ?><option value="<?= (int)$sv['id'] ?>" <?= $sid === (int)$sv['id'] ? 'selected' : '' ?>><?= h($sv['nome']) ?></option><?php endforeach ?></select></div>
        <?php endforeach ?></div><?php else: ?><p class="small">Carregue a lista de assuntos do IXC primeiro. Enquanto isso valem os assuntos 11 e 31.</p><?php endif ?>
        <div class="row" style="margin-top:8px"><button class="pri" <?= $cfgAI['assuntos'] ? '' : 'disabled' ?>>Salvar assuntos</button><button name="acao" value="inst_an_assuntos" formnovalidate>Carregar assuntos do IXC</button></div>
      </form></details><?php endif ?>
  </div>
  <?php endif ?>
  <?php if ($abrirForm): ?>
  <form method="post" action="<?= $linkMes ?>" class="card" id="form-inst"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
    <button name="acao" value="inst_salvar" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px">Salvar</button><?php /* Enter salva (não busca) */ ?>
    <input type="hidden" name="r[assunto]" value="<?= $vI('assunto') ?>">
    <h2><?= $edit['id'] ? 'Corrigir O.S de instalação' : 'Lançar O.S de instalação' ?></h2>
    <?php if (!$tecsI): ?><div class="msg">Ainda não tem técnico na lista. Clique em Buscar O.S que o técnico do IXC entra sozinho<?= $admin ? ', ou cadastre em Configurações → Permissões, no fim da página' : ', ou peça ao admin para cadastrar em Configurações' ?>.</div><?php endif ?>
    <div class="rec-form">
      <label>Nº da O.S no IXC<span class="comb"><input name="r[os]" value="<?= $vI('os') ?>" inputmode="numeric" placeholder="ex.: 104532">
        <?php if (destino() === 'ixc'): ?><button name="acao" value="inst_buscar" formnovalidate title="Só lê a O.S no IXC: cliente, contrato, abertura, fechamento e técnico">Buscar O.S</button><?php endif ?></span></label>
      <label>ID do contrato<input name="r[contrato]" value="<?= $vI('contrato') ?>" inputmode="numeric" placeholder="vem da O.S" required></label>
      <label>Nome do cliente<input name="r[cliente]" value="<?= $vI('cliente') ?>" placeholder="vem da O.S" required></label>
      <label>Abertura da O.S<input type="date" name="r[abertura]" value="<?= $vI('abertura') ?>" max="<?= date('Y-m-d') ?>"></label>
      <label>Fechamento da O.S<input type="date" name="r[fechamento]" value="<?= $vI('fechamento') ?>" max="<?= date('Y-m-d') ?>" required></label>
      <label>Tipo de serviço<select name="r[servico_id]" required><option value="">escolha</option><?php foreach ($servI as $sv): if (!$sv['ativo'] && (int)$sv['id'] !== (int)($edit['servico_id'] ?? 0)) continue; ?><option value="<?= (int)$sv['id'] ?>" <?= (int)$sv['id'] === (int)($edit['servico_id'] ?? 0) ? 'selected' : '' ?>><?= h($sv['nome']) ?></option><?php endforeach ?></select></label>
      <label>Quem agendou<select name="r[agendador_id]"><option value="">ninguém / não sei</option><?php foreach ($agsI as $ag): if (!$ag['ativo'] && (int)$ag['id'] !== (int)($edit['agendador_id'] ?? 0)) continue; ?><option value="<?= (int)$ag['id'] ?>" <?= (int)$ag['id'] === (int)($edit['agendador_id'] ?? 0) ? 'selected' : '' ?>><?= h($ag['nome']) ?></option><?php endforeach ?></select></label>
      <div class="larga"><b class="small" style="font-weight:700">Técnicos que fizeram a instalação<?= ($edit['assunto'] ?? '') !== '' ? ' · ' . $vI('assunto') : '' ?></b>
        <div class="rec-eqs"><?php foreach ($tecForm as $n => $tsel): ?>
          <label>Técnico <?= $n + 1 ?><select name="r[tec][<?= $n ?>]" <?= $n === 0 ? 'required' : '' ?>><option value=""><?= $n === 0 ? 'escolha' : 'nenhum' ?></option><?php foreach ($tecsI as $tc): if (!$tc['ativo'] && (int)$tc['id'] !== $tsel) continue; ?><option value="<?= (int)$tc['id'] ?>" <?= (int)$tc['id'] === $tsel ? 'selected' : '' ?>><?= h($tc['nome']) ?></option><?php endforeach ?></select></label>
        <?php endforeach ?></div>
        <?php if (count($tecForm) < INST_MAX_TEC): ?><button id="tec-fim" name="acao" value="inst_mais_tec" formnovalidate formaction="<?= $linkMes ?>#tec-fim">+ Adicionar técnico</button><?php endif ?></div>
      <div class="larga"><b class="small" style="font-weight:700">Equipamentos recolhidos na instalação (se não teve, deixe em branco)</b>
        <div class="rec-eqs"><?php foreach ($eqForm as $n => $e): ?>
          <label>MAC <?= $n + 1 ?><input name="r[eq][<?= $n ?>][mac]" value="<?= h((string)($e['mac'] ?? '')) ?>" placeholder="CCB1822D48C7" autocapitalize="characters"></label>
          <label>Modelo <?= $n + 1 ?><input name="r[eq][<?= $n ?>][modelo]" value="<?= h((string)($e['modelo'] ?? '')) ?>" list="rec-modelos" placeholder="ex.: ONU ZTE F670L"></label>
        <?php endforeach ?></div>
        <datalist id="rec-modelos"><?php foreach ($modelosUsados as $mu): ?><option value="<?= h($mu) ?>"><?php endforeach ?></datalist>
        <button id="eq-fim" name="acao" value="inst_mais" formnovalidate formaction="<?= $linkMes ?>#eq-fim">+ Adicionar equipamento</button></div>
      <label class="larga">Observação<input name="r[obs]" value="<?= $vI('obs') ?>" maxlength="300"></label>
    </div>
    <div class="row" style="margin-top:10px"><button class="pri" name="acao" value="inst_salvar"><?= $edit['id'] ? 'Salvar correção' : 'Salvar O.S' ?></button><a href="<?= $linkMes ?>">Cancelar</a>
      <span class="small">Quem lançou fica gravado. Depois que a comissão é paga, a O.S não muda mais.</span></div>
  </form>
  <?php endif ?>
  <div class="card tw"><table class="rec">
    <thead><tr><th>Cliente</th><th>Contrato</th><th>Serviço</th><th>Abertura O.S</th><th>Fechamento O.S</th><th>Técnicos</th><th>Agendou</th><th>Equipamentos recolhidos</th><th>Lançado por</th><th></th></tr></thead>
    <?php foreach ($linI as $r): ?>
    <tr><td><b><?= h($r['cliente']) ?></b><?php if ($r['os'] !== ''): ?><br><span class="small">O.S <?= h($r['os']) ?><?= $r['assunto'] !== '' ? ' · ' . h($r['assunto']) : '' ?></span><?php endif ?><?php if ($r['obs'] !== ''): ?><br><span class="small"><?= h($r['obs']) ?></span><?php endif ?></td>
      <td class="n"><?= h($r['contrato']) ?></td><td class="small"><?= h($r['servico'] ?: '—') ?></td>
      <td class="n"><?= h(rec_dt($r['abertura']) ?: '—') ?></td><td class="n"><?= h(rec_dt($r['fechamento'])) ?></td>
      <td><?= implode('<br>', array_map(fn($t) => h($t['nome']), $r['tecs'])) ?></td><td class="small"><?= h($r['agendador'] ?: '—') ?></td>
      <td><?php foreach (rec_equipamentos($r) as $e): ?><span class="mac"><?= h($e['mac']) ?></span> <span class="small"><?= h($e['modelo'] ?: 'sem modelo') ?></span><br><?php endforeach ?><?= $r['qtd'] ? '' : '<span class="small">—</span>' ?></td>
      <td class="small"><?= h($r['lancado_nome']) ?></td>
      <td><div class="acoes"><?php if ($r['pago_em'] !== ''): ?><span class="tp pago">pago</span>
        <?php else: ?><a class="bt" href="<?= $linkMes ?>&amp;editar=<?= (int)$r['id'] ?>#form-inst">Corrigir</a>
        <form method="post" action="<?= $linkMes ?>" class="in"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="del" name="acao" value="inst_excluir" title="Excluir esta O.S">Excluir</button></form><?php endif ?></div></td></tr>
    <?php endforeach ?>
    <?php if (!$linI): ?><tr><td colspan="10" class="small">Nenhuma O.S de instalação <?= $buscaI !== '' ? 'nessa busca' : 'fechada em ' . h(mes_nome($mesI)) ?>.</td></tr><?php endif ?>
    <tfoot><tr><td colspan="5">TOTAL</td><td class="n"><?= count($linI) ?> O.S</td><td></td><td class="n"><?= $eqI ?> equip.</td><td colspan="2"></td></tr></tfoot>
  </table></div>

<?php elseif ($p === 'inst_analise'):
    $cfgA = inst_an_config();
    $mesesI = inst_meses();
    $mesI = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['mes'] ?? '')) ? (string)$_GET['mes'] : date('Y-m');
    if (!in_array($mesI, $mesesI, true)) { $mesesI[] = $mesI; rsort($mesesI); }
    $filA = (string)($_GET['sit'] ?? '');
    $todasA = inst_do_mes($mesI);
    $contA = array_fill_keys(array_keys(INST_AN_SIT), 0);
    foreach ($todasA as $r) $contA[$r['an']['sit']]++;
    $semAjA = fn($r) => $r['pago_em'] === '' && ($r['ajudante'] === '' || ($r['ajudante'] === 'S' && !in_array((int)$r['ajudante_id'], array_column($r['tecs'], 'id'), true)) || !$r['tecs']);
    $linA = $filA === 'ajudante' ? array_values(array_filter($todasA, $semAjA))
        : ($filA !== '' ? array_values(array_filter($todasA, fn($r) => $r['an']['sit'] === $filA || ($filA === 'com_os' && in_array($r['an']['sit'], ['analisar', 'pagar', 'nao_pagar'], true)))) : $todasA);
    $nSemAjA = count(array_filter($todasA, $semAjA));
    $tecsAtivosA = inst_tecnicos(true);
    $finalA = $contA['aprovada'] + $contA['analisar'] + $contA['pagar'] + $contA['nao_pagar'];
    $porTecA = inst_an_por_tecnico($todasA);
    $linkMes = '?p=inst_analise&amp;mes=' . h($mesI);
    $pct = fn(int $a, int $b) => $b ? round(100 * $a / $b) . '%' : '—';
    $STA = ['' => 'aberta', 'A' => 'aberta', 'AN' => 'em análise', 'EN' => 'encaminhada', 'AS' => 'assumida', 'AG' => 'agendada', 'DS' => 'deslocamento', 'EX' => 'em execução', 'F' => 'finalizada', 'RAG' => 'reagendar'];
?>
  <div class="topo"><div><h1>Análise da instalação</h1><p class="small">Depois que a O.S de instalação fecha, o cliente fica <?= (int)$cfgA['dias'] ?> dias em observação. O sistema procura no IXC (só leitura) O.S novas desse cliente no período. Sem O.S: instalação aprovada e a comissão pode ser paga. Com O.S: a comissão fica segurada até você decidir aqui.</p></div>
    <div class="row"><form method="get" class="in"><input type="hidden" name="p" value="inst_analise"><select name="mes" aria-label="Mês do fechamento da instalação" data-auto><?php foreach ($mesesI as $om): ?><option value="<?= h($om) ?>" <?= $om === $mesI ? 'selected' : '' ?>><?= h(mes_nome($om)) ?></option><?php endforeach ?></select><noscript><button>Ver</button></noscript></form>
    <?php if (destino() === 'ixc'): ?><form method="post" action="<?= $linkMes ?>" class="in"><?= csrf_campo() ?><input type="hidden" name="mes" value="<?= h($mesI) ?>"><button class="pri" name="acao" value="inst_an_consultar" title="Só lê as O.S no IXC. O sistema também consulta sozinho a cada 6 horas.">Consultar IXC agora</button></form><?php endif ?></div></div>
  <div class="kpis">
    <div class="kpi"><span>Em observação</span><b class="q"><?= $contA['observacao'] + $contA['verificar'] ?></b><small>dentro dos <?= (int)$cfgA['dias'] ?> dias</small></div>
    <div class="kpi"><span>Aprovadas</span><b class="ok"><?= $contA['aprovada'] ?></b><small>sem O.S no período</small></div>
    <div class="kpi"><span>Teve O.S, falta decidir</span><b class="er"><?= $contA['analisar'] ?></b><small>comissão segurada</small></div>
    <div class="kpi forte"><span>Instalações sem retorno</span><b><?= $pct($contA['aprovada'], $finalA) ?></b><small><?= $finalA ?> com resultado em <?= h(mes_nome($mesI)) ?></small></div>
  </div>
  <div class="row navv"><?php foreach (['' => 'Todas', 'observacao' => 'Em observação', 'com_os' => 'Teve O.S', 'analisar' => 'Falta decidir', 'aprovada' => 'Aprovadas', 'nao_pagar' => 'Não pagar', 'ajudante' => "Falta informar ajudante ($nSemAjA)"] as $fk => $ft): ?>
    <a class="bt<?= $filA === $fk ? ' pri' : '' ?>" href="<?= $linkMes ?><?= $fk !== '' ? '&amp;sit=' . $fk : '' ?>"><?= h($ft) ?></a><?php endforeach ?></div>
  <div class="card tw"><table class="rec">
    <thead><tr><th>Cliente</th><th>Técnicos</th><th>Fechou</th><th>Observa até</th><th>Situação</th><th>O.S depois da instalação</th><th>Decisão</th></tr></thead>
    <?php foreach ($linA as $r): $an = $r['an']; $i = (int)$r['id']; ?>
    <tr><td><b><?= h($r['cliente']) ?></b><br><span class="small">contrato <?= h($r['contrato']) ?><?= $r['os'] !== '' ? ' · O.S ' . h($r['os']) : '' ?><?= $r['servico'] !== '' ? ' · ' . h($r['servico']) : '' ?></span></td>
      <td><?php $ajId = $r['ajudante'] === 'S' && in_array((int)$r['ajudante_id'], array_column($r['tecs'], 'id'), true) ? (int)$r['ajudante_id'] : 0; ?>
        <?php foreach ($r['tecs'] as $t): ?><?= h($t['nome']) ?><?= (int)$t['id'] === $ajId ? ' <span class="small">(ajudante)</span>' : '' ?><br><?php endforeach ?>
        <?php if (!$r['tecs']): ?><span class="small er"><?= h($r['ixc_tecnico'] !== '' ? "No IXC: {$r['ixc_tecnico']} (não é técnico)" : 'Sem técnico') ?></span><br><?php endif ?>
        <?php if ($r['pago_em'] === ''): $ajSel = $r['ajudante'] === 'N' ? 'N' : (string)$ajId; ?>
        <form method="post" action="<?= $linkMes ?><?= $filA !== '' ? '&amp;sit=' . h($filA) : '' ?>" style="display:grid;gap:4px;margin-top:4px;min-width:170px"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= $i ?>"><input type="hidden" name="acao" value="inst_ajudante">
          <?php if (!$r['tecs']): ?><select name="tecnico" aria-label="Técnico que fez" required><option value="">técnico que fez…</option><?php foreach ($tecsAtivosA as $t): ?><option value="<?= (int)$t['id'] ?>"><?= h($t['nome']) ?></option><?php endforeach ?></select><?php endif ?>
          <select name="ajudante" aria-label="Ajudante"><option value="" <?= $ajSel === '' || $ajSel === '0' ? 'selected' : '' ?>>ajudante: não informado</option><option value="N" <?= $ajSel === 'N' ? 'selected' : '' ?>>sem ajudante</option>
            <?php foreach ($tecsAtivosA as $t): if ($ajId !== (int)$t['id'] && in_array((int)$t['id'], array_column($r['tecs'], 'id'), true)) continue; ?><option value="<?= (int)$t['id'] ?>" <?= $ajSel === (string)$t['id'] ? 'selected' : '' ?>>ajudante: <?= h($t['nome']) ?></option><?php endforeach ?></select>
          <button>Salvar</button></form>
        <?php endif ?></td>
      <td class="n"><?= h(rec_dt($r['fechamento'])) ?></td><td class="n"><?= h(rec_dt($an['fim'])) ?></td>
      <td><span class="pill <?= $an['classe'] ?>"><?= h($an['rotulo']) ?></span>
        <?php if ($r['an_verif'] !== ''): ?><br><span class="small">IXC consultado <?= h(rec_dt($r['an_verif']) . substr($r['an_verif'], 10, 6)) ?></span><?php endif ?>
        <?php if ($r['an_erro'] !== ''): ?><br><span class="small er"><?= h($r['an_erro']) ?></span><?php endif ?></td>
      <td><?php foreach ($an['todas'] as $o): $conta = in_array($o, $an['os'], true); $dd = (int)(new DateTimeImmutable(substr($r['fechamento'], 0, 10)))->diff(new DateTimeImmutable($o['abertura']))->days; ?>
        <div class="<?= $conta ? '' : 'small' ?>" style="margin-bottom:4px"><b>O.S <?= h($o['id']) ?></b> · <?= h($o['assunto'] ?: 'sem assunto') ?><br>
          <span class="small">aberta <?= h(rec_dt($o['abertura'])) ?> (<?= $dd ?> dia<?= $dd === 1 ? '' : 's' ?> depois) · <?= h($STA[$o['status']] ?? $o['status']) ?><?= $conta ? '' : ' · não conta' ?><?= $o['msg'] !== '' ? '<br>' . h($o['msg']) : '' ?></span></div>
        <?php endforeach ?><?= $an['todas'] ? '' : '<span class="small">' . ($r['an_verif'] === '' ? 'ainda não consultado' : 'nenhuma') . '</span>' ?></td>
      <td><?php if ($an['sit'] === 'fora'): ?><span class="small">fechada antes de <?= h(rec_dt($cfgA['desde'])) ?></span>
        <?php elseif ($r['pago_em'] !== ''): ?><span class="tp pago">pago <?= h(mes_nome($r['pago_em'])) ?></span><?= $r['an_motivo'] !== '' ? '<br><span class="small">' . h($r['an_motivo']) . '</span>' : '' ?>
        <?php elseif (in_array($an['sit'], ['pagar', 'nao_pagar'], true)): ?><span class="small"><?= h($r['an_por']) ?> em <?= h(rec_dt($r['an_em'])) ?><?= $r['an_motivo'] !== '' ? '<br>' . h($r['an_motivo']) : '' ?></span>
          <form method="post" action="<?= $linkMes ?>" class="in"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= $i ?>"><input type="hidden" name="decisao" value=""><button name="acao" value="inst_an_decidir">Desfazer</button></form>
        <?php elseif ($an['sit'] === 'analisar'): ?><form method="post" action="<?= $linkMes ?>" style="display:grid;gap:6px;min-width:220px"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= $i ?>"><input type="hidden" name="acao" value="inst_an_decidir">
          <input name="motivo" placeholder="Motivo (obrigatório para não pagar)" aria-label="Motivo" maxlength="300">
          <span class="row"><button name="decisao" value="pagar" title="A O.S não foi culpa da instalação">Pagar comissão</button><button class="del" name="decisao" value="nao_pagar" title="Problema da instalação: técnicos não recebem">Não pagar</button></span></form>
        <?php else: ?><span class="small">—</span><?php endif ?></td></tr>
    <?php endforeach ?>
    <?php if (!$linA): ?><tr><td colspan="7" class="small">Nenhuma instalação <?= $filA !== '' ? 'nessa situação' : 'fechada' ?> em <?= h(mes_nome($mesI)) ?>.</td></tr><?php endif ?>
  </table></div>
  <div class="card"><h2>Qualidade por técnico em <?= h(mes_nome($mesI)) ?></h2>
    <div class="tw"><table class="rec">
      <thead><tr><th>Técnico</th><th>Instalações</th><th>Aprovadas (sem O.S)</th><th>Teve O.S</th><th>Não pagas</th><th>Em observação</th><th>Sem retorno</th></tr></thead>
      <?php foreach ($porTecA as $t): $fin = $t['aprovada'] + $t['com_os']; ?>
      <tr><td><b><?= h($t['nome']) ?></b></td><td class="n"><?= $t['inst'] ?></td><td class="n"><?= $t['aprovada'] ?></td><td class="n"><?= $t['com_os'] ? '<b class="er">' . $t['com_os'] . '</b>' : '0' ?></td><td class="n"><?= $t['nao_pagar'] ?></td><td class="n"><?= $t['obs'] ?></td><td class="n"><b><?= $pct($t['aprovada'], $fin) ?></b></td></tr>
      <?php endforeach ?>
      <?php if (!$porTecA): ?><tr><td colspan="7" class="small">Sem instalações na regra em <?= h(mes_nome($mesI)) ?>.</td></tr><?php endif ?>
    </table></div>
    <p class="small">"Sem retorno" conta só as instalações que já têm resultado (aprovadas ou com O.S). Em dupla, a instalação conta para os dois.</p>
  </div>
  <?php if ($admin): ?>
  <form method="post" action="<?= $linkMes ?>" class="card"><?= csrf_campo() ?><input type="hidden" name="acao" value="inst_an_cfg">
    <h2>Regra da análise (só admin)</h2>
    <div class="row"><label>Dias de observação <input name="dias" type="number" min="1" max="180" value="<?= (int)$cfgA['dias'] ?>" style="width:80px"></label>
      <label>Vale para instalações fechadas a partir de <input name="desde" type="date" value="<?= h($cfgA['desde']) ?>"></label></div>
    <p class="small" style="margin:10px 0 6px"><b>Assuntos de O.S que contam</b> (marcado = segura a comissão). Marque só os tipos que mostram problema da instalação (ex.: sem conexão, lentidão, sinal alto). Os outros, como pós-venda, auditoria pós-instalação e financeiro, ficam de fora. Tipo novo no IXC não conta até ser marcado.</p>
    <?php if ($cfgA['assuntos']): $assOrd = $cfgA['assuntos']; uksort($assOrd, fn($x, $y) => [!inst_an_assunto_conta((string)$x, $cfgA), $assOrd[$x]] <=> [!inst_an_assunto_conta((string)$y, $cfgA), $assOrd[$y]]); ?>
    <p class="small" style="margin:0 0 6px">Hoje contam: <b><?= h(implode(', ', array_filter(array_map(fn($k) => inst_an_assunto_conta((string)$k, $cfgA) ? ($cfgA['assuntos'][$k] ?: '#' . $k) : '', array_keys($cfgA['assuntos'])))) ?: 'nenhum') ?></b></p>
    <div style="columns:260px;column-gap:16px"><?php foreach ($assOrd as $aid => $an): ?>
      <label style="display:block;break-inside:avoid;padding:2px 0"><input type="checkbox" name="conta[<?= h((string)$aid) ?>]" value="1" <?= inst_an_assunto_conta((string)$aid, $cfgA) ? 'checked' : '' ?>> <?= h($an ?: '#' . $aid) ?> <span class="small">(<?= h((string)$aid) ?>)</span></label>
    <?php endforeach ?></div><?php else: ?><p class="small">Nenhum assunto carregado ainda: por enquanto todas as O.S contam. Clique em "Carregar assuntos do IXC".</p><?php endif ?>
    <div class="row" style="margin-top:10px"><button class="pri">Salvar regra</button><?php if ($cfgA['assuntos']): ?><button name="limpar" value="1">Desmarcar todos</button><?php endif ?>
      <?php if (destino() === 'ixc'): ?><button name="acao" value="inst_an_assuntos" formnovalidate>Carregar assuntos do IXC</button><?php endif ?></div>
  </form>
  <?php endif ?>

<?php elseif ($p === 'inst_rank'):
    // ---- melhores técnicos: ranking com instalações, retornos (análise) e comissão ----
    $mesHoje = date('Y-m');
    $mesesI = inst_meses();
    $perR = (string)($_GET['per'] ?? $mesHoje);
    if (!in_array($perR, ['3m', '6m'], true) && !(preg_match('/^\d{4}-\d{2}$/', $perR) && $perR <= $mesHoje)) $perR = $mesHoje;
    if (preg_match('/^\d{4}-\d{2}$/', $perR) && !in_array($perR, $mesesI, true)) { $mesesI[] = $perR; rsort($mesesI); }
    $porR = in_array($_GET['por'] ?? '', ['pontos', 'inst', 'qual', 'valor'], true) ? (string)$_GET['por'] : 'pontos';
    $verValR = $pode('inst.com');
    if ($porR === 'valor' && !$verValR) $porR = 'pontos';
    $mesesR = rank_meses($perR);
    $linR = [];
    foreach ($mesesR as $m) array_push($linR, ...inst_do_mes($m));
    $tecR = rank_tecnicos($linR);
    foreach (rank_recolhimentos($mesesR, $tecR) as $tid => $n) $tecR[$tid]['rec'] = $n;
    $listaR = rank_ordenar($tecR, $porR);
    // 6 meses até o fim do período, para o quadro mês a mês
    $mesesG = array_map(fn($i) => mes_soma(end($mesesR), $i), range(-5, 0));
    $porMesR = [];
    foreach ($mesesG as $m) foreach (rank_tecnicos(inst_do_mes($m)) as $tid => $t) { $porMesR[$tid][$m] = $t['inst']; $porMesR[$tid]['nome'] = $t['nome']; }
    $nomePer = $perR === '3m' ? 'últimos 3 meses' : ($perR === '6m' ? 'últimos 6 meses' : mes_nome($perR));
    $totInst = count($linR);
    $finR = $retR = $obsR = 0;
    foreach ($linR as $r) {
        $s = $r['an']['sit'] ?? 'fora';
        if (in_array($s, ['aprovada', 'analisar', 'pagar', 'nao_pagar'], true)) $finR++;
        if (in_array($s, ['analisar', 'nao_pagar'], true)) $retR++;
        if (in_array($s, ['observacao', 'verificar'], true)) $obsR++;
    }
    $valR = array_sum(array_column($tecR, 'valor'));
    $servR = [];
    foreach ($tecR as $t) foreach ($t['serv'] as $sv => $n) $servR[$sv] = ($servR[$sv] ?? 0) + $n;
    arsort($servR);
    $Rr = fn(float $v) => 'R$ ' . brl(number_format($v, 2, '.', ''));
    $pctR = fn(?float $v) => $v === null ? '—' : round($v * 100) . '%';
    $corQ = fn(?float $v) => $v === null ? 'mu' : ($v >= .9 ? 'ok' : ($v >= .75 ? 'q' : 'er'));
    $lnkR = fn(array $mais) => '?' . h(http_build_query(array_merge(['p' => 'inst_rank', 'per' => $perR, 'por' => $porR], $mais)));
    $valorDe = fn(array $t) => match ($porR) { 'inst' => $t['inst'], 'valor' => $t['valor'], 'qual' => $t['sem_ret'] ?? 0, default => max(0, $t['pontos']) };
    $mxR = max([0.0001, ...array_map(fn($t) => (float)$valorDe($t), $listaR)]);
    $numR = fn(array $t) => match ($porR) { 'inst' => (string)$t['inst'], 'valor' => $Rr($t['valor']), 'qual' => $pctR($t['sem_ret']), default => (string)$t['pontos'] };
    $rotR = ['pontos' => 'pontos', 'inst' => 'instalações', 'qual' => 'sem retorno', 'valor' => 'de comissão'][$porR];
    $mxMes = max([1, ...array_map(fn($x) => max([0, ...array_filter($x, 'is_int')]), $porMesR)]);
?>
  <div class="topo">
    <div><h1>Melhores técnicos</h1><p class="small">Ranking pelas instalações concluídas (lançadas ou puxadas do IXC) e pela Análise da instalação. <b>Pontos = 1 por instalação − <?= RANK_PESO_RETORNO ?> por retorno.</b> Retorno é a instalação que teve O.S que conta nos <?= (int)inst_an_config()['dias'] ?> dias seguintes e que você não liberou com "Pagar comissão". Em dupla, conta para os dois.</p></div>
    <form method="get" class="row"><input type="hidden" name="p" value="inst_rank"><input type="hidden" name="por" value="<?= h($porR) ?>">
      <select name="per" aria-label="Período" data-auto><?php foreach ($mesesI as $om): ?><option value="<?= h($om) ?>" <?= $om === $perR ? 'selected' : '' ?>><?= h(mes_nome($om)) ?><?= $om === $mesHoje ? ' (até hoje)' : '' ?></option><?php endforeach ?>
        <option value="3m" <?= $perR === '3m' ? 'selected' : '' ?>>Últimos 3 meses</option><option value="6m" <?= $perR === '6m' ? 'selected' : '' ?>>Últimos 6 meses</option></select>
      <noscript><button>Ver</button></noscript></form>
  </div>

  <section class="dh-kpis" aria-label="Resumo do período">
    <div class="kpi forte"><span>Instalações</span><b><?= $totInst ?></b><small><?= h(implode(' · ', array_map(fn($k, $v) => "$v " . mb_strtolower($k), array_keys(array_slice($servR, 0, 3, true)), array_slice($servR, 0, 3)))) ?: h($nomePer) ?></small></div>
    <div class="kpi"><span>Técnicos que instalaram</span><b><?= count($tecR) ?></b><small class="small"><?= count($tecR) ? round($totInst / count($tecR), 1) . ' instalações por técnico' : '—' ?></small></div>
    <div class="kpi"><span>Sem retorno</span><b class="<?= $corQ($finR ? ($finR - $retR) / $finR : null) ?>"><?= $pctR($finR ? ($finR - $retR) / $finR : null) ?></b><small class="small"><?= $finR ?> com resultado · <?= $obsR ?> ainda em observação</small></div>
    <div class="kpi"><span>Retornos</span><b class="<?= $retR ? 'er' : 'ok' ?>"><?= $retR ?></b><small class="small">teve O.S e não foi liberada</small></div>
    <?php if ($verValR): ?><div class="kpi"><span>Comissão dos técnicos</span><b class="dh-r"><?= $Rr($valR) ?></b><small class="small">valores lançados em Comissões</small></div><?php endif ?>
  </section>

  <?php if ($listaR): ?>
  <section class="rk-podio" aria-label="Pódio">
    <?php foreach (array_slice($listaR, 0, 3) as $i => $t): ?>
    <div class="rk-p rk-p<?= $i + 1 ?>"><div class="rk-med"><?= $i + 1 ?>º</div>
      <b class="rk-nm"><?= h($t['nome']) ?></b>
      <div class="rk-big"><?= h($numR($t)) ?> <small><?= h($rotR) ?></small></div>
      <div class="rk-det"><span><?= $t['inst'] ?> instalaç<?= $t['inst'] === 1 ? 'ão' : 'ões' ?></span><span class="dh-chip <?= $corQ($t['sem_ret']) ?>"><?= $pctR($t['sem_ret']) ?> sem retorno</span><?= $t['retorno'] ? '<span class="dh-chip er">' . $t['retorno'] . ' retorno' . ($t['retorno'] === 1 ? '' : 's') . '</span>' : '' ?><?= $verValR && $porR !== 'valor' ? '<span>' . $Rr($t['valor']) . '</span>' : '' ?></div></div>
    <?php endforeach ?>
  </section>
  <?php endif ?>

  <section class="card dh-card">
    <h2>Ranking · <?= h($nomePer) ?>
      <span class="dh-seg"><?php foreach (['pontos' => 'Geral (pontos)', 'inst' => 'Mais instalações', 'qual' => 'Menos retorno'] + ($verValR ? ['valor' => 'Comissão'] : []) as $k => $tx): ?><a href="<?= $lnkR(['por' => $k]) ?>"<?= $porR === $k ? ' aria-current="true"' : '' ?>><?= $tx ?></a><?php endforeach ?></span></h2>
    <div class="dh-rank">
    <?php foreach ($listaR as $i => $t): $det = [];
        foreach (array_slice($t['serv'], 0, 3, true) as $sv => $n) $det[] = "$n " . mb_strtolower($sv);
        if ($t['dupla']) $det[] = $t['dupla'] . ' em dupla';
        if ($t['ajudante']) $det[] = $t['ajudante'] . ' como ajudante';
        if ($t['rec']) $det[] = $t['rec'] . ' recolhimento' . ($t['rec'] === 1 ? '' : 's');
        $clB = $porR === 'qual' ? $corQ($t['sem_ret']) : 'v'; ?>
      <div class="dh-rk"><div class="pos"><?= $i + 1 ?>º</div>
        <div><div class="nm"><?= h($t['nome']) ?><?= $t['ativo'] ? '' : ' <span class="pill mu">inativo</span>' ?> <small><?= h(implode(' · ', $det)) ?></small></div>
          <div class="dh-bar <?= $clB === 'q' ? 'mid' : ($clB === 'er' ? 'low' : $clB) ?>"><i style="width:<?= round(max(0, (float)$valorDe($t)) / $mxR * 100) ?>%"></i></div>
          <div class="rk-chips"><span class="dh-chip <?= $corQ($t['sem_ret']) ?>"><?= $pctR($t['sem_ret']) ?> sem retorno</span>
            <?= $t['retorno'] ? '<span class="dh-chip er">' . $t['retorno'] . ' retorno' . ($t['retorno'] === 1 ? '' : 's') . ($t['nao_pagar'] ? ' · ' . $t['nao_pagar'] . ' não pago' . ($t['nao_pagar'] === 1 ? '' : 's') : '') . '</span>' : '' ?>
            <?= $t['pagar'] ? '<span class="dh-chip ok">' . $t['pagar'] . ' O.S liberada' . ($t['pagar'] === 1 ? '' : 's') . '</span>' : '' ?>
            <?= $t['obs'] ? '<span class="dh-chip q">' . $t['obs'] . ' em observação</span>' : '' ?></div></div>
        <div class="num"><b><?= h($numR($t)) ?></b><span class="small"><?= h($rotR) ?></span></div></div>
    <?php endforeach ?>
    <?php if (!$listaR): ?><p class="small">Nenhuma instalação com técnico em <?= h($nomePer) ?>.</p><?php endif ?>
    </div>
  </section>

  <?php if ($listaR): ?>
  <div class="card"><h2>Números de cada técnico · <?= h($nomePer) ?></h2>
    <div class="tw"><table class="rec">
      <thead><tr><th>#</th><th>Técnico</th><th>Pontos</th><th>Instalações</th><?php foreach (array_keys($servR) as $sv): ?><th><?= h(mb_convert_case(mb_strtolower($sv), MB_CASE_TITLE)) ?></th><?php endforeach ?><th>Em dupla</th><th>Como ajudante</th><th>Aprovadas</th><th>Retornos</th><th>Em observação</th><th>Sem retorno</th><th>Recolhimentos</th><?= $verValR ? '<th>Comissão</th>' : '' ?></tr></thead>
      <?php foreach ($listaR as $i => $t): ?>
      <tr><td class="n"><?= $i + 1 ?>º</td><td><b><?= h($t['nome']) ?></b></td><td class="n"><b><?= $t['pontos'] ?></b></td><td class="n"><?= $t['inst'] ?></td>
        <?php foreach (array_keys($servR) as $sv): ?><td class="n"><?= $t['serv'][$sv] ?? 0 ?></td><?php endforeach ?>
        <td class="n"><?= $t['dupla'] ?></td><td class="n"><?= $t['ajudante'] ?></td><td class="n"><?= $t['aprovada'] ?></td><td class="n"><?= $t['retorno'] ? '<b class="er">' . $t['retorno'] . '</b>' : '0' ?></td><td class="n"><?= $t['obs'] ?></td>
        <td class="n"><span class="dh-chip <?= $corQ($t['sem_ret']) ?>"><?= $pctR($t['sem_ret']) ?></span></td><td class="n"><?= $t['rec'] ?></td><?= $verValR ? '<td class="n">' . $Rr($t['valor']) . '</td>' : '' ?></tr>
      <?php endforeach ?>
    </table></div>
    <p class="small">"Sem retorno" conta só as instalações que já passaram pela análise (aprovadas ou com O.S). As que ainda estão nos <?= (int)inst_an_config()['dias'] ?> dias de observação entram nos pontos e não pesam até sair o resultado. Recolhimentos só aparecem aqui, não dão pontos.</p>
  </div>

  <div class="card"><h2>Instalações mês a mês</h2>
    <div class="tw"><table class="rec rk-mes">
      <thead><tr><th>Técnico</th><?php foreach ($mesesG as $m): ?><th><?= h(substr(MESES_PT[(int)substr($m, 5)], 0, 3) . '/' . substr($m, 2, 2)) ?><?= $m === $mesHoje ? '*' : '' ?></th><?php endforeach ?><th>Total</th></tr></thead>
      <?php $ordM = $porMesR; uasort($ordM, fn($a, $b) => [array_sum(array_filter($b, 'is_int')), $a['nome']] <=> [array_sum(array_filter($a, 'is_int')), $b['nome']]);
        foreach ($ordM as $x): ?>
      <tr><td><b><?= h($x['nome']) ?></b></td><?php foreach ($mesesG as $m): $n = $x[$m] ?? 0; ?><td class="n" style="background:rgba(37,99,235,<?= $n ? round(.08 + .5 * $n / $mxMes, 2) : 0 ?>)"><?= $n ?: '' ?></td><?php endforeach ?><td class="n"><b><?= array_sum(array_filter($x, 'is_int')) ?></b></td></tr>
      <?php endforeach ?>
    </table></div>
    <?php if (in_array($mesHoje, $mesesG, true)): ?><p class="small">* mês atual, até hoje.</p><?php endif ?>
  </div>
  <?php endif ?>

<?php elseif ($p === 'gerente'):
    // ---- índice do gerente de operações (bônus) ----
    require __DIR__ . '/../../lib/gerente_tela.php';
?>
<?php elseif ($p === 'inst_comissao'):
    $mesesI = inst_meses();
    $mesI = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['mes'] ?? '')) ? (string)$_GET['mes'] : date('Y-m');
    if (!in_array($mesI, $mesesI, true)) { $mesesI[] = $mesI; rsort($mesesI); }
    $linI = inst_do_mes($mesI);
    $servI = inst_servicos_por_id();
    $porPes = inst_por_pessoa($linI);
    $somaV = fn(array $r) => array_sum(array_map(fn($t) => (float)($t['valor'] ?: 0), $r['tecs'])) + ($r['agendador_id'] ? (float)($r['valor_agenda'] ?: 0) : 0);
    $totI = array_sum(array_map($somaV, $linI));
    $faltaI = array_sum(array_map(fn($r) => $r['pago_em'] === '' ? $somaV($r) : 0, $linI));
    $confI = count(array_filter($linI, fn($r) => $r['conferido']));
    $semValorI = count(array_filter($linI, fn($r) => $r['pago_em'] === '' && (in_array('', array_column($r['tecs'], 'valor'), true) || ($r['agendador_id'] && $r['valor_agenda'] === ''))));
    $Rr = fn(float $v) => 'R$ ' . brl(number_format($v, 2, '.', ''));
    $linkMes = '?p=inst_comissao&amp;mes=' . h($mesI);
?>
  <div class="topo"><div><h1>Comissão da instalação</h1><p class="small">Só o admin e quem tem a permissão "Comissões da instalação". Coloque o valor de cada técnico em cada O.S (feita em dupla: um valor para cada um) e o de quem agendou, marque ✔ e registre o mês em que pagou. No fim, o total de cada pessoa. Paga uma vez só.</p></div>
    <form method="get" class="in"><input type="hidden" name="p" value="inst_comissao"><select name="mes" aria-label="Mês do fechamento" data-auto><?php foreach ($mesesI as $om): ?><option value="<?= h($om) ?>" <?= $om === $mesI ? 'selected' : '' ?>><?= h(mes_nome($om)) ?></option><?php endforeach ?></select><noscript><button>Ver</button></noscript></form></div>
  <form method="post" action="<?= $linkMes ?>" class="card"><?= csrf_campo() ?><input type="hidden" name="acao" value="inst_servicos_salvar"><input type="hidden" name="mes" value="<?= h($mesI) ?>">
    <h2>Valor padrão por tipo de serviço</h2>
    <p class="small" style="margin:0 0 8px">Sugestão que já vem preenchida nas O.S sem valor, conforme o serviço. Você muda o que precisar O.S por O.S. Em branco: sem sugestão.</p>
    <div class="tw"><table class="rec">
      <thead><tr><th>Serviço</th><th>Técnico sozinho R$</th><th>Cada técnico em dupla R$</th><th>Quem agendou R$</th><th></th></tr></thead>
      <?php foreach ($servI as $sv): $si = (int)$sv['id']; ?>
      <tr><td><b><?= h($sv['nome']) ?></b><?= $sv['ativo'] ? '' : ' <span class="pill er">escondido</span>' ?></td>
        <td><input class="val" name="sv[<?= $si ?>][um]" value="<?= h(brl($sv['valor_um'])) ?>" inputmode="decimal" aria-label="Técnico sozinho em <?= h($sv['nome']) ?>"></td>
        <td><input class="val" name="sv[<?= $si ?>][dupla]" value="<?= h(brl($sv['valor_dupla'])) ?>" placeholder="igual" inputmode="decimal" aria-label="Cada técnico em dupla em <?= h($sv['nome']) ?>"></td>
        <td><input class="val" name="sv[<?= $si ?>][agenda]" value="<?= h(brl($sv['valor_agenda'])) ?>" inputmode="decimal" aria-label="Quem agendou em <?= h($sv['nome']) ?>"></td>
        <td><button form="sv-at-<?= $si ?>" title="<?= $sv['ativo'] ? 'Tirar da lista de serviços' : 'Mostrar de novo' ?>"><?= $sv['ativo'] ? 'Esconder' : 'Mostrar' ?></button></td></tr>
      <?php endforeach ?>
    </table></div>
    <div class="row" style="margin-top:10px">
      <label><input type="checkbox" name="sobrescrever" value="1"> trocar também os valores já digitados (não conferidos)</label>
      <button class="pri">Salvar e preencher <?= h(mes_nome($mesI)) ?></button></div>
  </form>
  <?php foreach ($servI as $sv): ?><form method="post" action="<?= $linkMes ?>" id="sv-at-<?= (int)$sv['id'] ?>" class="in" hidden><?= csrf_campo() ?><input type="hidden" name="acao" value="inst_lista_ativo"><input type="hidden" name="tipo" value="servico"><input type="hidden" name="id" value="<?= (int)$sv['id'] ?>"></form><?php endforeach ?>
  <form method="post" action="<?= $linkMes ?>" class="row" style="margin:-4px 0 14px"><?= csrf_campo() ?><input type="hidden" name="acao" value="inst_lista_novo"><input type="hidden" name="tipo" value="servico"><input name="nome" placeholder="NOVO TIPO DE SERVIÇO" required aria-label="Novo tipo de serviço"><button>Adicionar serviço</button></form>
  <div class="kpis">
    <div class="kpi forte"><span>Total de <?= h(mes_nome($mesI)) ?></span><b><?= $Rr($totI) ?></b><small><?= count($linI) ?> instalações</small></div>
    <div class="kpi"><span>Conferidas</span><b class="ok"><?= $confI ?> de <?= count($linI) ?></b><small>marcadas com ✔</small></div>
    <div class="kpi"><span>Falta pagar</span><b class="q"><?= $Rr($faltaI) ?></b><small><?= $semValorI ? "$semValorI O.S com alguém sem valor" : 'sem mês de pagamento' ?></small></div>
  </div>
  <form method="post" action="<?= $linkMes ?>" class="card"><?= csrf_campo() ?><input type="hidden" name="mes" value="<?= h($mesI) ?>">
    <h2>Valor por O.S e por pessoa</h2>
    <div class="tw"><table class="rec">
      <thead><tr><th>✔</th><th>Cliente</th><th>Serviço</th><th>Fechou</th><th>Técnicos e valor de cada um</th><th>Quem agendou</th><th>Total da O.S</th><th>Pago em</th></tr></thead>
      <?php foreach ($linI as $r): $i = (int)$r['id']; $dis = $r['pago_em'] !== '' ? 'disabled' : ''; [$sugT, $sugA] = inst_sugestao($r, $servI); ?>
      <?php $an = $r['an']; $segura = $r['pago_em'] === '' && !$an['libera']; $disT = $dis ?: ($r['pago_em'] === '' && $an['zera'] ? 'disabled' : ''); ?>
      <tr><td class="ck"><?php if (!$dis): ?><input type="hidden" name="c[<?= $i ?>][ok]" value="0"><?php endif ?><input type="checkbox" name="c[<?= $i ?>][ok]" value="1" <?= $r['conferido'] ? 'checked' : '' ?> <?= $dis ?: ($segura ? 'disabled' : '') ?> <?= $segura ? 'title="Segurada pela análise da instalação"' : '' ?> aria-label="Conferido <?= h($r['cliente']) ?>"></td>
        <td><b><?= h($r['cliente']) ?></b><br><span class="small">contrato <?= h($r['contrato']) ?><?= $r['os'] !== '' ? ' · O.S ' . h($r['os']) : '' ?><?= $r['qtd'] ? ' · ' . (int)$r['qtd'] . ' equip. recolhido' . ($r['qtd'] == 1 ? '' : 's') : '' ?></span>
          <?php if ($an['sit'] !== 'fora'): ?><br><?= $pode('inst.analise') ? '<a href="?p=inst_analise&amp;mes=' . h($mesI) . '" style="text-decoration:none">' : '' ?><span class="pill <?= $an['classe'] ?>"><?= h($an['rotulo']) ?></span><?= $pode('inst.analise') ? '</a>' : '' ?><?php endif ?></td>
        <td class="small"><?= h($r['servico'] ?: '—') ?></td>
        <td class="n"><?= h(rec_dt($r['fechamento'])) ?></td>
        <td><div class="inst-tecs"><?php foreach ($r['tecs'] as $t): ?><label><span><?= h($t['nome']) ?></span><input class="val" name="c[<?= $i ?>][v][<?= (int)$t['id'] ?>]" value="<?= h(brl($t['valor'])) ?>" placeholder="<?= h(brl($sugT)) ?>" inputmode="decimal" <?= $disT ?> <?= $disT && !$dis ? 'title="Não pagar (análise da instalação)"' : '' ?> aria-label="Valor de <?= h($t['nome']) ?>"></label><?php endforeach ?></div></td>
        <td><?php if ($r['agendador_id']): ?><div class="inst-tecs"><label><span><?= h($r['agendador']) ?></span><input class="val" name="c[<?= $i ?>][va]" value="<?= h(brl($r['valor_agenda'])) ?>" placeholder="<?= h(brl($sugA)) ?>" inputmode="decimal" <?= $dis ?> aria-label="Valor de quem agendou"></label></div><?php else: ?><span class="small">—</span><?php endif ?></td>
        <td class="n"><b><?= $Rr($somaV($r)) ?></b></td>
        <td><?= $r['pago_em'] !== '' ? '<span class="tp pago">' . h(mes_nome($r['pago_em'])) . '</span>' : '<span class="small">—</span>' ?></td></tr>
      <?php endforeach ?>
      <?php if (!$linI): ?><tr><td colspan="8" class="small">Nenhuma instalação fechada em <?= h(mes_nome($mesI)) ?>.</td></tr><?php endif ?>
    </table></div>
    <div class="row" style="margin-top:10px;justify-content:space-between">
      <button name="acao" value="inst_com_salvar">Salvar valores e conferência</button>
      <span class="row"><button class="pri" name="acao" value="inst_pagar">Salvar e marcar conferidas como pagas em</button>
        <select name="pago_em" aria-label="Mês do pagamento"><?php for ($k = -1; $k <= 2; $k++): $om = mes_soma(date('Y-m'), $k); ?><option value="<?= $om ?>" <?= $k === 0 ? 'selected' : '' ?>><?= h(mes_nome($om)) ?></option><?php endfor ?></select></span>
    </div>
    <p class="small">Valor em cinza é a sugestão do serviço: só vale depois de salvo (use "Salvar e preencher" acima). Se a O.S for corrigida e mudar técnicos, quem agendou ou o serviço, ela volta sem ✔.
      Instalação em observação ou que teve O.S sem decisão fica segurada (sem ✔) até passar pela Análise da instalação; "Não pagar" deixa os técnicos com R$ 0,00.</p>
  </form>
  <div class="card"><h2>Total de cada pessoa em <?= h(mes_nome($mesI)) ?></h2>
    <div class="tw"><table class="rec">
      <thead><tr><th>Pessoa</th><th>Como</th><th>Instalações</th><th>Sozinho</th><th>Em dupla</th><th>Total</th><th>Falta pagar</th></tr></thead>
      <?php foreach ($porPes as $pt): $tec = $pt['papel'] === 'Técnico'; ?>
      <tr><td><b><?= h($pt['nome']) ?></b><?= $pt['sem_valor'] ? '<br><span class="small er">' . $pt['sem_valor'] . ' O.S sem valor</span>' : '' ?></td><td class="small"><?= $tec ? 'Técnico' : 'Agendou' ?></td><td class="n"><?= $pt['os'] ?></td>
        <td class="n"><?= $tec ? $pt['sozinho'] : '—' ?></td><td class="n"><?= $tec ? $pt['os'] - $pt['sozinho'] : '—' ?></td>
        <td class="n"><b><?= $Rr($pt['valor']) ?></b></td><td class="n"><?= $pt['falta'] > 0 ? $Rr($pt['falta']) : ($pt['valor'] > 0 ? '<span class="tp pago">pago</span>' : '—') ?></td></tr>
      <?php endforeach ?>
      <?php if (!$porPes): ?><tr><td colspan="7" class="small">Nenhuma instalação fechada em <?= h(mes_nome($mesI)) ?>.</td></tr><?php endif ?>
      <tfoot><tr><td>TOTAL</td><td></td><td class="n"><?= count($linI) ?> O.S</td><td colspan="2"></td><td class="n"><?= $Rr($totI) ?></td><td class="n"><?= $Rr($faltaI) ?></td></tr></tfoot>
    </table></div>
  </div>

<?php elseif ($p === 'rh_lancar'):
    $mesesH = rh_meses();
    $mesH = rh_mes_ok((string)($_GET['mes'] ?? '')) ?: date('Y-m');
    if (!in_array($mesH, $mesesH, true)) { $mesesH[] = $mesH; rsort($mesesH); }
    $mesesForm = array_values(array_unique(array_merge([mes_soma(date('Y-m'), 1)], $mesesH))); rsort($mesesForm);
    $fH = (int)($_GET['f'] ?? 0);
    $tiposV = array_intersect_key(RH_TIPOS, array_flip($rhTipos)); // só os tipos que este gestor pode ver
    $tH = isset($tiposV[$_GET['t'] ?? '']) ? (string)$_GET['t'] : '';
    $tipoF = isset($tiposV[$rhForm['tipo'] ?? '']) ? $rhForm['tipo'] : (isset($tiposV[$_GET['tipo'] ?? '']) ? (string)$_GET['tipo'] : (string)array_key_first($tiposV));
    $vF = fn(string $k, string $pad = '') => h((string)($rhForm[$k] ?? $pad));
    $funcsH = rh_funcionarios(true);
    $linH = rh_do_mes($mesH, $fH, $tH, $rhTipos);
    $doMes = $fH || $tH ? rh_do_mes($mesH, 0, '', $rhTipos) : $linH;
    $somaT = fn(string $t) => array_sum(array_map(fn($l) => (float)$l['valor'], array_filter($doMes, fn($l) => $l['tipo'] === $t)));
    $qtdT = fn(string $t) => array_sum(array_map(fn($l) => (float)$l['qtd'], array_filter($doMes, fn($l) => $l['tipo'] === $t)));
    $linkH = '?p=rh_lancar&amp;mes=' . h($mesH);
?>
  <div class="topo"><div><h1>RH · Lançamentos</h1><p class="small">Lance aqui as horas extras informais, o sobreaviso, o complemento de salário e os pagamentos extras de cada funcionário. Cada lançamento entra no mês de referência escolhido; no Fechamento sai o total e o recibo.</p></div>
    <form method="get" class="in"><input type="hidden" name="p" value="rh_lancar"><select name="mes" aria-label="Mês de referência" data-auto><?php foreach ($mesesH as $om): ?><option value="<?= h($om) ?>" <?= $om === $mesH ? 'selected' : '' ?>><?= h(mes_nome($om)) ?></option><?php endforeach ?></select><noscript><button>Ver</button></noscript></form></div>
  <div class="kpis">
    <div class="kpi forte"><span>Total de <?= h(mes_nome($mesH)) ?></span><b><?= rh_rs(array_sum(array_map(fn($l) => (float)$l['valor'], $doMes))) ?></b><small><?= count(array_unique(array_column($doMes, 'funcionario_id'))) ?> funcionário(s)</small></div>
    <?php if (isset($tiposV['horas'])): ?><div class="kpi"><span>Horas informais</span><b><?= rh_rs($somaT('horas')) ?></b><small><?= rh_hm($qtdT('horas')) ?> h lançadas</small></div><?php endif ?>
    <?php if (isset($tiposV['sobre'])): ?><div class="kpi"><span>Sobreaviso</span><b><?= rh_rs($somaT('sobre')) ?></b><small><?= rtrim(rtrim(number_format($qtdT('sobre'), 1, ',', ''), '0'), ',') ?> dia(s)</small></div><?php endif ?>
    <?php if (isset($tiposV['compl'])): ?><div class="kpi"><span>Complemento</span><b><?= rh_rs($somaT('compl')) ?></b><small>&nbsp;</small></div><?php endif ?>
    <?php if (isset($tiposV['pag'])): ?><div class="kpi"><span>Pagamentos extras</span><b><?= rh_rs($somaT('pag')) ?></b><small>&nbsp;</small></div><?php endif ?>
  </div>
  <?php if (!$funcsH): ?><div class="msg">Ainda não tem funcionário cadastrado. Cadastre primeiro em <a href="?p=rh_func">RH → Funcionários</a>.</div>
  <?php else: ?>
  <?php if ($tipoF === 'sobre'):
    $cfgH = rh_config();
    $sf = (int)($_GET['sf'] ?? ($rhForm['funcionario_id'] ?? 0));
    if (!array_filter($funcsH, fn($fu) => (int)$fu['id'] === $sf)) $sf = (int)$funcsH[0]['id'];
    $fS = rh_funcionario($sf);
    $marc = rh_sobre_mes($sf, $mesH);
    $ferH = rh_feriados(substr($mesH, 0, 4));
    $pagoS = rh_pago_em($sf, $mesH);
    $podeHoras = in_array('horas', $rhTipos, true);
    $ini = new DateTimeImmutable($mesH . '-01');
    $sabdom = ['sab' => 'sábado', 'dom' => 'domingo'];
?>
  <div class="card" id="form-rh">
    <h2>Novo lançamento</h2>
    <nav class="rh-tipos" aria-label="Tipo do lançamento"><?php foreach ($tiposV as $tk => $tt): ?><a href="<?= $linkH ?>&amp;tipo=<?= $tk ?>#form-rh"<?= $tk === $tipoF ? ' aria-current="page"' : '' ?>><?= h($tt) ?></a><?php endforeach ?></nav>
    <form method="get" class="row" style="margin-top:12px"><input type="hidden" name="p" value="rh_lancar"><input type="hidden" name="mes" value="<?= h($mesH) ?>"><input type="hidden" name="tipo" value="sobre">
      <label class="op">Funcionário <select name="sf" data-auto><?php foreach ($funcsH as $fu): ?><option value="<?= (int)$fu['id'] ?>" <?= (int)$fu['id'] === $sf ? 'selected' : '' ?>><?= h($fu['nome']) ?></option><?php endforeach ?></select></label><noscript><button>Ver</button></noscript>
      <span class="small">Calendário de <b><?= h(mes_nome($mesH)) ?></b> (mês de referência lá em cima). Marque os dias de sobreaviso: <?= rh_rs((float)$cfgH['sobre_dia']) ?> por dia, só sábado, domingo e feriado.<?= $podeHoras ? ' Se ele trabalhou no dia, escreva as horas: entram como hora informal, além do sobreaviso.' : '' ?></span></form>
    <form method="post" action="<?= $linkH ?>&amp;tipo=sobre&amp;sf=<?= $sf ?>#form-rh"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= $sf ?>"><input type="hidden" name="mes" value="<?= h($mesH) ?>">
      <div class="cal" role="group" aria-label="Dias de <?= h(mes_nome($mesH)) ?>">
        <?php foreach (['DOM', 'SEG', 'TER', 'QUA', 'QUI', 'SEX', 'SÁB'] as $ds): ?><div class="cal-s"><?= $ds ?></div><?php endforeach ?>
        <?= str_repeat('<div></div>', (int)$ini->format('w')) ?>
        <?php for ($x = $ini; $x->format('Y-m') === $mesH; $x = $x->modify('+1 day')):
          $d = $x->format('Y-m-d'); $tp = rh_dia_tipo($d); $m = $marc[$d] ?? null; ?>
          <?php if ($tp === 'util'): ?><div class="cal-d util"><b><?= (int)$x->format('j') ?></b></div>
          <?php else: ?><div class="cal-d <?= $tp === 'fer' ? 'fer' : 'fds' ?>">
            <label><input type="checkbox" name="d[<?= $d ?>]" value="1" <?= $m && $m['sobre'] ? 'checked' : '' ?> <?= $pagoS ? 'disabled' : '' ?>><b><?= (int)$x->format('j') ?></b><span><?= h($tp === 'fer' ? $ferH[$d] : 'sobreaviso') ?></span></label>
            <?php if ($podeHoras): ?><input name="h[<?= $d ?>]" value="<?= $m && $m['h'] ? h(rh_hm($m['h'])) : '' ?>" placeholder="trabalhou? h" aria-label="Horas trabalhadas em <?= h(rh_dt($d)) ?>" inputmode="decimal" <?= $pagoS ? 'disabled' : '' ?>><?php endif ?>
          </div><?php endif ?>
        <?php endfor ?>
      </div>
      <div class="cal-leg small"><span class="fds">sábado / domingo</span><span class="fer">feriado</span><span class="on">de sobreaviso</span></div>
      <?php $diasS = array_keys(array_filter($marc, fn($m) => $m['sobre'])); $hsS = array_filter($marc, fn($m) => $m['h'] > 0);
        $valS = array_sum(array_map(fn($l) => (float)$l['valor'], array_filter(rh_do_mes($mesH, $sf), fn($l) => $l['origem'] === 'cal' && in_array($l['tipo'], $rhTipos, true)))); ?>
      <div class="cal-tot">
        <div><span>Dias de sobreaviso de <?= h($fS['nome']) ?></span><b><?= $diasS ? h(implode(', ', array_map(fn($d) => substr($d, 8), $diasS))) : 'nenhum' ?></b></div>
        <?php foreach ($hsS as $d => $m): ?><div><span>+ trabalhou <?= h(rh_dt($d)) ?>: <?= h(rh_hm($m['h'])) ?> h</span></div><?php endforeach ?>
        <div class="t"><span>Total salvo no calendário</span><b><?= rh_rs($valS) ?></b></div>
      </div>
      <?php if ($pagoS): ?><div class="msg"><?= h($fS['nome']) ?> já foi pago em <?= h(mes_nome($mesH)) ?>: o calendário está travado.</div>
      <?php else: ?><div class="row" style="margin-top:10px;justify-content:flex-end"><button class="pri" name="acao" value="rh_sobre_salvar">Salvar sobreaviso do mês</button></div><?php endif ?>
    </form>
    <p class="small">Cada dia marcado vira um lançamento de sobreaviso; as horas viram hora informal calculada pelo salário (<?= $cfgH['adic_desc'] == $cfgH['adic_util'] ? 'hora extra de ' . (int)$cfgH['adic_util'] . '%' : (int)$cfgH['adic_desc'] . '% em domingo e feriado, ' . (int)$cfgH['adic_util'] . '% no sábado' ?>). Salvar de novo troca o que estava marcado neste mês. Feriados: <?= $admin ? '<a href="?p=rh_cfg">RH → Feriados e valores</a>' : 'o admin cadastra' ?>.</p>
  </div>
  <?php else: ?>
  <form method="post" action="<?= $linkH ?>&amp;tipo=<?= h($tipoF) ?>" class="card" id="form-rh"><?= csrf_campo() ?><input type="hidden" name="l[tipo]" value="<?= h($tipoF) ?>">
    <h2>Novo lançamento</h2>
    <nav class="rh-tipos" aria-label="Tipo do lançamento"><?php foreach ($tiposV as $tk => $tt): ?><a href="<?= $linkH ?>&amp;tipo=<?= $tk ?>#form-rh"<?= $tk === $tipoF ? ' aria-current="page"' : '' ?>><?= h($tt) ?></a><?php endforeach ?></nav>
    <div class="rec-form" style="margin-top:12px">
      <label>Funcionário<select name="l[funcionario_id]" required><option value="">escolha</option><?php foreach ($funcsH as $fu):
        $hn = rh_hora_normal($fu); $ref = $tipoF === 'horas' && $hn > 0 ? number_format($hn, 2, '.', '') : ''; ?><option value="<?= (int)$fu['id'] ?>" <?= (int)$fu['id'] === (int)($rhForm['funcionario_id'] ?? 0) ? 'selected' : '' ?>><?= h($fu['nome']) ?><?= $ref !== '' ? ' · hora normal R$ ' . h(brl($ref)) : ($tipoF === 'horas' ? ' · sem salário' : '') ?></option><?php endforeach ?></select></label>
      <label>Mês de referência<select name="l[mes]"><?php foreach ($mesesForm as $om): ?><option value="<?= h($om) ?>" <?= $om === ($rhForm['mes'] ?? $mesH) ? 'selected' : '' ?>><?= h(mes_nome($om)) ?></option><?php endforeach ?></select></label>
      <label>Data<input type="date" name="l[data]" value="<?= $vF('data', date('Y-m-d')) ?>" required></label>
      <?php if ($tipoF === 'horas'): ?>
      <label>Horas<input name="l[qtd]" value="<?= $vF('qtd') ?>" placeholder="ex.: 2:30" inputmode="decimal" required></label>
      <label>Valor da hora extra R$<input name="l[unitario]" value="<?= $vF('unitario') ?>" placeholder="pelo salário" inputmode="decimal"></label>
      <?php elseif ($tipoF === 'sobre'): ?>
      <label>Dias de sobreaviso<input name="l[qtd]" value="<?= $vF('qtd', '1') ?>" placeholder="ex.: 2" inputmode="decimal" required></label>
      <label>Valor por dia R$<input name="l[unitario]" value="<?= $vF('unitario') ?>" placeholder="do cadastro" inputmode="decimal"></label>
      <?php else: ?>
      <label>Valor R$<input name="l[valor]" value="<?= $vF('valor') ?>" placeholder="0,00" inputmode="decimal" required></label>
      <?php endif ?>
      <label class="larga">Descrição / motivo (vai no recibo)<input name="l[descricao]" value="<?= $vF('descricao') ?>" maxlength="200" placeholder="<?= h(['horas' => 'ex.: rompimento de fibra na rua 7, após o expediente', 'sobre' => 'ex.: escala do fim de semana', 'compl' => 'ex.: complemento de salário de ' . mb_strtolower(mes_nome($mesH)), 'pag' => 'ex.: ajuda de combustível'][$tipoF]) ?>" <?= in_array($tipoF, ['compl', 'pag'], true) ? 'required' : '' ?>></label>
    </div>
    <div class="row" style="margin-top:10px"><button class="pri" name="acao" value="rh_lanc_salvar">Lançar <?= h(mb_strtolower(RH_TIPOS[$tipoF])) ?></button>
      <span class="small"><?php $cfgH = rh_config(); ?><?= $tipoF === 'horas' ? 'Valor = horas × hora extra. Hora extra = salário ÷ jornada (' . h($cfgH['jornada']) . ' h) + ' . (int)$cfgH['adic_util'] . '%' . ($cfgH['adic_util'] != $cfgH['adic_desc'] ? ' (' . (int)$cfgH['adic_desc'] . '% em domingo e feriado)' : '') . ', pela data. Só digite o valor da hora para usar outro.' : ($tipoF === 'compl' ? 'Quem tem complemento fixo no cadastro já recebe sozinho todo mês. Aqui é só para um valor diferente ou a mais.' : 'Valor livre, digitado pelo RH.') ?></span></div>
  </form>
  <?php endif ?>
  <?php endif ?>
  <div class="card">
    <form method="get" class="row" style="justify-content:space-between"><input type="hidden" name="p" value="rh_lancar"><input type="hidden" name="mes" value="<?= h($mesH) ?>">
      <h2 style="margin:0">Lançamentos de <?= h(mes_nome($mesH)) ?></h2>
      <span class="row"><select name="f" aria-label="Funcionário" data-auto><option value="0">Todos os funcionários</option><?php foreach (rh_funcionarios() as $fu): ?><option value="<?= (int)$fu['id'] ?>" <?= (int)$fu['id'] === $fH ? 'selected' : '' ?>><?= h($fu['nome']) ?></option><?php endforeach ?></select>
        <select name="t" aria-label="Tipo" data-auto><option value="">Todos os tipos</option><?php foreach ($tiposV as $tk => $tt): ?><option value="<?= $tk ?>" <?= $tk === $tH ? 'selected' : '' ?>><?= h($tt) ?></option><?php endforeach ?></select><noscript><button>Filtrar</button></noscript></span></form>
    <div class="tw" style="margin-top:10px"><table class="rec">
      <thead><tr><th>Data</th><th>Funcionário</th><th>Tipo</th><th>Detalhe</th><th>Descrição</th><th class="r">Valor</th><th>Lançado por</th><th></th></tr></thead>
      <?php foreach ($linH as $l): ?>
      <tr><td class="n"><?= h(rh_dt($l['data'])) ?></td><td><b><?= h($l['nome']) ?></b></td><td><span class="tp tp-<?= h($l['tipo']) ?>"><?= h(RH_TIPOS[$l['tipo']]) ?></span></td>
        <td class="n small"><?= h(rh_detalhe($l)) ?></td><td><?= h($l['descricao']) ?></td><td class="n r"><b><?= rh_rs((float)$l['valor']) ?></b></td><td class="small"><?= h($l['lancado_nome']) ?></td>
        <td><?php if ($l['pago_em'] !== ''): ?><span class="tp pago">pago <?= h(rh_dt($l['pago_em'])) ?></span><?php else: ?><form method="post" action="<?= $linkH ?>" class="in"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$l['id'] ?>"><button class="del" name="acao" value="rh_lanc_excluir" title="Excluir este lançamento">Excluir</button></form><?php endif ?></td></tr>
      <?php endforeach ?>
      <?php if (!$linH): ?><tr><td colspan="8" class="small">Nenhum lançamento<?= $fH || $tH ? ' com esse filtro' : '' ?> em <?= h(mes_nome($mesH)) ?>.</td></tr><?php else: ?>
      <tfoot><tr><td colspan="5">Total (<?= count($linH) ?> lançamento<?= count($linH) === 1 ? '' : 's' ?>)</td><td class="n r"><?= rh_rs(array_sum(array_map(fn($l) => (float)$l['valor'], $linH))) ?></td><td colspan="2"></td></tr></tfoot><?php endif ?>
    </table></div>
    <p class="small">Lançamento errado: exclua e lance de novo. Depois que o mês do funcionário é marcado como pago, os lançamentos dele ficam travados.</p>
  </div>

<?php elseif ($p === 'rh_fecha'):
    $mesesH = rh_meses();
    $mesH = rh_mes_ok((string)($_GET['mes'] ?? '')) ?: date('Y-m');
    if (!in_array($mesH, $mesesH, true)) { $mesesH[] = $mesH; rsort($mesesH); }
    $totH = rh_totais($mesH, [], $rhTipos);
    $colsH = array_intersect_key(['horas' => 'Horas informais', 'sobre' => 'Sobreaviso', 'compl' => 'Complemento', 'pag' => 'Pagamentos extras'], array_flip($rhTipos));
    $T = fn(string $k) => array_sum(array_column($totH, $k));
    $faltaH = array_sum(array_map(fn($r) => $r['pago_em'] === '' ? $r['tot'] : 0, $totH));
    $linkH = '?p=rh_fecha&amp;mes=' . h($mesH);
?>
  <div class="topo"><div><h1>RH · Fechamento do mês</h1><p class="small">Soma tudo de cada funcionário no mês. O recibo para assinatura sai na tela Recibos (um por pessoa, com tudo somado). Depois de "Marcar pago", o mês daquele funcionário fica travado (paga uma vez só); só o admin desfaz.</p></div>
    <div class="row"><form method="get" class="in"><input type="hidden" name="p" value="rh_fecha"><select name="mes" aria-label="Mês de referência" data-auto><?php foreach ($mesesH as $om): ?><option value="<?= h($om) ?>" <?= $om === $mesH ? 'selected' : '' ?>><?= h(mes_nome($om)) ?></option><?php endforeach ?></select><noscript><button>Ver</button></noscript></form>
      <?php if ($totH && $pode('recibos.rh')): ?><a class="bt" href="?p=recibos&amp;mes=<?= h($mesH) ?>">Ir para Recibos</a><?php endif ?></div></div>
  <?php if (!$rhTudo): ?><div class="msg">Você vê só parte dos tipos de lançamento (<?= h(implode(', ', array_intersect_key(RH_TIPOS, array_flip($rhTipos)))) ?>), por isso os totais abaixo não são o total a pagar. "Marcar pago" fica com quem vê todos os tipos.</div><?php endif ?>
  <div class="kpis">
    <div class="kpi forte"><span>Total de <?= h(mes_nome($mesH)) ?></span><b><?= rh_rs($T('tot')) ?></b><small><?= count($totH) ?> funcionário(s)</small></div>
    <div class="kpi"><span>Falta pagar</span><b class="q"><?= rh_rs($faltaH) ?></b><small><?= count(array_filter($totH, fn($r) => $r['pago_em'] === '')) ?> a pagar</small></div>
    <div class="kpi"><span>Já pago</span><b class="ok"><?= rh_rs($T('tot') - $faltaH) ?></b><small><?= count(array_filter($totH, fn($r) => $r['pago_em'] !== '')) ?> pago(s)</small></div>
  </div>
  <div class="card"><div class="tw"><table class="rec">
    <thead><tr><th>Funcionário</th><?php foreach ($colsH as $ck => $ct): ?><th class="r"><?= h($ct) ?></th><?php endforeach ?><th class="r">Total</th><th>Situação</th><th></th></tr></thead>
    <?php foreach ($totH as $fid => $r): ?>
    <tr><td><b><?= h($r['f']['nome']) ?></b><br><span class="small"><?= h($r['f']['funcao'] ?: '—') ?></span></td>
      <?php foreach ($colsH as $ck => $ct): ?><td class="n r"><?= rh_rs($r[$ck]) ?><?= $ck === 'horas' && $r['h'] ? '<br><span class="small">' . rh_hm($r['h']) . ' h' . ($r['dsr'] > 0 ? ' + DSR ' . rh_rs($r['dsr']) : '') . '</span>' : '' ?><?= $ck === 'sobre' && $r['dias'] ? '<br><span class="small">' . rtrim(rtrim(number_format($r['dias'], 1, ',', ''), '0'), ',') . ' dia(s)</span>' : '' ?></td><?php endforeach ?>
      <td class="n r"><b><?= rh_rs($r['tot']) ?></b></td>
      <td><?= $r['pago_em'] !== '' ? '<span class="tp pago">pago ' . h(rh_dt($r['pago_em'])) . '</span>' : '<span class="pill q">a pagar</span>' ?></td>
      <td><div class="acoes"><?php if ($pode('recibos.rh')): ?><a class="bt" href="?p=recibos&amp;mes=<?= h($mesH) ?>&amp;g=1&amp;s[]=<?= h(urlencode(recibo_chave((string)$r['f']['nome']))) ?>">Recibo</a><?php endif ?>
        <?php if ($r['pago_em'] === '' && $rhTudo): ?><form method="post" action="<?= $linkH ?>" class="in row"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$fid ?>"><input type="hidden" name="mes" value="<?= h($mesH) ?>"><input type="date" name="pago_em" value="<?= date('Y-m-d') ?>" aria-label="Data do pagamento" required><button class="pri" name="acao" value="rh_pagar">Marcar pago</button></form>
        <?php elseif ($admin): ?><form method="post" action="<?= $linkH ?>" class="in"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$fid ?>"><input type="hidden" name="mes" value="<?= h($mesH) ?>"><button class="del" name="acao" value="rh_desfazer" title="Volta a deixar mudar os lançamentos deste mês">Desfazer pagamento</button></form><?php endif ?></div></td></tr>
    <?php endforeach ?>
    <?php if (!$totH): ?><tr><td colspan="<?= count($colsH) + 4 ?>" class="small">Nada lançado em <?= h(mes_nome($mesH)) ?>.</td></tr><?php else: ?>
    <tfoot><tr><td>TOTAL</td><?php foreach ($colsH as $ck => $ct): ?><td class="n r"><?= rh_rs($T($ck)) ?></td><?php endforeach ?><td class="n r"><?= rh_rs($T('tot')) ?></td><td colspan="2"></td></tr></tfoot><?php endif ?>
  </table></div>
  <p class="small">"Marcar pago" grava a data do pagamento. Lançamento novo para esse funcionário nesse mês, depois de pago, vai para o mês seguinte.</p></div>

<?php elseif ($p === 'recibos'):
    $oPode = array_values(array_filter(array_keys(RECIBO_ORIGENS), fn($o) => $pode('recibos.' . $o)));
    $mesR = rh_mes_ok((string)($_GET['mes'] ?? '')) ?: date('Y-m');
    $mesesR = array_map(fn($i) => mes_soma(date('Y-m'), -$i), range(0, 12));
    if (!in_array($mesR, $mesesR, true)) { $mesesR[] = $mesR; rsort($mesesR); }
    $oSel = isset($_GET['f']) ? array_values(array_intersect($oPode, (array)($_GET['o'] ?? []))) : $oPode;
    $sitR = in_array($_GET['sit'] ?? '', ['apagar', 'pagos'], true) ? $_GET['sit'] : 'todos';
    $partesR = array_filter(recibos_partes($mesR, $oSel), fn($x) => $sitR === 'todos' || ($sitR === 'pagos') === $x['pago']);
    $pessoasR = recibos_por_pessoa($partesR, recibos_cpfs(), $mesR);
    $gerarR = isset($_GET['g']);
    $selR = $gerarR ? array_map('strval', (array)($_GET['s'] ?? [])) : array_keys($pessoasR);
    $impR = $gerarR ? array_values(array_intersect_key($pessoasR, array_flip($selR))) : [];
    if ($impR) audit_gerados_gravar($mesR, $impR, $quem); // a auditoria confere se o recibo foi gerado com o valor de hoje
    $gerR = audit_gerados($mesR);
    $emp = rh_empresa();
    $refR = mb_strtolower(mes_nome($mesR));
    $nomesO = fn(array $os) => preg_replace('/, ([^,]+)$/', ' e $1', implode(', ', array_map(fn($o) => RECIBO_REFERENTE[$o], $os)));
    $semCpf = array_filter($pessoasR, fn($r) => $r['cpf'] === '');
    $aquiR = '?' . h(http_build_query(array_diff_key($_GET, ['g' => 1])));
    // contas a pagar no IXC: situação de cada recibo (só se estiver ligado no config.php)
    $ixcR = rixc_ligado();
    $podeIxcR = $ixcR && $pode('recibos.ixc');
    if ($ixcR) { $cfgX = rixc_config(); $lancX = rixc_lancados($mesR); $grX = rixc_grupos_pessoas(); }
    $sitX = fn(array $r) => $ixcR ? rixc_situacao($r, $lancX, $cfgX, $grX) : ['nao', []];
?>
  <div class="topo noprint"><div><h1>Recibos</h1><p class="small">Um recibo por pessoa no mês, com tudo somado: comissão de vendas, recolhimento, instalação, RH e pagamentos de serviços em execução. Uma via só, para a pessoa assinar e ficar com a empresa. Sai 4 por folha A4.</p></div></div>
  <?php if (in_array('rec', $oSel, true) && ($semConfR = count(array_filter(rec_do_mes($mesR), fn($r) => !$r['conferido'] && $r['pago_em'] === '')))): ?><div class="msg noprint"><?= $semConfR ?> O.S de recolhimento fechada(s) em <?= h(mes_nome($mesR)) ?> ainda sem ✔ e por isso fora do recibo.<?php if ($pode('rec.com')): ?> <a href="?p=rec_comissao&amp;mes=<?= h($mesR) ?>">Conferir em Recolhimento → Comissão</a><?php endif ?></div><?php endif ?>
  <form method="get" class="card noprint rcb-filtro"><input type="hidden" name="p" value="recibos"><input type="hidden" name="f" value="1">
    <div class="row">
      <label class="op">Mês <select name="mes"><?php foreach ($mesesR as $om): ?><option value="<?= h($om) ?>" <?= $om === $mesR ? 'selected' : '' ?>><?= h(mes_nome($om)) ?></option><?php endforeach ?></select></label>
      <label class="op">Situação <select name="sit"><option value="todos">A pagar e pagos</option><option value="apagar" <?= $sitR === 'apagar' ? 'selected' : '' ?>>Só a pagar</option><option value="pagos" <?= $sitR === 'pagos' ? 'selected' : '' ?>>Só pagos</option></select></label>
    </div>
    <div class="row"><?php foreach ($oPode as $o): ?><label class="og"><input type="checkbox" name="o[]" value="<?= h($o) ?>" <?= in_array($o, $oSel, true) ? 'checked' : '' ?>><?= h(RECIBO_ORIGENS[$o]) ?></label><?php endforeach ?>
      <button>Filtrar</button></div>
    <div class="tw"><table class="rec">
      <thead><tr><th class="ck"></th><th>Pessoa</th><th>De onde vem</th><th>Detalhe</th><th class="r">Valor</th><th>Situação</th><?php if ($ixcR): ?><th>No IXC</th><?php endif ?></tr></thead>
      <?php foreach ($pessoasR as $k => $r): ?>
      <tr><td class="ck"><input type="checkbox" name="s[]" value="<?= h($k) ?>" <?= in_array($k, $selR, true) ? 'checked' : '' ?> aria-label="Imprimir recibo de <?= h($r['nome']) ?>"></td>
        <td><b><?= h($r['nome']) ?></b><?= $r['cpf'] !== '' ? '<br><span class="small">CPF ' . h(rh_cpf($r['cpf'])) . '</span>' : '<br><span class="small q">sem CPF</span>' ?></td>
        <td><?php foreach ($r['origens'] as $o): ?><span class="tp o-<?= h($o) ?>"><?= h(RECIBO_ORIGENS[$o]) ?></span> <?php endforeach ?></td>
        <td class="small"><?= h(implode(' · ', array_map(fn($l) => $l[0], $r['ls']))) ?></td>
        <td class="n r"><b><?= rh_rs($r['tot']) ?></b><?= $r['ajuste'] === 'ok' && abs($r['tot'] - $r['calc']) > 0.004 ? '<br><span class="small">calculado ' . rh_rs($r['calc']) . '</span>' : ($r['ajuste'] === 'mudou' ? '<br><span class="small q" title="O valor calculado mudou depois do arredondamento: digite de novo">arredondamento perdido</span>' : '') ?>
          <br><input class="val" form="rcb-aj" name="aj[<?= h($k) ?>][final]" value="<?= $r['ajuste'] === 'ok' ? h(brl(number_format($r['tot'], 2, '.', ''))) : '' ?>" placeholder="valor final" inputmode="decimal" size="8" style="margin-top:4px;width:110px;text-align:right" aria-label="Valor final do recibo de <?= h($r['nome']) ?>"><input type="hidden" form="rcb-aj" name="aj[<?= h($k) ?>][base]" value="<?= number_format($r['calc'], 2, '.', '') ?>"></td>
        <td><?= $r['pago'] === 'sim' ? '<span class="tp pago">pago</span>' : ($r['pago'] === 'parte' ? '<span class="pill q">parte paga</span>' : '<span class="pill q">a pagar</span>') ?><?php $gx = $gerR[$k] ?? null; ?><?= $gx ? '<br><span class="small' . (abs((float)$gx['valor'] - $r['tot']) > 0.009 ? ' q" title="Gerado com ' . h(rh_rs((float)$gx['valor'])) . '; o valor mudou depois">recibo gerado com outro valor' : '">recibo gerado ' . h(substr(audit_quando($gx['gerado_em']), 0, 5))) . '</span>' : '' ?></td>
        <?php if ($ixcR): [$sx, $idsX] = $sitX($r); ?><td><?= $sx === 'sim' ? '<span class="pill ok">lançado</span>' : ($sx === 'dif' ? '<span class="pill er" title="O recibo mudou depois de lançado">mudou</span>' : '<span class="small">não lançado</span>') ?><?= $idsX ? '<br><span class="small">conta ' . h(implode(', ', array_map(fn($i) => '#' . $i, $idsX))) . '</span>' : '' ?></td><?php endif ?></tr>
      <?php endforeach ?>
      <?php if (!$pessoasR): ?><tr><td colspan="<?= $ixcR ? 7 : 6 ?>" class="small">Nada para <?= h($refR) ?> com esse filtro.</td></tr><?php else: ?>
      <tfoot><tr><td></td><td colspan="3">Total da lista (<?= count($pessoasR) ?> pessoa(s))</td><td class="n r"><?= rh_rs(array_sum(array_column($pessoasR, 'tot'))) ?></td><td<?= $ixcR ? ' colspan="2"' : '' ?>></td></tr></tfoot><?php endif ?>
    </table></div>
    <?php if ($pessoasR): ?><div class="row" style="justify-content:space-between"><button class="pri" name="g" value="1">Gerar recibos marcados</button>
      <span class="row"><span class="small">Para arredondar, digite o valor final e salve. Em branco = o valor calculado.</span><button form="rcb-aj">Salvar valores finais</button></span></div><?php endif ?>
    <p class="small">Entra no recibo: comissão de vendas com valor, já paga ou com o cliente tendo pago o 1º boleto; O.S de recolhimento e de instalação conferidas; todos os lançamentos do RH do mês; pagamentos feitos às equipes de serviços em execução no mês. A mesma pessoa em mais de uma área (mesmo nome) sai num recibo só.</p>
  </form>
  <form method="post" id="rcb-aj" action="<?= $aquiR ?>" class="noprint"><?= csrf_campo() ?><input type="hidden" name="acao" value="recibos_ajuste"><input type="hidden" name="mes" value="<?= h($mesR) ?>"></form>
  <?php if ($gerarR && !$impR): ?><div class="msg noprint">Nenhum recibo para gerar com esse filtro. No recolhimento, só entram as O.S marcadas com ✔ e salvas em Recolhimento → Comissão, no mês em que a O.S foi fechada.</div><?php endif ?>
  <?php if ($gerarR): ?>
  <div class="topo noprint"><div><h2><?= count($impR) ?> recibo(s) em <?= (int)ceil(count($impR) / 4) ?> folha(s) A4</h2><?= $emp['cnpj'] === '' ? '<p class="small">Falta o CNPJ no cabeçalho: ' . ($admin ? 'preencha em RH → Funcionários, no fim da página.' : 'peça ao admin para preencher.') . '</p>' : '' ?></div>
    <div class="row"><?php if ($impR && $podeIxcR): ?><form method="post" action="<?= $aquiR ?>&amp;g=1" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="recibos_ixc"><input type="hidden" name="mes" value="<?= h($mesR) ?>"><input type="hidden" name="sit" value="<?= h($sitR) ?>">
        <?php foreach ($oSel as $o): ?><input type="hidden" name="o[]" value="<?= h($o) ?>"><?php endforeach ?><?php foreach ($impR as $r): ?><input type="hidden" name="s[]" value="<?= h($r['chave']) ?>"><?php endforeach ?>
        <button title="Cria no IXC uma conta a pagar para cada conta de despesa de cada recibo. Recibo já lançado não vai de novo.">Lançar no IXC (contas a pagar)</button></form><?php endif ?>
      <?php if ($impR): ?><button class="pri" type="button" data-imprimir>Imprimir</button><?php endif ?></div></div>
  <?php if ($rixcRes): ?><div class="card noprint"><h2>Contas a pagar no IXC</h2>
    <?php if ($rixcRes['ok']): ?><p><b>Criadas:</b></p><ul><?php foreach ($rixcRes['ok'] as $l): ?><li><?= h($l) ?></li><?php endforeach ?></ul><?php endif ?>
    <?php if ($rixcRes['ja']): ?><p class="small">Já estavam lançadas, nada mudou: <?= h(implode(', ', $rixcRes['ja'])) ?>.</p><?php endif ?>
    <?php if ($rixcRes['erro']): ?><p><b>Não lançadas (corrija e clique de novo, o que já foi não repete):</b></p><ul><?php foreach ($rixcRes['erro'] as $l): ?><li class="q"><?= h($l) ?></li><?php endforeach ?></ul><?php endif ?>
    <p class="small">A liquidação continua sendo feita à mão no IXC.</p></div><?php endif ?>
  <div class="rfolhas"><?php foreach (array_chunk($impR, 4) as $folha): ?><div class="rfolha">
    <?php foreach ($folha as $r): ?><div class="rc">
      <div class="cab"><div><b><?= h($emp['nome']) ?></b><?= $emp['cnpj'] !== '' ? ' · CNPJ ' . h(rh_cnpj($emp['cnpj'])) : '' ?></div><div class="t">RECIBO · <?= h(mb_strtoupper($refR)) ?></div></div>
      <div class="txt">Recebi de <?= h($emp['nome']) ?> a importância de <b><?= rh_rs($r['tot']) ?></b> (<?= h(rh_extenso($r['tot'])) ?>), referente a <?= h($nomesO($r['origens'])) ?> de <?= h($refR) ?>, conforme abaixo, dando plena quitação.</div>
      <table><?php foreach ($r['ls'] as $l): ?><tr><td><?= h($l[0]) ?></td><td class="r"><?= rh_rs($l[1]) ?></td></tr><?php endforeach ?><tr class="tot"><td>Total</td><td class="r"><?= rh_rs($r['tot']) ?></td></tr></table>
      <div class="ass"><div class="dt"><?= $emp['cidade'] !== '' ? h($emp['cidade']) : '______________' ?>, ___/___/<?= h(substr($mesR, 0, 4)) ?></div><div class="lin"><?= h($r['nome']) ?><?= $r['cpf'] !== '' ? ' · CPF ' . h(rh_cpf($r['cpf'])) : '' ?></div></div>
    </div><?php endforeach ?>
    <?= str_repeat('<div class="rc vazio"></div>', 4 - count($folha)) ?>
  </div><?php endforeach ?></div>
  <?php if (!$impR): ?><div class="msg noprint">Marque pelo menos uma pessoa na lista.</div><?php endif ?>
  <?php endif ?>
  <?php if ($pessoasR): ?>
  <form method="post" action="<?= $aquiR ?>" class="card noprint"><?= csrf_campo() ?><input type="hidden" name="acao" value="recibos_cpf">
    <h2>CPF de quem recebe <span class="small"><?= count($semCpf) ? count($semCpf) . ' sem CPF' : 'todos com CPF' ?></span></h2>
    <p class="small">Vale para vendedores, técnicos, recolhedores e quem lançou. Funcionário do RH já vem do cadastro do RH. Em branco, o recibo sai só com o nome.</p>
    <div class="rcb-cpfs"><?php foreach ($pessoasR as $k => $r): ?><label><?= h($r['nome']) ?><input type="hidden" name="cpf[<?= h($k) ?>][nome]" value="<?= h($r['nome']) ?>"><input name="cpf[<?= h($k) ?>][cpf]" value="<?= h(rh_cpf($r['cpf'])) ?>" inputmode="numeric" placeholder="000.000.000-00" maxlength="14"></label><?php endforeach ?></div>
    <div class="row" style="margin-top:10px"><button class="pri">Salvar CPFs</button></div>
  </form>
  <?php endif ?>
  <?php $apR = recibos_apelidos(); $nomesJ = array_column($pessoasR, 'nome'); ?>
  <?php if ($pessoasR || $apR): ?>
  <div class="card noprint"><h2>Mesma pessoa com nomes diferentes</h2>
    <p class="small">Se a mesma pessoa aparece em duas linhas (por exemplo, um nome na comissão e outro no RH), junte aqui: tudo sai num recibo só, com o nome que ficar.</p>
    <?php if ($pessoasR): ?><form method="post" action="<?= $aquiR ?>" class="row"><?= csrf_campo() ?><input type="hidden" name="acao" value="recibos_juntar">
      <label>Juntar <select name="de" required><option value="">escolha</option><?php foreach ($nomesJ as $nj): ?><option><?= h($nj) ?></option><?php endforeach ?></select></label>
      <label>no recibo de <select name="para" required><option value="">escolha</option><?php foreach ($nomesJ as $nj): ?><option><?= h($nj) ?></option><?php endforeach ?></select></label>
      <button class="pri">Juntar</button></form><?php endif ?>
    <?php if ($apR): ?><p class="small" style="margin-top:10px"><b>Já juntados:</b></p><div class="row"><?php foreach ($apR as $kd => $x): ?>
      <form method="post" action="<?= $aquiR ?>" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="recibos_separar"><input type="hidden" name="de" value="<?= h($kd) ?>"><span class="pill mu"><?= h($kd) ?> → <?= h($x['nome']) ?></span> <button title="Separar de novo">separar</button></form>
    <?php endforeach ?></div><?php endif ?>
  </div>
  <?php endif ?>

<?php elseif ($p === 'auditoria'):
    $oA = array_values(array_filter(array_keys(RECIBO_ORIGENS), fn($o) => $pode('recibos.' . $o)));
    $ixcA = rixc_ligado();
    $mesesA = audit_meses($oA, $ixcA);
    // mês aberto embaixo: o escolhido; senão o mais antigo que ainda tem pendência (fora o atual); senão o mês passado
    $pendA = array_filter($mesesA, fn($a) => audit_situacao($a)[0] === 'pend' || audit_situacao($a)[0] === 'mudou');
    $mesA = rh_mes_ok((string)($_GET['mes'] ?? '')) ?: ($pendA ? array_key_last($pendA) : mes_soma(date('Y-m'), -1));
    $audA = $mesesA[$mesA] ?? audit_mes($mesA, $oA, $ixcA);
    $todosA = isset($_GET['todos']) || !$audA['npend']; // sem pendência: mostra a lista inteira
    $etA = $ixcA ? AUDIT_ETAPAS : array_diff_key(AUDIT_ETAPAS, ['ixc' => 1]);
    [$sitA, $sitTxtA] = audit_situacao($audA);
    $selo = fn(string $s, string $t) => '<span class="pill ' . ['ok' => 'ok', 'livre' => 'ok', 'pend' => 'er', 'mudou' => 'er', 'andamento' => 'q'][$s] . '">' . h($t) . '</span>';
    $listaA = $todosA ? $audA['pessoas'] : array_filter($audA['pessoas'], fn($r) => $r['pend'] > 0);
?>
  <div class="topo"><div><h1>Auditoria dos recibos</h1><p class="small">O sistema confere sozinho, mês a mês e para cada pessoa, se tudo foi <b>analisado</b> (O.S conferidas, comissões com valor), <b>fechado</b> (marcado como pago na área), se o <b>recibo foi gerado</b> com o valor de hoje<?= $ixcA ? ' e se a <b>conta a pagar foi lançada no IXC</b>' : '' ?>. O que falta fica pendente, com o link para resolver.</p></div></div>
  <?php if (!$oA): ?><div class="msg">Você não tem nenhuma área liberada em Recibos. Peça ao admin para liberar em Configurações → Permissões.</div><?php else: ?>
  <div class="kpis">
    <div class="<?= $pendA ? 'q' : 'ok' ?>"><b><?= count($pendA) ?></b><span>mês(es) fechado(s) com pendência</span></div>
    <div class="<?= array_sum(array_map(fn($a) => $a['mes'] < date('Y-m') ? $a['npend'] : 0, $mesesA)) ? 'q' : 'ok' ?>"><b><?= array_sum(array_map(fn($a) => $a['mes'] < date('Y-m') ? $a['npend'] : 0, $mesesA)) ?></b><span>pessoa(s) com pendência nos meses fechados</span></div>
    <div><b><?= rh_rs(array_sum(array_map(fn($a) => $a['mes'] < date('Y-m') ? $a['apagar'] : 0, $mesesA))) ?></b><span>ainda sem marcar pago nos meses fechados</span></div>
    <div class="ok"><b><?= count(array_filter($mesesA, fn($a) => audit_situacao($a)[0] === 'ok')) ?></b><span>mês(es) auditado(s)</span></div>
  </div>
  <div class="card"><h2>Mês a mês <span class="small">últimos <?= AUDIT_MESES ?> meses · número = pessoas com aquela pendência</span></h2>
    <div class="tw"><table class="aud">
      <thead><tr><th>Mês</th><th>Situação</th><th class="r">Pessoas</th><th class="r">Total</th><?php foreach ($etA as $e => $t): ?><th class="c"><?= h($t) ?></th><?php endforeach ?><th></th></tr></thead>
      <?php foreach ($mesesA as $m => $a): [$s, $st] = audit_situacao($a); ?>
      <tr<?= $m === $mesA ? ' class="sel"' : '' ?>><td><a class="mes" href="?p=auditoria&amp;mes=<?= h($m) ?>"><?= h(mes_nome($m)) ?></a></td><td><?= $selo($s, $st) ?></td><td class="n r"><?= count($a['pessoas']) ?></td><td class="n r"><?= rh_rs($a['tot']) ?></td>
        <?php foreach ($etA as $e => $t): ?><td class="c"><?= $a['cont'][$e] ? '<span class="pill ' . ($m >= date('Y-m') ? 'q' : 'er') . '">' . $a['cont'][$e] . '</span>' : '<span class="ok-ck" title="sem pendência">✓</span>' ?></td><?php endforeach ?>
        <td><a class="bt" href="?p=auditoria&amp;mes=<?= h($m) ?>">Abrir</a></td></tr>
      <?php endforeach ?>
      <?php if (!$mesesA): ?><tr><td colspan="<?= count($etA) + 5 ?>" class="small">Nenhum mês com recibo nos últimos <?= AUDIT_MESES ?> meses.</td></tr><?php endif ?>
    </table></div>
  </div>
  <div class="card">
    <div class="topo"><div><h2><?= h(mes_nome($mesA)) ?> <?= $selo($sitA, $sitTxtA) ?></h2>
      <p class="small"><?= count($audA['pessoas']) ?> pessoa(s) · total <?= rh_rs($audA['tot']) ?><?= $audA['apagar'] > 0 ? ' · falta marcar pago ' . rh_rs($audA['apagar']) : '' ?> · <?= $audA['npend'] ? $audA['npend'] . ' pessoa(s) com pendência' : 'nenhuma pendência' ?></p></div>
      <div class="row"><?php if ($audA['npend']): ?><a class="bt" href="?p=auditoria&amp;mes=<?= h($mesA) ?><?= $todosA ? '' : '&amp;todos=1' ?>"><?= $todosA ? 'Mostrar só quem tem pendência' : 'Mostrar todos' ?></a><?php endif ?><a class="bt" href="?p=recibos&amp;mes=<?= h($mesA) ?>">Abrir Recibos do mês</a></div></div>
    <div class="tw"><table class="aud">
      <thead><tr><th>Pessoa</th><th>Áreas</th><th class="r">Valor</th><?php foreach ($etA as $e => $t): ?><th><?= h($t) ?></th><?php endforeach ?></tr></thead>
      <?php foreach ($listaA as $r): ?>
      <tr><td><b><?= h($r['nome']) ?></b></td>
        <td><?php foreach ($r['origens'] as $o): ?><span class="tp o-<?= h($o) ?>"><?= h(RECIBO_ORIGENS[$o]) ?></span> <?php endforeach ?></td>
        <td class="n r"><b><?= rh_rs($r['tot']) ?></b></td>
        <?php foreach ($etA as $e => $t): $x = $r['et'][$e]; ?>
        <td class="et et-<?= $e ?> <?= $x['ok'] === true ? 'sim' : ($x['ok'] === false ? 'nao' : 'na') ?>"><span><?= $x['ok'] === true ? '✓ ' : ($x['ok'] === false ? '! ' : '') ?><?= h($x['txt']) ?></span>
          <?php foreach ($x['link'] as [$lt, $lu]): ?><a href="<?= h($lu) ?>"><?= h($lt) ?> →</a><?php endforeach ?></td>
        <?php endforeach ?></tr>
      <?php endforeach ?>
      <?php if (!$listaA): ?><tr><td colspan="<?= count($etA) + 3 ?>" class="small"><?= $audA['pessoas'] ? 'Ninguém com pendência em ' . h(mb_strtolower(mes_nome($mesA))) . '. Clique em "Mostrar todos" para ver a lista inteira.' : 'Nada para ' . h(mb_strtolower(mes_nome($mesA))) . '.' ?></td></tr><?php endif ?>
    </table></div>
    <div class="aud-fim">
    <?php if ($audA['assinado']): $as = $audA['assinado']; ?>
      <p><b>Auditado por <?= h($as['feito_por']) ?> em <?= h(audit_quando($as['feito_em'])) ?></b> · <?= (int)$as['pessoas'] ?> pessoa(s) · <?= rh_rs((float)$as['valor']) ?><?= $as['obs'] !== '' ? '<br><span class="small">Obs.: ' . h($as['obs']) . '</span>' : '' ?></p>
      <?php if ($audA['mudou']): ?><p class="q"><b>Atenção:</b> o total do mês mudou depois da auditoria (era <?= rh_rs((float)$as['valor']) ?>, hoje é <?= rh_rs($audA['tot']) ?>). Confira o que entrou ou saiu<?= $audA['pend'] ? ' e resolva as pendências' : '' ?>, depois marque de novo.</p>
        <?php if (!$audA['pend'] && $mesA < date('Y-m')): ?><form method="post" action="?p=auditoria&amp;mes=<?= h($mesA) ?>" class="row"><?= csrf_campo() ?><input type="hidden" name="acao" value="audit_ok"><input type="hidden" name="mes" value="<?= h($mesA) ?>"><input name="obs" placeholder="Observação (opcional)" maxlength="300" size="40"><button class="pri">Marcar de novo como auditado</button></form><?php endif ?><?php endif ?>
      <?php if ($admin): ?><form method="post" action="?p=auditoria&amp;mes=<?= h($mesA) ?>" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="audit_desfazer"><input type="hidden" name="mes" value="<?= h($mesA) ?>"><button class="del">Desfazer auditoria</button></form><?php endif ?>
    <?php elseif ($mesA >= date('Y-m')): ?>
      <p class="small">O mês ainda está em andamento. A partir do dia 1º do mês que vem, sem pendência, ele pode ser marcado como auditado.</p>
    <?php elseif ($audA['pend']): ?>
      <p class="small">Resolva as <?= $audA['pend'] ?> pendência(s) acima para poder marcar <?= h(mb_strtolower(mes_nome($mesA))) ?> como auditado. A lista se atualiza sozinha: é só voltar aqui depois de conferir, pagar ou gerar.</p>
    <?php elseif ($audA['pessoas']): ?>
      <form method="post" action="?p=auditoria&amp;mes=<?= h($mesA) ?>" class="row"><?= csrf_campo() ?><input type="hidden" name="acao" value="audit_ok"><input type="hidden" name="mes" value="<?= h($mesA) ?>">
        <span>Tudo analisado, fechado e gerado.</span><input name="obs" placeholder="Observação (opcional)" maxlength="300" size="40"><button class="pri">Marcar <?= h(mb_strtolower(mes_nome($mesA))) ?> como auditado</button></form>
    <?php endif ?>
    </div>
  </div>
  <?php endif ?>

<?php elseif ($p === 'rh_cfg'):
    $cfgH = rh_config();
    $anoF = preg_match('/^\d{4}$/', (string)($_GET['ano'] ?? '')) ? (string)$_GET['ano'] : date('Y');
    $ferF = rh_feriados($anoF);
?>
  <div class="topo"><div><h1>RH · Feriados e valores</h1><p class="small">Só o admin. Vale para todos os funcionários e para os próximos lançamentos (o que já foi lançado não muda).</p></div></div>
  <form method="post" action="?p=rh_cfg" class="card"><?= csrf_campo() ?>
    <h2>Valores</h2>
    <div class="rec-form">
      <label>Sobreaviso por dia R$<input name="c[sobre_dia]" value="<?= h(brl((string)$cfgH['sobre_dia'])) ?>" inputmode="decimal" required></label>
      <label>Jornada padrão (horas por mês)<input name="c[jornada]" value="<?= h($cfgH['jornada']) ?>" inputmode="numeric" required></label>
      <label>Adicional da hora extra em dia útil e sábado (%)<input name="c[adic_util]" value="<?= (int)$cfgH['adic_util'] ?>" inputmode="numeric" required></label>
      <label>Adicional da hora extra em domingo e feriado (%)<input name="c[adic_desc]" value="<?= (int)$cfgH['adic_desc'] ?>" inputmode="numeric" required></label>
      <label class="larga op"><input type="checkbox" name="c[dsr]" value="1" <?= $cfgH['dsr'] ? 'checked' : '' ?> style="width:18px;height:18px">Somar o DSR (descanso semanal) sobre as horas informais no fechamento</label>
    </div>
    <div class="row" style="margin-top:10px"><button class="pri" name="acao" value="rh_cfg_salvar">Salvar valores</button></div>
    <p class="small">Hora normal = salário ÷ jornada. Hora extra = hora normal + adicional (100% = o dobro). DSR, se marcado: valor das horas do mês ÷ dias úteis × (domingos + feriados).</p>
  </form>
  <div class="card">
    <div class="row" style="justify-content:space-between"><h2 style="margin:0">Feriados de <?= h($anoF) ?></h2>
      <form method="get" class="in"><input type="hidden" name="p" value="rh_cfg"><select name="ano" aria-label="Ano" data-auto><?php foreach ([date('Y') - 1, date('Y'), date('Y') + 1] as $an): ?><option <?= (string)$an === $anoF ? 'selected' : '' ?>><?= $an ?></option><?php endforeach ?></select><noscript><button>Ver</button></noscript></form></div>
    <div class="tw" style="margin-top:10px"><table class="rec">
      <thead><tr><th>Data</th><th>Dia</th><th>Feriado</th><th></th></tr></thead>
      <?php $sem = ['domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado'];
      foreach ($ferF as $d => $n): ?><tr><td class="n"><?= h(rh_dt($d)) ?></td><td class="small"><?= $sem[(int)date('w', strtotime($d))] ?></td><td><b><?= h($n) ?></b></td>
        <td><form method="post" action="?p=rh_cfg&amp;ano=<?= h($anoF) ?>" class="in"><?= csrf_campo() ?><input type="hidden" name="data" value="<?= h($d) ?>"><button class="del" name="acao" value="rh_feriado_excluir">Excluir</button></form></td></tr><?php endforeach ?>
    </table></div>
    <form method="post" action="?p=rh_cfg&amp;ano=<?= h($anoF) ?>" class="row" style="margin-top:12px"><?= csrf_campo() ?>
      <input type="date" name="data" aria-label="Data do feriado" required><input name="nome" placeholder="ex.: Aniversário da cidade" aria-label="Nome do feriado" maxlength="60" required>
      <button class="pri" name="acao" value="rh_feriado_salvar">Adicionar feriado</button></form>
    <p class="small">Os feriados nacionais já vêm. Acrescente os da cidade. Feriado entra no calendário do sobreaviso e a hora extra nele usa o adicional de domingo e feriado.</p>
  </div>

<?php elseif ($p === 'rh_func'):
    $funcsH = rh_funcionarios();
    $editF = ($eid = (int)($_GET['editar'] ?? 0)) ? rh_funcionario($eid) : null;
    $vE = fn(string $k) => h((string)($editF[$k] ?? ''));
    $emp = rh_empresa();
    $verSal = $pode('rh.lanc.compl'); // salário e complemento fixo: só quem vê complemento de salário
    $cfgH = rh_config();
?>
  <div class="topo"><div><h1>RH · Funcionários</h1><p class="small">Cadastro de quem recebe horas informais, sobreaviso, complemento e pagamentos extras. É só a ficha do RH: o funcionário não precisa ter usuário no portal. <?= $verSal ? 'Pelo salário o sistema calcula a hora: salário ÷ jornada (' . h($cfgH['jornada']) . ' h por mês, se ficar em branco), e a hora extra soma ' . (int)$cfgH['adic_util'] . '%. O complemento fixo entra sozinho todo mês.' : '' ?></p></div></div>
  <div class="card"><div class="tw"><table class="rec">
    <thead><tr><th>Nome</th><th>CPF</th><th>Função</th><?php if ($verSal): ?><th class="r">Salário</th><th class="r">Hora normal</th><th class="r">Hora extra</th><th class="r">Complemento fixo</th><?php endif ?><th>Situação</th><th></th></tr></thead>
    <?php foreach ($funcsH as $fu): ?>
    <tr><td><b><?= h($fu['nome']) ?></b></td><td class="n"><?= h(rh_cpf($fu['cpf']) ?: '—') ?></td><td><?= h($fu['funcao'] ?: '—') ?></td>
      <?php if ($verSal): $hn = rh_hora_normal($fu); ?><td class="n r"><?= $fu['salario'] !== '' ? 'R$ ' . h(brl($fu['salario'])) . '<br><span class="small">' . h($fu['jornada'] ?: $cfgH['jornada']) . ' h/mês</span>' : ($hn > 0 ? '<span class="small">sem salário (hora antiga)</span>' : '—') ?></td>
      <td class="n r"><?= $hn > 0 ? rh_rs($hn) : '—' ?></td><td class="n r"><?= $hn > 0 ? rh_rs($hn * (1 + $cfgH['adic_util'] / 100)) . ($cfgH['adic_util'] != $cfgH['adic_desc'] ? '<br><span class="small">dom/feriado ' . rh_rs($hn * (1 + $cfgH['adic_desc'] / 100)) . '</span>' : '') : '—' ?></td>
      <td class="n r"><?= (float)$fu['compl_fixo'] > 0 ? 'R$ ' . h(brl($fu['compl_fixo'])) : '—' ?></td><?php endif ?>
      <td><?= $fu['ativo'] ? '<span class="pill ok">ativo</span>' : '<span class="pill er">inativo</span>' ?></td>
      <td><div class="acoes"><a class="bt" href="?p=rh_func&amp;editar=<?= (int)$fu['id'] ?>#form-func">Corrigir</a><form method="post" action="?p=rh_func" class="in"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$fu['id'] ?>"><button name="acao" value="rh_func_ativo" title="<?= $fu['ativo'] ? 'Tirar da lista de lançamentos (o histórico continua)' : 'Voltar para a lista de lançamentos' ?>"><?= $fu['ativo'] ? 'Desativar' : 'Reativar' ?></button></form></div></td></tr>
    <?php endforeach ?>
    <?php if (!$funcsH): ?><tr><td colspan="9" class="small">Nenhum funcionário cadastrado ainda.</td></tr><?php endif ?>
  </table></div></div>
  <form method="post" action="?p=rh_func" class="card" id="form-func"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)($editF['id'] ?? 0) ?>">
    <h2><?= $editF ? 'Corrigir ' . h($editF['nome']) : 'Cadastrar funcionário' ?></h2>
    <div class="rec-form">
      <label>Nome<input name="f[nome]" value="<?= $vE('nome') ?>" required maxlength="80"></label>
      <label>CPF<input name="f[cpf]" value="<?= h(rh_cpf((string)($editF['cpf'] ?? ''))) ?>" inputmode="numeric" placeholder="000.000.000-00"></label>
      <label>Função<input name="f[funcao]" value="<?= $vE('funcao') ?>" maxlength="60" placeholder="ex.: Técnico de campo"></label>
      <?php if ($verSal): ?>
      <label>Salário R$<input name="f[salario]" value="<?= h(brl((string)($editF['salario'] ?? ''))) ?>" inputmode="decimal" placeholder="2.200,00"></label>
      <label>Jornada (horas por mês)<input name="f[jornada]" value="<?= $vE('jornada') ?>" inputmode="numeric" placeholder="<?= h($cfgH['jornada']) ?> (padrão)"></label>
      <label>Complemento fixo por mês R$<input name="f[compl_fixo]" value="<?= h(brl((string)($editF['compl_fixo'] ?? ''))) ?>" inputmode="decimal" placeholder="em branco: não tem"></label>
      <?php endif ?>
    </div>
    <div class="row" style="margin-top:10px"><button class="pri" name="acao" value="rh_func_salvar"><?= $editF ? 'Salvar correção' : 'Cadastrar' ?></button><?php if ($editF): ?><a href="?p=rh_func">Cancelar</a><?php endif ?></div>
  </form>
  <?php if ($admin): ?>
  <form method="post" action="?p=rh_func" class="card"><?= csrf_campo() ?><input type="hidden" name="acao" value="rh_empresa_salvar">
    <h2>Cabeçalho do recibo <span class="small">só o admin</span></h2>
    <div class="rec-form">
      <label>Nome da empresa<input name="nome" value="<?= h($emp['nome']) ?>" maxlength="80" required></label>
      <label>CNPJ<input name="cnpj" value="<?= h(rh_cnpj($emp['cnpj'])) ?>" inputmode="numeric" placeholder="00.000.000/0000-00"></label>
      <label>Cidade (local da assinatura)<input name="cidade" value="<?= h($emp['cidade']) ?>" maxlength="60" placeholder="em branco: linha para escrever"></label>
    </div>
    <div class="row" style="margin-top:10px"><button class="pri">Salvar cabeçalho</button></div>
  </form>
  <?php endif ?>

<?php elseif ($p === 'rixc'):
    $cfgX = rixc_config();
    $dsP = rixc_desp_pessoas();
    $rhPad = $cfgX['despesas'][(string)($cfgX['regras']['rh.horas'][''] ?? '')]['nome'] ?? '';
    $pesX = rixc_pessoas_conhecidas();
    $ultX = db()->query('SELECT * FROM recibos_ixc ORDER BY id DESC LIMIT 30')->fetchAll();
    $lstX = rixc_despesas_ixc();
    $fnP = rixc_forn_pessoas();
    $cpfP = recibos_cpfs();
    // campo de cada despesa: lista das contas contábeis analíticas do IXC (ou, se não vier a lista, o nº de uma conta a pagar modelo)
    // campo de cada despesa: digita o código da conta contábil analítica do IXC (ex.: 328) ou procura pelo nome
    $nomeConta = [];
    foreach ($lstX['contas'] as $x) $nomeConta[$x['id']] = $x;
    $selM = function (string $id, array $d) use ($lstX, $nomeConta): string {
        $atual = (string)($d['conta'] ?? '');
        $o = '<input name="despesas[' . h($id) . '][conta]" value="' . h($atual !== '' && isset($nomeConta[$atual]) ? $nomeConta[$atual]['nome'] : $atual) . '" list="contas-ixc" placeholder="código, ex.: 328" style="min-width:420px" autocomplete="off">';
        if ($atual !== '') {
            $o .= '<br><span class="small">' . (isset($nomeConta[$atual]) ? ($nomeConta[$atual]['n'] ? 'já usada em ' . $nomeConta[$atual]['n'] . ' conta(s) a pagar no IXC' : 'ainda não usada em conta a pagar no IXC') : ($lstX['contas'] ? '<span class="q">código ' . h($atual) . ' não está na lista de contas de despesa do IXC: confira</span>' : 'conta contábil ' . h($atual))) . '</span>';
        } elseif ((string)($d['modelo'] ?? '') !== '') {
            $o .= '<br><span class="small">hoje usa a conta a pagar modelo nº ' . h($d['modelo']) . '</span>';
        }
        return $o;
    };
    $selD = function (string $nome, string $atual, string $vazio) use ($cfgX): string {
        $o = '<select name="' . h($nome) . '"><option value="">' . h($vazio) . '</option>';
        foreach ($cfgX['despesas'] as $id => $d) $o .= '<option value="' . h((string)$id) . '"' . ((string)$id === $atual ? ' selected' : '') . '>' . h($d['nome']) . '</option>';
        return $o . '</select>';
    };
?>
  <div class="topo"><div><h1>Contas a pagar no IXC</h1><p class="small">Na tela Recibos, o botão "Lançar no IXC" cria uma conta a pagar no IXC para cada conta de despesa de cada recibo. Exemplo: um recibo com comissão e hora extra vira duas contas a pagar, uma em Comissões e outra em Custos de salário. A liquidação continua à mão no IXC. O mesmo recibo nunca é lançado duas vezes: se crescer depois, vai só a diferença.</p></div></div>
  <?php if (!rixc_ligado()): ?><div class="msg">Está desligado no servidor. Para ligar, no config.php coloque <b>'enviar_contas_pagar' => true</b> dentro de 'ixc'. Dá para deixar tudo configurado aqui antes.</div><?php endif ?>
  <form method="post" action="?p=rixc" class="card row"><?= csrf_campo() ?><input type="hidden" name="acao" value="rixc_buscar">
    <button class="pri"><?= $lstX['em'] ? 'Buscar no IXC de novo' : 'Buscar no IXC (contas contábeis e fornecedores)' ?></button>
    <span class="small"><?= $lstX['em'] ? 'Última busca: ' . h($lstX['em']) . ', ' . count($lstX['contas']) . ' conta(s) contábil(eis), ' . count($lstX['forns']) . ' fornecedor(es)' . ($lstX['contas'] && $lstX['campo'] === '' ? ' (ATENÇÃO: não achei o campo da conta contábil nas contas a pagar)' : '') . '. ' : '' ?>Só lê, não grava nada no IXC.</span></form>
  <form method="post" action="?p=rixc" class="card"><?= csrf_campo() ?><input type="hidden" name="acao" value="rixc_cfg">
    <h2>1. Contas de despesa</h2>
    <p class="small">Clique primeiro em "Buscar no IXC" (logo acima). Em cada linha, digite o código da conta contábil analítica do IXC (o mesmo ID da tela do IXC, ex.: 328) ou comece a digitar o nome para procurar. Filial, conta e forma de pagamento vêm da última conta a pagar lançada no IXC com essa conta contábil. Para criar uma linha nova, escreva o nome na última linha. Para tirar uma, apague o nome.</p>
    <datalist id="contas-ixc"><?php foreach ($lstX['contas'] as $x): ?><option value="<?= h($x['nome']) ?>"><?php endforeach ?></datalist>
    <div class="tw"><table class="rec"><thead><tr><th>Nome</th><th>Código da conta contábil analítica no IXC</th></tr></thead>
      <?php foreach ($cfgX['despesas'] as $id => $d): ?><tr><td><input name="despesas[<?= h((string)$id) ?>][nome]" value="<?= h($d['nome']) ?>" maxlength="60"></td><td><?= $selM((string)$id, $d) ?><?= ($d['conta'] ?? '') === '' && ($d['modelo'] ?? '') === '' ? ' <span class="pill q">falta</span>' : '' ?></td></tr><?php endforeach ?>
      <tr><td><input name="despesas[novo][nome]" placeholder="nova: ex. Salário técnico" maxlength="60"></td><td><?= $selM('novo', []) ?></td></tr>
    </table></div>
    <input type="hidden" name="grupos" value="">
    <h2>2. Para onde vai cada tipo de pagamento</h2>
    <p class="small">Vale para todo mundo. As linhas do <b>RH</b> (horas, sobreaviso, complemento, pagamento extra, DSR) podem ir para outra conta conforme a pessoa: isso se escolhe embaixo, em "Cada pessoa" (ex.: técnico em Salário técnico, administrativo em Salário administrativo). "Não lança" deixa esse tipo fora do IXC.</p>
    <div class="tw"><table class="rec"><thead><tr><th>Tipo de pagamento</th><th>Conta de despesa</th></tr></thead>
      <?php foreach (RIXC_TIPOS as $t => $tn): ?><tr><td><?= h($tn) ?></td><td><?= $selD("regras[$t][_]", (string)($cfgX['regras'][$t][''] ?? ''), 'não lança') ?></td></tr><?php endforeach ?>
    </table></div>
    <h2>3. Fornecedor e vencimento</h2>
    <div class="rec-form">
      <label>Fornecedor padrão (para quem não tiver fornecedor)<input name="forn_padrao" value="<?= h(rixc_forn_rotulo((string)$cfgX['forn_padrao'], $lstX['forns'])) ?>" list="forns-ixc" placeholder="digite para procurar"></label>
      <label>Vencimento: dias depois do lançamento<input name="venc_dias" value="<?= (int)$cfgX['venc_dias'] ?>" inputmode="numeric"></label>
      <label class="larga op"><input type="checkbox" name="so_padrao" value="1" <?= $cfgX['so_padrao'] ? 'checked' : '' ?> style="width:18px;height:18px">Lançar tudo no fornecedor padrão (não procurar a pessoa pelo CPF)</label>
    </div>
    <p class="small">O fornecedor de cada pessoa se escolhe mais abaixo, em "Cada pessoa". Se ficar em branco, o portal procura pelo CPF e pelo nome nos fornecedores do IXC; se não achar, vai no fornecedor padrão, com o nome e o CPF na descrição.</p>
    <div class="row" style="margin-top:10px"><button class="pri">Salvar</button></div>
  </form>
  <form method="post" action="?p=rixc" class="card row"><?= csrf_campo() ?><input type="hidden" name="acao" value="rixc_modelo">
    <label class="op">Conferir uma conta modelo no IXC: nº <input name="modelo" inputmode="numeric" size="10"></label><button>Conferir</button><span class="small">Só lê, não grava nada no IXC.</span></form>
  <datalist id="forns-ixc"><?php foreach ($lstX['forns'] as $f): ?><option value="<?= h($f['nome'] . ' (#' . $f['id'] . ')') ?>"><?php endforeach ?></datalist>
  <form method="post" action="?p=rixc" class="card"><?= csrf_campo() ?><input type="hidden" name="acao" value="rixc_pessoas">
    <h2>Cada pessoa: fornecedor e conta de despesa no IXC</h2>
    <p class="small"><?= $lstX['forns'] ? 'Digite no campo para procurar o fornecedor na lista do IXC. Quem já veio preenchido em cinza foi achado pelo CPF ou pelo nome: confira e salve.' : 'Clique em "Buscar no IXC" lá em cima para trazer a lista de fornecedores.' ?><br>"Conta de salário": para onde vão as horas, sobreaviso, complemento e pagamentos extras dessa pessoa (ex.: técnico → Salário técnico, administrativo → Salário administrativo). Comissões e serviços seguem o item 2.</p>
    <div class="tw"><table class="rec"><thead><tr><th>Pessoa</th><th>Fornecedor no IXC</th><th>Conta de salário (RH)</th></tr></thead>
      <?php foreach ($pesX as $k => $n): $fId = $fnP[$k] ?? ''; [$sugF, $comoF] = $fId === '' ? rixc_forn_sugerido($k, $cpfP[$k] ?? '', $lstX['forns']) : ['', '']; ?>
      <tr><td><b><?= h($n) ?></b><?= ($cpfP[$k] ?? '') !== '' ? '<br><span class="small">CPF ' . h(rh_cpf($cpfP[$k])) . '</span>' : '' ?><input type="hidden" name="pg[<?= h($k) ?>][nome]" value="<?= h($n) ?>"></td>
        <td><input name="pg[<?= h($k) ?>][forn]" value="<?= h(rixc_forn_rotulo($fId !== '' ? $fId : $sugF, $lstX['forns'])) ?>" list="forns-ixc" placeholder="<?= $lstX['forns'] ? 'digite o nome' : 'nº do fornecedor' ?>" style="min-width:320px<?= $sugF !== '' ? ';color:#64748b' : '' ?>"><?= $sugF !== '' ? '<br><span class="small">achado pelo ' . h($comoF) . ', falta salvar</span>' : ($fId === '' ? '<br><span class="small q">sem fornecedor: vai no padrão</span>' : '') ?></td>
        <td><?= $selD("pg[$k][desp]", (string)($dsP[$k] ?? ''), 'a do item 2' . ($rhPad !== '' ? ' (' . $rhPad . ')' : '')) ?></td></tr>
      <?php endforeach ?>
      <?php if (!$pesX): ?><tr><td colspan="3" class="small">Ninguém cadastrado ainda.</td></tr><?php endif ?>
    </table></div>
    <div class="row" style="margin-top:10px"><button class="pri">Salvar</button></div>
  </form>
  <div class="card"><h2>Últimas contas lançadas no IXC</h2><div class="tw"><table class="rec">
    <thead><tr><th>Quando</th><th>Recibo de</th><th>Pessoa</th><th>Despesa</th><th class="r">Valor</th><th>Conta no IXC</th><th>Quem</th><th></th></tr></thead>
    <?php foreach ($ultX as $u): ?><tr><td class="small"><?= h($u['lancado_em']) ?></td><td><?= h(mes_nome($u['mes'])) ?></td><td><?= h($u['nome']) ?></td><td><?= h($u['despesa_nome']) ?></td><td class="n r"><?= rh_rs((float)$u['valor']) ?></td><td class="n">#<?= h($u['ixc_id']) ?></td><td class="small"><?= h($u['lancado_por']) ?></td><td><form method="post" class="in" onsubmit="return confirm('Só use se a conta #<?= h($u['ixc_id']) ?> já foi EXCLUÍDA no IXC. Liberar o recibo para lançar de novo?')"><?= csrf_campo() ?><input type="hidden" name="acao" value="rixc_liberar"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>"><button class="del" title="Use depois de excluir a conta no IXC">Liberar para lançar de novo</button></form></td></tr><?php endforeach ?>
    <?php if (!$ultX): ?><tr><td colspan="8" class="small">Nada lançado ainda.</td></tr><?php endif ?>
  </table></div></div>

<?php elseif ($p === 'colab'):
    $lstC = colab_lista_ixc();
    $cadC = colab_cadastrados();
    [$vendNome, $vendId] = colab_vendedores();
    $ignC = colab_ignorados();
    $cpfC = recibos_cpfs();
    $verC = in_array($_GET['ver'] ?? '', ['todos', 'escondidos'], true) ? $_GET['ver'] : 'ativos';
    $linhasC = array_values(array_filter($lstC['lista'], fn($o) => $verC === 'escondidos' ? isset($ignC[$o['id']]) : (!isset($ignC[$o['id']]) && ($verC === 'todos' || $o['ativo']))));
    usort($linhasC, fn($x, $y) => strcmp($x['nome'], $y['nome']));
    $jaC = fn($o) => !empty(array_filter($cadC[colab_chave($o['nome'])] ?? []));
    $repC = colab_repetidos();
?>
  <div class="topo"><div><h1>Colaboradores do IXC</h1><p class="small">Busca a lista de funcionários do IXC (só leitura, nada é gravado lá). Marque em que área cada colaborador recebe e salve: o portal cadastra nas listas de Instalação, Recolhimento e RH, e grava o CPF para os recibos. Desmarcar tira da lista da área, sem apagar o histórico. Quem não é colaborador de verdade, marque "Não é colaborador" para sumir desta tela.</p></div></div>
  <form method="post" action="?p=colab&amp;ver=<?= h($verC) ?>" class="card row"><?= csrf_campo() ?><input type="hidden" name="acao" value="colab_buscar">
    <button class="pri"><?= $lstC['em'] ? 'Buscar de novo no IXC' : 'Buscar colaboradores no IXC' ?></button>
    <span class="small"><?= $lstC['em'] ? 'Última busca: ' . h($lstC['em']) . ' · ' . count($lstC['lista']) . ' no IXC' : 'Ainda não buscou.' ?></span>
  </form>
  <?php if ($repC): ?>
  <div class="card" id="repetidos"><h2>Cadastros que parecem repetidos (<?= count($repC) ?>)</h2>
    <p class="small" style="margin:0 0 8px">A mesma pessoa cadastrada duas vezes com o nome um pouco diferente (ex.: um digitado à mão e outro vindo do IXC). Escolha qual nome fica: tudo que era do outro (O.S, lançamentos, pagamentos) passa para ele e o outro some. Se não for a mesma pessoa, é só deixar como está.</p>
    <div class="tw"><table class="rec"><thead><tr><th>Lista</th><th>Cadastro 1</th><th>Cadastro 2</th><th>Qual fica?</th></tr></thead>
    <?php foreach ($repC as [$pR, $xR, $yR]): $descR = fn($z) => '<b>' . h($z['nome']) . '</b><br><span class="small">' . $z['usos'] . ' uso' . ($z['usos'] === 1 ? '' : 's') . ($z['ixc'] ? ' · nome do IXC' : '') . ($z['ativo'] ? '' : ' · escondido') . '</span>'; ?>
      <tr><td><?= h(COLAB_PAPEIS[$pR][1]) ?></td><td><?= $descR($xR) ?></td><td><?= $descR($yR) ?></td>
        <td><div class="acoes"><?php foreach ([[$xR, $yR], [$yR, $xR]] as [$fR, $sR]): ?><form method="post" action="?p=colab&amp;ver=<?= h($verC) ?>#repetidos" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="colab_unir"><input type="hidden" name="papel" value="<?= h($pR) ?>"><input type="hidden" name="fica" value="<?= (int)$fR['id'] ?>"><input type="hidden" name="sai" value="<?= (int)$sR['id'] ?>"><button<?= $fR['ixc'] && !$sR['ixc'] ? ' class="pri"' : '' ?>>Ficar <?= h($fR['nome']) ?></button></form><?php endforeach ?></div></td></tr>
    <?php endforeach ?></table></div></div>
  <?php endif ?>
  <?php if ($lstC['em']): ?>
  <div class="row noprint" style="margin:0 0 10px">
    <?php foreach (['ativos' => 'Ativos no IXC', 'todos' => 'Todos (com inativos)', 'escondidos' => 'Não colaboradores (' . count($ignC) . ')'] as $kv => $tv): ?><a class="bt<?= $verC === $kv ? ' pri' : '' ?>" href="?p=colab&amp;ver=<?= $kv ?>"><?= h($tv) ?></a><?php endforeach ?>
  </div>
  <?php if ($verC === 'escondidos'): ?>
  <div class="card"><div class="tw"><table class="rec"><thead><tr><th>Nome no IXC</th><th></th></tr></thead>
    <?php foreach ($linhasC as $o): ?><tr><td><?= h($o['nome']) ?></td><td><form method="post" action="?p=colab&amp;ver=escondidos" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="colab_mostrar"><input type="hidden" name="ixc_id" value="<?= h($o['id']) ?>"><button>Voltar para a lista</button></form></td></tr><?php endforeach ?>
    <?php if (!$linhasC): ?><tr><td colspan="2" class="small">Ninguém marcado como não colaborador.</td></tr><?php endif ?>
  </table></div></div>
  <?php else: ?>
  <form method="post" action="?p=colab&amp;ver=<?= h($verC) ?>" class="card" id="colab-form"><?= csrf_campo() ?><input type="hidden" name="acao" value="colab_salvar">
    <p class="small"><?= count($linhasC) ?> na lista · <?= count(array_filter($linhasC, $jaC)) ?> já cadastrados em alguma área. Vendedor não é criado aqui (precisa de usuário e senha do app, em Configurações → Usuários): a coluna só mostra quem já é.</p>
    <div class="tw"><table class="rec">
      <thead><tr><th>Nome no IXC</th><th>CPF</th><?php foreach (COLAB_PAPEIS as [, $tp]): ?><th class="c"><?= h($tp) ?></th><?php endforeach ?><th>Vendedor</th><th class="c">Não é colaborador</th></tr></thead>
      <?php foreach ($linhasC as $o): $kC = colab_chave($o['nome']); $iC = h($o['id']); $vd = $vendId[$o['id']] ?? ($vendNome[recibo_chave($o['nome'])] ?? ''); ?>
      <tr data-colab><td><b><?= h($o['nome']) ?></b><?= $o['ativo'] ? '' : ' <span class="pill er">inativo no IXC</span>' ?><input type="hidden" name="c[<?= $iC ?>][x]" value="1"></td>
        <td><input name="c[<?= $iC ?>][cpf]" value="<?= h(rh_cpf($cpfC[recibo_chave($o["nome"])] ?? $o["cpf"])) ?>" inputmode="numeric" placeholder="000.000.000-00" size="14" aria-label="CPF de <?= h($o['nome']) ?>"></td>
        <?php foreach (COLAB_PAPEIS as $pp => [, $tp]): ?><td class="c"><input type="checkbox" name="c[<?= $iC ?>][p][<?= $pp ?>]" value="1" <?= !empty($cadC[$kC][$pp]) ? 'checked' : '' ?> aria-label="<?= h($tp) ?>: <?= h($o['nome']) ?>"></td><?php endforeach ?>
        <td><?= $vd !== '' ? '<span class="pill ok">' . h($vd) . '</span>' : '<span class="small">—</span>' ?></td>
        <td class="c"><input type="checkbox" name="c[<?= $iC ?>][ign]" value="1" aria-label="Não é colaborador: <?= h($o['nome']) ?>"></td></tr>
      <?php endforeach ?>
      <?php if (!$linhasC): ?><tr><td colspan="<?= 4 + count(COLAB_PAPEIS) ?>" class="small">Ninguém nesta lista.</td></tr><?php endif ?>
    </table></div>
    <div class="row" style="margin-top:10px"><button class="pri">Salvar o que marquei</button><span class="small">Só as linhas que você mexeu são gravadas.</span></div>
  </form>
  <script>
  // manda só as linhas mexidas (lista grande passaria do limite de campos do PHP)
  (function () {
    var f = document.getElementById('colab-form');
    f.addEventListener('change', function (e) { var tr = e.target.closest('tr[data-colab]'); if (tr) tr.dataset.mudou = '1'; });
    f.addEventListener('submit', function () {
      f.querySelectorAll('tr[data-colab]').forEach(function (tr) { if (!tr.dataset.mudou) tr.querySelectorAll('input').forEach(function (i) { i.disabled = true; }); });
    });
  })();
  </script>
  <?php endif ?>
  <?php endif ?>

<?php elseif ($p === 'serv'):
    $lsS = serv_lancamentos();
    $sdS = serv_saldos($lsS);
    $eqS = serv_equipes();
    $obS = serv_obras();
    $mesS = date('Y-m');
    $noMes = fn(string $k) => array_sum(array_map(fn($l) => (float)$l['valor'], array_filter($lsS, fn($l) => $l['k'] === $k && str_starts_with($l['data'], $mesS))));
    $faltaS = array_sum(array_map(fn($r) => max(0, $r['falta']), $sdS));
    $comS = count(array_filter($sdS, fn($r) => $r['falta'] > 0.004));
    $cardsS = array_filter($eqS, fn($e, $id) => $e['ativo'] || abs($sdS[$id]['falta']) > 0.004, ARRAY_FILTER_USE_BOTH);
    $porObra = serv_por_obra($lsS);
?>
  <div class="topo"><div><h1>Serviços em execução</h1><p class="small">O que cada equipe já fez, quanto já foi pago e quanto ainda falta acertar. Cada serviço lançado soma; cada pagamento desconta, até zerar.</p></div>
    <div class="row"><?php if ($pode('serv.lanc')): ?><a class="bt pri" href="?p=serv_lancar&amp;k=s">+ Lançar serviço feito</a><?php endif ?><?php if ($pode('serv.pag')): ?><a class="bt cta" href="?p=serv_lancar&amp;k=p">+ Lançar pagamento</a><?php endif ?></div></div>
  <div class="kpis">
    <div class="kpi forte"><span>Falta pagar (total)</span><b><?= rh_rs($faltaS) ?></b><small><?= $comS ?> equipe(s) com saldo</small></div>
    <div class="kpi"><span>Serviços em <?= h(mb_strtolower(mes_nome($mesS))) ?></span><b><?= rh_rs($noMes('s')) ?></b><small>lançados no mês</small></div>
    <div class="kpi"><span>Pago em <?= h(mb_strtolower(mes_nome($mesS))) ?></span><b class="ok"><?= rh_rs($noMes('p')) ?></b><small>descontado do saldo</small></div>
    <div class="kpi"><span>Serviços desde o início</span><b><?= rh_rs(array_sum(array_column($sdS, 'servicos'))) ?></b><small>todas as obras</small></div>
  </div>
  <?php if (!$eqS): ?><div class="msg">Ainda não tem equipe cadastrada. <?= $pode('serv.cad') ? 'Cadastre primeiro em <a href="?p=serv_cad">Equipes, obras e preços</a>.' : 'Peça ao admin para cadastrar.' ?></div><?php endif ?>
  <div class="serv-cards"><?php foreach ($cardsS as $id => $e): $r = $sdS[$id]; ?>
    <div class="card serv-eq">
      <div class="row" style="justify-content:space-between;align-items:start"><div><b class="quem"><?= h($e['nome']) ?></b><br><span class="small"><?= h(SERV_EQUIPE_TIPOS[$e['tipo']] ?? '') ?><?= $e['ativo'] ? '' : ' · inativa' ?></span></div>
        <?= $r['falta'] > 0.004 ? '<span class="pill q">com saldo</span>' : ($r['falta'] < -0.004 ? '<span class="pill mu">com crédito</span>' : '<span class="pill ok">tudo acertado</span>') ?></div>
      <div><span class="small">Falta pagar</span><div class="tot <?= $r['falta'] > 0.004 ? 'er' : 'ok' ?>"><?= rh_rs($r['falta']) ?></div></div>
      <div class="small">Serviços <?= rh_rs($r['servicos']) ?> · pago <?= rh_rs($r['pago']) ?><?= $r['ultimo'] !== '' ? '<br>Último lançamento ' . h(rh_dt($r['ultimo'])) : '' ?></div>
      <div class="row"><a class="bt" href="?p=serv_extrato&amp;e=<?= (int)$id ?>">Ver extrato</a>
        <?php if ($pode('serv.lanc') && $e['ativo']): ?><a class="bt" href="?p=serv_lancar&amp;k=s&amp;e=<?= (int)$id ?>">+ Serviço</a><?php endif ?>
        <?php if ($pode('serv.pag') && $r['falta'] > 0.004): ?><a class="bt pri" href="?p=serv_lancar&amp;k=p&amp;e=<?= (int)$id ?>">+ Pagamento</a><?php endif ?></div>
    </div><?php endforeach ?></div>
  <?php if ($porObra): ?>
  <div class="card"><h2>Saldo por obra</h2><p class="small" style="margin:0 0 8px">O que cada obra já custou. O pago é o que os pagamentos já quitaram dos serviços dela (o pagamento abate primeiro o serviço mais antigo da equipe).</p>
    <div class="tw"><table class="rec"><thead><tr><th>Obra / local</th><th>Tipo de rede</th><th class="r">Serviços</th><th class="r">Pago</th><th class="r">Falta pagar</th></tr></thead>
    <?php foreach ($porObra as $oid => $r): $o = $obS[$oid] ?? null; ?>
      <tr><td><b><?= h($o['nome'] ?? 'Sem obra') ?></b><?= !empty($o['concluida']) ? ' <span class="pill mu">concluída</span>' : '' ?></td><td><?= h($o ? SERV_REDES[$o['rede']] ?? '' : '—') ?></td>
        <td class="n r"><?= rh_rs($r['servicos']) ?></td><td class="n r"><?= rh_rs($r['pago']) ?></td><td class="n r"><b><?= rh_rs($r['falta']) ?></b></td></tr>
    <?php endforeach ?></table></div></div>
  <?php endif ?>

<?php elseif ($p === 'serv_extrato'):
    $eid = (int)($_GET['e'] ?? 0);
    $eqX = serv_equipe($eid);
    if (!$eqX): ?><div class="msg">Equipe não encontrada. <a href="?p=serv">Voltar para os saldos</a>.</div><?php else:
    $lsX = serv_lancamentos($eid);
    $sdX = serv_saldos($lsX)[$eid];
    $obX = serv_obras();
    $oX = (int)($_GET['o'] ?? 0);
    $obrasX = array_unique(array_map(fn($l) => (int)$l['obra_id'], array_filter($lsX, fn($l) => $l['k'] === 's')));
    $linkX = '?p=serv_extrato&amp;e=' . $eid . ($oX ? '&amp;o=' . $oX : '');
?>
  <div class="topo"><div><h1><?= h($eqX['nome']) ?></h1><p class="small"><?= h(SERV_EQUIPE_TIPOS[$eqX['tipo']] ?? '') ?><?= $eqX['contato'] !== '' ? ' · ' . h($eqX['contato']) : '' ?></p></div>
    <div class="row noprint"><a class="bt" href="?p=serv">← Saldos</a><?php if ($pode('serv.lanc') && $eqX['ativo']): ?><a class="bt pri" href="?p=serv_lancar&amp;k=s&amp;e=<?= $eid ?>">+ Serviço</a><?php endif ?><?php if ($pode('serv.pag')): ?><a class="bt cta" href="?p=serv_lancar&amp;k=p&amp;e=<?= $eid ?>">+ Pagamento</a><?php endif ?></div></div>
  <div class="kpis">
    <div class="kpi"><span>Serviços feitos</span><b><?= rh_rs($sdX['servicos']) ?></b></div>
    <div class="kpi"><span>Já pago</span><b class="ok"><?= rh_rs($sdX['pago']) ?></b></div>
    <div class="kpi forte"><span><?= $sdX['falta'] < -0.004 ? 'Crédito da equipe' : 'Falta pagar' ?></span><b><?= rh_rs(abs($sdX['falta'])) ?></b></div>
  </div>
  <div class="card">
    <form method="get" class="row noprint" style="justify-content:space-between"><input type="hidden" name="p" value="serv_extrato"><input type="hidden" name="e" value="<?= $eid ?>">
      <h2 style="margin:0">Extrato</h2>
      <?php if (count($obrasX) > 1): ?><select name="o" aria-label="Obra" data-auto><option value="0">Todas as obras</option><?php foreach ($obrasX as $oid): ?><option value="<?= $oid ?>" <?= $oid === $oX ? 'selected' : '' ?>><?= h($obX[$oid]['nome'] ?? 'Sem obra') ?></option><?php endforeach ?></select><noscript><button>Filtrar</button></noscript><?php endif ?></form>
    <p class="small" style="margin:4px 0 8px">Igual extrato de banco: cada serviço soma, cada pagamento desconta. A última coluna é quanto faltava pagar naquele dia.<?= $oX ? ' Filtrado por obra: os pagamentos continuam aparecendo, porque são da equipe toda.' : '' ?></p>
    <div class="tw"><table class="rec">
      <thead><tr><th>Data</th><th>O quê</th><th>Obra</th><th class="r">Serviço (+)</th><th class="r">Pagamento (−)</th><th class="r">Falta pagar</th><th class="noprint"></th></tr></thead>
      <?php foreach ($lsX as $l): if ($oX && $l['k'] === 's' && (int)$l['obra_id'] !== $oX) continue; ?>
      <tr><td class="n"><?= h(rh_dt($l['data'])) ?></td>
        <td><?= $l['k'] === 'p' ? '<span class="tp tp-segundo">Pagamento</span> ' . h($l['forma'] . ($l['descricao'] !== '' ? ' · ' . $l['descricao'] : '')) : h(serv_oque($l)) . '<br><span class="small">' . h(serv_qtd($l)) . '</span>' ?></td>
        <td><?= $l['k'] === 's' ? h($l['obra'] ?: '—') : '' ?></td>
        <td class="n r"><?= $l['k'] === 's' ? rh_rs((float)$l['valor']) : '' ?></td>
        <td class="n r ok"><?= $l['k'] === 'p' ? '− ' . rh_rs((float)$l['valor']) : '' ?></td>
        <td class="n r"><b><?= rh_rs($l['saldo']) ?></b></td>
        <td class="noprint"><div class="acoes"><?php if ($l['k'] === 'p' && $pode('recibos.serv')): ?><a class="bt" href="?p=recibos&amp;f=1&amp;mes=<?= h(substr($l['data'], 0, 7)) ?>&amp;o[]=serv&amp;g=1&amp;s[]=<?= h(urlencode(recibo_chave($eqX['nome']))) ?>" title="Recibo dos pagamentos do mês para a equipe assinar">Recibo</a><?php endif ?>
          <?php if ($pode($l['k'] === 's' ? 'serv.lanc' : 'serv.pag')): ?><a class="bt" href="?p=serv_lancar&amp;edit=<?= (int)$l['id'] ?>&amp;volta=<?= h(urlencode(ltrim(html_entity_decode($linkX), "?"))) ?>">Editar</a><form method="post" action="<?= $linkX ?>" class="in"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$l['id'] ?>"><button class="del" name="acao" value="serv_excluir" title="Excluir este lançamento (lançado por <?= h($l['lancado_nome']) ?>)">Excluir</button></form><?php endif ?></div></td></tr>
      <?php endforeach ?>
      <?php if (!$lsX): ?><tr><td colspan="7" class="small">Nada lançado para esta equipe ainda.</td></tr><?php endif ?>
    </table></div>
    <div class="row noprint" style="margin-top:12px;justify-content:flex-end"><button type="button" data-imprimir>Imprimir extrato para conferir com a equipe</button></div>
  </div>
  <?php endif ?>

<?php elseif ($p === 'serv_lista'):
    $lsL = array_values(array_filter(serv_lancamentos(), fn($l) => $l['k'] === 's'));
    $eqL = serv_equipes();
    $obL = serv_obras();
    $fe = (int)($_GET['e'] ?? 0);
    $fo = (int)($_GET['o'] ?? 0);
    $fs = in_array($_GET['s'] ?? '', ['aberto', 'parte', 'pago'], true) ? (string)$_GET['s'] : '';
    $fa = in_array($_GET['a'] ?? '', ['falta', 'ok', 'div'], true) ? (string)$_GET['a'] : '';
    $cbL = serv_cabos();
    $ft = preg_match('/^(c\d+|tocos|sem)$/', (string)($_GET['t'] ?? '')) ? (string)$_GET['t'] : '';
    $temTipo = fn(array $tp, string $k) => $k === 'tocos' || $k === 'sem' ? $tp[$k] > 0 : isset($tp['cabos'][(int)substr($k, 1)]);
    foreach ($lsL as &$l) $l['tp'] = serv_tipos($l);
    unset($l);
    $lsL = array_reverse(array_filter($lsL, fn($l) => (!$fe || (int)$l['equipe_id'] === $fe) && (!$fo || (int)$l['obra_id'] === $fo) && (!$fs || $l['sit'] === $fs)
        && (!$fa || ($fa === 'falta' ? $l['audit'] === '' : $l['audit'] === $fa)) && (!$ft || $temTipo($l['tp'], $ft))));
    $SIT = ['aberto' => ['Em aberto', 'q'], 'parte' => ['Pago em parte', 'q'], 'pago' => ['Quitado', 'ok']];
    $podeAud = $pode('serv.audit');
    $totT = serv_tipos_totais($lsL);
    // cartões: um por cabo ativo (e os inativos que aparecem na lista), mais tocos e sem tipo
    $TIPOS = [];
    foreach ($cbL as $cid => $c) if ($c['ativo'] || isset($totT['c' . $cid])) $TIPOS['c' . $cid] = ['Cabo ' . $c['nome'], ' m', $c['nome']];
    $TIPOS += ['tocos' => ['Tocos / postes de eucalipto', ' un', 'TOCOS'], 'sem' => ['Metros sem cabo', ' m', 'SEM CABO']];
    $zero = ['qtd' => 0.0, 'valor' => 0.0, 'conf' => 0.0, 'n' => 0];
    $nConf = count(array_filter($lsL, fn($l) => $l['audit'] === 'ok'));
    $nDiv = count(array_filter($lsL, fn($l) => $l['audit'] === 'div'));
    $qsL = http_build_query(array_filter(['p' => 'serv_lista', 'e' => $fe, 'o' => $fo, 's' => $fs, 'a' => $fa, 't' => $ft]));
    $audId = $podeAud ? (int)($_GET['aud'] ?? 0) : 0;
    $audL = $audId ? (array_values(array_filter($lsL, fn($l) => (int)$l['id'] === $audId))[0] ?? null) : null;
    $nq = fn(float $v) => $v > 0 ? serv_num($v) : '';
?>
  <div class="topo"><div><h1>Serviços lançados</h1><p class="small">Todos os serviços, do mais novo para o mais velho. O pagamento abate primeiro o serviço mais antigo da equipe, então dá para ver o que já está quitado e o que está em aberto. Na auditoria, confira cada serviço com a medição da terceirizada e marque conferido.</p></div>
    <?php if ($pode('serv.lanc')): ?><a class="bt pri" href="?p=serv_lancar&amp;k=s">+ Lançar serviço feito</a><?php endif ?></div>
  <div class="kpis serv-kpis">
    <?php foreach ($TIPOS as $k => [$tt, $un]): $r = $totT[$k] ?? $zero; ?>
    <a class="kpi serv-tp<?= $ft === $k ? ' sel' : '' ?>" href="?<?= h(http_build_query(array_filter(['p' => 'serv_lista', 'e' => $fe, 'o' => $fo, 's' => $fs, 'a' => $fa, 't' => $ft === $k ? '' : $k]))) ?>"><span><?= $tt ?></span><b<?= $k === 'sem' && $r['qtd'] > 0 ? ' class="q"' : '' ?>><?= serv_num($r['qtd']) . $un ?></b>
      <small><?= $k === 'sem' ? ($r['qtd'] > 0 ? 'separe na auditoria (' . $r['n'] . ' serviço' . ($r['n'] === 1 ? '' : 's') . ')' : 'todos com cabo') : ($r['valor'] > 0 ? rh_rs($r['valor']) . ' · ' : '') . 'conferido ' . serv_num($r['conf']) . $un ?></small></a>
    <?php endforeach ?>
    <div class="kpi"><span>Auditoria</span><b class="<?= $nConf === count($lsL) && $lsL ? 'ok' : '' ?>"><?= $nConf ?> de <?= count($lsL) ?></b><small>conferidos<?= $nDiv ? ' · <b class="er" style="font-size:inherit">' . $nDiv . ' diverge' . ($nDiv > 1 ? 'm' : '') . '</b>' : '' ?></small></div>
  </div>
  <?php if ($audL): $tpA = $audL['tp']; ?>
  <form method="post" action="?<?= h($qsL) ?>" class="card" id="form-aud"><?= csrf_campo() ?><input type="hidden" name="acao" value="serv_audit"><input type="hidden" name="id" value="<?= $audId ?>">
    <h2>Auditar serviço</h2>
    <p class="small" style="margin:0 0 10px"><b><?= h(rh_dt($audL['data'])) ?> · <?= h($audL['equipe']) ?></b> · <?= h(serv_oque($audL)) ?> · <?= h(serv_qtd($audL)) ?> = <b><?= rh_rs((float)$audL['valor']) ?></b><br>
      Confira com a medição da terceirizada e separe o que foi feito.<?= $tpA['manual'] ? '' : ((int)$audL['cabo_id'] ? ' Os metros já vêm no cabo escolhido no lançamento: corrija se a medição mostrar outra coisa.' : ' Os números abaixo foram sugeridos pelo texto da descrição: corrija se precisar.') ?></p>
    <div class="rec-form">
      <?php foreach ($cbL as $cid => $c): if (!$c['ativo'] && !isset($tpA['cabos'][$cid])) continue; ?>
      <label>Cabo <?= h($c['nome']) ?> (metros)<input name="au[cabo][<?= (int)$cid ?>]" inputmode="decimal" value="<?= $nq($tpA['cabos'][$cid] ?? 0) ?>" placeholder="0"></label><?php endforeach ?>
      <label>Tocos / postes de eucalipto (unidades)<input name="au[tocos]" inputmode="decimal" value="<?= $nq($tpA['tocos']) ?>" placeholder="0"></label>
      <label>Auditoria<select name="au[audit]"><?php foreach (SERV_AUDIT as $k => [$t]): ?><option value="<?= $k ?>" <?= $k === ($audL['audit'] === '' ? 'ok' : $audL['audit']) ? 'selected' : '' ?>><?= $t ?></option><?php endforeach ?></select></label>
      <label class="larga">O que diverge / observação<input name="au[obs]" maxlength="300" value="<?= h($audL['audit_obs']) ?>" placeholder="Ex.: a medição da FIBRA STAR dá 6.500 m, não 7.000"></label>
      <div class="larga row"><button class="pri">Salvar auditoria</button><a href="?<?= h($qsL) ?>">Cancelar</a></div>
    </div>
  </form>
  <?php endif ?>
  <div class="card">
    <form method="get" class="row"><input type="hidden" name="p" value="serv_lista">
      <select name="e" aria-label="Equipe" data-auto><option value="0">Todas as equipes</option><?php foreach ($eqL as $id => $e): ?><option value="<?= (int)$id ?>" <?= $id === $fe ? 'selected' : '' ?>><?= h($e['nome']) ?></option><?php endforeach ?></select>
      <select name="o" aria-label="Obra" data-auto><option value="0">Todas as obras</option><?php foreach ($obL as $id => $o): ?><option value="<?= (int)$id ?>" <?= $id === $fo ? 'selected' : '' ?>><?= h($o['nome']) ?></option><?php endforeach ?></select>
      <select name="s" aria-label="Situação" data-auto><option value="">Todas as situações</option><?php foreach ($SIT as $k => [$t]): ?><option value="<?= $k ?>" <?= $k === $fs ? 'selected' : '' ?>><?= $t ?></option><?php endforeach ?></select>
      <select name="a" aria-label="Auditoria" data-auto><option value="">Auditoria: todos</option><?php foreach (['falta' => 'Falta conferir', 'ok' => 'Conferidos', 'div' => 'Divergentes'] as $k => $t): ?><option value="<?= $k ?>" <?= $k === $fa ? 'selected' : '' ?>><?= $t ?></option><?php endforeach ?></select>
      <select name="t" aria-label="Tipo" data-auto><option value="">Todos os tipos</option><?php foreach ($TIPOS as $k => [$t]): ?><option value="<?= $k ?>" <?= $k === $ft ? 'selected' : '' ?>><?= $t ?></option><?php endforeach ?></select><noscript><button>Filtrar</button></noscript></form>
    <div class="tw" style="margin-top:10px"><table class="rec">
      <thead><tr><th>Data</th><th>Equipe</th><th>O que foi feito</th><th>Obra</th><th class="r">Qtd × valor</th><th class="r">Total</th><th>Situação</th><th>Auditoria</th><th>Lançado por</th></tr></thead>
      <?php foreach ($lsL as $l): $tp = $l['tp']; $chips = []; $ci = 0; foreach ($TIPOS as $k => [, $un, $t]) { $q = $k === 'tocos' || $k === 'sem' ? $tp[$k] : ($tp['cabos'][(int)substr($k, 1)] ?? 0); $cor = $k[0] === 'c' ? 'tp-c' . ($ci++ % 4) : 'tp-' . $k; if ($q > 0) $chips[] = '<span class="tp ' . $cor . ($tp['manual'] || ($k[0] === 'c' && (int)$l['cabo_id']) ? '' : ' auto') . '">' . h($t) . ' ' . serv_num($q) . $un . '</span>'; } $sug = !$tp['manual'] && !(int)$l['cabo_id']; ?>
      <tr<?= $l['audit'] === 'ok' ? ' class="aud-ok"' : ($audId === (int)$l['id'] ? ' class="aud-sel"' : '') ?>><td class="n"><?= h(rh_dt($l['data'])) ?></td><td><a href="?p=serv_extrato&amp;e=<?= (int)$l['equipe_id'] ?>"><b><?= h($l['equipe']) ?></b></a></td>
        <td><?= h(serv_oque($l)) ?><?= $chips ? '<div class="tps">' . implode('', $chips) . ($sug ? ' <span class="small" title="Sugerido pelo texto da descrição. Ajuste na auditoria ou escolha o cabo em Editar.">sugerido</span>' : '') . '</div>' : '' ?></td><td><?= h($l['obra'] ?: '—') ?></td>
        <td class="n r small"><?= h(serv_qtd($l)) ?></td><td class="n r"><b><?= rh_rs((float)$l['valor']) ?></b></td>
        <td><span class="pill <?= $SIT[$l['sit']][1] ?>"><?= $SIT[$l['sit']][0] ?></span><?= $l['sit'] === 'parte' ? '<br><span class="small">falta ' . rh_rs($l['falta']) . '</span>' : '' ?></td>
        <td class="aud"><?php if ($podeAud): ?><form method="post" action="?<?= h($qsL) ?>" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="serv_audit_ok"><input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
          <button class="chk<?= $l['audit'] === 'ok' ? ' on' : '' ?>" title="<?= $l['audit'] === 'ok' ? 'Desmarcar' : 'Marcar como conferido' ?>" aria-pressed="<?= $l['audit'] === 'ok' ? 'true' : 'false' ?>"><span aria-hidden="true">✓</span> <?= $l['audit'] === 'ok' ? 'Conferido' : 'Conferir' ?></button></form>
          <?php else: ?><span class="pill <?= SERV_AUDIT[$l['audit']][1] ?>"><?= SERV_AUDIT[$l['audit']][0] ?></span><?php endif ?>
          <?php if ($l['audit'] === 'div'): ?><div><span class="pill er">Diverge</span></div><?php endif ?>
          <?php if ($l['audit_obs'] !== ''): ?><div class="small" style="max-width:220px"><?= h($l['audit_obs']) ?></div><?php endif ?>
          <?php if ($l['audit'] !== '' && $l['audit_em'] !== ''): ?><div class="small"><?= h(rh_dt(substr($l['audit_em'], 0, 10))) ?> · <?= h(mb_strtoupper($l['audit_por'])) ?></div><?php endif ?>
          <?php if ($podeAud): ?><a class="small" href="?<?= h($qsL) ?>&amp;aud=<?= (int)$l['id'] ?>#form-aud">Separar / divergência</a><?php endif ?></td>
        <td class="small"><?= h($l['lancado_nome']) ?><?php if ($pode('serv.lanc')): ?><br><a href="?p=serv_lancar&amp;edit=<?= (int)$l['id'] ?>&amp;volta=<?= h(urlencode($qsL)) ?>">Editar</a><?php endif ?></td></tr>
      <?php endforeach ?>
      <?php if (!$lsL): ?><tr><td colspan="9" class="small">Nenhum serviço<?= $fe || $fo || $fs || $fa || $ft ? ' com esse filtro' : ' lançado ainda' ?>.</td></tr><?php else: ?>
      <tfoot><tr><td colspan="5">Total da lista (<?= count($lsL) ?>)</td><td class="n r"><?= rh_rs(array_sum(array_map(fn($l) => (float)$l['valor'], $lsL))) ?></td><td class="n small">falta <?= rh_rs(array_sum(array_column($lsL, 'falta'))) ?></td><td class="n small" colspan="2">conferido <?= rh_rs(array_sum(array_map(fn($l) => $l['audit'] === 'ok' ? (float)$l['valor'] : 0, $lsL))) ?></td></tr></tfoot><?php endif ?>
    </table></div>
  </div>

<?php elseif ($p === 'serv_lancar'):
    $edL = serv_lanc_um((int)($_GET['edit'] ?? $servForm['id'] ?? 0));
    if ($edL && !$pode($edL['k'] === 's' ? 'serv.lanc' : 'serv.pag')) $edL = null;
    if ($edL) {
        $_GET['k'] = $edL['k'];
        $servForm ??= ['id' => $edL['id'], 'equipe_id' => $edL['equipe_id'], 'data' => $edL['data'], 'obra_id' => $edL['obra_id'], 'preco_id' => $edL['preco_id'],
            'qtd' => (int)$edL['preco_id'] ? serv_num((float)$edL['qtd']) : '', 'unitario' => (int)$edL['preco_id'] ? brl($edL['unitario']) : '', 'valor' => (int)$edL['preco_id'] ? '' : brl($edL['valor']),
            'forma' => $edL['forma'], 'descricao' => $edL['descricao'], 'cabo_id' => $edL['cabo_id']];
    }
    $voltaL = preg_match('/^p=serv_(lista|extrato)\b/', (string)($_GET['volta'] ?? $_POST['volta'] ?? '')) ? (string)($_GET['volta'] ?? $_POST['volta']) : 'p=serv_lista';
    $kL = ($_GET['k'] ?? '') === 'p' ? 'p' : 's';
    if ($kL === 's' && !$pode('serv.lanc')) $kL = 'p';
    if ($kL === 'p' && !$pode('serv.pag')) $kL = 's';
    $eqL = serv_equipes();
    $sdL = serv_saldos();
    $eSel = (int)($servForm['equipe_id'] ?? ($_GET['e'] ?? 0));
    $vL = fn(string $k, string $pad = '') => h((string)($servForm[$k] ?? $pad));
    $prL = array_filter(serv_precos(), fn($pr, $id) => $pr['ativo'] || $id === (int)($servForm['preco_id'] ?? 0), ARRAY_FILTER_USE_BOTH);
    $pSel = (int)($servForm['preco_id'] ?? array_key_first($prL) ?? 0);
?>
  <?php if ($edL): ?>
  <div class="topo"><div><h1>Corrigir <?= $kL === 's' ? 'serviço' : 'pagamento' ?></h1><p class="small">Lançado por <?= h(mb_strtoupper($edL['lancado_por'])) ?> em <?= h(rh_dt(substr($edL['lancado_em'], 0, 10))) ?>. A correção fica registrada no histórico (antes e depois).<?= $kL === 's' && $edL['split'] !== null ? ' Se mudar o cabo, o serviço ou a quantidade, a separação da auditoria volta a ser a automática.' : '' ?></p></div>
    <a class="bt" href="?<?= h($voltaL) ?>">← Voltar</a></div>
  <?php else: ?>
  <div class="topo"><div><h1>Serviços em execução · Lançar</h1><p class="small">Lance o serviço assim que ele for feito, para não esquecer. Na hora de acertar, lance o pagamento (pode ser parcial): ele desconta do que falta pagar.</p></div>
    <a class="bt" href="?p=serv">← Saldos</a></div>
  <?php endif ?>
  <?php if (!$eqL): ?><div class="msg">Ainda não tem equipe cadastrada. <?= $pode('serv.cad') ? 'Cadastre primeiro em <a href="?p=serv_cad">Equipes, obras e preços</a>.' : 'Peça ao admin para cadastrar.' ?></div>
  <?php else: ?>
  <form method="post" action="?p=serv_lancar&amp;k=<?= $kL ?>" class="card" id="form-serv"><?= csrf_campo() ?>
    <?php if ($edL): ?><input type="hidden" name="l[id]" value="<?= (int)$edL['id'] ?>"><input type="hidden" name="volta" value="<?= h($voltaL) ?>"><?php else: ?>
    <nav class="rh-tipos" aria-label="O que lançar"><?php if ($pode('serv.lanc')): ?><a href="?p=serv_lancar&amp;k=s<?= $eSel ? '&amp;e=' . $eSel : '' ?>"<?= $kL === 's' ? ' aria-current="page"' : '' ?>>Serviço feito</a><?php endif ?><?php if ($pode('serv.pag')): ?><a href="?p=serv_lancar&amp;k=p<?= $eSel ? '&amp;e=' . $eSel : '' ?>"<?= $kL === 'p' ? ' aria-current="page"' : '' ?>>Pagamento</a><?php endif ?></nav><?php endif ?>
    <div class="rec-form" style="margin-top:12px"<?= $kL === 's' ? ' data-serv' : '' ?>>
      <label>Equipe<select name="l[equipe_id]" required><option value="">escolha</option><?php foreach ($eqL as $id => $e): if ($kL === 's' && !$e['ativo'] && $id !== $eSel) continue; ?><option value="<?= (int)$id ?>" <?= $id === $eSel ? 'selected' : '' ?>><?= h($e['nome']) ?><?= $kL === 'p' ? ' · falta ' . rh_rs($sdL[$id]['falta']) : '' ?></option><?php endforeach ?></select></label>
      <label>Data<input type="date" name="l[data]" value="<?= $vL('data', date('Y-m-d')) ?>" required></label>
      <?php if ($kL === 's'): ?>
      <label>Obra / local<select name="l[obra_id]"><option value="0">sem obra</option><?php foreach (array_filter(serv_obras(), fn($o, $id) => !$o['concluida'] || $id === (int)($servForm['obra_id'] ?? 0), ARRAY_FILTER_USE_BOTH) as $id => $o): ?><option value="<?= (int)$id ?>" <?= $id === (int)($servForm['obra_id'] ?? 0) ? 'selected' : '' ?>><?= h($o['nome'] . ' · ' . (SERV_REDES[$o['rede']] ?? '')) ?></option><?php endforeach ?></select></label>
      <label>Serviço<select name="l[preco_id]"><?php foreach ($prL as $id => $pr): ?><option value="<?= (int)$id ?>" data-un="<?= h($pr['unidade']) ?>" data-valor="<?= h($pr['valor']) ?>" <?= $id === $pSel ? 'selected' : '' ?>><?= h($pr['nome']) ?> (por <?= h($pr['unidade']) ?><?= $pr['valor'] !== '' ? ', R$ ' . h(brl($pr['valor'])) : '' ?>)</option><?php endforeach ?><option value="0" data-un="" <?= $pSel === 0 ? 'selected' : '' ?>>Valor fechado (digita o total)</option></select></label>
      <?php $cbF = array_filter(serv_cabos(), fn($c, $id) => $c['ativo'] || $id === (int)($servForm['cabo_id'] ?? 0), ARRAY_FILTER_USE_BOTH); ?>
      <label class="so-cabo">Cabo lançado<select name="l[cabo_id]"><option value="0">não informar / mais de um</option><?php foreach ($cbF as $id => $c): ?><option value="<?= (int)$id ?>" <?= $id === (int)($servForm['cabo_id'] ?? 0) ? 'selected' : '' ?>><?= h($c['nome']) ?></option><?php endforeach ?></select></label>
      <label class="so-qtd">Quantidade<input name="l[qtd]" value="<?= $vL('qtd') ?>" placeholder="ex.: 1.500" inputmode="decimal"></label>
      <label class="so-qtd"><span>Valor por unidade R$</span><input name="l[unitario]" value="<?= $vL('unitario') ?>" placeholder="da tabela" inputmode="decimal"></label>
      <label class="so-fechado">Valor do serviço R$ (valor fechado)<input name="l[valor]" value="<?= $vL('valor') ?>" placeholder="0,00" inputmode="decimal"></label>
      <label class="larga">O que foi feito / observação<input name="l[descricao]" value="<?= $vL('descricao') ?>" maxlength="200" placeholder="ex.: trecho da ponte até a sede da fazenda"></label>
      <?php else: $sAt = $eSel ? $sdL[$eSel]['falta'] ?? 0 : null; ?>
      <label>Valor pago R$<input name="l[valor]" value="<?= $vL('valor') ?>" placeholder="0,00" inputmode="decimal" required></label>
      <label>Forma<select name="l[forma]"><?php foreach (SERV_FORMAS as $f): ?><option <?= $f === ($servForm['forma'] ?? 'PIX') ? 'selected' : '' ?>><?= $f ?></option><?php endforeach ?></select></label>
      <label class="larga">Observação<input name="l[descricao]" value="<?= $vL('descricao') ?>" maxlength="200" placeholder="opcional, ex.: acerto da obra Córrego Fundo"></label>
      <?php if ($sAt !== null): ?><div class="larga msg">Falta pagar para <b><?= h($eqL[$eSel]['nome']) ?></b>: <b><?= rh_rs($sAt) ?></b></div><?php endif ?>
      <?php endif ?>
    </div>
    <div class="row" style="margin-top:10px">
      <?php if ($edL): ?><button class="pri" name="acao" value="<?= $kL === 's' ? 'serv_servico' : 'serv_pagamento' ?>">Salvar correção</button><a href="?<?= h($voltaL) ?>">Cancelar</a>
      <?php elseif ($kL === 's'): ?><button class="pri" name="acao" value="serv_servico">Lançar serviço</button><span class="small" data-serv-total>Com serviço da tabela: total = quantidade × valor por unidade (em branco, usa o preço da tabela). Com valor fechado: digita o total.</span>
      <?php else: ?><button class="pri" name="acao" value="serv_pagamento">Lançar pagamento</button><span class="small">Pode ser parcial. Se for mais do que falta, a diferença fica como crédito (adiantamento) da equipe.</span><?php endif ?>
    </div>
  </form>
  <?php endif ?>

<?php elseif ($p === 'serv_cad'):
    $eqC = serv_equipes();
    $obC = serv_obras();
    $prC = serv_precos();
    $sdC = serv_saldos();
    $x = (int)($_GET['editar'] ?? 0);
    $editE = isset($eqC[$x]) ? $eqC[$x] + ['id' => $x] : null;
    $x = (int)($_GET['obra'] ?? 0);
    $editO = isset($obC[$x]) ? $obC[$x] + ['id' => $x] : null;
?>
  <div class="topo"><div><h1>Equipes, obras, cabos e preços</h1><p class="small">Cadastros usados nos lançamentos de serviços em execução. Os preços só preenchem o lançamento sozinhos: dá para mudar o valor em cada serviço.</p></div></div>
  <div class="serv-cad">
    <div class="card"><h2>Equipes / prestadores</h2>
      <div class="tw"><table class="rec" style="min-width:0"><thead><tr><th>Nome</th><th>Contato / PIX</th><th class="r">Falta pagar</th><th></th></tr></thead>
      <?php foreach ($eqC as $id => $e): ?><tr><td><b><?= h($e['nome']) ?></b><br><span class="small"><?= h(SERV_EQUIPE_TIPOS[$e['tipo']] ?? '') ?><?= $e['ativo'] ? '' : ' · inativa' ?></span></td><td class="small"><?= h($e['contato'] ?: '—') ?></td><td class="n r"><?= rh_rs($sdC[$id]['falta']) ?></td>
        <td><div class="acoes"><a class="bt" href="?p=serv_cad&amp;editar=<?= (int)$id ?>#form-eq">Corrigir</a><form method="post" action="?p=serv_cad" class="in"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><button name="acao" value="serv_equipe_ativo"><?= $e['ativo'] ? 'Desativar' : 'Reativar' ?></button></form></div></td></tr><?php endforeach ?>
      <?php if (!$eqC): ?><tr><td colspan="4" class="small">Nenhuma equipe ainda.</td></tr><?php endif ?></table></div>
      <form method="post" action="?p=serv_cad" class="rec-form" id="form-eq" style="margin-top:12px"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)($editE['id'] ?? 0) ?>">
        <label class="larga"><?= $editE ? 'Corrigir ' . h($editE['nome']) : 'Nova equipe' ?><input name="e[nome]" value="<?= h($editE['nome'] ?? '') ?>" maxlength="80" placeholder="ex.: EQUIPE RAFAEL" required></label>
        <label>Tipo<select name="e[tipo]"><?php foreach (SERV_EQUIPE_TIPOS as $k => $t): ?><option value="<?= $k ?>" <?= $k === ($editE['tipo'] ?? 'terc') ? 'selected' : '' ?>><?= $t ?></option><?php endforeach ?></select></label>
        <label>Contato / PIX<input name="e[contato]" value="<?= h($editE['contato'] ?? '') ?>" maxlength="120" placeholder="opcional"></label>
        <div class="larga row"><button class="pri" name="acao" value="serv_equipe_salvar"><?= $editE ? 'Salvar' : 'Cadastrar equipe' ?></button><?php if ($editE): ?><a href="?p=serv_cad">Cancelar</a><?php endif ?></div>
      </form>
    </div>
    <div class="card"><h2>Obras / locais</h2>
      <div class="tw"><table class="rec" style="min-width:0"><thead><tr><th>Obra</th><th>Tipo de rede</th><th></th></tr></thead>
      <?php foreach ($obC as $id => $o): ?><tr><td><b><?= h($o['nome']) ?></b><br><?= $o['concluida'] ? '<span class="pill mu">concluída</span>' : '<span class="pill ok">em execução</span>' ?></td><td><?= h(SERV_REDES[$o['rede']] ?? '') ?></td>
        <td><div class="acoes"><a class="bt" href="?p=serv_cad&amp;obra=<?= (int)$id ?>#form-ob">Corrigir</a><form method="post" action="?p=serv_cad" class="in"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><button name="acao" value="serv_obra_concluir"><?= $o['concluida'] ? 'Reabrir' : 'Concluir' ?></button></form></div></td></tr><?php endforeach ?>
      <?php if (!$obC): ?><tr><td colspan="3" class="small">Nenhuma obra ainda. Obra é opcional: serve para saber quanto cada rede custou.</td></tr><?php endif ?></table></div>
      <form method="post" action="?p=serv_cad" class="rec-form" id="form-ob" style="margin-top:12px"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)($editO['id'] ?? 0) ?>">
        <label class="larga"><?= $editO ? 'Corrigir ' . h($editO['nome']) : 'Nova obra / local' ?><input name="o[nome]" value="<?= h($editO['nome'] ?? '') ?>" maxlength="80" placeholder="ex.: Rural Córrego Fundo" required></label>
        <label>Tipo de rede<select name="o[rede]"><?php foreach (SERV_REDES as $k => $t): ?><option value="<?= $k ?>" <?= $k === ($editO['rede'] ?? 'rural') ? 'selected' : '' ?>><?= $t ?></option><?php endforeach ?></select></label>
        <div class="larga row"><button class="pri" name="acao" value="serv_obra_salvar"><?= $editO ? 'Salvar' : 'Cadastrar obra' ?></button><?php if ($editO): ?><a href="?p=serv_cad">Cancelar</a><?php endif ?></div>
      </form>
    </div>
  </div>
  <form method="post" action="?p=serv_cad" class="card" id="form-cabos"><?= csrf_campo() ?><input type="hidden" name="acao" value="serv_cabos_salvar">
    <h2>Tipos de cabo</h2><p class="small" style="margin:0 0 8px">Os cabos que as equipes lançam. No lançamento do serviço por metro você escolhe o cabo, e a auditoria já separa os metros nele. Desmarcando "usar", o cabo some da lista de lançamento (os lançamentos antigos continuam).</p>
    <div class="tw"><table class="rec" style="min-width:0"><thead><tr><th>Cabo</th><th>Usar</th></tr></thead>
    <?php foreach (serv_cabos() as $id => $c): ?><tr><td><input name="cb[<?= (int)$id ?>][nome]" value="<?= h($c['nome']) ?>" maxlength="40" aria-label="Cabo" style="width:100%;text-transform:uppercase"></td><td><input type="checkbox" name="cb[<?= (int)$id ?>][ativo]" value="1" <?= $c['ativo'] ? 'checked' : '' ?> aria-label="Usar"></td></tr><?php endforeach ?>
    <tr><td><input name="cb_novo" maxlength="40" placeholder="+ cabo novo, ex.: AS120 6FO" aria-label="Cabo novo" style="width:100%;text-transform:uppercase"></td><td></td></tr>
    </table></div>
    <div class="row" style="margin-top:10px"><button class="pri">Salvar cabos</button></div>
  </form>
  <form method="post" action="?p=serv_cad" class="card"><?= csrf_campo() ?><input type="hidden" name="acao" value="serv_precos_salvar">
    <h2>Tabela de preços</h2><p class="small" style="margin:0 0 8px">Preço sugerido de cada serviço. No lançamento, quantidade × preço; se uma equipe cobra diferente, é só trocar o valor na hora de lançar. Desmarcando "usar", o serviço some da lista de lançamento (os lançamentos antigos continuam).</p>
    <div class="tw"><table class="rec"><thead><tr><th>Serviço</th><th>Cobra por</th><th class="r">Valor R$</th><th>Usar</th></tr></thead>
    <?php foreach ($prC as $id => $pr): ?><tr><td><input name="pr[<?= (int)$id ?>][nome]" value="<?= h($pr['nome']) ?>" maxlength="80" aria-label="Serviço" style="width:100%"></td><td><input name="pr[<?= (int)$id ?>][unidade]" value="<?= h($pr['unidade']) ?>" maxlength="20" size="8" aria-label="Cobra por"></td>
      <td class="r"><input class="val" name="pr[<?= (int)$id ?>][valor]" value="<?= h(brl($pr['valor'])) ?>" inputmode="decimal" placeholder="0,00" aria-label="Valor"></td><td><input type="checkbox" name="pr[<?= (int)$id ?>][ativo]" value="1" <?= $pr['ativo'] ? 'checked' : '' ?> aria-label="Usar"></td></tr><?php endforeach ?>
    <tr><td><input name="novo[nome]" maxlength="80" placeholder="+ serviço novo" aria-label="Serviço novo" style="width:100%"></td><td><input name="novo[unidade]" maxlength="20" size="8" placeholder="metro" aria-label="Cobra por"></td><td class="r"><input class="val" name="novo[valor]" inputmode="decimal" placeholder="0,00" aria-label="Valor"></td><td></td></tr>
    </table></div>
    <div class="row" style="margin-top:10px"><button class="pri">Salvar tabela de preços</button></div>
  </form>

<?php elseif ($p === 'aluguel'):
    $ctsA = aluguel_contratos();
    $cidA = (int)($_GET['c'] ?? 0);
    if (!isset($ctsA[$cidA])) $cidA = (int)array_key_first($ctsA);
    $cA = $ctsA[$cidA] ?? null;
    $editA = isset($_GET['editar']) || !$cA ? ($cA && !isset($_GET['novo']) ? $cA : null) : false;
    $podeCadA = $pode('aluguel.cad');
?>
  <div class="topo"><div><h1>Controle de aluguel</h1><p class="small">Quanto já foi pago e quanto falta até o fim do contrato, ano a ano. Anda sozinho: cada mês com vencimento passado conta como pago. O aluguel sobe pelo IPCA em todo aniversário do contrato.</p></div>
    <div class="row noprint"><?php if (count($ctsA) > 1): ?><form method="get" class="row"><input type="hidden" name="p" value="aluguel"><select name="c" aria-label="Imóvel" data-auto><?php foreach ($ctsA as $id => $c): ?><option value="<?= (int)$id ?>" <?= $id === $cidA ? 'selected' : '' ?>><?= h($c['nome']) ?></option><?php endforeach ?></select><noscript><button>Ver</button></noscript></form><?php endif ?>
      <?php if ($podeCadA && $cA && $editA === false): ?><a class="bt" href="?p=aluguel&amp;c=<?= $cidA ?>&amp;editar=1#form-al">Corrigir contrato</a><a class="bt" href="?p=aluguel&amp;novo=1&amp;editar=1#form-al">+ Outro imóvel</a><?php endif ?></div></div>
  <?php if (!$cA && !$podeCadA): ?><div class="msg">Nenhum contrato de aluguel cadastrado ainda. Peça ao admin para cadastrar.</div><?php endif ?>
  <?php if ($cA && $editA === false):
    $rA = aluguel_calculo($cA);
    $pctPassou = $rA['total'] ? round(100 * $rA['pagos'] / $rA['total']) : 0;
    $agoraA = $rA['agora'];
    $acabou = $rA['pagos'] >= $rA['total'];
    $abateA = $cA['reforma_modo'] === 'abate';
    $temRef = $rA['reforma'] > 0;
  ?>
  <div class="kpis">
    <div class="kpi forte"><span>Falta pagar até <?= h(aluguel_mes_curto($rA['fim'])) ?></span><b><?= rh_rs($rA['falta']) ?></b><small><?= $rA['total'] - $rA['pagos'] ?> mês(es)<?= $rA['tem_estimado'] ? ', com IPCA estimado nos anos futuros' : '' ?></small></div>
    <div class="kpi"><span>Aluguel <?= $acabou ? 'no último mês' : 'deste ano' ?></span><b><?= rh_rs($agoraA['valor'] ?? 0) ?></b><small><?= $abateA && ($agoraA['abate'] ?? 0) > 0.004 ? (($agoraA['caixa'] ?? 0) < 0.005 ? 'pago com o crédito da reforma' : rh_rs($agoraA['abate']) . ' da reforma, paga ' . rh_rs($agoraA['caixa'])) : 'vence todo dia ' . (int)$cA['dia_venc'] ?></small></div>
    <div class="kpi"><span>Já pago<?= $abateA ? ' em dinheiro' : '' ?></span><b class="ok"><?= rh_rs($rA['pago']) ?></b><small><?= $rA['pagos'] ?> de <?= $rA['total'] ?> meses já venceram</small></div>
    <?php if ($temRef && $abateA): $ultR = $rA['reforma_ult']; ?><div class="kpi"><span>Crédito da reforma que falta</span><b class="q"><?= rh_rs(max(0, $rA['reforma'] - $rA['reforma_ok'])) ?></b><small><?= $ultR ? 'cobre o aluguel até ' . h(aluguel_mes_curto($ultR['ym'])) : '' ?> · de <?= rh_rs($rA['reforma']) ?></small></div><?php endif ?>
    <?php if ($temRef && !$abateA): ?><div class="kpi"><span>Reforma <?= $abateA ? 'já descontada' : 'já paga pelo uso' ?></span><b><?= rh_rs($rA['reforma_ok']) ?></b><small>de <?= rh_rs($rA['reforma']) ?> · falta <?= rh_rs(max(0, $rA['reforma'] - $rA['reforma_ok'])) ?></small></div><?php endif ?>
  </div>
  <div class="card al-linha">
    <div class="row" style="justify-content:space-between"><b><?= h($cA['nome']) ?></b><span class="small"><?= h(aluguel_mes_curto($cA['inicio'])) ?> até <?= h(aluguel_mes_curto($rA['fim'])) ?> · <?= (int)$cA['meses'] ?> meses</span></div>
    <div class="al-barra" role="img" aria-label="<?= $pctPassou ?>% do contrato já passou"><i style="width:<?= $pctPassou ?>%"></i></div>
    <div class="row small" style="justify-content:space-between"><span><?= $pctPassou ?>% do contrato já passou</span><span><?= $acabou ? 'Contrato encerrado' : 'Próximo vencimento: ' . h(date('d/m/Y', strtotime($agoraA['venc']))) . ' · ' . ($abateA && $agoraA['caixa'] < 0.005 ? 'coberto pela reforma' : rh_rs($agoraA['caixa'])) ?></span></div>
    <?php if ($abateA && $temRef && $rA['reforma_ult']): $pp = $rA['prim_pago']; ?><p class="al-ref">A reforma de <b><?= rh_rs($rA['reforma']) ?></b> paga o aluguel de <b><?= h(aluguel_mes_curto($cA['inicio'])) ?> até <?= h(aluguel_mes_curto($rA['reforma_ult']['ym'])) ?></b> (<?= $rA['reforma_meses'] ?> meses, com o aluguel já corrigido pelo IPCA).
      <?= $pp ? 'O primeiro aluguel pago em dinheiro vence em <b>' . h(date('d/m/Y', strtotime($pp['venc']))) . '</b>: ' . rh_rs($pp['caixa']) . ($pp['abate'] > 0.004 ? ' (o resto do aluguel de ' . rh_rs($pp['valor']) . ' sai da reforma)' : '') . '.' : 'Não sobra aluguel para pagar em dinheiro até o fim do contrato' . ($rA['reforma_sobra'] > 0.004 ? ' e ainda sobram ' . rh_rs($rA['reforma_sobra']) . ' de reforma.' : '.') ?></p><?php endif ?>
    <?php if ($rA['prox_ipca'] && $rA['prox_ipca']['de'] <= date('Y-m')): ?><p class="small er" style="margin:6px 0 0">O reajuste de <?= h(aluguel_mes_curto($rA['prox_ipca']['de'])) ?> já chegou e ainda está com IPCA estimado. Coloque o IPCA de verdade abaixo.</p><?php endif ?>
  </div>
  <div class="card"><h2>Ano a ano</h2><p class="small" style="margin:0 0 8px">Cada ano do contrato vai de <?= h(MESES_PT[(int)substr($cA['inicio'], 5, 2)]) ?> a <?= h(MESES_PT[(int)substr(mes_soma($cA['inicio'], 11), 5, 2)]) ?>. "Falta" é o que ainda vai vencer; os anos com IPCA estimado mudam um pouco quando o IPCA de verdade sair.</p>
    <div class="tw"><table class="rec al-anos"><thead><tr><th>Ano</th><th>Período</th><th class="r">Reajuste IPCA</th><th class="r">Aluguel por mês</th><?php if ($abateA): ?><th class="r">Desconto reforma</th><?php endif ?><th class="r">Total do ano</th><th class="r">Pago</th><th class="r">Falta</th><?php if ($temRef && !$abateA): ?><th class="r">Reforma no ano</th><?php endif ?><th>Situação</th></tr></thead>
    <?php foreach ($rA['anos'] as $a): ?>
      <tr class="<?= $a['situacao'] === 'andamento' ? 'al-agora' : '' ?>"><td><b><?= $a['ano'] ?>º</b></td><td class="nw"><?= h(aluguel_mes_curto($a['de'])) ?> a <?= h(aluguel_mes_curto($a['ate'])) ?></td>
        <td class="n r"><?= $a['ano'] === 1 ? '<span class="small">valor inicial</span>' : aluguel_pct_txt($a['pct']) . ($a['estimado'] ? ' <span class="pill q">estimado</span>' : ($a['origem'] === 'bc' ? ' <span class="pill ok">Banco Central</span>' : ' <span class="pill ok">digitado</span>')) ?></td>
        <td class="n r"><?= rh_rs($a['valor']) ?></td><?php if ($abateA): ?><td class="n r"><?= $a['abate'] > 0 ? '− ' . rh_rs($a['abate']) : '—' ?></td><?php endif ?>
        <td class="n r"><?= rh_rs($a['caixa']) ?></td><td class="n r ok-t"><?= rh_rs($a['pago']) ?></td><td class="n r"><b><?= rh_rs($a['falta']) ?></b></td>
        <?php if ($temRef && !$abateA): ?><td class="n r"><?= rh_rs($a['reforma']) ?></td><?php endif ?>
        <td><?= ['pago' => '<span class="pill ok">pago</span>', 'andamento' => '<span class="pill q">' . $a['pagos'] . ' de ' . $a['meses'] . ' vencidos</span>', 'futuro' => '<span class="pill mu">a vencer</span>'][$a['situacao']] ?></td></tr>
    <?php endforeach ?>
      <tr class="al-tot"><td colspan="<?= $abateA ? 5 : 4 ?>"><b>Contrato inteiro</b></td><td class="n r"><b><?= rh_rs($rA['contrato']) ?></b></td><td class="n r ok-t"><b><?= rh_rs($rA['pago']) ?></b></td><td class="n r"><b><?= rh_rs($rA['falta']) ?></b></td><?php if ($temRef && !$abateA): ?><td class="n r"><b><?= rh_rs($rA['reforma']) ?></b></td><?php endif ?><td></td></tr>
    </table></div>
    <?php if ($temRef): ?><p class="small" style="margin:10px 0 0"><?= $abateA
      ? 'Reforma de ' . rh_rs($rA['reforma']) . ': o dono desconta ' . ($rA['abate_mes'] > 0 ? rh_rs($rA['abate_mes']) . ' por mês' : 'o aluguel inteiro todo mês') . ' até fechar o valor. "Total do ano" é o que sai do caixa da Sidnet.'
      : 'Reforma de ' . rh_rs($rA['reforma']) . ' dividida pelos ' . (int)$cA['meses'] . ' meses: ' . rh_rs($rA['dilui_mes']) . ' por mês. Custo de verdade da loja hoje: aluguel ' . rh_rs($agoraA['valor'] ?? 0) . ' + reforma ' . rh_rs($rA['dilui_mes']) . ' = <b>' . rh_rs(($agoraA['valor'] ?? 0) + $rA['dilui_mes']) . ' por mês</b>.' ?></p><?php endif ?>
  </div>
  <details class="card"><summary><b>Mês a mês</b> <span class="small">(<?= $rA['total'] ?> meses)</span></summary>
    <div class="tw" style="margin-top:8px"><table class="rec"><thead><tr><th>Nº</th><th>Mês</th><th>Vencimento</th><th class="r">Aluguel</th><?php if ($abateA): ?><th class="r">Desconto reforma</th><th class="r">Paga</th><th class="r">Crédito da reforma depois</th><?php endif ?><th>Situação</th></tr></thead>
    <?php foreach ($rA['meses'] as $m): ?><tr class="<?= !$m['passou'] && $m['n'] === $rA['pagos'] + 1 ? 'al-agora' : '' ?>"><td class="n"><?= $m['n'] ?></td><td><?= h(aluguel_mes_curto($m['ym'])) ?></td><td class="n"><?= h(date('d/m/Y', strtotime($m['venc']))) ?></td><td class="n r"><?= rh_rs($m['valor']) ?></td>
      <?php if ($abateA): ?><td class="n r"><?= $m['abate'] > 0 ? '− ' . rh_rs($m['abate']) : '—' ?></td><td class="n r"><b><?= rh_rs($m['caixa']) ?></b></td><td class="n r"><?= rh_rs($m['saldo_reforma']) ?></td><?php endif ?>
      <td><?= $m['passou'] ? '<span class="pill ok">' . ($m['caixa'] < 0.005 && $m['abate'] > 0 ? 'pago com a reforma' : 'pago') . '</span>' : ($m['n'] === $rA['pagos'] + 1 ? '<span class="pill q">próximo</span>' : '<span class="pill mu">a vencer</span>') ?><?= $rA['anos'][$m['ano']]['estimado'] && !$m['passou'] && ($m['n'] - 1) % 12 === 0 ? ' <span class="small">reajuste estimado</span>' : '' ?></td></tr><?php endforeach ?>
    </table></div></details>
  <?php if ($podeCadA && $cA['meses'] > 12): $ipA = aluguel_ipcas($cidA); ?>
  <form method="post" action="?p=aluguel&amp;c=<?= $cidA ?>" class="card noprint"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= $cidA ?>">
    <h2>Reajustes pelo IPCA</h2><p class="small" style="margin:0 0 8px">Em cada aniversário o aluguel sobe o IPCA acumulado dos 12 meses anteriores. Deixe em branco o que ainda não saiu: o sistema usa o estimado (<?= h(aluguel_pct_txt((float)$cA['ipca_est'])) ?>) até você colocar o de verdade. "Buscar no Banco Central" preenche sozinho os anos que já têm os 12 meses publicados.</p>
    <div class="tw"><table class="rec" style="min-width:0"><thead><tr><th>Reajuste</th><th>IPCA dos meses</th><th class="r">IPCA %</th><th>De onde veio</th></tr></thead>
    <?php for ($ano = 2; $ano <= (int)ceil($cA['meses'] / 12); $ano++): [$deI, $ateI] = aluguel_janela_ipca($cA, $ano); $i = $ipA[$ano] ?? null; ?>
      <tr><td><b><?= h(aluguel_mes_curto(mes_soma($cA['inicio'], 12 * ($ano - 1)))) ?></b> <span class="small">(<?= $ano ?>º ano)</span></td><td class="small"><?= h(aluguel_mes_curto($deI)) ?> a <?= h(aluguel_mes_curto($ateI)) ?></td>
        <td class="r"><input class="val" name="ipca[<?= $ano ?>]" value="<?= $i ? h(str_replace('.', ',', $i['pct'])) : '' ?>" inputmode="decimal" placeholder="<?= h(str_replace('.', ',', $cA['ipca_est'])) ?>" aria-label="IPCA do reajuste <?= $ano ?>"></td>
        <td><?= $i ? ($i['origem'] === 'bc' ? '<span class="pill ok">Banco Central</span>' : '<span class="pill ok">digitado</span>') : '<span class="pill q">estimado</span>' ?></td></tr>
    <?php endfor ?></table></div>
    <div class="row" style="margin-top:10px"><button class="pri" name="acao" value="aluguel_ipca">Salvar IPCA</button><button name="acao" value="aluguel_bc">Buscar no Banco Central</button></div>
  </form>
  <?php endif ?>
  <?php endif ?>
  <?php if ($podeCadA && $editA !== false): $vA = fn(string $k, string $pad = '') => h((string)($editA[$k] ?? $pad)); ?>
  <form method="post" action="?p=aluguel" class="card rec-form" id="form-al"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)($editA['id'] ?? 0) ?>">
    <h2 class="larga" style="margin:0"><?= $editA ? 'Corrigir contrato: ' . h($editA['nome']) : 'Cadastrar contrato de aluguel' ?></h2>
    <label class="larga">Imóvel<input name="c[nome]" value="<?= $vA('nome') ?>" maxlength="80" placeholder="ex.: Loja do centro" required></label>
    <label>Primeiro mês de aluguel<input type="month" name="c[inicio]" value="<?= $vA('inicio', '2026-04') ?>" required></label>
    <label>Prazo (meses)<input type="number" name="c[meses]" value="<?= $vA('meses', '60') ?>" min="1" max="240" required></label>
    <label>Vence todo dia<input type="number" name="c[dia_venc]" value="<?= $vA('dia_venc', '10') ?>" min="1" max="28" required></label>
    <label>Aluguel do 1º ano (R$ por mês)<input name="c[valor]" value="<?= h(brl((string)($editA['valor'] ?? ''))) ?>" inputmode="decimal" placeholder="0,00" required></label>
    <label>Gasto com reforma (R$)<input name="c[reforma]" value="<?= h(brl((string)($editA['reforma'] ?? ''))) ?>" inputmode="decimal" placeholder="0,00"></label>
    <label>A reforma<select name="c[reforma_modo]"><?php foreach (ALUGUEL_REFORMA_MODOS as $k => $t): ?><option value="<?= $k ?>" <?= $k === ($editA['reforma_modo'] ?? 'abate') ? 'selected' : '' ?>><?= h($t) ?></option><?php endforeach ?></select></label>
    <label>Desconto por mês (se o dono desconta)<input name="c[reforma_abate]" value="<?= h(brl((string)($editA['reforma_abate'] ?? ''))) ?>" inputmode="decimal" placeholder="vazio = o aluguel inteiro"></label>
    <label>IPCA estimado para os anos futuros (%)<input name="c[ipca_est]" value="<?= h(str_replace('.', ',', (string)($editA['ipca_est'] ?? '4.50'))) ?>" inputmode="decimal"></label>
    <label class="larga">Observação<input name="c[obs]" value="<?= $vA('obs') ?>" maxlength="300" placeholder="ex.: dono, contato, cláusula do reajuste"></label>
    <div class="larga row"><button class="pri" name="acao" value="aluguel_salvar"><?= $editA ? 'Salvar' : 'Cadastrar contrato' ?></button><?php if ($cA): ?><a href="?p=aluguel&amp;c=<?= $cidA ?>">Cancelar</a><?php endif ?></div>
  </form>
  <?php endif ?>

<?php elseif ($p === 'credito'):
    $ctsC = cred_contas();
    $cidC = (int)($_GET['c'] ?? 0);
    if (!isset($ctsC[$cidC])) $cidC = (int)array_key_first($ctsC);
    $cC = $ctsC[$cidC] ?? null;
    $podeCadC = $pode('cred.cad');
    $podeLancC = $pode('cred.lanc');
    $editC = $podeCadC && (isset($_GET['editar']) || !$cC) ? ($cC && !isset($_GET['novo']) ? $cC : null) : false;
    $lEditC = null;
    if ($cC && $podeLancC && isset($_GET['lanc'])) foreach (cred_lancamentos($cC) as $l) if ((int)$l['id'] === (int)$_GET['lanc']) $lEditC = $l;
    $dataBr = fn(string $d) => $d === '' ? '' : date('d/m/Y', strtotime($d));
?>
  <div class="topo"><div><h1>Créditos a receber</h1><p class="small">O que a Sidnet vendeu e está recebendo aos poucos, em serviço ou dinheiro. Cada serviço lançado abate do saldo até quitar.</p></div>
    <div class="row noprint"><?php if (count($ctsC) > 1): ?><form method="get" class="row"><input type="hidden" name="p" value="credito"><select name="c" aria-label="Crédito" data-auto><?php foreach ($ctsC as $id => $c): ?><option value="<?= (int)$id ?>" <?= $id === $cidC ? 'selected' : '' ?>><?= h($c['bem'] . ' · ' . $c['comprador']) ?></option><?php endforeach ?></select><noscript><button>Ver</button></noscript></form><?php endif ?>
      <?php if ($cC && $editC === false): ?><button type="button" onclick="print()">Imprimir</button><?php endif ?>
      <?php if ($podeCadC && $cC && $editC === false): ?><a class="bt" href="?p=credito&amp;c=<?= $cidC ?>&amp;editar=1#form-cr">Corrigir crédito</a><a class="bt" href="?p=credito&amp;novo=1&amp;editar=1#form-cr">+ Outro crédito</a><?php endif ?></div></div>
  <?php if (!$cC && !$podeCadC): ?><div class="msg">Nenhum crédito cadastrado ainda. Peça ao admin para cadastrar.</div><?php endif ?>
  <?php if ($cC && $editC === false):
    $rC = cred_resumo($cC);
    $lsC = cred_lancamentos($cC);
  ?>
  <div class="kpis">
    <div class="kpi forte"><span>Falta receber</span><b><?= rh_rs($rC['falta']) ?></b><small><?= $rC['quitado'] ? 'quitado' : 'de ' . rh_rs($rC['valor']) ?></small></div>
    <div class="kpi"><span>Valor da venda</span><b><?= rh_rs($rC['valor']) ?></b><small><?= h($cC['bem']) ?><?= $cC['data_venda'] ? ' · vendido em ' . h($dataBr($cC['data_venda'])) : '' ?></small></div>
    <div class="kpi"><span>Já recebido</span><b class="ok"><?= rh_rs($rC['pago']) ?></b><small><?= $rC['n'] ?> abatimento(s)<?= $rC['ultimo'] ? ' · último em ' . h($dataBr($rC['ultimo'])) : '' ?></small></div>
    <div class="kpi"><span>Situação</span><b class="<?= $rC['quitado'] ? 'ok' : 'q' ?>"><?= $rC['quitado'] ? 'Quitado' : $rC['pct'] . '%' ?></b><small><?= $rC['quitado'] ? 'nada mais a receber' : 'já pago' ?></small></div>
  </div>
  <div class="card al-linha">
    <div class="row" style="justify-content:space-between"><b><?= h($cC['bem']) ?> · vendido para <?= h($cC['comprador']) ?></b><span class="small"><?= $rC['quitado'] ? 'Quitado' : 'Pago em serviços até quitar' ?></span></div>
    <div class="al-barra" role="img" aria-label="<?= $rC['pct'] ?>% já recebido"><i style="width:<?= $rC['pct'] ?>%"></i></div>
    <div class="row small" style="justify-content:space-between"><span><?= rh_rs($rC['pago']) ?> recebidos (<?= $rC['pct'] ?>%)</span><span><?= $rC['quitado'] ? 'Quitado' : 'Falta ' . rh_rs($rC['falta']) ?></span></div>
    <?php if ($cC['obs'] !== ''): ?><p class="small" style="margin:0"><?= h($cC['obs']) ?></p><?php endif ?>
  </div>
  <?php if ($podeLancC && (!$rC['quitado'] || $lEditC)): ?>
  <form method="post" action="?p=credito&amp;c=<?= $cidC ?>" class="card rec-form noprint" id="form-ab"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)($lEditC['id'] ?? 0) ?>"><input type="hidden" name="conta" value="<?= $cidC ?>">
    <h2 class="larga" style="margin:0"><?= $lEditC ? 'Corrigir abatimento' : 'Lançar serviço (abate do saldo)' ?></h2>
    <label>Data<input type="date" name="l[data]" value="<?= h($lEditC['data'] ?? date('Y-m-d')) ?>" required></label>
    <label>Valor (R$)<input name="l[valor]" value="<?= h(brl((string)($lEditC['valor'] ?? ''))) ?>" inputmode="decimal" placeholder="0,00" required></label>
    <label class="larga">Descrição do serviço<input name="l[descricao]" value="<?= h($lEditC['descricao'] ?? '') ?>" maxlength="200" placeholder="ex.: lançamento de fibra no bairro X" required></label>
    <div class="larga row"><button class="pri" name="acao" value="cred_lanc"><?= $lEditC ? 'Salvar' : 'Lançar abatimento' ?></button><?php if ($lEditC): ?><a href="?p=credito&amp;c=<?= $cidC ?>">Cancelar</a><?php else: ?><span class="small">Falta receber: <?= rh_rs($rC['falta']) ?></span><?php endif ?></div>
  </form>
  <?php endif ?>
  <div class="card"><h2>Extrato</h2><p class="small" style="margin:0 0 8px">Do mais antigo para o mais novo. "Saldo" é quanto ainda faltava receber depois de cada abatimento.</p>
    <div class="tw"><table class="rec"><thead><tr><th>Data</th><th>Descrição</th><th class="r">Valor</th><th class="r">Saldo</th><th class="noprint">Lançado por</th><?php if ($podeLancC): ?><th class="noprint"></th><?php endif ?></tr></thead>
      <tr><td class="n"><?= h($dataBr($cC['data_venda'])) ?></td><td><b>Venda: <?= h($cC['bem']) ?> para <?= h($cC['comprador']) ?></b></td><td class="n r"></td><td class="n r"><b><?= rh_rs($rC['valor']) ?></b></td><td class="noprint"></td><?php if ($podeLancC): ?><td class="noprint"></td><?php endif ?></tr>
    <?php foreach ($lsC as $l): ?>
      <tr><td class="n"><?= h($dataBr($l['data'])) ?></td><td><?= h($l['descricao']) ?></td><td class="n r ok-t">− <?= rh_rs((float)$l['valor']) ?></td><td class="n r"><b><?= $l['saldo'] < 0.005 ? '<span class="pill ok">quitado</span>' : rh_rs($l['saldo']) ?></b></td><td class="small noprint"><?= h($l['lancado_por']) ?></td>
        <?php if ($podeLancC): ?><td class="noprint"><div class="row" style="flex-wrap:nowrap"><a class="bt" href="?p=credito&amp;c=<?= $cidC ?>&amp;lanc=<?= (int)$l['id'] ?>#form-ab">Corrigir</a><form method="post" action="?p=credito&amp;c=<?= $cidC ?>" class="in" onsubmit="return confirm('Excluir este abatimento? O valor volta para o saldo.')"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$l['id'] ?>"><button class="del" name="acao" value="cred_excluir">Excluir</button></form></div></td><?php endif ?></tr>
    <?php endforeach ?>
    <?php if (!$lsC): ?><tr><td colspan="6" class="small">Nenhum abatimento lançado ainda.</td></tr><?php endif ?>
      <tr class="al-tot"><td colspan="2"><b>Total recebido</b></td><td class="n r ok-t"><b><?= rh_rs($rC['pago']) ?></b></td><td class="n r"><b><?= $rC['quitado'] ? 'Quitado' : 'Falta ' . rh_rs($rC['falta']) ?></b></td><td class="noprint"></td><?php if ($podeLancC): ?><td class="noprint"></td><?php endif ?></tr>
    </table></div>
  </div>
  <?php endif ?>
  <?php if ($editC !== false): $vC = fn(string $k, string $pad = '') => h((string)($editC[$k] ?? $pad)); ?>
  <form method="post" action="?p=credito" class="card rec-form" id="form-cr"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)($editC['id'] ?? 0) ?>">
    <h2 class="larga" style="margin:0"><?= $editC ? 'Corrigir crédito: ' . h($editC['bem']) : 'Cadastrar crédito a receber' ?></h2>
    <label>O que foi vendido<input name="c[bem]" value="<?= $vC('bem') ?>" maxlength="80" placeholder="ex.: Gol" required></label>
    <label>Vendido para<input name="c[comprador]" value="<?= $vC('comprador') ?>" maxlength="80" placeholder="ex.: Fibra Star" required></label>
    <label>Valor total da venda (R$)<input name="c[valor]" value="<?= h(brl((string)($editC['valor'] ?? ''))) ?>" inputmode="decimal" placeholder="0,00" required></label>
    <label>Data da venda<input type="date" name="c[data_venda]" value="<?= $vC('data_venda') ?>"></label>
    <?php if (!$editC): ?><label>Já recebido até hoje (R$)<input name="c[ja_pago]" inputmode="decimal" placeholder="0,00"></label><?php endif ?>
    <label class="larga">Observação<input name="c[obs]" value="<?= $vC('obs') ?>" maxlength="300" placeholder="ex.: pago em serviços de rede"></label>
    <div class="larga row"><button class="pri" name="acao" value="cred_salvar"><?= $editC ? 'Salvar' : 'Cadastrar crédito' ?></button><?php if ($cC): ?><a href="?p=credito&amp;c=<?= $cidC ?>">Cancelar</a><?php endif ?></div>
    <?php if (!$editC): ?><p class="larga small" style="margin:0">"Já recebido até hoje" entra no extrato como o primeiro abatimento. Depois é só lançar cada serviço novo.</p><?php endif ?>
  </form>
  <?php endif ?>

<?php elseif ($p === 'fornecedores'):
    $buscaF = trim((string)($_GET['q'] ?? ''));
    $segF = trim((string)($_GET['seg'] ?? ''));
    $lsF = forn_lista($buscaF, $segF);
    $segsF = forn_segmentos();
    $totF = (int)db()->query('SELECT COUNT(*) FROM fornecedores')->fetchColumn();
    $podeCadF = $pode('forn.cad');
    $editF = false; // false = sem formulário; null = novo; array = corrigindo
    if ($podeCadF && isset($_GET['novo'])) $editF = null;
    if ($podeCadF && isset($_GET['editar'])) $editF = forn_um((int)$_GET['editar']) ?? false;
    if ($podeCadF && !$totF && $editF === false) $editF = null;
    if ($podeCadF && $fornForm) $editF = $fornForm;
    $origF = $editF ? forn_um((int)($editF['id'] ?? 0)) : null; // o que está gravado (null = cadastro novo)
    $voltaF = '?p=fornecedores' . ($buscaF !== '' ? '&q=' . urlencode($buscaF) : '') . ($segF !== '' ? '&seg=' . urlencode($segF) : '');
?>
  <div class="topo"><div><h1>Fornecedores</h1><p class="small">Para quem ligar na hora de comprar: a empresa, no que ela é boa de preço, o vendedor e o telefone.</p></div>
    <div class="row noprint"><?php if ($podeCadF && $editF === false): ?><a class="bt pri" href="?p=fornecedores&amp;novo=1#form-forn">+ Novo fornecedor</a><?php endif ?></div></div>
  <?php if ($editF !== false): $vF = fn(string $k) => h((string)($editF[$k] ?? '')); ?>
  <form method="post" action="<?= h($voltaF) ?>" class="card rec-form" id="form-forn"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)($editF['id'] ?? 0) ?>">
    <h2 class="larga" style="margin:0"><?= $origF ? 'Corrigir fornecedor: ' . h($origF['empresa']) : 'Cadastrar fornecedor' ?></h2>
    <label>Nome da empresa<input name="f[empresa]" value="<?= $vF('empresa') ?>" maxlength="100" placeholder="ex.: Fibracom" required></label>
    <label>Segmento<input name="f[segmento]" value="<?= $vF('segmento') ?>" maxlength="80" list="forn-segs" placeholder="ex.: Material de rede"></label>
    <label class="larga">Bom de preço em (principais materiais)<input name="f[materiais]" value="<?= $vF('materiais') ?>" maxlength="500" placeholder="ex.: cabo drop, CTO, conectores, ONU"></label>
    <label>Nome do vendedor<input name="f[vendedor]" value="<?= $vF('vendedor') ?>" maxlength="80" placeholder="ex.: Carlos"></label>
    <label>Telefone de contato<input name="f[telefone]" value="<?= h(forn_fone_txt((string)($editF['telefone'] ?? ''))) ?>" type="tel" inputmode="tel" maxlength="20" placeholder="(31) 99999-9999"></label>
    <label>E-mail de contato da empresa<input name="f[email]" value="<?= $vF('email') ?>" type="email" inputmode="email" autocapitalize="none" maxlength="120" placeholder="vendas@empresa.com.br"></label>
    <label class="larga">Observação<input name="f[obs]" value="<?= $vF('obs') ?>" maxlength="300" placeholder="ex.: entrega em 2 dias, pedido mínimo R$ 500"></label>
    <datalist id="forn-segs"><?php foreach ($segsF as $sg): ?><option value="<?= h($sg) ?>"><?php endforeach ?></datalist>
    <div class="larga row"><button class="pri" name="acao" value="forn_salvar"><?= $origF ? 'Salvar' : 'Cadastrar fornecedor' ?></button><?php if ($totF): ?><a href="<?= h($voltaF) ?>">Cancelar</a><?php endif ?></div>
  </form>
  <?php endif ?>
  <?php if (!$totF && !$podeCadF): ?><div class="msg">Nenhum fornecedor cadastrado ainda.</div><?php endif ?>
  <?php if ($totF): ?>
  <form method="get" class="card rec-form noprint"><input type="hidden" name="p" value="fornecedores">
    <label>Procurar<input type="search" name="q" value="<?= h($buscaF) ?>" placeholder="empresa, material, vendedor, e-mail..."></label>
    <?php if ($segsF): ?><label>Segmento<select name="seg" data-auto><option value="">Todos</option><?php foreach ($segsF as $sg): ?><option value="<?= h($sg) ?>" <?= forn_norm($sg) === forn_norm($segF) ? 'selected' : '' ?>><?= h($sg) ?></option><?php endforeach ?></select></label><?php endif ?>
    <div class="row"><button class="pri">Procurar</button><?php if ($buscaF !== '' || $segF !== ''): ?><a class="bt" href="?p=fornecedores">Limpar</a><?php endif ?></div>
  </form>
  <p class="small"><?= count($lsF) === $totF ? $totF . ' fornecedor(es).' : count($lsF) . ' de ' . $totF . ' fornecedor(es).' ?></p>
  <div class="forn-grid">
  <?php foreach ($lsF as $f): $tel = (string)$f['telefone']; $wa = forn_whats($tel); ?>
    <div class="card forn">
      <div class="row" style="justify-content:space-between;align-items:flex-start"><b class="forn-nome"><?= h($f['empresa']) ?></b><?php if ($f['segmento'] !== ''): ?><span class="pill mu"><?= h($f['segmento']) ?></span><?php endif ?></div>
      <?php if ($f['materiais'] !== ''): ?><p><span class="small">Bom de preço em</span><br><?= h($f['materiais']) ?></p><?php endif ?>
      <p><span class="small">Vendedor</span><br><?= $f['vendedor'] !== '' ? h($f['vendedor']) : '<span class="small">não informado</span>' ?><?= $tel !== '' ? ' · <b class="n">' . h(forn_fone_txt($tel)) . '</b>' : '' ?></p>
      <?php if ($f['email'] !== ''): ?><p><span class="small">E-mail</span><br><a href="mailto:<?= h($f['email']) ?>" class="forn-mail"><?= h($f['email']) ?></a></p><?php endif ?>
      <?php if ($f['obs'] !== ''): ?><p class="small"><?= h($f['obs']) ?></p><?php endif ?>
      <div class="row noprint"><?php if ($tel !== ''): ?><a class="bt" href="tel:<?= h($tel) ?>">Ligar</a><?php endif ?><?php if ($wa !== ''): ?><a class="bt" href="<?= h($wa) ?>" target="_blank" rel="noopener">WhatsApp</a><?php endif ?><?php if ($f['email'] !== ''): ?><a class="bt" href="mailto:<?= h($f['email']) ?>">E-mail</a><?php endif ?>
        <?php if ($podeCadF): ?><a class="bt" href="<?= h($voltaF) ?>&amp;editar=<?= (int)$f['id'] ?>#form-forn">Corrigir</a><form method="post" action="<?= h($voltaF) ?>" class="in" onsubmit="return confirm('Excluir o fornecedor <?= h(addslashes($f['empresa'])) ?>?')"><?= csrf_campo() ?><input type="hidden" name="id" value="<?= (int)$f['id'] ?>"><button class="del" name="acao" value="forn_excluir">Excluir</button></form><?php endif ?></div>
    </div>
  <?php endforeach ?>
  </div>
  <?php if (!$lsF): ?><div class="msg">Nenhum fornecedor encontrado com essa busca.</div><?php endif ?>
  <?php endif ?>

<?php elseif (in_array($p, ['dre', 'dre_altas', 'dre_sim', 'dre_cfg'], true)):
    $mesesD = dre_meses();
    $mesD = (string)($_GET['m'] ?? '');
    if (!dre_mes_ok($mesD)) $mesD = (string)(array_key_first($mesesD) ?? date('Y-m'));
    $cenD = isset(DRE_CENARIOS[$_GET['cen'] ?? '']) ? (string)$_GET['cen'] : 'm3';
    $limD = in_array((int)($_GET['lim'] ?? 10), [5, 10, 20, 30], true) ? (int)($_GET['lim'] ?? 10) : 10;
    $infoD = $mesesD[$mesD] ?? null;
    $dD = dre_mes($mesD);
    $tD = dre_totais($dD['linhas']);
    $podeCfgD = $pode('dre.cfg');
    $qsD = fn(array $mais = []) => h('?' . http_build_query(array_merge(['p' => 'dre', 'm' => $mesD, 'cen' => $cenD, 'lim' => $limD], $mais)));
    $titD = ['dre' => 'DRE do mês', 'dre_altas' => 'Despesas altas', 'dre_sim' => 'E se...?', 'dre_cfg' => 'Ligar contas e metas'][$p];
    $msD = dre_meses_cenario($mesD, $cenD);
    $cmpTxtD = $cenD === 'meta' ? 'a meta' : ($msD ? DRE_CENARIOS[$cenD] . (in_array($cenD, ['m3', 'm6', 'm12'], true) && count($msD) < (int)substr($cenD, 1) ? ' (só ' . count($msD) . ' mês(es) puxado(s))' : '') : '');
    /** célula da diferença: em despesa subir é ruim (vermelho); em receita e lucro, cair é ruim */
    $difD = function (float $v, ?float $c, bool $bomSubir) use ($limD): array {
        if ($c === null) return ['<span class="small">sem dados</span>', ''];
        $d = $v - $c;
        $pc = abs($c) > 0.004 ? $d / abs($c) * 100 : ($d > 0.004 ? 100.0 : 0.0);
        $ruim = $bomSubir ? $pc < -$limD : $pc > $limD;
        $bom = $bomSubir ? $pc > $limD : $pc < -$limD;
        $cls = abs($d) < 0.005 ? '' : (($d > 0) === $bomSubir ? 'ok-t' : 'er-t');
        return ['<span class="' . $cls . '">' . dre_rs($d) . ' (' . dre_pct($pc) . ')</span>', $ruim ? ($bomSubir ? '<span class="pill er">caiu</span>' : '<span class="pill er">alta</span>') : ($bom && !$bomSubir ? '<span class="pill ok">baixou</span>' : '')];
    };
?>
  <div class="topo"><div><h1><?= h($titD) ?></h1><p class="small">Pelo pagamento: o que entrou e saiu do caixa no mês, puxado do IXC (contas a receber e contas a pagar). O portal só lê o IXC, não grava nada lá.</p></div></div>
  <?php if ($p !== 'dre_cfg'): ?>
  <form method="get" class="card row filtros noprint"><input type="hidden" name="p" value="<?= h($p) ?>">
    <label>Mês <select name="m" data-auto><?php for ($i = 0; $i <= 24; $i++): $om = mes_soma(date('Y-m'), -$i); ?><option value="<?= $om ?>" <?= $om === $mesD ? 'selected' : '' ?>><?= h(mes_nome($om)) ?><?= isset($mesesD[$om]) ? ($mesesD[$om]['conferido_em'] !== '' ? ' ✔ conferido' : '') : ' (não puxado)' ?></option><?php endfor ?></select></label>
    <?php if ($p !== 'dre_sim'): ?>
    <label>Comparar com <select name="cen" data-auto><?php foreach (DRE_CENARIOS as $k => $t): ?><option value="<?= $k ?>" <?= $k === $cenD ? 'selected' : '' ?>><?= h($t) ?></option><?php endforeach ?></select></label>
    <label>Avisar quando passar de <select name="lim" data-auto><?php foreach ([5, 10, 20, 30] as $l): ?><option value="<?= $l ?>" <?= $l === $limD ? 'selected' : '' ?>><?= $l ?>%</option><?php endforeach ?></select></label>
    <?php endif ?>
    <noscript><button>Ver</button></noscript>
  </form>
  <?php if (!$infoD): ?>
    <div class="msg"><?= h(mes_nome($mesD)) ?> ainda não foi puxado do IXC.<?= $podeCfgD ? ' Clique em "Puxar este mês do IXC" abaixo.' : ' Peça para quem cuida da DRE puxar.' ?></div>
  <?php elseif ($cenD === 'meta' && $p === 'dre'): ?>
    <div class="msg">As metas são por grupo de despesas e aparecem no quadro "Metas de referência" abaixo. Na DRE, só as linhas que são sozinhas numa meta mostram o máximo da faixa.</div>
  <?php elseif (!$msD && $cenD !== 'meta' && $p !== 'dre_sim'): ?>
    <div class="msg">Para comparar com "<?= h(DRE_CENARIOS[$cenD]) ?>" precisa ter puxado os meses anteriores. <?= $podeCfgD ? 'Use "Puxar os últimos 13 meses".' : '' ?></div>
  <?php endif ?>
  <?php if ($podeCfgD): ?>
  <form method="post" class="row noprint"><?= csrf_campo() ?><input type="hidden" name="mes" value="<?= h($mesD) ?>">
    <button name="acao" value="dre_puxar" class="pri"><?= $infoD ? 'Puxar de novo do IXC' : 'Puxar este mês do IXC' ?></button>
    <button name="acao" value="dre_puxar13">Puxar os últimos 13 meses</button>
    <span class="small"><?= $infoD ? 'Puxado em ' . h(date('d/m/Y H:i', strtotime($infoD['puxado_em']))) . ($infoD['puxado_por'] !== '' ? ' por ' . h($infoD['puxado_por']) : '') . '. ' : '' ?>O mês atual e o anterior também são puxados sozinhos a cada 6 horas.</span>
  </form>
  <?php endif ?>
  <?php endif ?>

  <?php if ($p === 'dre' && $infoD):
      $cTD = dre_cmp_totais($mesD, $cenD);
      $altasD = $msD || $cenD === 'meta' ? dre_altas($mesD, $cenD, $limD) : [];
      $kD = function (string $rot, float $v, ?float $c, bool $bomSubir, string $cls = '') use ($difD, $cmpTxtD): string {
          return '<div class="kpi ' . $cls . '"><span>' . h($rot) . '</span><b>' . dre_rs($v) . '</b><small>' . ($c === null ? '&nbsp;' : $difD($v, $c, $bomSubir)[0] . ' contra ' . h($cmpTxtD)) . '</small></div>';
      };
  ?>
  <div class="kpis">
    <?= $kD('Receita bruta (recebido)', $tD['receita'], $cTD['receita'] ?? null, true) ?>
    <?= $kD('Despesas e custos (pago)', $tD['despesas'], $cTD['despesas'] ?? null, false) ?>
    <?= $kD('Lucro do mês', $tD['lucro'], $cTD['lucro'] ?? null, true, 'forte') ?>
    <div class="kpi"><span>Margem de lucro</span><b><?= $tD['receita'] > 0 ? number_format($tD['lucro'] / $tD['receita'] * 100, 1, ',', '.') . '%' : '-' ?></b><small><a href="<?= $qsD(['p' => 'dre_altas']) ?>"><?= count($altasD) ?> despesa(s) acima do limite</a></small></div>
  </div>
  <?php if ($tD['sem'] > 0.004 && $podeCfgD): ?><div class="msg"><b><?= dre_rs($tD['sem']) ?></b> foram pagos em contas que ainda não têm lugar na DRE (estão somadas em "Sem lugar na DRE" e já descontadas do lucro). <a href="?p=dre_cfg">Ligar as contas</a>.</div><?php endif ?>

  <?php $mtD = dre_metas_status($mesD); ?>
  <div class="card" id="metas-ref"><div class="row" style="justify-content:space-between"><h2 style="margin:0">Metas de referência (% da receita bruta)</h2><?php if ($podeCfgD): ?><a class="small" href="?p=dre_cfg#metas">mudar as metas</a><?php endif ?></div>
    <p class="small" style="margin:4px 0 8px">Faixas de provedores saudáveis. Despesa acima da faixa fica em vermelho; o lucro operacional (EBITDA) abaixo da faixa também. Dividendos e investimentos não entram (ficam fora do lucro).</p>
    <div class="tw"><table style="min-width:640px"><thead><tr><th>Meta</th><th class="r">Este mês</th><th class="r">% da receita</th><th class="r">Faixa</th><th class="r">Máximo em R$</th><th></th></tr></thead><tbody>
    <?php foreach ($mtD as $k => $m): $ebD = $k === 'ebitda'; $ruimD = $ebD ? $m['st'] === 'abaixo' : $m['st'] === 'acima'; ?>
      <tr<?= $ebD ? ' class="dre-eb"' : '' ?>><td><?= $m['linhas'] ? '<a href="' . $qsD(['l' => $m['linhas'][0]]) . '#det">' . h($m['nome']) . '</a>' : h($m['nome']) ?></td><td class="n r"><?= dre_rs($m['v']) ?></td>
        <td class="n r <?= $ruimD ? 'er-t' : ($m['st'] === 'ok' ? 'ok-t' : '') ?>"><?= $m['pct'] === null ? '-' : number_format($m['pct'], 1, ',', '.') . '%' ?></td><td class="n r"><?= h(dre_faixa_txt($m['min'], $m['max'])) ?></td>
        <td class="n r"><?= $ebD ? ($m['min'] !== null ? 'mínimo ' . rh_rs($m['receita'] * $m['min'] / 100) : '-') : ($m['max'] !== null ? rh_rs($m['receita'] * $m['max'] / 100) : '-') ?></td>
        <td><?= $ruimD ? '<span class="pill er">' . ($ebD ? 'abaixo da meta' : 'acima da faixa') . '</span>' : ($m['st'] === 'ok' ? '<span class="pill ok">dentro</span>' : ($m['st'] === 'abaixo' ? '<span class="pill mu">abaixo da faixa</span>' : ($m['st'] === 'acima' ? '<span class="pill ok">acima da meta</span>' : ''))) ?></td></tr>
    <?php endforeach ?>
    </tbody></table></div>
    <p class="small" style="margin:8px 0 0">Inadimplência (meta até 5%) não entra aqui: a DRE conta pelo pagamento e só vê o que foi pago.</p>
  </div>

  <div class="card"><h2>DRE de <?= h(mes_nome($mesD)) ?></h2>
    <p class="small" style="margin:0 0 8px">Clique no nome de uma linha para ver as contas do IXC que entraram nela e cada lançamento.</p>
    <div class="tw"><table class="dre-t"><thead><tr><th>Linha</th><th class="r">Este mês</th><th class="r"><?= h($cenD === 'meta' ? 'Meta' : DRE_CENARIOS[$cenD]) ?></th><th class="r">Diferença</th><th class="r">% da receita</th><th></th></tr></thead><tbody>
    <?php
      $recD = $tD['receita'];
      $pctD = fn(float $v) => $recD > 0.004 ? number_format($v / $recD * 100, 1, ',', '.') . '%' : '-';
      $linhaD = function (string $nome, float $v, ?float $c, bool $bomSubir, string $cls, string $link = '') use ($difD, $pctD): string {
          [$dif, $selo] = $difD($v, $c, $bomSubir);
          return '<tr class="' . $cls . '"><td>' . ($link !== '' ? '<a href="' . $link . '">' . h($nome) . '</a>' : h($nome)) . '</td><td class="n r">' . dre_rs($v) . '</td><td class="n r">' . ($c === null ? '-' : dre_rs($c)) . '</td><td class="n r">' . $dif . '</td><td class="n r">' . $pctD($v) . '</td><td>' . $selo . '</td></tr>';
      };
      $gruposCmp = $cTD['grupos'] ?? null;
      foreach (DRE_GRUPOS as $g => [$gNome]) {
          $ehRec = $g === 'rec';
          $lsG = array_filter(array_keys(DRE_LINHAS), fn($l) => DRE_LINHAS[$l][0] === $g);
          if ($g === 'fin' || ($g === 'out')) { /* sem lugar entra antes do lucro */ }
          echo $linhaD($gNome, $tD['grupos'][$g], $gruposCmp[$g] ?? null, $ehRec, 'grp');
          foreach ($lsG as $l) {
              $v = $dD['linhas'][$l] ?? 0.0;
              $c = dre_cmp($l, $mesD, $cenD);
              if (abs($v) < 0.005 && ($c === null || abs($c) < 0.005)) continue;
              echo $linhaD(dre_nome_linha($l), $v, $c, $ehRec, 'sub', $qsD(['l' => $l]) . '#det');
          }
          if ($g === 'fin' && ($tD['sem'] > 0.004 || ($cTD['sem'] ?? 0) > 0.004)) echo $linhaD('(−) Sem lugar na DRE (ligue a conta)', $tD['sem'], $cTD ? $cTD['sem'] : null, false, 'grp sem-l', $qsD(['l' => 'sem']) . '#det');
          if ($g === 'fin') echo $linhaD('= Lucro líquido do mês', $tD['lucro'], $cTD['lucro'] ?? null, true, 'tot');
          elseif (isset(DRE_SUBTOTAIS[$g])) echo $linhaD('= ' . DRE_SUBTOTAIS[$g], $tD['sub'][$g], $cTD['sub'][$g] ?? null, true, 'tot');
      }
      echo $linhaD('= Sobra de caixa do mês (lucro menos o que ficou fora do lucro)', $tD['caixa'], $cTD['caixa'] ?? null, true, 'tot');
    ?>
    </tbody></table></div>
  </div>

  <?php $lD = (string)($_GET['l'] ?? ''); if ($lD !== '' && ($lD === 'sem' || isset(DRE_LINHAS[$lD]))):
      $cD = (string)($_GET['c'] ?? '');
      $contasL = array_filter($dD['contas'], fn($x) => $x[2] === $lD);
      uasort($contasL, fn($a, $b) => $b[3] <=> $a[3]);
  ?>
  <div class="card" id="det"><div class="row" style="justify-content:space-between"><h2 style="margin:0"><?= h(dre_nome_linha($lD)) ?>: contas do IXC</h2><a class="bt" href="<?= $qsD() ?>">Fechar</a></div>
    <div class="tw"><table><thead><tr><th>Conta contábil no IXC</th><th>Tipo</th><th class="r">Lançamentos</th><th class="r">Este mês</th><th class="r"><?= h($cenD === 'meta' ? 'Meta' : DRE_CENARIOS[$cenD]) ?></th><th class="r">Diferença</th></tr></thead><tbody>
    <?php foreach ($contasL as $k => [$oC, $codC, , $vC, $nC]): $cC = $cenD === 'meta' ? null : dre_cmp($k, $mesD, $cenD); ?>
      <tr<?= $k === $cD ? ' class="sel"' : '' ?>><td><a href="<?= $qsD(['l' => $lD, 'c' => $k]) ?>#det"><?= h(dre_nome_conta($k)) ?></a><?= $oC === 'R' && !isset(dre_mapa()[$codC]) ? ' <span class="small">(contas a receber sem conta ligada caem aqui)</span>' : '' ?></td>
        <td><?= $oC === 'R' ? 'Recebido' : 'Pago' ?></td><td class="n r"><?= $nC ?></td><td class="n r"><?= dre_rs($vC) ?></td><td class="n r"><?= $cC === null ? '-' : dre_rs($cC) ?></td><td class="n r"><?= $difD($vC, $cC, $oC === 'R')[0] ?></td></tr>
    <?php endforeach ?>
    </tbody></table></div>
    <?php $lancD = dre_lancamentos($mesD, $lD, $cD, 500); ?>
    <h2 style="margin-top:14px"><?= $cD !== '' ? 'Lançamentos de ' . h(dre_nome_conta($cD)) : 'Lançamentos da linha' ?> <span class="small">(<?= count($lancD) >= 500 ? 'os 500 maiores; o CSV tem todos' : count($lancD) . ', do maior para o menor' ?>)</span></h2>
    <p class="small" style="margin:0 0 6px">O "ID no IXC" é o número do título: procure por ele no IXC (Contas a receber ou Contas a pagar) para conferir.</p>
    <div class="tw"><table><thead><tr><th>ID no IXC</th><th>Tipo</th><th>Pago em</th><th>Cliente / fornecedor</th><th>Documento</th><th>Conta</th><th class="r">Valor</th></tr></thead><tbody>
    <?php foreach ($lancD as $r): ?><tr><td class="n"><b><?= h($r['ixc_id']) ?></b></td><td><?= $r['origem'] === 'R' ? 'Recebido' : 'Pago' ?></td><td class="n"><?= h(date('d/m/Y', strtotime($r['data']))) ?></td><td><?= h(dre_quem($r['origem'], $r['quem'])) ?></td><td class="small"><?= h($r['doc']) ?></td><td class="small"><?= h(dre_nome_conta($r['conta'])) ?></td><td class="n r"><?= rh_rs((float)$r['valor']) ?></td></tr><?php endforeach ?>
    </tbody></table></div>
  </div>
  <?php endif ?>

  <div class="card dre-conf" id="conferir"><h2>Conferir com o IXC <?php if ($infoD['conferido_em'] !== ''): ?><span class="pill ok">conferido por <?= h($infoD['conferido_por']) ?> em <?= h(date('d/m/Y', strtotime($infoD['conferido_em']))) ?></span><?php endif ?><?php if (dre_mudou_depois($infoD)): ?> <span class="pill er">mudou depois de conferido</span><?php endif ?></h2>
    <ol class="small" style="margin:0 0 10px;padding-left:18px">
      <li>No IXC, tire o relatório de <b>recebimentos</b> e o de <b>contas pagas</b> de <?= h(mes_nome($mesD)) ?>, filtrando pela <b>data de pagamento</b> de 01 a <?= h(date('t', strtotime($mesD . '-01'))) ?>.</li>
      <li>Digite os dois totais abaixo. O portal mostra se bate com o que ele puxou.</li>
      <li>Se não bater, baixe o <a href="<?= $qsD(['csv' => 1]) ?>">CSV do mês</a> (abre no Excel, um lançamento por linha, com o ID do IXC) e compare.</li>
      <li>Abra as linhas da DRE que parecerem estranhas e confira alguns lançamentos pelo ID no IXC.</li>
      <li>Batendo, clique em "Marcar mês como conferido".</li>
    </ol>
    <?php
      $confD = function (string $rot, float $portal, int $n, string $ixc) {
          $ixcV = $ixc !== '' ? (float)$ixc : null;
          $dif = $ixcV === null ? null : $portal - $ixcV;
          return '<div><span>' . h($rot) . '</span><b>' . rh_rs($portal) . '</b><small>' . $n . ' lançamento(s) no portal'
              . ($dif === null ? '' : (abs($dif) < 1 ? ' · <span class="ok-t">bate com o IXC</span>' : ' · <span class="er-t">diferença de ' . dre_rs($dif) . ' para o IXC (' . rh_rs($ixcV) . ')</span>')) . '</small></div>';
      };
    ?>
    <div class="kpis"><?= $confD('Recebido no mês (portal)', (float)$infoD['tot_rec'], (int)$infoD['n_rec'], $infoD['ixc_rec']) ?><?= $confD('Pago no mês (portal)', (float)$infoD['tot_pag'], (int)$infoD['n_pag'], $infoD['ixc_pag']) ?></div>
    <?php
      $semD = array_filter($dD['contas'], fn($x) => $x[2] === 'sem');
      $semContaD = array_sum(array_map(fn($x) => $x[1] === '' ? $x[4] : 0, $dD['contas']));
    ?>
    <?php if ($semD): ?><p class="er-t" style="margin:10px 0 0"><?= count($semD) ?> conta(s) paga(s) sem lugar na DRE, somando <?= dre_rs(array_sum(array_column($semD, 3))) ?>: <?= h(implode(', ', array_map(fn($x, $kS) => dre_nome_conta($kS), $semD, array_keys($semD)))) ?>. <?php if ($podeCfgD): ?><a href="?p=dre_cfg">Ligar</a><?php endif ?></p><?php else: ?><p class="ok-t" style="margin:10px 0 0">Todas as contas pagas no mês têm lugar na DRE.</p><?php endif ?>
    <?php if ($semContaD): ?><p class="small" style="margin:4px 0 0"><?= $semContaD ?> lançamento(s) vieram do IXC sem conta contábil.</p><?php endif ?>
    <?php $cmpR = dre_campos_usados(); if ($cmpR): ?><p class="small" style="margin:4px 0 0">Campos lidos do IXC: <?= h($cmpR) ?>.</p><?php endif ?>
    <?php if ($podeCfgD): ?>
    <form method="post" class="row noprint" style="margin-top:10px"><?= csrf_campo() ?><input type="hidden" name="mes" value="<?= h($mesD) ?>">
      <label>Total recebido no IXC <input name="ixc_rec" value="<?= h(brl($infoD['ixc_rec'])) ?>" inputmode="decimal" class="val" placeholder="0,00"></label>
      <label>Total pago no IXC <input name="ixc_pag" value="<?= h(brl($infoD['ixc_pag'])) ?>" inputmode="decimal" class="val" placeholder="0,00"></label>
      <label>Observação <input name="obs" value="<?= h($infoD['obs']) ?>" maxlength="300" placeholder="ex.: diferença é a transferência do dia 10"></label>
      <button name="acao" value="dre_conferir">Comparar</button>
      <?php if ($infoD['conferido_em'] === '' || dre_mudou_depois($infoD)): ?><button name="acao" value="dre_conferir_marcar" class="pri">Marcar mês como conferido</button><?php else: ?><button name="acao" value="dre_desconferir">Desmarcar conferido</button><?php endif ?>
    </form>
    <?php elseif ($infoD['obs'] !== ''): ?><p class="small">Observação: <?= h($infoD['obs']) ?></p><?php endif ?>
  </div>

  <?php elseif ($p === 'dre_altas' && $infoD):
      $altasD = $msD || $cenD === 'meta' ? dre_altas($mesD, $cenD, $limD) : [];
      $mxD = $altasD ? max(array_map(fn($a) => $a['v'] - $a['c'], $altasD)) : 1;
  ?>
  <div class="card"><h2>Despesas de <?= h(mes_nome($mesD)) ?> <?= $cenD === 'meta' ? 'acima da faixa das metas' : 'mais de ' . $limD . '% acima de "' . h(DRE_CENARIOS[$cenD]) . '"' ?></h2>
    <p class="small" style="margin:0 0 8px"><?= $cenD === 'meta' ? 'Por meta de referência: o que passou do máximo da faixa ("Comparado" = o máximo em reais).' : 'Por conta do IXC.' ?> Da que mais pesou em reais para a que menos pesou. Clique para ver os lançamentos.</p>
    <div class="tw"><table><thead><tr><th>Despesa</th><th>Linha da DRE</th><th class="r">Este mês</th><th class="r">Comparado</th><th class="r">A mais</th><th class="r">%</th><th>Peso</th></tr></thead><tbody>
    <?php foreach ($altasD as $a): ?><tr><td><a href="<?= $qsD(['l' => $a['linha'], 'c' => $a['conta']]) ?>#det"><?= h($a['nome']) ?></a></td><td class="small"><?= h(dre_nome_linha($a['linha'])) ?></td><td class="n r"><?= rh_rs($a['v']) ?></td><td class="n r"><?= rh_rs($a['c']) ?></td>
      <td class="n r er-t"><?= dre_rs($a['v'] - $a['c']) ?></td><td class="n r er-t"><?= $a['c'] > 0.004 ? dre_pct(($a['v'] - $a['c']) / $a['c'] * 100) : 'nova' ?></td><td style="min-width:110px"><span class="dre-barra"><i style="width:<?= max(3, round(($a['v'] - $a['c']) / $mxD * 100)) ?>%"></i></span></td></tr>
    <?php endforeach ?>
    <?php if (!$altasD): ?><tr><td colspan="7">Nenhuma despesa passou do limite neste cenário.</td></tr><?php endif ?>
    </tbody></table></div>
    <?php if ($altasD): ?><p style="margin:10px 0 0"><b>Somando, <?= rh_rs(array_sum(array_map(fn($a) => $a['v'] - $a['c'], $altasD))) ?> a mais no mês</b> nessas despesas (<?= rh_rs(12 * array_sum(array_map(fn($a) => $a['v'] - $a['c'], $altasD))) ?> em 12 meses se continuar assim).</p><?php endif ?>
  </div>

  <?php elseif ($p === 'dre_sim' && $infoD):
      $simD = [];
      foreach ($dD['linhas'] as $l => $v) if ($l !== 'sem' && !in_array(dre_grupo_linha($l), ['rec', 'out', 'ded'], true) && $v > 0.004) $simD[] = [$l, dre_nome_linha($l), round($v, 2)];
      usort($simD, fn($a, $b) => $b[2] <=> $a[2]);
      $dedPct = $tD['receita'] > 0 ? $tD['grupos']['ded'] / $tD['receita'] : 0;
  ?>
  <div class="card"><h2>E se...? (base: <?= h(mes_nome($mesD)) ?>)</h2>
    <p class="small" style="margin:0 0 8px">Mexa nas barras para ver como ficaria o lucro. Nada é salvo nem mandado ao IXC, é só para pensar. A receita a mais paga imposto na mesma proporção do mês (<?= number_format($dedPct * 100, 1, ',', '.') ?>%).</p>
    <div class="dre-sim" id="dre-sim" data-rec="<?= round($tD['receita'], 2) ?>" data-lucro="<?= round($tD['lucro'], 2) ?>" data-ded="<?= round($dedPct, 4) ?>">
      <label class="sl"><span>Aumentar (ou diminuir) a receita</span><input type="range" min="-20" max="30" value="0" data-tipo="rec"><b>0%</b><small><?= rh_rs($tD['receita']) ?> hoje</small></label>
      <?php foreach ($simD as [$l, $nome, $v]): ?>
      <label class="sl"><span>Cortar <?= h(mb_strtolower(mb_substr($nome, 0, 1)) . mb_substr($nome, 1)) ?></span><input type="range" min="0" max="50" value="0" data-tipo="corte" data-v="<?= $v ?>"><b>0%</b><small><?= rh_rs($v) ?> hoje</small></label>
      <?php endforeach ?>
    </div>
    <div class="kpis" style="margin-top:12px"><div class="kpi"><span>Lucro hoje</span><b id="sim-l0"><?= dre_rs($tD['lucro']) ?></b></div><div class="kpi forte"><span>Lucro no cenário</span><b id="sim-l1"><?= dre_rs($tD['lucro']) ?></b></div><div class="kpi"><span>Diferença por mês</span><b id="sim-d1">R$ 0,00</b></div><div class="kpi"><span>Diferença em 12 meses</span><b id="sim-d12">R$ 0,00</b></div></div>
  </div>
  <script src="/painel/dre.js?v=1" defer></script>

  <?php elseif ($p === 'dre_cfg'):
      $usadasD = dre_contas_usadas();
      $mapaD = dre_mapa();
      $planoD = dre_plano();
      $metasD = dre_metas();
      $vistasD = [];
      $nSugD = 0;
      $selD = function (string $nome, string $atual, bool $vazio = true): string {
          $o = '<select name="' . h($nome) . '">' . ($vazio ? '<option value="">' . ($nome === 'novo_linha[]' ? 'escolha a linha…' : '— sem linha —') . '</option>' : '');
          foreach (DRE_GRUPOS as $g => [$gN]) {
              $o .= '<optgroup label="' . h($gN) . '">';
              foreach (DRE_LINHAS as $l => [$gl, $ln]) if ($gl === $g) $o .= '<option value="' . $l . '"' . ($l === $atual ? ' selected' : '') . '>' . h($ln) . '</option>';
              $o .= '</optgroup>';
          }
          return $o . '</select>';
      };
  ?>
  <form method="post" class="card"><?= csrf_campo() ?>
    <div class="row" style="justify-content:space-between"><h2 style="margin:0">Em que linha da DRE entra cada conta do IXC</h2>
      <span class="row"><span class="small"><?= $planoD ? count($planoD) . ' contas do plano lidas em ' . h(dre_plano_em()) : 'Plano de contas ainda não lido' ?></span><button name="acao" value="dre_plano">Ler plano de contas do IXC</button></span></div>
    <?php $pjD = dre_plano_json(); if (!empty($pjD['diag'])): ?>
    <details class="small" style="margin:6px 0 10px"<?= count(array_filter(dre_contas_usadas(), fn($u) => $u['conta'] !== '' && !isset($planoD[$u['conta']]))) ? ' open' : '' ?>><summary>O que o IXC respondeu na última leitura (para conferir os nomes e os grupos)</summary>
      <p style="margin:6px 0">Contas analíticas lidas da tabela <b><?= h((string)($pjD['tabela'] ?? '') ?: 'nenhuma') ?></b>. <?= count(dre_plano_grupos()) ?> conta(s) com grupo (conta sintética).</p>
      <ul style="margin:4px 0 6px 18px"><?php foreach ($pjD['diag'] as [$tD, $rD]): ?><li><b><?= h((string)$tD) ?></b>: <?= h((string)$rD) ?></li><?php endforeach ?></ul>
      <?php if (!empty($pjD['exemplo'])): ?><p style="margin:4px 0;word-break:break-all">Exemplo: <?= h((string)$pjD['exemplo']) ?></p><?php endif ?>
      <p style="margin:6px 0">Se o nome das tabelas no seu IXC for outro, digite aqui e clique em Ler de novo (vazio = o portal procura):</p>
      <div class="row"><input name="tab_ana" value="<?= h(dre_cfg('tabela_analitica')) ?>" placeholder="tabela das analíticas" size="26"><input name="tab_sin" value="<?= h(dre_cfg('tabela_sintetica')) ?>" placeholder="tabela das sintéticas" size="26"><button name="acao" value="dre_plano">Ler de novo</button></div>
    </details>
    <?php endif ?>
    <p class="small">Embaixo de cada conta aparecem exemplos do que foi pago nela (fornecedor e documento) e o link "ver lançamentos", para saber o que ela é. Feito uma vez. As contas que já apareceram nos meses puxados estão aqui, da que mais movimentou para a que menos. Mudou a linha, a DRE de todos os meses muda junto (não precisa puxar de novo).</p>
    <p><label>Contas a receber sem conta ligada entram em <select name="rec_padrao"><?php foreach (DRE_LINHAS as $l => [$g, $n]) if ($g === 'rec'): ?><option value="<?= $l ?>" <?= $l === dre_linha_padrao_rec() ? 'selected' : '' ?>><?= h($n) ?></option><?php endif ?></select></label></p>
    <div class="tw"><table><thead><tr><th>Conta contábil no IXC</th><th>Tipo</th><th class="r">Total puxado</th><th>Linha da DRE</th></tr></thead><tbody>
    <?php foreach ($usadasD as $u): if ($u['conta'] === '' || isset($vistasD[$u['conta']])) continue; $vistasD[$u['conta']] = 1;
        $ligD = $mapaD[$u['conta']] ?? '';
        $sugD = $ligD === '' ? dre_sugerir_linha($u['origem'], $u['conta']) : '';
        if ($sugD !== '') $nSugD++;
        $grD = dre_plano_grupos()[$u['conta']] ?? ''; ?>
      <tr<?= $ligD === '' && $u['origem'] === 'P' ? ' class="' . ($sugD !== '' ? 'sug' : 'aviso') . '"' : '' ?>><td><?= h(dre_nome_conta($u['conta'])) ?><?= $sugD !== '' ? ' <span class="pill q">sugerido, confira</span>' : ($ligD === '' && $u['origem'] === 'P' ? ' <span class="pill er">sem lugar</span>' : '') ?>
        <?php if ($grD !== ''): ?><span class="small dre-ex">Grupo no IXC: <?= h($grD) ?></span><?php endif ?>
        <?php if ($exD = dre_exemplos($u['origem'], $u['conta'])): ?><span class="small dre-ex">Ex.: <?= h(implode('; ', $exD)) ?></span><?php endif ?>
        <?php $divU = isset(dre_divisao()[$u['conta']]); ?>
        <?php if ($divU): ?><span class="small dre-ex"><span class="pill ok">separada por pessoa</span> <?= count(dre_divisao()[$u['conta']]) ?> pessoa(s) com linha própria; quem não tem linha entra na linha escolhida aqui.</span><?php endif ?>
        <?php if (!$divU): ?><a class="small" href="<?= h('?' . http_build_query(['p' => 'dre', 'm' => $u['ult'], 'l' => dre_linha_de($u['origem'], $u['conta']), 'c' => $u['origem'] . '|' . $u['conta']])) ?>#det">ver lançamentos</a><?php endif ?>
        <?php if ($u['origem'] === 'P'): ?> · <a class="small" href="<?= h('?' . http_build_query(['p' => 'dre_cfg', 'div' => $u['conta']])) ?>#div"><?= $divU ? 'mudar quem vai em cada linha' : 'separar por pessoa (técnico / escritório)' ?></a><?php endif ?></td><td><?= $u['origem'] === 'R' ? 'Recebido' : 'Pago' ?></td><td class="n r"><?= rh_rs((float)$u['v']) ?> <span class="small">(<?= (int)$u['n'] ?>)</span></td><td><?= $selD('l[' . $u['conta'] . ']', $ligD !== '' ? $ligD : $sugD) ?></td></tr>
    <?php endforeach ?>
    <?php foreach ($mapaD as $cod => $l): if (isset($vistasD[$cod])) continue; ?>
      <tr><td><?= h(dre_nome_conta((string)$cod)) ?> <span class="small">(ainda sem lançamento puxado)</span></td><td>-</td><td class="n r">-</td><td><?= $selD('l[' . $cod . ']', $l) ?></td></tr>
    <?php endforeach ?>
    <?php if (!$usadasD && !$mapaD): ?><tr><td colspan="4">Puxe um mês na tela DRE do mês para as contas aparecerem aqui, ou digite os códigos abaixo.</td></tr><?php endif ?>
    </tbody></table></div>
    <h2 style="margin-top:14px">Ligar outra conta pelo código</h2>
    <?php if ($planoD): ?><datalist id="dre-plano"><?php foreach ($planoD as $cod => $n): ?><option value="<?= h((string)$cod) ?>"><?= h($cod . ' ' . $n) ?></option><?php endforeach ?></datalist><?php endif ?>
    <?php for ($i = 0; $i < 3; $i++): ?><div class="row" style="margin-bottom:6px"><input name="novo_cod[]" list="dre-plano" inputmode="numeric" placeholder="código (ex.: 328)" size="14"><?= $selD('novo_linha[]', '') ?></div><?php endfor ?>
    <div class="row" style="margin-top:10px"><button class="pri" name="acao" value="dre_contas_salvar">Salvar contas</button><?php if ($nSugD): ?><span class="small"><?= $nSugD ?> conta(s) com linha sugerida pelo nome (em amarelo). Confira e clique em Salvar: só vale depois de salvar.</span><?php endif ?></div>
  </form>

  <?php $divC = preg_replace('/\D/', '', (string)($_GET['div'] ?? '')) ?? '';
  if ($divC !== ''): $pesV = dre_divisao_pessoas($divC); $jaV = isset(dre_divisao()[$divC]); $linhaContaV = $mapaD[$divC] ?? ''; $nPalV = 0; ?>
  <form method="post" class="card" id="div"><?= csrf_campo() ?><input type="hidden" name="conta" value="<?= h($divC) ?>">
    <h2>Separar <?= h(dre_nome_conta($divC)) ?> por pessoa</h2>
    <p class="small">Quando a mesma conta do IXC junta salário de técnico e de escritório, escolha aqui a linha de cada pessoa. O IXC não muda; só a DRE passa a dividir. A linha já escolhida vem do que o portal sabe da pessoa (conta de salário dela nos Recibos, técnico cadastrado na Instalação ou Recolhimento, função no RH, quem agenda ou vende). <b>Confira e clique em Salvar.</b> Quem ficar em "linha da conta" <?= $linhaContaV !== '' ? 'entra em ' . h(dre_nome_linha($linhaContaV)) : 'fica sem lugar na DRE (a conta ainda não tem linha)' ?>.</p>
    <?php if (!$pesV): ?><p>Nenhum pagamento puxado nesta conta ainda.</p><?php else: ?>
    <div class="tw"><table><thead><tr><th>Quem recebeu</th><th class="r">Total puxado</th><th>De onde veio o palpite</th><th>Linha da DRE</th></tr></thead><tbody>
    <?php foreach ($pesV as $qV => $pV): [$palL, $palM] = $pV['palpite']; $atualV = $jaV ? $pV['linha'] : $palL; if (!$jaV && $palL !== '') $nPalV++; ?>
      <tr<?= $atualV === '' ? ' class="aviso"' : '' ?>><td><?= h($pV['nome']) ?></td><td class="n r"><?= rh_rs($pV['v']) ?> <span class="small">(<?= $pV['n'] ?>)</span></td>
        <td class="small"><?= $palM !== '' ? h($palM) . ($palL !== '' ? ' → ' . h(dre_nome_linha($palL)) : '') : 'o portal não sabe; escolha' ?></td>
        <td><?= str_replace('<option value="">— sem linha —</option>', '<option value="">— linha da conta —</option>', $selD('pl[' . $qV . ']', $atualV)) ?></td></tr>
    <?php endforeach ?>
    </tbody></table></div>
    <?php endif ?>
    <div class="row" style="margin-top:10px"><button class="pri" name="acao" value="dre_divisao_salvar">Salvar separação</button><?php if ($jaV): ?><button name="acao" value="dre_divisao_parar">Parar de separar (conta inteira numa linha)</button><?php endif ?>
      <?php if (!$jaV && $pesV): ?><span class="small"><?= $nPalV ?> de <?= count($pesV) ?> pessoa(s) com palpite. Só vale depois de salvar.</span><?php endif ?></div>
  </form>
  <?php endif ?>

  <form method="post" class="card" id="metas"><?= csrf_campo() ?>
    <h2>Metas de referência (% da receita bruta)</h2>
    <p class="small">Faixa de cada grupo de despesas, em % da receita do mês. Já vêm com as faixas de provedores saudáveis; mude se quiser. Deixe os dois vazios para tirar a meta. No lucro operacional (EBITDA), ficar abaixo do mínimo é o ruim.</p>
    <div class="tw"><table style="min-width:620px"><thead><tr><th>Meta</th><th>Linhas da DRE que entram</th><th class="r">Mínimo</th><th class="r">Máximo</th></tr></thead><tbody>
    <?php foreach ($metasD as $k => [$nome, $linhasM, $mi, $ma]): $fmtM = fn(?float $v) => $v === null ? '' : rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ','); ?>
      <tr><td><b><?= h($nome) ?></b></td><td class="small"><?= $linhasM ? h(implode(', ', array_map('dre_nome_linha', $linhasM))) : 'Resultado operacional (receita menos impostos, custos e despesas, antes das financeiras)' ?></td>
        <td class="r nw"><input name="mmin[<?= $k ?>]" value="<?= h($fmtM($mi)) ?>" inputmode="decimal" class="val" placeholder="%"> %</td><td class="r nw"><input name="mmax[<?= $k ?>]" value="<?= h($fmtM($ma)) ?>" inputmode="decimal" class="val" placeholder="%"> %</td></tr>
    <?php endforeach ?>
    </tbody></table></div>
    <div class="row" style="margin-top:10px"><button class="pri" name="acao" value="dre_metas_salvar">Salvar metas</button></div>
  </form>
  <?php endif ?>

<?php elseif ($p === 'sem'): ?>
  <div class="msg">Você não tem acesso a esta área. Peça ao gestor admin para liberar em Configurações.</div>

<?php elseif ($p === 'senha'): ?>
  <form method="post" class="card login"><?= csrf_campo() ?><input type="hidden" name="acao" value="minha_senha">
    <h2>Trocar minha senha</h2>
    <label for="atual">Senha atual</label><input id="atual" name="atual" type="password" autocomplete="current-password" required>
    <label for="nova">Senha nova (8+ caracteres, letras e números)</label><input id="nova" name="nova" type="password" autocomplete="new-password" minlength="8" required>
    <label for="nova2">Repita a senha nova</label><input id="nova2" name="nova2" type="password" autocomplete="new-password" minlength="8" required>
    <button class="pri">Trocar senha</button></form>

<?php elseif ($p === 'config'):
    $gsC = db()->query('SELECT id, nome, usuario, admin, ativo, permissoes FROM gestores ORDER BY admin DESC, ativo DESC, nome')->fetchAll();
    $gsN = array_values(array_filter($gsC, fn($g) => !$g['admin']));
    $gSel = null;
    foreach ($gsN as $g) if ((int)$g['id'] === (int)($_GET['g'] ?? $_POST['ids'][0] ?? 0)) $gSel = $g;
    $gSel ??= $gsN[0] ?? null;
    $plSel = $gSel ? perm_lista($gSel['permissoes']) : [];
    $nFolhas = count(perm_folhas());
    /** desenha a árvore de caixinhas: o grupo marca/desmarca tudo dentro dele (olho.js); só as folhas vão no formulário */
    $arvore = function (array $ramo, int $nv) use (&$arvore, $gSel, $plSel): string {
        $h = '';
        foreach ($ramo as $k => [$t, $filhos]) {
            $fs = $filhos ? perm_folhas($filhos) : [$k];
            $on = count(array_intersect($fs, $plSel));
            $estado = $on === count($fs) ? ' checked' : ($on ? ' data-meio="1"' : '');
            $nome = $filhos ? '' : ' name="perm[' . (int)$gSel['id'] . '][' . h($k) . ']" value="1"';
            $h .= '<label class="pn pn' . $nv . '"><input type="checkbox" data-k="' . h($k) . '"' . $nome . $estado . '> ' . h($t) . '</label>';
            if ($filhos) $h .= $arvore($filhos, $nv + 1);
        }
        return $h;
    };
?>
  <div class="topo"><div><h1>Permissões</h1><p class="small">Escolha o gestor e marque cada opção e subopção do menu que ele pode abrir. No RH dá para liberar cada tipo de lançamento: o tipo que não estiver marcado some para ele na hora de lançar, na lista, no fechamento e no recibo. O admin sempre vê tudo. As metas da dashboard só o admin define; quem tem Dashboard só vê.</p></div></div>
  <div class="card">
    <h2>Gestor</h2>
    <div class="row perm-gestores"><?php foreach ($gsC as $g): $nP = count(perm_lista($g['permissoes'])); ?>
      <?php if ($g['admin']): ?><span class="pill ok" title="vê e mexe em tudo"><?= h($g['nome']) ?> · admin</span>
      <?php else: ?><a class="bt<?= $gSel && (int)$g['id'] === (int)$gSel['id'] ? ' on' : '' ?>" href="?p=config&amp;g=<?= (int)$g['id'] ?>"><?= h($g['nome']) ?> <span class="small"><?= $nP ?>/<?= $nFolhas ?><?= $g['ativo'] ? '' : ' · bloqueado' ?></span></a><?php endif ?>
    <?php endforeach ?></div>
  </div>
  <?php if ($gSel): ?>
  <form method="post" action="?p=config&amp;g=<?= (int)$gSel['id'] ?>" class="card"><?= csrf_campo() ?><input type="hidden" name="acao" value="perm_salvar"><input type="hidden" name="ids[]" value="<?= (int)$gSel['id'] ?>">
    <h2>O que <?= h($gSel['nome']) ?> pode abrir <span class="small">(<?= h($gSel['usuario']) ?>)</span></h2>
    <div class="perm-arvore"><?= $arvore(PERM_ARVORE, 0) ?><label class="pn pn0 off"><input type="checkbox" disabled> Configurações → Permissões <span class="small">(só admin)</span></label></div>
    <p class="small">Marcar o item de cima marca tudo dentro dele. Recibo e "Marcar pago" do RH só aparecem para quem tem todos os tipos de lançamento. Criar gestores, gerar senha, bloquear, dar admin e desfazer pagamento do RH continuam só com o admin.</p>
    <div class="row" style="justify-content:flex-end"><button class="pri">Salvar permissões de <?= h($gSel['nome']) ?></button></div>
  </form>
  <?php else: ?><div class="msg">Não tem gestor sem admin para configurar. Crie em Configurações → Gestores.</div><?php endif ?>
  <?php $vsC = db()->query('SELECT id, nome, supervisor FROM vendedores WHERE ativo = 1 OR supervisor = 1 ORDER BY nome')->fetchAll(); ?>
  <form method="post" class="card"><?= csrf_campo() ?><input type="hidden" name="acao" value="supervisor_salvar">
    <h2>Supervisor da equipe</h2>
    <p class="small" style="margin:0 0 8px">O supervisor não tem meta própria: na Dashboard, a meta e o resultado dele são a soma das vendas e upgrades de todos os outros vendedores. Ele sai do ranking e da lista de metas e aparece na linha de total.</p>
    <div class="row"><select name="supervisor" aria-label="Supervisor"><option value="0">Nenhum</option><?php foreach ($vsC as $v): ?><option value="<?= (int)$v['id'] ?>" <?= $v['supervisor'] ? 'selected' : '' ?>><?= h($v['nome']) ?></option><?php endforeach ?></select>
      <button class="pri">Salvar supervisor</button></div>
    <p class="small">A lista é dos vendedores (aba Usuários). Se o supervisor ainda não está lá, cadastre ele primeiro.</p>
  </form>
  <div class="card"><h2>Recolhedores</h2>
    <p class="small" style="margin:0 0 8px">Quem vai buscar os equipamentos (ex.: vendedor). Só aparece como recolhedor nas O.S e na comissão: não entra no sistema. É a lista do campo "Quem recolheu". Esconder tira da lista, mas as O.S antigas continuam com o nome.</p>
    <div class="row"><?php foreach (rec_tecnicos() as $tc): ?><form method="post" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="rec_tec_ativo"><input type="hidden" name="id" value="<?= (int)$tc['id'] ?>"><span class="pill <?= $tc['ativo'] ? 'mu' : 'er' ?>"><?= h($tc['nome']) ?><?= $tc['ativo'] ? '' : ' · escondido' ?></span> <button title="<?= $tc['ativo'] ? 'Esconder da lista' : 'Mostrar de novo' ?>"><?= $tc['ativo'] ? 'Esconder' : 'Mostrar' ?></button></form><?php endforeach ?></div>
    <form method="post" class="row" style="margin-top:10px"><?= csrf_campo() ?><input type="hidden" name="acao" value="rec_tec_novo"><input name="nome" placeholder="NOME DO RECOLHEDOR" required aria-label="Nome do recolhedor"><button class="pri">Adicionar recolhedor</button></form>
  </div>
  <?php foreach (['tec' => ['Técnicos de instalação', 'Quem faz as instalações. É a lista do campo "Técnico" das Instalações concluídas; o técnico que vem na O.S do IXC entra aqui sozinho ao clicar em Buscar O.S.', 'NOME DO TÉCNICO', 'Adicionar técnico'],
      'agenda' => ['Quem agenda as instalações', 'Quem agenda a instalação também recebe comissão. É a lista do campo "Quem agendou".', 'NOME DE QUEM AGENDA', 'Adicionar']] as $tl => [$tt, $td, $tph, $tbt]): ?>
  <div class="card"><h2><?= h($tt) ?></h2>
    <p class="small" style="margin:0 0 8px"><?= h($td) ?> Só aparece pelo nome, não entra no sistema. Esconder tira da lista, mas as O.S antigas continuam com o nome.</p>
    <div class="row"><?php foreach (inst_lista($tl) as $tc): ?><form method="post" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="inst_lista_ativo"><input type="hidden" name="tipo" value="<?= $tl ?>"><input type="hidden" name="id" value="<?= (int)$tc['id'] ?>"><span class="pill <?= $tc['ativo'] ? 'mu' : 'er' ?>"><?= h($tc['nome']) ?><?= $tc['ativo'] ? '' : ' · escondido' ?></span> <button title="<?= $tc['ativo'] ? 'Esconder da lista' : 'Mostrar de novo' ?>"><?= $tc['ativo'] ? 'Esconder' : 'Mostrar' ?></button></form><?php endforeach ?></div>
    <form method="post" class="row" style="margin-top:10px"><?= csrf_campo() ?><input type="hidden" name="acao" value="inst_lista_novo"><input type="hidden" name="tipo" value="<?= $tl ?>"><input name="nome" placeholder="<?= h($tph) ?>" required aria-label="<?= h($tph) ?>"><button class="pri"><?= h($tbt) ?></button></form>
  </div>
  <?php endforeach ?>

<?php elseif ($p === 'gestores'): ?>
  <div class="card tw"><table>
    <tr><th>Gestor</th><th>Usuário</th><th>Acesso</th><th>Admin (tudo)</th><th>Último acesso</th><th></th></tr>
    <?php foreach (db()->query('SELECT * FROM gestores ORDER BY ativo DESC, nome') as $g): ?>
    <tr><td><?= h($g['nome']) ?></td><td><?= h($g['usuario']) ?></td>
      <td><?= $g['ativo'] ? '<span class="pill ok">Ativo</span>' : '<span class="pill er">Bloqueado</span>' ?></td>
      <td><?= $g['admin'] ? '<span class="pill ok">Admin</span>' : '<span class="small">não</span>' ?>
        <?php if ($admin && (int)$g['id'] !== $gestor['id']): ?><form method="post" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="gest_senha"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>"><button>Gerar senha nova</button></form>
        <form method="post" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="gest_admin"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>"><button><?= $g['admin'] ? 'Tirar admin' : 'Tornar admin' ?></button></form><?php endif ?></td>
      <td class="n"><?= h($g['ultimo_acesso'] ?? '—') ?></td>
      <td><?php if ($admin && (int)$g['id'] !== $gestor['id']): ?><form method="post" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="gest_ativo"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>"><button class="<?= $g['ativo'] ? 'del' : '' ?>"><?= $g['ativo'] ? 'Bloquear' : 'Liberar' ?></button></form><?php elseif ((int)$g['id'] === $gestor['id']): ?><span class="small">você</span><?php endif ?></td></tr>
    <?php endforeach ?>
  </table></div>
  <?php if ($admin): ?><form method="post" class="card row"><?= csrf_campo() ?><input type="hidden" name="acao" value="gest_novo">
    <label for="gnome">Novo gestor</label><input id="gnome" name="nome" placeholder="NOME" required>
    <label for="gusu">Usuário</label><input id="gusu" name="usuario" autocapitalize="none" size="12" required pattern="[a-z0-9._-]{3,40}">
    <button class="pri">Criar e gerar senha</button></form><?php endif ?>
  <div class="card tw"><h2>Últimas ações</h2><table>
    <tr><th>Quando</th><th>Quem</th><th>O quê</th></tr>
    <?php foreach (db()->query('SELECT * FROM registro ORDER BY id DESC LIMIT 40') as $l): ?>
    <tr><td class="n"><?= h($l['em']) ?></td><td><?= h($l['quem']) ?></td><td><?= h($l['acao'] . ($l['detalhe'] !== '' ? ': ' . $l['detalhe'] : '')) ?></td></tr>
    <?php endforeach ?>
  </table></div>

<?php else:
    // Filtros combináveis: situação (st), tipo da venda (tp) e vendedor (vd).
    $filtro = in_array($_GET['st'] ?? '', ['erro', 'fila', 'crm'], true) ? $_GET['st'] : '';
    $fTipo = isset($NOMES[$_GET['tp'] ?? '']) ? $_GET['tp'] : '';
    $fVend = (int)($_GET['vd'] ?? 0);
    $cond = []; $par = [];
    if ($filtro !== '') $cond[] = match ($filtro) { 'erro' => "v.status='erro'", 'fila' => "v.status IN ('fila','forcar','tentar')", 'crm' => "v.status='crm'" };
    if ($fTipo !== '') { $cond[] = 'v.tipo = ?'; $par[] = $fTipo; }
    if ($fVend > 0) { $cond[] = 'v.vendedor_id = ?'; $par[] = $fVend; }
    $where = $cond ? 'WHERE ' . implode(' AND ', $cond) : '';
    $cont = db()->query("SELECT status, COUNT(*) n FROM vendas GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
    $contTipo = db()->query("SELECT tipo, COUNT(*) n FROM vendas WHERE status <> 'descartada' GROUP BY tipo")->fetchAll(PDO::FETCH_KEY_PAIR);
    $nFila = ($cont['fila'] ?? 0) + ($cont['forcar'] ?? 0) + ($cont['tentar'] ?? 0);
    $vendLista = db()->query("SELECT d.id, d.nome FROM vendedores d WHERE d.ativo = 1 OR EXISTS (SELECT 1 FROM vendas v WHERE v.vendedor_id = d.id) ORDER BY d.nome")->fetchAll(PDO::FETCH_KEY_PAIR);
    $precosV = comissoes_precos_planos();
    // Monta o link de um filtro mantendo os outros dois.
    $lnk = function (array $muda) use ($filtro, $fTipo, $fVend): string {
        $q = array_merge(['p' => 'vendas', 'st' => $filtro, 'tp' => $fTipo, 'vd' => $fVend ?: ''], $muda);
        return '?' . h(http_build_query(array_filter($q, fn($x) => $x !== '' && $x !== null)));
    };
?>
  <div class="topo"><div><h1>Vendas</h1><p class="small">Tudo o que chegou dos celulares e a situação no <?= $DEST ?>.</p></div>
    <form method="post" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="enviar_agora"><button class="cta">Enviar fila ao <?= $DEST ?> agora</button></form></div>
  <?php
    $hoje = (int)db()->query("SELECT COUNT(*) FROM vendas WHERE date(recebido_em) = date('now','localtime')")->fetchColumn();
    $ontem = (int)db()->query("SELECT COUNT(*) FROM vendas WHERE date(recebido_em) = date('now','localtime','-1 day')")->fetchColumn();
    $mes = (int)db()->query("SELECT COUNT(*) FROM vendas WHERE status='crm' AND strftime('%Y-%m', enviado_crm_em) = strftime('%Y-%m','now','localtime')")->fetchColumn();
    $ativos = (int)db()->query("SELECT COUNT(*) FROM vendedores WHERE ativo=1")->fetchColumn();
    $dif = $hoje - $ontem;
  ?>
  <div class="kpis">
    <div class="kpi forte"><span>Recebidas hoje</span><b><?= $hoje ?></b><small><?= $dif === 0 ? 'igual a ontem' : ($dif > 0 ? '+' . $dif . ' que ontem' : $dif . ' que ontem') ?></small></div>
    <div class="kpi"><span>Na fila</span><b class="q"><?= $nFila ?></b><small>entram em segundos</small></div>
    <div class="kpi"><span>Com erro</span><b class="er"><?= (int)($cont['erro'] ?? 0) ?></b><small>precisam de você</small></div>
    <div class="kpi"><span>No <?= $DEST ?> no mês</span><b class="ok"><?= $mes ?></b><small><?= $ativos ?> <?= $ativos === 1 ? 'vendedor ativo' : 'vendedores ativos' ?></small></div>
  </div>
  <div class="row filtros">
    <a href="<?= $lnk(['st' => '', 'tp' => '', 'vd' => '']) ?>" class="<?= $filtro === '' && $fTipo === '' && !$fVend ? 'on' : '' ?>"><span class="pill mu">Todas</span></a>
    <a href="<?= $lnk(['st' => 'fila']) ?>" class="<?= $filtro === 'fila' ? 'on' : '' ?>"><span class="pill q">Na fila <?= $nFila ?></span></a>
    <a href="<?= $lnk(['st' => 'erro']) ?>" class="<?= $filtro === 'erro' ? 'on' : '' ?>"><span class="pill er">Com erro <?= (int)($cont['erro'] ?? 0) ?></span></a>
    <a href="<?= $lnk(['st' => 'crm']) ?>" class="<?= $filtro === 'crm' ? 'on' : '' ?>"><span class="pill ok">No <?= $DEST ?> <?= (int)($cont['crm'] ?? 0) ?></span></a>
    <span class="sep" aria-hidden="true"></span>
    <?php foreach ($NOMES as $tk => $tn): ?><a href="<?= $lnk(['tp' => $fTipo === $tk ? '' : $tk]) ?>" class="<?= $fTipo === $tk ? 'on' : '' ?>"><span class="tp tp-<?= h($tk) ?>"><?= h($tn) ?> <?= (int)($contTipo[$tk] ?? 0) ?></span></a><?php endforeach ?>
    <span class="sep" aria-hidden="true"></span>
    <form method="get" class="in"><input type="hidden" name="p" value="vendas"><?php if ($filtro !== ''): ?><input type="hidden" name="st" value="<?= h($filtro) ?>"><?php endif ?><?php if ($fTipo !== ''): ?><input type="hidden" name="tp" value="<?= h($fTipo) ?>"><?php endif ?>
      <select name="vd" aria-label="Vendedor" data-auto><option value="">Todos os vendedores</option><?php foreach ($vendLista as $vid => $vn): ?><option value="<?= (int)$vid ?>" <?= $fVend === (int)$vid ? 'selected' : '' ?>><?= h($vn) ?></option><?php endforeach ?></select>
      <noscript><button>Filtrar</button></noscript></form>
  </div>
  <div class="card tw"><table>
    <tr><th>#</th><th>Recebido</th><th>Tipo</th><th>Cliente</th><th>Plano</th><th>Vendedor</th><th><?= $DEST ?></th><th></th></tr>
    <?php $qV = db()->prepare("SELECT v.*, d.nome AS vendedor, c.valor_plano FROM vendas v JOIN vendedores d ON d.id=v.vendedor_id LEFT JOIN comissoes c ON c.venda_id = v.id $where ORDER BY v.id DESC LIMIT 300"); $qV->execute($par); $nLinhas = 0;
    foreach ($qV as $v): $nLinhas++;
        [$rot, $cls] = $v['status'] === 'crm' && registro_so_comercial($v['crm_id']) ? ['Registrado', 'ok'] : ($SITUACAO[$v['status']] ?? [$v['status'], 'mu']); $r = json_decode($v['dados'], true) ?: [];
        // Plano e valor da mensalidade (mesma regra da aba "Vendas do mês").
        $planoV = $v['tipo'] === 'upgrade' ? up((string)($r['velNova'] ?? '')) : up((string)($r['plano'] ?? ''));
        $valorV = (string)($v['valor_plano'] ?? '');
        if ($valorV === '') $valorV = $v['tipo'] === 'upgrade' ? dinheiro((string)($r['valNovo'] ?? '')) : (string)($precosV[up(sem_acento((string)($r['plano'] ?? '')))] ?? ''); ?>
    <tr><td class="n"><?= (int)$v['id'] ?></td><td class="n"><?= h($v['recebido_em']) ?></td><td><span class="tp tp-<?= h($v['tipo']) ?>"><?= h($NOMES[$v['tipo']] ?? $v['tipo']) ?></span></td>
      <td><?= h($v['nome']) ?><br><span class="small"><?= h(($r['cpf'] ?? '') . ' · ' . ($r['tel1'] ?? '') . ' · ' . ($r['cidade'] ?? '')) ?></span>
        <details><summary>ver cadastro</summary><pre><?= h(json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre></details></td>
      <td class="plv"><?= $planoV !== '' ? h($planoV) : '<span class="small">—</span>' ?><?php if ($v['tipo'] === 'upgrade' && ($r['planoAtual'] ?? '') !== ''): ?><br><span class="small">antes: <?= h(up((string)$r['planoAtual'])) ?></span><?php endif ?><?php if ($valorV !== '' && (float)$valorV > 0): ?><br><b>R$ <?= brl($valorV) ?></b><span class="small">/mês</span><?php endif ?></td>
      <td><?= h($v['vendedor']) ?></td>
      <td><span class="pill <?= $cls ?>"><?= h($rot) ?></span> <?= h($v['crm_id']) ?><?php if ($v['erro']): ?><div class="err"><?= h($v['erro']) ?></div><?php endif ?></td>
      <td class="row"><?php if (in_array($v['status'], ['erro', 'tentar'], true)): ?>
        <form method="post" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="tentar"><input type="hidden" name="id" value="<?= (int)$v['id'] ?>"><button>Tentar de novo</button></form>
        <?php if (stripos($v['erro'], 'duplicado') !== false): ?><form method="post" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="forcar"><input type="hidden" name="id" value="<?= (int)$v['id'] ?>"><button>Enviar mesmo assim</button></form><?php endif ?>
        <form method="post" class="in"><?= csrf_campo() ?><input type="hidden" name="acao" value="descartar"><input type="hidden" name="id" value="<?= (int)$v['id'] ?>"><button>Descartar</button></form>
      <?php endif ?>
        <a class="bt del" href="?p=excluir&amp;id=<?= (int)$v['id'] ?>">Excluir</a></td></tr>
    <?php endforeach ?>
    <?php if (!$nLinhas): ?><tr><td colspan="8" class="small">Nenhuma venda com esses filtros.</td></tr><?php endif ?>
  </table></div>
<?php endif ?>
</main>
</body>
</html>
