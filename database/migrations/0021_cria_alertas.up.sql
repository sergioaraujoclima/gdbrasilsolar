-- Alertas graves enviados (e-mail/WhatsApp). Cada situação é avisada uma vez;
-- paradas e falta de comunicação também avisam quando normalizam.
CREATE TABLE alertas (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    inversor_id   INT UNSIGNED NOT NULL,
    tipo          VARCHAR(20)  NOT NULL COMMENT 'PARADA | SEM_DADOS | FALHA | FALTA_FASE | TENSAO | FREQUENCIA',
    chave         VARCHAR(80)  NOT NULL COMMENT 'identifica a ocorrência, para não avisar duas vezes',
    titulo        VARCHAR(200) NOT NULL,
    mensagem      TEXT         NOT NULL,
    aberto_em     DATETIME     NOT NULL COMMENT 'hora local',
    resolvido_em  DATETIME     NULL,
    envio         VARCHAR(255) NULL COMMENT 'resultado do envio por canal',
    criado_em     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_alertas (inversor_id, tipo, chave),
    KEY ix_alertas_aberto (aberto_em),
    CONSTRAINT fk_alertas_inversor FOREIGN KEY (inversor_id) REFERENCES inversores (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
