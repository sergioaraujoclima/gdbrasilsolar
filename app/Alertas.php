<?php
require_once __DIR__ . '/SaudeStrings.php';
/**
 * Alertas graves por e-mail/WhatsApp, avaliados depois de cada coleta.
 *
 * Só avisa o que exige ação:
 *   PARADA      inversor gerando menos de 0,5 kW por 30 min ou mais em horário de sol (8h–15h30)
 *   SEM_DADOS   nenhuma leitura nova há mais de 90 min em horário de sol (inversor, datalogger ou internet)
 *   FALHA       o inversor informou falha (código de falha) por 15 min ou mais, ou ainda ativa
 *   FALTA_FASE  uma fase caiu muito abaixo das outras (possível elo aberto)
 *   STRING      string sem corrente por 60 min ou mais com sol, enquanto as outras geram
 *   TENSAO      tensão no limite em que o inversor desliga (80%/110% da nominal, NBR 16149: 304/418 V em 380 V)
 *   FREQUENCIA  frequência na faixa em que o inversor desliga (abaixo de 57,5 Hz ou acima de 62 Hz)
 * Quedas curtas que voltam sozinhas, desequilíbrio leve, avisos e tensão fora da faixa do PRODIST
 * mas ainda dentro do que o inversor aceita não geram alerta (ficam no painel e no resumo diário).
 * PARADA e SEM_DADOS também avisam quando normalizam. Cada ocorrência é avisada uma vez.
 */
require_once __DIR__ . '/MonitorInversores.php';
require_once __DIR__ . '/Notificador.php';

class Alertas
{
    private const FUSO          = 'America/Sao_Paulo';
    private const LIMITE_DIA    = 20;   // no máximo 20 avisos por dia, para não virar spam
    private const URL_PAINEL    = 'https://www.gdbrasilsolar.com.br/painel/monitoramento.php';

    private DateTimeImmutable $agora;

    public function __construct(private PDO $pdo, private array $cfg, ?string $agora = null)
    {
        $this->agora = new DateTimeImmutable($agora ?? 'now', new DateTimeZone(self::FUSO));
    }

