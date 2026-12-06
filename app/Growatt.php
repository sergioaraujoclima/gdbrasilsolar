<?php
/**
 * Cliente da API pública da Growatt (OpenAPI v1), a mesma do token gerado
 * no ShinePhone. O token vem de config/config.php.
 *
 * A API tem limite de frequência: evite chamar o mesmo endpoint mais de
 * uma vez a cada poucos minutos.
 */
class Growatt
{
    private string $baseUrl;
    private string $token;

    public function __construct(string $baseUrl, string $token)
    {
        $this->baseUrl = rtrim($baseUrl ?: 'https://openapi.growatt.com/v1', '/');
        $this->token   = $token;
        if ($this->token === '') {
            throw new RuntimeException('Token da Growatt não configurado');
        }
    }

    /**
     * Faz um GET e devolve ['http' => int, 'json' => array|null].
     */
    public function get(string $caminho, array $parametros = []): array
    {
        $url = $this->baseUrl . '/' . ltrim($caminho, '/');
        if ($parametros) {
            $url .= '?' . http_build_query($parametros);
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => ['token: ' . $this->token, 'Accept: application/json'],
        ]);
        $corpo = curl_exec($ch);
        if ($corpo === false) {
            $erro = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException('Falha de rede: ' . $erro);
        }
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['http' => $http, 'json' => json_decode($corpo, true)];
    }

    /**
     * GET que já valida a resposta e devolve só o conteúdo de "data".
     * Lança GrowattErro quando a API recusa (token, limite de frequência...).
     */
    public function dados(string $caminho, array $parametros = []): array
    {
        $r = $this->get($caminho, $parametros);
        if (($r['json']['error_code'] ?? null) === 10012) {
            // "error_frequently_access": a API pede intervalo entre chamadas; tenta mais uma vez
            usleep(3000000);
            $r = $this->get($caminho, $parametros);
        }
        $j = $r['json'];
        if ($r['http'] !== 200 || !is_array($j) || ($j['error_code'] ?? null) !== 0) {
            $codigo = is_array($j) ? ($j['error_code'] ?? '?') : '?';
            $msg    = is_array($j) ? ($j['error_msg'] ?? '') : 'resposta não é JSON';
            throw new GrowattErro("Growatt HTTP {$r['http']}, error_code $codigo: $msg");
        }
        return is_array($j['data'] ?? null) ? $j['data'] : [];
    }

    /** Lista as usinas da conta (resposta crua, usada no teste de conexão). */
    public function listarUsinas(): array
    {
        return $this->get('plant/list');
    }

    /** Todas as usinas da conta, percorrendo as páginas. */
    public function usinas(): array
    {
        $todas = [];
        for ($pagina = 1; $pagina <= 50; $pagina++) {
            $d      = $this->dados('plant/list', ['page' => $pagina, 'perpage' => 100]);
            $lote   = $d['plants'] ?? [];
            $todas  = array_merge($todas, $lote);
            if (!$lote || count($todas) >= (int) ($d['count'] ?? 0)) {
                break;
            }
        }
        return $todas;
    }

    /**
     * Energia gerada por dia (kWh) entre duas datas, no máximo 7 dias por
     * chamada (limite da API). Devolve ['AAAA-MM-DD' => kWh].
     */
    public function energiaDiaria(string $idUsina, string $inicio, string $fim): array
    {
        $d = $this->dados('plant/energy', [
            'plant_id'   => $idUsina,
            'start_date' => $inicio,
            'end_date'   => $fim,
            'time_unit'  => 'day',
            'page'       => 1,
            'perpage'    => 100,
        ]);
        $dias = [];
        foreach ($d['energys'] ?? [] as $item) {
            $data = substr((string) ($item['date'] ?? ''), 0, 10);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) && is_numeric($item['energy'] ?? null)) {
                $dias[$data] = (float) $item['energy'];
            }
        }
        return $dias;
    }

    /* ---------- Monitoramento (equipamentos, alarmes e telemetria) ---------- */

    /** Equipamentos de uma usina (inversores, dataloggers...). */
    public function dispositivos(string $idUsina): array
    {
        $d = $this->dados('device/list', ['plant_id' => $idUsina, 'page' => 1, 'perpage' => 100]);
        return $d['devices'] ?? [];
    }

    /** Rotas de monitoramento (alarmes e leituras confirmadas pelo diagnóstico do deploy para a linha MAX). */
    public const ROTAS = [
        'alarmes'    => 'device/inverter/alarm',
        'leituras'   => 'device/inverter/data',
        'tempo_real' => 'device/inverter/last_new_data',
    ];

    /**
     * Última leitura do inversor (tempo real), ou null se a API não tiver.
     * A resposta pode vir direto em "data" ou dentro de um subobjeto (ex.: "max").
     */
    public function ultimaLeitura(string $serie): ?array
    {
        $d = $this->dados(self::ROTAS['tempo_real'], ['device_sn' => $serie]);
        return self::pontoTempoReal($d);
    }

    /** Acha o ponto com horário dentro da resposta de tempo real (função pura, testável). */
    public static function pontoTempoReal(array $d): ?array
    {
        $temHorario = fn (array $x) => isset($x['time']) || isset($x['calendar']) || isset($x['timeCalendar']);
        if ($temHorario($d)) {
            return $d;
        }
        foreach ($d as $v) {
            if (is_array($v) && $temHorario($v)) {
                return $v;
            }
        }
        return null;
    }

    /**
     * Energia gerada por mês (kWh) de um ano inteiro. Devolve ['AAAA-MM' => kWh].
     * Usada para conferir se a geração diária gravada no banco está completa.
     */
    public function energiaMensal(string $idUsina, int $ano): array
    {
        $d = $this->dados('plant/energy', [
            'plant_id'   => $idUsina,
            'start_date' => sprintf('%04d-01-01', $ano), // a API recusa AAAA-MM (erro 10004)
            'end_date'   => sprintf('%04d-12-31', $ano),
            'time_unit'  => 'month',
            'page'       => 1,
            'perpage'    => 100,
        ]);
        $meses = [];
        foreach ($d['energys'] ?? [] as $item) {
            $mes = substr((string) ($item['date'] ?? ''), 0, 7);
            if (preg_match('/^\d{4}-\d{2}$/', $mes) && is_numeric($item['energy'] ?? null)) {
                $meses[$mes] = (float) $item['energy'];
            }
        }
        return $meses;
    }

    /** Log de alarmes do inversor em um dia (a API exige a data). */
    public function alarmes(string $serie, string $data): array
    {
        $d = $this->dados(self::ROTAS['alarmes'], [
            'device_sn' => $serie, 'date' => $data, 'start_date' => $data, 'end_date' => $data,
            'page' => 1, 'perpage' => 100,
        ]);
        return $d['alarms'] ?? $d['datas'] ?? [];
    }

    /**
     * Telemetria de um dia (pontos de 5 minutos, com potência, tensões,
     * frequência, status e códigos de aviso/falha). Percorre as páginas.
     */
    public function leiturasDoDia(string $serie, string $data): array
    {
        $param  = ['device_sn' => $serie, 'start_date' => $data, 'end_date' => $data,
                   'timezone_id' => 'America/Sao_Paulo', 'page' => 1, 'perpage' => 100];
        $d      = $this->dados(self::ROTAS['leituras'], $param);
        $pontos = $d['datas'] ?? [];
        for ($pagina = 2; $pagina <= 6 && count($d['datas'] ?? []) >= 100; $pagina++) {
            usleep(1000000);
            $d      = $this->dados(self::ROTAS['leituras'], ['page' => $pagina] + $param);
            $pontos = array_merge($pontos, $d['datas'] ?? []);
        }
        return $pontos;
    }
}

class GrowattErro extends RuntimeException
{
}
