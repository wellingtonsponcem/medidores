# Histórico de Alterações - Projeto Medidores

Este arquivo registra o histórico de desenvolvimento deste projeto.

## Diretrizes para IAs / IDEs
1. **Idioma**: Sempre responda e documente em português do Brasil.
2. **Atualização**: Mantenha este arquivo `HISTORICO.md` sempre atualizado a cada nova funcionalidade, alteração ou correção. Não crie outros arquivos de histórico.
3. **Limite**: Este arquivo deve ter no máximo 70 linhas.
4. **Commits**: Sempre sugira um título de commit descritivo ao concluir uma alteração.
5. **Arquitetura & Testes**: Priorize testes baseados em propriedades (Property-Based Testing) e observe o consumo de recursos (CPU/Memória), resiliência a falhas de banco de dados e conexões.

---

## Histórico

- **2026-05-27**:
  - Inicialização do repositório Git na branch `main`. Configuração do repositório remoto.
  - Implementação de botões de Upload e Colar nos cards de leitura inteligente (Água e Energia), compressão automática JPEG e tratamento de erros de clipboard.
- **2026-07-04**:
  - Migração de toda a arquitetura de banco de dados do Supabase para o MySQL local da Hospedagem (Hostinger), criação de `db_config.php`, `migration.php` e `api.php`.
  - Refatoração completa das mensagens de WhatsApp e modais de compartilhamento com nomes dinâmicos dos moradores do banco. Coleta Tuya via MySQL.
- **2026-08 e 2026-10**:
  - Atualização MySQL (`ativo` em `usuarios`), modo sandbox, melhorias OCR Gemini e sincronia Tuya ref. 10/2026.
- **2026-10-22**:
  - Bot do Telegram (webhook em PHP) para lançar e consultar medidores com health check, `secret_token` obrigatório e dedupe por `update_id`.
  - Regra inegociável: confirmação obrigatória via botões (`Pendencia`). Port da matemática e OCR do painel para `Rateio.php` e `Ocr.php`.
  - Testes sem framework (`PdoFalso`) e isolamento de credenciais (`.gitignore`, `.env.example`).
- **2026-10-23 a 2026-10-28**:
  - Calibração de OCR com IA para faturas EDP (Av. Brasil e Inhambu), CESAN (Água), hidrômetros (H1, H2, H3) e watímetros (Nansen e Tuya).
  - Fluxo loja2 (Fernando): permissão para envio do watímetro e conta da Av. Brasil, sincronia imediata com Tuya Cloud, cálculo diferencial e visualização restrita à própria unidade.
  - Admins (admin e maria): retorno automático de mensagens separadas por morador prontas para WhatsApp (Água e Inhambu) e comando `/sincronizar`.
  - Correção no processamento de fotos do Telegram (`resultado`/`descricao`), visibilidade pública de `Pendencia::executarTuya`, validação de faturas da Loja 2 e avisos de divergência.
  - Camada de segurança e autenticação server-side (`Acesso.php`, `api.php`, `sync.php`), hash de senhas com rehash automático e isolamento de `app_secrets`.
  - Renderização do logo em PNG de alta resolução (fundo transparente) e JPG (fundo branco) a partir do SVG; comando `/logo` e `/senha`.
  - Correção na identificação de fotos em álbum no Telegram: classificação conjunta via `Ocr::classificarAlbum`, lock atômico por álbum (`master:<id>`) imune a divergência de timezone e fim das mensagens duplicadas de erro.
  - Cobertura expandida para 353 verificações 100% aprovadas. Deploy na Hostinger com purga de cache.
- **2026-10-29**:
  - Lançamento oficial da fatura CESAN ref. 10/2026 (R$ 493,78 / 30 m³) e hidrômetros H1: 507, H2: 295, H3: 195.
  - Broadcast automático de rateio e mensagens individuais por morador (WhatsApp) para todos os admins cadastrados (Wellington e Maria) e novo comando `/mensagens`.