    /** Avalia tudo e envia o que for novo. Devolve ['enviados' => n, 'normalizados' => n, 'detalhes' => [...]]. */
    public function executar(): array
    {
        $r = ['enviados' => 0, 'normalizados' => 0, 'detalhes' => []];
        $hoje = $this->agora->format('Y-m-d');
        $hora = $this->agora->format('H:i');

        $inversores = $this->pdo->query(
            "SELECT v.id, v.numero_serie, u.nome AS usina,
                    (SELECT MAX(l.momento) FROM inversor_leituras l WHERE l.inversor_id = v.id) AS ultima
             FROM inversores v JOIN usinas u ON u.id = v.usina_id
             WHERE v.ativo = 1 AND u.ativo = 1
               AND EXISTS (SELECT 1 FROM inversor_leituras l2 WHERE l2.inversor_id = v.id)"
        )->fetchAll();

        foreach ($inversores as $v) {
            $id = (int) $v['id'];
            $leiturasHoje = $this->leituras($id, $hoje);

            // 1) Situações que duram: PARADA e SEM_DADOS
            $condicoes = [];
            $semDados = $v['ultima'] === null
                || (new DateTimeImmutable($v['ultima'], new DateTimeZone(self::FUSO)))->getTimestamp() < $this->agora->getTimestamp() - 90 * 60;
            if ($hora >= '09:30' && $hora <= '16:00' && $semDados) {
                $condicoes['SEM_DADOS'] = [
                    'chave'  => (string) $v['ultima'],
                    'titulo' => "{$v['usina']}: sem dados do inversor desde " . ($v['ultima'] ? date('H:i', strtotime($v['ultima'])) : 'hoje cedo'),
                    'texto'  => "O inversor {$v['numero_serie']} não manda leituras há mais de 90 minutos em horário de sol.\n"
                              . "Pode ser o inversor desligado, o datalogger/Wi-Fi ou a internet do local. Confira no app da Growatt.",
                ];
            }
            $parada = self::paradaAtual($leiturasHoje);
            if (!$semDados && $parada && $hora <= '16:30') {
                $u = end($leiturasHoje);
                $falha = !empty($u['codigo_falha']) ? " O inversor informa falha código {$u['codigo_falha']}." : '';
                $condicoes['PARADA'] = [
                    'chave'  => $parada['inicio'],
                    'titulo' => "{$v['usina']}: geração parada desde " . substr($parada['inicio'], 11, 5),
                    'texto'  => "O inversor {$v['numero_serie']} está gerando menos de 0,5 kW há {$parada['minutos']} minutos em horário de sol.$falha\n"
                              . self::tensaoTexto($u),
                ];
            }
            foreach ($condicoes as $tipo => $c) {
                if ($this->abrir($id, $tipo, $c['chave'], $c['titulo'], $c['texto'], $v, $r)) {
                    $r['enviados']++;
                }
            }
            // Normalização das situações abertas que não estão mais presentes
            foreach (['PARADA', 'SEM_DADOS'] as $tipo) {
                if (isset($condicoes[$tipo])) {
                    continue;
                }
                $s = $this->pdo->prepare('SELECT * FROM alertas WHERE inversor_id = ? AND tipo = ? AND resolvido_em IS NULL');
                $s->execute([$id, $tipo]);
                foreach ($s->fetchAll() as $a) {
                    // só dá como normalizado com evidência: leitura nova gerando
                    $u = $leiturasHoje ? end($leiturasHoje) : null;
                    if (!$u || (float) $u['potencia_w'] < 2000) {
                        continue;
                    }
                    $titulo = "{$v['usina']}: normalizado às " . substr($u['momento'], 11, 5);
                    $texto  = "O inversor {$v['numero_serie']} voltou a gerar (" . number_format($u['potencia_w'] / 1000, 1, ',', '.') . " kW).\n"
                            . 'Situação aberta às ' . date('d/m H:i', strtotime($a['aberto_em'])) . ': ' . $a['titulo'];
                    $envio = $this->enviar($titulo, $texto, $v, $hoje);
                    $this->pdo->prepare('UPDATE alertas SET resolvido_em = ?, envio = CONCAT(COALESCE(envio, \'\'), ?) WHERE id = ?')
                        ->execute([$u['momento'], ' | normalizado: ' . $envio, $a['id']]);
                    $r['normalizados']++;
                }
            }

            // 2) String sem corrente com sol (conector, cabo ou fusível de string): uma vez por string por dia
            if ($hora >= '10:00' && $hora <= '16:30') {
                $uso = SaudeStrings::emUsoNoBanco($this->pdo, $id, $hoje);
                if (count($uso) >= 2) {
                    $diag = SaudeStrings::dia(SaudeStrings::pontosDoDia($this->pdo, $id, $hoje), $uso);
                    foreach ($diag['strings'] as $sn => $x) {
                        if ($x['estado'] !== 'aberta') {
                            continue;
                        }
                        $mppt = SaudeStrings::mpptDaString($sn);
                        if ($this->abrir($id, 'STRING', "S$sn|$hoje", "{$v['usina']}: string $sn sem corrente",
                                "A string $sn (provável MPPT $mppt / PV$mppt no app) do inversor {$v['numero_serie']} ficou cerca de {$x['min_aberta']} min sem corrente hoje, "
                                . "enquanto as outras geravam.\nCausas comuns: conector MC4 solto ou queimado, cabo rompido ou fusível de string. "
                                . "É perda de geração e, se for conector, risco de aquecimento. Peça para o eletricista verificar essa string.", $v, $r, true)) {
                            $r['enviados']++;
                        }
                    }
                }
            }

            // 3) Eventos graves das últimas 3 horas
            $sp = $this->pdo->prepare("SELECT chave FROM alertas WHERE inversor_id = ? AND tipo = 'PARADA' AND aberto_em >= ?");
            $sp->execute([$id, $hoje]);
            $paradas = $sp->fetchAll(PDO::FETCH_COLUMN);
            $s = $this->pdo->prepare(
                "SELECT * FROM inversor_eventos WHERE inversor_id = ? AND inicio >= ?
                 AND (codigo IN ('FALTA_FASE', 'SOBRETENSAO', 'SUBTENSAO', 'FREQUENCIA') OR (origem = 'telemetria' AND codigo LIKE 'F%'))
                 ORDER BY inicio"
            );
            $s->execute([$id, $this->agora->modify('-3 hours')->format('Y-m-d H:i:s')]);
            foreach ($s->fetchAll() as $ev) {
                // falha durante uma parada já avisada: a mensagem da parada já traz o código
                if ($ev['origem'] === 'telemetria' && str_starts_with($ev['codigo'], 'F')) {
                    foreach ($paradas as $ini) {
                        if (abs(strtotime($ev['inicio']) - strtotime($ini)) <= 600) {
                            continue 2;
                        }
                    }
                }
                $g = self::eventoGrave($ev);
                if ($g && $this->abrir($id, $g['tipo'], $ev['codigo'] . '|' . $ev['inicio'], "{$v['usina']}: {$g['titulo']}",
                        $g['texto'] . "\nInício: " . date('d/m H:i', strtotime($ev['inicio']))
                        . ($ev['fim'] ? ' · fim: ' . date('H:i', strtotime($ev['fim'])) : ' · ainda em andamento'), $v, $r, true)) {
                    $r['enviados']++;
                }
            }
        }
        return $r;
    }

