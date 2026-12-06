<?php
/**
 * Conciliação entre o que a usina gerou (inversor, geracao_diaria), o que o
 * medidor registrou (leituras no local) e o que a fatura da distribuidora
 * informa (injetado, consumo, créditos), ciclo a ciclo.
 *
 * Responde, para cada fatura de uma unidade geradora com usina:
 *   - quanto o inversor gerou no ciclo de leitura e quanto foi injetado;
 *   - quanto a própria carga consumiu direto da usina (autoconsumo);
 *   - se há algo fora do esperado (injeção maior que a geração, dias parados,
 *     desempenho baixo, fatura diferente da leitura feita no medidor).
 */
class Conciliacao
{
    public const GRANDEZAS = [
        'total'      => ['rotulo' => 'Consumo total (03)', 'codigo' => '03'],
        'ponta'      => ['rotulo' => 'Ponta (04)', 'codigo' => '04'],
        'fora_ponta' => ['rotulo' => 'Fora de ponta (08)', 'codigo' => '08'],
        'reservado'  => ['rotulo' => 'Reservado', 'codigo' => null],
        'injetada'   => ['rotulo' => 'Injetada (55 / 103)', 'codigo' => '55'],
    ];

    /** Produtividade mínima esperada (kWh por kWp por dia) no Cerrado, sem dias parados. */
    public const PRODUTIVIDADE_MINIMA = 3.0;

    public function __construct(private PDO $pdo)
    {
    }

    /* ---------- Dados ---------- */

    /** Geração da usina por dia entre duas datas (inclusive): [AAAA-MM-DD => kWh]. */
    public function geracaoPorDia(int $usinaId, string $de, string $ate): array
    {
        $s = $this->pdo->prepare('SELECT data, energia_kwh FROM geracao_diaria WHERE usina_id = ? AND data BETWEEN ? AND ? ORDER BY data');
        $s->execute([$usinaId, $de, $ate]);
        return array_map('floatval', array_column($s->fetchAll(), 'energia_kwh', 'data'));
    }

    /** Outra usina da mesma empresa com potência parecida (±20%), usada como referência. */
    public function usinaGemea(array $usina): ?array
    {
        if (empty($usina['potencia_pico_kwp'])) {
            return null;
        }
        $s = $this->pdo->prepare(
            'SELECT * FROM usinas WHERE empresa_id = ? AND id <> ? AND ativo = 1
               AND potencia_pico_kwp BETWEEN ? AND ? ORDER BY ABS(potencia_pico_kwp - ?) LIMIT 1'
        );
        $k = (float) $usina['potencia_pico_kwp'];
        $s->execute([$usina['empresa_id'], $usina['id'], $k * 0.8, $k * 1.2, $k]);
        return $s->fetch() ?: null;
    }

    /** Leituras feitas no local, agrupadas por momento: [momento => [grandeza => linha]]. */
    public function leituras(int $unidadeId): array
    {
        $s = $this->pdo->prepare('SELECT * FROM leituras_medidor WHERE unidade_id = ? ORDER BY momento, grandeza');
        $s->execute([$unidadeId]);
        $r = [];
        foreach ($s->fetchAll() as $l) {
            $r[$l['momento']][$l['grandeza']] = $l;
        }
        return $r;
    }

    /** Leituras do medidor que vieram na fatura (gravadas ao anexar o PDF). */
    public static function leiturasDaFatura(array $fatura): array
    {
        $d = json_decode((string) ($fatura['dados_extraidos'] ?? ''), true);
        return $d['fatura']['leituras_medidor'] ?? [];
    }

    /** Constante do medidor: a da fatura mais recente que a trouxer; senão 1. */
    public static function constante(array $faturas): float
    {
        foreach (array_reverse($faturas) as $f) {
            foreach (self::leiturasDaFatura($f) as $l) {
                if (!empty($l['constante'])) {
                    return (float) $l['constante'];
                }
            }
        }
        return 1.0;
    }

