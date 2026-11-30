# Diretrizes do Agente de Inteligência Artificial — Jus-Ask

> **Finalidade deste Documento:**  
> Este documento é a constituição operacional para qualquer agente autônomo de inteligência artificial (IA), assistente de código (Claude Code, Cursor, Copilot, Gemini, Antigravity) ou desenvolvedor atuando no repositório **Jus-Ask**.  
> O objetivo primário é **eliminar alucinações**, garantir **conformidade com o sigilo profissional da advocacia (OAB / Lei 8.906/94)**, assegurar a **LGPD (Lei 13.709/2018)** e manter excelência arquitetural em **Laravel 11+ / PHP 8.3+**.

---

## 1. Princípio Fundamental de Não-Alucinação (Grounding Estrito)

1. **Nunca Suponha Arquitetura ou Banco de Dados:**
   - **Proibido** inventar colunas, tabelas, métodos, traits ou variáveis que não foram confirmados no código ou em migrations.
   - Antes de sugerir ou executar qualquer query Eloquent ou criar migrations, examine as migrations existentes em `database/migrations/` e os modelos em `app/Models/`.
   - Se uma informação não existir no contexto, **declare explicitamente a ausência** em vez de preencher lacunas com suposições.

2. **Grounding nas Respostas Jurídicas e Processuais:**
   - Ao lidar com a IA do chat (módulo `GeminiService` ou `AtendimentoProcessoService`), a IA **NUNCA** deve inventar andamentos, decisões judiciais, valores de causa, honorários, ou prazos fatais.
   - O modelo generativo só tem permissão para responder com base estrita no payload retornado pela API do Tribunal / DataJud ou na base de dados do cliente cadastrado.
   - Caso a informação não esteja nos autos sincronizados, a resposta padrão mandatória é:
     > *"Essa informação não consta nos registros oficiais sincronizados no momento. Por favor, consulte diretamente o advogado responsável pelo seu processo."*

3. **Verificação Dupla de Ferramentas e Comandos:**
   - Sempre utilize ferramentas de leitura (`view_file`, `grep_search`, `list_dir`) para validar a existência de classes, namespaces e rotas antes de fazer alterações.
   - Nunca altere múltiplos arquivos sem validar a integridade de sintaxe com `php -l <arquivo>`.

---

## 2. Isolamento de Dados de Escritórios de Advocacia (Multi-Tenancy Zero-Leak)

O Jus-Ask atende múltiplos escritórios de advocacia (tenants). O vazamento de dados de um escritório para outro constitui infração ética gravíssima (Estatuto da OAB) e violação da LGPD.

### Regras Mandatórias de Isolamento:
1. **Scope Multi-Tenant Obrigatório:**
   - Todo modelo pertencente a dados de negócio (`Cliente`, `Processo`, `ProcessoConteudo`, `ChaveGemini`, `Site`, `Post`, `Notificacao`) **DEVE** utilizar a trait `App\Models\Concerns\BelongsToTenant`.
   - **É EXPRESSAMENTE PROIBIDO** utilizar `withoutGlobalScopes()` ou `withoutGlobalScope('tenant')` em rotas públicas, controladores de usuário, Livewire components ou jobs que atendem clientes finais, a menos que haja autorização explícita em script administrativo com validação estrita do `empresa_id`.
   - Toda query direta que envolva consultas manuais (via `DB::table(...)`) deve incluir explicitamente a cláusula `where('empresa_id', $empresaId)`.

2. **Prevenção de Colisão em Cache e Sessão:**
   - Toda chave de cache (`Cache::put`, `Cache::get`, `Cache::remember`) **DEVE** ter prefixo com o identificador do tenant:
     ```php
     $cacheKey = "tenant:{$empresaId}:processo:{$numeroProcesso}";
     ```
   - Nunca crie chaves globais genéricas como `processo_{$numero}` sem o identificador da empresa correspondente.

