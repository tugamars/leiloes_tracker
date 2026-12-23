SET search_path = leiloes, public;

CREATE VIEW v_evento_metricas AS
SELECT e.*,
  EXISTS (SELECT 1 FROM atributo a WHERE a.evento_id=e.id AND a.chave='quota_parte') AS quota_parte,
  e.lance_atual / NULLIF(e.valor_base,0)           AS racio_base,
  e.lance_atual / NULLIF(e.valor_minimo,0) - 1     AS premio_minimo,
  e.lance_atual / NULLIF(COALESCE(NULLIF(e.area_privativa,0), NULLIF(e.area_total,0)),0) AS preco_m2,
  CASE WHEN NULLIF(e.area_privativa,0) IS NOT NULL THEN 'privativa' ELSE 'total' END AS base_area,
  EXTRACT(EPOCH FROM (e.data_fim - e.data_fim_inicial))/60 AS prorrogacao_min,
  CASE
    WHEN e.estado <> 'encerrado' THEN NULL
    WHEN e.lance_atual IS NULL THEN 'sem_lance'
    WHEN e.valor_minimo IS NULL THEN 'desconhecido'
    WHEN e.lance_atual < e.valor_minimo THEN 'abaixo_minimo'
    ELSE 'igual_ou_acima_minimo'
  END AS resultado
FROM evento e;

CREATE VIEW v_resumo_concelho AS
SELECT distrito, concelho, modalidade, date_trunc('quarter', data_fim) AS trimestre,
  count(*) AS n,
  percentile_cont(0.5) WITHIN GROUP (ORDER BY racio_base) AS mediana_racio_base,
  avg((resultado='sem_lance')::int) AS taxa_sem_lance
FROM v_evento_metricas
WHERE estado='encerrado' AND tem_ficha_completa AND NOT quota_parte
GROUP BY 1,2,3,4
HAVING count(*) >= 5;
