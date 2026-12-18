# Lídmo — Plugin WordPress — Design (v1)

**Data:** 2026-12-18
**Status:** rascunho para aprovação
**Repositório:** `~/Projetos/lidmo-wp` (projeto novo, PHP; destino: repositório **público** no GitHub)
**Backend consumido:** API Lídmo (`lidmo-bsp`, Go) — contrato público em `/v1/*`
**Dependência de backend:** este v1 inclui **duas mudanças no `lidmo-bsp`** (ver §6). O plugin é construído já contra elas.

---

## 1. Intenção e porquê

O produto central da Lídmo é **envio de mensagens** (WhatsApp, via o broker
Lídmo). Este plugin leva esse produto para onde as pessoas já estão: o
**WordPress**. O objetivo não é vender "loja no WhatsApp" para quem já roda
WooCommerce, nem provar um fluxo end-to-end — é **aquisição**: desenvolver
plugins para plataformas de grande base instalada é um dos caminhos mais fortes
para captar clientes dos produtos Lídmo.

O plugin conecta um site WordPress à conta Lídmo e dispara mensagens WhatsApp a
partir de eventos do próprio WordPress — notificações, avisos, confirmações,
relatórios, etc. WooCommerce é **um** dos casos suportados, não o foco.

O foco do v1 é concreto: **garantir o WhatsApp conectado e um fluxo de mensagens
passando pelo broker Lídmo, com confirmação de entrega de volta no WordPress**,
configurável pelo admin do site.

## 2. Goals (v1)

1. **Conectar** o site à conta Lídmo: o admin cola uma API key (`lidmo_sk_…`),
   o plugin valida a conexão, lista os templates aprovados e os números ativos
   do tenant, e **registra um endpoint de webhook** na Lídmo para receber status
   de entrega.
2. **Escolher o número remetente** quando o tenant tem mais de um número ativo
   (depende da mudança de backend BE-1, §6).
3. **Configurar gatilhos**: para cada gatilho, o admin escolhe um template
   aprovado, de onde sai o telefone do destinatário, e como preencher as
   variáveis do template.
4. **Gatilhos curados embutidos** (prontos, com UI própria) + **escape hatch de
   hook customizado** para cobrir casos de nicho (abordagem C).
5. **Enviar**: no disparo do gatilho, o plugin monta a mensagem e envia via
   `POST /v1/messages`, com **referência de cliente** para idempotência e
   correlação (BE-2, §6), em despacho de segundo plano.
6. **Confirmar entrega**: receber os eventos `message.status` da Lídmo via
   webhook assinado e atualizar o log de cada envio (enviado / entregue / lido /
   falhou), correlacionando **exatamente** pelo identificador do envio.
7. **Log de envios** no admin: o que foi enviado, para quem, com qual template,
   de qual número, e o estado de entrega ao vivo.

Critério de "pronto": a partir de um WordPress limpo, um admin conecta a conta,
escolhe o número remetente (se houver mais de um), liga um gatilho a um template;
quando o evento acontece, o plugin valida o que consegue localmente, envia (202),
e o **estado de entrega real** aparece no log do WordPress conforme a Lídmo
entrega os eventos `message.status` de volta.

## 3. Non-goals (v1)

- **Pix / cobrança.** Fora de foco agora. O plugin não cria cobranças.
- **Conector / política central.** O plugin NÃO usa `POST /v1/connector/events`.
  Quem decide "quando mandar e qual template" é o plugin, no site do contratante
  — não uma regra central no backend Lídmo.
- **Gatilhos agendados / por tempo** (lembrete de curso, relatório semanal). São
  um mecanismo diferente (cron/agenda) e vão para o v2. Ver §17.
- **Recebimento / inbox de mensagens de entrada no WordPress.** v1 recebe apenas
  **status de entrega** (`message.status`), não mensagens de contatos
  (`message.received`). Ver §17.
