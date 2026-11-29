<?php
/**
 * Envio das vendas para o IXC Provedor (API oficial: https://SEU-IXC/webservice/v1/<tabela>).
 *
 *   Venda nova    -> CRM do IXC → Leads (tabela contato, lead = S)
 *   Upgrade       -> Atendimento (su_ticket) no cliente, com o assunto de upgrade; o processo do assunto abre a O.S.
 *   2º ponto      -> Contrato novo (pré-contrato) + login novo ligado a ele + atendimento com o assunto de 2º ponto
 *
 * Autenticação: token do usuário do IXC ("id:hash"), em Basic. O token fica num arquivo próprio
 * (/etc/comercial-sidnet/ixc-token), gravado por "php server/bin/ixc.php token", nunca no git.
 */
declare(strict_types=1);

require_once __DIR__ . '/base.php';
require_once __DIR__ . '/vendedores.php'; // gerar_chave
require_once __DIR__ . '/crm.php'; // ErroCrm (erro de envio, temporário ou não)

final class Ixc
{
    private string $base;

    public function __construct(string $url, private string $token)
    {
        // usa só https://host, seja qual for a tela colada (/adm.php, /app/login, /webservice/v1...)
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }
        $this->base = (preg_match('#^(https?://[^/?\#\s]+)#i', $url, $m) ? $m[1] : rtrim($url, '/')) . '/webservice/v1';
    }

    /** Chamada à API. $listar = true usa o cabeçalho "ixcsoft: listar" (consulta). $id = alterar (PUT) esse registro. */
    private function chamar(string $tabela, array $corpo, bool $listar, string $id = '', string $metodo = ''): array
    {
        if (!preg_match('/^[a-z0-9_]+$/', $tabela) || ($id !== '' && !ctype_digit($id))) {
            throw new ErroCrm('Tabela do IXC inválida.');
        }
        $cab = ['Content-Type: application/json', 'Authorization: Basic ' . base64_encode($this->token)];
        if ($listar) {
            $cab[] = 'ixcsoft: listar';
        }
        $ch = curl_init($this->base . '/' . $tabela . ($id !== '' ? '/' . $id : ''));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $metodo !== '' ? $metodo : ($id !== '' ? 'PUT' : 'POST'),
            CURLOPT_POSTFIELDS => json_encode($corpo, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => $cab,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_USERAGENT => 'ComercialSidnetApp/2.2',
        ]);
        $resp = curl_exec($ch);
        if ($resp === false) {
            $e = curl_error($ch);
            curl_close($ch);
            throw new ErroCrm('Sem conexão com o IXC: ' . $e, true);
        }
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($status === 401 || $status === 403) {
            throw new ErroCrm('O IXC recusou o token (HTTP ' . $status . '). Confira o token e as permissões do usuário do app no IXC.');
        }
        if ($status >= 500) {
            throw new ErroCrm('O IXC respondeu erro ' . $status . '.', true);
        }
        $j = json_decode($resp, true);
        if (!is_array($j)) {
            throw new ErroCrm('Resposta inesperada do IXC (HTTP ' . $status . ').');
        }
        return $j;
    }

    /** Consulta: devolve a lista de registros. */
    public function listar(string $tabela, string $campo, string $valor, string $oper = '=', int $quantos = 50, string $ordem = 'desc', int $pagina = 1, string $ordenarPor = 'id'): array
    {
        if (!preg_match('/^[a-z0-9_]+$/', $campo) || !preg_match('/^[a-z0-9_]+$/', $ordenarPor)) throw new ErroCrm('Campo do IXC inválido.');
        $j = $this->chamar($tabela, [
            'qtype' => $tabela . '.' . $campo, 'query' => $valor, 'oper' => $oper,
            'page' => (string)max(1, $pagina), 'rp' => (string)$quantos, 'sortname' => $tabela . '.' . $ordenarPor, 'sortorder' => $ordem,
        ], true);
        if (($j['type'] ?? '') === 'error') {
            throw new ErroCrm('IXC (' . $tabela . '): ' . self::texto($j['message'] ?? 'erro na consulta'));
        }
        return is_array($j['registros'] ?? null) ? $j['registros'] : [];
    }

    public function um(string $tabela, string $campo, string $valor): ?array
    {
        return $this->listar($tabela, $campo, $valor, '=', 1)[0] ?? null;
    }

    /** Inclui um registro e devolve o id criado. */
    public function inserir(string $tabela, array $dados): string
    {
        $j = $this->chamar($tabela, self::limpar($dados), false);
        if (($j['type'] ?? '') !== 'success' || empty($j['id'])) {
            throw new ErroCrm('O IXC não aceitou (' . $tabela . '): ' . self::texto($j['message'] ?? 'sem mensagem'));
        }
        return (string)$j['id'];
    }

    /**
     * Altera um registro. A API do IXC troca o registro inteiro: vai o registro como foi lido do IXC
     * ($atual, sem mexer) com os campos de $mudar por cima (esses passam pelo texto_crm).
     */
    public function alterar(string $tabela, string $id, array $atual, array $mudar): void
    {
        $j = $this->chamar($tabela, array_merge(self::datas_para_gravar($atual), self::limpar($mudar)), false, $id);
        if (($j['type'] ?? '') !== 'success') {
            throw new ErroCrm('O IXC não aceitou a alteração (' . $tabela . ' #' . $id . '): ' . self::texto($j['message'] ?? 'sem mensagem'));
        }
    }

    /** Exclui um registro (DELETE). Só usado pela ferramenta do servidor, com confirmação. */
    public function excluir(string $tabela, string $id): void
    {
        if (!ctype_digit($id)) throw new ErroCrm('ID inválido.');
        $j = $this->chamar($tabela, [], false, $id, 'DELETE');
        if (($j['type'] ?? '') !== 'success') {
            throw new ErroCrm('O IXC não aceitou a exclusão (' . $tabela . ' #' . $id . '): ' . self::texto($j['message'] ?? 'sem mensagem'));
        }
    }

    /**
     * O IXC devolve as datas como aaaa-mm-dd, mas na gravação só aceita dd/mm/aaaa: reenviar o registro
     * como veio APAGA as datas (visto na conta a pagar #18718). Aqui elas voltam para dd/mm/aaaa.
     */
    public static function datas_para_gravar(array $r): array
    {
        foreach ($r as $k => $v) {
            if (!is_string($v)) continue;
            if (preg_match('/^0000-00-00( 00:00:00)?$/', $v)) $r[$k] = '';
            elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})( \d{2}:\d{2}:\d{2})?$/', $v, $m)) $r[$k] = "$m[3]/$m[2]/$m[1]" . ($m[4] ?? '');
        }
        return $r;
    }

    /**
     * Tudo o que gravamos no IXC passa pelo texto_crm: tira < > " ` e caracteres de controle,
     * para ninguém colocar HTML ou script no IXC pelos campos do app (nome, rua, bairro...).
     */
    private static function limpar(array $dados): array
    {
        foreach ($dados as $k => $v) {
            if (is_string($v)) {
                $dados[$k] = texto_crm($v, 6000);
            } elseif (is_array($v)) {
                $dados[$k] = self::limpar($v);
            }
        }
        return $dados;
    }

    private static function texto(mixed $m): string
    {
        return mb_substr(trim(strip_tags(is_string($m) ? $m : json_encode($m, JSON_UNESCAPED_UNICODE))), 0, 300);
    }
}

function ixc_config(): array
{
    $c = config()['ixc'] ?? [];
    if (empty($c['url'])) {
        throw new ErroCrm('O IXC não está configurado: falta ixc.url no config.php.');
    }
    return $c;
}

function ixc_token_arquivo(): string
{
    return (string)(config()['ixc']['token_arquivo'] ?? '/etc/comercial-sidnet/ixc-token');
}

function ixc(): Ixc
{
    static $c = null;
    if ($c === null) {
        $cfg = ixc_config();
        $tok = trim((string)@file_get_contents(ixc_token_arquivo()));
        if (!preg_match('/^\d+:[A-Za-z0-9]{20,}$/', $tok)) {
            throw new ErroCrm('Token do IXC não encontrado. No servidor, rode: php server/bin/ixc.php token');
        }
        $c = new Ixc((string)$cfg['url'], $tok);
    }
    return $c;
}

