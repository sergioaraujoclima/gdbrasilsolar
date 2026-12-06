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
// Usinas lado a lado no mesmo dia: potência e maior tensão de fase de cada inversor, em intervalos de 5 min.
// Se a tensão sobe ou a geração cai nas duas ao mesmo tempo, é a rede; se só em uma, é algo local.
$comparacao = [];
if (count($ids) > 1) {
    $marc = implode(',', array_fill(0, count($ids), '?'));
    $s = db()->prepare(
        "SELECT inversor_id, momento, potencia_w, GREATEST(COALESCE(tensao_1, 0), COALESCE(tensao_2, 0), COALESCE(tensao_3, 0)) AS v_max
         FROM inversor_leituras WHERE inversor_id IN ($marc) AND momento >= ? AND momento < ? + INTERVAL 1 DAY ORDER BY momento"
    );
    $s->execute([...$ids, $dia, $dia]);
    foreach ($s as $l) {
        $t = strtotime($l['momento']);
        $h = date('H:i', $t - $t % 300);
        $comparacao[$h][(int) $l['inversor_id']] = [
            $l['potencia_w'] !== null ? round($l['potencia_w'] / 1000, 2) : null,
            (float) $l['v_max'] > 50 ? round((float) $l['v_max'], 1) : null,
        ];
    }
    ksort($comparacao);
    $comInv = array_values(array_filter($ids, fn ($i) => array_filter($comparacao, fn ($p) => isset($p[$i]))));
    if (count($comInv) < 2) {
        $comparacao = [];
    }
}

$rotuloCategoria = ['rede' => 'Rede da distribuidora', 'cc' => 'Painéis / aterramento', 'interno' => 'Interno do inversor', 'outro' => 'A investigar'];
$indDia = MonitorInversores::indicadoresTensao($leituras);

// Alertas enviados por e-mail/WhatsApp
$alertas = [];
if ($ids) {
    try {
        $marc = implode(',', array_fill(0, count($ids), '?'));
        $s = db()->prepare("SELECT * FROM alertas WHERE inversor_id IN ($marc) AND aberto_em >= ? ORDER BY aberto_em DESC LIMIT 100");
        $s->execute([...$ids, $desde]);
        $alertas = $s->fetchAll();
    } catch (PDOException $e) {
    }
}

// Resumo diário por inversor: geração, tempo parado em pleno sol e indicadores de tensão
$diario = [];
if ($ids) {
    $marc = implode(',', array_fill(0, count($ids), '?'));
    $s = db()->prepare(
        "SELECT inversor_id, momento, potencia_w, tensao_1, tensao_2, tensao_3, frequencia, energia_dia_kwh
         FROM inversor_leituras WHERE inversor_id IN ($marc) AND momento >= ? ORDER BY inversor_id, momento"
    );
    $s->execute([...$ids, $desde]);
    $grupos = [];
    foreach ($s as $l) {
        $grupos[$l['inversor_id'] . '|' . substr($l['momento'], 0, 10)][] = $l;
    }
    $quedasPorDia = [];
    foreach ($eventos as $ev) {
        if ($ev['codigo'] === 'QUEDA') {
            $k = $ev['inversor_id'] . '|' . substr($ev['inicio'], 0, 10);
            $quedasPorDia[$k] = ($quedasPorDia[$k] ?? 0) + 1;
        }
    }
    foreach ($grupos as $k => $ls) {
        [$invId, $d] = explode('|', $k);
        $pico = max(array_map(fn ($l) => (float) $l['potencia_w'], $ls));
        $parado = 0;
        foreach ($ls as $l) {
            $h = substr($l['momento'], 11, 5);
            if ($pico >= 1000 && $h >= '08:00' && $h <= '16:30' && (float) $l['potencia_w'] < 0.05 * $pico) {
                $parado += 5;
            }
        }
        $energias = array_filter(array_map(fn ($l) => $l['energia_dia_kwh'], $ls), fn ($x) => $x !== null);
        $diario[] = ['inversor_id' => (int) $invId, 'dia' => $d, 'energia' => $energias ? max($energias) : null,
                     'pico_kw' => $pico / 1000, 'min_parado' => $parado, 'quedas' => $quedasPorDia[$k] ?? 0]
                  + MonitorInversores::indicadoresTensao($ls);
    }
    usort($diario, fn ($a, $b) => [$b['dia'], $a['inversor_id']] <=> [$a['dia'], $b['inversor_id']]);
}

