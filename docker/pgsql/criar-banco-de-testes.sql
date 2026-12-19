-- Roda so na primeira subida do volume (docker-entrypoint-initdb.d).
-- A suite usa um banco proprio para nunca tocar nos dados de desenvolvimento.
CREATE DATABASE meu_negocio_testes OWNER meu_negocio;
