<?php
/**
 * Conciliação: geração do inversor × leituras do medidor × fatura, ciclo a
 * ciclo, para cada unidade geradora com usina. Também registra as leituras
 * do visor do medidor feitas no local.
 */
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/layout.php';
require __DIR__ . '/../app/consultas.php';
require __DIR__ . '/../app/Conciliacao.php';

exigir_login();
$pdo = db();
$conc = new Conciliacao($pdo);

$geradoras = array_filter(unidades_visiveis(), fn ($c) => $c['tipo'] === 'geradora' && $c['usina_id']);
$ucId = (int) ($_GET['uc'] ?? $_POST['uc'] ?? 0);
if (!isset(array_column($geradoras, null, 'id')[$ucId])) {
    $ucId = (int) (array_values($geradoras)[0]['id'] ?? 0);
}
$uc = $ucId ? array_column($geradoras, null, 'id')[$ucId] : null;
$usina = $uc ? buscar_usina((int) $uc['usina_id']) : null;
$faturas = $uc ? array_reverse(faturas_visiveis($ucId)) : []; // mais antiga primeiro
$constante = Conciliacao::constante($faturas);

/** Última leitura conhecida de cada grandeza (do local ou da fatura), para interpretar os dígitos do visor. */
$referencias = function () use ($conc, $ucId, $faturas): array {
    $ref = [];
    foreach ($faturas as $f) {
        $lf = Conciliacao::leiturasDaFatura($f);
        foreach ($lf as $posto => $l) {
            $ref[$posto] = (float) $l['atual'];
        }
        if ($lf) {
            $ref['total'] = array_sum(array_map(fn ($l) => (float) $l['atual'], $lf));
        }
    }
    foreach ($ucId ? $conc->leituras($ucId) : [] as $g) {
        foreach ($g as $grandeza => $l) {
            $ref[$grandeza] = (float) $l['valor'];
        }
    }
    return $ref;
};