    private function leituras(int $inversorId, string $dia): array
    {
        $s = $this->pdo->prepare(
            'SELECT momento, potencia_w, tensao_1, tensao_2, tensao_3, frequencia, status, codigo_falha
             FROM inversor_leituras WHERE inversor_id = ? AND momento >= ? AND momento < ? + INTERVAL 1 DAY ORDER BY momento'
        );
        $s->execute([$inversorId, $dia, $dia]);
        return $s->fetchAll();
    }

    /** Registra e envia, se ainda não existir. $fechado = evento pontual (não espera normalização). */
    private function abrir(int $id, string $tipo, string $chave, string $titulo, string $texto, array $v, array &$r, bool $fechado = false): bool
    {
        $s = $this->pdo->prepare('SELECT 1 FROM alertas WHERE inversor_id = ? AND tipo = ? AND chave = ?');
        $s->execute([$id, $tipo, mb_substr($chave, 0, 80)]);
        if ($s->fetchColumn()) {
            return false;
        }
        $agora = $this->agora->format('Y-m-d H:i:s');
        $envio = $this->enviar("ALERTA: $titulo", $texto, $v, $this->agora->format('Y-m-d'));
        $this->pdo->prepare(
            'INSERT INTO alertas (inversor_id, tipo, chave, titulo, mensagem, aberto_em, resolvido_em, envio) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$id, $tipo, mb_substr($chave, 0, 80), mb_substr($titulo, 0, 200), $texto, $agora, $fechado ? $agora : null, mb_substr($envio, 0, 255)]);
        $r['detalhes'][] = "$tipo {$v['usina']}: $envio";
        return true;
    }

    private function enviar(string $titulo, string $texto, array $v, string $dia): string
    {
        $enviadosHoje = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM alertas WHERE aberto_em >= '" . $this->agora->format('Y-m-d') . "'"
        )->fetchColumn();
        if ($enviadosHoje >= self::LIMITE_DIA) {
            return 'não enviado: limite diário atingido';
        }
        $texto .= "\n\nPainel: " . self::URL_PAINEL . '?' . http_build_query(['dia' => $dia, 'inv' => $v['id']]);
        $res = (new Notificador($this->cfg))->enviar("[GD Brasil Solar] $titulo", $texto);
        return implode(', ', array_map(fn ($k, $x) => "$k: $x", array_keys($res), $res));
    }

    /* ---------- Regras puras (testáveis) ---------- */

