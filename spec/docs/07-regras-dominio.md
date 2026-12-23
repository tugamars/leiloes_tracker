# 07. Regras de domínio

## LO (regras de 2015; confirmar alterações posteriores)
- Abertura 50 % e mínimo 85 % do valor base; entre ambos, proposta condicional.
- Incremento de 1 %, mínimo 10 €.
- Lance nos últimos 5 min adia o fim para 5 min depois dele.
- Exemplo observado, LO1516712026: fim 11:00:00 → 11:16:33; infere-se último lance às 11:11:33. Base 117 743,22 €, final 220 546,54 € (1,87×).

## NP
- O exemplo avisa que o prazo é indicativo: pode fechar antes de `dataFim`.
- Mínimo e abertura podem ser iguais à base (observado).
- Não aplicar a regra dos 5 minutos.

Guardar sempre os valores recebidos. Desvios a 50 % e 85 % são assinalados, não rejeitados.

## Estados
| Estado | Condição (por esta ordem) |
| --- | --- |
| cancelado | `cancelado` |
| encerrado | `terminado` |
| em_prorrogacao | LO, `dataFim` > `dataFimInicial` e não terminado |
| em_curso | `iniciado` |
| anunciado | restantes |
| por_confirmar | saiu da listagem ou passou o fim sem confirmação |

`cancelado` e `encerrado` só regridem com nova resposta da fonte, o que gera alerta.

## Resultado
sem_lance, abaixo_minimo, igual_ou_acima_minimo, desconhecido. **Nenhum significa venda**: pode haver preferência, remição, pagamento da dívida ou anulação.

## Ligação entre eventos do mesmo imóvel
| Ordem | Critério | Confiança |
| :-: | --- | :-: |
| 1 | DICOFRE + artigo + fração + tipo de artigo | 0,95 |
| 2 | DICOFRE + descrição predial + fração | 0,90 |
| 3 | processo_hmac + tipologia + área (±1 %) | 0,75 |
| 4 | distância < 30 m + área (±5 %) + texto semelhante | 0,50 |

Abaixo de 0,80 vai para revisão. Quotas-partes diferentes partilham o imóvel mas não são comparáveis em preço. Um evento com vários artigos ou prédios é um lote: não dividir o preço. `verbaId` não é usado.
