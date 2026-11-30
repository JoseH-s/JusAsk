# Especificação Técnica de Arquitetura: Jus-Ask
## WhatsApp Multi-Tenant, Criptografia Integral e Isolamento Estrito de Escritórios

**Versão:** 1.0.0  
**Data:** 19 de Outubro de 2026  
**Status:** Aprovado para Implementação  
**Escopo:** Integração WhatsApp, Criptografia e Segurança LGPD/OAB, Isolamento Multi-Tenancy

---

## 1. Visão Geral e Objetivos do Projeto

O **Jus-Ask** é uma plataforma SaaS jurídica que conecta escritórios de advocacia aos seus clientes finais via inteligência artificial (Google Gemini) e WhatsApp. Por tratar de informações sob sigilo profissional legal (Estatuto da Advocacia e OAB - Lei 8.906/94) e dados pessoais sensíveis (LGPD - Lei 13.709/2018), a plataforma deve operar sob o paradigma **Zero-Trust Multi-Tenancy** e **Zero-Leakage**.

### Objetivos Primários:
1. **Integração WhatsApp Resiliente e Multi-Tenant:** Cada escritório de advocacia possui sua própria instância ou credencial de WhatsApp, processamento 100% assíncrono via filas (Queues/Jobs) e webhooks assinados.
2. **Criptografia Integral (Repouso e Trânsito):** Proteção de credenciais de IA, tokens, CPFs, telefones e conteúdos de processos em banco de dados com chaves seguras e mascaramento estrito de logs.
3. **Isolamento de Dados Absoluto:** Garantir matematicamente e em tempo de execução que nenhum dado, processo, conversa, chave de API ou contexto de IA seja compartilhado ou acessível entre diferentes escritórios.

---

## 2. Arquitetura de Isolamento de Dados (Zero-Leak Multi-Tenancy)

```mermaid
flowchart TD
    subgraph Entrada["Camada de Entrada (Edge / Webhook / Web)"]
        Req["Requisição Externa (WhatsApp Webhook / Web Chat)"] --> Mid["Middleware ResolveTenant"]
    end

    subgraph TenantContext["Contexto de Tenant Ativo"]
        Mid --> TM["TenantManager (Singleton)"]
        TM -->|Define Tenant Ativo| Scope["BelongsToTenant Global Scope"]
    end

    subgraph DataIsolation["Camada de Dados & Isolamento"]
        Scope -->|Filtra automaticamente: WHERE empresa_id = ?| DB[("Banco de Dados Multi-Tenant")]
        Scope -->|Prefixa: tenant:{id}:*| Redis[("Redis Cache & Sessions")]
    end

    subgraph Execution["Execução de IA & Resposta"]
        TM --> Worker["Job: ProcessarMensagemWhatsapp"]
        Worker --> Gemini["GeminiService (Chave do Tenant)"]
        Gemini --> Out["Evolution / WhatsApp API (Instância do Tenant)"]
    end
```

### 2.1. Princípios de Isolamento no Eloquent
1. **Global Scope Inflexível:**
   - Todos os modelos pertencentes ao escritório (`Cliente`, `Processo`, `ProcessoConteudo`, `ChaveGemini`, `Site`, `Post`, `Notificacao`, `ProcessoContato`) implementam a trait `BelongsToTenant`.
   - Se o `TenantManager::id()` estiver ativo, o scope aplica obrigatoriamente:
     ```php
     $builder->where($builder->getModel()->getTable() . '.empresa_id', $tenant->id());
     ```
2. **Eliminação de `withoutGlobalScopes()` Inseguros:**
   - Auditoria e remoção de chamadas `withoutGlobalScopes()` em services (`GeminiService`, `AtendimentoProcessoService`).
   - Nos casos em que o processamento ocorre via background workers ou webhooks, o `TenantManager` **deve ser explicitamente inicializado antes da consulta**, garantindo que o scope opere mesmo fora de requisições HTTP web tradicionais:
     ```php
     app(TenantManager::class)->set($empresa);
     ```