    /**
     * Converte o que foi digitado em leitura com as casas decimais da fatura.
     * Com vírgula, vale o número digitado. Só dígitos (como aparecem no visor),
     * escolhe a casa decimal que deixa o valor mais próximo da referência
     * (última leitura conhecida dessa grandeza), sem ficar abaixo dela. Sem
     * referência, considera 1 casa decimal, como no visor da Neoenergia.
     */
    public static function interpretar(string $digitado, ?float $referencia): ?float
    {
        $t = trim($digitado);
        if ($t === '') {
            return null;
        }
        if (str_contains($t, ',')) {
            return (float) str_replace(['.', ','], ['', '.'], $t);
        }
        $n = preg_replace('/\D/', '', $t);
        if ($n === '') {
            return null;
        }
        $bruto = (float) $n;
        if ($referencia === null || $referencia <= 0) {
            // sem referência: o visor dos medidores da Neoenergia mostra 1 casa decimal (040578 = 4.057,8)
            return strlen($n) >= 5 ? $bruto / 10 : $bruto;
        }
        $melhor = null;
        foreach ([1, 10, 100, 1000] as $div) {
            $v = $bruto / $div;
            if ($v < $referencia * 0.999) {
                continue; // a leitura do medidor só cresce
            }
            if ($melhor === null || abs($v - $referencia) < abs($melhor - $referencia)) {
                $melhor = $v;
            }
        }
        return $melhor ?? $bruto;
    }

    /* ---------- Conciliação por ciclo ---------- */

    /**
     * Um item por fatura vigente da unidade (da mais antiga para a mais nova),
     * com geração no ciclo, autoconsumo e verificações.
     */
    public function ciclos(array $uc, array $usina, array $faturas): array
    {
        $gemea    = $this->usinaGemea($usina);
        $leituras = $this->leituras((int) $uc['id']);
        $saida    = [];
        foreach ($faturas as $f) {
            if (!$f['leitura_anterior'] || !$f['leitura_atual']) {
                continue;
            }
            // energia entre as leituras: do dia seguinte à leitura anterior até o dia da leitura atual
            $de  = date('Y-m-d', strtotime($f['leitura_anterior'] . ' +1 day'));
            $ate = $f['leitura_atual'];
            $c = self::montarCiclo($f, $usina, $this->geracaoPorDia((int) $usina['id'], $de, $ate),
                $gemea ? $this->geracaoPorDia((int) $gemea['id'], $de, $ate) : null, $gemea, $leituras);
            $saida[] = $c;
        }
        return $saida;
    }

    /** Ciclo em andamento: da última leitura da fatura até hoje. */
    public function cicloAberto(array $uc, array $usina, ?array $ultima, string $hoje): array
    {
        $de = $ultima && $ultima['leitura_atual'] ? date('Y-m-d', strtotime($ultima['leitura_atual'] . ' +1 day'))
                                                  : date('Y-m-d', strtotime($hoje . ' -30 days'));
        $gemea = $this->usinaGemea($usina);
        $f = ['leitura_anterior' => date('Y-m-d', strtotime($de . ' -1 day')), 'leitura_atual' => $hoje, 'referencia' => null,
              'energia_injetada_kwh' => null, 'consumo_medido_kwh' => null, 'dias_faturados' => null];
        return self::montarCiclo($f, $usina, $this->geracaoPorDia((int) $usina['id'], $de, $hoje),
            $gemea ? $this->geracaoPorDia((int) $gemea['id'], $de, $hoje) : null, $gemea, $this->leituras((int) $uc['id']), true);
    }

