CREATE VIEW v_evento_metricas AS
SELECT e.*,
  flags.quota_parte, flags.lote,
  e.lance_atual / NULLIF(e.valor_base, 0) AS racio_base,
  e.lance_atual / NULLIF(e.valor_minimo, 0) - 1 AS premio_minimo,
  CASE WHEN NOT flags.quota_parte AND NOT flags.lote
    THEN e.lance_atual / COALESCE(NULLIF(e.area_privativa, 0), NULLIF(e.area_total, 0)) END AS preco_m2,
  CASE WHEN e.area_privativa > 0 THEN 'privativa' WHEN e.area_total > 0 THEN 'total' END AS base_area,
  CASE WHEN e.modalidade = 1 THEN EXTRACT(EPOCH FROM (e.data_fim - e.data_fim_inicial))/60 END AS prorrogacao_min
FROM evento e
CROSS JOIN LATERAL (
  SELECT coalesce(bool_or(chave = 'quota_parte'), false) AS quota_parte,
         coalesce(bool_or(chave = 'lote'), false) AS lote
  FROM atributo WHERE evento_id = e.id
) flags;

CREATE VIEW v_resumo_concelho AS
SELECT distrito, concelho, modalidade, date_trunc('quarter', data_fim AT TIME ZONE 'Europe/Lisbon') AS trimestre,
  count(*) AS n,
  percentile_cont(0.5) WITHIN GROUP (ORDER BY racio_base) FILTER (WHERE NOT quota_parte AND NOT lote) AS mediana_racio_base,
  avg((lance_atual IS NULL)::int) AS taxa_sem_lance
FROM v_evento_metricas
WHERE tipo_id = 1 AND estado = 'encerrado' AND tem_ficha_completa
GROUP BY 1, 2, 3, 4
HAVING count(*) >= 5;
