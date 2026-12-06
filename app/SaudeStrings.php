<?php
/**
 * Saúde do lado CC (placas): compara as strings do mesmo inversor entre si.
 *
 * O inversor não mede cada placa, só cada string (série de placas). Por isso o
 * diagnóstico aponta a string a verificar, não a placa:
 *   aberta   corrente perto de zero enquanto as outras geram (conector, cabo, fusível de string)
 *   fraca    corrente bem abaixo das outras (sujeira, sombra, placa danificada)
 *   atencao  um pouco abaixo das outras
 * Tensão de uma entrada (MPPT) que cai frente ao próprio histórico sugere placa em curto/bypass naquela série.
 *
 * Tudo aqui é função pura (sem banco), para testar e reusar no painel e nos alertas.
 */
class SaudeStrings
{
    /** Mediana das strings em uso a partir da qual há sol suficiente para comparar (A). */
    public const SOL_MIN_A = 2.0;
    /** Abaixo disso a string está sem corrente (A). */
    public const ABERTA_A = 0.2;
    public const FRACA = 0.85;
    public const ATENCAO = 0.92;
    /** Queda da tensão relativa de uma entrada frente ao próprio histórico (1 placa em 16–20 ≈ 5–6%). */
    public const TENSAO_QUEDA = 0.96;
    /** Tensão de operação típica de uma placa de 550 W com sol e calor (V), para estimar placas por string. */
    public const VMP_PLACA = 37.8;
    /** Minutos sem corrente com sol para considerar a string aberta. */
    public const ABERTA_MIN = 60;
    public const JANELA = ['10:00', '14:30'];
    /** Potência típica das placas, para estimar placas por string quando não cadastrado. */
    public const MODULO_WP = 550;

    /** Extrai MPPTs, strings, isolamento e avisos de um ponto bruto da Growatt. */
    public static function extrair(array $p): array
    {
        $par = function (string $v, string $i, int $n) use ($p): array {
            $out = [];
            for ($k = 1; $k <= $n; $k++) {
                $tv = is_numeric($p["$v$k"] ?? null) ? round((float) $p["$v$k"], 1) : 0.0;
                $ti = is_numeric($p["$i$k"] ?? null) ? round((float) $p["$i$k"], 2) : 0.0;
                if ($tv > 0 || $ti > 0) {
                    $out[(string) $k] = [$tv, $ti];
                }
            }
            return $out;
        };
        $av = [];
        foreach (['strBreak', 'strFault', 'strUnblance', 'strUnmatch', 'dwStringWarningValue1', 'wStringStatusValue', 'pidStatus', 'pidFaultCode'] as $c) {
            if (is_numeric($p[$c] ?? null) && (int) $p[$c] !== 0) {
                $av[$c] = (int) $p[$c];
            }
        }
        $r = ['m' => $par('vpv', 'ipv', 10), 's' => $par('vString', 'currentString', 16)];
        if ($av) {
            $r['av'] = $av;
        }
        $iso = is_numeric($p['pvIso'] ?? null) && (float) $p['pvIso'] > 0 ? round((float) $p['pvIso'], 1) : null;
        return ['pv' => ($r['m'] || $r['s']) ? $r : null, 'isolamento' => $iso];
    }

    /** Strings que geraram de verdade (≥ 1 A) em algum ponto: as demais entradas estão vazias. */
    public static function emUso(array $pvs): array
    {
        $uso = [];
        foreach ($pvs as $pv) {
            foreach ($pv['s'] ?? [] as $k => [, $i]) {
                if ($i >= 1.0) {
                    $uso[(int) $k] = true;
                }
            }
        }
        $uso = array_keys($uso);
        sort($uso);
        return $uso;
    }

    /** MPPT provável de cada string na linha MAX: strings 1-2 na MPPT 1, 3-4 na 2, e assim por diante. */
    public static function mpptDaString(int $s): int
    {
        return intdiv($s + 1, 2);
    }

    public static function mediana(array $v): ?float
    {
        $v = array_values(array_filter($v, fn ($x) => $x !== null));
        if (!$v) {
            return null;
        }
        sort($v);
        $n = count($v);
        return $n % 2 ? (float) $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
    }

