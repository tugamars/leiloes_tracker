# 02. API da fonte

Base: `https://www.e-leiloes.pt/api` · GET · JSON · IIS/ASP.NET (observado). Não é uma API documentada pelo fornecedor: pode mudar sem aviso.

## Cabeçalhos observados
```
Accept: application/json
Content-Type: application/json
lang: pt
Referer: https://www.e-leiloes.pt/eventos?tipo=1
```
Sem cabeçalho de autenticação. A testar: funcionamento sem cookies.

## Envelope
`list` + `pagination` (listagem) ou `item` (detalhe), mais `messages`, `messagesList`, `errors`, `errorsList`, `exception`.
Falha se: HTTP ≠ 200, `errors` ou `exception` verdadeiros, corpo não JSON ou esquema inválido (schemas/).

## Listagem
`GET /Eventos/?tableParams=<JSON codificado em URL>`
```json
{"first":0,"rows":12,"sortField":"dataInicio","sortOrder":-1,
 "filters":{"tipo":{"value":1,"matchMode":"equals"}}}
```
- `rows` máximo 12 (confirmado). `tipo` 1 = imóvel.
- Só eventos ativos (confirmado). No momento da captura: total 1004, ou seja, 84 páginas.
- Não traz `dataFimInicial`, `valorAbertura`, nomes de tipologia, áreas nem `lanceAtualId`.
- A testar: `sortField: "dataFim"`, `sortOrder: 1`. Se funcionar, um pedido acompanha 12 fechos.

## Detalhe ativo
`GET /Eventos/{referencia}/`: ficha completa (exemplo: 38 KB, 204 fotografias). Ver fixtures/detail-active.json.

## Detalhe terminado
Mesmo endpoint; cerca de 1 KB, `terminado` e `informacaoMinima` verdadeiros. Ver fixtures/detail-ended.json.
Não traz tipoId, título, localização, áreas, processo nem media. Traz gestor com contactos.
Observado disponível 2 meses após o fim; duração máxima desconhecida.

## Ficheiros
URL = `https://www.e-leiloes.pt/api/` + caminho de `capa`, `fotos[].image` ou `thumbnail`.
Exemplo: https://www.e-leiloes.pt/api/files/Verbas_Fotos/verba_111383/09102024172917_800.jpg

## Datas
Sem fuso (`2027-01-06T14:30:00`). Inferido: hora de Lisboa. A testar no horário de verão, comparando `dataServidor` com o cabeçalho HTTP `Date`.

## Particularidades
- `dataServidor` e `dataAtualizacao` coincidem com a hora do pedido: excluir do hash.
- `executados` é uma cadeia de texto que contém JSON.
- `coordenadasLAT/LON` são texto.
- `ultimos5m` continua verdadeiro após o fim.
- `favorito`, `licitado`, `primeiraProposta`, `infoEnviados`, `infoRespondidos` referem-se ao visitante.
- Um [recoletor de terceiros](https://apify.com/webdata_labs/portugal-e-leiloes-auctions-api) reporta cadeia TLS incompleta: se ocorrer, instalar o certificado intermédio; nunca desligar a validação.