- **2026-11-04 e 2026-11-05**:
  - Calibração de OCR para fatura EDP e watímetro Nansen Lumen MD (display 5 dígitos, 05202 -> 5202 e consumo 282 kWh).
  - Cascata resiliente no Gemini contra sobrecarga/spikes e padronização completa das mensagens individuais da Casa 1 e Casa 2.
  - Lançamento oficial de energia Rua Inhambu ref. 11/2026 (fatura R$ 332,93 / 282 kWh; Mirian R$ 216,05; Rose R$ 116,88) gravado e disparado via Telegram.
  - Auditoria e recuperação histórica da telemetria Tuya Cloud (569 eventos de telemetria) para extração da leitura de 04/11 14:00 (6.377,70 kWh).
  - Registro da leitura do watímetro Nansen do Fernando ref. 10/2026 (2.830 kWh) e definição da referência para 11/2026.
  - Lançamento oficial de energia Av. Brasil ref. 11/2026 gravado e atualizado com o watímetro Nansen medido do Fernando (3.414 kWh, consumo 584,00 kWh / R$ 652,07; Graça Tuya 787,99 kWh / R$ 879,84) e disparado com sucesso via Telegram aos administradores.
- **2026-11-27**:
  - Casa 2 (Rua Inhambu) passa da Mirian para o Wellington a partir da leitura **05210** do submedidor Nansen (27/11/2026). Último rateio da Casa 2 foi em 04/11 com **5202**: a Mirian consumiu **8 kWh** de 04/11 a 27/11, que entram na divisão da fatura de energia de 12/2026 (o restante da Casa 2 é do Wellington). O 5210 é ponto de corte, não foi gravado como última foto do relógio.
  - Bot: nome da Casa 2 vem do cadastro (sem "Mirian" fixo); fatura da CESAN sozinha agora guarda a leitura e pede os hidrômetros (estado `montando_agua`, 24 h), em vez de lançar H1-H3 zerados. Publicado no servidor via API da Hostinger (6 arquivos do bot).
  - A fatura CESAN de 27/11 (leitura 1.861 / R$ 407,06), enviada antes da correção, foi religada à leitura em andamento e a pendência zerada (`agua-2689ed989e`) descartada.
  - Segurança no servidor: `.htaccess` passou a bloquear `env` (entregava a chave do Gemini publicamente), `debug.php`, `migration.php`, `fix-view.php`, `fix-energia-views.php`, saídas `*_output.json`, `test*.js`, `.py`, `.sh`, `.sql` e `.md`. A chave do Gemini precisa ser trocada.
  - Água 11/2026 lançada (CESAN 1.861, H1 518, H2 299, H3 202, fatura R$ 407,06; anterior 27/10: 1.836 / 507 / 295 / 195). Consumo 25 m³ a R$ 16,28/m³: H1 7 m³, H2 4, H3 7, serviço 7. O OCR do bot errou os hidrômetros dessa vez (leu H2 como 199 e não leu H1 e H3), então os valores foram lidos à mão nas fotos e gravados direto por script de uso único, que avisou no Telegram e se apagou. Depois, as mensagens de rateio por casa foram disparadas aos admins (como o bot faz ao confirmar).
  - Fechada a água de 11/2026 (período da Mirian), o cadastro da Casa 2 foi trocado: login `mirian` desativado e criado `wellington` (perfil casa2, senha aleatória ainda não definida). Nenhum chat do Telegram estava vinculado à Casa 2.
  - Bot: `/convite usuário` (só admin) gera link de uso único `t.me/dmeter_nh_bot?start=<código>`, válido por 72 h, que vincula o aparelho ao perfil do usuário sem senha. Só o hash SHA-256 do código fica em `telegram_convites`; não vale para perfil admin nem troca o perfil de um aparelho já vinculado. Publicado no servidor e enviado o convite do `wellington` (Casa 2).
  - Energia Rua Inhambu, regra nova a partir da próxima fatura: a parte fixa da conta (contribuição de iluminação pública e, se houver, multa/juros) é dividida igualmente entre Casa 1 e Casa 2; o restante da fatura (energia, distribuição, encargos e impostos, que são % do consumo) vira o preço do kWh. Nova coluna `consumo_energia.valor_dividido_igual` (padrão 0, então as 27 contas antigas ficaram idênticas, conferido antes/depois). Views `vw_energia_rateio`/`_admin` recriadas; OCR do bot e do painel leem `iluminacaoPublica` e `multasJuros`; texto aceita `iluminacao 34,98`. Av. Brasil continua tudo por kWh. Custo estimado do kWh nos últimos 3 meses (09-11/2026, sem iluminação pública): R$ 1,08, informado ao Ganpo para o carregamento do carro na Casa 2.