// Para cada queda: outra usina caiu no mesmo horário (±10 min)? Se sim, o problema é da rede
// da região; se só esta caiu, aponta para algo local (partida da bomba, quadro, inversor).
$quedasTodas = [];
try {
    $params = [$desde];
    $s = db()->prepare(
        "SELECT e.inversor_id, e.inicio, u.nome AS usina FROM inversor_eventos e
         JOIN inversores v ON v.id = e.inversor_id JOIN usinas u ON u.id = v.usina_id
         WHERE e.codigo = 'QUEDA' AND e.inicio >= ?" . filtro_empresa('u', $params)
    );
    $s->execute($params);
    $quedasTodas = $s->fetchAll();
} catch (PDOException $e) {
}
$caiuJunto = function (array $ev) use ($quedasTodas): array {
    $t = strtotime($ev['inicio']);
    $outras = [];
    foreach ($quedasTodas as $q) {
        if ((int) $q['inversor_id'] !== (int) $ev['inversor_id'] && abs(strtotime($q['inicio']) - $t) <= 600) {
            $outras[$q['usina']] = true;
        }
    }
    return array_keys($outras);
};
$multiInversor = count(array_unique(array_column($quedasTodas, 'inversor_id'))) > 1 || count($ids) > 1;

// Exportação para planilha (eletricista, Neoenergia)
if (in_array($_GET['csv'] ?? '', ['eventos', 'diario'], true)) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="monitoramento-' . $_GET['csv'] . '-' . $hoje . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $br = fn ($v, $c = 1) => $v === null ? '' : number_format((float) $v, $c, ',', '');
    if ($_GET['csv'] === 'eventos') {
        fputcsv($out, ['Início', 'Fim', 'Usina', 'Inversor', 'Origem', 'Código', 'Descrição', 'Causa provável',
                       'Tensão mín (V)', 'Tensão máx (V)', 'Freq mín (Hz)', 'Freq máx (Hz)', 'Desequilíbrio máx (%)', 'Outras usinas que caíram junto'], ';');
        foreach ($eventos as $ev) {
            $det = json_decode((string) $ev['detalhes'], true) ?: [];
            $v = $porId[$ev['inversor_id']] ?? [];
            fputcsv($out, [$ev['inicio'], $ev['fim'], $v['usina'] ?? '', $v['numero_serie'] ?? '', $ev['origem'], $ev['codigo'],
                $ev['descricao'], $rotuloCategoria[$ev['categoria'] === 'outro' && $ev['codigo'] === 'QUEDA' && $caiuJunto($ev) ? 'rede' : $ev['categoria']] ?? $ev['categoria'],
                $br($det['tensao_min'] ?? null), $br($det['tensao_max'] ?? null), $br($det['freq_min'] ?? null, 2), $br($det['freq_max'] ?? null, 2),
                $br($det['desequilibrio_max'] ?? null), $ev['codigo'] === 'QUEDA' ? implode(', ', $caiuJunto($ev)) : ''], ';');
        }
    } else {
        fputcsv($out, ['Dia', 'Usina', 'Inversor', 'Geração (kWh)', 'Pico (kW)', 'Parado em pleno sol (min)', 'Quedas',
                       'Tensão mín (V)', 'Tensão máx (V)', 'DRP (%)', 'DRC (%)', 'Desequilíbrio máx (%)', 'Leituras'], ';');
        foreach ($diario as $r) {
            $v = $porId[$r['inversor_id']] ?? [];
            fputcsv($out, [$r['dia'], $v['usina'] ?? '', $v['numero_serie'] ?? '', $br($r['energia']), $br($r['pico_kw']), $r['min_parado'],
                $r['quedas'], $br($r['v_min']), $br($r['v_max']), $br($r['drp'], 2), $br($r['drc'], 2), $br($r['deseq_max']), $r['leituras']], ';');
        }
    }
    exit;
}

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
    <div class="nota"><?= $indDia['leituras'] ? 'Fora da faixa adequada: ' . num($indDia['drp'] + $indDia['drc'], 1) . '% do tempo'
        . " ({$faixa['adequada'][0]}–{$faixa['adequada'][1]} V)" : 'Sem leituras' ?></div>
  </div>
</div>

<h2>Alertas enviados</h2>
<div class="bloco rolagem">
<?php if (!$alertas): ?>
  <p class="vazio">Nenhum alerta grave nos últimos <?= $periodo ?> dias. Os alertas vão por e-mail (e WhatsApp, se configurado) quando a geração para em horário de sol,
    o inversor fica sem mandar dados, entra em falha por 15 min ou mais, falta uma fase, ou a tensão/frequência chega ao limite de desligamento.</p>
