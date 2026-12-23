# 12. Testes

Unitários (parser, filtro, estados), contrato (schemas/ contra fixtures/ e uma amostra diária), integração (fonte simulada + PostgreSQL) e ponta a ponta.

| ID | Caso | Esperado |
| --- | --- | --- |
| T01 | Importar detail-active.json | Ficha completa, registo predial, DICOFRE 121404 |
| T02 | Procurar email, NIF e nomes em base, arquivo e logs | Zero ocorrências |
| T03 | Mesmo detalhe duas vezes com dataServidor diferente | Uma só versão |
| T04 | Ativo seguido de resposta reduzida | Título, morada e fotografias mantidos |
| T05 | detail-ended.json sem ficha anterior | tem_ficha_completa falso, cobertura so_final |
| T06 | Lance novo com prorrogação em LO | submetido_em_inferido = fim − 5 min |
| T07 | Prorrogação em NP | Sem instante inferido |
| T08 | Varrimento com página em erro | Nenhum evento marcado como saído |
| T09 | Item repetido entre páginas | Sem duplicados |
| T10 | HTTP 200 com errors = true | Falha e repetição |
| T11 | Coordenadas vazias ou fora de Portugal | geom NULL e alerta |
| T12 | Valor "€ 269.000,00" no texto | Não é mascarado como telefone |
| T13 | Data na mudança da hora | Conversão correta |
| T14 | 100 fechos simultâneos | Ritmo dentro do limite e todos com consulta final |
| T15 | Reprocessar o arquivo | Mesmo estado na base |

Meta: cobertura ≥ 90 % em parser, filtro e estados.