    /** Situação de cada string num instante. */
    public static function instante(?array $pv, array $emUso): array
    {
        $cor = [];
        foreach ($emUso as $s) {
            $cor[$s] = (float) ($pv['s'][(string) $s][1] ?? 0.0);
        }
        $med = self::mediana($cor);
        $r = [];
        foreach ($cor as $s => $i) {
            if ($pv === null) {
                $e = 'sem_dados';
            } elseif ($med === null || $med < self::SOL_MIN_A) {
                $e = 'sem_sol';
            } elseif ($i < self::ABERTA_A) {
                $e = 'aberta';
            } elseif ($i / $med < self::FRACA) {
                $e = 'fraca';
            } elseif ($i / $med < self::ATENCAO) {
                $e = 'atencao';
            } else {
                $e = 'ok';
            }
            $r[$s] = ['estado' => $e, 'corrente' => $i, 'relacao' => $med ? $i / $med : null];
        }
        return $r;
    }

    /**
     * Diagnóstico do dia por string, só com pontos de sol forte na janela do meio do dia.
     * $pontos: lista de ['momento' => 'Y-m-d H:i:s', 'pv' => array|null].
     */
    public static function dia(array $pontos, array $emUso): array
    {
        $rel = $aberta = $valid = [];
        $tensoesMppt = [];
        foreach ($emUso as $s) {
            $rel[$s] = [];
            $aberta[$s] = 0;
            $valid[$s] = 0;
        }
        foreach ($pontos as $p) {
            $pv = $p['pv'] ?? null;
            $h = substr($p['momento'], 11, 5);
            if (!$pv || $h < '08:00' || $h > '16:30') {
                continue;
            }
            $inst = self::instante($pv, $emUso);
            foreach ($inst as $s => $x) {
                if ($x['estado'] === 'sem_sol') {
                    continue;
                }
                // aberta conta o dia todo de sol; a relação só na janela do meio do dia
                if ($x['estado'] === 'aberta') {
                    $aberta[$s] += 5;
                }
                if ($h >= self::JANELA[0] && $h <= self::JANELA[1]) {
                    $valid[$s]++;
                    $rel[$s][] = $x['relacao'];
                }
            }
            if ($h >= self::JANELA[0] && $h <= self::JANELA[1]) {
                foreach ($pv['m'] ?? [] as $m => [$v, $i]) {
                    if ($v > 0 && $i > 0.5) {
                        $tensoesMppt[(int) $m][] = $v;
                    }
                }
            }
        }
        $r = ['strings' => [], 'mppt' => []];
        foreach ($emUso as $s) {
            $med = self::mediana($rel[$s]);
            if ($aberta[$s] >= self::ABERTA_MIN) {
                $e = 'aberta';
            } elseif (!$valid[$s] || $med === null) {
                $e = 'sem_sol';
            } elseif ($med < self::FRACA) {
                $e = 'fraca';
            } elseif ($med < self::ATENCAO) {
                $e = 'atencao';
            } else {
                $e = 'ok';
            }
            $r['strings'][$s] = ['estado' => $e, 'relacao' => $med, 'min_aberta' => $aberta[$s], 'pontos' => $valid[$s]];
        }
        $medM = [];
        foreach ($tensoesMppt as $m => $v) {
            $medM[$m] = self::mediana($v);
        }
        $geral = self::mediana($medM);
        foreach ($medM as $m => $v) {
            // relação com as outras entradas; strings de tamanhos diferentes por projeto dão relações
            // diferentes, então o que indica placa ruim é essa relação CAIR frente ao histórico (marcarQueda)
            $r['mppt'][$m] = ['tensao' => $v, 'relacao' => $geral ? $v / $geral : null, 'baixa' => false, 'queda' => null];
        }
        ksort($r['mppt']);
        return $r;
    }

    /* ---------- Leitura do banco ---------- */