    /** Monta o ciclo e roda as verificações. Pura: recebe tudo pronto (testável sem banco). */
    public static function montarCiclo(array $f, array $usina, array $porDia, ?array $gemeaPorDia, ?array $gemea,
                                       array $leituras, bool $aberto = false): array
    {
        $de   = date('Y-m-d', strtotime($f['leitura_anterior'] . ' +1 day'));
        $ate  = $f['leitura_atual'];
        $dias = (int) round((strtotime($ate) - strtotime($f['leitura_anterior'])) / 86400);
        $kwp  = (float) ($usina['potencia_pico_kwp'] ?? 0);

        $geracao   = array_sum($porDia);
        $comDado   = count($porDia);
        $zerados   = array_keys(array_filter($porDia, fn ($v) => $v < 1));
        $normais   = array_filter($porDia, fn ($v) => $v >= 1);
        $mediaNormal = $normais ? array_sum($normais) / count($normais) : null;

        // Perda estimada nos dias parados: pela usina gêmea nos mesmos dias, ou pela média dos dias normais
        $perda = 0.0;
        $razaoGemea = null;
        if ($gemeaPorDia) {
            $comuns = array_intersect_key($normais, array_filter($gemeaPorDia, fn ($v) => $v >= 1));
            $somaG  = array_sum(array_intersect_key($gemeaPorDia, $comuns));
            $razaoGemea = $somaG > 0 ? array_sum($comuns) / $somaG : null;
        }
        foreach ($zerados as $d) {
            if ($gemeaPorDia && isset($gemeaPorDia[$d]) && $gemeaPorDia[$d] >= 1) {
                $perda += $gemeaPorDia[$d] * ($razaoGemea ?? 1);
            } elseif ($mediaNormal) {
                $perda += $mediaNormal;
            }
        }
        $injetada = $f['energia_injetada_kwh'] !== null ? (float) $f['energia_injetada_kwh'] : null;
        $consumo  = $f['consumo_medido_kwh'] !== null ? (float) $f['consumo_medido_kwh'] : null;

        // Medição feita no local: leituras perto do início e do fim do ciclo (até 2 dias de distância)
        $perto = function (string $data) use ($leituras): ?array {
            $melhor = null; $dist = null;
            foreach ($leituras as $momento => $g) {
                $d = abs(strtotime(substr($momento, 0, 10)) - strtotime($data)) / 86400;
                if ($d <= 2 && ($dist === null || $d < $dist)) {
                    $melhor = ['momento' => $momento] + $g; $dist = $d;
                }
            }
            return $melhor;
        };
        if ($aberto) {
            // ciclo em andamento: primeira e última leitura feitas dentro dele (ou na véspera)
            $dentro = array_filter($leituras, fn ($m) => substr($m, 0, 10) >= $f['leitura_anterior'], ARRAY_FILTER_USE_KEY);
            $li = $dentro ? ['momento' => array_key_first($dentro)] + reset($dentro) : null;
            $lf = count($dentro) > 1 ? ['momento' => array_key_last($dentro)] + end($dentro) : null;
        } else {
            $li = $perto($f['leitura_anterior']);
            $lf = $perto($ate);
        }
        $medido = [];
        if ($li && $lf && $li['momento'] < $lf['momento']) {
            foreach (array_keys(self::GRANDEZAS) as $g) {
                if (isset($li[$g], $lf[$g])) {
                    $medido[$g] = ((float) $lf[$g]['valor'] - (float) $li[$g]['valor']) * (float) $lf[$g]['constante'];
                }
            }
        }
        if ($aberto) {
            $injetada = $medido['injetada'] ?? null;
            $consumo  = $medido['total'] ?? null;
        }

        // Geração na mesma janela da injeção: no ciclo fechado é o ciclo inteiro; no aberto, entre as duas leituras
        $geracaoJanela = $geracao;
        if ($aberto && $li && $lf) {
            $ini = substr($li['momento'], 0, 10);
            $fim = substr($lf['momento'], 0, 10);
            $geracaoJanela = array_sum(array_filter($porDia, fn ($d) => $d > $ini && $d <= $fim, ARRAY_FILTER_USE_KEY));
        }
        $autoconsumo = ($injetada !== null && $comDado > 0) ? max(0.0, $geracaoJanela - $injetada) : null;
        $c = [
            'referencia'   => $f['referencia'],
            'fatura_id'    => $f['id'] ?? null,
            'de'           => $de,
            'ate'          => $ate,
            'dias'         => $dias,
            'geracao'      => $comDado ? $geracao : null,
            'geracao_janela' => $comDado ? $geracaoJanela : null,
            'dias_com_dado'=> $comDado,
            'dias_zerados' => $zerados,
            'perda_estimada' => round($perda, 1),
            'produtividade'  => ($kwp > 0 && count($normais)) ? array_sum($normais) / count($normais) / $kwp : null,
            'gemea'          => $gemea['nome'] ?? null,
            'geracao_gemea'  => $gemeaPorDia !== null ? array_sum($gemeaPorDia) : null,
            'razao_gemea'    => $razaoGemea,
            'injetada'       => $injetada,
            'consumo_rede'   => $consumo,
            'autoconsumo'    => $autoconsumo,
            'consumo_carga'  => ($consumo !== null && $autoconsumo !== null) ? $consumo + $autoconsumo : null,
            'creditos'       => isset($f['creditos_utilizados_kwh']) && $f['creditos_utilizados_kwh'] !== null ? (float) $f['creditos_utilizados_kwh'] : null,
            'saldo'          => isset($f['saldo_creditos_kwh']) && $f['saldo_creditos_kwh'] !== null ? (float) $f['saldo_creditos_kwh'] : null,
            'medido'         => $medido,
            'leitura_inicio' => $li['momento'] ?? null,
            'leitura_fim'    => $lf['momento'] ?? null,
            'aberto'         => $aberto,
        ];
        $c['verificacoes'] = self::verificar($c, $aberto);
        $c['situacao'] = in_array('erro', array_column($c['verificacoes'], 'nivel'), true) ? 'erro'
                       : (in_array('atencao', array_column($c['verificacoes'], 'nivel'), true) ? 'atencao' : 'ok');
        return $c;
    }

