# Especificação: histórico e análise de leilões de imóveis (e-Leilões)

Versão 0.3 · 22 de dezembro de 2026 · baseada em quatro capturas HAR da API do e-Leilões

## 1. Síntese

A API JSON do e-Leilões chega para construir o histórico: uma listagem paginada descobre os eventos e um pedido de detalhe devolve o bem, o processo, o registo predial e as fotografias. **Pressuposto desta especificação: é permitido consultar a API.**

O que as capturas mudam no desenho:

- **Não existe endpoint de historial.** O sistema tem de registar a evolução dos lances enquanto o evento está ativo.
- **A listagem só inclui ativos, mas um evento terminado responde por referência**, com uma resposta reduzida: valores, datas, lance final e gestor.
- **A informação do bem tem de ser recolhida antes do fim.** A resposta de um terminado não traz título, morada, tipologia, áreas, descrição nem fotografias.
- **Há duas modalidades:** leilão eletrónico (`LO`) e negociação particular (`NP`). Nos 24 eventos da listagem capturada, 21 eram `NP`.

Capturas analisadas: duas páginas da listagem de imóveis, o detalhe ativo de `NP1295552026` e o detalhe terminado de `LO1516712026`.

## 2. A API

Base: `https://www.e-leiloes.pt/api`. Método `GET`, resposta `application/json`, servidor IIS/ASP.NET.

### 2.1 Cabeçalhos

```
Accept: application/json
Content-Type: application/json
lang: pt
Referer: https://www.e-leiloes.pt/eventos?tipo=1
```

As capturas não têm cabeçalho de autenticação; os cookies são de analítica e `el_formacao`. Confirmar no arranque que os pedidos funcionam sem cookies.

### 2.2 Listagem

```
GET /api/Eventos/?tableParams=<JSON codificado em URL>

{"first":0,"rows":12,"sortField":"dataInicio","sortOrder":-1,
 "filters":{"tipo":{"value":1,"matchMode":"equals"}}}
```

| Parâmetro | Significado |
| --- | --- |
| first | Deslocamento: 0, 12, 24, … |
| rows | Tamanho da página; máximo 12 |
| sortField, sortOrder | Ordenação; `-1` é descendente |
| filters.tipo | `1` = Imóvel |

Resposta:

```json
{
  "list": [ { "referencia": "NP1295582026", "...": "..." } ],
  "pagination": { "first": 0, "rows": 12, "total": 1004 },
  "messages": false, "messagesList": [],
  "errors": false, "errorsList": [],
  "exception": false
}
```

Com 1 004 imóveis e 12 por página, uma passagem completa são 84 pedidos. O máximo é 12, e a listagem inclui só eventos ativos.

### 2.3 Detalhe

```
GET /api/Eventos/{referencia}/
```

Devolve o mesmo envelope, com o objeto em `item`. O exemplo tem cerca de 38 KB e 204 fotografias.

**Erros:** um HTTP 200 não basta. Tratar como falha se `errors` ou `exception` forem verdadeiros, se faltar `list`/`item` ou se o JSON não validar.

### 2.4 Evento terminado

`GET /api/Eventos/LO1516712026/` devolve cerca de 1 KB, com `terminado: true` e `informacaoMinima: true`.

```json
{ "referencia": "LO1516712026", "modalidadeId": 1,
  "dataInicio": "2026-09-28T00:00:01",
  "dataFimInicial": "2026-10-21T11:00:00",
  "dataFim": "2026-10-21T11:16:33",
  "valorBase": 117743.22, "valorAbertura": 58871.61, "valorMinimo": 100081.74,
  "lanceAtual": 220546.54, "lanceAtualId": 194139,
  "iniciado": true, "terminado": true, "cancelado": false }
```

Neste caso o lance final foi 1,87 vezes o valor base. A resposta não traz `tipoId`, localização, processo nem imagens. Traz ainda nome e contactos do gestor, a filtrar como nos ativos.