3. **Isolamento de Credenciais de LLM:**
   - Cada escritório deve utilizar sua própria chave Gemini (`ChaveGemini`) configurada na tabela `chaves_gemini` do seu respectivo `empresa_id`.
   - É proibido compartilhar instâncias ou pooling de chaves de API entre diferentes empresas.

---

## 3. Criptografia e Proteção de Dados Sensíveis (LGPD)

1. **Criptografia em Repouso (Data-at-Rest):**
   - Dados PII (Personally Identifiable Information) como `cpf`, `rg`, `telefone`, `email`, bem como chaves de API de terceiros (`chave` em `chaves_gemini`) **DEVEM** utilizar cast criptografado do Laravel Eloquent:
     ```php
     protected function casts(): array
     {
         return [
             'chave' => 'encrypted',
             'cpf' => 'encrypted',
             'telefone' => 'encrypted',
         ];
     }
     ```
   - Chaves de criptografia derivam do `APP_KEY`. Em produção, suporte para chave rotacionável e isolamento de segredos via Vault ou KMS deve ser priorizado.

2. **Criptografia em Trânsito e Webhooks:**
   - Toda comunicação externa (Evolution API, WhatsApp Cloud API, DataJud, Gemini) deve trafegar exclusivamente sobre HTTPS/TLS 1.3.
   - Webhooks recebidos devem ser autenticados via assinatura HMAC-SHA256 (`X-Hub-Signature-256`) ou token em cabeçalho criptografado, recusando requisições não assinadas.

3. **Políticas de Sanitização de Logs:**
   - **NUNCA** logar payloads brutos de mensagens do WhatsApp, CPFs de clientes, senhas, chaves de API ou segredos nos arquivos de log (`laravel.log`).
   - Use mascaramento de logs:
     ```php
     logger()->info('Mensagem recebida', [
         'tenant' => $tenant,
         'remoteJid' => substr($remoteJid, 0, 4) . '****',
     ]);
     ```

---

## 4. Padrões de Código e Boas Práticas (Laravel & PHP 8.3+)

1. **Tipagem Estrita e Recursos Modernos:**
   - Sempre utilize declarações de tipo completas em argumentos e retornos de funções (`string`, `int`, `?array`, `void`).
   - Utilize construtores com *Property Promotion* do PHP 8.
   - Utilize métodos `casts(): array` em vez de `$casts = [...]` (convenção Laravel 11+).

2. **Tratamento de Exceções e Resiliência:**
   - Chamadas HTTP para serviços externos (WhatsApp, Gemini, DataJud) **DEVEM** possuir `timeout()` configurado (máximo 15-20 segundos) e blocos `try/catch` tratando `\Throwable`.
   - Falhas em serviços secundários (como marcar status "digitando" no WhatsApp) devem ser *best-effort* e não interromper a resposta ao usuário.

3. **Filas para Processamento Assíncrono:**
   - Requisições de webhooks recebidas pelo WhatsApp devem responder `200 OK` imediatamente após enfileirar um Job (`ProcessarMensagemWhatsapp::dispatch(...)`).
   - Nunca execute consultas externas lentas (Gemini + DataJud) sincronamente na thread HTTP do webhook, para evitar cancelamentos de requisição por timeout pela plataforma do WhatsApp.

4. **Testabilidade:**
   - Toda nova funcionalidade deve vir acompanhada de testes unitários ou de integração (`tests/Feature` e `tests/Unit`) executáveis via `php artisan test`.
   - Testes que envolvam APIs externas devem utilizar `Http::fake()`.

---

## 5. Checklist de Verificação para o Agente antes de Concluir Tarefas

- [ ] A alteração respeita a regra de multi-tenant e não permite vazamento entre empresas?
- [ ] Nenhum dado sensível (chaves, senhas, PII) está exposto em texto puro ou em logs?
- [ ] A sintaxe PHP foi validada (`php -l`) e não introduz erros fatais?
- [ ] As respostas do assistente não criam alucinações jurídicas ou promessas indevidas ao cliente?
- [ ] Os webhooks e rotas possuem limitação de taxa (*rate limiting* / `throttle`) e autenticação segura?
