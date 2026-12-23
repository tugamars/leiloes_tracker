-- PostgreSQL 15+ com PostGIS
CREATE EXTENSION IF NOT EXISTS postgis WITH SCHEMA public;
CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public;
CREATE SCHEMA IF NOT EXISTS leiloes;
SET LOCAL search_path = leiloes, public;

CREATE TABLE codigo (
  dominio text NOT NULL, id int NOT NULL, texto text,
  PRIMARY KEY (dominio, id)
);
CREATE TABLE tribunal (
  id bigserial PRIMARY KEY, nome text NOT NULL, comarca text, comarca_codigo text,
  UNIQUE NULLS NOT DISTINCT (nome, comarca_codigo)
);
CREATE TABLE gestor (
  id bigserial PRIMARY KEY, id_origem bigint NOT NULL UNIQUE,
  tipo_id int, tipo text, cedula text
);
CREATE TABLE imovel (
  id bigserial PRIMARY KEY, dicofre char(6), geom geography(Point,4326),
  metodo_ligacao text, confianca numeric(3,2) CHECK (confianca BETWEEN 0 AND 1)
);
CREATE TABLE evento (
  id bigserial PRIMARY KEY,
  referencia text NOT NULL UNIQUE CHECK (referencia ~ '^(LO|NP)[0-9]+$'),
  id_origem bigint, origem_id bigint, verba_id bigint,
  imovel_id bigint REFERENCES imovel,
  modalidade smallint NOT NULL CHECK (modalidade > 0),
  tipo_id int, subtipo_id int, tipologia_id int,
  titulo text, descricao text, observacoes text,
  valor_base numeric(14,2), valor_abertura numeric(14,2), valor_minimo numeric(14,2),
  lance_atual numeric(14,2),
  iva_cobrar boolean, iva_taxa numeric(5,2),
  data_inicio timestamptz, data_fim_inicial timestamptz, data_fim timestamptz,
  iniciado boolean, terminado boolean, cancelado boolean,
  estado text NOT NULL DEFAULT 'por_confirmar' CHECK (estado IN
    ('anunciado','em_curso','em_prorrogacao','encerrado','cancelado','por_confirmar')),
  area_privativa numeric(14,2), area_dependente numeric(14,2), area_total numeric(14,2),
  dicofre char(6), distrito text, concelho text, freguesia text,
  rua text, num_porta text, andar text, codigo_postal text,
  geom geography(Point,4326),
  tribunal_id bigint REFERENCES tribunal, gestor_id bigint REFERENCES gestor,
  processo_hmac bytea, num_executados smallint,
  tem_ficha_completa boolean NOT NULL DEFAULT false,
  cobertura_lances text NOT NULL DEFAULT 'so_final'
    CHECK (cobertura_lances IN ('desde_publicacao','parcial','so_final')),
  hash_listagem bytea, hash_detalhe bytea,
  primeira_observacao timestamptz NOT NULL DEFAULT now(),
  ultima_observacao timestamptz NOT NULL DEFAULT now(),
  extra jsonb NOT NULL DEFAULT '{}'
);
CREATE INDEX ON evento USING gist (geom);
CREATE INDEX ON evento (dicofre, data_fim);
CREATE INDEX ON evento (modalidade, estado, data_fim);
CREATE INDEX ON evento (imovel_id);
CREATE INDEX ON evento USING gin ((coalesce(titulo,'') || ' ' || coalesce(descricao,'')) gin_trgm_ops);

CREATE TABLE registo_predial (
  id bigserial PRIMARY KEY, evento_id bigint NOT NULL REFERENCES evento ON DELETE CASCADE,
  id_origem bigint, numero text, fracao text, dicofre char(6)
);
CREATE TABLE artigo_matricial (
  id bigserial PRIMARY KEY, registo_predial_id bigint NOT NULL REFERENCES registo_predial ON DELETE CASCADE,
  numero text NOT NULL, tipo text, fracao text, dicofre char(6)
);
CREATE INDEX ON artigo_matricial (dicofre, numero, fracao);

