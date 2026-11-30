-- Monitoramento de segurança dos inversores.
-- inversores: cada equipamento das usinas (vem da lista de dispositivos do fabricante).
-- inversor_leituras: telemetria de 5 em 5 minutos (potência, tensão e frequência da rede, temperatura), em hora local.
-- inversor_eventos: alarmes do log do fabricante e eventos detectados pelo sistema (quedas bruscas, tensão fora da faixa).
CREATE TABLE inversores (
    id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
    usina_id           INT UNSIGNED NOT NULL,
    fabricante         VARCHAR(30)  NOT NULL,
    numero_serie       VARCHAR(40)  NOT NULL,
    modelo             VARCHAR(60)  NULL,
    tipo               VARCHAR(20)  NULL COMMENT 'tipo do dispositivo no fabricante',
    datalogger         VARCHAR(40)  NULL,
    ultima_comunicacao DATETIME     NULL COMMENT 'hora local informada pelo fabricante',
    status_atual       LONGTEXT     NULL COMMENT 'JSON do último dado em tempo real',
    endpoints          VARCHAR(255) NULL COMMENT 'rotas da API que responderam para este equipamento',
    dados_brutos       LONGTEXT     NULL,
    ultimo_erro        VARCHAR(255) NULL,
    sincronizado_em    DATETIME     NULL COMMENT 'UTC, última atualização da lista de equipamentos',
    monitorado_em      DATETIME     NULL COMMENT 'UTC, último ciclo de alarmes e telemetria',
    ativo              TINYINT(1)   NOT NULL DEFAULT 1,
    criado_em          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_inversores_serie (fabricante, numero_serie),
    KEY ix_inversores_usina (usina_id),
    CONSTRAINT fk_inversores_usina FOREIGN KEY (usina_id) REFERENCES usinas (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inversor_leituras (
    inversor_id     INT UNSIGNED  NOT NULL,
    momento         DATETIME      NOT NULL COMMENT 'hora local',
    potencia_w      DECIMAL(10,1) NULL,
    tensao_1        DECIMAL(6,1)  NULL,
    tensao_2        DECIMAL(6,1)  NULL,
    tensao_3        DECIMAL(6,1)  NULL,
    frequencia      DECIMAL(5,2)  NULL,
    temperatura     DECIMAL(5,1)  NULL,
    energia_dia_kwh DECIMAL(10,2) NULL,
    PRIMARY KEY (inversor_id, momento),
    CONSTRAINT fk_leituras_inversor FOREIGN KEY (inversor_id) REFERENCES inversores (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inversor_eventos (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    inversor_id INT UNSIGNED NOT NULL,
    origem      VARCHAR(12)  NOT NULL COMMENT 'fabricante | analise',
    codigo      VARCHAR(40)  NOT NULL,
    descricao   VARCHAR(255) NULL,
    categoria   VARCHAR(20)  NOT NULL DEFAULT 'outro' COMMENT 'rede | cc | interno | outro',
    inicio      DATETIME     NOT NULL COMMENT 'hora local',
    fim         DATETIME     NULL,
    situacao    VARCHAR(30)  NULL,
    detalhes    TEXT         NULL COMMENT 'JSON',
    criado_em   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_eventos (inversor_id, origem, codigo, inicio),
    KEY ix_eventos_inicio (inicio),
    CONSTRAINT fk_eventos_inversor FOREIGN KEY (inversor_id) REFERENCES inversores (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