/* ---------- Gravar / apagar leitura ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $uc) {
    csrf_validar();
    if (($_POST['acao'] ?? '') === 'apagar') {
        $pdo->prepare('DELETE FROM leituras_medidor WHERE unidade_id = ? AND momento = ?')->execute([$ucId, (string) $_POST['momento']]);
        avisar('Leitura apagada.');
        redirecionar('/painel/conciliacao.php?uc=' . $ucId);
    }
    $momento = str_replace('T', ' ', (string) ($_POST['momento'] ?? ''));
    $const   = decimal($_POST['constante'] ?? '') ?: $constante;
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $momento)) {
        avisar('Informe a data e a hora da leitura.', 'erro');
        redirecionar('/painel/conciliacao.php?uc=' . $ucId);
    }
    $ref = $referencias();
    $ins = $pdo->prepare(
        'INSERT INTO leituras_medidor (unidade_id, momento, grandeza, codigo, valor, digitado, constante, usuario_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE valor = VALUES(valor), digitado = VALUES(digitado), constante = VALUES(constante), codigo = VALUES(codigo)'
    );
    $gravadas = [];
    foreach (Conciliacao::GRANDEZAS as $g => $info) {
        $dig = trim((string) ($_POST["v_$g"] ?? ''));
        $valor = Conciliacao::interpretar($dig, $ref[$g] ?? null);
        if ($valor === null) {
            continue;
        }
        $ins->execute([$ucId, "$momento:00", $g, texto($_POST["c_$g"] ?? '') ?? $info['codigo'], $valor, $dig, $const, usuario()['id'] ?? null]);
        $gravadas[] = $info['rotulo'] . ' = ' . number_format($valor, 3, ',', '.');
    }
    avisar($gravadas ? 'Leitura gravada: ' . implode('; ', $gravadas) . '. Confira se as casas decimais ficaram certas.' : 'Nenhum valor informado.',
        $gravadas ? 'ok' : 'erro');
    redirecionar('/painel/conciliacao.php?uc=' . $ucId);
}

$ciclos = ($uc && $usina) ? array_reverse($conc->ciclos($uc, $usina, $faturas)) : [];
$aberto = ($uc && $usina) ? $conc->cicloAberto($uc, $usina, $faturas ? end($faturas) : null, hoje_local()) : null;
$leituras = $ucId ? $conc->leituras($ucId) : [];
$chip = ['ok' => ['etiqueta', 'Tudo certo'], 'atencao' => ['etiqueta etiqueta-parada', 'Atenção'], 'erro' => ['etiqueta etiqueta-bloqueado', 'Divergência']];
$kwhOu = fn ($v) => $v === null ? '–' : kwh($v);

painel_inicio('Conciliação', 'conciliacao');
?>
<div class="cabecalho">
  <div>
    <h1>Conciliação da usina</h1>
    <p>Confere, ciclo a ciclo, o que o inversor gerou, o que o medidor registrou e o que a fatura cobrou ou creditou.</p>
  </div>
  <?php if (count($geradoras) > 1): ?>
  <form method="get" class="visoes" style="margin:0">
    <?= selecao('uc', 'Unidade geradora', array_map(fn ($c) => nome_uc($c), array_column($geradoras, null, 'id')), $ucId) ?>
    <button class="botao botao-claro botao-p">Ver</button>
  </form>
  <?php endif; ?>
</div>

<?php if (!$uc || !$usina): ?>
  <div class="bloco"><p class="vazio">Nenhuma unidade geradora ligada a uma usina. Em Unidades, vincule a UC à usina instalada nela.</p></div>
<?php else: ?>

<h2>Ciclo em andamento</h2>
<p class="nota">Desde <?= data_br($aberto['de']) ?> (dia seguinte à última leitura da fatura) até hoje.
  Injeção e consumo saem das suas leituras do medidor; a fatura só confirma no fim do ciclo.</p>
<div class="indicadores">
  <div class="indicador"><div class="rotulo">Gerado pelo inversor</div><div class="valor"><?= $kwhOu($aberto['geracao']) ?></div>
    <div class="nota"><?= $aberto['dias_com_dado'] ?> dia(s) com dados</div></div>
  <div class="indicador"><div class="rotulo">Injetado na rede (medidor)</div><div class="valor"><?= $kwhOu($aberto['injetada']) ?></div>
    <div class="nota"><?= $aberto['leitura_fim'] ? 'Entre as leituras de ' . date('d/m H:i', strtotime($aberto['leitura_inicio'])) . ' e ' . date('d/m H:i', strtotime($aberto['leitura_fim']))
        . ', quando o inversor gerou ' . kwh($aberto['geracao_janela']) : 'Precisa de duas leituras suas dentro do ciclo' ?></div></div>
  <div class="indicador"><div class="rotulo">Consumido direto da usina</div><div class="valor"><?= $kwhOu($aberto['autoconsumo']) ?></div>
    <div class="nota">Gerado menos injetado, na mesma janela (estimativa)</div></div>
  <div class="indicador"><div class="rotulo">Consumo da rede (medidor)</div><div class="valor"><?= $kwhOu($aberto['consumo_rede']) ?></div>
    <div class="nota"><?= isset($aberto['medido']['reservado']) || isset($aberto['medido']['ponta']) ? 'Ponta ' . $kwhOu($aberto['medido']['ponta'] ?? null) . ' · fora ' . $kwhOu($aberto['medido']['fora_ponta'] ?? null) : 'Código 03 × constante' ?></div></div>
</div>
<div class="bloco">
  <?php foreach ($aberto['verificacoes'] as $v): ?>
    <p class="nota"><span class="<?= $chip[$v['nivel']][0] ?>"><?= $chip[$v['nivel']][1] ?></span> <?= e($v['texto']) ?></p>
  <?php endforeach; ?>
</div>

<h2>Leituras do medidor</h2>
<div class="bloco">
  <form method="post" class="grade">
    <?= csrf_campo() ?><input type="hidden" name="uc" value="<?= $ucId ?>">
    <?= campo('momento', 'Data e hora da leitura', (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d\TH:i'), 'datetime-local', 'required') ?>
    <?php foreach (Conciliacao::GRANDEZAS as $g => $info): ?>
      <?= campo("v_$g", $info['rotulo'], '', 'text', 'inputmode="decimal" placeholder="como no visor"') ?>
    <?php endforeach; ?>
    <?= campo('constante', 'Constante (TCs)', number_format($constante, 0, ',', ''), 'text', 'inputmode="decimal"') ?>
    <div><button class="botao">Gravar leitura</button></div>
  </form>
  <p class="nota">Digite os números como aparecem no visor (ex.: 128759). O sistema põe a vírgula no lugar certo comparando com a última leitura;
    se preferir, digite já com vírgula (12.875,9). Deixe em branco o que não leu. A constante vem da fatura.</p>

  <?php if ($leituras): ?>
  <div class="rolagem">
  <table>
    <thead><tr><th>Quando</th>
      <?php foreach (Conciliacao::GRANDEZAS as $g => $info): ?><th class="n"><?= e($info['rotulo']) ?></th><?php endforeach; ?>
      <th></th></tr></thead>
    <tbody>
    <?php $ant = null; foreach ($leituras as $momento => $g):
        $dias = $ant ? (strtotime($momento) - strtotime($ant['momento'])) / 86400 : null; ?>
      <tr>
        <td><?= date('d/m/Y H:i', strtotime($momento)) ?></td>
        <?php foreach (array_keys(Conciliacao::GRANDEZAS) as $gr): ?>
          <td class="n"><?php if (isset($g[$gr])): ?><?= number_format((float) $g[$gr]['valor'], 3, ',', '.') ?>
            <?php if ($ant && isset($ant[$gr])): $d = ((float) $g[$gr]['valor'] - (float) $ant[$gr]['valor']) * (float) $g[$gr]['constante']; ?>
              <br><small>+<?= kwh($d) ?><?= $dias > 0.5 ? ' (' . kwh($d / $dias) . '/dia)' : '' ?></small><?php endif; ?>
          <?php else: ?>–<?php endif; ?></td>
        <?php endforeach; ?>
        <td><form method="post" onsubmit="return confirm('Apagar esta leitura?')"><?= csrf_campo() ?>
          <input type="hidden" name="uc" value="<?= $ucId ?>"><input type="hidden" name="acao" value="apagar">
          <input type="hidden" name="momento" value="<?= e($momento) ?>"><button class="botao botao-claro botao-p">Apagar</button></form></td>
      </tr>
    <?php $ant = ['momento' => $momento] + $g; endforeach; ?>
    </tbody>
  </table>
  </div>
  <p class="nota">Embaixo de cada valor: quanto andou desde a leitura anterior, já multiplicado pela constante.</p>
  <?php endif; ?>
</div>

<h2>Conciliação por fatura</h2>
<div class="bloco rolagem">
<?php if (!$ciclos): ?>
  <p class="vazio">Anexe as faturas desta unidade para conciliar com a geração.</p>
<?php else: ?>
  <table>
    <thead><tr><th>Fatura</th><th>Ciclo</th><th class="n">Gerado (inversor)</th><th class="n">Injetado (fatura)</th>
      <th class="n">Consumido da usina</th><th class="n">Consumo da rede</th><th class="n">Créditos usados</th><th class="n">Saldo</th><th>Situação</th></tr></thead>
    <tbody>
    <?php foreach ($ciclos as $c): ?>
      <tr>
        <td><a href="/painel/faturas.php?ver=<?= (int) $c['fatura_id'] ?>"><?= mes_br($c['referencia']) ?></a></td>
        <td><?= date('d/m', strtotime($c['de'])) ?> a <?= date('d/m', strtotime($c['ate'])) ?></td>
        <td class="n"><?= $kwhOu($c['geracao']) ?><?= $c['perda_estimada'] > 0 ? '<br><small>perdeu ≈ ' . kwh($c['perda_estimada']) . '</small>' : '' ?></td>
        <td class="n"><?= $kwhOu($c['injetada']) ?></td>
        <td class="n"><?= $kwhOu($c['autoconsumo']) ?></td>
        <td class="n"><?= $kwhOu($c['consumo_rede']) ?></td>
        <td class="n"><?= $kwhOu($c['creditos']) ?></td>
        <td class="n"><?= $kwhOu($c['saldo']) ?></td>
        <td><span class="<?= $chip[$c['situacao']][0] ?>"><?= $chip[$c['situacao']][1] ?></span></td>
      </tr>
      <tr class="detalhe"><td colspan="9"><small>
        <?php foreach ($c['verificacoes'] as $v): ?><?= ['ok' => '✔', 'atencao' => '⚠', 'erro' => '✖'][$v['nivel']] ?> <?= e($v['texto']) ?><br><?php endforeach; ?>
        <?= $c['razao_gemea'] !== null ? 'Comparação com ' . e($c['gemea']) . ': ' . round($c['razao_gemea'] * 100) . '% nos mesmos dias.' : '' ?>
      </small></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
  <p class="nota">Gerado = soma diária do inversor entre as datas de leitura da fatura. Consumido da usina = gerado − injetado (energia que a própria carga usou na hora, sem passar pelo medidor).
    Perda estimada = dias parados × geração da usina de mesma potência nos mesmos dias. A conferência com o medidor aparece quando há leituras suas a até 2 dias das datas de leitura da fatura.</p>
</div>
<?php endif; ?>
<?php painel_fim();