/** "12345678901" -> "123.456.789-01" (o IXC guarda o CPF com máscara) */
function cpf_mascara(string $cpf): string
{
    $d = so_digitos($cpf);
    return strlen($d) === 11 ? substr($d, 0, 3) . '.' . substr($d, 3, 3) . '.' . substr($d, 6, 3) . '-' . substr($d, 9) : $d;
}

/** Cliente do IXC pelo CPF (com ou sem máscara). */
function ixc_cliente_por_cpf(string $cpf): ?array
{
    $d = so_digitos($cpf);
    if (strlen($d) !== 11) {
        return null;
    }
    $api = ixc();
    return $api->um('cliente', 'cnpj_cpf', cpf_mascara($d)) ?? $api->um('cliente', 'cnpj_cpf', $d);
}

/**
 * Valores padrão do cadastro de cliente no IXC (os mesmos da documentação da API e da tela).
 * Pela API, campo de seleção que não vai fica vazio e o IXC recusa ("valor ... inválido").
 */
const IXC_CLIENTE_PADRAO = [
    'tipo_cliente_scm' => '01', 'pais' => 'Brasil', 'cadunico' => 'N', 'filtra_filial' => 'S', 'convert_cliente_forn' => 'N',
    'acesso_automatico_central' => 'P', 'alterar_senha_primeiro_acesso' => 'P', 'senha_hotsite_md5' => 'N', 'hotsite_acesso' => '2',
    'cadastrado_via_viabilidade' => 'N', 'participa_cobranca' => 'S', 'participa_pre_cobranca' => 'S',
    'cob_envia_email' => 'S', 'cob_envia_sms' => 'S', 'tipo_pessoa_titular_conta' => 'F',
    'regua_cobranca_considera' => 'P', 'regua_cobranca_wpp' => 'S', 'regua_cobranca_notificacao' => 'S', 'orgao_publico' => 'N',
    'pis_retem' => 'S', 'cofins_retem' => 'S', 'csll_retem' => 'S', 'irrf_retem' => 'S', 'desconto_irrf_valor_inferior' => 'N',
    'inss_retem' => 'S', 'cli_desconta_iss_retido_total' => 'S', 'percentual_reducao' => '0.00',
];

/** Padrões da negociação (documentação da API de crm_negociacoes). */
const IXC_NEGOCIACAO_PADRAO = [
    'auto_viabilidade' => 'N', 'alerta' => 'S', 'origem' => 'outros', 'inserir_tarefa' => 'S', 'inserir_atendimento' => 'S',
    'inserir_acesso' => 'S', 'inserir_contrato' => 'S', 'autenticacao' => 'L', 'tipo_conexao_mapa' => 'F', 'prioridade' => 'M',
    'melhor_horario_reserva' => 'Q',
];

/** Colunas de uma tabela do IXC (lidas de um registro qualquer). Vazio se não deu para ler. */
function ixc_colunas(string $tabela): array
{
    static $cache = [];
    if (!isset($cache[$tabela])) {
        try {
            $reg = ixc()->listar($tabela, 'id', '0', '>', 1)[0] ?? [];
        } catch (ErroCrm) {
            $reg = [];
        }
        $cache[$tabela] = array_fill_keys(array_keys($reg), true);
    }
    return $cache[$tabela];
}

/** Gênero, com as opções da tela do IXC (código do app => texto). */
const IXC_GENEROS = ['F' => 'FEMININO', 'M' => 'MASCULINO', 'NB' => 'NÃO BINÁRIO', 'O' => 'OUTRO', 'PNI' => 'PREFIRO NÃO DIZER'];
/** Código que vai no campo de gênero do IXC (troque em ixc.generos no config.php se o IXC usar outros). */
const IXC_GENERO_CODIGOS = ['F' => 'F', 'M' => 'M', 'NB' => 'NB', 'O' => 'O', 'PNI' => 'P'];

/** Plano de venda (vd_contratos) pelo nome que o app usa. */
function ixc_plano(string $nome): ?array
{
    $nome = up($nome);
    if ($nome === '') {
        return null;
    }
    foreach (ixc()->listar('vd_contratos', 'nome', $nome, 'L', 50) as $p) {
        if (up($p['nome'] ?? '') === $nome) {
            return $p;
        }
    }
    return null;
}

/** Id da cidade no IXC pelo nome (e UF, se houver mais de uma). */
function ixc_cidade(string $nome, string $uf): string
{
    $nome = up($nome);
    if ($nome === '') {
        return '';
    }
    $achou = '';
    foreach (ixc()->listar('cidade', 'nome', $nome, 'L', 30) as $c) {
        if (up(sem_acento($c['nome'] ?? '')) === up(sem_acento($nome))) {
            $achou = $achou ?: (string)$c['id'];
            if ($uf !== '' && in_array(up((string)($c['uf'] ?? '')), [up($uf)], true)) {
                return (string)$c['id'];
            }
        }
    }
    return $achou;
}

function sem_acento(string $s): string
{
    $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    return $t === false ? $s : $t;
}

/** "10/11/2026 14:30" -> "10/11/2026"; vazio vira hoje. */
function data_br(?string $s): string
{
    return preg_match('#^(\d{2}/\d{2}/\d{4})#', (string)$s, $m) ? $m[1] : date('d/m/Y');
}

/** Texto completo do cadastro, para a observação do lead e a mensagem do atendimento. */
function ixc_descricao(array $r, array $venda, array $vendedor): string
{
    $tipo = $r['tipo'] ?? 'venda';
    $L = [];
    $add = function (string $rot, mixed $v) use (&$L): void {
        $v = trim((string)$v);
        if ($v !== '') $L[] = $rot . ': ' . $v;
    };
    $L[] = ['venda' => 'VENDA NOVA', 'segundo' => 'SEGUNDO PONTO', 'upgrade' => 'UPGRADE'][$tipo] . ' PELO APP COMERCIAL + SIDNET';
    $add('CLIENTE', up($r['nome'] ?? ''));
    $add('CPF', $r['cpf'] ?? '');
    $add('TELEFONE', $r['tel1'] ?? '');
    $add('TELEFONE 2', $r['tel2'] ?? '');
    $add('E-MAIL', strtolower(trim((string)($r['email'] ?? ''))));
    if ($tipo === 'upgrade') {
        $add('VELOCIDADE ATUAL', up($r['velAtual'] ?? ''));
        $add('VALOR ATUAL', ($r['valAtual'] ?? '') !== '' ? 'R$ ' . valor_brl($r['valAtual']) : '');
        $add('NOVA VELOCIDADE', up($r['velNova'] ?? ''));
        $add('NOVO VALOR', ($r['valNovo'] ?? '') !== '' ? 'R$ ' . valor_brl($r['valNovo']) : '');
        foreach (extras_upgrade($r) as $e) $L[] = $e;
    } else {
        $add('PLANO', up($r['plano'] ?? ''));
        $add('VENCIMENTO', ($r['venc'] ?? '') !== '' ? 'DIA ' . $r['venc'] : '');
        $end = trim(implode(', ', array_filter([up($r['rua'] ?? ($r['endereco'] ?? '')), up($r['numero'] ?? ''), up($r['complemento'] ?? ''), up($r['bairro'] ?? ''), up($r['cidade'] ?? ''), up($r['uf'] ?? '')])));
        $add('ENDEREÇO', $end);
        $add('CEP', $r['cep'] ?? '');
        $add('REFERÊNCIA', up($r['referencia'] ?? ''));
        $add('PROVEDOR ATUAL', up($r['provedor'] ?? ''));
        $add('CANAL DE VENDA', up($r['canal'] ?? ''));
        if (up($r['zona'] ?? '') === 'R') $L[] = 'ZONA RURAL';
        $add('LOCAL (GPS)', $r['local'] ?? '');
        if ($tipo === 'venda') {
            $add('APELIDO', up($r['apelido'] ?? ''));
            $add('DATA DE NASCIMENTO', $r['nasc'] ?? '');
            $add('RG', up($r['rg'] ?? ''));
            $add('ÓRGÃO EMISSOR', up($r['rgOrgao'] ?? ''));
            $add('GÊNERO', IXC_GENEROS[up($r['sexo'] ?? '')] ?? '');
            $add('ESTADO CIVIL', up($r['estadoCivil'] ?? ''));
            $add('PROFISSÃO', up($r['profissao'] ?? ''));
            $add('MORADIA', ['P' => 'PRÓPRIA', 'A' => 'ALUGADA'][up($r['moradia'] ?? '')] ?? '');
        }
    }
    if ((int)so_digitos($r['valInst'] ?? '') > 0) $L[] = 'INSTALAÇÃO: R$ ' . valor_brl($r['valInst']);
    if ((int)so_digitos($r['valRot'] ?? '') > 0) $L[] = 'ROTEADOR VENDIDO: R$ ' . valor_brl($r['valRot']);
    if ((int)so_digitos($r['valTv'] ?? '') > 0) $L[] = 'SMART TV BOX VENDIDA: R$ ' . valor_brl($r['valTv']);
    $add('OBSERVAÇÕES', up($r['obs'] ?? ''));
    $L[] = 'VENDEDOR: ' . $vendedor['nome'];
    $L[] = 'CADASTRO NO APP: ' . $venda['id_app'];
    return texto_crm(implode("\n", $L), 6000);
}

