<?php
require_once __DIR__ . '/SaudeStrings.php';
/**
 * Monitoramento de segurança dos inversores.
 *
 * A cada execução do sincronizador de inversores:
 *   1. atualiza a lista de inversores de cada usina (no máximo 1x por dia);
 *   2. baixa o log de alarmes do fabricante;
 *   3. baixa a telemetria do dia (potência, tensão e frequência da rede);
 *   4. analisa a telemetria e registra eventos que o log do fabricante
 *      nem sempre mostra: quedas bruscas de geração em pleno sol e tensão
 *      da rede fora da faixa da ANEEL (PRODIST, Módulo 8).
 *
 * Horários são guardados em hora local (America/Sao_Paulo), como a Growatt envia.
 */
require_once __DIR__ . '/Growatt.php';

class MonitorInversores
{
    private const FUSO = 'America/Sao_Paulo';

    /**
     * Faixas de tensão de leitura (PRODIST, Módulo 8). A chave é a tensão
     * nominal do que o inversor mede: 380 (entre fases de 380/220 V), 220
     * (fase-neutro de 380/220 V, ou entre fases de 220/127 V) e 127.
     */
    public const FAIXAS = [
        380 => ['adequada' => [350, 399], 'precaria' => [331, 403]],
        220 => ['adequada' => [202, 231], 'precaria' => [191, 233]],
        127 => ['adequada' => [117, 133], 'precaria' => [110, 135]],
    ];

    /** Onde o inversor desliga por norma (ABNT NBR 16149): abaixo de 80% e acima de 110% da nominal. */
    public const LIMITES_INVERSOR = [380 => [304, 418], 220 => [176, 242], 127 => [102, 140]];

    /** Desequilíbrio de tensão acima disto (%) vira evento (referência do PRODIST para até 1 kV: 3%). */
    public const LIMITE_DESEQUILIBRIO = 3.0;

    /** @var array<int, Growatt> */
    private array $clientes = [];

    public function __construct(private PDO $pdo, private array $cfg)
    {
    }

    private function cliente(array $linha): Growatt
    {
        $id = (int) $linha['integracao_id'];
        if (!isset($this->clientes[$id])) {
            $token = (string) ($this->cfg[$linha['chave_credencial']] ?? '');
            $url   = ($this->cfg['growatt_url'] ?? '') ?: $linha['url_base'];
            $this->clientes[$id] = new Growatt($url, $token);
        }
        return $this->clientes[$id];
    }

    private function hoje(): string
    {
        return (new DateTime('now', new DateTimeZone(self::FUSO)))->format('Y-m-d');
    }

