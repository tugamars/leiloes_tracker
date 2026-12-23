# 08. API da aplicação

Contrato em api/openapi.yaml.

- Autenticação por `X-API-Key`; a aplicação web usa o servidor como intermediário.
- Paginação por cursor opaco (valor de ordenação + id).
- Datas ISO 8601 com fuso; dinheiro em euros; ausente é `null`, nunca 0.
- Erros `application/problem+json`.
- Limites: 120 pedidos por minuto; 5 exportações por hora.
- A API nunca devolve processo_hmac, número de porta, fração nem chaves internas de gestor.
- Evolução: campos novos são compatíveis; alterações incompatíveis passam para /v2.
