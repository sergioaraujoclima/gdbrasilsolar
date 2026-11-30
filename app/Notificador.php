<?php
/**
 * Envia avisos por e-mail, WhatsApp e webhook.
 *
 * Configuração (config/config.php, gerado no deploy a partir dos secrets do GitHub;
 * o repositório é público, então destinatários e senhas nunca ficam no código):
 *   alerta_emails      e-mails separados por vírgula
 *   smtp_host, smtp_port, smtp_user, smtp_pass   SMTP autenticado (recomendado);
 *                      sem smtp_host usa a função mail() da hospedagem
 *   alerta_remetente   endereço do remetente (padrão: o smtp_user ou alertas@gdbrasilsolar.com.br)
 *   whatsapp_meta_token, whatsapp_meta_phone_id, whatsapp_destinos   WhatsApp oficial (Cloud API da Meta):
 *                      token permanente de usuário do sistema, ID do número remetente e números de destino
 *                      (com país e DDD, separados por vírgula); whatsapp_template (padrão alerta_usina, pt_BR)
 *   whatsapp_telefone, whatsapp_apikey   WhatsApp pelo CallMeBot (gratuito, uso pessoal)
 *   alerta_webhook     URL que recebe um POST em JSON (ex.: um assistente de WhatsApp próprio)
 */
class Notificador
{
    public function __construct(private array $cfg)
    {
    }

    /** Envia por todos os canais configurados. Devolve ['email' => 'ok'|erro, ...]. */
    public function enviar(string $titulo, string $texto): array
    {
        $r = [];
        $emails = array_filter(array_map('trim', explode(',', (string) ($this->cfg['alerta_emails'] ?? ''))));
        if ($emails) {
            try {
                $this->email($emails, $titulo, $texto);
                $r['email'] = 'ok';
            } catch (Throwable $e) {
                $r['email'] = 'erro: ' . $e->getMessage();
            }
        }
        if (!empty($this->cfg['whatsapp_meta_token']) && !empty($this->cfg['whatsapp_meta_phone_id'])) {
            $falhas = [];
            foreach (array_filter(array_map('trim', explode(',', (string) ($this->cfg['whatsapp_destinos'] ?? '')))) as $destino) {
                try {
                    $this->whatsappMeta($destino, $titulo, $texto);
                } catch (Throwable $e) {
                    $falhas[] = substr(preg_replace('/\D/', '', $destino), -4) . ': ' . $e->getMessage();
                }
            }
            $r['whatsapp'] = $falhas ? 'erro: ' . implode('; ', $falhas) : 'ok';
        }
        if (!empty($this->cfg['whatsapp_telefone']) && !empty($this->cfg['whatsapp_apikey'])) {
            try {
                $this->whatsapp("*$titulo*\n\n$texto");
                $r['whatsapp'] = 'ok';
            } catch (Throwable $e) {
                $r['whatsapp'] = 'erro: ' . $e->getMessage();
            }
        }
        if (!empty($this->cfg['alerta_webhook'])) {
            try {
                $this->webhook($titulo, $texto);
                $r['webhook'] = 'ok';
            } catch (Throwable $e) {
                $r['webhook'] = 'erro: ' . $e->getMessage();
            }
        }
        return $r ?: ['nenhum' => 'nenhum canal configurado'];
    }

    /* ---------- E-mail ---------- */

    private function remetente(): string
    {
        return (string) (($this->cfg['alerta_remetente'] ?? '') ?: (($this->cfg['smtp_user'] ?? '') ?: 'alertas@gdbrasilsolar.com.br'));
    }

    private function email(array $para, string $titulo, string $texto): void
    {
        $de      = $this->remetente();
        $assunto = '=?UTF-8?B?' . base64_encode($titulo) . '?=';
        $corpo   = chunk_split(base64_encode($texto));
        $cab     = [
            'From: =?UTF-8?B?' . base64_encode('GD Brasil Solar') . "?= <$de>",
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'X-Mailer: GD Brasil Solar',
        ];

        if (empty($this->cfg['smtp_host'])) {
            if (!mail(implode(', ', $para), $assunto, $corpo, implode("\r\n", $cab), '-f' . $de)) {
                throw new RuntimeException('mail() recusou o envio');
            }
            return;
        }

        $mensagem = implode("\r\n", [...$cab,
            'To: ' . implode(', ', $para),
            'Subject: ' . $assunto,
            'Date: ' . date('r'),
            'Message-ID: <' . bin2hex(random_bytes(8)) . '@gdbrasilsolar.com.br>',
        ]) . "\r\n\r\n" . $corpo;
        $this->smtp($de, $para, $mensagem);
    }