<?php else: ?>
  <table>
    <thead><tr><th>Quando</th><th>Alerta</th><th>Situação</th><th>Envio</th></tr></thead>
    <tbody>
    <?php foreach ($alertas as $a): ?>
      <tr>
        <td><?= date('d/m/Y H:i', strtotime($a['aberto_em'])) ?></td>
        <td><?= e($a['titulo']) ?></td>
        <td><?= $a['resolvido_em'] ? (in_array($a['tipo'], ['PARADA', 'SEM_DADOS'], true) ? 'Normalizado às ' . date('H:i', strtotime($a['resolvido_em'])) : 'Avisado') : '<span class="etiqueta etiqueta-bloqueado">Em aberto</span>' ?></td>
        <td><small><?= e($a['envio']) ?></small></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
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
      Abaixo de <?= $faixa['precaria'][0] ?> V ou acima de <?= $faixa['precaria'][1] ?> V a tensão é crítica.
      <?php $li = MonitorInversores::LIMITES_INVERSOR[$nominal]; ?>
      O inversor desliga por norma (ABNT NBR 16149) abaixo de <?= $li[0] ?> V (em até 0,4 s) e acima de <?= $li[1] ?> V (em até 0,2 s).
      Entre <?= $faixa['precaria'][1] ?> e <?= $li[1] ?> V a tensão já é crítica, mas o inversor continua ligado.</p>
  <?php endif; ?>
</div>

<?php if ($comparacao): ?>
<h2>Usinas lado a lado em <?= data_br($dia) ?></h2>
<div class="bloco">
  <div class="grafico"><canvas id="grafico-comparacao" role="img" aria-label="Potência e maior tensão de fase de cada usina ao longo do dia, no mesmo gráfico."></canvas></div>
  <p class="nota">Linha cheia: potência (kW). Linha tracejada: maior tensão entre as fases (V), medida pelo inversor.
    Se a tensão sobe ou a geração cai nas usinas ao mesmo tempo, o problema é da rede da Neoenergia; se acontece só em uma, aponta para algo local
    (partida da bomba, banco de capacitor, quadro). A tensão medida pelo inversor sobe um pouco quando ele injeta mais.</p>
</div>
<?php endif; ?>

<h2>Resumo por dia</h2>
<div class="bloco rolagem">
<?php if (!$diario): ?>
  <p class="vazio">Sem telemetria no período.</p>
<?php else: ?>
  <table>
    <thead><tr><th>Dia</th><th>Usina</th><th class="n">Geração (kWh)</th><th class="n">Pico (kW)</th><th class="n">Parado em pleno sol</th>
      <th class="n">Quedas</th><th class="n">Tensão (V)</th><th class="n">DRP</th><th class="n">DRC</th><th class="n">Desequilíbrio máx.</th></tr></thead>
    <tbody>
    <?php foreach ($diario as $r): $v = $porId[$r['inversor_id']] ?? null; ?>
      <tr>
        <td><a href="<?= e($url(['dia' => $r['dia'], 'inv' => $r['inversor_id']])) ?>"><?= data_br($r['dia']) ?></a></td>
        <td><?= $v ? e($v['usina']) : '–' ?></td>
        <td class="n"><?= num($r['energia'], 1) ?></td>
        <td class="n"><?= num($r['pico_kw'], 1) ?></td>
        <td class="n"><?= $r['min_parado'] ? $r['min_parado'] . ' min' : '–' ?></td>
        <td class="n"><?= $r['quedas'] ?: '–' ?></td>
        <td class="n"><?= $r['v_min'] !== null ? num($r['v_min']) . '–' . num($r['v_max']) : '–' ?></td>
        <td class="n<?= ($r['drp'] ?? 0) > 3 ? ' fora' : '' ?>"><?= $r['drp'] !== null ? num($r['drp'], 1) . '%' : '–' ?></td>
        <td class="n<?= ($r['drc'] ?? 0) > 0.5 ? ' fora' : '' ?>"><?= $r['drc'] !== null ? num($r['drc'], 1) . '%' : '–' ?></td>
        <td class="n<?= ($r['deseq_max'] ?? 0) > MonitorInversores::LIMITE_DESEQUILIBRIO ? ' fora' : '' ?>"><?= $r['deseq_max'] !== null ? num($r['deseq_max'], 1) . '%' : '–' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="nota">DRP e DRC: % das leituras com tensão na faixa precária e crítica do PRODIST (referências da ANEEL: 3% e 0,5%). É uma estimativa com as leituras de 5 minutos do inversor, útil para pedir à Neoenergia a medição oficial.
    <a href="<?= e($url(['csv' => 'diario'])) ?>">Baixar planilha (CSV)</a></p>
<?php endif; ?>
</div>

<h2>Eventos dos últimos <?= $periodo ?> dias</h2>
<div class="bloco rolagem">
<?php if (!$eventos): ?>
  <p class="vazio">Nenhum evento no período.</p>
