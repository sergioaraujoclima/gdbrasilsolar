<?php
/**
 * Segurança e alertas: log de alarmes dos inversores, quedas bruscas de
 * geração e tensão da rede fora da faixa da ANEEL.
 */
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/layout.php';
require __DIR__ . '/../app/consultas.php';
require __DIR__ . '/../app/MonitorInversores.php';

exigir_login();

$hoje    = hoje_local();
$periodo = in_array((int) ($_GET['p'] ?? 0), [7, 30, 90], true) ? (int) $_GET['p'] : 30;
$dia     = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['dia'] ?? '') && $_GET['dia'] <= $hoje ? $_GET['dia'] : $hoje;
$usinaId = (int) ($_GET['usina'] ?? 0) ?: null;
$desde   = (new DateTimeImmutable($hoje))->modify('-' . ($periodo - 1) . ' days')->format('Y-m-d');

$usinas = array_filter(usinas_visiveis(), fn ($u) => $u['fabricante'] !== 'manual');

// Inversores visíveis (a tabela pode ainda não existir antes da migration)
try {
    $params = [];
    $sql = 'SELECT v.*, u.nome AS usina, u.potencia_pico_kwp,
                   (SELECT MAX(l.momento) FROM inversor_leituras l WHERE l.inversor_id = v.id) AS ultima_leitura
            FROM inversores v JOIN usinas u ON u.id = v.usina_id WHERE v.ativo = 1' . filtro_empresa('u', $params);
    if ($usinaId) {
        $sql .= ' AND u.id = ?';
        $params[] = $usinaId;
    }
    $s = db()->prepare($sql . ' ORDER BY u.id, v.numero_serie');
    $s->execute($params);
    $inversores = $s->fetchAll();
    $pronto = true;
} catch (PDOException $e) {
    $inversores = [];
    $pronto = false;
}
$ids = array_map('intval', array_column($inversores, 'id'));
$porId = array_column($inversores, null, 'id');
$invGrafico = (int) ($_GET['inv'] ?? 0);
if (!in_array($invGrafico, $ids, true)) {
    $invGrafico = $ids[0] ?? 0;
}

// Eventos do período
$eventos = [];
if ($ids) {
    $marc = implode(',', array_fill(0, count($ids), '?'));
    $s = db()->prepare(
        "SELECT * FROM inversor_eventos WHERE inversor_id IN ($marc) AND inicio >= ? ORDER BY inicio DESC LIMIT 300"
    );
    $s->execute([...$ids, $desde]);
    $eventos = $s->fetchAll();
}
$conta = ['fabricante' => 0, 'QUEDA' => 0, 'tensao' => 0, 'rede' => 0];
foreach ($eventos as $ev) {
    if ($ev['origem'] !== 'analise') {
        $conta['fabricante']++;
    } elseif ($ev['codigo'] === 'QUEDA') {
        $conta['QUEDA']++;
    } else {
        $conta['tensao']++;
    }
    $conta['rede'] += $ev['categoria'] === 'rede' ? 1 : 0;
}

// Telemetria do dia escolhido
$leituras = [];
if ($invGrafico) {
    $s = db()->prepare(
        'SELECT momento, potencia_w, tensao_1, tensao_2, tensao_3, frequencia, temperatura
         FROM inversor_leituras WHERE inversor_id = ? AND momento >= ? AND momento < ? + INTERVAL 1 DAY ORDER BY momento'
    );
    $s->execute([$invGrafico, $dia, $dia]);
    $leituras = $s->fetchAll();
}
$tensoes = [];
foreach ($leituras as $l) {
    foreach (['tensao_1', 'tensao_2', 'tensao_3'] as $c) {
        if ($l[$c] !== null && (float) $l[$c] > 50) {
            $tensoes[] = (float) $l[$c];
        }
    }
}
$nominal = MonitorInversores::tensaoNominal($tensoes);
$faixa   = MonitorInversores::FAIXAS[$nominal];
$vMin    = $tensoes ? min($tensoes) : null;
$vMax    = $tensoes ? max($tensoes) : null;
$foraFaixa = count(array_filter($tensoes, fn ($v) => MonitorInversores::faixaTensao($v, $nominal) !== 'adequada'));
$quedasDia = [];
if ($invGrafico) {
    $s = db()->prepare(
        "SELECT inicio FROM inversor_eventos WHERE inversor_id = ? AND codigo = 'QUEDA' AND inicio >= ? AND inicio < ? + INTERVAL 1 DAY"
    );
    $s->execute([$invGrafico, $dia, $dia]);
    $quedasDia = $s->fetchAll();
}