- **Criar/editar templates a partir do WordPress.** O plugin usa os templates já
  aprovados no console; a criação continua no console Lídmo.
- *(Nenhum tipo de componente de template fica de fora do v1: body, header de
  texto/mídia e botões são todos suportados — ver §12 e §15.)*

## 4. Anti-goals (o que faria isso falhar mesmo "funcionando")

- Virar "plugin de lojista". WooCommerce é um caso entre vários; o título e o
  posicionamento são de **mensagens**, não de e-commerce.
- Enviar texto livre iniciado pelo negócio. Violaria a regra do WhatsApp (§5) e
  derrubaria a entrega. Todo envio do v1 é **template aprovado**.
- Vazar a API key, o segredo de assinatura do webhook, ou dados do site. Repo é
  público; segurança é requisito, não detalhe.
- Mostrar "aceito" e parar aí. O v1 existe justamente para fechar o laço de
  entrega; um envio sem status de volta é meio produto.

## 5. Restrições

- **WhatsApp (regra de negócio, não escolha de design):** mensagem iniciada pelo
  negócio fora da janela de 24h **só pode ser template aprovado**. Notificação,
  aviso e relatório são todos iniciados pelo negócio → o plugin **sempre** manda
  `type: "template"`, nunca texto livre. "Mapear gatilho → template" é exigência
  da plataforma.
- **WordPress.org:** slug ASCII `lidmo` (nome de exibição "Lídmo"); seguir as
  diretrizes do diretório; licença **GPLv2 ou posterior** (obrigatório para
  distribuição no WP.org).
- **Codebase separado:** PHP, repositório próprio e público. Independente do Go.
- **Piso de versão:** **PHP 7.4+**, testado em 8.x (maximiza alcance de
  instalação, servindo à aquisição).
- **Segurança da API key e do segredo de webhook:** o WordPress não tem cofre de
  segredos nativo. Suportar a chave via constante no `wp-config.php` (preferido,
  fora do banco) e, como alternativa, campo salvo em `wp_options` (autoload off).
  O segredo de assinatura do webhook é gerado pelo plugin e guardado com a mesma
  proteção. Documentar a limitação.
- **Entrega assíncrona + confirmação por webhook:** `POST /v1/messages` retorna
  **202 Accepted** sem id de mensagem e resolve número/template/entrega depois no
  worker. A confirmação de entrega chega **separadamente**, via o evento
  `message.status` que a Lídmo entrega ao endpoint do plugin. O plugin correlaciona
  os dois pela **referência de cliente** que ele mesmo gera (BE-2, §6).
- **Webhook de entrada exposto:** o plugin precisa expor uma rota pública
  (REST do WordPress) para receber os eventos, e **verificar a assinatura HMAC**
  de cada entrega antes de processá-la. Entrega não assinada/!inválida é
  descartada.
- **Billing guard:** `POST /v1/messages` fica atrás de um guard de billing no
  backend. O plugin precisa tratar com clareza uma resposta de billing bloqueado
  (402 `service_suspended` / `service_deactivated`).

## 6. Mudanças no backend `lidmo-bsp` (parte do v1)

Duas mudanças pequenas e contidas, no repositório Go, que o plugin consome.
Mecanismo detalhado fica para o plano; aqui está o contrato.

- **BE-1 — Remetente no envio (multi-número).** Hoje o DTO de `POST /v1/messages`
  (`sendMessageRequest`) não tem campo de remetente, e o core resolve o asset
  ativo do tenant; com mais de um número ativo isso dá erro de ambiguidade
  (`ResolveAsset` → `ErrAssetNotFound`). O core **já** tem `OutboundMessage.From`
  e `ResolveAsset` sabe usá-lo — falta só expor no DTO HTTP. Mudança: adicionar
  um campo opcional de remetente (ex.: `from`, o `phone_number_id`/external id do
  asset) ao DTO, repassá-lo para `OutboundMessage.From`. Vazio → comportamento
  atual (um número ativo). Preenchido → envia por aquele número.