    /** Lista de [nivel => ok|atencao|erro, texto]. */
    public static function verificar(array $c, bool $aberto = false): array
    {
        $v = [];
        $kwh = fn (?float $x) => number_format((float) $x, 0, ',', '.') . ' kWh';
        $semDado = $c['dias'] - $c['dias_com_dado'];

        if ($c['geracao'] === null) {
            $v[] = ['nivel' => 'atencao', 'texto' => 'Sem dados de geração do inversor neste período (coleta não tinha começado ou falhou).'];
        } elseif ($semDado >= 2) {
            $v[] = ['nivel' => 'atencao', 'texto' => "Faltam dados de geração em $semDado dia(s) do ciclo; os totais podem estar subestimados."];
        }
        if ($c['injetada'] !== null && $c['geracao_janela'] !== null && $c['injetada'] > $c['geracao_janela'] * 1.05 + 50) {
            $v[] = ['nivel' => 'erro', 'texto' => 'A injeção registrada (' . $kwh($c['injetada']) . ') é maior que tudo o que o inversor gerou ('
                . $kwh($c['geracao_janela']) . '). Confira datas de leitura, constante do medidor e dias sem dados.'];
        }
        if ($c['injetada'] !== null && !$c['injetada'] && ($c['geracao_janela'] ?? 0) > 500) {
            $v[] = ['nivel' => 'atencao', 'texto' => 'O inversor gerou ' . $kwh($c['geracao_janela']) . ' e a ' . ($aberto ? 'leitura do medidor' : 'fatura')
                . ' não registra injeção. Só é normal se a carga consumiu tudo na hora; confira o código 55 do medidor.'];
        }
        $z = count($c['dias_zerados']);
        if ($z >= 2) {
            $v[] = ['nivel' => 'atencao', 'texto' => "$z dia(s) sem geração (" . self::faixaDias($c['dias_zerados']) . ')'
                . ($c['perda_estimada'] > 0 ? '; geração perdida estimada em ' . $kwh($c['perda_estimada']) : '') . '.'];
        }
        if ($c['produtividade'] !== null && $c['produtividade'] < self::PRODUTIVIDADE_MINIMA) {
            $v[] = ['nivel' => 'atencao', 'texto' => 'Desempenho baixo nos dias normais: ' . number_format($c['produtividade'], 2, ',', '.')
                . ' kWh por kWp por dia (o esperado no Cerrado é acima de ' . number_format(self::PRODUTIVIDADE_MINIMA, 1, ',', '.') . '). Pode ser chuva, sujeira ou falha.'];
        }
        if ($c['razao_gemea'] !== null && $c['razao_gemea'] < 0.85) {
            $v[] = ['nivel' => 'atencao', 'texto' => 'Nos mesmos dias, gerou ' . round($c['razao_gemea'] * 100) . '% do que a usina ' . $c['gemea']
                . ' gerou. Usinas iguais deveriam ficar perto de 100%: confira strings, sujeira e alarmes.'];
        }
        if (!$aberto) {
            foreach (['injetada' => ['injetada', 'injeção'], 'total' => ['consumo_rede', 'consumo']] as $g => [$campo, $nome]) {
                if (isset($c['medido'][$g]) && $c[$campo] !== null) {
                    $dif = $c[$campo] - $c['medido'][$g];
                    if (abs($dif) > 100 && abs($dif) > 0.03 * max($c['medido'][$g], 1)) {
                        $v[] = ['nivel' => 'erro', 'texto' => "A fatura traz $nome de " . $kwh($c[$campo]) . ', mas as suas leituras do medidor dão '
                            . $kwh($c['medido'][$g]) . ' (diferença de ' . $kwh($dif) . '). Vale contestar.'];
                    } else {
                        $v[] = ['nivel' => 'ok', 'texto' => ucfirst($nome) . ' da fatura confere com a sua leitura do medidor.'];
                    }
                }
            }
        }
        if (!array_filter($v, fn ($x) => $x['nivel'] !== 'ok')) {
            $v[] = ['nivel' => 'ok', 'texto' => $aberto ? 'Nada fora do esperado até agora.' : 'Geração, injeção e fatura coerentes.'];
        }
        return $v;
    }