$rotuloCategoria = ['rede' => 'Rede da distribuidora', 'cc' => 'Painéis / aterramento', 'interno' => 'Interno do inversor', 'outro' => 'A investigar'];
$nomeInv = fn (array $v) => $v['usina'] . ' · ' . ($v['modelo'] ?: 'Inversor') . ' ' . $v['numero_serie'];

$url = fn (array $mudar = []) => '/painel/monitoramento.php?' . http_build_query(array_filter(
    array_merge(['usina' => $usinaId, 'p' => $periodo, 'dia' => $dia, 'inv' => $invGrafico], $mudar)
));

painel_inicio('Segurança e alertas', 'monitoramento');
?>
<div class="cabecalho">
  <div>
    <h1>Segurança e alertas</h1>
    <p>Log de alarmes dos inversores, quedas bruscas de geração e tensão da rede. Atualiza a cada 30 minutos.</p>
  </div>
  <form method="get" class="visoes" style="margin:0">
    <?= selecao('usina', 'Usina', array_column($usinas, 'nome', 'id'), $usinaId, true) ?>
    <?= selecao('p', 'Período', [7 => 'Últimos 7 dias', 30 => 'Últimos 30 dias', 90 => 'Últimos 90 dias'], $periodo) ?>
    <input type="hidden" name="dia" value="<?= e($dia) ?>">
    <button class="botao botao-claro botao-p">Filtrar</button>
  </form>
</div>

<?php if (!$pronto): ?>
  <p class="aviso aviso-erro">O banco ainda não tem as tabelas do monitoramento. Elas são criadas no próximo deploy.</p>
<?php elseif (!$inversores): ?>
  <div class="bloco"><p class="vazio">Nenhum inversor cadastrado ainda. A lista vem da Growatt na próxima sincronização (até 30 minutos depois de abrir o painel).</p></div>
<?php else: ?>

<div class="indicadores">
  <div class="indicador indicador-alerta<?= $conta['rede'] ? ' ativo' : '' ?>">
    <div class="rotulo">Eventos ligados à rede</div>
    <div class="valor"><?= $conta['rede'] ?></div>
    <div class="nota">Nos últimos <?= $periodo ?> dias</div>
  </div>
  <div class="indicador">
    <div class="rotulo">Quedas bruscas de geração</div>
    <div class="valor"><?= $conta['QUEDA'] ?></div>
    <div class="nota">Inversor zerou em pleno sol</div>
  </div>
  <div class="indicador">
    <div class="rotulo">Alarmes do inversor</div>
    <div class="valor"><?= $conta['fabricante'] ?></div>
    <div class="nota">Log e status informados pela Growatt</div>
  </div>
  <div class="indicador">
    <div class="rotulo">Tensão em <?= data_br($dia) ?></div>
    <div class="valor"><?= $vMin !== null ? num($vMin) . '–' . num($vMax) . ' <small>V</small>' : '–' ?></div>
    <div class="nota"><?= $tensoes ? ($foraFaixa ? "$foraFaixa leitura(s) fora da faixa adequada" : 'Tudo na faixa adequada')
        . " ({$faixa['adequada'][0]}–{$faixa['adequada'][1]} V)" : 'Sem leituras' ?></div>
  </div>
</div>

<h2>Equipamentos</h2>
<div class="usinas-resumo">
<?php foreach ($inversores as $i => $v):
    $agora = json_decode((string) $v['status_atual'], true) ?: [];
    $falha = (string) ($agora['faultType'] ?? '');
    $aviso = (string) ($agora['warnCode'] ?? '');
    $stat  = isset($agora['status']) ? (int) $agora['status'] : null;
    $minSemDado = $v['ultima_leitura'] ? (int) round((time() - strtotime($v['ultima_leitura'] . ' America/Sao_Paulo')) / 60) : null;