/** Lê o que já foi criado no IXC para esta venda (para não duplicar se precisar tentar de novo). */
function ixc_passos(array $venda): array
{
    return json_decode((string)($venda['ixc_passos'] ?? ''), true) ?: [];
}

function ixc_salvar_passos(array $venda, array $p): void
{
    db()->prepare('UPDATE vendas SET ixc_passos = ? WHERE id = ?')->execute([json_encode($p), $venda['id']]);
}

/** Envia uma venda ao IXC. Devolve o que foi criado (texto para o painel) ou lança ErroCrm. */
function repassar_ixc(array $venda, array $vendedor): string
{
    $r = registro_limpo(json_decode($venda['dados'], true) ?: []);
    $r['tipo'] = $venda['tipo'];
    // Decisão do ALEX (13/11/2026): upgrade e 2º ponto só ficam registrados no sistema comercial
    // (para o gestor conferir no fechamento e pagar a comissão). Nada é criado no IXC.
    // ixc.enviar_upgrade_segundo = true volta ao envio antigo (atendimento / pré-contrato).
    // ixc.enviar_upgrade = true liga só o upgrade: atualiza o contato do cliente e abre o atendimento (pedido de 17/11/2026).
    if (ixc_so_comercial($venda['tipo'])) {
        return REGISTRO_SO_COMERCIAL . (($r['ixcCliente'] ?? '') !== '' ? ' · cliente IXC #' . so_digitos((string)$r['ixcCliente']) : '');
    }
    return match ($venda['tipo']) {
        'upgrade' => ixc_upgrade($r, $venda, $vendedor),
        'segundo' => ixc_segundo($r, $venda, $vendedor),
        default => ixc_venda($r, $venda, $vendedor),
    };
}

const REGISTRO_SO_COMERCIAL = 'Registrado no comercial';

/** Upgrade e 2º ponto ficam só no comercial, a não ser que o config.php mande para o IXC. */
function ixc_so_comercial(string $tipo): bool
{
    $cfg = ixc_config();
    if ($tipo === 'upgrade') return empty($cfg['enviar_upgrade']) && empty($cfg['enviar_upgrade_segundo']);
    if ($tipo === 'segundo') return empty($cfg['enviar_upgrade_segundo']);
    return false;
}

function registro_so_comercial(?string $crmId): bool
{
    return str_starts_with((string)$crmId, REGISTRO_SO_COMERCIAL);
}

/**
 * Consulta só de leitura para o app (upgrade e 2º ponto): cliente pelo CPF ou pelo ID do IXC,
 * com os contratos e o plano de cada um. Não grava nada no IXC.
 */
function ixc_consulta_cliente(string $q): ?array
{
    $api = ixc();
    $d = so_digitos($q);
    if ($d === '') return null;
    $cli = strlen($d) === 11 ? ixc_cliente_por_cpf($d) : null;
    if (!$cli && strlen($d) <= 10) $cli = $api->um('cliente', 'id', $d);
    if (!$cli) return null;
    $cidade = '';
    $uf = up((string)($cli['uf'] ?? ''));
    if (($cli['cidade'] ?? '') !== '' && ctype_digit((string)$cli['cidade'])) {
        $cidReg = $api->um('cidade', 'id', (string)$cli['cidade']);
        $cidade = (string)($cidReg['nome'] ?? '');
        if (!preg_match('/^[A-Z]{2}$/', $uf)) $uf = up((string)($cidReg['uf'] ?? ''));
    }
    if (!preg_match('/^[A-Z]{2}$/', $uf) && ctype_digit($uf)) {
        try { $uf = up((string)($api->um('uf', 'id', $uf)['sigla'] ?? '')); } catch (Throwable) { $uf = ''; }
    }
    if (!preg_match('/^[A-Z]{2}$/', $uf)) $uf = '';
    $planos = [];
    $contratos = [];
    foreach (ixc_contratos((string)$cli['id']) as $ct) {
        $st = (string)($ct['status'] ?? '');
        if (!in_array($st, ['A', 'P', 'N'], true)) continue; // ativo, pré-contrato, negativado
        $idPlano = (string)($ct['id_vd_contrato'] ?? '');
        if ($idPlano !== '' && !array_key_exists($idPlano, $planos)) $planos[$idPlano] = $api->um('vd_contratos', 'id', $idPlano);
        $pl = $planos[$idPlano] ?? null;
        $valor = (float)($pl['valor_contrato'] ?? 0);
        $contratos[] = [
            'id' => (string)$ct['id'],
            'plano' => up((string)(($ct['contrato'] ?? '') !== '' ? $ct['contrato'] : ($pl['nome'] ?? ''))),
            'valor' => $valor > 0 ? number_format($valor, 2, ',', '.') : '',
            'status' => ['A' => 'Ativo', 'P' => 'Pré-contrato', 'N' => 'Negativado'][$st],
        ];
        if (count($contratos) >= 10) break;
    }
    $cep = so_digitos((string)($cli['cep'] ?? ''));
    $cpf = so_digitos((string)($cli['cnpj_cpf'] ?? ''));
    return [
        'id' => (string)$cli['id'],
        'nome' => up((string)($cli['razao'] ?? '')),
        'cpf' => strlen($cpf) === 11 ? cpf_mascara($cpf) : '',
        'tel1' => (string)(($cli['telefone_celular'] ?? '') ?: ($cli['whatsapp'] ?? '')),
        'tel2' => (string)(($cli['fone'] ?? '') ?: ($cli['telefone_comercial'] ?? '')),
        'email' => strtolower(trim((string)($cli['email'] ?? ''))),
        'cep' => strlen($cep) === 8 ? substr($cep, 0, 5) . '-' . substr($cep, 5) : '',
        'rua' => up((string)($cli['endereco'] ?? '')),
        'numero' => up((string)($cli['numero'] ?? '')),
        'bairro' => up((string)($cli['bairro'] ?? '')),
        'complemento' => up((string)($cli['complemento'] ?? '')),
        'cidade' => up($cidade),
        'uf' => $uf,
        'contratos' => $contratos,
    ];
}

/** Clientes do IXC com esse CPF (pode haver mais de um cadastro para o mesmo CPF). */
function ixc_clientes_por_cpf(string $cpf): array
{
    $d = so_digitos($cpf);
    if (strlen($d) !== 11) return [];
    $api = ixc();
    $l = $api->listar('cliente', 'cnpj_cpf', cpf_mascara($d), '=', 10);
    if (!$l) $l = $api->listar('cliente', 'cnpj_cpf', $d, '=', 10);
    return $l;
}