    /**
     * Executa o ciclo completo dentro de um tempo máximo (a hospedagem corta
     * requisições longas). Os inversores menos recentes vão primeiro; o que
     * não couber fica para o próximo ciclo.
     * Devolve ['inversores' => n, 'eventos' => n, 'leituras' => n, 'erros' => [...]].
     */
    public function executar(float $segundos = 40.0): array
    {
        $inicio = microtime(true);
        $r = ['inversores' => 0, 'eventos' => 0, 'leituras' => 0, 'erros' => []];

        try {
            $this->atualizarInversores();
        } catch (Throwable $e) {
            $r['erros'][] = 'lista de inversores: ' . $e->getMessage();
        }

        // Equipamento sem comunicação há mais de 7 dias (ex.: inversor substituído) não é consultado
        $inversores = $this->pdo->query(
            "SELECT v.*, u.integracao_id, i.url_base, i.chave_credencial
             FROM inversores v
             JOIN usinas u      ON u.id = v.usina_id
             JOIN integracoes i ON i.id = u.integracao_id
             WHERE v.ativo = 1 AND v.fabricante = 'growatt' AND u.ativo = 1 AND i.ativo = 1
               AND (v.ultima_comunicacao IS NULL OR v.ultima_comunicacao >= NOW() - INTERVAL 7 DAY)
             ORDER BY v.monitorado_em IS NOT NULL, v.monitorado_em"
        )->fetchAll();

        $s = $this->pdo->prepare(
            'SELECT MAX(momento), SUM(status IS NULL), COUNT(*) FROM inversor_leituras
             WHERE inversor_id = ? AND momento >= ? AND momento < ? + INTERVAL 1 DAY'
        );
        foreach ($inversores as $v) {
            if (microtime(true) - $inicio > $segundos) {
                break;
            }
            $r['inversores']++;
            $erros = [];
            $api   = $this->cliente($v);
            $serie = $v['numero_serie'];

            // Hoje sempre; os 3 dias anteriores só se ainda não estiverem completos
            // (cobre os períodos em que ninguém abriu o painel). Os dias refeitos
            // têm os eventos de análise recalculados.
            $dias = [];
            for ($k = 3; $k >= 1; $k--) {
                $dia = (new DateTimeImmutable($this->hoje()))->modify("-$k day")->format('Y-m-d');
                $s->execute([$v['id'], $dia, $dia]);
                [$ultima, $semStatus, $total] = $s->fetch(PDO::FETCH_NUM) ?: [null, 0, 0];
                // incompleto, ou gravado pela primeira versão (sem status e com campos trocados)
                if (!$ultima || substr($ultima, 11, 2) < '18' || ($total > 0 && (int) $semStatus === (int) $total)) {
                    $dias[] = $dia;
                }
            }
            $dias[] = $this->hoje();
            $hojeOk = false;

            foreach ($dias as $dia) {
                if (microtime(true) - $inicio > $segundos) {
                    break;
                }
                try {
                    $pontos   = $api->leiturasDoDia($serie, $dia);
                    $leituras = array_values(array_filter(array_map([self::class, 'normalizarLeitura'], $pontos)));
                    $r['leituras'] += $this->gravarLeituras((int) $v['id'], $leituras);
                    $atual = json_decode((string) $this->pdo->query('SELECT status_atual FROM inversores WHERE id = ' . (int) $v['id'])->fetchColumn(), true) ?: [];
                    $ultHist = $pontos ? self::momento(end($pontos)['time'] ?? end($pontos)['calendar'] ?? null) : null;
                    if ($pontos && (!isset($atual['time']) || ($ultHist && $ultHist >= $atual['time']))) {
                        $ult = end($pontos);
                        $this->pdo->prepare('UPDATE inversores SET status_atual = ? WHERE id = ?')->execute([json_encode([
                            'time' => $ult['time'] ?? null, 'status' => $ult['status'] ?? null,
                            'warnCode' => $ult['warnCode'] ?? null, 'faultType' => $ult['faultType'] ?? null,
                        ]), $v['id']]);
                    }
                    $r['eventos'] += $this->analisarDia((int) $v['id'], $dia);
                    $hojeOk = $hojeOk || ($dia === $this->hoje() && $pontos);
                } catch (Throwable $e) {
                    $erros[] = "telemetria $dia: " . $e->getMessage();
                }
                usleep(1000000);
                try {
                    $r['eventos'] += $this->gravarAlarmes((int) $v['id'], $api->alarmes($serie, $dia));
                } catch (Throwable $e) {
                    $erros[] = "alarmes $dia: " . $e->getMessage();
                }
                usleep(1000000);
            }

            // Tempo real só como reserva: a API limita a frequência de chamadas, então a última
            // leitura é buscada apenas quando o histórico de hoje não veio neste ciclo.
            if (!$hojeOk && microtime(true) - $inicio <= $segundos) {
                // Tempo real: última leitura do inversor. Mantém o status e a última comunicação
                // em dia mesmo quando o histórico do dia falha ou ainda não trouxe o ponto mais novo.
                try {
                    $agora = $api->ultimaLeitura($serie);
                    $l = $agora ? self::normalizarLeitura($agora) : null;
                    if ($l && substr($l['momento'], 0, 10) === $this->hoje()) {
                        $r['leituras'] += $this->gravarLeituras((int) $v['id'], [$l]);
                        $this->pdo->prepare('UPDATE inversores SET status_atual = ?, ultima_comunicacao = ? WHERE id = ?')->execute([
                            json_encode(['time' => $l['momento'], 'status' => $l['status'],
                                         'warnCode' => $l['codigo_aviso'], 'faultType' => $l['codigo_falha'], 'origem' => 'tempo_real']),
                            $l['momento'], $v['id'],
                        ]);
                    }
                } catch (Throwable $e) {
                    // não marca o inversor com erro: o histórico do dia continua sendo a fonte principal
                    $r['erros'][] = "$serie tempo real: " . $e->getMessage();
                }
            }

            $this->pdo->prepare('UPDATE inversores SET ultimo_erro = ?, monitorado_em = UTC_TIMESTAMP() WHERE id = ?')
                ->execute([$erros ? mb_substr(implode(' | ', $erros), 0, 250) : null, $v['id']]);
            foreach ($erros as $e) {
                $r['erros'][] = "$serie $e";
            }
        }
        return $r;
    }