    /** Strings em uso: as que geraram ≥ 1 A ao meio-dia nos últimos 30 dias (inclui as que abriram depois). */
    public static function emUsoNoBanco(PDO $pdo, int $inversorId, string $ate): array
    {
        $s = $pdo->prepare(
            "SELECT pv FROM inversor_leituras WHERE inversor_id = ? AND pv IS NOT NULL
               AND momento >= ? - INTERVAL 30 DAY AND momento < ? + INTERVAL 1 DAY
               AND TIME(momento) BETWEEN '11:00:00' AND '13:00:00'"
        );
        $s->execute([$inversorId, $ate, $ate]);
        return self::emUso(array_map(fn ($j) => json_decode((string) $j, true) ?: [], $s->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Relação de tensão de cada entrada com as demais nos 14 dias anteriores (meio do dia).
     * Devolve [mppt => relação mediana], só com 3 dias ou mais de dados.
     */
    public static function relacaoHistorica(PDO $pdo, int $inversorId, string $dia): array
    {
        $s = $pdo->prepare(
            "SELECT DATE(momento) AS d, pv FROM inversor_leituras WHERE inversor_id = ? AND pv IS NOT NULL
               AND momento >= ? - INTERVAL 14 DAY AND momento < ?
               AND TIME(momento) BETWEEN '10:00:00' AND '14:30:00'"
        );
        $s->execute([$inversorId, $dia, $dia]);
        $rel = $dias = [];
        foreach ($s as $l) {
            $pv = json_decode((string) $l['pv'], true) ?: [];
            $v = [];
            foreach ($pv['m'] ?? [] as $m => [$t, $i]) {
                if ($t > 0 && $i > 0.5) {
                    $v[(int) $m] = $t;
                }
            }
            $med = count($v) >= 2 ? self::mediana($v) : null;
            if (!$med) {
                continue;
            }
            foreach ($v as $m => $t) {
                $rel[$m][] = $t / $med;
                $dias[$m][$l['d']] = true;
            }
        }
        $r = [];
        foreach ($rel as $m => $x) {
            if (count($dias[$m]) >= 3) {
                $r[$m] = self::mediana($x);
            }
        }
        return $r;
    }

    /** Pontos do dia com o lado CC decodificado: [['momento', 'pv', 'isolamento', 'potencia_w'], ...]. */
    public static function pontosDoDia(PDO $pdo, int $inversorId, string $dia): array
    {
        $s = $pdo->prepare(
            'SELECT momento, potencia_w, pv, isolamento FROM inversor_leituras
             WHERE inversor_id = ? AND momento >= ? AND momento < ? + INTERVAL 1 DAY ORDER BY momento'
        );
        $s->execute([$inversorId, $dia, $dia]);
        $r = [];
        foreach ($s as $l) {
            $l['pv'] = $l['pv'] ? (json_decode($l['pv'], true) ?: null) : null;
            $r[] = $l;
        }
        return $r;
    }

    /** Aplica a comparação com o histórico ao resultado de dia()['mppt']. */
    public static function marcarQueda(array $mppt, array $base): array
    {
        foreach ($mppt as $m => &$x) {
            if ($x['relacao'] !== null && !empty($base[$m])) {
                $q = $x['relacao'] / $base[$m];
                $x['queda'] = $q;
                $x['baixa'] = $q < self::TENSAO_QUEDA;
            }
        }
        return $mppt;
    }

    /**
     * Placas por string de cada entrada, proporcional à tensão de trabalho.
     * Strings em paralelo na mesma entrada têm o mesmo número de placas.
     * Com o total de placas (ou o tamanho da maior string cadastrado) a proporção fecha;
     * sem nenhum dos dois, divide pela tensão típica de uma placa.
     */
    public static function modulosPorMppt(array $tensoes, array $stringsPorMppt, ?int $total, ?int $maiorCadastrada): array
    {
        $tensoes = array_filter($tensoes, fn ($v) => $v > 0);
        if (!$tensoes) {
            return [];
        }
        $r = [];
        $vMax = max($tensoes);
        $soma = 0.0;
        foreach ($tensoes as $m => $v) {
            $soma += $v * ($stringsPorMppt[$m] ?? 1);
        }
        foreach ($tensoes as $m => $v) {
            if ($maiorCadastrada) {
                $n = $maiorCadastrada * $v / $vMax;
            } elseif ($total) {
                $n = $total * $v / $soma;
            } else {
                $n = $v / self::VMP_PLACA;
            }
            $r[$m] = max(1, (int) round($n));
        }
        return $r;
    }

    /** Placas por string: cadastrado ou estimado pela potência da usina. */
    public static function modulosPorString(?int $cadastrado, ?float $kwp, int $strings): ?int
    {
        if ($cadastrado) {
            return $cadastrado;
        }
        if (!$kwp || !$strings) {
            return null;
        }
        $n = (int) round($kwp * 1000 / self::MODULO_WP / $strings);
        return $n >= 4 && $n <= 30 ? $n : null;
    }
}