/**
 * Consulta só de leitura: a pessoa já foi (ou é) cliente da Sidnet? Se foi, quais boletos estão em aberto
 * e vencidos (para negociar). Não grava nada no IXC.
 */
function ixc_consulta_cpf(string $cpf): array
{
    // data do IXC (aaaa-mm-dd) para dd/mm/aaaa; vazia ou zerada fica vazia
    $dt = fn($v) => preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string)$v, $m) && $m[1] !== '0000' ? "$m[3]/$m[2]/$m[1]" : '';
    $api = ixc();
    $hoje = date('Y-m-d');
    $nomesCt = ['A' => 'Ativo', 'P' => 'Pré-contrato', 'N' => 'Negativado', 'I' => 'Inativo', 'D' => 'Desistiu', 'C' => 'Cancelado'];
    $clientes = [];
    $debitos = [];
    $total = 0.0;
    $ativo = false;
    foreach (ixc_clientes_por_cpf($cpf) as $cli) {
        $id = (string)$cli['id'];
        $cts = [];
        foreach (ixc_contratos($id) as $ct) {
            $st = (string)($ct['status'] ?? '');
            if ($st === 'A') $ativo = true;
            $cts[] = [
                'id' => (string)$ct['id'],
                'plano' => up((string)($ct['contrato'] ?? '')),
                'status' => $nomesCt[$st] ?? $st,
                'ativacao' => $dt((string)($ct['data_ativacao'] ?? '')),
                'cancelamento' => $dt((string)($ct['data_cancelamento'] ?? '')) ?: $dt((string)($ct['data_desistencia'] ?? '')),
            ];
            if (count($cts) >= 10) break;
        }
        foreach ($api->listar('fn_areceber', 'id_cliente', $id, '=', 1000, 'desc') as $b) {
            // A = em aberto (P = pago parcialmente, sobra valor em aberto); R recebido e C cancelado não contam
            if (!in_array((string)($b['status'] ?? ''), ['A', 'P'], true)) continue;
            $venc = substr((string)($b['data_vencimento'] ?? ''), 0, 10);
            if ($venc === '' || $venc >= $hoje) continue; // só o que já venceu
            $valor = (float)(($b['valor_aberto'] ?? '') !== '' ? $b['valor_aberto'] : ($b['valor'] ?? 0));
            if ($valor <= 0) continue;
            $total += $valor;
            $debitos[] = [
                'id' => (string)$b['id'],
                'cliente' => $id,
                'contrato' => (string)($b['id_contrato'] ?? ''),
                'vencimento' => $dt($venc),
                'venc_iso' => $venc,
                'dias' => (int)((strtotime($hoje) - strtotime($venc)) / 86400),
                'valor' => number_format($valor, 2, ',', '.'),
            ];
        }
        $clientes[] = [
            'id' => $id,
            'nome' => up((string)($cli['razao'] ?? '')),
            'ativo' => (string)($cli['ativo'] ?? '') === 'S',
            'tel' => (string)(($cli['telefone_celular'] ?? '') ?: (($cli['whatsapp'] ?? '') ?: ($cli['fone'] ?? ''))),
            'bairro' => up((string)($cli['bairro'] ?? '')),
            'cadastro' => $dt((string)($cli['data_cadastro'] ?? '')),
            'contratos' => $cts,
        ];
    }
    usort($debitos, fn($a, $b) => strcmp($a['venc_iso'], $b['venc_iso']));
    foreach ($debitos as &$d) unset($d['venc_iso']);
    unset($d);
    return [
        'achou' => (bool)$clientes,
        'cliente_ativo' => $ativo,
        'clientes' => $clientes,
        'debitos' => array_slice($debitos, 0, 60),
        'qtd_debitos' => count($debitos),
        'total' => number_format($total, 2, ',', '.'),
    ];
}

/** Ids do IXC da Sidnet (vídeo do cadastro, 11/11/2026). O config.php pode trocar: ixc.canais / ixc.concorrentes. */
const IXC_CANAIS = [
    'WHATSAPP COMERCIAL' => '11', 'TELEFONE' => '13', 'SONDAGEM' => '6', 'SOLICITADO PELO CLIENTE' => '1',
    'PRESENCIAL' => '12', 'OPA! SUITE' => '10', 'INDICACAO DE OUTROS CLIENTES' => '4', 'INDICACAO DE CLIENTE' => '9',
    'GOOGLE' => '2', 'FEIRAS' => '7', 'FACEBOOK' => '3',
];
const IXC_CONCORRENTES = [
    'FIBRON TELECOM' => '7', 'IGAP NET TELECOM' => '2', 'JL TELECON' => '10', 'MAIS TELECOM' => '6', 'MG NET TELECOM' => '4',
    'NAO POSSUI' => '9', 'NENHUM' => '9', 'OUTROS' => '8', 'STATUS TELECOM' => '1', 'SUPERNET TELECOM' => '3', 'WAVE TELECOM' => '5',
];

/** Acha o id pelo nome numa lista nome => id (sem acento; aceita nome parcial como "IGAP"). */
function ixc_id_por_nome(array $mapa, string $nome, string $padrao = ''): string
{
    $n = up(sem_acento(trim($nome)));
    if ($n === '') return $padrao;
    $m = [];
    foreach ($mapa as $k => $v) $m[up(sem_acento((string)$k))] = (string)$v;
    if (isset($m[$n])) return $m[$n];
    foreach ($m as $k => $v) {
        if (str_starts_with($k, $n) || str_starts_with($n, explode(' ', $k)[0] . ' ') || $n === explode(' ', $k)[0]) return $v;
    }
    return $padrao;
}

/** Plano de negociação do CRM (crm_planos_negociacoes) ligado ao plano de venda. */
function ixc_plano_negociacao(array $plano): ?array
{
    $api = ixc();
    try {
        foreach ($api->listar('crm_planos_negociacoes', 'id_vd_contrato', (string)$plano['id'], '=', 5) as $p) return $p;
    } catch (ErroCrm) {
    }
    foreach ($api->listar('crm_planos_negociacoes', 'descricao', up($plano['nome']), 'L', 20) as $p) {
        if (up($p['descricao'] ?? '') === up($plano['nome'])) return $p;
    }
    return null;
}

/**
 * Venda nova, como no processo da Sidnet no IXC:
 *   1) Lead (CRM › Leads)  2) Prospecção (cliente em negociação)  3) Negociação com o plano.
 * Padrão (decisão do ALEX, 16/11/2026): só o passo 1, o lead. O escritório leva o lead adiante no IXC
 * (negociação, prospecção e Vencemos). Criar o cadastro junto com o lead fazia o IXC recusar depois
 * ("CNPJ/CPF já cadastrado") ao salvar o lead.
 * ixc.venda_ate = 'negociacao' volta a fazer os três passos pela API. O antigo 'prospect' agora vale como 'lead'.
 */