- **BE-2 — Referência de cliente (idempotência + correlação exata).** Hoje o
  envio retorna 202 sem id e não aceita chave; o evento `message.status` é
  chaveado pelo `provider_message_id` (wamid) que o plugin nunca conhece.
  Mudança: aceitar no DTO de envio uma **referência de cliente** opcional
  (string, ex.: `client_reference`), que o backend (a) usa para **deduplicar** o
  envio por tenant (envio repetido com a mesma referência não reenfileira), e
  (b) **persiste junto ao outbound message** e **ecoa no `Data` do evento
  `message.status`** (`statusData`). Assim o plugin correlaciona o status de volta
  **exatamente** ao envio que fez. Opcional: devolver a referência no corpo do 202
  para confirmação imediata. Toca DTO (`internal/api/messages.go`), aplicação
  (dedup no enqueue/send), persistência (`messages.go`: coluna + lookup) e relay
  (`internal/application/relay.go`: incluir a referência em `statusData`).

Ambas são retrocompatíveis (campos opcionais; ausência = comportamento atual).

## 7. Abordagens consideradas

Todas partem da mesma premissa (confirmada): envio via `POST /v1/messages` com a
API key; o plugin seleciona o template por tipo de gatilho; o destinatário é
decidido pelo contratante (admin do site), por gatilho.

- **A — Curadoria (integrações embutidas).** Conjunto fixo de gatilhos prontos
  (WP core, WooCommerce, Contact Form 7), cada um com UI própria. Simples,
  opinativo, rápido de ficar útil; cobre o comum, não "qualquer" evento.
- **B — Mapeador genérico de hooks.** O admin liga qualquer action hook do
  WordPress a um envio, mapeando argumentos para variáveis. Máxima flexibilidade;
  UX complexa e arriscada para admin não-técnico.
- **C — Híbrido (ESCOLHIDA).** Curadoria dos gatilhos comuns (A) + uma receita
  "hook avançado" (B) como escape para casos de nicho. Começa útil e opinativo,
  sem travar o nicho.

**Escolha: C.** O foco do v1 (provar o cano com menor risco de UX, servindo à
aquisição de público não-técnico) pede a curadoria; o escape hatch garante que o
plugin "atende a diversidade do WordPress" sem precisar de uma integração
embutida para cada caso. A arquitetura nasce preparada para A e B coexistirem.

## 8. Arquitetura (componentes internos do plugin)

Cinco responsabilidades, com fronteiras claras:

1. **Triggers (gatilhos).** Cada gatilho é um provider que declara:
   - um action hook do WordPress em que se registra;
   - a lista de **variáveis disponíveis** do contexto do evento (ex.:
     `user.display_name`, `order.total`, `form.field_email`);
   - as **origens de telefone** possíveis (ex.: telefone do pedido, meta do
     usuário, campo do formulário, número fixo).
   Um gatilho só fica disponível se o plugin-fonte existir (ex.: o gatilho Woo só
   aparece com WooCommerce ativo).
2. **Rules (regras/mapeamento).** Liga um gatilho a: template escolhido +
   resolução do destinatário + binding de cada variável do template + número
   remetente. Persistido (ver §12). Uma regra pode estar ativa/inativa.
3. **Client (cliente da API Lídmo).** Wrapper fino sobre `wp_remote_*`:
   autentica com `Authorization: Bearer <api_key>`, expõe `list_templates()`
   (`GET /v1/templates`), `list_assets()` (`GET /v1/assets`),
   `register_webhook()` (`POST /v1/webhook-endpoints`) e `send(payload)`
   (`POST /v1/messages`). Normaliza erros (401, 402/billing, 422, 5xx).
4. **Dispatcher (despacho).** Registrado no hook do gatilho; no disparo, resolve
   a(s) regra(s) ativa(s), monta o payload de template, gera a **referência de
   cliente** e **enfileira** o envio em segundo plano (ver §10). Grava uma entrada
   de log por envio.
