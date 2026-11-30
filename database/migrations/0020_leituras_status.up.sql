-- Status e códigos que o inversor informa a cada leitura (status Growatt: 0 aguardando, 1 normal, 3 falha).
ALTER TABLE inversor_leituras
    ADD COLUMN status       SMALLINT NULL AFTER energia_dia_kwh,
    ADD COLUMN codigo_aviso INT      NULL AFTER status,
    ADD COLUMN codigo_falha INT      NULL AFTER codigo_aviso;