- **2026-11-30**:
  - Painel do morador no celular redesenhado no estilo de app de concessionária (`morador-mobile.js`/`.css`; desktop intacto): faixa do período em aberto, "Minha última conta" com rosca de quanto da fatura é seu, extrato, detalhe da conta (com a metade da iluminação pública), análise de 6/12 meses e compartilhar resumo. Vale para água e energia; admin escolhe o medidor.
  - Recargas do carro para o Wellington: aba "Carro" e cartão na energia com kWh e R$ desde a última conta da Rua Inhambu, lidos do Ganpo pelo servidor (`bot/lib/Ganpo.php`, rota `energia_carro`). O token fica em `app_secrets` (`GANPO_TOKEN`), cadastrado pelo botão "Conectar recargas do carro" no painel admin; nunca vai ao navegador. 24 testes novos.
  - Morador novo não vê as contas do anterior: coluna `usuarios.inicio_em` (migration) e a `api.php` só entrega a morador contas lidas depois dessa data (`Acesso::inicioDoMorador`). Wellington: 27/11/2026 (a água lida em 27/11 é da Mirian e fica de fora).
  - Bot: as mensagens de rateio por casa (ao confirmar e em `/mensagens`) saem como foto com a mensagem na legenda: cartão PNG desenhado com GD (`bot/lib/Grafico.php`), rosca com a parte da casa e barras de 6 meses, no visual do painel. A imagem sobe uma vez e os outros admins recebem pelo `file_id`. Sem GD ou fonte TTF (no servidor usa a DroidSans do sistema), ou se a foto falhar, vai só o texto como antes.
  - Publicado no servidor (15 arquivos conferidos por SHA-1); `usuarios.inicio_em` criado e Wellington com 27/11/2026. O servidor tem GD com FreeType; o cartão do bot usa a DroidSans do sistema (testado com o rateio real da Rose, R$ 116,88).
- **2026-12-03**:
  - Bot: cada pessoa troca a própria senha do painel com `/senha` (ou `/senha novasenha`, `/minhasenha`), sem saber a antiga nem informar o usuário: o chat vinculado é a identidade. A senha vai apagada na hora; entre as confirmações só o hash fica em `telegram_aguardando`. Mínimo 6 caracteres; marca `senha_alterada = 1` e derruba sessões abertas. `/senha usuario nova` continua para o admin redefinir terceiro. `telegram_chats.usuario_id` criada e preenchida nos chats vinculados em produção.
  - Painel do morador no celular: o botão "Modo Dev" tampava a aba "Carro"; agora some para morador e, para o admin, fica acima da barra de baixo. Morador sem conta (quem acabou de entrar na casa) vê o motivo e a data prevista da próxima leitura, em vez de "Ainda não há contas lançadas".
  - Gráficos interativos no celular (`morador-mobile.js`/`.css`): tocar em qualquer curva da rosca (ou legenda) destaca o arco com halo externo e exibe cartão flutuante com valor/consumo (estilo EDP); barras mensais também mostram detalhe ao tocar. Token `GANPO_TOKEN` configurado em produção.
  - Aba Carro e ícone centralizado: corrigida especificidade CSS de `.mx-ico` para centralizar o ícone do carro no quadrado; aba Carro ganha rosca interativa por dia em aberto e comparativo fechado **Casa 2 (geral) × só do carro** (`Ganpo::ultimaFechada`).
  - Tela do carro refeita em dois cartões: "Agora" (recargas depois da última leitura, que vão para a próxima conta) e "Última conta" (quanto dos R$ da Casa 2 foi o carro, numa barra, com o kWh da própria conta: em 04/11–03/12/2026, 139,6 kWh = R$ 148,61 de R$ 255,94). Saíram as duas roscas. A recarga do dia da leitura agora conta só na conta que fechou (o carro carrega de madrugada, antes do leiturista); antes a de 03/12 (25,4 kWh) aparecia nos dois períodos.
- **2026-12-04**:
  - Bot, Av. Brasil: a foto do relógio vale para o cálculo e o Tuya só confere. Com a foto da Loja 02, a Casa 03 fica com o resto da fatura (total − Loja 02); o contador do Tuya continua gravado e a referência é ajustada para a view dar o mesmo número. A pendência mostra a conferência com o Tuya e a diferença. Sem foto da Loja 02, o Tuya entra com aviso para pedir a foto. Foto de relógio junto com a fatura da Av. Brasil é a da Loja 02 (`energia_av_brasil_casa03`).
- **2026-12-30**:
  - Bot, água: ao confirmar, as mensagens saíam com 0 m³ e R$ 0,00 porque o rateio era calculado depois de gravar, comparando a leitura nova com ela mesma. Agora é calculado antes. A gravação e o painel não eram afetados; `/mensagens` reenvia certo. Percebido na conta 12/2026 (CESAN 1.901, H1 538, H2 311, H3 207, R$ 630,24).