function ixc_venda(array $r, array $venda, array $vendedor): string
{
    $cfg = ixc_config();
    $api = ixc();
    $p = ixc_passos($venda);
    if (empty($p['lead'])) {
        $p['lead'] = so_digitos(ixc_lead($r, $venda, $vendedor));
        ixc_salvar_passos($venda, $p);
    }
    $ate = (string)($cfg['venda_ate'] ?? 'lead');
    if ($ate !== 'negociacao') {
        return 'Lead #' . $p['lead'] . ' registrado. Falta no IXC: negociação, prospecção e Vencemos';
    }
    $plano = ixc_plano((string)($r['plano'] ?? ''));
    $canal = ixc_id_por_nome(($cfg['canais'] ?? []) + IXC_CANAIS, (string)($r['canal'] ?? ''), (string)($cfg['canal_padrao'] ?? '12'));
    $conc = ixc_id_por_nome(($cfg['concorrentes'] ?? []) + IXC_CONCORRENTES, (string)($r['provedor'] ?? ''), '8');
    $resp = ($vendedor['ixc_colaborador_id'] ?? '') !== '' ? (string)$vendedor['ixc_colaborador_id'] : (string)($cfg['responsavel_id'] ?? '');
    $filial = (string)($cfg['filial_id'] ?? '1');

    // 2) prospecção: o cadastro do cliente "em negociação" (crm = S), igual ao "Converter em Prospect"
    if (empty($p['prospect'])) {
        $uf = up($r['uf'] ?? '');
        if (!preg_match('/^[A-Z]{2}$/', $uf)) $uf = UF_POR_DDD[substr(so_digitos($r['tel1'] ?? ''), 0, 2)] ?? (string)($cfg['uf_padrao'] ?? 'MG');
        $cid = ixc_cidade((string)($r['cidade'] ?? ''), $uf);
        $cidReg = $cid !== '' ? $api->um('cidade', 'id', $cid) : null;
        $cep = so_digitos($r['cep'] ?? '');
        $cpf = so_digitos($r['cpf'] ?? '');
        if ($cid === '') {
            throw new ErroCrm('A cidade "' . up($r['cidade'] ?? '') . '" não foi achada no IXC. Corrija o nome da cidade no cadastro e envie de novo. (O lead #' . $p['lead'] . ' já foi criado e não será repetido.)');
        }
        if (strlen($cep) !== 8) {
            throw new ErroCrm('O IXC exige o CEP com 8 números. Preencha o CEP no cadastro e envie de novo. (O lead #' . $p['lead'] . ' já foi criado e não será repetido.)');
        }
        $tel1 = (string)($r['tel1'] ?? '');
        $tel2 = (string)($r['tel2'] ?? '') !== '' ? (string)$r['tel2'] : $tel1;
        $d = [
            'ativo' => 'S',
            'id_tipo_cliente' => (string)($cfg['tipo_cliente_id'] ?? '1'),
            'tipo_assinante' => '3',
            'iss_classificacao_padrao' => '99',
            'contribuinte_icms' => 'N',
            'crm' => 'S',
            'status_prospeccao' => 'N',
            'tipo_pessoa' => 'F',
            'razao' => up($r['nome'] ?? ''),
            'cnpj_cpf' => cpf_mascara($cpf),
            'ie_identidade' => up($r['rg'] ?? '') ?: $cpf,
            'data_nascimento' => preg_match('#^\d{2}/\d{2}/\d{4}$#', (string)($r['nasc'] ?? '')) ? $r['nasc'] : '',
            'filial_id' => $filial,
            'id_candato_tipo' => $canal,
            'id_concorrente' => $conc,
            'responsavel' => $resp,
            'data_cadastro' => date('d/m/Y'),
            'cep' => strlen($cep) === 8 ? substr($cep, 0, 5) . '-' . substr($cep, 5) : '',
            'endereco' => up(($r['rua'] ?? '') !== '' ? $r['rua'] : ($r['endereco'] ?? '')),
            'numero' => up($r['numero'] ?? '') ?: 'SN',
            'bairro' => up($r['bairro'] ?? ''),
            'complemento' => up($r['complemento'] ?? ''),
            'bloco' => up($r['bloco'] ?? ''),
            'apartamento' => up($r['apartamento'] ?? ''),
            'cidade' => $cid,
            'uf' => (string)($cidReg['uf'] ?? ''),
            'referencia' => up($r['referencia'] ?? ''),
            'tipo_localidade' => up($r['zona'] ?? '') === 'R' ? 'R' : 'U',
            'telefone_celular' => $tel1,
            'whatsapp' => $tel1,
            'fone' => $tel2,
            'email' => strtolower(trim((string)($r['email'] ?? ''))),
            'obs' => ixc_descricao($r, $venda, $vendedor),
        ];
        $mor = up($r['moradia'] ?? '');
        if (in_array($mor, ['P', 'A'], true)) $d['moradia'] = $mor;
        $d += IXC_CLIENTE_PADRAO; // o que a tela do IXC já marca sozinha; pela API vai vazio e ele recusa
        $p['prospect'] = $api->inserir('cliente', limpar_campos($d));
        ixc_salvar_passos($venda, $p);
    }

    // 3) negociação com o plano, em "Negociando"
    if (empty($p['negociacao'])) {
        $pn = $plano ? ixc_plano_negociacao($plano) : null;
        $nome = $plano ? up($plano['nome']) : up($r['plano'] ?? 'VENDA PELO APP');
        $valor = (string)($pn['valor_mensal'] ?? '') !== '' && (float)($pn['valor_mensal'] ?? 0) > 0 ? (string)$pn['valor_mensal'] : (string)($plano['valor_contrato'] ?? '');
        $d = [
            'id_cliente' => $p['prospect'],
            'id_plano_negocio' => $pn ? (string)$pn['id'] : '',
            'descricao' => $nome,
            'id_contato' => $p['lead'],
            'id_canal_origem' => $canal,
            'id_concorrente' => $conc,
            'id_responsavel' => $resp,
            'id_filial' => $filial,
            'valor_mensal' => $valor,
            'previsao_fechamento' => date('d/m/Y'),
            'status' => 'N',
            'obs' => ixc_descricao($r, $venda, $vendedor),
        ];
        // aba Endereço da negociação: o IXC exige preenchida; usa o endereço do prospect
        $cli = $api->um('cliente', 'id', (string)$p['prospect']) ?? [];
        $end = [
            'cep' => (string)($cli['cep'] ?? ''), 'endereco' => (string)($cli['endereco'] ?? ''), 'numero' => (string)($cli['numero'] ?? ''),
            'complemento' => (string)($cli['complemento'] ?? ''), 'bairro' => (string)($cli['bairro'] ?? ''), 'cidade' => (string)($cli['cidade'] ?? ''),
            'referencia' => (string)($cli['referencia'] ?? ''), 'bloco' => (string)($cli['bloco'] ?? ''), 'apartamento' => (string)($cli['apartamento'] ?? ''),
            'moradia' => (string)($cli['moradia'] ?? ''), 'tipo_localidade' => (string)($cli['tipo_localidade'] ?? '') ?: 'U',
            'latitude' => (string)($cli['latitude'] ?? ''), 'longitude' => (string)($cli['longitude'] ?? ''),
        ];
        if ($end['cep'] === '' || $end['endereco'] === '' || $end['cidade'] === '') {
            throw new ErroCrm('O prospect #' . $p['prospect'] . ' está sem CEP, rua ou cidade no IXC. Complete o endereço dele no IXC e use "Tentar de novo".');
        }
        $d['considera_endereco_cliente'] = 'S';
        foreach ($end as $k => $v) {
            $d[$k . '_cliente'] = $v;
            $d[$k . '_negociacao'] = $v;
        }
        $d['uf_negociacao'] = (string)($cli['uf'] ?? '');
        $d += IXC_NEGOCIACAO_PADRAO;
        $p['negociacao'] = $api->inserir('crm_negociacoes', limpar_campos($d));
        ixc_salvar_passos($venda, $p);
    }
    return 'Lead IXC #' . $p['lead'] . ' · Prospect #' . $p['prospect'] . ' · Negociação #' . $p['negociacao']
        . ($plano ? '' : ' (plano não achado no IXC: confira)') . '. Falta no IXC: Vencemos';
}

