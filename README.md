# Arquivo de Leilões

Aplicação Laravel 13 para recolher e pesquisar o histórico de imóveis do e-Leilões. O arquivo web é privado, com perfis de leitor e administrador. A interface em Blade inclui pesquisa com mapa, ficha com lances e versões, histórico do imóvel, análise e administração. A API `/v1` usa a chave configurada em `LEILOES_API_KEY`.

## Instalação local

Requer PHP 8.4 com PDO PostgreSQL, GD com WebP, Intl, BCMath e zlib, Composer 2 e Node.js 22. PostgreSQL 15 ou superior precisa das extensões `postgis` e `pg_trgm`. O Compose fornece PostgreSQL 17 com PostGIS na porta local 5432.

~~~sh
docker compose up -d
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
npm ci
npm run build
php artisan archive:user admin@example.test --admin --name=Administrador
php artisan collector:fixtures
php artisan serve
~~~

Em PowerShell, use `Copy-Item .env.example .env` para copiar a configuração. Abra [o arquivo local](http://127.0.0.1:8000) e entre com a conta criada. O comando de criação pede a palavra-passe e cria um leitor quando executado sem `--admin`. As amostras locais alimentam a pesquisa sem consultar a fonte.

Para processar exportações em desenvolvimento, execute `php artisan queue:work database --queue=exports --timeout=900` num segundo terminal. A página de exportações mantém o histórico e o dicionário de cada extração.

## Operação da recolha

1. Configure `PROCESS_HMAC_KEY` (por exemplo, o resultado de `php -r "echo bin2hex(random_bytes(32));"`) e guarde uma cópia em separado da base de dados. Mantenha a mesma chave para preservar as ligações entre eventos.
2. Configure a chave da API com um segredo independente. Envie-a no cabeçalho `X-API-Key`. O [contrato OpenAPI](spec/api/openapi.yaml) descreve os pedidos.
3. Defina `COLLECTOR_ENABLED=true`. Em desenvolvimento, execute `php artisan schedule:work`, `php artisan collector:work --lane=events` e `php artisan collector:work --lane=media` em terminais separados. Use `php artisan collector:sweep` para agendar o primeiro varrimento.
4. Acompanhe os pedidos, tarefas e alertas em **Administração**. Atrasos, erros e saídas são visíveis nesse painel. Ajuste os limites `COLLECTOR_*_RPS` segundo a capacidade definida para a fonte.

A recolha diária processa tarefas de eventos e informa separadamente sobre fotografias pendentes. Cria o alerta `atraso_media` quando há fotografias com tentativas esgotadas, quando a fila vencida chega a `COLLECTOR_MEDIA_BACKLOG_LIMIT` (1000 por omissão), ou quando a tarefa vencida mais antiga ultrapassa `COLLECTOR_MEDIA_BACKLOG_HOURS` (24 horas por omissão). O alerta pode ser resolvido na administração e volta a surgir se o problema persistir. O worker de fotografias deve estar ativo para esvaziar esta fila.

O coletor grava JSON filtrado e fotografias privadas no disco indicado por `LEILOES_STORAGE_DISK`. Um pedido repetido ou um detalhe reduzido preservam a ficha já recolhida. Em caso de 403 ou 429, o coletor pausa os pedidos e regista um alerta. Para desligar a recolha ativa, desligue o agendador da recolha e pare o processo de recolha.

Para reprocessar sem pedir dados à fonte, migre um PostgreSQL vazio com um nome distinto, aponte `COLLECTOR_REPLAY_DB_URL` para essa base e execute `php artisan collector:replay`. O agendador guarda um catálogo de recuperação a cada hora no disco privado, com o índice dos objetos e a referência territorial. Execute `php artisan collector:catalog` para atualizar o catálogo a pedido. Se a base original estiver indisponível, execute `php artisan collector:replay --catalog` com acesso ao disco do arquivo. O restauro por catálogo inclui as observações da última atualização deste ficheiro. Recupere as contas, as filas e as correções manuais de ligações a partir da cópia da base.

### Referências de análise

- **CAOP** — `php artisan archive:caop ficheiro.geojson`. A entrada é uma `FeatureCollection` WGS84, com um `Polygon` ou `MultiPolygon` por freguesia e as propriedades `dicofre`, `distrito`, `concelho` e `freguesia`. Forneça o DICOFRE como código de seis dígitos.
- **INE** — O Scheduler executa `php artisan archive:ine-sync` diariamente às 04:15 (hora da aplicação), independentemente de COLLECTOR_ENABLED. A primeira execução importa o histórico. As seguintes incorporam revisões e retiram valores entretanto suprimidos em cada período recebido. Cada série tem uma transação independente. Uma falha é registada e o comando termina com erro. Use `--dry-run` para validar sem escrever. Reserve 256 MB de memória PHP para o crescimento das séries.
- A API pública do INE fornece medianas de vendas nos últimos 12 meses em €/m² (metodologia 2022). Usamos o total de [0012234](https://www.ine.pt/ine/json_indicador/pindica.jsp?op=2&varcd=0012234&lang=PT) e as classes T0/T1, T2, T3 e T4+ de [0012241](https://www.ine.pt/ine/json_indicador/pindica.jsp?op=2&varcd=0012241&lang=PT). Retiramos o prefixo NUTS III de três caracteres para obter o concelho ou freguesia. Não imputamos dados confidenciais. Por evento, escolhemos o trimestre de fim ou o anterior mais próximo até um ano antes, depois o território mais específico e a tipologia compatível. A API devolve ine_de e ine_ate por grupo. Os valores podem incluir revisões posteriores ao leilão.
- A importação manual opcional continua disponível com `php artisan archive:ine ficheiro.csv`. Cabeçalho `dicofre,periodo,tipologia,valor_m2,fonte`, DICOFRE de seis dígitos, período como `2026-T1`, ponto decimal, tipologia ou `total` e fonte versionada começada por INE. Os nomes INE 0012234 NUTS2024 e INE 0012241 NUTS2024 estão reservados à sincronização.

## Laravel Cloud

1. Ligue o repositório à aplicação Laravel Cloud, selecione PHP 8.4 e Node.js 22 e associe PostgreSQL com `postgis` e `pg_trgm`. Use uma ligação direta (`DB_POOLING=false`) para preservar o `search_path` configurado. A conta de deploy precisa de poder criar as extensões ou encontrá-las instaladas em `public`.
2. Associe um bucket privado de Object Storage e defina `LEILOES_STORAGE_DISK` com o nome do disco fornecido pelo Cloud. Configure `CACHE_STORE=database`, `SESSION_DRIVER=database`, `SESSION_SECURE_COOKIE=true`, `QUEUE_CONNECTION=database` e `DB_QUEUE_RETRY_AFTER=960`. Defina `APP_DEBUG=false` e os segredos da recolha e da API nas variáveis do ambiente.
3. Use `composer install --no-dev --no-interaction --prefer-dist && npm ci && npm run build` no build. Use `php artisan migrate --force && php artisan optimize` no deploy.
4. Ative o Scheduler. Configure processos contínuos para `php artisan collector:work --lane=events`, `php artisan collector:work --lane=media` e `php artisan queue:work database --queue=exports --timeout=900 --max-time=3600`. Mantenha capacidade de worker para a recolha em segundo plano durante a suspensão de compute web. Pode aumentar a concorrência da recolha mantendo o cache partilhado e os limites globais configurados.
5. Para criar a primeira conta pelo comando remoto, defina temporariamente o segredo `ARCHIVE_USER_PASSWORD` e execute `php artisan archive:user admin@example.test --admin --from-env`. Remova a variável depois de criar a conta. O segredo não faz parte dos argumentos do comando.
6. Configure cópias diárias da base, versões ou replicação do bucket e um exercício trimestral de recuperação. Consulte o [guia oficial de deploy do Laravel Cloud](https://laravel.com/cloud/deploy-a-laravel-app).

## Verificação

Execute `composer lint`, `npm run build` e `composer test` com uma base PostgreSQL **descartável**. O nome por defeito da base de testes é `leiloes_test`. No Compose local, crie-a com `docker compose exec postgres createdb -U leiloes leiloes_test`. Passe as credenciais de teste e `APP_KEY` no ambiente ou num `.env.testing`.

Os testes exercitam a API da aplicação, permissões, pesquisa, analytics, recolha com respostas simuladas e os três formatos de exportação. A recolha contínua, os objetivos de desempenho com 500 mil eventos e o deploy real exigem validação no ambiente de destino. As sondagens e o preenchimento retroativo exploratórios estão descritos na [especificação](spec/README.md).
