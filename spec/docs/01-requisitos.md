# 01. Âmbito e requisitos

## Utilizadores
Analista/investigador, investidor, jornalista e administrador da recolha.

## Fora de âmbito
Licitar ou autenticar no portal; perfis de pessoas executadas; avaliação imobiliária individual; veículos, direitos e outros bens (o modelo admite-os).

## Requisitos funcionais
| ID | Requisito | Critério de aceitação |
| --- | --- | --- |
| RF01 | Descobrir todos os imóveis ativos | Num varrimento, referências distintas ≥ 99 % de pagination.total |
| RF02 | Guardar a ficha completa | 100 % dos eventos descobertos têm ficha em menos de 30 min |
| RF03 | Versionar alterações | Alterar um campo na fonte simulada cria exatamente uma versão |
| RF04 | Registar lances | Cada mudança de lanceAtual vista gera um registo imutável |
| RF05 | Fixar o estado final | Evento que sai da listagem fica terminado, cancelado ou por_confirmar |
| RF06 | Guardar fotografias | Ficheiro, SHA-256, ordem e legenda; sem duplicar conteúdo |
| RF07 | Pesquisar o histórico | Todos os filtros de 08 combináveis, incluindo mapa e texto |
| RF08 | Ficha do evento | Cronologia de lances, datas e versões, com indicação de cobertura |
| RF09 | Histórico por imóvel | Mostra eventos ligados, método e confiança; permite corrigir |
| RF10 | Análise | Indicadores de 10 com filtros e número de casos |
| RF11 | Exportar | CSV, Parquet e GeoJSON com dicionário e data de extração |
| RF12 | Administrar | Ver filas, falhas, códigos desconhecidos e ligações duvidosas |
| RF13 | Alertas guardados (opcional) | Notifica novos eventos que cumpram uma pesquisa |

## Requisitos não funcionais
| ID | Requisito |
| --- | --- |
| RNF01 | Pesquisa p95 < 1 s com 500 mil eventos |
| RNF02 | Nenhum nome, NIF, telefone ou email de pessoas persistido |
| RNF03 | Reprocessar tudo a partir do arquivo bruto, sem pedidos à fonte |
| RNF04 | Operações de recolha idempotentes |
| RNF05 | Perda máxima de dados 24 h; reposição em menos de 8 h |
| RNF06 | Interface em português europeu; datas em Europe/Lisbon |