?>
  <div class="usina-cartao" style="--cor: <?= CORES_USINAS[$i % count(CORES_USINAS)] ?>">
    <h3><a href="<?= e($url(['inv' => $v['id']])) ?>"><?= e($v['usina']) ?></a>
      <?php if (($falha !== '' && $falha !== '0') || $stat === 3): ?><span class="etiqueta etiqueta-bloqueado">Em falha<?= $falha !== '' && $falha !== '0' ? ' ' . e($falha) : '' ?></span>
      <?php elseif ($minSemDado === null || $minSemDado > 90): ?><span class="etiqueta etiqueta-parada">Sem dados recentes</span>
      <?php elseif ($stat === 0): ?><span class="etiqueta etiqueta-parada">Aguardando</span>
      <?php else: ?><span class="etiqueta">Normal</span><?php endif; ?>
    </h3>
    <dl>
      <div><dt>Modelo</dt><dd><?= e($v['modelo'] ?: '–') ?></dd></div>
      <div><dt>Série</dt><dd><?= e($v['numero_serie']) ?></dd></div>
      <div><dt>Última leitura</dt><dd><?= $v['ultima_leitura'] ? date('d/m H:i', strtotime($v['ultima_leitura'])) : '–' ?></dd></div>
    </dl>
    <?php if ($aviso !== '' && $aviso !== '0'): ?><p class="nota">Código de aviso atual: <?= e($aviso) ?></p><?php endif; ?>
    <?php if ($v['ultimo_erro']): ?><p class="nota nota-erro">A coleta falhou: <?= e($v['ultimo_erro']) ?></p><?php endif; ?>
  </div>
<?php endforeach; ?>
</div>

<h2>Potência e tensão da rede no dia</h2>
<div class="bloco">
  <form method="get" class="visoes">
    <input type="hidden" name="usina" value="<?= e($usinaId) ?>"><input type="hidden" name="p" value="<?= $periodo ?>">
    <?= selecao('inv', 'Inversor', array_map($nomeInv, $porId), $invGrafico) ?>
    <?= campo('dia', 'Dia', $dia, 'date', 'max="' . $hoje . '"') ?>
    <button class="botao botao-claro botao-p">Mostrar</button>
  </form>
  <?php if (!$leituras): ?>
    <p class="vazio">Sem telemetria para este dia.</p>
  <?php else: ?>
    <div class="grafico"><canvas id="grafico-monitor" role="img" aria-label="Potência do inversor e tensão da rede ao longo do dia; as quedas estão marcadas em vermelho e listadas na tabela de eventos."></canvas></div>
    <p class="nota">Faixa adequada da tensão (ANEEL, PRODIST Módulo 8, <?= $nominal ?> V): <?= $faixa['adequada'][0] ?> a <?= $faixa['adequada'][1] ?> V.
      Abaixo de <?= $faixa['precaria'][0] ?> V ou acima de <?= $faixa['precaria'][1] ?> V a tensão é crítica.</p>
  <?php endif; ?>
</div>

<h2>Eventos dos últimos <?= $periodo ?> dias</h2>
<div class="bloco rolagem">
<?php if (!$eventos): ?>
  <p class="vazio">Nenhum evento no período.</p>
<?php else: ?>
  <table>
    <thead><tr><th>Início</th><th>Duração</th><th>Equipamento</th><th>Origem</th><th>Ocorrência</th><th>Causa provável</th><th class="n">Tensão na hora (V)</th></tr></thead>
    <tbody>
    <?php foreach ($eventos as $ev):
        $det = json_decode((string) $ev['detalhes'], true) ?: [];
        $min = $ev['fim'] ? (int) round((strtotime($ev['fim']) - strtotime($ev['inicio'])) / 60) : null;
        $v = $porId[$ev['inversor_id']] ?? null;
    ?>
      <tr>
        <td><a href="<?= e($url(['dia' => substr($ev['inicio'], 0, 10), 'inv' => $ev['inversor_id']])) ?>"><?= date('d/m/Y H:i', strtotime($ev['inicio'])) ?></a></td>
        <td><?= $min !== null ? ($min < 60 ? "$min min" : num($min / 60, 1) . ' h') : e($ev['situacao'] ?: 'em aberto') ?></td>
        <td><?= $v ? e($v['usina']) : '–' ?></td>
        <td><?= ['fabricante' => 'Log de alarmes', 'telemetria' => 'Status do inversor'][$ev['origem']] ?? 'Análise do sistema' ?></td>
        <td><?= $ev['origem'] === 'fabricante' ? '<strong>' . e($ev['codigo']) . '</strong> ' : '' ?><?= e($ev['descricao'] ?? '') ?>
          <?php if (!empty($det['codigo_falha'])): ?><br><small>Inversor informou falha <?= e($det['codigo_falha']) ?></small>
          <?php elseif (!empty($det['codigo_aviso'])): ?><br><small>Inversor informou aviso <?= e($det['codigo_aviso']) ?></small><?php endif; ?></td>
        <td><span class="etiqueta etiqueta-cat-<?= e($ev['categoria']) ?>"><?= e($rotuloCategoria[$ev['categoria']] ?? $ev['categoria']) ?></span></td>
        <td class="n"><?= isset($det['tensao_min']) && $det['tensao_min'] !== null ? num($det['tensao_min']) . '–' . num($det['tensao_max']) : '–' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
 <p class="nota">Causa provável pelo padrão de códigos da Growatt: 2xx painéis/isolamento, 3xx rede, 4xx interno do inversor. "Rede da distribuidora" também aparece quando a tensão ou a frequência estavam fora da faixa na hora da queda.
    "A investigar": queda sem alteração de tensão registrada — confira o log do inversor e o horário de partida da bomba.</p>