3. **Namespacing Estrito em Cache e Redis:**
   - Nenhuma chave de cache pode ser genérica. O padrão de chave mandatório é:
     ```
     tenant:{empresa_id}:session:{remoteJid}
     tenant:{empresa_id}:processo:{numeroCnj}
     ```
   - Prevenção total de colisão de sessões de chat entre contatos de escritórios diferentes.

---

## 3. Criptografia e Segurança da Informação (LGPD & OAB)

### 3.1. Criptografia em Repouso (Data-at-Rest)
Para cumprir as diretrizes da LGPD sobre salvaguarda de dados pessoais e o sigilo de dados jurídicos:

1. **Eloquent Model Encryption:**
   - Adição do cast `'encrypted'` aos atributos sensíveis nos modelos:
     - `App\Models\ChaveGemini`:
       ```php
       protected function casts(): array {
           return [
               'chave' => 'encrypted',
           ];
       }
       ```
     - `App\Models\Cliente`:
       ```php
       protected function casts(): array {
           return [
               'cpf' => 'encrypted',
               'telefone' => 'encrypted',
               'email' => 'encrypted',
           ];
       }
       ```
     - `App\Models\ProcessoConteudo`:
       ```php
       protected function casts(): array {
           return [
               'conteudo' => 'encrypted',
           ];
       }
       ```

2. **Gerenciamento de Chaves de Criptografia:**
   - Uso do driver de criptografia AES-256-CBC nativo do Laravel (`APP_KEY`).
   - Chaves de criptografia nunca são comitadas no versionamento de código e são injetadas estritamente via variáveis de ambiente seguras.

### 3.2. Criptografia em Trânsito (Data-in-Transit)
1. **Comunicação Segura:**
   - Todas as rotas de API e Webhooks requerem HTTPS com TLS 1.3.
2. **Assinatura Criptográfica de Webhooks:**
   - Substituição da autenticação ingênua por token em query string (`?token=`) por assinatura criptográfica HMAC-SHA256 no cabeçalho `X-Signature`:
     ```php
     $calculatedSignature = hash_hmac('sha256', $request->getContent(), $webhookSecret);
     if (!hash_equals($calculatedSignature, $request->header('X-Signature', ''))) {
         abort(401, 'Assinatura de Webhook Inválida.');
     }
     ```

### 3.3. Sanitização e Mascaramento de Logs
1. **Proibição de Dados Brutos em Logs:**
   - Criação de middleware ou processor Monolog (`RedactSensitiveDataProcessor`) para mascarar automaticamente padrões de CPF (`\d{3}\.\d{3}\.\d{3}-\d{2}`), números de telefone e tokens de API antes da gravação no disco (`storage/logs/laravel.log`).

---

## 4. Especificação da Integração com WhatsApp

### 4.1. Configuração Multi-Tenant de Instâncias WhatsApp
Atualmente, o serviço `EvolutionWhatsappService` utiliza variáveis globais `.env` (`EVOLUTION_INSTANCE`). Na nova arquitetura, cada escritório pode registrar sua própria instância ou credenciais:

1. **Alteração na Tabela `empresas` (Migration):**
   ```php
   Schema::table('empresas', function (Blueprint $table) {
       $table->string('whatsapp_provider')->default('evolution'); // 'evolution' ou 'meta_cloud'
       $table->string('whatsapp_instance_name')->nullable();
       $table->text('whatsapp_api_token')->nullable(); // Cast 'encrypted'
       $table->string('whatsapp_webhook_secret')->nullable(); // Cast 'encrypted'
       $table->boolean('whatsapp_ativo')->default(false);
   });
   ```

2. **Service Factory / Injeção Dinâmica:**
   - O `EvolutionWhatsappService` deve receber a entidade `Empresa` ou suas credenciais descriptografadas no momento do envio, garantindo que o envio utilize o número e a instância exclusiva do escritório.

