<?php
/**
 * Tela Operações → Índice do gerente (incluída pelo painel, usa $pode, $admin, csrf_campo(), h()).
 * Abas: Resumo do mês, O que tirou pontos, Mês a mês, Regras e bônus (admin), Tipos de O.S (admin).
 */
declare(strict_types=1);

$mesHojeG = date('Y-m');
$mesG = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['mes'] ?? '')) && $_GET['mes'] <= $mesHojeG ? (string)$_GET['mes'] : date('Y-m', strtotime('first day of last month'));
$vG = in_array($_GET['v'] ?? '', ['resumo', 'itens', 'hist', 'regras', 'tipos'], true) ? (string)$_GET['v'] : 'resumo';
if (in_array($vG, ['regras', 'tipos'], true) && !$admin) $vG = 'resumo';
$cG = ger_config();
$resG = ger_resultado($mesG);
$cR = $resG['cfg'] ?? $cG; // mês fechado: a regra daquele mês
$lidoG = ger_lido($mesG);
$fechG = $resG['fechado'] ?? null;
$mesesG = array_map(fn($i) => date('Y-m', strtotime(date('Y-m-01') . " -$i month")), range(0, 11));
$lnkG = fn(array $mais = []) => '?' . h(http_build_query(array_merge(['p' => 'gerente', 'mes' => $mesG, 'v' => $vG], $mais)));
$fmtG = fn(?float $v, int $d = 1) => $v === null ? '—' : ($d ? preg_replace('/,?0+$/', '', number_format($v, $d, ',', '.')) : number_format($v, 0, ',', '.'));
$corG = fn(?float $n) => $n === null ? 'mu' : ($n >= (float)$cR['faixa2'] ? 'ok' : ($n >= (float)$cR['faixa1'] ? 'q' : 'er'));
$corV = ['ok' => '#16a34a', 'q' => '#d97706', 'er' => '#dc2626', 'mu' => '#94a3b8'];
$RG = fn(float $v) => 'R$ ' . brl(number_format($v, 2, '.', ''));
$STG = ['' => 'aberta', 'A' => 'aberta', 'AN' => 'em análise', 'EN' => 'encaminhada', 'AS' => 'assumida', 'AG' => 'agendada', 'DS' => 'deslocamento', 'EX' => 'em execução', 'F' => 'finalizada', 'RAG' => 'reagendar'];
?>
<style>
.gr-topo{display:grid;grid-template-columns:240px 1fr;gap:14px}@media(max-width:800px){.gr-topo{grid-template-columns:1fr}}
.gr-nota{text-align:center}.gr-nota .v{font-size:54px;font-weight:800;line-height:1;font-variant-numeric:tabular-nums}
.gr-barra{height:10px;background:var(--line);border-radius:6px;overflow:hidden}.gr-barra i{display:block;height:100%;border-radius:6px}
.gr-bonus{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-top:10px}@media(max-width:560px){.gr-bonus{grid-template-columns:1fr}}
.gr-bonus div{background:var(--bg);border-radius:8px;padding:8px 10px}.gr-bonus b{display:block;font-size:20px}
.gr-set{display:grid;grid-template-columns:repeat(4,1fr);gap:14px}@media(max-width:1100px){.gr-set{grid-template-columns:repeat(2,1fr)}}@media(max-width:600px){.gr-set{grid-template-columns:1fr}}
.gr-set .cab{display:flex;justify-content:space-between;align-items:baseline;gap:8px}.gr-set h3{margin:0;font-size:15px}
.gr-set .sn{font-size:28px;font-weight:800;font-variant-numeric:tabular-nums}
.gr-ind{border-top:1px dashed var(--line);padding:8px 0}.gr-ind .t{display:flex;justify-content:space-between;gap:8px;font-weight:600}
.gr-ind .d{font-size:12.5px;color:var(--muted)}
.gr-aviso{border-left:4px solid #dc2626;background:var(--bg);border-radius:6px;padding:8px 10px;margin:8px 0}
table.gr td input[type=number]{width:76px;text-align:right}
</style>
<div class="topo"><div><h1>Índice do gerente de operações<?= $cR['gerente'] !== '' ? ' · ' . h($cR['gerente']) : '' ?></h1>
  <p class="small">Nota de 0 a 100 do mês que junta instalações, suporte interno, agendamentos e estoque, e diz quanto do bônus é pago. Tudo vem do IXC (só leitura) e do portal; o gerente vê, mas não muda os números.</p></div>
  <div class="row"><form method="get" class="in"><input type="hidden" name="p" value="gerente"><input type="hidden" name="v" value="<?= h($vG) ?>">
    <select name="mes" aria-label="Mês" data-auto><?php foreach ($mesesG as $om): ?><option value="<?= h($om) ?>" <?= $om === $mesG ? 'selected' : '' ?>><?= h(mes_nome($om)) ?><?= $om === $mesHojeG ? ' (até hoje)' : '' ?></option><?php endforeach ?></select><noscript><button>Ver</button></noscript></form>
  <?php if (destino() === 'ixc' && !$fechG): ?><form method="post" action="<?= $lnkG() ?>" class="in"><?= csrf_campo() ?><input type="hidden" name="mes" value="<?= h($mesG) ?>"><button class="pri" name="acao" value="ger_atualizar" title="Só lê no IXC. O sistema também atualiza sozinho a cada 6 horas.">Atualizar do IXC</button></form><?php endif ?></div></div>
<p class="small"><?php if ($fechG): ?><span class="pill ok">mês fechado</span> por <?= h($fechG['por']) ?> em <?= h(rec_dt($fechG['em'])) ?>: números e regras congelados.
  <?php elseif ($lidoG && $lidoG['em'] !== ''): ?>Lido do IXC em <?= h(rec_dt($lidoG['em']) . substr($lidoG['em'], 10, 6)) ?> (<?= h($lidoG['por']) ?>).<?php else: ?><b>Este mês ainda não foi lido do IXC.</b> Clique em "Atualizar do IXC". Estoque já aparece (vem do portal).<?php endif ?>
  <?php if ($lidoG && $lidoG['erro'] !== ''): ?><br><span class="er">Última leitura deu erro: <?= h($lidoG['erro']) ?></span><?php endif ?></p>

<div class="row navv"><?php foreach (['resumo' => 'Resumo do mês', 'itens' => 'O que tirou pontos', 'hist' => 'Mês a mês'] + ($admin ? ['regras' => 'Regras e bônus', 'tipos' => 'Tipos de O.S'] : []) as $k => $t): ?>
  <a class="bt<?= $vG === $k ? ' pri' : '' ?>" href="<?= $lnkG(['v' => $k]) ?>"><?= h($t) ?><?= $k === 'itens' ? ' (' . count(array_filter($resG['itens'], fn($i) => $i['selo'] === 'conta')) . ')' : '' ?></a><?php endforeach ?></div>

<?php if ($vG === 'resumo'):
    $nG = $resG['indice']; $clG = $corG($nG); ?>
<div class="gr-topo">
  <div class="card gr-nota"><div class="small">ÍNDICE DE <?= h(mb_strtoupper(mes_nome($mesG))) ?></div>
    <div class="v" style="color:<?= $corV[$clG] ?>"><?= $fmtG($nG) ?></div><div class="small">de 100</div>
    <div style="margin:10px 0"><span class="pill <?= ['cheio' => 'ok', 'parcial' => 'q', 'sem' => 'er'][$resG['faixa']] ?>"><?= ['cheio' => 'Bônus cheio', 'parcial' => 'Parcial (' . $fmtG($resG['pct'], 0) . '%)', 'sem' => 'Sem bônus'][$resG['faixa']] ?></span></div>
    <div class="gr-barra"><i style="width:<?= max(0, min(100, (float)$nG)) ?>%;background:<?= $corV[$clG] ?>"></i></div></div>
  <div class="card"><h2>Bônus</h2>
    <?php if ($resG['trava']): ?><div class="gr-aviso small"><b>Trava:</b> <?= h(implode(', ', array_map(fn($s) => GER_SETORES[$s] . ' (' . $fmtG($resG['setores'][$s]['nota']) . ', mínimo ' . $fmtG((float)$cR['minimo'][$s], 0) . ')', $resG['trava']))) ?> ficou abaixo do mínimo. <?= (float)$cR['trava'] == 1.0 ? 'Só aviso.' : ((float)$cR['trava'] == 0.0 ? 'Bônus zerado.' : 'Bônus cai pela metade.') ?></div>
    <?php else: ?><p class="small">Nenhum setor abaixo do mínimo.</p><?php endif ?>
    <div class="gr-bonus"><div><span class="small">Bônus cheio</span><b><?= $RG((float)$cR['bonus']) ?></b></div><div><span class="small">Pela faixa</span><b><?= $RG((float)$resG['valor_faixa']) ?></b></div><div><span class="small">A pagar</span><b><?= $RG((float)$resG['valor']) ?></b></div></div>
    <p class="small">Faixas: abaixo de <?= $fmtG((float)$cR['faixa1'], 0) ?> não recebe · de <?= $fmtG((float)$cR['faixa1'], 0) ?> até abaixo de <?= $fmtG((float)$cR['faixa2'], 0) ?> recebe <?= $fmtG((float)$cR['faixa_pct'], 0) ?>% · <?= $fmtG((float)$cR['faixa2'], 0) ?> ou mais recebe cheio.</p>
    <?php if ($admin): ?><form method="post" action="<?= $lnkG() ?>" class="row"><?= csrf_campo() ?><input type="hidden" name="mes" value="<?= h($mesG) ?>">
      <?php if ($fechG): ?><button name="acao" value="ger_reabrir">Reabrir o mês</button>
      <?php elseif ($mesG < $mesHojeG): ?><button class="pri" name="acao" value="ger_fechar" title="Congela os números e as regras do mês">Fechar o mês com <?= $RG((float)$resG['valor']) ?></button><?php else: ?><span class="small">O mês só pode ser fechado depois que acabar.</span><?php endif ?></form><?php endif ?>
  </div>
</div>
<div class="gr-set" style="margin-top:14px">
<?php foreach (GER_SETORES as $s => $nomeS): $st = $resG['setores'][$s]; $cs = $corG($st['nota']); ?>
  <div class="card"><div class="cab"><h3><?= h($nomeS) ?></h3><span class="small">peso <?= $fmtG((float)$cR['pesos'][$s], 0) ?>%</span></div>
    <div class="row" style="align-items:center"><span class="sn" style="color:<?= $corV[$cs] ?>"><?= $fmtG($st['nota']) ?></span><?= $st['abaixo'] ? '<span class="pill er">abaixo do mínimo</span>' : '' ?><?= $st['nota'] === null ? '<span class="small">sem dados no mês</span>' : '' ?></div>
    <div class="gr-barra" style="margin:6px 0 8px"><i style="width:<?= max(0, min(100, (float)$st['nota'])) ?>%;background:<?= $corV[$cs] ?>"></i></div>
    <?php foreach (GER_INDS as $k => [$sI, $nomeI, $u]): if ($sI !== $s) continue; $x = $resG['ind'][$k]; $ci = $corG($x['nota']); $ri = $cR['ind'][$k]; ?>
    <div class="gr-ind"><div class="t"><span><?= h($nomeI) ?></span><span style="color:<?= $corV[$ci] ?>"><?= $x['res'] === null ? '—' : $fmtG($x['res']) . $u ?></span></div>
      <div class="d">meta <?= $fmtG((float)$ri['meta']) . $u ?> · nota <?= $fmtG($x['nota']) ?><?= $k !== 'est.parado' && $x['base'] ? ' · ' . $x['ok'] . ' de ' . $x['base'] : '' ?></div>
      <?php if ($x['det']): ?><div class="d"><?= h(implode(' · ', $x['det'])) ?></div><?php endif ?></div>
    <?php endforeach ?></div>
<?php endforeach ?>
</div>
<p class="small">Cada indicador tira 100 na meta e 0 no piso, em linha reta entre os dois. Indicador sem nenhum caso no mês fica de fora e o peso vai para os outros.</p>

<?php elseif ($vG === 'itens'):
    $setF = isset(GER_SETORES[$_GET['s'] ?? '']) ? (string)$_GET['s'] : '';
    $selF = in_array($_GET['sel'] ?? '', ['conta', 'todos'], true) ? (string)$_GET['sel'] : 'conta';
    $itG = array_values(array_filter($resG['itens'], fn($i) => ($setF === '' || GER_INDS[$i['ind']][0] === $setF) && ($selF === 'todos' || $i['selo'] === 'conta'))); ?>
<div class="row navv"><?php foreach (['' => 'Todos os setores'] + GER_SETORES as $k => $t): ?><a class="bt<?= $setF === $k ? ' pri' : '' ?>" href="<?= $lnkG(['s' => $k, 'sel' => $selF]) ?>"><?= h($t) ?></a><?php endforeach ?>
  <a class="bt<?= $selF === 'todos' ? ' pri' : '' ?>" href="<?= $lnkG(['s' => $setF, 'sel' => $selF === 'todos' ? 'conta' : 'todos']) ?>"><?= $selF === 'todos' ? 'Só o que tirou pontos' : 'Ver também o que não conta e o desconsiderado' ?></a></div>
<div class="card tw"><table class="rec">
  <thead><tr><th>Setor</th><th>Indicador</th><th>Item</th><th>Cliente</th><th>O que aconteceu</th><?= $admin && !$fechG ? '<th></th>' : '' ?></tr></thead>
  <?php foreach ($itG as $i): [$sI, $nomeI] = GER_INDS[$i['ind']]; ?>
  <tr><td><?= h(GER_SETORES[$sI]) ?></td><td class="small"><?= h($nomeI) ?></td><td><b><?= h($i['titulo']) ?></b></td><td><?= h($i['cliente']) ?></td>
    <td><?= h($i['txt']) ?> <span class="pill <?= ['conta' => 'er', 'não conta' => 'mu', 'desconsiderado' => 'mu'][$i['selo']] ?? 'mu' ?>"><?= h($i['selo'] === 'conta' ? 'conta contra' : $i['selo']) ?></span>
      <?php if ($i['desc']): ?><br><span class="small">Desconsiderado por <?= h($i['desc']['por']) ?> em <?= h(rec_dt($i['desc']['em'])) ?>: <?= h($i['desc']['motivo']) ?></span><?php endif ?></td>
    <?php if ($admin && !$fechG): ?><td><form method="post" action="<?= $lnkG(['s' => $setF, 'sel' => $selF]) ?>" style="display:grid;gap:4px;min-width:200px"><?= csrf_campo() ?><input type="hidden" name="mes" value="<?= h($mesG) ?>"><input type="hidden" name="chave" value="<?= h($i['chave']) ?>">
      <?php if ($i['desc']): ?><button name="acao" value="ger_descons_tirar">Voltar a contar</button>
      <?php elseif ($i['selo'] === 'conta'): ?><input name="motivo" placeholder="Motivo (ex.: chuva, cliente ausente)" maxlength="300" aria-label="Motivo"><button name="acao" value="ger_descons">Desconsiderar</button><?php endif ?></form></td><?php endif ?></tr>
  <?php endforeach ?>
  <?php if (!$itG): ?><tr><td colspan="6" class="small">Nada tirou pontos<?= $setF !== '' ? ' neste setor' : '' ?> em <?= h(mes_nome($mesG)) ?>.</td></tr><?php endif ?>
</table></div>
<p class="small">"Desconsiderar" tira o item da conta (numerador e total) e fica registrado quem tirou, quando e o motivo. Só o admin pode.</p>

<?php elseif ($vG === 'hist'):
    $histG = ger_historico();
    foreach ($mesesG as $m) if (!isset($histG[$m]) && $m >= date('Y-m', strtotime('-5 month'))) {
        if (!ger_lido($m) && $m !== $mesG) continue;
        $x = ger_calcular($m);
        $histG[$m] = ['indice' => $x['indice'], 'valor' => $x['valor'], 'setores' => array_map(fn($s) => $s['nota'], $x['setores']), 'faixa' => $x['faixa'], 'trava' => $x['trava'], 'fechado' => false];
    }
    krsort($histG); ?>
<div class="card tw"><table class="rec">
  <thead><tr><th>Mês</th><?php foreach (GER_SETORES as $nomeS): ?><th class="n"><?= h($nomeS) ?></th><?php endforeach ?><th class="n">Índice</th><th>Faixa</th><th class="n">Bônus</th></tr></thead>
  <?php foreach ($histG as $m => $x): ?>
  <tr><td><a href="?p=gerente&amp;mes=<?= h($m) ?>"><?= h(mes_nome($m)) ?></a></td><?php foreach (array_keys(GER_SETORES) as $s): ?><td class="n"><?= $fmtG($x['setores'][$s] ?? null) ?></td><?php endforeach ?>
    <td class="n"><b><?= $fmtG($x['indice']) ?></b></td>
    <td><span class="pill <?= ['cheio' => 'ok', 'parcial' => 'q', 'sem' => 'er'][$x['faixa']] ?>"><?= ['cheio' => 'cheio', 'parcial' => 'parcial', 'sem' => 'sem bônus'][$x['faixa']] ?></span><?= $x['trava'] ? ' <span class="pill er">trava</span>' : '' ?> <span class="pill mu"><?= $x['fechado'] ? 'fechado' : 'aberto' ?></span></td>
    <td class="n"><?= $RG((float)$x['valor']) ?></td></tr>
  <?php endforeach ?>
  <?php if (!$histG): ?><tr><td colspan="8" class="small">Nenhum mês lido ainda.</td></tr><?php endif ?>
</table></div>
<p class="small">Mês fechado fica congelado com as regras daquele mês (mudar uma regra hoje não muda o que já foi fechado). Mês aberto é calculado com a regra de hoje.</p>

<?php elseif ($vG === 'regras'): $c = $cG; ?>
<form method="post" action="<?= $lnkG() ?>"><?= csrf_campo() ?><input type="hidden" name="acao" value="ger_regras">
<div class="card"><h2>Gerente e bônus</h2>
  <div class="row"><label>Nome do gerente <input name="gerente" value="<?= h($c['gerente']) ?>" maxlength="80"></label>
    <label>Bônus cheio R$ <input name="bonus" value="<?= h(brl(number_format((float)$c['bonus'], 2, '.', ''))) ?>" style="width:110px"></label></div></div>
<div class="card"><h2>Pesos, metas e pisos</h2>
  <p class="small">Meta = nota 100, piso = nota 0, em linha reta entre os dois. O peso do indicador vale dentro do setor; o peso do setor vale no índice. "Mínimo" é a nota abaixo da qual o setor liga a trava.</p>
  <div class="tw"><table class="rec gr"><thead><tr><th>Setor / indicador</th><th class="n">Peso</th><th class="n">Meta</th><th class="n">Piso</th><th class="n">Mínimo do setor</th></tr></thead>
  <?php foreach (GER_SETORES as $s => $nomeS): ?>
    <tr style="background:var(--bg)"><td><b><?= h($nomeS) ?></b></td><td class="n"><input type="number" step="any" name="pesos[<?= $s ?>]" value="<?= h((string)$c['pesos'][$s]) ?>">%</td><td></td><td></td><td class="n"><input type="number" step="any" name="minimo[<?= $s ?>]" value="<?= h((string)$c['minimo'][$s]) ?>"></td></tr>
    <?php foreach (GER_INDS as $k => [$sI, $nomeI, $u, $menor]): if ($sI !== $s) continue; $r = $c['ind'][$k]; ?>
    <tr><td style="padding-left:22px"><?= h($nomeI) ?><?= $menor ? ' <span class="small">(menor é melhor)</span>' : '' ?></td>
      <td class="n"><input type="number" step="any" name="ind[<?= $k ?>][peso]" value="<?= h((string)$r['peso']) ?>">%</td>
      <td class="n"><input type="number" step="any" name="ind[<?= $k ?>][meta]" value="<?= h((string)$r['meta']) ?>"><?= h(trim($u)) ?></td>
      <td class="n"><input type="number" step="any" name="ind[<?= $k ?>][piso]" value="<?= h((string)$r['piso']) ?>"><?= h(trim($u)) ?></td><td></td></tr>
    <?php endforeach ?>
  <?php endforeach ?></table></div></div>
<div class="card"><h2>Faixas e trava</h2>
  <div class="row"><label>Abaixo de <input type="number" step="any" name="faixa1" value="<?= h((string)$c['faixa1']) ?>" style="width:70px"> não recebe</label>
    <label>até abaixo de <input type="number" step="any" name="faixa2" value="<?= h((string)$c['faixa2']) ?>" style="width:70px"> recebe <input type="number" step="any" name="faixa_pct" value="<?= h((string)$c['faixa_pct']) ?>" style="width:70px">%</label>
    <span class="small">a partir da 2ª nota recebe 100%</span></div>
  <p class="small" style="margin-bottom:4px">Se um setor ficar abaixo do mínimo:</p>
  <div class="row"><?php foreach (['0.5' => 'o bônus cai pela metade', '0' => 'o bônus zera', '1' => 'só avisa'] as $tv => $tt): ?><label><input type="radio" name="trava" value="<?= $tv ?>" <?= (string)(float)$c['trava'] === (string)(float)$tv ? 'checked' : '' ?>> <?= $tt ?></label><?php endforeach ?></div></div>
<div class="card"><h2>Prazos</h2><div class="tw"><table class="rec gr">
  <tr><td>Venda instalada no prazo: até quantos dias da venda até a O.S de instalação concluída (venda ainda sem instalação só conta contra depois desse prazo)</td><td class="n"><input type="number" name="prazo_inst" value="<?= (int)$c['prazo_inst'] ?>"> dias</td></tr>
  <tr><td>Retorno depois da instalação: O.S que conta como retorno aberta até</td><td class="n"><input type="number" name="dias_ret" value="<?= (int)$c['dias_ret'] ?>"> dias</td></tr>
  <tr><td>O.S de suporte fechada em até</td><td class="n"><input type="number" name="horas_sup" value="<?= (int)$c['horas_sup'] ?>"> horas</td></tr>
  <tr><td>Reincidência: o mesmo cliente abre nova O.S de suporte em até</td><td class="n"><input type="number" name="dias_reinc" value="<?= (int)$c['dias_reinc'] ?>"> dias</td></tr>
  <tr><td>Equipamento recolhido testado em até</td><td class="n"><input type="number" name="dias_teste" value="<?= (int)$c['dias_teste'] ?>"> dias</td></tr>
  <tr><td>Vendas do portal que viram instalação</td><td class="n"><label><input type="checkbox" name="vendas_tipos[]" value="venda" <?= in_array('venda', $c['vendas_tipos'], true) ? 'checked' : '' ?>> venda nova</label> <label><input type="checkbox" name="vendas_tipos[]" value="segundo" <?= in_array('segundo', $c['vendas_tipos'], true) ? 'checked' : '' ?>> 2º ponto</label></td></tr>
</table></div>
  <p class="small"><b>Reagendamento:</b> quem reagenda escreve na O.S (mensagem ou observação) <b>REAGENDADO: CLIENTE</b> ou <b>REAGENDADO: EMPRESA</b>, igual ao AJUDANTE. Só "EMPRESA" conta contra.</p></div>
<div class="card"><h2>Motivos de cancelamento da venda</h2>
  <p class="small">O sistema lê o motivo do contrato cancelado ou desistente no IXC e procura estas palavras (sem acento, separadas por vírgula). Motivo sem nenhuma palavra conta contra.</p>
  <label class="small">Contam contra o gerente<br><textarea name="cancel_contra" rows="2" style="width:100%"><?= h(implode(', ', $c['cancel_contra'])) ?></textarea></label>
  <label class="small">Não contam (problema do cliente)<br><textarea name="cancel_nao" rows="2" style="width:100%"><?= h(implode(', ', $c['cancel_nao'])) ?></textarea></label></div>
<div class="card"><h2>Diagnósticos de "não resolvido"</h2>
  <?php if ($c['diags']): ?><p class="small">Marque os diagnósticos de fechamento que querem dizer que o problema <b>não</b> foi resolvido. Os outros contam como concluída com sucesso.</p>
  <div class="row"><?php foreach ($c['diags'] as $id => $n): ?><label><input type="checkbox" name="diag_falha[<?= h((string)$id) ?>]" value="1" <?= in_array((string)$id, $c['diag_falha'], true) ? 'checked' : '' ?>> <?= h($n ?: 'diagnóstico ' . $id) ?></label><?php endforeach ?></div>
  <?php else: ?><p class="small">Os diagnósticos aparecem aqui depois da primeira leitura do IXC com O.S de suporte. Até lá, toda O.S finalizada conta como concluída.</p><?php endif ?></div>
<p><button class="pri">Salvar regras</button> <span class="small">Vale para os meses abertos. Mês fechado continua com a regra de quando foi fechado.</span></p>
</form>

<?php elseif ($vG === 'tipos'): $c = $cG;
    $ids = array_unique(array_merge(array_map('strval', array_keys($c['assuntos'])), array_map('strval', array_keys($c['tipos']))));
    $ordT = ['inst' => 0, 'sup' => 1, 'est' => 2, 'proc' => 3, 'nao' => 4];
    usort($ids, fn($a, $b) => [$ordT[ger_tipo($a, $c)['s']], $c['assuntos'][$a] ?? ''] <=> [$ordT[ger_tipo($b, $c)['s']], $c['assuntos'][$b] ?? '']); ?>
<div class="card"><h2>Tipos de O.S (assuntos do IXC)</h2>
  <p class="small">Diga em que setor cada assunto entra. <b>Processo (não conta)</b> é para as O.S que fazem parte do fluxo normal depois da instalação, como PÓS VENDA e AUDITORIA PÓS INSTALAÇÃO: não contam como retorno, nem como suporte, nem no agendamento. Assunto novo começa como "Não conta" até você escolher. Depois de mudar, clique em "Atualizar do IXC" para ler as O.S dos assuntos novos.</p>
  <div class="row"><form method="post" action="<?= $lnkG() ?>" class="in"><?= csrf_campo() ?><button name="acao" value="ger_assuntos" <?= destino() !== 'ixc' ? 'disabled' : '' ?>>Carregar assuntos do IXC</button></form>
    <form method="post" action="<?= $lnkG() ?>" class="in"><?= csrf_campo() ?><button name="acao" value="ger_tipos_analise" title="Os assuntos marcados como 'contam' na Análise da instalação viram Suporte e contam como retorno">Copiar da Análise da instalação</button></form></div></div>
<form method="post" action="<?= $lnkG() ?>" class="card tw"><?= csrf_campo() ?><input type="hidden" name="acao" value="ger_tipos">
  <table class="rec"><thead><tr><th class="n">Nº</th><th>Assunto no IXC</th><th>Entra em</th><th>Conta como retorno da instalação</th><th>Conta no agendamento</th></tr></thead>
  <?php foreach ($ids as $id): $t = ger_tipo($id, $c); ?>
  <tr><td class="n"><?= h($id) ?></td><td><?= h(($c['assuntos'][$id] ?? '') ?: '(nome não carregado)') ?></td>
    <td><select name="t[<?= h($id) ?>][s]"><?php foreach (GER_TIPO_SETOR as $sk => $st): ?><option value="<?= $sk ?>" <?= $t['s'] === $sk ? 'selected' : '' ?>><?= h($st) ?></option><?php endforeach ?></select></td>
    <td><input type="checkbox" name="t[<?= h($id) ?>][r]" value="1" <?= $t['r'] ? 'checked' : '' ?> aria-label="Conta como retorno"></td>
    <td><input type="checkbox" name="t[<?= h($id) ?>][a]" value="1" <?= $t['a'] ? 'checked' : '' ?> aria-label="Conta no agendamento"></td></tr>
  <?php endforeach ?>
  </table>
  <p><button class="pri">Salvar tipos</button> <span class="small">"Retorno" e "agendamento" só valem para Instalação, Suporte e Estoque.</span></p></form>
<?php endif ?>