5. **Webhook receiver (recebimento de status).** Rota REST pública do WordPress;
   **verifica a assinatura HMAC** de cada envelope, aceita só `message.status`,
   localiza o log pela referência de cliente e **avança o estado** do envio
   (enviado / entregue / lido / falhou). Idempotente por `id` do evento.

A "receita de hook avançado" (B) é um Trigger especial, configurado pelo admin:
nome do hook + mapeamento posicional de argumentos → variáveis.

## 9. Gatilhos do v1

**Curados (embutidos):**

| Fonte | Evento | Destinatário típico (admin decide) | Variáveis exemplo |
|---|---|---|---|
| WP core | Novo usuário registrado (`user_register`) | o próprio usuário, ou número fixo (admin) | `user.display_name`, `user.email`, `user.login` |
| WooCommerce | Pedido criado / mudança de status (`woocommerce_new_order`, `woocommerce_order_status_changed`) | cliente (telefone do pedido) ou número fixo | `order.number`, `order.total`, `order.status`, `billing.first_name` |
| Contact Form 7 | Envio de formulário (`wpcf7_mail_sent`) | número fixo (admin), ou um campo de telefone do form | campos do formulário (`form.<campo>`) |

**Primeiro corte vertical:** **WP core (novo usuário)** — não depende de outro
plugin e prova o cano completo (conectar → regra → enviar → confirmar entrega) em
qualquer WordPress. Woo e CF7 vêm em seguida, dentro do v1.

**Escape hatch (avançado):**

- **Hook customizado.** Admin informa um action hook + quantos argumentos ele
  recebe + rótulos; os argumentos viram variáveis mapeáveis. Para quem precisa de
  um evento que a curadoria não cobre (LMS, plugins de nicho).

Em todos os casos o destinatário é **regra do contratante**, não da Lídmo: o
admin escolhe a origem do telefone por gatilho.

## 10. Fluxo de conexão ("WhatsApp conectado")

1. Admin obtém uma API key no console Lídmo (`POST /v1/api-keys` → `lidmo_sk_…`).
2. No plugin, informa a chave (constante no `wp-config.php` **ou** campo de
   configuração).
3. O plugin valida chamando `GET /v1/templates` com `Authorization: Bearer`:
   - **200** → conectado; guarda/exibe os templates aprovados para o mapeamento.
   - **401** → chave inválida; orienta.
   - **402** → conta sem billing ativo (`service_suspended`/`service_deactivated`).
4. O plugin chama `GET /v1/assets` para listar os números ativos: **0** → avisa
   "nenhum número conectado"; **1** → usa como padrão; **>1** → o admin escolhe o
   remetente (padrão + por regra), usando BE-1.
5. O plugin **gera um segredo de assinatura** e registra um endpoint de webhook
   via `POST /v1/webhook-endpoints` apontando para sua rota REST, filtrando
   `event_types=["message.status"]`. Guarda o id do endpoint e o segredo.
6. "WhatsApp conectado" aqui significa: a conta Lídmo do tenant já tem número
   WhatsApp ativo (provisionado no produto Lídmo existente), a chave resolve esse
   tenant, e o webhook de status está registrado. O plugin **não** faz onboarding
   de número; ele consome o que o tenant já tem.

## 11. Fluxo de envio e confirmação

1. Evento acontece no WordPress → hook do gatilho dispara → Dispatcher roda.
2. Dispatcher resolve as regras ativas daquele gatilho.
3. Para cada regra: resolve e **normaliza o telefone para E.164** (tratamento
   Brasil: DDI 55, DDD, 9º dígito), preenche as variáveis do template a partir do
   contexto do evento, seleciona o número remetente da regra, e **valida antes de
   enviar** — telefone normalizável e contagem de parâmetros batendo com a
   definição do template (`GET /v1/templates`). Falha → log `invalid`, não enfileira.
