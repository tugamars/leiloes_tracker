# 11. Arquitetura e operação

```
scheduler -> tarefa (PostgreSQL) -> collector -> filtro -> arquivo bruto
                                        |-> PostgreSQL/PostGIS -> api (FastAPI) -> web (Next.js)
                                        |-> media worker -> armazenamento de objetos
```

## Estrutura do repositório proposta
```
collector/  client, scheduler, sanitizer, parser, workers
api/        routers, queries, auth
web/        pages, components, map
db/         migrations, views
tests/      unit, contract, integration, e2e
ops/        compose, backups, dashboards
```

## Instalação
Docker Compose numa máquina (4 vCPU, 8 GB, disco conforme 04): postgres+postgis, collector, api, web, proxy TLS, armazenamento compatível com S3. Relógio sincronizado por NTP: o registo dos fechos depende dele. Um único limitador de pedidos partilhado por todos os workers.

## Monitorização
| Métrica | Alerta |
| --- | --- |
| Idade do último varrimento completo | > 15 min |
| Atraso das tarefas de fecho | p95 > 15 s |
| Taxa de erros | > 5 % em 10 min |
| total da listagem | queda > 30 % |
| Eventos por_confirmar há mais de 48 h | > 20 |
| Campo ou código desconhecido | imediato |
| Disco | > 80 % |

## Cópias e segurança
Cópia diária da base e replicação do arquivo; reposição testada por trimestre. Segredos em variáveis de ambiente; base sem exposição pública; perfis leitor e administrador; dependências fixadas e auditadas. A chave HMAC é copiada em separado.

## Manual de incidentes
- **Fonte mudou:** quarentena, ajustar esquema e parser, reprocessar.
- **Bloqueio (403/429):** parar, reduzir ritmo, contactar o responsável da plataforma.
- **Paragem da recolha:** ao retomar, varrimento completo, depois consulta final de tudo o que terminou; marcar cobertura parcial.