    /** Cadastra/atualiza os inversores de cada usina Growatt (no máximo uma vez por dia). */
    public function atualizarInversores(bool $forcar = false): int
    {
        $usinas = $this->pdo->query(
            "SELECT u.id, u.id_externo, u.integracao_id, i.url_base, i.chave_credencial,
                    (SELECT MAX(v.sincronizado_em) FROM inversores v WHERE v.usina_id = u.id) AS ultima
             FROM usinas u JOIN integracoes i ON i.id = u.integracao_id
             WHERE u.fabricante = 'growatt' AND u.ativo = 1 AND i.ativo = 1"
        )->fetchAll();

        $upsert = $this->pdo->prepare(
            "INSERT INTO inversores (usina_id, fabricante, numero_serie, modelo, tipo, datalogger, ultima_comunicacao, dados_brutos, sincronizado_em)
             VALUES (?, 'growatt', ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE usina_id = VALUES(usina_id), modelo = VALUES(modelo), tipo = VALUES(tipo),
                datalogger = VALUES(datalogger), ultima_comunicacao = VALUES(ultima_comunicacao),
                dados_brutos = VALUES(dados_brutos), sincronizado_em = VALUES(sincronizado_em)"
        );
        $n = 0;
        foreach ($usinas as $u) {
            if (!$forcar && $u['ultima'] && strtotime($u['ultima'] . ' UTC') > time() - 86400) {
                continue;
            }
            foreach ($this->cliente($u)->dispositivos($u['id_externo']) as $d) {
                $serie = (string) ($d['device_sn'] ?? $d['sn'] ?? '');
                if ($serie === '') {
                    continue;
                }
                $upsert->execute([
                    $u['id'], $serie,
                    self::texto($d['model'] ?? null), self::texto($d['type'] ?? null),
                    self::texto($d['datalogger_sn'] ?? null), self::momento($d['last_update_time'] ?? null),
                    json_encode($d, JSON_UNESCAPED_UNICODE),
                ]);
                $n++;
            }
            usleep(800000);
        }
        return $n;
    }

    /* ---------- Gravação ---------- */

    private function gravarAlarmes(int $inversorId, array $alarmes): int
    {
        $ins = $this->pdo->prepare(
            "INSERT INTO inversor_eventos (inversor_id, origem, codigo, descricao, categoria, inicio, fim, situacao, detalhes)
             VALUES (?, 'fabricante', ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE fim = VALUES(fim), situacao = VALUES(situacao), descricao = VALUES(descricao)"
        );
        $novos = 0;
        foreach ($alarmes as $a) {
            $inicio = self::momento($a['start_time'] ?? $a['startTime'] ?? $a['time'] ?? null);
            if (!$inicio) {
                continue;
            }
            $codigo = (string) ($a['alarm_code'] ?? $a['alarmCode'] ?? $a['code'] ?? '?');
            $msg    = self::texto($a['alarm_message'] ?? $a['alarmMessage'] ?? $a['message'] ?? null);
            $ins->execute([
                $inversorId, mb_substr($codigo, 0, 40), $msg ? mb_substr($msg, 0, 255) : null,
                self::categoria($codigo, (string) $msg), $inicio,
                self::momento($a['end_time'] ?? $a['endTime'] ?? null),
                self::texto($a['status'] ?? null), json_encode($a, JSON_UNESCAPED_UNICODE),
            ]);
            $novos += $ins->rowCount() === 1 ? 1 : 0;
        }
        return $novos;
    }

    private function gravarLeituras(int $inversorId, array $leituras): int
    {
        $ins = $this->pdo->prepare(
            'INSERT INTO inversor_leituras (inversor_id, momento, potencia_w, tensao_1, tensao_2, tensao_3, frequencia, temperatura,
                energia_dia_kwh, status, codigo_aviso, codigo_falha, pv, isolamento)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE potencia_w = VALUES(potencia_w), tensao_1 = VALUES(tensao_1), tensao_2 = VALUES(tensao_2),
                tensao_3 = VALUES(tensao_3), frequencia = VALUES(frequencia), temperatura = VALUES(temperatura),
                energia_dia_kwh = VALUES(energia_dia_kwh), status = VALUES(status),
                codigo_aviso = VALUES(codigo_aviso), codigo_falha = VALUES(codigo_falha),
                pv = COALESCE(VALUES(pv), pv), isolamento = COALESCE(VALUES(isolamento), isolamento)'
        );
        foreach ($leituras as $l) {
            $ins->execute([$inversorId, $l['momento'], $l['potencia_w'], $l['tensao_1'], $l['tensao_2'],
                           $l['tensao_3'], $l['frequencia'], $l['temperatura'], $l['energia_dia_kwh'],
                           $l['status'], $l['codigo_aviso'], $l['codigo_falha'],
                           isset($l['pv']) ? json_encode($l['pv']) : null, $l['isolamento'] ?? null]);
        }
        return count($leituras);
    }

    /** Analisa a telemetria gravada do dia e registra os eventos detectados. */
    public function analisarDia(int $inversorId, string $dia): int
    {
        $s = $this->pdo->prepare(
            'SELECT momento, potencia_w, tensao_1, tensao_2, tensao_3, frequencia, status, codigo_aviso, codigo_falha
             FROM inversor_leituras WHERE inversor_id = ? AND momento >= ? AND momento < ? + INTERVAL 1 DAY ORDER BY momento'
        );
        $s->execute([$inversorId, $dia, $dia]);
        $eventos = self::detectarEventos($s->fetchAll());

        // A análise do dia é refeita do zero: apaga o que ela gerou antes
        // (assim correções de regra e de dados valem para os dias refeitos)
        $antes = $this->pdo->prepare(
            "SELECT CONCAT(origem, '|', codigo, '|', inicio) FROM inversor_eventos
             WHERE inversor_id = ? AND origem IN ('analise', 'telemetria') AND inicio >= ? AND inicio < ? + INTERVAL 1 DAY"
        );
        $antes->execute([$inversorId, $dia, $dia]);
        $existiam = array_flip($antes->fetchAll(PDO::FETCH_COLUMN));
        $this->pdo->prepare(
            "DELETE FROM inversor_eventos
             WHERE inversor_id = ? AND origem IN ('analise', 'telemetria') AND inicio >= ? AND inicio < ? + INTERVAL 1 DAY"
        )->execute([$inversorId, $dia, $dia]);

        $ins = $this->pdo->prepare(
            "INSERT INTO inversor_eventos (inversor_id, origem, codigo, descricao, categoria, inicio, fim, situacao, detalhes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE fim = VALUES(fim), situacao = VALUES(situacao), descricao = VALUES(descricao), detalhes = VALUES(detalhes)"
        );
        $novos = 0;
        foreach ($eventos as $e) {
            $origem = $e['origem'] ?? 'analise';
            $ins->execute([$inversorId, $origem, $e['codigo'], $e['descricao'], $e['categoria'], $e['inicio'], $e['fim'],
                           $e['situacao'], json_encode($e['detalhes'], JSON_UNESCAPED_UNICODE)]);
            $novos += isset($existiam["$origem|{$e['codigo']}|{$e['inicio']}"]) ? 0 : 1;
        }
        return $novos;
    }

    /* ---------- Regras (funções puras, testáveis sem banco) ---------- */

    /** Converte um ponto da API para o formato da tabela; null se não tiver horário. */
    public static function normalizarLeitura(array $p): ?array
    {
        $momento = self::momento($p['time'] ?? $p['calendar'] ?? $p['timeCalendar'] ?? null);
        if (!$momento) {
            return null;
        }
        // primeiro campo numérico; nas tensões ignora zero (a linha MAX preenche vacr/vacs/vact e pode deixar vac1..3 zerados)
        $pega = function (array $nomes, bool $semZero = false) use ($p): ?float {
            foreach ($nomes as $n) {
                if (isset($p[$n]) && is_numeric($p[$n]) && (!$semZero || (float) $p[$n] != 0.0)) {
                    return (float) $p[$n];
                }
            }
            return null;
        };
        $inteiro = fn (array $nomes) => ($x = $pega($nomes)) === null ? null : (int) $x;
        return [
            'momento'         => $momento,
            'potencia_w'      => $pega(['pac', 'power', 'outPutPower']),
            'tensao_1'        => $pega(['vacr', 'vac1', 'vacRs'], true),
            'tensao_2'        => $pega(['vacs', 'vac2', 'vacSt'], true),
            'tensao_3'        => $pega(['vact', 'vac3', 'vacTr'], true),
            'frequencia'      => $pega(['fac']),
            'temperatura'     => $pega(['temperature', 'temperature1']),
            'energia_dia_kwh' => $pega(['eacToday', 'today_energy', 'powerToday']),
            'status'          => $inteiro(['status']),
            'codigo_aviso'    => $inteiro(['warnCode']),
            'codigo_falha'    => $inteiro(['faultType', 'faultCode']),
        ] + SaudeStrings::extrair($p);
    }

    /** Classifica o alarme pela descrição: rede da distribuidora, lado dos painéis (CC/aterramento) ou interno. */
    public static function categoria(string $codigo, string $mensagem): string
    {
        // Padrão de códigos da Growatt: 2xx lado dos painéis/isolamento, 3xx rede CA, 4xx interno
        if (preg_match('/(\d{3})/', $codigo, $m)) {
            $c = (int) $m[1];
            if ($c >= 200 && $c < 300) {
                return 'cc';
            }
            if ($c >= 300 && $c < 400) {
                return 'rede';
            }
            if ($c >= 400 && $c < 500) {
                return 'interno';
            }
        }
        $t = strtolower($codigo . ' ' . $mensagem);
        $regras = [
            'rede'    => ['ac v', 'ac f', 'no ac', 'grid', 'utility', 'vac', 'fac', 'mains', 'island', 'ne abnormal', 'phase', 'rede'],
            'cc'      => ['pv', 'isolation', 'iso ', 'residual', 'gfci', 'ground', 'earth', 'string', 'arc', 'dci', 'insul'],
            'interno' => ['temperature', 'over temp', 'fan', 'dsp', 'eeprom', 'bus', 'relay', 'communication', 'spi', 'firmware', 'consistent'],
        ];
        foreach ($regras as $cat => $palavras) {
            foreach ($palavras as $p) {
                if (str_contains($t, $p)) {
                    return $cat;
                }
            }
        }
        return 'outro';
    }

    /** 380, 220 ou 127 V, conforme o nível típico das leituras. */
    public static function tensaoNominal(array $tensoes): int
    {
        if (!$tensoes) {
            return 220;
        }
        sort($tensoes);
        $mediana = $tensoes[intdiv(count($tensoes), 2)];
        return $mediana > 300 ? 380 : ($mediana > 170 ? 220 : 127);
    }

    /** adequada | precaria | critica, para uma tensão de leitura. */
    public static function faixaTensao(float $v, int $nominal): string
    {
        $f = self::FAIXAS[$nominal];
        if ($v >= $f['adequada'][0] && $v <= $f['adequada'][1]) {
            return 'adequada';
        }
        if ($v >= $f['precaria'][0] && $v <= $f['precaria'][1]) {
            return 'precaria';
        }
        return 'critica';
    }

    /**
     * Procura na telemetria do dia (ordenada por horário):
     *  - queda brusca: com o inversor gerando ao menos 40% do pico do dia, o
     *    ponto seguinte cai para no máximo 5% entre 8h e 16h30. Nuvem
     *    raramente zera o inversor (sempre sobra luz difusa), então isso
     *    costuma ser desligamento por proteção (rede ou equipamento);
     *  - tensão crítica: alguma fase da rede fora da faixa precária do PRODIST.
     * Devolve a lista de eventos.
     */
    public static function detectarEventos(array $leituras): array
    {
        $eventos = [];
        $pico = 0.0;
        $tensoes = [];
        foreach ($leituras as $l) {
            $pico = max($pico, (float) $l['potencia_w']);
            foreach (['tensao_1', 'tensao_2', 'tensao_3'] as $c) {
                if ($l[$c] !== null && (float) $l[$c] > 50) {
                    $tensoes[] = (float) $l[$c];
                }
            }
        }
        $nominal = self::tensaoNominal($tensoes);

        // Tensões em volta de um horário (±15 min), para mostrar o que a rede fazia na hora
        $contexto = function (int $i) use ($leituras): array {
            $t0 = strtotime($leituras[$i]['momento']);
            $min = null; $max = null; $freq = [];
            foreach ($leituras as $l) {
                if (abs(strtotime($l['momento']) - $t0) > 900) {
                    continue;
                }
                foreach (['tensao_1', 'tensao_2', 'tensao_3'] as $c) {
                    if ($l[$c] !== null && (float) $l[$c] > 50) {
                        $min = $min === null ? (float) $l[$c] : min($min, (float) $l[$c]);
                        $max = $max === null ? (float) $l[$c] : max($max, (float) $l[$c]);
                    }
                }
                if ($l['frequencia'] !== null && (float) $l['frequencia'] > 0) {
                    $freq[] = (float) $l['frequencia'];
                }
            }
            $deseq = null; $caida = false;
            foreach ($leituras as $l) {
                if (abs(strtotime($l['momento']) - $t0) <= 900) {
                    $d = self::desequilibrio($l);
                    $deseq = $d === null ? $deseq : max($deseq ?? 0, $d);
                    $caida = $caida || self::faseCaida($l);
                }
            }
            return ['tensao_min' => $min, 'tensao_max' => $max,
                    'freq_min' => $freq ? min($freq) : null, 'freq_max' => $freq ? max($freq) : null,
                    'desequilibrio_max' => $deseq !== null ? round($deseq, 2) : null, 'fase_caida' => $caida];
        };

        if ($pico >= 1000) {
            $n = count($leituras);
            for ($i = 1; $i < $n; $i++) {
                $antes = (float) $leituras[$i - 1]['potencia_w'];
                $agora = (float) $leituras[$i]['potencia_w'];
                $hora  = substr($leituras[$i]['momento'], 11, 5);
                if ($hora < '08:00' || $hora > '16:30' || $antes < 0.4 * $pico || $agora > 0.05 * $pico) {
                    continue;
                }
                // fim: primeiro ponto que volta a 30% do pico
                $fim = null;
                for ($j = $i + 1; $j < $n; $j++) {
                    if ((float) $leituras[$j]['potencia_w'] >= 0.3 * $pico) {
                        $fim = $leituras[$j]['momento'];
                        break;
                    }
                }
                $ctx = $contexto($i);
                // o que o próprio inversor informou na queda (ponto da queda e o seguinte)
                $falha = null; $aviso = null; $status = $leituras[$i]['status'] ?? null;
                foreach ([$i, $i + 1] as $k) {
                    $falha ??= !empty($leituras[$k]['codigo_falha']) ? (int) $leituras[$k]['codigo_falha'] : null;
                    $aviso ??= !empty($leituras[$k]['codigo_aviso']) ? (int) $leituras[$k]['codigo_aviso'] : null;
                }
                $rede = ($ctx['tensao_min'] !== null && self::faixaTensao($ctx['tensao_min'], $nominal) !== 'adequada')
                     || ($ctx['tensao_max'] !== null && self::faixaTensao($ctx['tensao_max'], $nominal) !== 'adequada')
                     || ($ctx['freq_min'] !== null && ($ctx['freq_min'] < 59.5 || $ctx['freq_max'] > 60.5))
                     || $ctx['fase_caida'] || ($ctx['desequilibrio_max'] ?? 0) > self::LIMITE_DESEQUILIBRIO;
                $minutos = $fim ? (int) round((strtotime($fim) - strtotime($leituras[$i]['momento'])) / 60) : null;
                $eventos[] = [
                    'codigo'    => 'QUEDA',
                    'descricao' => sprintf('Geração caiu de %s kW para %s kW%s', number_format($antes / 1000, 1, ',', '.'),
                        number_format($agora / 1000, 1, ',', '.'), $minutos !== null ? " por $minutos min" : ' e não voltou no dia'),
                    'categoria' => $falha ? self::categoria((string) $falha, '') : ($rede ? 'rede' : 'outro'),
                    'inicio'    => $leituras[$i]['momento'],
                    'fim'       => $fim,
                    'situacao'  => $fim ? 'normalizado' : 'sem retorno',
                    'detalhes'  => ['antes_w' => $antes, 'depois_w' => $agora, 'pico_dia_w' => $pico,
                                    'duracao_min' => $minutos, 'tensao_nominal' => $nominal,
                                    'status' => $status, 'codigo_falha' => $falha, 'codigo_aviso' => $aviso] + $ctx,
                ];
            }
        }

        // Falhas e avisos que o inversor informa na telemetria: um evento por trecho com o mesmo código
        foreach (['codigo_falha' => ['F', 'Inversor em falha'], 'codigo_aviso' => ['A', 'Aviso do inversor']] as $campo => [$pref, $texto]) {
            $aberto = null;
            foreach (array_values($leituras) as $i => $l) {
                $c = !empty($l[$campo]) ? (int) $l[$campo] : 0;
                if ($aberto && $c !== $aberto['codigo']) {
                    $eventos[] = self::eventoCodigo($aberto, $pref, $texto, $l['momento']);
                    $aberto = null;
                }
                if ($c && !$aberto) {
                    $aberto = ['codigo' => $c, 'inicio' => $l['momento'], 'i' => $i];
                }
            }
            if ($aberto) {
                $eventos[] = self::eventoCodigo($aberto, $pref, $texto, null);
            }
        }

        // Desequilíbrio entre fases e fase caída (típico de elo fusível aberto)
        foreach (self::trechos($leituras, fn ($l) => self::desequilibrio($l) !== null
                && self::desequilibrio($l) > self::LIMITE_DESEQUILIBRIO) as [$a, $b]) {
            $maior = 0.0; $caida = false; $fases = [];
            for ($k = $a; $k <= $b; $k++) {
                $maior = max($maior, self::desequilibrio($leituras[$k]));
                foreach (self::faseCaida($leituras[$k]) as $f) {
                    $caida = true;
                    $fases[$f] = true;
                }
            }
            $eventos[] = [
                'codigo'    => $caida ? 'FALTA_FASE' : 'DESEQUILIBRIO',
                'descricao' => $caida
                    ? 'Fase com tensão muito abaixo das outras (' . implode(', ', array_keys($fases)) . '): possível elo aberto ou mau contato'
                    : sprintf('Desequilíbrio de tensão entre fases de até %s%% (referência: %s%%)',
                        number_format($maior, 1, ',', '.'), number_format(self::LIMITE_DESEQUILIBRIO, 0)),
                'categoria' => 'rede',
                'inicio'    => $leituras[$a]['momento'],
                'fim'       => $leituras[$b]['momento'],
                'situacao'  => $caida ? 'critica' : 'atencao',
                'detalhes'  => ['desequilibrio_max' => round($maior, 2), 'fases_caidas' => array_keys($fases)],
            ];
        }

        // Frequência fora de 59,5–60,5 Hz (o inversor desliga abaixo de 57,5 Hz e acima de 62 Hz)
        foreach (self::trechos($leituras, fn ($l) => isset($l['frequencia']) && (float) $l['frequencia'] > 40
                && ((float) $l['frequencia'] < 59.5 || (float) $l['frequencia'] > 60.5)) as [$a, $b]) {
            $fs = array_map(fn ($k) => (float) $leituras[$k]['frequencia'], range($a, $b));
            $eventos[] = [
                'codigo'    => 'FREQUENCIA',
                'descricao' => sprintf('Frequência da rede entre %s e %s Hz', number_format(min($fs), 2, ',', '.'), number_format(max($fs), 2, ',', '.')),
                'categoria' => 'rede',
                'inicio'    => $leituras[$a]['momento'],
                'fim'       => $leituras[$b]['momento'],
                'situacao'  => (min($fs) < 57.5 || max($fs) > 62) ? 'critica' : 'atencao',
                'detalhes'  => ['freq_min' => min($fs), 'freq_max' => max($fs)],
            ];
        }

        // Tensão crítica: agrupa pontos seguidos num só evento
        $aberto = null;
        foreach ($leituras as $i => $l) {
            $fora = [];
            foreach (['tensao_1' => 'F1', 'tensao_2' => 'F2', 'tensao_3' => 'F3'] as $c => $fase) {
                if ($l[$c] !== null && (float) $l[$c] > 50 && self::faixaTensao((float) $l[$c], $nominal) === 'critica') {
                    $fora[$fase] = (float) $l[$c];
                }
            }
            if ($fora) {
                if (!$aberto) {
                    $aberto = ['inicio' => $l['momento'], 'fim' => $l['momento'], 'min' => min($fora), 'max' => max($fora), 'fases' => []];
                }
                $aberto['fim'] = $l['momento'];
                $aberto['min'] = min($aberto['min'], min($fora));
                $aberto['max'] = max($aberto['max'], max($fora));
                $aberto['fases'] = array_values(array_unique([...$aberto['fases'], ...array_keys($fora)]));
            }
            if ((!$fora || $i === array_key_last($leituras)) && $aberto) {
                $alta = $aberto['max'] > self::FAIXAS[$nominal]['precaria'][1];
                $eventos[] = [
                    'codigo'    => $alta ? 'SOBRETENSAO' : 'SUBTENSAO',
                    'descricao' => sprintf('Tensão da rede %s: %s V a %s V (%s)', $alta ? 'acima da faixa' : 'abaixo da faixa',
                        number_format($aberto['min'], 1, ',', '.'), number_format($aberto['max'], 1, ',', '.'), implode(', ', $aberto['fases'])),
                    'categoria' => 'rede',
                    'inicio'    => $aberto['inicio'],
                    'fim'       => $aberto['fim'],
                    'situacao'  => 'critica',
                    'detalhes'  => ['tensao_min' => $aberto['min'], 'tensao_max' => $aberto['max'],
                                    'fases' => $aberto['fases'], 'tensao_nominal' => $nominal],
                ];
                $aberto = null;
            }
        }
        return $eventos;
    }

    /** Desvio máximo de uma fase em relação à média das três (%), ou null sem as três tensões. */
    public static function desequilibrio(array $l): ?float
    {
        $v = array_filter([$l['tensao_1'] ?? null, $l['tensao_2'] ?? null, $l['tensao_3'] ?? null],
            fn ($x) => $x !== null && (float) $x > 50);
        if (count($v) < 3) {
            return null;
        }
        $v = array_map('floatval', $v);
        $media = array_sum($v) / 3;
        return max(array_map(fn ($x) => abs($x - $media), $v)) / $media * 100;
    }

    /** Fases com tensão abaixo de 70% da média das outras duas. */
    public static function faseCaida(array $l): array
    {
        $fases = ['F1' => $l['tensao_1'] ?? null, 'F2' => $l['tensao_2'] ?? null, 'F3' => $l['tensao_3'] ?? null];
        $caidas = [];
        foreach ($fases as $f => $x) {
            $outras = array_filter(array_diff_key($fases, [$f => 1]), fn ($y) => $y !== null && (float) $y > 50);
            if ($x === null || count($outras) < 2) {
                continue;
            }
            if ((float) $x < 0.7 * (array_sum(array_map('floatval', $outras)) / 2)) {
                $caidas[] = $f;
            }
        }
        return $caidas;
    }

    /** Trechos [primeiro índice, último índice] de leituras seguidas que atendem à condição. */
    private static function trechos(array $leituras, callable $cond): array
    {
        $leituras = array_values($leituras);
        $saida = [];
        $ini = null;
        foreach ($leituras as $i => $l) {
            if ($cond($l)) {
                $ini ??= $i;
            } elseif ($ini !== null) {
                $saida[] = [$ini, $i - 1];
                $ini = null;
            }
        }
        if ($ini !== null) {
            $saida[] = [$ini, count($leituras) - 1];
        }
        return $saida;
    }

    /**
     * Indicadores de tensão do dia, no espírito do PRODIST (Módulo 8):
     * DRP = % das leituras na faixa precária, DRC = % na faixa crítica
     * (limites de referência: DRP 3% e DRC 0,5%), mais mínimo/máximo e desequilíbrio.
     * Aproximação com as leituras de 5 minutos do inversor, não substitui a medição oficial.
     */
    public static function indicadoresTensao(array $leituras): array
    {
        $tensoes = [];
        foreach ($leituras as $l) {
            foreach (['tensao_1', 'tensao_2', 'tensao_3'] as $c) {
                if (isset($l[$c]) && (float) $l[$c] > 50) {
                    $tensoes[] = (float) $l[$c];
                }
            }
        }
        if (!$tensoes) {
            return ['nominal' => null, 'v_min' => null, 'v_max' => null, 'drp' => null, 'drc' => null, 'deseq_max' => null, 'leituras' => 0];
        }
        $nominal = self::tensaoNominal($tensoes);
        $n = 0; $prec = 0; $crit = 0; $deseq = null;
        foreach ($leituras as $l) {
            $pior = 'adequada';
            foreach (['tensao_1', 'tensao_2', 'tensao_3'] as $c) {
                if (isset($l[$c]) && (float) $l[$c] > 50) {
                    $f = self::faixaTensao((float) $l[$c], $nominal);
                    $pior = $f === 'critica' || $pior === 'critica' ? 'critica' : ($f === 'precaria' ? 'precaria' : $pior);
                }
            }
            $n++;
            $prec += $pior === 'precaria' ? 1 : 0;
            $crit += $pior === 'critica' ? 1 : 0;
            $d = self::desequilibrio($l);
            $deseq = $d === null ? $deseq : max($deseq ?? 0, $d);
        }
        return ['nominal' => $nominal, 'v_min' => min($tensoes), 'v_max' => max($tensoes),
                'drp' => $prec / $n * 100, 'drc' => $crit / $n * 100, 'deseq_max' => $deseq, 'leituras' => $n];
    }

    private static function eventoCodigo(array $a, string $pref, string $texto, ?string $fim): array
    {
        return [
            'origem'    => 'telemetria',
            'codigo'    => $pref . $a['codigo'],
            'descricao' => "$texto (código {$a['codigo']})" . ($fim ? '' : ', ainda ativo na última leitura'),
            'categoria' => self::categoria((string) $a['codigo'], ''),
            'inicio'    => $a['inicio'],
            'fim'       => $fim,
            'situacao'  => $fim ? 'normalizado' : 'ativo',
            'detalhes'  => ['codigo' => $a['codigo']],
        ];
    }

    /* ---------- Auxiliares ---------- */

    /** Aceita "2026-11-30 11:05:00", "2026-11-30 11:05" ou milissegundos; devolve "AAAA-MM-DD HH:MM:SS". */
    public static function momento(mixed $v): ?string
    {
        if (is_numeric($v) && $v > 1e11) {
            return (new DateTime('@' . intdiv((int) $v, 1000)))->setTimezone(new DateTimeZone(self::FUSO))->format('Y-m-d H:i:s');
        }
        $v = trim((string) $v);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})(:\d{2})?/', $v, $m)) {
            return "$m[1] $m[2]" . ($m[3] ?? ':00');
        }
        return null;
    }

    private static function texto(mixed $v): ?string
    {
        $v = trim((string) $v);
        return $v === '' ? null : $v;
    }
}
