# Lídmo — Plugin WordPress (v1) — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Entregar um plugin WordPress ("Lídmo", slug `lidmo`) que conecta um site à conta Lídmo, dispara mensagens WhatsApp (template aprovado) via `POST /v1/messages` a partir de gatilhos do WordPress, e fecha o laço de entrega recebendo os eventos `message.status` por webhook assinado, com log de envios no admin.

**Architecture:** Plugin PHP (PSR-4 `Lidmo\`, autoload via Composer) com cinco responsabilidades de fronteira clara (Triggers, Rules, Client, Dispatcher, Webhook receiver) mais três telas de admin. Todo envio é `type:"template"`. O envio é **assíncrono** (Action Scheduler quando presente; fallback `wp_cron`) para nunca bloquear a request do WordPress. A correlação envio↔status é **exata** via `client_reference` determinístico por (regra, evento), gerado pelo plugin e ecoado pelo backend no `message.status`. O receiver de webhook é uma rota REST pública cuja assinatura HMAC-SHA256 é verificada em toda entrega.

**Tech Stack:** PHP 7.4+ (testado em 8.x), WordPress 5.6+, Composer (PSR-4), `wp_remote_*` para HTTP, `$wpdb`/dbDelta para persistência (tabelas próprias), WP REST API para o webhook, Action Scheduler (quando presente) / `wp_cron` (fallback) para fila. **Testes:** PHPUnit; unidades puras (normalização de telefone, builder de payload, verificação de assinatura, mapeamento de erros do client com transporte stubbado) com **Brain Monkey** (mocka funções WP, sem WP/DB); código que toca `$wpdb` e a rota REST com a **suíte de integração do WordPress** via **wp-env** (`WP_UnitTestCase`). Licença **GPLv2-or-later**.

**Spec:** `/home/wesley/Projetos/lidmo-wp/docs/superpowers/specs/2026-12-18-lidmo-wordpress-plugin-design.md` (design aprovado). Os contratos de wire abaixo foram **verificados contra o código do backend `lidmo-bsp`** (branch `feature/messages-client-reference` / PR #8) em 2026-12-18.

## Global Constraints

Os requisitos de cada task incluem implicitamente esta seção inteira.

### Identidade e distribuição (WP.org)
- Slug ASCII do plugin: **`lidmo`**; nome de exibição **"Lídmo"**. Text domain: **`lidmo`**.
- Header do arquivo principal: `Requires PHP: 7.4`, `Requires at least: 5.6`, `License: GPLv2 or later`, `License URI: https://www.gnu.org/licenses/gpl-2.0.html`.
- Diretrizes do diretório WP.org (sem minificação opaca, sem phone-home não-declarado, sem tracking).

### Segurança (idiomas WordPress — "security first" do projeto, adaptado ao WP)
- Toda ação de admin exige `current_user_can('manage_options')` **e** verificação de nonce (`wp_verify_nonce` / `check_admin_referer`).
- **Sanitizar toda entrada** (`sanitize_text_field`, `wp_kses`, casts explícitos) e **escapar toda saída** (`esc_html`, `esc_attr`, `esc_url`). Nunca interpolar entrada em HTML/SQL.
- Todo acesso a `$wpdb` com `$wpdb->prepare()`; nunca concatenar valores.
- **Segredos:** API key e segredo de assinatura do webhook **nunca** são logados nem exibidos depois de salvos (só máscara). API key: constante `LIDMO_API_KEY` no `wp-config.php` tem precedência; alternativa `wp_options` com `autoload` **off**. Segredo do webhook idem (`LIDMO_WEBHOOK_SECRET` ou option autoload off), gerado pelo plugin.
- **Repositório público:** nenhuma chave, domínio interno ou dado de cliente em código, fixtures ou exemplos. A base URL da API é **configuração** (constante/option), não hardcode de domínio interno.
- **Dados pessoais (telefone):** enviar ao endpoint Lídmo só o necessário (telefone + variáveis mapeadas + `client_reference`); no log, destinatário **mascarado**; sem telemetria extra.

### Regra de negócio WhatsApp
- Mensagem iniciada pelo negócio → **sempre** `type:"template"`, nunca texto livre. Todo gatilho mapeia para um template **aprovado**.

### Contrato do backend Lídmo (valores fixos — usar verbatim)
- Autenticação: header `Authorization: Bearer <api_key>` (chave `lidmo_sk_…`) em **todas** as chamadas.
- `GET /v1/templates` → `200 {"data":[{ "name", "language", "category", "status", "components", ... }]}`. `components` é um array JSON (shape de componentes Meta). Usar **somente** templates com `status == "APPROVED"`. `?sync=false` pula o round-trip ao Meta.
- `GET /v1/assets` → `200 {"data":[{ "channel", "external_id", "name", "display_name", "status", ... }]}`. O campo `from` do envio (BE-1) = **`external_id`** do asset. Só considerar assets `channel=="whatsapp"` e `status` ativo.
- `POST /v1/webhook-endpoints` → body `{"url":"<https>","event_types":["message.status"],"signing_secret":"<opcional>"}`; resposta de criação inclui `signing_secret` **somente na criação** (listagem nunca devolve). `url` deve ser **https**. CRUD completo existe (GET/PATCH/DELETE).
- `POST /v1/messages` → body `{"channel":"whatsapp","to":"<digitos>","from":"<external_id, opcional>","client_reference":"<opcional, ≤255>","type":"template","template":{"name","language","components":[...]}}`. Resposta **202** `{"status":"accepted","channel":"...","to":"...","client_reference":"..."}`. Erros: **401** chave inválida; **402** `service_suspended` / `service_deactivated` (billing); **422** `invalid_client_reference` quando `client_reference` > 255 chars (e outras validações). `to` são **dígitos sem `+`** (ex.: `5547999990000`).
- **Webhook de entrada (relay):** o backend entrega POST com headers:
  - `X-Lidmo-Signature-256: sha256=<hex minúsculo de HMAC-SHA256(corpo_bruto, signing_secret)>`
  - `X-Lidmo-Timestamp: <unix segundos>`
  - `X-Lidmo-Event-Id: <id do evento>`
  - Corpo (envelope): `{ "id", "type", "channel", "tenant_id", "asset", "occurred_at", "data" }`.
  - Para `type == "message.status"`, `data` = `{ "provider_message_id", "status", "recipient_id"?, "error_code"?, "error_title"?, "client_reference"?, "timestamp" }`. O `status` segue os estados do provedor (ex.: `sent`/`delivered`/`read`/`failed`). A correlação ao envio é pelo `client_reference`.

### Correlação e idempotência
- `client_reference` **determinístico** por (regra, evento), formato `lidmo-wp:rule_{ruleId}:evt_{hash}` (`hash` = chave estável do evento, ex.: `sha1(trigger . '|' . identificador-estável-do-contexto)`), ≤255 chars. Serve ao **at-most-once local** (linha única no log) e à idempotência/correlação no backend (BE-2).

### Assíncrono
- A request do WordPress nunca espera a chamada HTTP externa. Enfileirar via **Action Scheduler** quando `as_enqueue_async_action()` existir; senão, fila leve via `wp_cron` (single event agendado imediato).

### i18n
- Todas as strings visíveis do admin envolvidas em `__()/esc_html__()/esc_attr__()` com text domain `lidmo`.

## Review Focus

Modos de falha implícitos na spec que o caminho feliz não exercita — cada um com o teste que o fixa, na task dona do código:

1. **Normalização de telefone BR bagunçado** (sem 9º dígito, com/sem DDI 55, fixo, com máscara/espaços, `0` na frente) → **Task 4**, tabela de casos incluindo entradas inválidas (negative control).
2. **Forja/replay/timestamp velho no webhook** → **Task 9**: corpo adulterado → 401; timestamp fora da janela (±300s) → 401; mesmo `X-Lidmo-Event-Id` reentregue → não avança duas vezes.
3. **Contagem de parâmetros do template divergente da definição** → **Task 6** (mismatch → erro de validação) e **Task 8** (validação pré-envio bloqueia e marca `invalid`, não enfileira).
4. **Billing bloqueado (402) e chave inválida (401) claros, sem retry infinito** → **Task 5** (mapeamento de erro) e **Task 8** (4xx → `failed` terminal, sem retry; só 5xx/rede faz backoff).
5. **Envio duplicado em retry / status duplicado** → **Task 8** (dedup local pela linha única de `client_reference`) e **Task 9** (dedup por `X-Lidmo-Event-Id` + guarda de estado monotônico).

## File Structure

Raiz do repositório = pasta do plugin `lidmo/`.

```
lidmo.php                         # arquivo principal: header WP + bootstrap
composer.json                     # PSR-4 "Lidmo\\" => "src/"
uninstall.php                     # limpeza na remoção (guardado por WP_UNINSTALL_PLUGIN)
readme.txt                        # formato WP.org (stable tag, tested up to, GPLv2+)
phpunit.xml.dist                  # suítes Unit e Integration
.wp-env.json                      # ambiente de integração (wp-env)
src/
  Plugin.php                      # container/wiring; registra hooks, admin, REST, triggers
  Support/Migrator.php            # roda migrações de schema (versionado em option)
  Settings/Credentials.php        # API key + segredo do webhook (constante > option)
  Api/Client.php                  # wrapper wp_remote_*: templates/assets/webhook/send
  Api/ApiException.php            # auth|billing|validation|transient (+ código/mensagem)
  Messaging/PhoneNormalizer.php   # E.164 (dígitos sem +) para Brasil
  Messaging/TemplateMessageBuilder.php  # monta template.components a partir da definição
  Messaging/ValidationException.php
  Persistence/RulesRepository.php # CRUD de regras
  Persistence/SendLogRepository.php # log de envios chaveado por client_reference
  Triggers/TriggerInterface.php
  Triggers/TriggerRegistry.php
  Triggers/UserRegisterTrigger.php
  Triggers/WooNewOrderTrigger.php
  Triggers/WooOrderStatusChangedTrigger.php
  Triggers/Cf7MailSentTrigger.php
  Triggers/CustomHookTrigger.php
  Dispatch/Dispatcher.php
  Dispatch/Queue/QueueInterface.php
  Dispatch/Queue/ActionSchedulerQueue.php
  Dispatch/Queue/WpCronQueue.php
  Dispatch/SendJob.php
  Webhook/SignatureVerifier.php
  Webhook/WebhookController.php
  Admin/ConnectionPage.php
  Admin/RulesPage.php
  Admin/SendLogPage.php
languages/
tests/
  bootstrap.php                   # carrega Brain Monkey (Unit) / wp test lib (Integration)
  Unit/
  Integration/
```

---

### Task 1: Bootstrap do plugin + harness de testes

**Files:**
- Create: `lidmo.php`, `composer.json`, `src/Plugin.php`, `src/Support/Migrator.php`, `phpunit.xml.dist`, `.wp-env.json`, `tests/bootstrap.php`, `tests/Unit/PluginBootstrapTest.php`, `tests/Integration/ActivationTest.php`

**Interfaces:**
- Produces: classe `Lidmo\Plugin` com `public static function boot(string $pluginFile): void` (idempotente) e `public function register(): void`; `Lidmo\Support\Migrator` com `public function migrate(): void` (lê/grava `get_option('lidmo_schema_version')`; lista de migrações registráveis via `public function add(int $version, callable $sql): void` — **vazia** neste task, preenchida na Task 3). Activation hook chama `Migrator::migrate()`.

- [ ] **Step 1: Teste de unidade (Brain Monkey) — boot registra hooks sem fatal.** `tests/Unit/PluginBootstrapTest.php`: ao chamar `Plugin::boot(__FILE__)`, espera que `register_activation_hook`/`add_action('plugins_loaded', ...)` sejam invocados (assert via expectativa Brain Monkey) e que uma segunda chamada a `boot` não registre de novo (idempotência).
- [ ] **Step 2: Rodar e ver falhar** (`composer test:unit` → `vendor/bin/phpunit --testsuite unit`): FAIL (classe não existe).
- [ ] **Step 3: Implementar** `lidmo.php` (header WP + `require autoload` + `Lidmo\Plugin::boot(__FILE__)`), `composer.json` (PSR-4, require-dev phpunit ^9, brain/monkey ^2), `src/Plugin.php`, `src/Support/Migrator.php` (migração vazia), `phpunit.xml.dist` (suites `unit` → `tests/Unit`, `integration` → `tests/Integration`), `tests/bootstrap.php` (detecta suíte: Brain Monkey para unit; `WP_TESTS_DIR` para integration), `.wp-env.json`.
- [ ] **Step 4: Rodar e ver passar** (`composer test:unit`).
- [ ] **Step 5: Teste de integração — ativação roda a migração sem erro.** `tests/Integration/ActivationTest.php` (`WP_UnitTestCase`): chamar o callback de ativação não lança e grava `lidmo_schema_version`. Rodar via wp-env (`composer test:integration`): PASS (sem tabelas ainda — lista vazia).
- [ ] **Step 6: Commit** (`chore(lidmo): plugin bootstrap, autoload and test harness`).

---

### Task 2: Credenciais (API key + segredo do webhook)

**Files:**
- Create: `src/Settings/Credentials.php`, `tests/Unit/CredentialsTest.php`

**Interfaces:**
- Consumes: constantes `LIDMO_API_KEY`, `LIDMO_WEBHOOK_SECRET` (opcionais); options `lidmo_api_key`, `lidmo_webhook_secret` (autoload `no`).
- Produces: `Lidmo\Settings\Credentials` com `getApiKey(): ?string`, `setApiKey(string $key): void`, `getWebhookSecret(): string` (gera e persiste se ausente), `regenerateWebhookSecret(): string`, `mask(string $secret): string` (só últimos 4). API base: `apiBaseUrl(): string` lendo constante `LIDMO_API_BASE_URL` (ou option `lidmo_api_base_url`); sem default de domínio interno hardcoded.

- [ ] **Step 1: Testes (Brain Monkey).** `getApiKey`: constante definida vence a option; sem constante usa a option; nenhum → `null`. `setApiKey` grava via `update_option(..., autoload=no)` e nunca via autoload. `getWebhookSecret`: primeira chamada gera (≥32 bytes aleatórios, hex/base64) e persiste; segunda devolve o mesmo. `mask("lidmo_sk_abcdef1234")` → algo como `••••1234`.
- [ ] **Step 2: Rodar e ver falhar** (classe não existe).
- [ ] **Step 3: Implementar** `Credentials` (precedência constante > option; `random_bytes` para o segredo; nunca ecoar valor cru).
- [ ] **Step 4: Rodar e ver passar.**
- [ ] **Step 5: Commit** (`feat(lidmo): credential store for api key and webhook secret`).

---

### Task 3: Persistência — schema + repositórios (regras e log)

**Files:**
- Modify: `src/Support/Migrator.php` (registrar migração `1` com as duas tabelas)
- Create: `src/Persistence/RulesRepository.php`, `src/Persistence/SendLogRepository.php`, `tests/Integration/RulesRepositoryTest.php`, `tests/Integration/SendLogRepositoryTest.php`

**Interfaces:**
- Consumes: `$wpdb`, `Migrator::add()` (Task 1).
- Produces:
  - Tabelas: `{$wpdb->prefix}lidmo_rules` (`id` PK, `trigger_id`, `template_name`, `template_language`, `recipient_source` (json), `bindings` (json), `sender_external_id`, `active` tinyint, timestamps) e `{$wpdb->prefix}lidmo_send_log` (`id` PK, `client_reference` **UNIQUE**, `rule_id`, `trigger_id`, `recipient_masked`, `sender_external_id`, `template_name`, `state`, `provider_message_id` null, `error_code` null, `error_title` null, `attempts` int, timestamps).
  - `RulesRepository`: `all(): array`, `activeForTrigger(string $triggerId): array`, `find(int $id): ?array`, `save(array $rule): int`, `delete(int $id): void`.
  - `SendLogRepository`: `insertPending(array $row): bool` (false se `client_reference` já existe — at-most-once), `findByClientReference(string $ref): ?array`, `advanceState(string $ref, string $state, array $extra = []): void` (**guarda monotônica**: ordem `pending < accepted < sent < delivered < read`; `failed`/`invalid` são terminais; nunca regride), `bumpAttempts(string $ref): int`, `paginate(int $page, int $perPage): array`.
  - Estados: `pending`, `accepted`, `invalid`, `failed`, `sent`, `delivered`, `read`.

- [ ] **Step 1: Testes de integração (wp-env).**
  - Migração cria as duas tabelas; `client_reference` tem índice UNIQUE.
  - `insertPending` duplicado (mesmo `client_reference`) → retorna `false`, uma linha só.
  - `advanceState` monotônico: `accepted→delivered` ok; `delivered→sent` **não** regride; `failed` não é sobrescrito por `sent`.
  - `recipient_masked` é guardado como veio (mascaramento é responsabilidade do chamador — Task 8).
  - `RulesRepository` round-trip: `save` → `find`/`all`/`activeForTrigger` (só `active=1` do trigger).
- [ ] **Step 2: Rodar e ver falhar.**
- [ ] **Step 3: Implementar** migração (dbDelta com SQL idempotente), os dois repositórios (todo acesso via `$wpdb->prepare`).
- [ ] **Step 4: Rodar e ver passar.**
- [ ] **Step 5: Commit** (`feat(lidmo): rules and send-log schema and repositories`).

---

### Task 4: Normalização de telefone para E.164 (Brasil)

**Files:**
- Create: `src/Messaging/PhoneNormalizer.php`, `tests/Unit/PhoneNormalizerTest.php`

**Interfaces:**
- Produces: `Lidmo\Messaging\PhoneNormalizer::toDigits(string $raw): ?string` — devolve os dígitos no formato aceito pelo backend em `to` (**com DDI, sem `+`**, ex.: `5511987654321`), ou `null` se não normalizável.

- [ ] **Step 1: Teste (tabela).** Casos:
  - `"(11) 98765-4321"` → `"5511987654321"`
  - `"11987654321"` → `"5511987654321"`
  - `"5511987654321"` → `"5511987654321"` (idempotente)
  - `"+55 11 98765-4321"` → `"5511987654321"`
  - `"11 3456-7890"` (fixo, 10 díg.) → `"551134567890"`
  - `"987654321"` (sem DDD) → `null` (não dá pra assumir DDD)
  - `""`, `"abc"`, `"123"` → `null`
  - 9º dígito: celular com 8 dígitos locais pós-DDD permanece como veio (não inventar dígito) **ou** regra explícita documentada no teste — fixar a decisão escolhida nos asserts.
- [ ] **Step 2: Rodar e ver falhar.**
- [ ] **Step 3: Implementar** (strip não-dígitos; tratar `0` à esquerda; aplicar DDI 55 quando ausente e o comprimento indicar número nacional BR com DDD; validar faixa de comprimento final 12–13 dígitos).
- [ ] **Step 4: Rodar e ver passar.**
- [ ] **Step 5: Commit** (`feat(lidmo): brazilian phone normalization to e164 digits`).

---

### Task 5: Client da API Lídmo

**Files:**
- Create: `src/Api/Client.php`, `src/Api/ApiException.php`, `tests/Unit/ClientTest.php`

**Interfaces:**
- Consumes: `Credentials` (Task 2), `wp_remote_get`/`wp_remote_post`/`wp_remote_retrieve_*`.
- Produces: `Lidmo\Api\Client` com `listTemplates(): array` (`GET /v1/templates`, devolve `data`), `listAssets(): array` (`GET /v1/assets`, devolve `data`), `registerWebhook(string $url, string $secret, array $eventTypes): array` (`POST /v1/webhook-endpoints`, devolve corpo com `id` + `signing_secret`), `send(array $payload): array` (`POST /v1/messages`, devolve corpo 202). Erros → `Lidmo\Api\ApiException` com `kind` ∈ {`auth`(401), `billing`(402), `validation`(422), `transient`(5xx/rede/timeout)} + `code`/`message` do corpo quando houver.

- [ ] **Step 1: Testes (Brain Monkey, transporte stubbado).**
  - `send`: assert URL = `{base}/v1/messages`, método POST, header `Authorization: Bearer <key>`, `Content-Type: application/json`, corpo = JSON do payload; 202 → devolve corpo decodificado.
  - Mapeamento: 401 → `ApiException kind=auth`; 402 com `{"code":"service_suspended"}` → `kind=billing` preservando o code; 422 `invalid_client_reference` → `kind=validation` com o code; 500 e `WP_Error` (rede) → `kind=transient`.
  - `listTemplates`/`listAssets` devolvem o array `data`; `registerWebhook` envia `event_types` e `url` e devolve `id`+`signing_secret`.
- [ ] **Step 2: Rodar e ver falhar.**
- [ ] **Step 3: Implementar** (`ApiException` primeiro; `Client` usando `Credentials::apiBaseUrl()` e `getApiKey()`; `wp_remote_retrieve_response_code`/`_body`; nunca logar a chave).
- [ ] **Step 4: Rodar e ver passar.**
- [ ] **Step 5: Commit** (`feat(lidmo): lidmo api client with normalized errors`).

---

### Task 6: Builder de payload de template

**Files:**
- Create: `src/Messaging/TemplateMessageBuilder.php`, `src/Messaging/ValidationException.php`, `tests/Unit/TemplateMessageBuilderTest.php`

**Interfaces:**
- Consumes: a definição do template (`components` de `GET /v1/templates`) + valores já resolvidos pelas regras.
- Produces: `Lidmo\Messaging\TemplateMessageBuilder::build(array $templateDef, array $values): array` → `['name'=>..., 'language'=>..., 'components'=>[...]]` pronto para o `template` do `POST /v1/messages`. Suporta: **body** (parâmetros de texto em ordem), **header** de texto, **header de mídia** (image/video/document por `link`), **botões** (quick-reply com `payload`; URL dinâmica via `sub_type:"url"`, `index`, `parameters`). Valida que a **quantidade de parâmetros** por componente bate com a definição; divergência → `ValidationException`.

- [ ] **Step 1: Testes.**
  - Body com 2 parâmetros → `components[0].type=="body"`, `parameters` na ordem.
  - Header de texto; header de mídia (image por `link`).
  - Botão quick-reply (payload) e botão URL dinâmica (`sub_type:"url"`, `index`, `parameters`).
  - **Mismatch**: definição pede 2 parâmetros no body, `values` traz 1 → `ValidationException`.
  - Componente desconhecido na definição → `ValidationException` (não silenciar).
- [ ] **Step 2: Rodar e ver falhar.**
- [ ] **Step 3: Implementar** (iterar os `components` da definição; montar cada tipo; validar contagem antes de devolver).
- [ ] **Step 4: Rodar e ver passar.**
- [ ] **Step 5: Commit** (`feat(lidmo): whatsapp template payload builder with validation`).

---

### Task 7: Registro de gatilhos + gatilho WP core (novo usuário)

**Files:**
- Create: `src/Triggers/TriggerInterface.php`, `src/Triggers/TriggerRegistry.php`, `src/Triggers/UserRegisterTrigger.php`, `tests/Unit/UserRegisterTriggerTest.php`, `tests/Unit/TriggerRegistryTest.php`

**Interfaces:**
- Produces:
  - `Lidmo\Triggers\TriggerInterface`: `id(): string`, `label(): string`, `hook(): string`, `argCount(): int`, `isAvailable(): bool`, `variables(): array` (chave→label, ex.: `user.display_name`), `phoneSources(): array`, `extract(array $hookArgs): array` (contexto → `['variables'=>[...], 'phones'=>[...]]`).
  - `Lidmo\Triggers\TriggerRegistry`: `register(TriggerInterface $t): void`, `available(): array`, `get(string $id): ?TriggerInterface`.
  - `UserRegisterTrigger` (hook `user_register`, 1 arg = `user_id`): variáveis `user.display_name/email/login`; phone sources: `user_meta:<key>` e `fixed`.
- Consumes: nada de rede.

- [ ] **Step 1: Testes.**
  - `TriggerRegistry`: só lista `available()` (`isAvailable()==true`); `get` por id.
  - `UserRegisterTrigger::extract([$userId])` (stub de `get_userdata`) → variáveis preenchidas; `isAvailable()` sempre true (WP core).
- [ ] **Step 2: Rodar e ver falhar.**
- [ ] **Step 3: Implementar.**
- [ ] **Step 4: Rodar e ver passar.**
- [ ] **Step 5: Commit** (`feat(lidmo): trigger registry and wp-core new-user trigger`).

---

### Task 8: Dispatcher + fila assíncrona + job de envio

**Files:**
- Create: `src/Dispatch/Dispatcher.php`, `src/Dispatch/Queue/QueueInterface.php`, `src/Dispatch/Queue/ActionSchedulerQueue.php`, `src/Dispatch/Queue/WpCronQueue.php`, `src/Dispatch/SendJob.php`, `tests/Unit/DispatcherTest.php`, `tests/Unit/SendJobTest.php`
- Modify: `src/Plugin.php` (registrar o Dispatcher nos hooks dos triggers ativos e o handler do job)

**Interfaces:**
- Consumes: `RulesRepository`, `SendLogRepository` (Task 3), `PhoneNormalizer` (Task 4), `Client` (Task 5), `TemplateMessageBuilder` (Task 6), `TriggerRegistry` (Task 7).
- Produces:
  - `Lidmo\Dispatch\Dispatcher::handle(string $triggerId, array $hookArgs): void` — resolve regras ativas; por regra: extrai contexto, resolve+normaliza telefone, busca a definição do template (cache de `listTemplates`), monta payload (`TemplateMessageBuilder`), **valida antes de enviar**; gera `client_reference` determinístico; `insertPending` (mascarando o destinatário); se `insertPending==false` (duplicado) → não reenfileira; senão enfileira `SendJob`. Falha de validação/telefone → log `invalid`, não enfileira.
  - `QueueInterface::enqueue(string $clientReference): void`; `ActionSchedulerQueue` (usa `as_enqueue_async_action` se existir) e `WpCronQueue` (fallback, `wp_schedule_single_event` imediato). Seleção por disponibilidade.
  - `Lidmo\Dispatch\SendJob::run(string $clientReference): void` — carrega log; monta payload final; `Client::send`; 202 → `advanceState(accepted, provider...)`; `ApiException kind∈{auth,billing,validation}` → `advanceState(failed, code/title)` **sem retry**; `kind=transient` → `bumpAttempts`; até 3 tentativas com backoff (1m, 5m, 30m) reenfileirando; esgotou → `failed`.
- Decisões registradas (eram "builder decide" no §15): **retry** = 3 tentativas, backoff 1m/5m/30m, só em `transient`; 4xx é terminal. Dedup local pela linha única de `client_reference`.

- [ ] **Step 1: Testes.**
  - `Dispatcher` (Brain Monkey + repos/memória + Client falso): evento válido → 1 `insertPending` + 1 `enqueue`; **mesmo evento de novo** (mesmo `client_reference`) → `insertPending` falso → **sem** segundo `enqueue`.
  - Telefone não-normalizável → log `invalid`, sem enqueue. Mismatch de parâmetros → `invalid`, sem enqueue.
  - `SendJob`: 202 → `accepted`; `billing` (402) → `failed` e **sem** reenfileirar; `transient` (5xx) → `bumpAttempts` + reenfileira; 3ª falha transient → `failed`.
- [ ] **Step 2: Rodar e ver falhar.**
- [ ] **Step 3: Implementar** (Dispatcher, filas, SendJob; wiring no `Plugin`).
- [ ] **Step 4: Rodar e ver passar** + suíte unit verde.
- [ ] **Step 5: Commit** (`feat(lidmo): async dispatcher, queue and send job with retry`).

---

### Task 9: Receiver de webhook (`message.status`)

**Files:**
- Create: `src/Webhook/SignatureVerifier.php`, `src/Webhook/WebhookController.php`, `tests/Unit/SignatureVerifierTest.php`, `tests/Integration/WebhookRouteTest.php`
- Modify: `src/Plugin.php` (`rest_api_init` → `register_rest_route('lidmo/v1','/webhook', ...)`)

**Interfaces:**
- Consumes: `Credentials::getWebhookSecret()` (Task 2), `SendLogRepository` (Task 3).
- Produces:
  - `Lidmo\Webhook\SignatureVerifier::verify(string $rawBody, string $signatureHeader, string $timestampHeader, string $secret, int $toleranceSeconds = 300): bool` — recomputa `sha256=` + hex HMAC-SHA256 com `hash_equals`; rejeita timestamp fora de ±tolerância.
  - `Lidmo\Webhook\WebhookController::handle(\WP_REST_Request $req): \WP_REST_Response` — rota POST `lidmo/v1/webhook`, `permission_callback __return_true`; verifica assinatura (401 se inválida/stale); dedup por `X-Lidmo-Event-Id` (tabela/transient de ids vistos); aceita só `type=="message.status"`; lê `data.client_reference`, localiza o log e `advanceState` conforme `data.status`; `error_code`/`error_title` em `failed`. Sempre 200/202 após verificação (mesmo log inexistente → no-op logado) para não provocar re-entrega; 401 só em assinatura inválida.
- Decisões registradas (§15): header de assinatura `X-Lidmo-Signature-256`; janela de tolerância **300s**; dedup por `X-Lidmo-Event-Id`.

- [ ] **Step 1: Testes.**
  - `SignatureVerifier` (unit): assinatura correta → true; corpo adulterado → false; `sha256=` ausente/errado → false; timestamp além de 300s → false.
  - Rota (integração): entrega válida de `message.status` avança o estado do log pela `client_reference`; assinatura inválida → 401, estado inalterado; mesmo `X-Lidmo-Event-Id` duas vezes → avança **uma** vez; `client_reference` desconhecida → 200 e no-op; `type != message.status` → ignorado.
- [ ] **Step 2: Rodar e ver falhar.**
- [ ] **Step 3: Implementar** (`SignatureVerifier` lê o corpo **bruto** da request; controller + registro da rota).
- [ ] **Step 4: Rodar e ver passar.**
- [ ] **Step 5: Commit** (`feat(lidmo): signed webhook receiver for message.status`).

---

### Task 10: Admin — tela de Conexão

**Files:**
- Create: `src/Admin/ConnectionPage.php`, `tests/Integration/ConnectionPageTest.php`
- Modify: `src/Plugin.php` (`admin_menu` → menu "Lídmo")

**Interfaces:**
- Consumes: `Credentials` (Task 2), `Client` (Task 5).
- Produces: `Lidmo\Admin\ConnectionPage` com `render(): void` e handlers `handleSaveKey()`, `handleTestConnection()`, `handleRegisterWebhook()`, `handleSetDefaultSender()` — todos guardados por `manage_options` + nonce. Estado de conexão derivado de `listTemplates` (200 conectado / 401 / 402 billing). Lista assets → seletor de remetente padrão (persistido em option). Registrar webhook: monta a URL REST (`rest_url('lidmo/v1/webhook')`, **https**), chama `Client::registerWebhook` com o segredo, persiste `id` do endpoint; mostra estado.

- [ ] **Step 1: Testes (integração, Client falso).**
  - Mapeamento de estado: `listTemplates` 200 → "conectado"; `ApiException auth` → "chave inválida"; `billing` → "billing".
  - `handleSetDefaultSender` persiste o `external_id` escolhido; `handleRegisterWebhook` persiste `endpoint_id` e marca "registrado".
  - Sem `manage_options` ou nonce inválido → ação negada (não altera options).
- [ ] **Step 2: Rodar e ver falhar.**
- [ ] **Step 3: Implementar** (página + handlers; escapar toda saída; mascarar a chave exibida).
- [ ] **Step 4: Rodar e ver passar.**
- [ ] **Step 5: Commit** (`feat(lidmo): admin connection screen`).

---

### Task 11: Admin — tela de Regras

**Files:**
- Create: `src/Admin/RulesPage.php`, `tests/Integration/RulesPageTest.php`
- Modify: `src/Plugin.php` (submenu)

**Interfaces:**
- Consumes: `RulesRepository` (Task 3), `TriggerRegistry` (Task 7), `Client::listTemplates`/`listAssets` (Task 5).
- Produces: `Lidmo\Admin\RulesPage` com `render()` (lista + formulário criar/editar) e `handleSave()`/`handleDelete()`/`handleToggleActive()` — `manage_options` + nonce. Formulário: gatilho → template **aprovado** → origem do destinatário → binding de cada variável do template (variável do gatilho ou literal) → remetente → ativo. Valida completude dos bindings; rejeita template não-aprovado.

- [ ] **Step 1: Testes (integração).**
  - `handleSave` persiste regra válida; `all()`/`activeForTrigger` refletem; `handleToggleActive` alterna.
  - Validação: binding faltando → erro, não persiste; template com `status != APPROVED` → rejeitado.
  - Capability/nonce negam a ação.
- [ ] **Step 2: Rodar e ver falhar.**
- [ ] **Step 3: Implementar.**
- [ ] **Step 4: Rodar e ver passar.**
- [ ] **Step 5: Commit** (`feat(lidmo): admin rules screen`).

---

### Task 12: Admin — tela de Log de envios

**Files:**
- Create: `src/Admin/SendLogPage.php`, `tests/Integration/SendLogPageTest.php`
- Modify: `src/Plugin.php` (submenu)

**Interfaces:**
- Consumes: `SendLogRepository::paginate` (Task 3).
- Produces: `Lidmo\Admin\SendLogPage::render()` — tabela paginada (data, gatilho, destinatário **mascarado**, remetente, template, estado ao vivo). Somente leitura; `manage_options`.

- [ ] **Step 1: Teste (integração).** Dado linhas no log, `render` lista com destinatário mascarado e paginação; sem `manage_options` → negado.
- [ ] **Step 2: Rodar e ver falhar.**
- [ ] **Step 3: Implementar** (escapar toda saída).
- [ ] **Step 4: Rodar e ver passar.**
- [ ] **Step 5: Commit** (`feat(lidmo): admin send-log screen`).

---

### Task 13: Gatilhos restantes (WooCommerce, CF7) + escape hatch (hook customizado)

**Files:**
- Create: `src/Triggers/WooNewOrderTrigger.php`, `src/Triggers/WooOrderStatusChangedTrigger.php`, `src/Triggers/Cf7MailSentTrigger.php`, `src/Triggers/CustomHookTrigger.php`, `tests/Unit/WooTriggersTest.php`, `tests/Unit/Cf7TriggerTest.php`, `tests/Unit/CustomHookTriggerTest.php`
- Modify: `src/Plugin.php` (registrar no `TriggerRegistry`)

**Interfaces:**
- Produces: triggers implementando `TriggerInterface` (Task 7). Woo: `isAvailable()` só com `class_exists('WooCommerce')`; hooks `woocommerce_new_order` / `woocommerce_order_status_changed`; variáveis `order.number/total/status`, `billing.first_name`; phone source = telefone do pedido ou fixo. CF7: `isAvailable()` só com CF7 ativo; hook `wpcf7_mail_sent`; variáveis `form.<campo>`; phone = campo do form ou fixo. `CustomHookTrigger`: configurado pelo admin (nome do hook + nº de args + rótulos) → variáveis posicionais `arg.0..n`.

- [ ] **Step 1: Testes.** Cada trigger: `isAvailable()` depende da fonte (stub `class_exists`/função); `extract()` com args do hook → variáveis esperadas; `CustomHookTrigger` mapeia args posicionais pelos rótulos.
- [ ] **Step 2: Rodar e ver falhar.**
- [ ] **Step 3: Implementar.**
- [ ] **Step 4: Rodar e ver passar.**
- [ ] **Step 5: Commit** (`feat(lidmo): woo, cf7 and custom-hook triggers`).

---

### Task 14: Empacotamento — i18n, readme.txt, uninstall, docs

**Files:**
- Create: `uninstall.php`, `readme.txt`, `languages/lidmo.pot`
- Modify: `src/Plugin.php` (`load_plugin_textdomain('lidmo')`), telas de admin (envolver strings em `__()`), `docs/superpowers/specs/...` não; `docs/delivery-plan` se existir no repo
- Test: `tests/Integration/UninstallTest.php`, `tests/Unit/I18nTest.php`

**Interfaces:**
- Produces: text domain carregado; `uninstall.php` guardado por `if (!defined('WP_UNINSTALL_PLUGIN')) exit;` removendo options (`lidmo_*`) e tabelas; `readme.txt` no formato WP.org (`Stable tag`, `Tested up to`, `Requires PHP: 7.4`, `License: GPLv2 or later`).

- [ ] **Step 1: Testes.** `I18nTest`: `load_plugin_textdomain` é chamado com `lidmo`. `UninstallTest` (integração): após o fluxo de uninstall, options `lidmo_*` e as tabelas não existem.
- [ ] **Step 2: Rodar e ver falhar.**
- [ ] **Step 3: Implementar** (varrer strings de admin → `__()/esc_html__`; `uninstall.php`; `readme.txt`; gerar `.pot`).
- [ ] **Step 4: Rodar e ver passar** + suíte completa (`composer test`) verde.
- [ ] **Step 5: Commit** (`chore(lidmo): i18n, readme.txt and uninstall cleanup`).

---

## Notas de execução

- **Ordem / dependências:** 1 → 2 → 3; depois 4, 5, 6 e 7 são independentes entre si (todos após 1; 7 não depende de rede). 8 depende de 3,4,5,6,7. 9 depende de 2,3. 10 depende de 2,5. 11 depende de 3,5,7. 12 depende de 3. 13 depende de 7 (e é consumido por 8 via registro). 14 por último. Primeiro corte vertical que prova o cano inteiro: **1→2→3→4→5→6→7→8→9→10** (conectar → regra mínima → enviar → confirmar entrega) com o gatilho WP-core; 11–14 completam o v1.
- **Repositório novo:** `~/Projetos/lidmo-wp` ainda **não** é repositório git nem existe no GitHub. Inicializar o git local e o primeiro commit é parte da execução; **criar o repositório público no GitHub e dar push é ação externa e fica para instrução explícita do usuário** (criar repositório/conta é decisão dele).
- **Isolamento:** executar em worktree isolado (superpowers:using-git-worktrees). Como o repo nasce agora, a base é a própria `main` inicial; merge/push só sob instrução explícita.
- **Ambiente de integração:** wp-env requer Docker. Se indisponível no ambiente de execução, o implementer deve sinalizar (BLOCKED) em vez de pular os testes de integração; as unidades (Brain Monkey) rodam sem Docker.
- **Base URL / domínio da API:** configurável (`LIDMO_API_BASE_URL`); **confirmar com o usuário** o valor público antes do release (não hardcodar domínio interno em repo público).
- **Atribuição:** mensagens de commit terminam com `Claude-Session: https://claude.ai/code/session_01PHFBTemqzgAHeM4B5B3TiQ`.

## Itens a confirmar com o usuário antes/durante a execução

- Base URL pública da API Lídmo (acima).
- Se o v1 realmente inclui as três telas + todos os gatilhos (13) ou se o primeiro entregável deve ser só o corte vertical (1–10) para validar o cano. O design diz "dentro do v1"; o plano permite parar em 10 e seguir.