    /** Cliente SMTP mínimo: SSL direto (porta 465), STARTTLS (587) ou sem criptografia (outras), com AUTH LOGIN. */
    private function smtp(string $de, array $para, string $mensagem): void
    {
        $host  = (string) $this->cfg['smtp_host'];
        $porta = (int) ($this->cfg['smtp_port'] ?? 465);
        $ssl   = $porta === 465;
        $s = @stream_socket_client(($ssl ? 'ssl://' : 'tcp://') . "$host:$porta", $errno, $errstr, 15);
        if (!$s) {
            throw new RuntimeException("SMTP $host:$porta: $errstr");
        }
        stream_set_timeout($s, 15);
        $ler = function (string $esperado) use ($s): string {
            $resp = '';
            while (($linha = fgets($s, 515)) !== false) {
                $resp .= $linha;
                if (isset($linha[3]) && $linha[3] === ' ') {
                    break;
                }
            }
            if (!str_starts_with($resp, $esperado)) {
                throw new RuntimeException('SMTP: ' . trim($resp));
            }
            return $resp;
        };
        $cmd = function (string $c, string $esperado) use ($s, $ler): string {
            fwrite($s, $c . "\r\n");
            return $ler($esperado);
        };
        try {
            $ler('220');
            $cmd('EHLO gdbrasilsolar.com.br', '250');
            if ($porta === 587) {
                $cmd('STARTTLS', '220');
                if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('SMTP: falha no STARTTLS');
                }
                $cmd('EHLO gdbrasilsolar.com.br', '250');
            }
            if (!empty($this->cfg['smtp_user'])) {
                $cmd('AUTH LOGIN', '334');
                $cmd(base64_encode((string) $this->cfg['smtp_user']), '334');
                $cmd(base64_encode((string) ($this->cfg['smtp_pass'] ?? '')), '235');
            }
            $cmd("MAIL FROM:<$de>", '250');
            foreach ($para as $p) {
                $cmd("RCPT TO:<$p>", '25');
            }
            $cmd('DATA', '354');
            $cmd(preg_replace('/^\./m', '..', $mensagem) . "\r\n.", '250');
            $cmd('QUIT', '221');
        } finally {
            fclose($s);
        }
    }

    /* ---------- WhatsApp (CallMeBot) e webhook ---------- */

    private function whatsapp(string $texto): void
    {
        $url = 'https://api.callmebot.com/whatsapp.php?' . http_build_query([
            'phone'  => preg_replace('/\D/', '', (string) $this->cfg['whatsapp_telefone']),
            'text'   => mb_substr($texto, 0, 1500),
            'apikey' => (string) $this->cfg['whatsapp_apikey'],
        ]);
        $this->http($url);
    }

    /**
     * WhatsApp oficial (Cloud API). Mensagem iniciada pela empresa exige modelo aprovado:
     * o modelo "alerta_usina" (Utilidade, pt_BR) tem um texto fixo com uma variável {{1}},
     * que recebe o alerta numa linha só (a Meta não aceita quebra de linha em variável).
     */
    private function whatsappMeta(string $destino, string $titulo, string $texto): void
    {
        $linha = preg_replace('/\s+/', ' ', str_replace('[GD Brasil Solar] ', '', $titulo) . ' — ' . $texto);
        $linha = preg_replace('/ ?Painel: https?:\S+/', '', $linha);
        $versao = (string) (($this->cfg['whatsapp_meta_versao'] ?? '') ?: 'v24.0');
        $this->http(
            rtrim((string) (($this->cfg['whatsapp_meta_base'] ?? '') ?: 'https://graph.facebook.com'), '/') . "/$versao/" . rawurlencode((string) $this->cfg['whatsapp_meta_phone_id']) . '/messages',
            json_encode([
                'messaging_product' => 'whatsapp',
                'to'       => preg_replace('/\D/', '', $destino),
                'type'     => 'template',
                'template' => [
                    'name'       => (string) (($this->cfg['whatsapp_template'] ?? '') ?: 'alerta_usina'),
                    'language'   => ['code' => 'pt_BR'],
                    'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => mb_substr(trim($linha), 0, 900)]]]],
                ],
            ], JSON_UNESCAPED_UNICODE),
            ['Authorization: Bearer ' . $this->cfg['whatsapp_meta_token']]
        );
    }

    private function webhook(string $titulo, string $texto): void
    {
        $this->http((string) $this->cfg['alerta_webhook'], json_encode(
            ['origem' => 'gdbrasilsolar', 'titulo' => $titulo, 'texto' => $texto], JSON_UNESCAPED_UNICODE
        ));
    }

    private function http(string $url, ?string $json = null, array $cabecalhos = []): void
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
        if ($json !== null) {
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', ...$cabecalhos]]);
        }
        $corpo = curl_exec($ch);
        $http  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $erro  = curl_error($ch);
        curl_close($ch);
        if ($corpo === false || $http >= 400) {
            $j = json_decode((string) $corpo, true);
            $msg = $j['error']['message'] ?? mb_substr(strip_tags((string) $corpo), 0, 80);
            throw new RuntimeException("HTTP $http " . ($erro ?: $msg));
        }
    }
}
