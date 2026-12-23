# 10. Análise

| Indicador | Fórmula | Exclusões |
| --- | --- | --- |
| racio_base | lance ÷ valor base | sem lance |
| premio_minimo | lance ÷ mínimo − 1 | sem lance |
| preco_m2 | lance ÷ área privativa (senão total, assinalado) | quotas, lotes, área 0 |
| taxa_sem_lance | encerrados sem lance ÷ encerrados | sem estado confirmado |
| taxa_cancelamento | cancelados ÷ terminados ou cancelados | ativos |
| prorrogacao_min | fim − fim inicial | NP |
| desconto_mercado | 1 − preco_m2 ÷ mediana INE | terrenos, não habitacionais |

## Regras
Separar LO e NP; mediana e quartis; n ≥ 5; indicar o período de recolha. Eventos sem ficha completa não entram em análises por território ou tipologia.

## Enviesamentos a declarar
Histórico só desde o início da recolha; lances intermédios podem faltar; o resultado não confirma venda; o valor base não é valor de mercado.

## Referências externas
[Medianas do INE](https://smi.ine.pt/Indicador/Detalhes/18373?LANG=EN) (importação trimestral, com versão) e [Ações Executivas Cíveis](https://dados.gov.pt/en/datasets/eciveis/) (CC BY-SA: atribuir).

## Estudos iniciais
1. Fatores associados a leilões sem lance.
2. Prorrogação e prémio final.
3. Evolução do valor base e do resultado entre tentativas.
4. Diferenças por concelho, tribunal e tipo de gestor.