<?php endif; ?>
</div>

<?php if ($leituras): ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script>
(function () {
  if (!window.Chart) { return; }
  var L = <?= json_encode(array_map(fn ($l) => [
      substr($l['momento'], 11, 5),
      $l['potencia_w'] !== null ? round($l['potencia_w'] / 1000, 2) : null,
      $l['tensao_1'] !== null ? (float) $l['tensao_1'] : null,
      $l['tensao_2'] !== null ? (float) $l['tensao_2'] : null,
      $l['tensao_3'] !== null ? (float) $l['tensao_3'] : null,
  ], $leituras)) ?>;
  var quedas = <?= json_encode(array_values(array_map(fn ($q) => substr($q['inicio'], 11, 5), $quedasDia))) ?>;
  var horas = L.map(function (x) { return x[0]; });
  var col = function (i) { return L.map(function (x) { return x[i]; }); };
  var nf = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 1 });
  var faixa = <?= json_encode($faixa['adequada']) ?>;
  Chart.defaults.font.family = 'Figtree, "Segoe UI", sans-serif';
  Chart.defaults.color = '#4a5b6b';
  var linhaTensao = function (rotulo, i, cor) {
    return { label: rotulo, data: col(i), yAxisID: 'v', borderColor: cor, borderWidth: 1.5, pointRadius: 0, tension: 0.2, spanGaps: true };
  };
  new Chart(document.getElementById('grafico-monitor'), {
    type: 'line',
    data: { labels: horas, datasets: [
      { label: 'Potência (kW)', data: col(1), yAxisID: 'kw', borderColor: '#1e8f5e', backgroundColor: 'rgba(30,143,94,.15)', fill: true, borderWidth: 2, pointRadius: 0, tension: 0.2, spanGaps: true },
      linhaTensao('Tensão F1 (V)', 2, '#0f2a44'),
      linhaTensao('Tensão F2 (V)', 3, '#7b4bb7'),
      linhaTensao('Tensão F3 (V)', 4, '#00838f'),
      { label: 'Queda brusca', type: 'scatter', yAxisID: 'kw', pointRadius: 7, pointStyle: 'triangle', rotation: 180,
        backgroundColor: '#c62828', borderColor: '#c62828',
        data: quedas.map(function (h) { var i = horas.indexOf(h); return i < 0 ? null : { x: h, y: 0 }; }).filter(Boolean) }
    ] },
    options: {
      maintainAspectRatio: false,
      interaction: { mode: 'index', intersect: false },
      plugins: {
        legend: { position: 'top', align: 'start', labels: { boxWidth: 14, boxHeight: 14 } },
        tooltip: { callbacks: { label: function (c) {
          return c.dataset.label + ': ' + nf.format(c.parsed.y) + (c.dataset.yAxisID === 'v' ? ' V' : (c.dataset.type === 'scatter' ? '' : ' kW'));
        } } }
      },
      scales: {
        x: { grid: { display: false }, ticks: { maxTicksLimit: 14 } },
        kw: { position: 'left', beginAtZero: true, title: { display: true, text: 'kW' } },
        v: { position: 'right', grid: { display: false }, title: { display: true, text: 'V' },
             suggestedMin: faixa[0] - 15, suggestedMax: faixa[1] + 15 }
      }
    }
  });
})();
</script>
<?php endif; ?>
<?php endif; ?>
<?php painel_fim();
