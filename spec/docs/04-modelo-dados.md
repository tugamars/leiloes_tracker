# 04. Modelo de dados

DDL em db/schema.sql; vistas em db/views.sql.

```
imovel 1--N evento 1--N registo_predial 1--N artigo_matricial
                 |--N lance      (imutável)
                 |--N versao     (imutável)
                 |--N media
                 |--N atributo
tribunal 1--N evento N--1 gestor
```

## Princípios
- `evento` é o estado atual; `versao` e `lance` são o histórico.
- Uma resposta reduzida atualiza apenas os campos presentes: **nunca** grava NULL sobre a ficha completa.
- `timestamptz` em todo o lado; dinheiro em `numeric(14,2)`.
- `lance` é único por evento e valor, pelo que repetir uma observação não duplica.
- Ficheiros (JSON bruto, fotografias) ficam fora da base de dados, endereçados por SHA-256.

## Volumes (estimativa a rever após um mês)
A OSAE [reportou 4 957 leilões de imóveis em 2025](https://www.diarioimobiliario.pt/Venda-de-bens-penhorados-no-e-Leiloes-ultrapassou-os-415-milhoes-de-euros-em-2025). Somando NP, admitir 10 a 20 mil eventos por ano. As fotografias dominam o armazenamento: com 20 por evento e 100 KB cada (valores supostos), são 20 a 40 GB por ano.

## Migrações
Alembic; cada alteração de parser aumenta `parser_versao`.
