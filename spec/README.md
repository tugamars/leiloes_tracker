# Arquivo de leilões de imóveis (e-Leilões): especificação técnica

Versão 1.0 · 22 de dezembro de 2026

## Objetivo
Recolher os leilões de imóveis do e-Leilões enquanto estão ativos, guardar cada alteração e permitir pesquisa histórica e análise.

## Índice
| Ficheiro | Domínio |
| --- | --- |
| docs/01-requisitos.md | Âmbito, requisitos e critérios de aceitação |
| docs/02-api-fonte.md | Contrato observado da API do e-Leilões |
| docs/03-dicionario-dados.md | Mapeamento campo a campo |
| docs/04-modelo-dados.md | Modelo relacional (executável em db/schema.sql) |
| docs/05-recolha.md | Agendamento, filas, algoritmos e capacidade |
| docs/06-normalizacao-privacidade.md | Limpeza, dados pessoais e atributos derivados |
| docs/07-regras-dominio.md | LO/NP, estados, licitações e repetições |
| docs/08-api-aplicacao.md | API da aplicação (contrato em api/openapi.yaml) |
| docs/09-interface.md | Ecrãs e comportamento |
| docs/10-analise.md | Indicadores e estudos (db/views.sql) |
| docs/11-arquitetura-operacao.md | Componentes, instalação, monitorização e segurança |
| docs/12-testes.md | Estratégia e casos de teste |
| docs/13-plano.md | Fases, tarefas e riscos |
| schemas/ | JSON Schema das respostas da fonte |
| fixtures/ | Respostas reais, anonimizadas e reduzidas |
| config/collector.yaml | Parâmetros da recolha |

## Níveis de certeza
- **Observado:** visto nas quatro capturas HAR.
- **Confirmado:** indicado pelo responsável do projeto.
- **Inferido** ou **A testar:** hipótese; não construir dependências rígidas sobre ela.

## Pressupostos
1. É permitido consultar a API (confirmado).
2. Não existe endpoint de historial de licitações (confirmado).
3. A listagem só inclui ativos, com no máximo 12 por página (confirmado).
4. Um evento terminado responde por referência (confirmado), em formato reduzido (observado).

## Glossário
| Termo | Significado |
| --- | --- |
| LO | Leilão eletrónico (modalidadeId 1) |
| NP | Negociação particular (modalidadeId 2) |
| Evento | Um LO ou NP identificado por uma referência |
| Imóvel | Bem físico; pode ter vários eventos |
| Ficha completa | Detalhe recolhido com o evento ativo |
| Resposta reduzida | Detalhe de evento terminado (informacaoMinima = true) |