function ixc_lead(array $r, array $venda, array $vendedor): string
{
    $cfg = ixc_config();
    $api = ixc();
    $cpf = so_digitos($r['cpf'] ?? '');
    if ($cpf !== '' && empty($venda['forcar_duplicado'])) {
        $ja = $api->um('contato', 'cnpj_cpf', cpf_mascara($cpf)) ?? $api->um('contato', 'cnpj_cpf', $cpf);
        if ($ja) {
            throw new ErroCrm('Possível duplicado: já existe lead com este CPF no IXC (#' . $ja['id'] . '). Confira e use "Enviar mesmo assim" no painel.');
        }
        if ($cli = ixc_cliente_por_cpf($cpf)) {
            throw new ErroCrm('Possível duplicado: este CPF já é cliente no IXC (#' . $cli['id'] . ' ' . ($cli['razao'] ?? '') . '). Se for outro ponto, lance como 2º ponto; ou use "Enviar mesmo assim".');
        }
    }
    $uf = up($r['uf'] ?? '');
    if (!preg_match('/^[A-Z]{2}$/', $uf)) {
        $uf = UF_POR_DDD[substr(so_digitos($r['tel1'] ?? ''), 0, 2)] ?? (string)($cfg['uf_padrao'] ?? 'MG');
    }
    $plano = ixc_plano((string)($r['plano'] ?? ''));
    $cep = so_digitos($r['cep'] ?? '');
    $d = [
        'ativo' => 'S',
        'lead' => 'S',
        'nome' => up($r['nome'] ?? ''),
        'tipo_pessoa' => 'F',
        'ie_identidade' => up($r['rg'] ?? '') ?: $cpf,
        'cnpj_cpf' => $cpf !== '' ? cpf_mascara($cpf) : '',
        'data_nascimento' => preg_match('#^\d{2}/\d{2}/\d{4}$#', (string)($r['nasc'] ?? '')) ? $r['nasc'] : '',
        'id_filial' => (string)($cfg['filial_id'] ?? '1'),
        'data_cadastro' => date('d/m/Y H:i:s'),
        'origem' => (string)($cfg['origem_lead'] ?? 'outros'),
        'id_vd_contrato' => $plano ? (string)$plano['id'] : '',
        'fone_celular' => (string)($r['tel1'] ?? ''),
        'fone_whatsapp' => (string)($r['tel1'] ?? ''),
        'fone_residencial' => (string)($r['tel2'] ?? ''),
        'fone_comercial' => (string)($r['tel2'] ?? ''),
        'email' => strtolower(trim((string)($r['email'] ?? ''))),
        'cep' => strlen($cep) === 8 ? substr($cep, 0, 5) . '-' . substr($cep, 5) : '',
        'endereco' => up(($r['rua'] ?? '') !== '' ? $r['rua'] : ($r['endereco'] ?? '')),
        'numero' => up($r['numero'] ?? ''),
        'bairro' => up($r['bairro'] ?? ''),
        'complemento' => up($r['complemento'] ?? ''),
        'bloco' => up($r['bloco'] ?? ''),
        'apartamento' => up($r['apartamento'] ?? ''),
        'cidade' => ixc_cidade((string)($r['cidade'] ?? ''), $uf),
        'uf' => $uf,
        'referencia' => up($r['referencia'] ?? ''),
        'obs' => ixc_descricao($r, $venda, $vendedor),
    ];
    $mor = up($r['moradia'] ?? '');
    if (in_array($mor, ['P', 'A'], true)) $d['moradia'] = $mor;
    if (!empty($cfg['estagio_lead'])) $d['id_estagio'] = (string)$cfg['estagio_lead'];
    $d['principal'] = 'N';
    $d['id_candidato_tipo'] = ixc_id_por_nome(($cfg['canais'] ?? []) + IXC_CANAIS, (string)($r['canal'] ?? ''), (string)($cfg['canal_padrao'] ?? '12'));
    $d['id_concorrente'] = ixc_id_por_nome(($cfg['concorrentes'] ?? []) + IXC_CONCORRENTES, (string)($r['provedor'] ?? ''), '8');
    $resp = ($vendedor['ixc_colaborador_id'] ?? '') !== '' ? (string)$vendedor['ixc_colaborador_id'] : (string)($cfg['responsavel_id'] ?? '');
    if ($resp !== '') $d['id_responsavel'] = $resp;
    if (!empty($cfg['regiao_cobertura_id'])) $d['id_tipo_elemento'] = (string)$cfg['regiao_cobertura_id'];
    $d['tipo_localidade'] = up($r['zona'] ?? '') === 'R' ? 'R' : 'U';
    // gênero: as mesmas opções da tela do IXC. O nome do campo e os códigos podem ser trocados
    // no config.php (ixc.genero_campo / ixc.generos). Se o IXC recusar, grava o lead sem o gênero
    // (ele continua na observação) para a venda não travar.
    // campos que nem todo IXC tem no lead: só manda os que existem na tabela, senão ele recusa o lead todo
    $cols = ixc_colunas('contato');
    foreach (['ie_identidade', 'fone_comercial'] as $k) {
        if (!isset($cols[$k])) unset($d[$k]);
    }
    $gen = up($r['sexo'] ?? '');
    $codigos = ($cfg['generos'] ?? []) + IXC_GENERO_CODIGOS;
    $campoGen = (string)($cfg['genero_campo'] ?? '');
    foreach ($campoGen !== '' ? [] : ['genero', 'sexo', 'Sexo'] as $k) {
        if (isset($cols[$k])) { $campoGen = $k; break; }
    }
    if ($gen !== '' && isset($codigos[$gen]) && $campoGen !== '') {
        try {
            $id = $api->inserir('contato', limpar_campos($d + [$campoGen => $codigos[$gen]]));
            return 'Lead IXC #' . $id . ($plano ? '' : ' (plano não achado no IXC: confira)');
        } catch (ErroCrm $e) {
            if ($e->temporario) throw $e;
            error_log('IXC recusou o gênero no lead (' . $campoGen . '): ' . $e->getMessage());
        }
    }
    $id = $api->inserir('contato', limpar_campos($d));
    return 'Lead IXC #' . $id . ($plano ? '' : ' (plano não achado no IXC: confira)');
}

/** Abre o atendimento com o assunto; o processo ligado ao assunto dispara a O.S. */
function ixc_atendimento(array $cli, string $assunto, string $titulo, string $msg, ?array $contrato, string $idLogin): string
{
    $cfg = ixc_config();
    $api = ixc();
    if (empty($cfg['setor_id'])) {
        throw new ErroCrm('Falta ixc.setor_id no config.php (setor dos atendimentos no IXC).');
    }
    $a = $api->um('su_oss_assunto', 'id', $assunto);
    if (!$a) {
        throw new ErroCrm('Assunto #' . $assunto . ' não existe no IXC. Confira ixc.assunto_* no config.php.');
    }
    $d = [
        'tipo' => 'C',
        'id_cliente' => (string)$cli['id'],
        'id_contrato' => $contrato ? (string)$contrato['id'] : '',
        'id_login' => $idLogin,
        'id_filial' => (string)($contrato['id_filial'] ?? ($cfg['filial_id'] ?? '1')),
        'id_assunto' => $assunto,
        'id_wfl_processo' => (string)($a['id_processo'] ?? ''),
        'id_ticket_setor' => (string)($cfg['setor_id'] ?? ''),
        'titulo' => $titulo,
        'origem_endereco' => $contrato ? 'CC' : 'C',
        'id_ticket_origem' => 'I',
        'prioridade' => 'M',
        'su_status' => 'N',
        'menssagem' => $msg,
    ];
    if (!empty($cfg['canal_atendimento_id'])) $d['id_canal_atendimento'] = (string)$cfg['canal_atendimento_id'];
    return $api->inserir('su_ticket', limpar_campos($d));
}

/** Contratos do cliente, os ativos primeiro. */
function ixc_contratos(string $idCliente): array
{
    $l = ixc()->listar('cliente_contrato', 'id_cliente', $idCliente, '=', 50, 'asc');
    usort($l, fn($a, $b) => (($a['status'] ?? '') === 'A' ? 0 : 1) <=> (($b['status'] ?? '') === 'A' ? 0 : 1));
    return $l;
}

/** Primeiro login (radusuarios) ligado ao contrato, ou null. */
function ixc_login_do_contrato(?array $ct): ?array
{
    if (!$ct) return null;
    try {
        return ixc()->listar('radusuarios', 'id_contrato', (string)$ct['id'], '=', 5, 'asc')[0] ?? null;
    } catch (ErroCrm) {
        return null;
    }
}

/** Mesmo número? (compara só os dígitos, sem o 55 do país) */
function mesmo_fone(string $a, string $b): bool
{
    $a = preg_replace('/^55(?=\d{10,11}$)/', '', so_digitos($a));
    $b = preg_replace('/^55(?=\d{10,11}$)/', '', so_digitos($b));
    return $a === $b;
}