4. Gera uma **referência de cliente** determinística/única por (regra, evento) e
   grava o log `pending` com ela. Enfileira em segundo plano. A referência serve
   tanto ao at-most-once local quanto à idempotência/correlação no backend (BE-2).
5. O job de background chama `POST /v1/messages` com `from` (BE-1) e
   `client_reference` (BE-2):
   - **202** → log `accepted`. O backend dedup garante que um reenfileiramento
     com a mesma referência não gera envio duplicado.
   - **4xx/5xx na resposta HTTP** (401, 402, 422…) → log `failed` com
     código/mensagem; política de retry em §14.
6. Depois, a Lídmo entrega eventos `message.status` ao webhook do plugin. O
   receiver verifica a assinatura, lê a `client_reference` do `Data`, localiza o
   log e avança o estado: `accepted → sent → delivered → read`, ou `→ failed`.
   Correlação **exata** pela referência; sem adivinhação.

**Despacho assíncrono:** a request do WordPress (ex.: finalizar um pedido) não
pode esperar uma chamada HTTP externa. Proposta: usar **Action Scheduler**
quando presente (vem com WooCommerce e é o padrão do ecossistema) e, quando
ausente, uma fila leve baseada em `wp_cron`. Decisão de implementação em §14.

**Payload de envio (exemplo):**

```json
POST /v1/messages
Authorization: Bearer lidmo_sk_xxx
{
  "channel": "whatsapp",
  "to": "5547999990000",
  "from": "<phone_number_id do asset>",
  "client_reference": "lidmo-wp:rule_12:evt_9f3a…",
  "type": "template",
  "template": {
    "name": "pedido_confirmado",
    "language": "pt_BR",
    "components": [
      { "type": "body", "parameters": [ {"type":"text","text":"1234"}, {"type":"text","text":"R$ 150,00"} ] }
    ]
  }
}
```

Resposta **202**: `{ "status": "accepted", "channel": "whatsapp", "to": "…", "client_reference": "…" }`.

## 12. Contrato consumido da API Lídmo

| Uso | Método/rota | Observações |
|---|---|---|
| Autenticação | header `Authorization: Bearer lidmo_sk_…` | mesma chave para todas as chamadas |
| Listar templates | `GET /v1/templates` | conexão e mapeamento; traz os `components` de cada template |
| Listar números ativos | `GET /v1/assets` | conexão: 0 → sem número; 1 → padrão; >1 → admin escolhe (BE-1) |
| Registrar webhook | `POST /v1/webhook-endpoints` | URL do plugin + segredo de assinatura + `event_types:["message.status"]`; CRUD completo existe (GET/PATCH/DELETE) |
| Enviar mensagem | `POST /v1/messages` | `type:"template"`, `from` (BE-1), `client_reference` (BE-2); retorna 202; atrás do billing guard |
| Receber status | webhook `message.status` → rota REST do plugin | envelope assinado (HMAC); `Data` = `{ provider_message_id, status, recipient_id, client_reference }` |
| Log de entregas (Lídmo) | `GET /v1/webhook-deliveries` | opcional: diagnóstico de entregas do lado do broker |

Conteúdo de template (do core Lídmo): `{ name, language, components[] }`, onde
cada component tem `type` e `parameters[]`. v1 suporta **todos** os tipos de
componente do template: **body (texto)**, **header (texto e mídia)** e **botões**
(quick-reply e call-to-action de URL dinâmica), montando o component de botão com
`sub_type`/`index`/`parameters` conforme a definição vinda de `GET /v1/templates`.

**Envelope de relay (entrada):** `{ id, type, channel, tenant_id, asset,
occurred_at, data }`, assinado por HMAC com o segredo do endpoint. O plugin
verifica a assinatura, deduplica por `id`, e trata só `type == "message.status"`.

## 13. Persistência e segurança

- **Regras de mapeamento:** persistidas no WordPress (CPT interno ou tabela
  própria — decisão em §14), nunca em memória.
