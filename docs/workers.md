# Workers Controle Online

Fork da [`api-community`](https://github.com/ControleOnline/api-community) que roda **todos os processos em
segundo plano**, só por linha de comando (`bin/console`). Não atende HTTP: não há `public/index.php`.

Regra (31/12/2026): todo código PHP é fork da api-community só com os módulos necessários; nada de script PHP
solto em servidor.

## O que roda aqui

| Processo | Comando | Como |
|---|---|---|
| Eventos de webhook nas filas do Firestore | `webhooks:firestore:consume` | por evento (listener) ou à mão |
| Runner central de cron (tabela `cron_jobs`) | `app:cron:run` | cron, a cada minuto |
| Consumidor Messenger de todos os tenants | `tenant:messenger:consume` | disparado pelo `cron_jobs` |
| Fila da tabela `integration` | `tenant:integration:start` | disparado pelo `cron_jobs` |
| Demais rotinas (manutenção, importação, impressão automática, IA) | `app:maintenance:run`, `import:start`… | disparadas pelo `cron_jobs` |
| Webhooks mortos (manual) | `webhooks:replay-dead` | quando precisar |

### `webhooks:firestore:consume`

Roda o `webhook-worker` da `controleonline/integration` dentro da aplicação: mesmas filas (um projeto Firebase
por integração), mesmos lotes e mesmas regras. As duas chamadas dele à API (`/webhook/internal/v1/batch` e
`/execute`) vão direto para `BatchProcessor` e `TenantRowExecutor`, sem HTTP e sem `WEBHOOK_WORKER_TOKEN`.
O evento só é apagado do Firestore depois de gravado; a execução da linha vem em seguida. Recusado fica com
tentativa e espera; handler indisponível fica na fila. Os handlers são os controllers de webhook de sempre,
chamados pelo kernel no mesmo processo, por isso as rotas e a segurança HTTP continuam no projeto.

```bash
php bin/console webhooks:firestore:consume ifood --id=<evento>   # um evento (saída 75 = tentar de novo)
php bin/console webhooks:firestore:consume ifood                 # esvazia a fila de uma integração
php bin/console webhooks:firestore:consume                       # todas as filas configuradas
php bin/console webhooks:firestore:consume --dry-run             # só conta
```

**Cron:** o fluxo definido em 31/12 é por evento, sem cron para webhook (o Firebase avisa o worker). Hoje quem
avisa é o `webhook-listener` na DD, que chama o `webhook-worker` por HTTP. Para passar para cá, o listener
precisa chamar o comando com `--id` e repetir enquanto a saída for 75; isso ainda não foi feito. Sem provedor,
o comando serve de varredura manual (ou de cron, se for essa a decisão).

Não rodar ao mesmo tempo que o `webhook-worker` externo em **outra máquina**: os dois leriam a mesma fila e a
trava dos eventos é local.

## Consumo medido (api-community#1086)

Antes de decidir onde o worker fica (VPS, Cloud Run São Paulo ou EUA), o consumo é medido no servidor atual.
Com `WORKER_METRICS_LOG` no `.env.local`, **cada comando** do `bin/console` grava uma linha JSON ao terminar.
Os jobs do `app:cron:run` rodam como processos filhos, então cada rotina tem a sua linha.

| Campo | O que é |
|---|---|
| `command`, `args` | rotina (só argumentos posicionais, como provedor ou job; opções ficam fora por poderem ter segredo) |
| `exit` | código de saída (diferente de 0 conta como falha; 75 = evento ainda na fila) |
| `wall_ms`, `cpu_user_ms`, `cpu_sys_ms`, `mem_peak_mb` | tempo, CPU e memória de pico da execução |
| `counters` | `events.*` do `webhooks:firestore:consume` (`deleted`, `retry`, `kept`, `executed`...) |
| `http` | por destino: `firestore`, `google-auth`, e `api-batch`/`api-execute` (regra da API no mesmo processo; o tempo inclui a base principal e as bases dos tenants) |

```bash
# .env.local
WORKER_METRICS_LOG=/home/<usuario>/sistemas/controleonline/worker/var/log/worker-metrics.jsonl

# relatório em Markdown para a issue (execuções por dia, pico por hora, média/p95/máx, CPU, memória,
# falhas, eventos, tráfego e a classificação 1/2/3 pedida para o Cloud Run)
php bin/console worker:metrics:report --since="-7 days"
```

A classificação da tabela é a da issue: (1) evento do Firebase acorda o worker; (2) agendada, um agendador
chama o mesmo endpoint; (3) fica no VPS. Rotina que ainda não tem decisão aparece como `a classificar`.
A medição nunca derruba a rotina: se o arquivo não puder ser gravado, só vai um aviso para o log do PHP.

## Módulos: o que entrou e por quê

| Módulo | Por quê |
|---|---|
| `common` | runner de cron (`app:cron:run`, `cron_jobs`), manutenção e serviços base |
| `multi-tenancy` | troca de base por tenant, consumidor Messenger de todos os tenants |
| `integration` | handlers de webhook (iFood, 99Food, Mercado Livre, Asaas...) e o `webhook-worker` da fila do Firestore |
| `queue` | fila da tabela `integration` (`tenant:integration:start`) |
| `orders`, `products`, `people`, `financial`, `logistic`, `accounting`, `contract`, `tasks`, `users` | entidades que os handlers e as rotinas gravam (pedido, cliente, fatura, entrega) |
| `mcp` | rotinas de IA disparadas pelo `cron_jobs` |
| `messages-sdk`, `whatsapp-sdk` | mensagens e WhatsApp enviados pelas rotinas |
| `healthcheck-sdk` | `healthcheck:metrics` (métrica do servidor) |

Removidos por não terem rotina em segundo plano: `ead`, `health`, `report`, `spc-sdk`,
`smoke-tests-playground`.

## Variáveis de ambiente

Valores ficam no `.env.local` do servidor (ou no cofre do Google), nunca no repositório.

**Aplicação (as mesmas da API, porque usam o mesmo banco):** `APP_ENV=prod`, `APP_SECRET`, `APP_TIMEZONE`,
`APP_NAME`, `APP_DOMAIN`, `MANAGER_APP`, `DEFAULT_URI`, `DATABASE_HOST`, `DATABASE_PORT`, `DATABASE_DRIVER`,
`DATABASE_NAME`, `DATABASE_USER`, `DATABASE_PASSWORD`, `MYSQL_USER_TIMEZONE`, `MULTI_TENANCY`,
`MESSENGER_TRANSPORT_DSN`, `LOCK_DSN`, `MAILER_URL`, `REPORT_MAIL`, `JWT_SECRET_KEY`, `JWT_PUBLIC_KEY`,
`FIREBASE_PROJECT_ID`, `FIREBASE_SERVICE_ACCOUNT`, `WHATSAPP_SERVER`, `WHISPER_*`, `OAUTH_*`, `SSO_*`,
`HEALTHCHECK_*` e as credenciais de integrações que a API tiver no ambiente.

**Fila do Firestore:**

| Variável | Valor |
|---|---|
| `WEBHOOKS_CONSUME_ENABLED` | `1` para consumir (sem isso o comando não faz nada) |
| `FIRESTORE_PROJECT_<PROVEDOR>` | projeto da integração (`IFOOD`, `FOOD99`, `ASAAS`…) |
| `FIRESTORE_CREDENTIALS_<PROVEDOR>` | conta de serviço desse projeto; vazio no Google |
| `FIRESTORE_PROJECT` | projeto dos provedores sem projeto próprio |
| `FIRESTORE_DATABASE` | opcional, `(default)` |
| `FIRESTORE_CREDENTIALS` | conta de serviço (`roles/datastore.user`), JSON ou caminho; vazio no Google (metadata) |
| `WEBHOOK_REPLAY_TARGET` | URL pública da API (ex.: `https://api.controleonline.com`); o tenant é resolvido por ela |
| `WEBHOOK_BATCH_SECONDS` | opcional, padrão 25 |
| `WORKER_METRICS_LOG` | opcional: arquivo das métricas de consumo (ver [Consumo medido](#consumo-medido-api-community1086)) |
| `WEBHOOK_SECRET_<PROVEDOR>` | os mesmos da API: os handlers conferem a assinatura (ex.: `WEBHOOK_SECRET_GITHUB`) |

Credenciais necessárias: acesso ao banco (central e tenants) e, por projeto Firebase, uma conta de serviço com
`datastore.entities.get/list/update/delete`.

## Agora: no servidor atual da API

Os workers ficam em `~/sistemas/controleonline/worker`, ao lado da API (`~/sistemas/controleonline/api`).

1. Publicar pelo workflow (ver [Deploy](#deploy)).
2. No servidor, conferir com `app:cron:run --dry-run` e `webhooks:firestore:consume --dry-run`.
3. No crontab, **trocar** (não somar) a linha do `app:cron:run` da API pela daqui. Duas linhas, uma em cada
   projeto, executariam todos os jobs duas vezes: as travas são por máquina e por comando, não bastam para isso.
   Os consumidores já em execução na pasta da API precisam terminar antes.

```cron
* * * * * cd ~/sistemas/controleonline/worker && /opt/alt/php85/usr/bin/php bin/console app:cron:run --env=prod --no-debug
```

4. Migrações de banco continuam sendo da API. **Não rodar migrações a partir daqui** (faltam módulos).
5. Manter as versões dos módulos iguais às da API (`scripts/sync-upstream.sh`): os dois usam o mesmo banco.

## Depois: Google

Contêiner com PHP 8.5 CLI. Os comandos curtos viram Cloud Run Jobs com Cloud Scheduler; os consumidores
longos precisam de instância sempre ligada. No Cloud Run a identidade do serviço substitui
`FIRESTORE_CREDENTIALS`, e o banco precisa aceitar o IP de saída (Cloud NAT). Nada disso foi criado.

## Sincronizar com a api-community

```bash
git switch -c task-<n> origin/dev
bash scripts/sync-upstream.sh master   # ou dev
```

O histórico deste repositório é o da api-community **sem** `postman/` e `.postman/`: commits antigos têm tokens
do Google e o GitHub recusa o push. Não liberar o bloqueio nem fazer merge direto do upstream. O script reescreve
os commits novos com o mesmo filtro (determinístico), usando o par gravado em `scripts/upstream-base`.

`KEEP` (arquivos daqui), `DROP` (removidos), workflows permitidos e módulos removidos ficam no topo do script.

Removidos: `controleonline/ead`, `health`, `report`, `spc-sdk`, `smoke-tests-playground`.

## Deploy

Manual, só produção: `.github/workflows/worker-deploy.yml` (Actions → *Deploy workers* → `environment=master`).
Não há gatilho por push. Publica sempre o `origin/master`, qualquer que seja a branch usada no disparo.

Segredos (os da organização, os mesmos do deploy de produção da API): `API_HOST`, `USER`, `CONTROLEONLINE`
(chave SSH), `PORT` e, para o salto pelo servidor de dev, `DEV_HOST`, `DEV_USER`, `DEV_PASS`.

- **Primeira vez:** clona o `master` na pasta dos workers e copia o `.env.local` da API (`chmod 600`).
- **Sempre:** `git reset --hard origin/master` (mantém `.env.local`, `vendor/` e `var/`), `composer install
  --no-dev` (ou `update` se o `composer.lock` local ficou velho), recria o cache e confere se os comandos
  `app:cron:run`, `tenant:messenger:consume` e `webhooks:firestore:consume` existem.
- **Nunca:** migração de banco nem mudança no crontab.

O `.env.local` não é recopiado: variável nova ou alterada na API precisa ser levada para o dos workers.
