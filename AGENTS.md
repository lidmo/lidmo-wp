# lidmo-wp — Contexto do Repositório

> Plugin **WordPress / WooCommerce** da Lídmo (GPL-2.0-or-later, PHP ≥7.4,
> WP 5.6–7.2). Estado atual: **`main`, tag `v0.1.1`, publicado no WordPress.org**
> ([`wordpress.org/plugins/lidmo`](https://wordpress.org/plugins/lidmo/) — aprovado
> 2026-12-30, 1º deploy SVN em 2027-01-02). Inclui as correções do review
> WordPress.org ("External services", composer.json no pacote, remoção do
> `load_plugin_textdomain`) + hardening da assinatura do Relay com
> `X-Lidmo-Signature`. **`deploy.yml` publica no SVN a cada GitHub Release**
> (secrets `SVN_USERNAME`/`SVN_PASSWORD` setados; o 10up action tira o prefixo
> `v`, logo `v0.1.1` → `tags/0.1.1`).

## Papel e contrato com o `lidmo-bsp`

Adapter fino — consome **apenas** a API pública do `lidmo-bsp` (default
`https://api-bsp.lidmo.app`, override via constante `LIDMO_API_BASE_URL`):

- Autenticação por API key (`lidmo_sk_`).
- Envio de **templates WhatsApp aprovados** com `from` e `client_reference` em
  `POST /v1/messages`.
- Webhook assinado (exige HTTPS no site WP) para atualizar status de entrega no
  log local.
- Triggers: novo usuário, WooCommerce (novo pedido e mudança de status),
  Contact Form 7 (`mail_sent`) e action hooks customizados.
- Execução em background via Action Scheduler (quando disponível) ou WP-Cron.

## Estrutura (`src/`)

`Admin/`, `Api/`, `Dispatch/`, `Messaging/`, `Persistence/`, `Settings/`,
`Support/`, `Triggers/`, `Webhook/`, `Plugin.php`. Uninstall remove options,
transients e tabelas (`uninstall.php`).

## Comandos e CI (`.github/workflows/{ci,deploy}.yml`)

```bash
composer test:unit         # PHPUnit unit (Brain Monkey)
composer test:integration  # PHPUnit integration via @wordpress/env
```

## Manutenção

- Em nova release ou mudança de contrato/triggers, atualize
  `../lidmo-bsp/docs/delivery-plan.md` (§18) e
  `../lidmo-bsp/docs/integration-channels-map.md`.
- `CLAUDE.md` contém apenas `@AGENTS.md`; edite sempre este arquivo.
- Mantenha compatibilidade com PHP ≥7.4 e regras do WordPress.org Plugin Check.