- **Log de envios:** uma linha por envio, chaveada pela **referência de cliente**,
  com estado (`pending`/`accepted`/`invalid`/`failed`/`sent`/`delivered`/`read`),
  template, número remetente, destinatário (mascarado) e carimbos de tempo.
- **API key:** preferir constante `LIDMO_API_KEY` no `wp-config.php`. Alternativa:
  `wp_options` com `autoload` off. Nunca logar; nunca exibir depois de salva.
- **Segredo de assinatura do webhook:** gerado pelo plugin, guardado com a mesma
  proteção da API key; usado só para verificar entregas de entrada.
- **Rota de webhook:** pública por necessidade, mas **toda entrega é verificada
  por HMAC** antes de qualquer efeito; entrega inválida é descartada e logada.
- **Nenhum dado privado no repositório** (público): sem chaves, sem domínios
  internos, sem dados de cliente nos fixtures/exemplos.
- **Capabilities:** só administradores (`manage_options`) configuram conexão e
  regras.
- **Saída de dados:** o plugin envia ao endpoint Lídmo apenas o necessário
  (telefone + variáveis do template mapeadas + referência de cliente). Sem
  telemetria extra.

## 14. Admin UI (telas)

1. **Conexão:** campo da API key (ou aviso de que está por constante), botão
   "testar conexão", estado (conectado / erro / billing), seletor do número
   remetente padrão (quando >1), e estado do webhook de status (registrado / erro).
2. **Regras:** lista de regras; criar/editar = escolher gatilho → template →
   mapear destinatário → mapear cada variável → escolher número remetente →
   ativar/inativar.
3. **Log de envios:** tabela com data, gatilho, destinatário (mascarado), número,
   template, e **estado de entrega ao vivo** (`pending → accepted → sent →
   delivered → read`, ou `invalid`/`failed`), atualizado pelos webhooks.

## 15. O que fica para o builder decidir

- Estrutura de pastas e se usa algum scaffolding/boilerplate de plugin.
- Persistência das regras: CPT vs tabela própria vs options.
- Mecanismo exato de fila: Action Scheduler quando presente; fallback `wp_cron`.
- Política de retry em falha de envio (backoff, nº de tentativas, quando marcar
  `failed`).
- Formato exato do mapeamento de variáveis de cada gatilho curado.
- Rota e forma exata da verificação HMAC do webhook (header de assinatura, janela
  de tolerância de timestamp).
- Suporte a header de **mídia** no template: como o admin fornece a mídia (URL vs
  upload) no v1.
- Suporte a **botões**: quais campos o admin preenche por sub-tipo (parâmetro da
  URL dinâmica em botão de URL; payload em quick-reply), e a UI de mapeamento.
- Internacionalização (i18n) das strings do admin.
- Mecanismo exato do dedup/idempotência no backend (BE-2): tabela própria vs
  reuso do padrão de `idempotency_keys`; e onde persistir o vínculo
  `client_reference ↔ provider_message_id` (coluna em `messages`).

## 16. Decisões registradas (resolvidas com o usuário)

- **Entrega real no v1** via webhook `message.status` (não v2). Exige BE-2 para
  correlação exata.
- **Multi-número no v1** com escolha de remetente. Exige BE-1.
- **Todos os componentes de template no v1:** body, header de texto/mídia e
  botões (quick-reply e URL dinâmica).
- **Primeiro gatilho:** WP core (novo usuário).
- **Piso PHP:** 7.4+.
- **Idempotência no envio:** implementada como BE-2 (a tabela `idempotency_keys`
  existente só dedupe webhooks de entrada; o envio não tinha chave).

## 17. Fora de escopo / v2

- Gatilhos agendados: lembrete de curso (LMS), relatórios periódicos. Mecanismo
  de agenda (cron) distinto dos eventos.
- Recebimento/inbox de mensagens de **entrada** (`message.received`) no WordPress.
- Integrações curadas adicionais (outros plugins de formulário, LMS, etc.).
- Criação de templates a partir do WordPress.