    /** "02/08 a 31/08" ou "02/08, 05/08 e 07/08". */
    private static function faixaDias(array $dias): string
    {
        sort($dias);
        $seguidos = count($dias) > 1 && (strtotime(end($dias)) - strtotime($dias[0])) / 86400 === count($dias) - 1;
        $br = fn ($d) => date('d/m', strtotime($d));
        if ($seguidos) {
            return $br($dias[0]) . ' a ' . $br(end($dias));
        }
        $l = array_map($br, array_slice($dias, 0, 6));
        return implode(', ', $l) . (count($dias) > 6 ? ' e outros' : '');
    }

    /** Texto curto de um ciclo, para e-mail. */
    public static function resumoTexto(array $c, string $nomeUsina): string
    {
        $kwh = fn ($x) => $x === null ? '—' : number_format((float) $x, 0, ',', '.') . ' kWh';
        $linhas = [
            "Usina: $nomeUsina",
            'Ciclo: ' . date('d/m/Y', strtotime($c['de'])) . ' a ' . date('d/m/Y', strtotime($c['ate'])) . " ({$c['dias']} dias)",
            'Gerado pelo inversor: ' . $kwh($c['geracao']),
            'Injetado na rede (fatura): ' . $kwh($c['injetada']),
            'Consumido direto da usina: ' . $kwh($c['autoconsumo']),
            'Consumo da rede (fatura): ' . $kwh($c['consumo_rede']),
            'Créditos usados: ' . $kwh($c['creditos']) . ' · saldo: ' . $kwh($c['saldo']),
            '',
        ];
        foreach ($c['verificacoes'] as $x) {
            $linhas[] = ['ok' => '✔', 'atencao' => '⚠', 'erro' => '✖'][$x['nivel']] . ' ' . $x['texto'];
        }
        return implode("\n", $linhas);
    }
}