/**
 * Campos de contato do cadastro do cliente no IXC que o upgrade muda: telefone principal (celular e,
 * se o WhatsApp era o mesmo número ou estava vazio, o WhatsApp), telefone 2 (fone) e e-mail.
 * Só entra o que o vendedor preencheu e está diferente do IXC. Devolve [campos, linhas "ANTES PARA DEPOIS"].
 */
function ixc_contato_mudado(array $cli, array $r): array
{
    $m = [];
    $L = [];
    $tel1 = trim((string)($r['tel1'] ?? ''));
    $tel2 = trim((string)($r['tel2'] ?? ''));
    $email = strtolower(trim((string)($r['email'] ?? '')));
    $cel = (string)($cli['telefone_celular'] ?? '');
    $wpp = (string)($cli['whatsapp'] ?? '');
    if (strlen(so_digitos($tel1)) >= 10 && !mesmo_fone($tel1, $cel)) {
        $m['telefone_celular'] = $tel1;
        $L[] = 'TELEFONE PRINCIPAL: ' . ($cel !== '' ? $cel : '(VAZIO)') . ' PARA ' . $tel1;
        if (so_digitos($wpp) === '' || mesmo_fone($wpp, $cel)) $m['whatsapp'] = $tel1;
    }
    $fone = (string)($cli['fone'] ?? '');
    if (strlen(so_digitos($tel2)) >= 10 && !mesmo_fone($tel2, $fone) && !mesmo_fone($tel2, $tel1)) {
        $m['fone'] = $tel2;
        $L[] = 'TELEFONE 2: ' . ($fone !== '' ? $fone : '(VAZIO)') . ' PARA ' . $tel2;
    }
    $velho = strtolower(trim((string)($cli['email'] ?? '')));
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && $email !== $velho) {
        $m['email'] = $email;
        $L[] = 'E-MAIL: ' . ($velho !== '' ? $velho : '(VAZIO)') . ' PARA ' . $email;
    }
    return [$m, $L];
}

/** Texto do atendimento de upgrade, no modelo que o comercial usa no IXC (resposta padrão de upgrade). */
function ixc_descricao_upgrade(array $r, array $venda, array $vendedor, array $cli, ?array $ct, ?array $login, array $contato, string $avisoContato): string
{
    $valAtual = (int)so_digitos($r['valAtual'] ?? '');
    $valNovo = (int)so_digitos($r['valNovo'] ?? '');
    $sentido = $valAtual > 0 && $valNovo > 0 && $valNovo < $valAtual ? 'DOWNGRADE' : 'UPGRADE';
    $planoAtual = up((string)(($r['planoAtual'] ?? '') !== '' ? preg_replace('/\s*·\s*R\$.*$/u', '', (string)$r['planoAtual']) : ($r['velAtual'] ?? '')));
    if ($planoAtual === '' && $ct) $planoAtual = up((string)($ct['contrato'] ?? ''));
    $L = [];
    $L[] = 'CLIENTE: #' . $cli['id'] . ' ' . up((string)($cli['razao'] ?? ($r['nome'] ?? '')));
    $L[] = 'LOGIN: ' . ($login ? (string)$login['login'] : '(NÃO ACHADO, CONFIRA)');
    $L[] = 'IMPORTANTE - UPGRADE OU DOWNGRADE?: ' . $sentido;
    $L[] = 'PLANO ATUAL (VALOR/MEGAS): ' . ($valAtual > 0 ? 'R$ ' . valor_brl($r['valAtual']) : '') . ($planoAtual !== '' ? ' / ' . $planoAtual : '');
    $L[] = 'NOVO PLANO (VALOR/MEGAS): ' . ($valNovo > 0 ? 'R$ ' . valor_brl($r['valNovo']) : '') . (up($r['velNova'] ?? '') !== '' ? ' / ' . up($r['velNova']) : '');
    if ($ct) $L[] = 'CONTRATO: #' . $ct['id'];
    foreach (extras_upgrade($r) as $e) $L[] = $e;
    if ((int)so_digitos($r['valInst'] ?? '') > 0) $L[] = 'INSTALAÇÃO: R$ ' . valor_brl($r['valInst']);
    if ((int)so_digitos($r['valRot'] ?? '') > 0) $L[] = 'ROTEADOR VENDIDO: R$ ' . valor_brl($r['valRot']);
    if ((int)so_digitos($r['valTv'] ?? '') > 0) $L[] = 'SMART TV BOX VENDIDA: R$ ' . valor_brl($r['valTv']);
    $L[] = 'TELEFONE: ' . trim((string)($r['tel1'] ?? '')) . (trim((string)($r['tel2'] ?? '')) !== '' ? ' / ' . trim((string)$r['tel2']) : '');
    if (trim((string)($r['email'] ?? '')) !== '') $L[] = 'E-MAIL: ' . strtolower(trim((string)$r['email']));
    if ($contato) {
        $L[] = 'CONTATO ATUALIZADO NO CADASTRO PELO APP:';
        foreach ($contato as $c) $L[] = '  ' . $c;
    }
    if ($avisoContato !== '') $L[] = $avisoContato;
    if (up($r['obs'] ?? '') !== '') $L[] = 'OBSERVAÇÕES: ' . up($r['obs']);
    $L[] = 'VENDEDOR: ' . $vendedor['nome'];
    $L[] = 'UPGRADE PELO APP COMERCIAL + SIDNET · ' . $venda['id_app'];
    return texto_crm(implode("\n", $L), 6000);
}

/**
 * Upgrade no IXC (só com ixc.enviar_upgrade): não mexe no plano. Atualiza telefones e e-mail no cadastro
 * do cliente e abre o atendimento com o assunto de upgrade; o atendente finaliza no IXC.
 * Se der erro no meio, "Tentar de novo" continua de onde parou (não abre dois atendimentos).
 */
function ixc_upgrade(array $r, array $venda, array $vendedor): string
{
    $cfg = ixc_config();
    $api = ixc();
    if (empty($cfg['assunto_upgrade'])) {
        throw new ErroCrm('Falta ixc.assunto_upgrade no config.php (id do assunto de upgrade no IXC).');
    }
    $p = ixc_passos($venda);
    if (!empty($p['atendimento'])) {
        return 'Atendimento IXC #' . $p['atendimento'] . (($p['contato'] ?? '') !== '' ? ' · ' . $p['contato'] : '');
    }
    $idCli = so_digitos((string)($r['ixcCliente'] ?? ''));
    $cli = $idCli !== '' ? $api->um('cliente', 'id', $idCli) : null;
    $cli = $cli ?: ixc_cliente_por_cpf((string)($r['cpf'] ?? ''));
    if (!$cli) {
        throw new ErroCrm('Cliente ' . ($idCli !== '' ? '#' . $idCli : 'com CPF ' . ($r['cpf'] ?? '(vazio)')) . ' não encontrado no IXC.');
    }
    $contratos = ixc_contratos((string)$cli['id']);
    $ct = null;
    $idCt = so_digitos((string)($r['ixcContrato'] ?? ''));
    foreach ($contratos as $c) {
        if ($idCt !== '' && (string)$c['id'] === $idCt) $ct = $c;
    }
    $avisoCt = '';
    if (!$ct) {
        $ct = $contratos[0] ?? null;
        if (count($contratos) > 1) {
            $avisoCt = 'ATENÇÃO: O CLIENTE TEM ' . count($contratos) . ' CONTRATOS. ATENDIMENTO ABERTO NO CONTRATO #' . $ct['id'] . '. CONFIRA SE É ESTE.';
        }
    }
    $login = ixc_login_do_contrato($ct);

    // 1) contato no cadastro do cliente (se falhar, o atendimento sai assim mesmo, avisando para atualizar à mão)
    $linhasContato = [];
    $aviso = '';
    if (!isset($p['contato'])) {
        [$mudar, $linhasContato] = ixc_contato_mudado($cli, $r);
        if (!$mudar || array_key_exists('atualizar_contato', $cfg) && !$cfg['atualizar_contato']) {
            $p['contato'] = $mudar ? 'contato não atualizado (desligado no config)' : 'contato já estava igual';
            if ($mudar) {
                $aviso = 'ATUALIZAR O CONTATO NO CADASTRO: ' . implode(' | ', $linhasContato);
                $linhasContato = [];
            }
        } else {
            try {
                $api->alterar('cliente', (string)$cli['id'], $cli, $mudar);
                $p['contato'] = 'contato atualizado';
            } catch (ErroCrm $e) {
                $p['contato'] = 'contato NÃO atualizado: ' . mb_substr($e->getMessage(), 0, 120);
                $aviso = 'O APP NÃO CONSEGUIU ATUALIZAR O CONTATO NO CADASTRO. ATUALIZAR À MÃO: ' . implode(' | ', $linhasContato);
                $linhasContato = [];
            }
        }
        $p['contato_linhas'] = $linhasContato;
        $p['contato_aviso'] = $aviso;
        ixc_salvar_passos($venda, $p);
    }

    // 2) atendimento de upgrade
    $msg = ixc_descricao_upgrade($r, $venda, $vendedor, $cli, $ct, $login, $p['contato_linhas'] ?? [], trim(($p['contato_aviso'] ?? '') . ($avisoCt !== '' ? "\n" . $avisoCt : '')));
    $titulo = 'UPGRADE PELO APP: ' . up((string)($r['velNova'] ?? ''));
    $p['atendimento'] = ixc_atendimento($cli, (string)$cfg['assunto_upgrade'], mb_substr($titulo, 0, 200), $msg, $ct, $login ? (string)$login['id'] : '');
    ixc_salvar_passos($venda, $p);
    return 'Atendimento IXC #' . $p['atendimento'] . ' · ' . $p['contato'];
}

