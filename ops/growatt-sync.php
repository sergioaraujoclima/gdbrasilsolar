<?php
/**
 * Sincronização com a Growatt.
 *
 *   ?acao=usinas     cadastra/atualiza as usinas e abre a carga histórica
 *   ?acao=historico  processa um trecho da carga histórica (chamar até concluir)
 *   ?acao=recentes   busca o que falta desde o último dia gravado (sincronizador de inversores)
 *   ?acao=resumo     só mostra a situação
 *   ?acao=mensal     geração por mês de cada usina (análise de desempenho)
 *   ?acao=conferir   confere os meses contra o total da Growatt e busca de novo os dias que faltam
 *   ?acao=monitor    alarmes e telemetria dos inversores (monitoramento de segurança)
 *   ?acao=inversores atualiza a lista de inversores agora
 *   ?acao=diagnostico quais rotas de alarme/telemetria a API aceita (só nomes de campos)
 *   ?acao=agendado   geração + monitoramento + alertas (chamado a cada 15 min)
 *   ?acao=alerta-teste envia uma mensagem de teste por todos os canais configurados
 */
require __DIR__ . '/../config/conexao.php';
require __DIR__ . '/../app/Growatt.php';
require __DIR__ . '/../app/SincronizadorGrowatt.php';
require __DIR__ . '/../sincronizador-inversores/SincronizadorInversores.php';

/**
 * Mostra quais rotas de monitoramento a API aceita para cada inversor e o
 * formato da resposta (só nomes de campos e códigos de erro, sem valores,
 * porque o log do GitHub Actions deste repositório é público).
 */
function diagnostico_monitor(array $cfg): array
{
    $api = new Growatt($cfg['growatt_url'] ?? '', $cfg['growatt_token'] ?? '');
    $saida = [];
    $hoje = (new DateTime('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
    foreach (db()->query("SELECT id, id_externo FROM usinas WHERE fabricante = 'growatt' AND ativo = 1")->fetchAll() as $u) {
        $r = $api->get('device/list', ['plant_id' => $u['id_externo'], 'page' => 1, 'perpage' => 100]);
        $devs = $r['json']['data']['devices'] ?? [];
        $usina = ['usina' => (int) $u['id'], 'device_list' => ['erro' => $r['json']['error_code'] ?? '?',
                  'qtd' => count($devs), 'campos' => array_keys($devs[0] ?? []),
                  'tipos' => array_values(array_unique(array_map(fn ($d) => $d['type'] ?? '?', $devs)))]];
        usleep(1500000);
        $m = $api->get('plant/energy', ['plant_id' => $u['id_externo'], 'start_date' => substr($hoje, 0, 4) . '-01-01',
                                        'end_date' => substr($hoje, 0, 4) . '-12-31', 'time_unit' => 'month', 'page' => 1, 'perpage' => 100]);
        $usina['energia_mensal'] = ['http' => $m['http'], 'erro' => $m['json']['error_code'] ?? '?',
                                    'qtd' => count($m['json']['data']['energys'] ?? []),
                                    'campos_item' => array_keys($m['json']['data']['energys'][0] ?? [])];
        foreach (array_slice($devs, 0, 2) as $n => $d) {
            $sn = (string) ($d['device_sn'] ?? '');
            foreach (Growatt::ROTAS as $tipo => $rota) {
                usleep(1500000);
                $x = $api->get($rota, ['device_sn' => $sn, 'page' => 1, 'perpage' => 5, 'date' => $hoje,
                                       'start_date' => $hoje, 'end_date' => $hoje]);
                $dt = $x['json']['data'] ?? null;
                $lista = is_array($dt) ? ($dt['datas'] ?? $dt['alarms'] ?? null) : null;
                $usina["inversor_$n"][$rota] = [
                    'http' => $x['http'], 'erro' => $x['json']['error_code'] ?? '?',
                    'msg' => mb_substr((string) ($x['json']['error_msg'] ?? ''), 0, 60),
                    'campos' => is_array($dt) ? array_keys($dt) : null,
                    'tem_ponto' => $tipo === 'tempo_real' && is_array($dt) ? Growatt::pontoTempoReal($dt) !== null : null,
                    'qtd' => is_array($lista) ? count($lista) : null,
                    'campos_item' => $tipo === 'alarmes' && is_array($lista) && $lista ? array_keys($lista[0]) : null,
                ];
            }
        }
        $saida[] = $usina;
    }
    return ['diagnostico' => $saida];
}

exigir_token();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
set_time_limit(90);

try {
    $s = new SincronizadorGrowatt(db(), require __DIR__ . '/../config/config.php');
    $r = match ($_GET['acao'] ?? 'resumo') {
        'usinas'    => $s->sincronizarUsinas(),
        'historico' => $s->processarHistorico(),
        'mensal'    => ['meses' => db()->query(
            "SELECT usina_id, DATE_FORMAT(data, '%Y-%m') AS mes, ROUND(SUM(energia_kwh)) AS kwh,
                    SUM(energia_kwh > 0) AS dias_gerando, COUNT(*) AS dias, ROUND(MAX(energia_kwh)) AS max_dia
             FROM geracao_diaria GROUP BY usina_id, DATE_FORMAT(data, '%Y-%m') ORDER BY usina_id, mes"
        )->fetchAll(PDO::FETCH_NUM), 'usinas' => db()->query(
            'SELECT id, potencia_pico_kwp, data_instalacao, energia_total_kwh FROM usinas ORDER BY id'
        )->fetchAll(PDO::FETCH_NUM)],
        'conferir'    => $s->conferirMeses(),
        'monitor'     => (new MonitorInversores(db(), require __DIR__ . '/../config/config.php'))->executar(),
        'inversores'  => ['inversores' => (new MonitorInversores(db(), require __DIR__ . '/../config/config.php'))->atualizarInversores(true)],
        'diagnostico' => diagnostico_monitor(require __DIR__ . '/../config/config.php'),
        // chamada agendada (a cada 15 min pelo GitHub Actions): geração + monitoramento + alertas
        'agendado'    => (new SincronizadorInversores(db(), require __DIR__ . '/../config/config.php'))->executar('agendado')
                         ?? ['mensagem' => 'Já havia uma sincronização em andamento.'],
        'alerta-teste' => ['envio' => (new Notificador(require __DIR__ . '/../config/config.php'))->enviar(
            '[GD Brasil Solar] Teste de alerta',
            "Este é um teste dos alertas do monitoramento das usinas.\nSe chegou, os avisos de parada de geração e falhas graves vão chegar por aqui.\n\nPainel: https://www.gdbrasilsolar.com.br/painel/monitoramento.php"
        )],
        'recentes'  => (new SincronizadorInversores(db(), require __DIR__ . '/../config/config.php'))->executar($_GET['origem'] ?? 'manual')
                        ?? ['mensagem' => 'Já havia uma sincronização em andamento.'],
        default     => $s->resumo(),
    };
    echo json_encode(['ok' => true] + $r, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'erro' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
