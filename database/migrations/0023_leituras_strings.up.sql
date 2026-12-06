-- Lado CC (placas) a cada leitura: tensão/corrente por MPPT e por string, isolamento e avisos de string.
-- pv: JSON {"m": {"1": [V, A], ...}, "s": {"1": [V, A], ...}, "av": {"strBreak": n, ...}} (só entradas com valor).
ALTER TABLE inversor_leituras
    ADD COLUMN pv         TEXT          NULL AFTER codigo_falha,
    ADD COLUMN isolamento DECIMAL(10,1) NULL AFTER pv;

-- Placas por string, para o desenho do painel (vazio = estimado pela potência da usina).
ALTER TABLE inversores
    ADD COLUMN modulos_por_string SMALLINT NULL AFTER datalogger;