function ixc_segundo(array $r, array $venda, array $vendedor): string
{
    $cfg = ixc_config();
    $api = ixc();
    if (empty($cfg['assunto_segundo'])) {
        throw new ErroCrm('Falta ixc.assunto_segundo no config.php (id do assunto de 2º ponto no IXC).');
    }
    $cli = ixc_cliente_por_cpf((string)($r['cpf'] ?? ''));
    if (!$cli) {
        throw new ErroCrm('Cliente com CPF ' . ($r['cpf'] ?? '(vazio)') . ' não encontrado no IXC. Para quem ainda não é cliente, lance como venda nova.');
    }
    $plano = ixc_plano((string)($r['plano'] ?? ''));
    if (!$plano) {
        throw new ErroCrm('Plano "' . ($r['plano'] ?? '') . '" não encontrado nos planos de venda do IXC. Os nomes precisam ser iguais.');
    }
    $p = ixc_passos($venda);
    $base = ixc_contratos((string)$cli['id'])[0] ?? [];
    $msg = ixc_descricao($r, $venda, $vendedor);

    // 1) contrato novo, como pré-contrato (não gera cobrança até alguém ativar)
    if (empty($p['contrato'])) {
        $pega = fn(string $k) => (string)(($plano[$k] ?? '') !== '' && ($plano[$k] ?? '') !== '0' ? $plano[$k] : ($base[$k] ?? ''));
        $cep = so_digitos($r['cep'] ?? '');
        $temEnd = up($r['rua'] ?? '') !== '';
        $d = [
            'tipo' => 'I',
            'id_cliente' => (string)$cli['id'],
            'id_vd_contrato' => (string)$plano['id'],
            'contrato' => up($plano['nome']),
            'id_tipo_contrato' => !empty($cfg['tipo_contrato_id']) ? (string)$cfg['tipo_contrato_id'] : (string)($base['id_tipo_contrato'] ?? ''),
            'id_modelo' => $pega('id_modelo'),
            'id_filial' => $pega('id_filial') ?: (string)($cfg['filial_id'] ?? '1'),
            'id_tipo_documento' => $pega('id_tipo_documento'),
            'id_carteira_cobranca' => $pega('id_carteira_cobranca'),
            'id_vendedor' => ($vendedor['ixc_vendedor_id'] ?? '') !== '' ? (string)$vendedor['ixc_vendedor_id'] : $pega('id_vendedor'),
            'data' => date('d/m/Y'),
            'status' => 'P',
            'cc_previsao' => 'P',
            'tipo_cobranca' => 'P',
            'renovacao_automatica' => 'S',
            'base_geracao_tipo_doc' => 'P',
            'bloqueio_automatico' => 'S',
            'aviso_atraso' => 'S',
            'endereco_padrao_cliente' => $temEnd ? 'N' : 'S',
            'obs' => $msg,
        ];
        if ($temEnd) {
            $uf = up($r['uf'] ?? '');
            $d += [
                'cep' => strlen($cep) === 8 ? substr($cep, 0, 5) . '-' . substr($cep, 5) : '',
                'endereco' => up($r['rua'] ?? ''), 'numero' => up($r['numero'] ?? ''), 'bairro' => up($r['bairro'] ?? ''),
                'complemento' => up($r['complemento'] ?? ''), 'bloco' => up($r['bloco'] ?? ''), 'apartamento' => up($r['apartamento'] ?? ''),
                'cidade' => ixc_cidade((string)($r['cidade'] ?? ''), $uf), 'referencia' => up($r['referencia'] ?? ''),
            ];
        }
        $p['contrato'] = $api->inserir('cliente_contrato', limpar_campos($d));
        ixc_salvar_passos($venda, $p);
    }
    $contrato = ['id' => $p['contrato'], 'id_filial' => (string)(($plano['id_filial'] ?? '') ?: ($cfg['filial_id'] ?? '1'))];

    // 2) login novo ligado ao contrato
    if (empty($p['login'])) {
        $grupo = $api->um('view_radgrupos_vd_contratos_produtos', 'vd_contratos_produtos_id_vd_contrato', (string)$plano['id']);
        if (!$grupo) {
            throw new ErroCrm('O plano "' . $plano['nome'] . '" não tem plano de velocidade (radgrupo) no IXC. Contrato #' . $p['contrato'] . ' já foi criado; ajuste o plano e use "Tentar de novo".');
        }
        $nomeLogin = strtr((string)($cfg['login_padrao'] ?? '{cpf}-{contrato}'), [
            '{cpf}' => so_digitos($r['cpf'] ?? ''),
            '{contrato}' => $p['contrato'],
            '{cliente}' => (string)$cli['id'],
        ]);
        $d = [
            'id_cliente' => (string)$cli['id'],
            'id_contrato' => $p['contrato'],
            'id_grupo' => (string)$grupo['id'],
            'login' => mb_substr(strtolower($nomeLogin), 0, 50),
            'senha' => gerar_chave(10),
            'senha_md5' => 'N',
            'autenticacao' => (string)($cfg['login_autenticacao'] ?? 'L'),
            'tipo_conexao_mapa' => (string)($cfg['login_tipo_conexao'] ?? 'F'),
            'ativo' => 'S',
            'login_simultaneo' => '1',
            'auto_preencher_ip' => 'H',
            'fixar_ip' => 'H',
            'relacionar_ip_ao_login' => 'H',
            'autenticacao_por_mac' => 'P',
            'auto_preencher_mac' => 'H',
            'relacionar_mac_ao_login' => 'H',
            'tipo_vinculo_plano' => 'D',
            'endereco_padrao_cliente' => 'C',
        ];
        $p['login'] = $api->inserir('radusuarios', limpar_campos($d));
        ixc_salvar_passos($venda, $p);
    }

    // 3) atendimento do 2º ponto (o processo do assunto abre a O.S. de instalação)
    if (empty($p['atendimento'])) {
        $titulo = 'SEGUNDO PONTO PELO APP: ' . up($plano['nome']);
        $p['atendimento'] = ixc_atendimento($cli, (string)$cfg['assunto_segundo'], mb_substr($titulo, 0, 200), $msg, $contrato, (string)$p['login']);
        ixc_salvar_passos($venda, $p);
    }
    return 'Contrato #' . $p['contrato'] . ', login #' . $p['login'] . ', atendimento #' . $p['atendimento'];
}