**Regra de gravação:** uma resposta reduzida só atualiza os campos que contém. Nunca substitui por vazio o que foi recolhido em ativo.

### 2.5 Fotografias

Os caminhos de `capa` e `fotos[]` são relativos a `https://www.e-leiloes.pt/api/`, por exemplo [esta imagem](https://www.e-leiloes.pt/api/files/Verbas_Fotos/verba_111383/09102024172917_800.jpg). Descarregar enquanto o evento está ativo, em fila própria, e deduplicar por SHA-256.

## 3. Dicionário de dados

`L` = presente na listagem; `D` = presente no detalhe.

### 3.1 Identificação, classificação e estado

| Campo da API | Em | Coluna | Notas |
| --- | --- | --- | --- |
| referencia | L D | referencia | Chave natural; prefixo `LO` ou `NP` |
| id | L D | id\_origem | Identificador interno do evento |
| origem | L D | origem\_id | Significado por confirmar |
| verbaId | D | verba\_id | Guardar; relevância desconhecida |
| modalidadeId | L D | modalidade | 1 = `LO`, 2 = `NP` |
| tipoId, tipo | L D (texto só D) | tipo\_id, tipo | 1 = Imóvel |
| subtipoId, subtipo | L D (texto só D) | subtipo\_id, subtipo | Ver 3.6 |
| tipologiaId, tipologia | L D (texto só D) | tipologia\_id, tipologia | Ver 3.6 |
| titulo | L D | titulo | Pode indicar quota-parte (`1/5 - …`) ou lote |
| iniciado, terminado | L D | iniciado, terminado | Booleanos |
| cancelado | L D | cancelado | Booleano |
| ultimos5m | L D | ultimos5m | Continua verdadeiro depois do fim; ler com terminado |

### 3.2 Datas e valores

| Campo da API | Em | Coluna | Notas |
| --- | --- | --- | --- |
| dataInicio | L D | data\_inicio | Sem fuso; assumir Europe/Lisbon |
| dataFimInicial | D | data\_fim\_inicial | Fim previsto na publicação |
| dataFim | L D | data\_fim | Diferença para o inicial = prorrogação ou alteração |
| valorBase | L D | valor\_base | `numeric(14,2)` |
| valorAbertura | D | valor\_abertura | No exemplo `NP`, igual ao valor base |
| valorMinimo | L D | valor\_minimo | Guardar o valor recebido; não calcular |
| lanceAtual | L D | observação de lance | 0 = tratar como sem lance |
| ivaCobrar, ivaPercentagem | D | iva\_cobrar, iva\_taxa | A taxa vem preenchida mesmo sem IVA a cobrar |
| dataServidor | D | observado\_em\_servidor | Fora do hash |
| dataAtualizacao | D | (só bruto) | No exemplo é a hora do pedido; fora do hash |

O evento terminado traz ainda `lanceAtualId` (coluna `lance_id_origem`), que identifica o lance atual. Não apareceu no detalhe capturado sem lances.

### 3.3 Localização, áreas e registo predial

| Campo da API | Em | Coluna | Notas |
| --- | --- | --- | --- |
| moradaDistrito, moradaConcelho, moradaFreguesia | L D | distrito, concelho, freguesia | Normalizar contra a CAOP |
| morada, moradaNumero, moradaAndar, moradaCP | D | rua, num\_porta, andar, codigo\_postal |  |
| coordenadasLAT, coordenadasLON | D | geom | Vêm como texto; validar |
| areaUtilPrivativa | D | area\_privativa | m² |
| areaUtilDependente | D | area\_dependente | m² |
| areaTotal | D | area\_total | m² |
| descPredial\[\] (id, numero, fracao) | D | registo\_predial | Um ou vários por evento |
| descPredial\[\].\*Desc | D | dicofre | `12` + `14` + `04` = `121404`; validar contra a CAOP |
| descPredial\[\].artigos\[\] (numero, tipo, fracao, \*Desc) | D | artigo\_matricial | Vários por descrição |

### 3.4 Processo, gestor, cerimónia e conteúdos

| Campo da API | Em | Coluna | Notas |
| --- | --- | --- | --- |
| processoId, processoNumero | D | processo\_hmac | Cifra com chave secreta |
| processoTribunal | D | tribunal |  |
| processoComarca, processoComarcaCodigo | D | comarca, comarca\_codigo |  |
| gestorId, gestorTipoId, gestorTipo, gestorCedula | D | gestor | Sem nome nem contactos |
| cerimoniaId, cerimoniaLocal, cerimoniaMorada | D | cerimonia | Vazios no exemplo `NP` |
| descricao, observacoes | D | descricao, observacoes | Após filtro de dados pessoais |
| capa | L D | media | Caminho relativo |
| fotos\[\] (image, thumbnail, legenda) | D | media | Guardar ordem e legenda |
| onus\[\], anexos\[\], visitas\[\] | D | jsonb + tabelas | Vazios no exemplo: estrutura por confirmar |
| osae360, matricula | D | extra jsonb | Vazios; `matricula` deve servir veículos |
| informacaoMinima | D | informacao\_minima | true na resposta reduzida de um terminado |

### 3.5 Campos a não guardar

| Campo | Motivo |
| --- | --- |
| executados | Texto com JSON dentro (`nif`, `nome`, `requerido`): dados pessoais. Guardar só a contagem |
| gestorNome, gestorEmail, gestorTelefone, gestorFax, gestorMorada, gestorHorario | Dados pessoais de contacto, sem valor analítico |
| favorito, licitado, primeiraProposta, infoEnviados, infoRespondidos | Estado da sessão do visitante, não do leilão |

Poder consultar a API não dispensa o RGPD: estes campos são removidos **antes da primeira escrita**, incluindo no arquivo bruto. Nomes, NIF, emails e telefones em texto livre são mascarados. Fotografias e legendas são revistas por amostragem. As [regras da plataforma](https://files.diariodarepublica.pt/2s/2015/11/219000000/3226332267.pdf) preveem a destruição de dados pessoais 10 anos após o leilão e admitem estatística sobre valor, localização e natureza dos bens.

### 3.6 Códigos observados

Só o detalhe traz o texto, por isso as tabelas de referência são preenchidas automaticamente a partir dele.

| subtipoId | Evidência | Nome |
| --- | --- | --- |
| 2 | Detalhe | Moradia |
| 27 | Títulos de prédios rústicos | Por confirmar |
| 6 | Títulos de lojas | Por confirmar |
| 4 | Armazém, oficina | Por confirmar |
| 1, 7, 8, 28 | Títulos heterogéneos | Por confirmar |

`tipologiaId`: 7 = T5 (detalhe). Foram observados 1, 5, 6, 7 e 8. Inferência pelos títulos: 1 = não aplicável ou não indicada; 5 = T3.

## 4. Regras de negócio

### 4.1 Leilão eletrónico (LO)

- Pelas regras de 2015: abertura a 50 % do valor base, mínimo a 85 %, propostas intermédias condicionais.
- Incremento de 1 %, com mínimo de 10 €.
- Uma licitação nos últimos 5 minutos adia o fim em 5 minutos.
- Nas capturas, os `LO` começam às 00:00 e terminam inicialmente às 10:30 ou 11:00.

Em `LO1516712026` o fim passou de 11:00:00 para 11:16:33. Pela regra dos 5 minutos, infere-se que o último lance entrou às 11:11:33.

### 4.2 Negociação particular (NP)

- Nas capturas, o fim é às 14:30.
- O detalhe capturado avisa que o prazo é indicativo: **pode fechar antes de `dataFim`**.
- O mínimo pode ser 100 % do valor base, como no exemplo. A maioria dos eventos da listagem tem 85 %.
- Propostas abaixo do valor anunciado ficam registadas, sujeitas a apreciação.

As análises separam sempre `LO` de `NP`. Um `lanceAtual` elevado não prova uma venda.

## 5. Recolha

### 5.1 Processos

| Processo | Frequência | O que faz |
| --- | --- | --- |
| Varrimento completo | 5 min | 84 pedidos; descobre eventos, regista lances e deteta saídas |
| Detalhe de novo ou alterado | Imediato | Guarda a ficha completa e põe as fotografias em fila |
| Detalhe de rotina | 24 h | Apanha alterações que a listagem não mostra |
| Última hora antes do fim | 60 s | Detalhe, para registar lances |
| Últimos 5 min e prorrogação | 10 s | Detalhe, até `terminado` |
| Saída da listagem | Imediato e +24 h | Pedido por referência para fixar o estado final |

Limite inicial: 1 pedido por segundo em regime normal. Os fechos simultâneos podem exigir mais; a fila dá prioridade ao fim mais próximo.

### 5.2 Algoritmo

1. Pedir a página e validar o envelope.
2. Calcular o hash da listagem: `lanceAtual`, `dataFim`, `cancelado`, `terminado`, `iniciado`, `valorBase`, `valorMinimo`, `titulo`, `capa`.
3. Se a referência é nova ou o hash mudou, pôr o detalhe na fila.
4. No detalhe: remover os campos de 3.5, mascarar texto, excluir do hash `dataServidor` e `dataAtualizacao`.
5. Guardar nova versão só se o hash mudou; registar sempre `ultima_observacao`.
6. Se `lanceAtual` mudou, inserir uma observação de lance.

Novos eventos deslocam as páginas durante o varrimento: deduplicar por `referencia`. Um evento que sai da listagem é consultado por referência; `terminado` ou `cancelado` decidem o estado.

### 5.3 Registo de licitações

O sistema é a única fonte do historial. Cada vez que `lanceAtual` ou `lanceAtualId` mudam, grava um registo que nunca é alterado.

| Campo | Conteúdo |
| --- | --- |
| valor, lance\_id\_origem | Valor e identificador, quando existir |
| visto\_antes\_em, visto\_em | Intervalo em que o lance apareceu |
| data\_fim | Fim em vigor nessa observação |
| submetido\_em\_inferido | `data_fim` − 5 min, só se um `LO` foi prorrogado |
| origem | listagem, detalhe ou fecho |

Dois lances entre consultas deixam apenas o último. Cada historial tem por isso um indicador de cobertura: desde a publicação, parcial ou só lance final.

### 5.4 Preenchimento retroativo (a testar)

Nas capturas, o número da referência parece sequencial, separado para `LO` e `NP`. Se for, é possível pedir referências anteriores e recuperar valores, datas e lance final de eventos já terminados.

Limites: a resposta reduzida não diz se é um imóvel nem onde fica. Estes registos ficam numa área à parte e não entram nas análises de imóveis. Testar primeiro com 1 000 referências.

## 6. Arquitetura

```
Agendador -> Fila com prioridades -> Cliente API -> Filtro de dados pessoais
                                                          |
                              Arquivo bruto (JSON imutável, comprimido)
                                                          |
                                   Parser versionado -> PostgreSQL + PostGIS
                                                          |
                 INE, CAOP, Justiça -> Vistas analíticas -> API -> Web
```

- **Recolha:** Python com httpx e Pydantic; fila em PostgreSQL (`SKIP LOCKED`) no MVP.
- **Dados:** PostgreSQL, PostGIS e pg\_trgm; armazenamento de objetos para JSON e fotografias.
- **Aplicação:** FastAPI, Next.js e MapLibre; DuckDB sobre Parquet para estudos.
- **Validação do esquema:** campos desconhecidos são guardados em `extra` e geram alerta.
- **TLS:** um [recoletor de terceiros](https://apify.com/webdata_labs/portugal-e-leiloes-auctions-api) reporta cadeia de certificados incompleta. Se acontecer, incluir o certificado intermédio; nunca desligar a validação.

## 7. Modelo de dados

```sql
leilao (
  id bigserial PK, referencia text UNIQUE NOT NULL,
  id_origem bigint, origem_id bigint, verba_id bigint, imovel_id FK,
  modalidade smallint, tipo_id smallint, subtipo_id smallint, tipologia_id smallint,
  titulo text, descricao text, observacoes text,
  valor_base numeric(14,2), valor_abertura numeric(14,2), valor_minimo numeric(14,2),
  iva_cobrar boolean, iva_taxa numeric(5,2),
  data_inicio timestamptz, data_fim_inicial timestamptz, data_fim timestamptz,
  iniciado boolean, terminado boolean, cancelado boolean,
  estado text, resultado text,
  lance_atual numeric(14,2),
  area_privativa numeric, area_dependente numeric, area_total numeric,
  dicofre char(6), distrito text, concelho text, freguesia text,
  rua text, num_porta text, andar text, codigo_postal text,
  geom geography(Point,4326),
  tribunal_id FK, gestor_id FK, processo_hmac bytea, num_executados smallint,
  primeira_observacao timestamptz, ultima_observacao timestamptz,
  extra jsonb
)

imovel           (id, dicofre, subtipo_id, geom, metodo_ligacao, confianca)
registo_predial  (id, leilao_id, id_origem, numero, fracao, dicofre)
artigo_matricial (id, registo_predial_id, numero, tipo, fracao, dicofre)
observacao_lance (leilao_id, valor, lance_id_origem, visto_antes_em,
                  visto_em, data_fim, submetido_em_inferido, origem)
leilao_versao    (id, leilao_id, observado_em, hash, diff jsonb,
                  bruto_uri, parser_versao)
media            (id, leilao_id, caminho, miniatura, legenda, ordem, sha256)
onus             (id, leilao_id, bruto jsonb)
anexo            (id, leilao_id, bruto jsonb, sha256)
tribunal         (id, nome, comarca, comarca_codigo)
gestor           (id, id_origem, tipo_id, tipo, cedula)
codigo           (dominio, id, texto)
atributo_extraido(leilao_id, chave, valor, evidencia, metodo, confianca)
referencia_mercado (dicofre, periodo, tipologia, valor_m2, fonte)
pedido_recolha   (id, url, iniciado_em, duracao_ms, http, erro, bytes)
```

Índices: GiST em `geom`; B-tree em `(dicofre, data_fim)` e `(modalidade, estado)`; GIN trigram em `titulo` e `descricao`.

### 7.1 Atributos extraídos do texto

Aumentam a granularidade, sempre com evidência e confiança:

- quota-parte (`1/5`, `4986/100000`) e venda em lote;
- ocupação (desocupado, arrendado, ocupado);
- recusa de propostas abaixo de um valor;
- ruína, obras, licenciamento e piscina ou anexos.

### 7.2 Estados, resultados e repetições

- **Estado:** anunciado, em\_curso, em\_prorrogacao, encerrado, cancelado, por\_confirmar.
- **Resultado:** sem\_lance, abaixo\_minimo, igual\_ou\_acima\_minimo, desconhecido. `venda_confirmada` exige uma fonte que ainda não existe.
- **Repetições:** ligar por artigo matricial + fração + freguesia; depois por processo + áreas + proximidade.

## 8. Aplicação

### 8.1 Funcionalidades

| ID | Requisito | Prioridade |
| --- | --- | --- |
| RF01 | Recolher todos os imóveis e versionar cada alteração | Essencial |
| RF02 | Pesquisar histórico por todos os campos, mapa, polígono e texto | Essencial |
| RF03 | Ficha com cronologia de lances, datas, alterações e fotografias | Essencial |
| RF04 | Histórico por imóvel, incluindo releilões | Essencial |
| RF05 | Dashboards e séries temporais | Essencial |
| RF06 | Exportar CSV, Parquet e GeoJSON com dicionário | Essencial |
| RF07 | API própria documentada em OpenAPI | Importante |
| RF08 | Estudos guardados e reprodutíveis | Importante |
| RF09 | Pesquisas guardadas e alertas | Opcional |

```
GET /v1/leiloes?modalidade=&dicofre=&tipologia=&estado=&min=&max=&q=&cursor=
GET /v1/leiloes/{referencia}
GET /v1/leiloes/{referencia}/lances
GET /v1/leiloes/{referencia}/versoes
GET /v1/imoveis/{id}
GET /v1/estatisticas?metrica=&agrupar=&de=&ate=
POST /v1/exportacoes
```

### 8.2 Indicadores

| Indicador | Definição |
| --- | --- |
| Lance final / base | Último lance observado ÷ valor base |
| Prémio sobre o mínimo | Lance final ÷ valor mínimo − 1 |
| Preço por m² | Lance final ÷ área privativa; área total nos terrenos |
| Desconto de partida | 1 − valor mínimo por m² ÷ [mediana INE](https://smi.ine.pt/Indicador/Detalhes/18373?LANG=EN) |
| Sem lance | Encerrados sem lance ÷ encerrados |
| Cancelamento | Cancelados ÷ publicados |
| Prorrogação | `data_fim` − `data_fim_inicial` |
| Tentativas | Eventos por imóvel e variação do valor base |

Regras: separar `LO` e `NP`; excluir quotas-partes das comparações de preço; mostrar o número de casos; usar medianas; indicar a data de início da recolha. O número de licitações não está disponível: as mudanças de lance observadas são apenas um limite inferior.

Os dados abertos, como as [Ações Executivas Cíveis](https://dados.gov.pt/en/datasets/eciveis/) (CC BY-SA), servem de contexto.

## 9. Qualidade e operação

- Alertas: falhas acima de 5 %, total a cair mais de 30 %, campo novo ou em falta, fecho sem observação nos últimos 2 minutos.
- Validações que assinalam sem rejeitar: coordenadas fora da freguesia, áreas nulas ou implausíveis, `dataFim` anterior a `dataInicio`.
- Testes do parser com respostas reais anonimizadas; reprocessamento a partir do arquivo bruto.
- Pesquisa abaixo de 1 s (p95) com 500 mil leilões; cópias diárias com reposição testada.
- Reconciliação anual com os [totais publicados pela OSAE](https://www.diarioimobiliario.pt/Venda-de-bens-penhorados-no-e-Leiloes-ultrapassou-os-415-milhoes-de-euros-em-2025).

## 10. Plano

Estimativas indicativas para um programador.

| Fase | Conteúdo | Duração | Critério de saída |
| --- | --- | --- | --- |
| 0. Sondagem | Testar cookies, filtros, referências antigas e um `LO` com lances ao vivo | 2 a 3 dias | Perguntas da secção 11 respondidas |
| 1. Recolha | Cliente, filtro, arquivo, esquema, alertas | 2 a 3 semanas | 14 dias sem falhas graves |
| 2. Pesquisa | API, pesquisa, mapa, ficha, exportação | 4 semanas | RF01 a RF03 e RF06 |
| 3. Análise | Releilões, atributos, INE, dashboards | 4 a 6 semanas | Indicadores validados à mão |

A recolha bruta deve arrancar logo que o filtro de dados pessoais esteja testado, mesmo sem interface.

## 11. Por confirmar

- Durante quanto tempo responde um evento terminado? Há pelo menos um exemplo com dois meses.
- As referências são mesmo sequenciais, e até onde recuam?
- O que devolve um evento cancelado?
- `lanceAtualId` aparece num evento ativo com lances?
- As fotografias continuam acessíveis depois do fim?
- Qual é a estrutura de `onus`, `anexos` e `visitas`, e que outros filtros existem?
