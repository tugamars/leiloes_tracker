# 05. Recolha

Parâmetros em config/collector.yaml.

## Tarefas
| Tipo | Gatilho | Prioridade | Ação |
| --- | --- | :-: | --- |
| fecho | ≤ 5 min do fim ou prorrogação | 0 | Detalhe a cada 10 s |
| ultima_hora | ≤ 60 min | 1 | Detalhe a cada 60 s |
| final | Saiu da listagem ou `terminado` | 2 | Detalhe: imediato, +1 h, +24 h, +7 d |
| varrimento | A cada 5 min | 3 | 84 pedidos de listagem |
| detalhe_novo | Referência nova ou hash diferente | 4 | Ficha completa |
| detalhe_rotina | A cada 24 h | 5 | Ficha completa |
| media | Caminho novo | 6 | Descarregar ficheiro |

`tarefa` é única por (tipo, chave). Workers obtêm trabalho com `FOR UPDATE SKIP LOCKED`.

## Varrimento
```
visto = {}; first = 0
repetir:
    r = listar(first); validar(r)
    para item em r.list:
        visto += item.referencia
        limpar(item)
        h = hash(lanceAtual, dataFim, cancelado, terminado, iniciado,
                 valorBase, valorMinimo, titulo, capa)
        upsert campos da listagem; registar_lance(item)
        se novo ou h != hash_listagem: agendar(detalhe_novo)
    first += 12
até first >= r.pagination.total ou r.list vazia
se completo e sem erros:
    para evento ativo não visto: agendar(final)
```
Um varrimento com falhas nunca marca desaparecimentos. Inserções durante o varrimento deslocam páginas: deduplicar por referência e confirmar qualquer saída pelo detalhe.

## Detalhe
```
r = detalhe(ref); validar(r)
dados = limpar(r.item)                 # antes de qualquer escrita
uri = arquivar(dados)
se dados.informacaoMinima:  atualizar só campos presentes
senão:                      upsert completo; tem_ficha_completa = true
se hash(dados sem datas voláteis) mudou: criar versao
registar_lance(dados); recalcular_estado; reagendar
```

## Registo de lances
```
se lanceAtual > 0 e não existe (evento, valor):
    visto_antes_em = última observação anterior
    se modalidade == LO e dataFim > dataFim_anterior:
        submetido_em_inferido = dataFim - 5 min
    inserir
```
Se o `dataFim` mudar sem novo valor visto, criar versão e não inventar lance. Um valor inferior ao último registado gera alerta.

`cobertura_lances`: `desde_publicacao` se a primeira observação foi sem lance e não houve falhas de recolha; `parcial` se já havia lance ou houve falha; `so_final` se só há a resposta reduzida. Mesmo com `desde_publicacao`, dois lances entre consultas deixam apenas o último.

## Capacidade no fecho
Pedidos por segundo = eventos a fechar ÷ intervalo. Com 10 s, 5 req/s acompanham 50 eventos; 100 eventos exigiriam 10 req/s. Os `LO` terminam em horas coincidentes, por isso:
1. Testar a ordenação por `dataFim`: um pedido cobre 12 eventos.
2. Sem isso, alargar o intervalo proporcionalmente, sem exceder `closing_rps`.
3. Garantir sempre uma consulta final: o lance final continua disponível depois do fim.

## Erros
| Situação | Resposta |
| --- | --- |
| Timeout, 5xx | Recuo exponencial com variação aleatória |
| 429 ou 403 | Pausar, respeitar Retry-After, alertar |
| 404 ou envelope com erro num evento conhecido | estado por_confirmar; nova tentativa em 24 h |
| Esquema inválido | Guardar resposta filtrada em quarentena; alertar |

## Preenchimento retroativo (a testar)
As referências parecem sequenciais, separadas por `LO` e `NP`, com o ano no fim. Testar 1 000 pedidos para trás. A resposta reduzida não indica se o bem é imóvel: guardar numa área separada e excluir das análises de imóveis.