    /** Trecho final de leituras abaixo de 0,5 kW que começou no horário de sol e dura 30 min ou mais. */
    public static function paradaAtual(array $leituras): ?array
    {
        if (!$leituras) {
            return null;
        }
        $leituras = array_values($leituras);
        $ini = null;
        for ($i = count($leituras) - 1; $i >= 0; $i--) {
            if ((float) $leituras[$i]['potencia_w'] >= 500) {
                break;
            }
            $ini = $i;
        }
        if ($ini === null) {
            return null;
        }
        $inicio = $leituras[$ini]['momento'];
        $fim    = end($leituras)['momento'];
        $min    = (int) round((strtotime($fim) - strtotime($inicio)) / 60) + 5;
        $h      = substr($inicio, 11, 5);
        if ($h < '08:00' || $h > '15:30' || $min < 30) {
            return null;
        }
        return ['inicio' => $inicio, 'minutos' => $min];
    }

    /** Decide se um evento do monitoramento merece alerta. Devolve [tipo, titulo, texto] ou null. */
    public static function eventoGrave(array $ev): ?array
    {
        $det = json_decode((string) ($ev['detalhes'] ?? ''), true) ?: [];
        $min = $ev['fim'] ? (strtotime($ev['fim']) - strtotime($ev['inicio'])) / 60 : 999;
        switch (true) {
            case $ev['origem'] === 'telemetria' && str_starts_with($ev['codigo'], 'F'):
                if ($min < 15) {
                    return null; // falha curta que o inversor resolveu sozinho: fica só no painel
                }
                $cat = ['rede' => 'rede da distribuidora', 'cc' => 'painéis/isolamento', 'interno' => 'interno do inversor'][$ev['categoria']] ?? 'a investigar';
                return ['tipo' => 'FALHA', 'titulo' => 'inversor em falha (código ' . substr($ev['codigo'], 1) . ')',
                        'texto' => "O inversor informou falha código " . substr($ev['codigo'], 1) . ". Causa provável: $cat."];
            case $ev['codigo'] === 'FALTA_FASE':
                return ['tipo' => 'FALTA_FASE', 'titulo' => 'falta de fase na rede',
                        'texto' => $ev['descricao'] . '. Confira o elo fusível no poste e a proteção de falta de fase da bomba.'];
            case in_array($ev['codigo'], ['SOBRETENSAO', 'SUBTENSAO'], true):
                $nominal = (int) ($det['tensao_nominal'] ?? 380);
                [$baixo, $alto] = MonitorInversores::LIMITES_INVERSOR[$nominal] ?? [0, 9999];
                $noLimite = ($det['tensao_max'] ?? 0) >= $alto || (($det['tensao_min'] ?? 9999) <= $baixo);
                if (!$noLimite) {
                    // Fora da faixa do PRODIST, mas o inversor segue operando: é questão de qualidade
                    // da distribuidora, não de risco ao equipamento. Fica no painel e no resumo diário.
                    return null;
                }
                return ['tipo' => 'TENSAO', 'titulo' => ($ev['codigo'] === 'SOBRETENSAO' ? 'sobretensão' : 'subtensão') . ' no limite de desligamento',
                        'texto' => $ev['descricao'] . ". Chegou ao limite em que o inversor desliga por norma ($baixo/$alto V) e para de gerar."];
            case $ev['codigo'] === 'FREQUENCIA' && ($ev['situacao'] ?? '') === 'critica':
                return ['tipo' => 'FREQUENCIA', 'titulo' => 'frequência da rede fora do limite',
                        'texto' => $ev['descricao'] . '. O inversor desliga abaixo de 57,5 Hz e acima de 62 Hz.'];
        }
        return null;
    }

    private static function tensaoTexto(array $l): string
    {
        $v = array_filter([$l['tensao_1'] ?? null, $l['tensao_2'] ?? null, $l['tensao_3'] ?? null], fn ($x) => $x !== null && $x > 50);
        return $v ? 'Tensão da rede na última leitura: ' . implode(' / ', array_map(fn ($x) => number_format((float) $x, 0, ',', '.'), $v)) . ' V.' : '';
    }
}
