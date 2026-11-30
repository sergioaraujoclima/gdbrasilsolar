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

    /**
     * Tenta as rotas na ordem e devolve [rota, data] da primeira que responder.
     * A Growatt tem rotas diferentes conforme a linha do inversor (comum ou MAX);
     * quando uma recusa, tenta a próxima.
     */
    public function primeiraQueResponde(array $rotas, array $parametros): array
    {
        $ultimo = null;
        foreach ($rotas as $rota) {
            try {
                return [$rota, $this->dados($rota, $parametros)];
            } catch (GrowattErro $e) {
                $ultimo = $e;
                usleep(500000);
            }
        }
        throw $ultimo ?? new GrowattErro('nenhuma rota informada');
    }

    /** Rotas a tentar para cada tipo de consulta (a primeira é a documentada para inversores comuns). */
    public const ROTAS = [
        'alarmes'  => ['device/inverter/alarm', 'device/max/max_alarm_data'],
        'leituras' => ['device/inverter/data', 'device/max/max_data'],
        'agora'    => ['device/inverter/last_new_data', 'device/max/max_last_data'],
    ];

    private static function rotas(string $tipo, ?string $preferida): array
    {
        $rotas = self::ROTAS[$tipo];
        if ($preferida && in_array($preferida, $rotas, true)) {
            $rotas = array_values(array_unique([$preferida, ...$rotas]));
        }
        return $rotas;
    }

    /** Log de alarmes do inversor. Devolve [rota, lista de alarmes]. */
    public function alarmes(string $serie, ?string $rotaPreferida = null): array
    {
        [$rota, $d] = $this->primeiraQueResponde(
            self::rotas('alarmes', $rotaPreferida),
            ['device_sn' => $serie, 'max_sn' => $serie, 'page' => 1, 'perpage' => 100]
        );
        return [$rota, $d['alarms'] ?? $d['datas'] ?? $d['alarm'] ?? []];
    }

    /**
     * Telemetria de um dia (pontos de ~5 minutos). Percorre as páginas.
     * Devolve [rota, lista de pontos].
     */
    public function leiturasDoDia(string $serie, string $data, ?string $rotaPreferida = null): array
    {
        $param = ['device_sn' => $serie, 'max_sn' => $serie, 'start_date' => $data, 'end_date' => $data,
                  'timezone_id' => 'America/Sao_Paulo', 'page' => 1, 'perpage' => 100];
        [$rota, $d] = $this->primeiraQueResponde(self::rotas('leituras', $rotaPreferida), $param);
        $pontos = $d['datas'] ?? [];
        for ($pagina = 2; $pagina <= 6 && count($d['datas'] ?? []) >= 100; $pagina++) {
            usleep(800000);
            $d      = $this->dados($rota, ['page' => $pagina] + $param);
            $pontos = array_merge($pontos, $d['datas'] ?? []);
        }
        return [$rota, $pontos];
    }

    /** Último dado em tempo real (status, código de aviso/falha). Devolve [rota, data]. */
    public function agora(string $serie, ?string $rotaPreferida = null): array
    {
        return $this->primeiraQueResponde(
            self::rotas('agora', $rotaPreferida),
            ['device_sn' => $serie, 'max_sn' => $serie]
        );
    }
}

class GrowattErro extends RuntimeException
{
}
