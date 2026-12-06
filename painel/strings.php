<?php
/**
 * Placas e strings: saúde do lado CC de cada inversor.
 * Desenha as strings como fileiras de placas coloridas pelo estado e compara
 * cada string com as outras do mesmo inversor (o inversor não mede placa a placa).
 */
require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/layout.php';
require __DIR__ . '/../app/consultas.php';
require __DIR__ . '/../app/SaudeStrings.php';

$usuario = exigir_login();
$pdo  = db();
$hoje = hoje_local();
$dia  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['dia'] ?? '') && $_GET['dia'] <= $hoje ? $_GET['dia'] : $hoje;

try {
    $params = [];
    $s = $pdo->prepare('SELECT v.*, u.nome AS usina, u.potencia_pico_kwp FROM inversores v JOIN usinas u ON u.id = v.usina_id
                        WHERE v.ativo = 1 AND u.ativo = 1' . filtro_empresa('u', $params) . ' ORDER BY u.id, v.numero_serie');
    $s->execute($params);
    $inversores = array_column($s->fetchAll(), null, 'id');
    $pronto = true;
    $pdo->query('SELECT pv FROM inversor_leituras LIMIT 0');
} catch (PDOException $e) {
    $inversores = [];
    $pronto = false;
}
$invId = (int) ($_GET['inv'] ?? 0);
if (!isset($inversores[$invId])) {
    $invId = (int) array_key_first($inversores);
}
$inv = $inversores[$invId] ?? null;

/* ---------- Placas por string (cadastro) ---------- */
if ($inv && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validar();
    $n = (int) ($_POST['modulos_por_string'] ?? 0);
    $pdo->prepare('UPDATE inversores SET modulos_por_string = ? WHERE id = ?')->execute([$n >= 1 && $n <= 40 ? $n : null, $invId]);
    avisar('Quantidade de placas por string gravada.');
    redirecionar('/painel/strings.php?' . http_build_query(['inv' => $invId, 'dia' => $dia]));
}

$rotulo = [
    'ok'        => ['Gerando normal', 'Corrente parecida com a das outras strings.'],
    'atencao'   => ['Um pouco abaixo', 'Entre 85% e 92% da mediana: sujeira leve ou sombra parcial.'],
    'fraca'     => ['Fraca', 'Abaixo de 85% das outras: sujeira, sombra ou placa danificada.'],
    'aberta'    => ['Sem corrente', 'Zerada com sol enquanto as outras geram: conector, cabo ou fusível de string.'],
    'sem_sol'   => ['Sem sol', 'Pouca luz para comparar (manhã, fim de tarde, nublado).'],
    'sem_dados' => ['Sem dados', 'O inversor não mandou leitura das strings.'],
];

$pontos = $uso = $diag = $ultimo = [];
$agora = null;
$modo = 'dia';
if ($inv) {
    $pontos = SaudeStrings::pontosDoDia($pdo, $invId, $dia);
    $uso    = SaudeStrings::emUsoNoBanco($pdo, $invId, $dia);
    $diag   = SaudeStrings::dia($pontos, $uso);
    $base   = SaudeStrings::relacaoHistorica($pdo, $invId, $dia);
    $diag['mppt'] = SaudeStrings::marcarQueda($diag['mppt'], $base);
    foreach (array_reverse($pontos) as $p) {
        if ($p['pv']) {
            $ultimo = $p;
            break;
        }
    }
    // Hoje, com leitura recente e sol: mostra o instante; senão, o resumo do dia
    if ($dia === $hoje && $ultimo && time() - strtotime($ultimo['momento']) <= 45 * 60) {
        $agora = SaudeStrings::instante($ultimo['pv'], $uso);
        if (array_filter($agora, fn ($x) => $x['estado'] !== 'sem_sol')) {
            $modo = 'agora';
        }
    }
}
$estados = [];
foreach ($uso as $sn) {
    $estados[$sn] = $modo === 'agora' ? $agora[$sn]['estado'] : ($diag['strings'][$sn]['estado'] ?? 'sem_dados');
}
$porMppt = [];
foreach ($uso as $sn) {
    $porMppt[SaudeStrings::mpptDaString($sn)][] = $sn;
}
// Placas por string de cada entrada, pela tensão de trabalho (strings de tamanhos diferentes por projeto)
$tensoes = array_map(fn ($x) => $x['tensao'], $diag['mppt'] ?? []);
if (!$tensoes && $ultimo) {
    $tensoes = array_map(fn ($x) => $x[0], $ultimo['pv']['m'] ?? []);
}
$tensoes = array_intersect_key($tensoes, $porMppt);
$totalPlacas = $inv && $inv['potencia_pico_kwp'] ? (int) round($inv['potencia_pico_kwp'] * 1000 / SaudeStrings::MODULO_WP) : null;
$modulosMppt = $inv ? SaudeStrings::modulosPorMppt($tensoes, array_map('count', $porMppt), $totalPlacas,
                                                    $inv['modulos_por_string'] ? (int) $inv['modulos_por_string'] : null) : [];
$tamanhos = array_values(array_unique($modulosMppt));
sort($tamanhos);
$isoDia = array_values(array_filter(array_map(fn ($p) => $p['isolamento'] !== null ? (float) $p['isolamento'] : null, $pontos), fn ($x) => $x !== null));
$problemas = array_filter($estados, fn ($e) => in_array($e, ['aberta', 'fraca'], true));

painel_inicio('Placas e strings', 'strings');
?>
<div class="cabecalho">
  <div>
    <h1>Placas e strings</h1>
    <p>Cada fileira é uma string (série de placas). O inversor mede a corrente de cada string, não de cada placa:
      a cor mostra a string a verificar, e o eletricista localiza a placa ou o conector no local.</p>
  </div>
  <form method="get" class="visoes" style="margin:0">
    <?= selecao('inv', 'Inversor', array_map(fn ($v) => $v['usina'] . ' · ' . $v['numero_serie'], $inversores), $invId) ?>
    <?= campo('dia', 'Dia', $dia, 'date', 'max="' . $hoje . '"') ?>
    <button class="botao botao-claro botao-p">Mostrar</button>
  </form>
</div>

<?php if (!$pronto): ?>
  <p class="aviso aviso-erro">O banco ainda não tem as colunas das strings. Elas são criadas no próximo deploy.</p>
<?php elseif (!$inv): ?>
  <div class="bloco"><p class="vazio">Nenhum inversor cadastrado ainda.</p></div>
<?php elseif (!$uso): ?>
  <div class="bloco"><p class="vazio">Ainda não há leituras das strings deste inversor. A coleta delas começou com esta versão do sistema;
    a primeira imagem aparece na próxima coleta com sol (até 15 minutos).</p></div>
<?php else: ?>

<div class="indicadores">
  <div class="indicador indicador-alerta<?= $problemas ? ' ativo' : '' ?>">
    <div class="rotulo">Strings com problema</div>
    <div class="valor"><?= count($problemas) ?> <small>de <?= count($uso) ?></small></div>
    <div class="nota"><?= $modo === 'agora' ? 'Agora (' . substr($ultimo['momento'], 11, 5) . ')' : 'No dia ' . data_br($dia) ?></div>
  </div>
  <div class="indicador">
    <div class="rotulo">Placas por string</div>
    <div class="valor"><?= $tamanhos ? implode(' e ', $tamanhos) : '–' ?></div>
    <div class="nota"><?= $inv['modulos_por_string'] ? 'Pela maior string cadastrada e a tensão de cada entrada'
        : ($totalPlacas ? "Estimado pela tensão de cada entrada e o total de $totalPlacas placas" : 'Estimado pela tensão de cada entrada') ?></div>
  </div>
  <div class="indicador">
    <div class="rotulo">Isolamento CC</div>
    <div class="valor"><?= $isoDia ? num(min($isoDia), 0) : '–' ?></div>
    <div class="nota">Menor valor do dia informado pelo inversor (pvIso). Queda ao longo das semanas indica fuga para a terra.</div>
  </div>
  <div class="indicador">
    <div class="rotulo">Avisos de string do inversor</div>
    <div class="valor"><?= !empty($ultimo['pv']['av']) ? count($ultimo['pv']['av']) : 0 ?></div>
    <div class="nota"><?= !empty($ultimo['pv']['av']) ? e(implode(', ', array_map(fn ($k, $v) => "$k $v", array_keys($ultimo['pv']['av']), $ultimo['pv']['av']))) : 'Nenhum na última leitura' ?></div>
  </div>
</div>

<h2><?= $modo === 'agora' ? 'Agora, às ' . substr($ultimo['momento'], 11, 5) : 'Resumo de ' . data_br($dia) . ' (10h às 14h30)' ?></h2>
<div class="bloco">
  <div class="arranjo">
  <?php foreach ($porMppt as $m => $lista):
      $mi = $modo === 'agora' ? ($ultimo['pv']['m'][(string) $m] ?? null) : null;
      $md = $diag['mppt'][$m] ?? null; ?>
    <div class="mppt<?= $md && $md['baixa'] ? ' mppt-baixa' : '' ?>">
      <div class="mppt-titulo">PV<?= $m ?> <small>(MPPT <?= $m ?>)</small>
        <span><?= $mi ? num($mi[0], 0) . ' V · ' . num($mi[1], 1) . ' A' : ($md ? num($md['tensao'], 0) . ' V' : '') ?></span></div>
      <?php foreach ($lista as $sn):
          $e = $estados[$sn];
          $ia = $agora[$sn]['corrente'] ?? null;
          $rel = $modo === 'agora' ? ($agora[$sn]['relacao'] ?? null) : ($diag['strings'][$sn]['relacao'] ?? null); ?>
        <div class="fileira estado-<?= $e ?>" title="<?= e($rotulo[$e][1]) ?>">
          <div class="fileira-rotulo">String <?= $sn ?></div>
          <div class="placas" aria-label="String <?= $sn ?>: <?= e($rotulo[$e][0]) ?>">
            <?php for ($k = 0; $k < ($modulosMppt[$m] ?? 12); $k++): ?><span class="placa"></span><?php endfor; ?>
          </div>
          <div class="fileira-valor"><?= $modo === 'agora' && $ia !== null ? num($ia, 1) . ' A' : '' ?>
            <?= $rel !== null ? '<small>' . num($rel * 100, 0) . '%</small>' : '' ?><br><span class="fileira-estado"><?= e($rotulo[$e][0]) ?></span></div>
        </div>
      <?php endforeach; ?>
      <?php if ($md && $md['baixa']): ?><p class="nota nota-erro">A tensão desta entrada caiu <?= num((1 - $md['queda']) * 100, 0) ?>% em relação aos últimos dias
        (comparada com as outras entradas): pode haver placa em curto ou com diodo de bypass atuando nesta série.</p><?php endif; ?>
    </div>
  <?php endforeach; ?>
  </div>
  <ul class="legenda-placas">
    <?php foreach (['ok', 'atencao', 'fraca', 'aberta', 'sem_sol'] as $k): ?>
      <li class="estado-<?= $k ?>"><span class="placa"></span><?= e($rotulo[$k][0]) ?></li>
    <?php endforeach; ?>
  </ul>
  <p class="nota">% = corrente da string comparada com a mediana das strings do inversor no mesmo instante. Strings da mesma entrada (PV) ficam em paralelo,
    com a mesma tensão. A divisão das strings por entrada segue o padrão da linha MAX (strings 1 e 2 na PV1, 3 e 4 na PV2…); confirme no quadro.
    O número de placas desenhadas é estimado pela tensão de cada entrada.
    <?= $base ? 'A tensão de cada entrada é comparada com o histórico dela nos últimos 14 dias.'
        : 'A comparação da tensão de cada entrada com o próprio histórico começa quando houver 3 dias de dados.' ?></p>
</div>

<h2>Strings no dia</h2>
<div class="bloco rolagem">
  <table>
    <thead><tr><th>String</th><th>Entrada</th><th class="n">Corrente agora</th><th class="n">Relação no dia</th><th class="n">Sem corrente com sol</th><th>Situação do dia</th></tr></thead>
    <tbody>
    <?php foreach ($uso as $sn): $x = $diag['strings'][$sn]; ?>
      <tr>
        <td>String <?= $sn ?></td>
        <td>PV<?= SaudeStrings::mpptDaString($sn) ?></td>
        <td class="n"><?= $agora && $dia === $hoje ? num($agora[$sn]['corrente'], 1) . ' A' : '–' ?></td>
        <td class="n<?= $x['relacao'] !== null && $x['relacao'] < SaudeStrings::FRACA ? ' fora' : '' ?>"><?= $x['relacao'] !== null ? num($x['relacao'] * 100, 0) . '%' : '–' ?></td>
        <td class="n<?= $x['min_aberta'] >= SaudeStrings::ABERTA_MIN ? ' fora' : '' ?>"><?= $x['min_aberta'] ? $x['min_aberta'] . ' min' : '–' ?></td>
        <td><span class="etiqueta etiqueta-placa estado-<?= $x['estado'] ?>"><?= e($rotulo[$x['estado']][0]) ?></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<h2>Corrente de cada string ao longo do dia</h2>
<div class="bloco">
  <div class="grafico"><canvas id="grafico-strings" role="img" aria-label="Corrente de cada string ao longo do dia; uma string que se afasta das outras aparece separada."></canvas></div>
  <p class="nota">Num dia normal as linhas andam juntas. Uma linha que cai sozinha é a string a verificar; quando todas caem juntas é nuvem, a rede ou o inversor.</p>
</div>

<h2>Cadastro</h2>
<div class="bloco">
  <form method="post" class="visoes" style="margin:0">
    <?= csrf_campo() ?>
    <?= campo('modulos_por_string', 'Placas na maior string', $inv['modulos_por_string'] ?? '', 'number', 'min="1" max="40"') ?>
    <button class="botao botao-claro botao-p">Gravar</button>
  </form>
  <p class="nota">Usado só para o desenho. As strings menores são calculadas pela tensão de cada entrada. Deixe em branco para estimar.</p>
</div>

<?php
$serie = [];
foreach ($pontos as $p) {
    if (!$p['pv']) {
        continue;
    }
    $linha = [substr($p['momento'], 11, 5)];
    foreach ($uso as $sn) {
        $linha[] = $p['pv']['s'][(string) $sn][1] ?? 0;
    }
    $serie[] = $linha;
}
?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<script>
(function () {
  if (!window.Chart) { return; }
  var L = <?= json_encode($serie) ?>, uso = <?= json_encode($uso) ?>;
  var cores = ['#0f2a44', '#f48c06', '#1e8f5e', '#7b4bb7', '#c2185b', '#00838f', '#6d4c41', '#5c6bc0', '#9e9d24', '#e64a19', '#455a64', '#ad1457', '#2e7d32', '#283593', '#ef6c00', '#00695c'];
  Chart.defaults.font.family = 'Figtree, "Segoe UI", sans-serif';
  Chart.defaults.color = '#4a5b6b';
  new Chart(document.getElementById('grafico-strings'), {
    type: 'line',
    data: { labels: L.map(function (x) { return x[0]; }), datasets: uso.map(function (s, k) {
      return { label: 'String ' + s, data: L.map(function (x) { return x[k + 1]; }), borderColor: cores[k % cores.length],
               borderWidth: 1.6, pointRadius: 0, tension: 0.2 };
    }) },
    options: {
      maintainAspectRatio: false,
      interaction: { mode: 'index', intersect: false },
      plugins: { legend: { position: 'top', align: 'start', labels: { boxWidth: 12, boxHeight: 12 } } },
      scales: { x: { grid: { display: false }, ticks: { maxTicksLimit: 14 } },
                y: { beginAtZero: true, title: { display: true, text: 'A' } } }
    }
  });
})();
</script>
<?php endif; ?>
<?php painel_fim();