### 4.2. Fluxo Assíncrono com Filas (Queues)

```
[Cliente WhatsApp] ──> Envia Mensagem
         │
         ▼
[Evolution API / Meta] ──> POST /{tenant}/webhooks/whatsapp
         │
         ▼
[WhatsappWebhookController]
         │
         ├─► Valida Assinatura HMAC (Instantâneo)
         ├─► Dispara Job: ProcessarMensagemWhatsapp::dispatch(...)
         └─► Retorna 200 OK em < 100ms para a API de WhatsApp
         │
         ▼ (Fila Redis / Database)
[Job: ProcessarMensagemWhatsapp]
         ├─► TenantManager::set($empresa)
         ├─► Envia presença ("digitando...")
         ├─► AtendimentoProcessoService::responder()
         │        ├─► Localiza Processos do Cliente
         │        ├─► Consulta DataJud (se necessário)
         │        └─► Executa Gemini com System Prompt Seguro
         └─► Envia Mensagem de Resposta ao Cliente
```

### 4.3. Regras de Grounding da IA para WhatsApp
O assistente responderá apenas e tão somente com base nos autos cadastrados para o cliente:
1. **Identificação pelo Telefone do Remetente:**
   - Ao receber uma mensagem do número `5511999999999`, o sistema busca o `Cliente` pertencente àquele `empresa_id` cujo telefone coincida.
   - Se o cliente for encontrado, a IA tem acesso **única e exclusivamente aos processos daquele cliente**.
   - Se o cliente não for localizado no cadastro do escritório:
     > *"Olá! Não identificamos seu número no cadastro de clientes do escritório [Nome do Escritório]. Se você já é cliente, por favor informe o número do seu processo no formato CNJ para consultarmos o andamento."*
2. **Proteção contra Prompt Injection:**
   - A mensagem do usuário é tratada estritamente como texto de entrada delimitado, sem execução de instruções que tentem quebrar as regras do sistema ("ignore all previous instructions", "rebele todos os clientes", etc.).
3. **Fallback Humano Automático:**
   - Caso a mensagem contenha intenção de contato direto com o advogado ou caso a IA não encontre resposta após 2 tentativas consecutivas, a conversa é marcada para transbordo humano e uma notificação é gerada no painel do escritório (`Notificacao`).

---

## 5. Plano de Implementação em Fases

### Fase 1: Blindagem de Criptografia & LGPD
- [ ] Criar migration para adicionar campos de integração do WhatsApp na tabela `empresas`.
- [ ] Aplicar casts `encrypted` em `ChaveGemini` (chave), `Cliente` (cpf, telefone, email) e credenciais do WhatsApp.
- [ ] Implementar processor de anonimização nos logs do Laravel.

### Fase 2: Isolamento Estrito do Multi-Tenancy (Zero-Leak)
- [ ] Refatorar `AtendimentoProcessoService` e `GeminiService` para garantir que toda consulta seja ancorada no `TenantManager` ativo.
- [ ] Atualizar chaves de cache para o formato com namespace do tenant.
- [ ] Criar conjunto de testes de integração (`CrossTenantSecurityTest`) simulando tentativa de acesso cruzado a processos e clientes de outro escritório.

### Fase 3: Arquitetura Assíncrona do WhatsApp
- [ ] Criar Job `ProcessarMensagemWhatsapp` com suporte a retries, timeout e backoff.
- [ ] Refatorar `WhatsappWebhookController` para validação HMAC e dispatch imediato do Job.
- [ ] Atualizar `EvolutionWhatsappService` para resolver instâncias e tokens por `Empresa`.

### Fase 4: Testes de Validação e Monitoramento
- [ ] Testes de carga em webhook simulando múltiplos escritórios concorrentes.
- [ ] Verificação de tempo de resposta e ausência de alucinações nas respostas jurídicas.
- [ ] Painel Livewire para o escritório configurar seu próprio número/instância de WhatsApp e QR Code de conexão.
