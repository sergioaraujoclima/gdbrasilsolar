-- Leituras do visor do medidor feitas no local (foto do relógio), para conferir
-- a fatura: injeção (código 103/55) que a fatura não mostra, consumo por posto
-- e a constante de multiplicação dos TCs.
CREATE TABLE leituras_medidor (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    unidade_id  INT UNSIGNED  NOT NULL,
    momento     DATETIME      NOT NULL COMMENT 'hora local da leitura',
    grandeza    VARCHAR(20)   NOT NULL COMMENT 'total | ponta | fora_ponta | reservado | injetada',
    codigo      VARCHAR(10)   NULL COMMENT 'código mostrado no visor (ex.: 03, 04, 08, 55)',
    valor       DECIMAL(14,3) NOT NULL COMMENT 'leitura com as casas decimais da fatura',
    digitado    VARCHAR(30)   NULL COMMENT 'como foi digitado (dígitos do visor)',
    constante   DECIMAL(12,5) NOT NULL DEFAULT 1,
    usuario_id  INT UNSIGNED  NULL,
    criado_em   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_leituras_medidor (unidade_id, momento, grandeza),
    KEY ix_leituras_medidor_momento (unidade_id, momento),
    CONSTRAINT fk_leituras_medidor_uc FOREIGN KEY (unidade_id) REFERENCES unidades_consumidoras (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