CREATE TABLE lance (
  id bigserial PRIMARY KEY, evento_id bigint NOT NULL REFERENCES evento,
  valor numeric(14,2) NOT NULL CHECK (valor > 0),
  lance_id_origem bigint,
  visto_antes_em timestamptz, visto_em timestamptz NOT NULL,
  data_fim timestamptz, submetido_em_inferido timestamptz,
  origem text NOT NULL CHECK (origem IN ('listagem','detalhe','fecho'))
);
CREATE TABLE versao (
  id bigserial PRIMARY KEY, evento_id bigint NOT NULL REFERENCES evento,
  observado_em timestamptz NOT NULL, data_servidor timestamptz,
  hash bytea NOT NULL, diff jsonb NOT NULL, bruto_uri text NOT NULL, parser_versao text NOT NULL
);
CREATE INDEX ON versao (evento_id, observado_em);
CREATE TABLE media (
  id bigserial PRIMARY KEY, evento_id bigint NOT NULL REFERENCES evento ON DELETE CASCADE,
  caminho text NOT NULL, miniatura text, legenda text, ordem int NOT NULL,
  sha256 bytea, ficheiro_uri text, descarregado_em timestamptz,
  removido_em timestamptz,
  UNIQUE (evento_id, caminho)
);
CREATE TABLE atributo (
  evento_id bigint NOT NULL REFERENCES evento ON DELETE CASCADE,
  chave text NOT NULL, valor text NOT NULL, evidencia text,
  extrator_versao text NOT NULL, confianca numeric(3,2),
  PRIMARY KEY (evento_id, chave, extrator_versao)
);
CREATE TABLE tarefa (
  id bigserial PRIMARY KEY, tipo text NOT NULL, chave text NOT NULL,
  prioridade smallint NOT NULL, executar_em timestamptz NOT NULL,
  tentativas smallint NOT NULL DEFAULT 0, bloqueada_ate timestamptz, ultimo_erro text,
  UNIQUE (tipo, chave)
);
CREATE INDEX ON tarefa (prioridade, executar_em);
CREATE TABLE pedido (
  id bigserial PRIMARY KEY, url text NOT NULL, iniciado_em timestamptz NOT NULL,
  duracao_ms int, http smallint, erro text, bytes int
);
CREATE TABLE referencia_mercado (
  dicofre text NOT NULL, periodo text NOT NULL, tipologia text NOT NULL DEFAULT 'total',
  valor_m2 numeric(10,2) NOT NULL, fonte text NOT NULL,
  PRIMARY KEY (dicofre, periodo, tipologia, fonte)
);

ALTER TABLE evento
  ADD COLUMN latitude numeric(10,7),
  ADD COLUMN longitude numeric(10,7),
  ADD COLUMN resultado text,
  ADD COLUMN ligacao_manual boolean NOT NULL DEFAULT false,
  ADD COLUMN lance_id_origem bigint,
  ADD COLUMN ultima_listagem timestamptz,
  ADD COLUMN ultimo_detalhe timestamptz,
  ADD COLUMN ultimo_fecho timestamptz,
  ADD COLUMN saida_em timestamptz;
ALTER TABLE tarefa ADD COLUMN atualizada_em timestamptz NOT NULL DEFAULT now();
CREATE INDEX ON evento (data_fim DESC NULLS LAST, id DESC) WHERE tipo_id = 1;
CREATE INDEX ON evento (valor_base DESC NULLS LAST, id DESC) WHERE tipo_id = 1;
CREATE INDEX ON evento (dicofre bpchar_pattern_ops) WHERE tipo_id = 1;
CREATE INDEX ON evento (latitude, longitude) WHERE tipo_id = 1;
CREATE INDEX ON registo_predial (evento_id);
CREATE INDEX ON registo_predial (dicofre, numero, fracao);
CREATE INDEX ON artigo_matricial (registo_predial_id);
CREATE INDEX ON lance (evento_id, visto_em, id);
CREATE INDEX ON pedido (iniciado_em);
CREATE INDEX ON tarefa (executar_em) WHERE ultimo_erro IS NOT NULL;

CREATE TABLE alerta (
  id bigserial PRIMARY KEY, tipo text NOT NULL, chave text NOT NULL, detalhe text NOT NULL,
  ocorrencias int NOT NULL DEFAULT 1, primeira_ocorrencia timestamptz NOT NULL DEFAULT now(),
  ultima_ocorrencia timestamptz NOT NULL DEFAULT now(), resolvido_em timestamptz,
  UNIQUE (tipo, chave)
);
CREATE TABLE varrimento (
  id bigserial PRIMARY KEY, iniciado_em timestamptz NOT NULL, terminado_em timestamptz,
  total int, vistos int NOT NULL DEFAULT 0, erro text
);
CREATE TABLE arquivo (
  id bigserial PRIMARY KEY, origem text NOT NULL, referencia text NOT NULL,
  observado_em timestamptz NOT NULL, uri text NOT NULL
);
CREATE TABLE ligacao_candidata (
  id bigserial PRIMARY KEY, evento_id bigint NOT NULL REFERENCES evento ON DELETE CASCADE,
  imovel_id bigint NOT NULL REFERENCES imovel ON DELETE CASCADE,
  metodo text NOT NULL, confianca numeric(3,2) NOT NULL CHECK (confianca BETWEEN 0 AND 1),
  estado text NOT NULL DEFAULT 'pendente', UNIQUE (evento_id, imovel_id)
);
CREATE TABLE territorio (
  dicofre char(6) PRIMARY KEY, distrito text NOT NULL, concelho text NOT NULL, freguesia text NOT NULL,
  geom geometry(MultiPolygon,4326)
);
CREATE INDEX ON territorio USING gist (geom);
CREATE TABLE onus (
  id bigserial PRIMARY KEY, evento_id bigint NOT NULL REFERENCES evento ON DELETE CASCADE, bruto jsonb NOT NULL
);
CREATE TABLE anexo (
  id bigserial PRIMARY KEY, evento_id bigint NOT NULL REFERENCES evento ON DELETE CASCADE, bruto jsonb NOT NULL
);
CREATE TABLE visita (
  id bigserial PRIMARY KEY, evento_id bigint NOT NULL REFERENCES evento ON DELETE CASCADE, bruto jsonb NOT NULL
);