<?php else: ?>
  <table>
    <thead><tr><th>Início</th><th>Duração</th><th>Equipamento</th><th>Origem</th><th>Ocorrência</th><th>Causa provável</th><th class="n">Tensão na hora (V)</th><?php if ($multiInversor): ?><th>Outra usina caiu junto?</th><?php endif; ?></tr></thead>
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
        <?php $cat = $ev['categoria'];
              if ($cat === 'outro' && $ev['codigo'] === 'QUEDA' && $caiuJunto($ev)) { $cat = 'rede'; } // outra usina caiu junto: rede da região ?>
        <td><span class="etiqueta etiqueta-cat-<?= e($cat) ?>"><?= e($rotuloCategoria[$cat] ?? $cat) ?></span></td>
        <td class="n"><?= isset($det['tensao_min']) && $det['tensao_min'] !== null ? num($det['tensao_min']) . '–' . num($det['tensao_max']) : '–' ?></td>
        <?php if ($multiInversor): ?><td><?php if ($ev['codigo'] === 'QUEDA'): $j = $caiuJunto($ev); ?><?= $j ? 'Sim: ' . e(implode(', ', $j)) : 'Não, só esta' ?><?php endif; ?></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="nota"><a href="<?= e($url(['csv' => 'eventos'])) ?>">Baixar eventos (CSV)</a>.
    Quando outra usina cai no mesmo horário, o problema é da rede da região; quando só esta cai, aponta para algo local (partida da bomba, quadro, inversor).</p>
  <p class="nota">Causa provável pelo padrão de códigos da Growatt: 2xx painéis/isolamento, 3xx rede, 4xx interno do inversor. "Rede da distribuidora" também aparece quando a tensão ou a frequência estavam fora da faixa na hora da queda.
    "A investigar": queda sem alteração de tensão registrada — confira o log do inversor e o horário de partida da bomba.</p>
<?php endif; ?>
</div>

<?php if ($leituras || $comparacao): ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
<?php endif; ?>
<?php if ($comparacao): ?>
<script>
(function () {
  if (!window.Chart) { return; }
  var P = <?= json_encode($comparacao) ?>;
  var inv = <?= json_encode(array_map(fn ($i) => ['id' => $i, 'nome' => $porId[$i]['usina'],
      'cor' => CORES_USINAS[array_search($i, $ids, true) % count(CORES_USINAS)]], $comInv)) ?>;
  var horas = Object.keys(P);
  var nf = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 1 });
  var ds = [];
  inv.forEach(function (v) {
    var serie = function (k) { return horas.map(function (h) { return P[h][v.id] ? P[h][v.id][k] : null; }); };
    ds.push({ label: v.nome + ' (kW)', data: serie(0), yAxisID: 'kw', borderColor: v.cor, borderWidth: 2, pointRadius: 0, tension: 0.2, spanGaps: true });
    ds.push({ label: v.nome + ' (V)', data: serie(1), yAxisID: 'v', borderColor: v.cor, borderWidth: 1.5, borderDash: [5, 4], pointRadius: 0, tension: 0.2, spanGaps: true });
  });
  ds.push({ label: 'Inversor desliga: 418 V', data: horas.map(function () { return 418; }), yAxisID: 'v',
            borderColor: '#c62828', borderWidth: 1, borderDash: [2, 3], pointRadius: 0 });
  Chart.defaults.font.family = 'Figtree, "Segoe UI", sans-serif';
  Chart.defaults.color = '#4a5b6b';
  new Chart(document.getElementById('grafico-comparacao'), {
    type: 'line',
    data: { labels: horas, datasets: ds },
    options: {
      maintainAspectRatio: false,
      interaction: { mode: 'index', intersect: false },
      plugins: {
        legend: { position: 'top', align: 'start', labels: { boxWidth: 14, boxHeight: 14 } },
        tooltip: { callbacks: { label: function (c) { return c.dataset.label + ': ' + nf.format(c.parsed.y); } } }
      },
      scales: {
        x: { grid: { display: false }, ticks: { maxTicksLimit: 14 } },
        kw: { position: 'left', beginAtZero: true, title: { display: true, text: 'kW' } },
        v: { position: 'right', grid: { display: false }, title: { display: true, text: 'V' }, suggestedMin: 340, suggestedMax: 425 }
      }
    }
  });
})();
</script>
<?php endif; ?>
<?php if ($leituras): ?>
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
  var critica = <?= json_encode($faixa['precaria']) ?>;
  var inversor = <?= json_encode(MonitorInversores::LIMITES_INVERSOR[$nominal]) ?>;
  var limite = function (rotulo, valor, cor) {
    return { label: rotulo, data: horas.map(function () { return valor; }), yAxisID: 'v', borderColor: cor,
             borderWidth: 1, borderDash: [6, 4], pointRadius: 0 };
  };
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
      limite('ANEEL: crítica acima de ' + critica[1] + ' V', critica[1], '#f48c06'),
      limite('Inversor desliga: ' + inversor[1] + ' V', inversor[1], '#c62828'),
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
             suggestedMin: faixa[0] - 15, suggestedMax: inversor[1] + 5 }
      }
    }
  });
})();
</script>
<?php endif; ?>
<?php endif; ?>
<?php painel_fim();
