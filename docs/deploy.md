# Guia de deploy (staging)

Estado em 10/12/2026. Alojamento partilhado cPanel, sem SSH. A aplicação está em
`/public_html/sistemas/frotapro/` (o código Laravel fica em `core/`).

## Como funciona o deploy automático

1. Um push para a `main` lança o workflow **Deploy FrotaPro Staging**, que corre
   primeiro o CI (`.github/workflows/ci.yml`: `tsc`, build do frontend e testes).
   Só avança se o CI passar.
2. O **deploy incremental** envia por FTPS apenas os ficheiros alterados desde o
   último deploy bem-sucedido na `main` (por push ou manual). Se mudaram ficheiros
   em `resources/js`, `resources/css`, `resources/views` ou `package*.json`,
   compila e envia também o frontend.
3. Não são enviados: `.github/*`, `tests/*`, `node_modules/*`, `vendor/*`,
   `storage/*`, `.env`, `.gitignore`.
4. Se `composer.json` ou `composer.lock` mudaram, o incremental **falha de
   propósito** ("Bloquear alteração de dependências PHP"), para não deixar o
   `vendor` inconsistente. Nesse caso faz-se um deploy completo.

## Deploy completo (manual)

GitHub → Actions → **Deploy FrotaPro Staging** → Run workflow (branch `main`).

- Gera `frotapro-staging.zip` (com `vendor` e frontend) e envia-o por FTPS.
  **Não o extrai.** A extração é manual, no File Manager do cPanel, em
  `/public_html/sistemas/frotapro/`, a substituir os ficheiros existentes.
- O `.env` não vem no ZIP e não é substituído.
- Antes de extrair, fazer cópia de segurança do `core/`.
- O ZIP é um retrato do commit em que foi gerado. Se entretanto houve pushes de
  código, gerar um ZIP novo antes de extrair; caso contrário a extração repõe
  ficheiros antigos.
- Um deploy completo bem-sucedido conta como ponto de partida do incremental
  seguinte. Por isso, extrair o ZIP antes de continuar a fazer pushes de código.

## Migrações

O workflow **não** corre migrações. Quando há ficheiros novos em
`database/migrations/`, mostra apenas o aviso "Foram alteradas migrations... o
banco de dados não foi migrado automaticamente". As migrações têm de ser
executadas à parte, antes de usar a funcionalidade nova.

Como executá-las neste alojamento: _por documentar_.

## Agendador

O cron do cPanel executa `schedule:run` a cada minuto. O `proc_open` está
desativado no alojamento, por isso as tarefas agendadas correm dentro do
processo do `schedule:run` (ver `routes/console.php`).

## Financeiro Semanal

### Migrações necessárias

A API do Financeiro Semanal responde **503** ("O Financeiro Semanal ainda não
está disponível.") enquanto estas migrações não estiverem aplicadas
(verificado por `EnsureFinanceiroSemanalReady`):

- `2026_11_22_230001_create_financeiro_tenant_tables`
- `2026_11_22_230002_create_financeiro_semanal_tables`
- `2026_11_23_220001_create_financeiro_item_eventos_table`
- `2026_12_01_230001_add_detalhes_to_financeiro_itens`

### Variáveis

| Variável | Onde se lê | Efeito | Predefinição |
| --- | --- | --- | --- |
| `FINANCEIRO_EXIGIR_IMPUTACAO` | `.env` do servidor (`config/financeiro_obrigacoes.php`) | Quando `true`, validar ou fechar uma semana prepara o plano de imputação; uma falha reverte a transição. Só conta o valor booleano `true`. | `false` |
| `VITE_FINANCEIRO_SEMANAL_ENABLED` | Compilação do frontend (não é do servidor) | `"false"` esconde o menu Financeiro e redireciona `/financeiro` para `/painel`. Sem definir, fica visível. | não definida |

**Atenção:** os dois workflows de deploy (incremental e completo) compilam o
frontend com `VITE_FINANCEIRO_SEMANAL_ENABLED=false`. Por isso, no staging
o Financeiro Semanal está escondido, seja qual for o `.env` do servidor. Para o
ativar é preciso alterar essa variável nos dois passos de compilação de
`.github/workflows/deploy-staging.yml` e publicar o frontend.