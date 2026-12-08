# CHANGELOG - C Dojo

## v3.3.0 - 2026-12-04 (modo desafio)
- Aba "Desafios" no admin: criar/editar/excluir desafios (nome, descricao, inicio/fim em horario de Brasilia), copiar questoes do banco (copia exclusiva), criar por JSON, reordenar/editar/remover, ver resultado.
- App (index.html 3.3.0, sobre a 3.2.2 com cartao de ranking compacto e rodadas de 10): card "Desafios" na home, lista, pagina do desafio com regras, seus pontos e ranking proprio; jogar sem coracoes, com delta por resposta; repetir acertadas (+1).
- Pontos do desafio: 2/6/10, erro -1, repetir +1, nunca abaixo de 0; tambem contam no ranking geral. Questoes exclusivas do desafio.
- Seguranca testada (sem vazamento de gabarito, CSRF, login, ocultos/futuros/encerrados, SQLi, limite 90/min). Rode install.php para migrar o banco.

## v3.2.2 - 2026-12-03 (cartao de ranking compacto)
- index.html: cartao do Ranking na tela inicial ficou menor. Linha 1: "★ Ranking" + username (o username so quebra para a linha de baixo se nao couber). Linha 2: os periodos ativos lado a lado (posicao, pontos e nome do periodo).
- Quem esta em 1o lugar tem o "#1" dourado com brilho e uma estrelinha piscando (sem animacao se o sistema pedir menos movimento).
- Botao "Ranking" removido: o retangulo inteiro e clicavel (tambem por teclado: Enter/Espaco) e abre a pagina do ranking.
- Apenas index.html mudou; nenhum arquivo PHP/banco alterado.

## v3.2.1 - 2026-12-03 (rodadas de 10 questoes)
- index.html: nova constante ROUND_MAX=10. Treino misto, "Treinar unidade" e subtopico usam ate 10 questoes por rodada (unidade/subtopico eram 8). Questao errada volta na mesma rodada e nao conta como nova.
- Diagnostico "poucas questoes": os contadores mostram so o nivel selecionado (Facil/Medio/Dificil); "Misto" mostra o total.
- Observado: o bank-public.json recebido tem 492 questoes e o bank.json recebido tem 432 (60 a menos na unidade 5).
- Testado no navegador com API simulada: treino misto e Unidade 2 (niveis Misto e Facil) abrem com 10, sem erros de JS.

## v3.2.0 - 2026-12-03 (unidades editaveis, cartao personalizado e destaque)
- Novo admin_units.php e aba "Unidades" no admin: criar unidade nova (id u7, u8... e numero automaticos, com subtopico "Geral"), editar titulo PT/ES e numero, renomear subtopicos, adicionar/remover subtopicos (so os vazios), reordenar (subir/descer) e excluir unidades vazias.
- Cartao da unidade personalizavel: icone (ate 4 caracteres, ex. emoji), cor (7 opcoes), descricao PT/ES. Destaque: a unidade marcada aparece no topo da lista com selo "Destaque" e moldura.
- Ids nunca mudam ao renomear, entao o historico dos usuarios e as questoes continuam validos. Excluir unidade/subtopico com questoes ou cartoes e bloqueado.
- Validacao das unidades tambem nas gravacoes manuais (edicao bruta/restauracao): ids, numeros unicos, nomes PT/ES, subtopicos, cor e icone.
- Novos campos opcionais em cada unidade do bank.json: `card:{icon,color,d:{pt,es}}` e `feat:true`. Bancos antigos continuam funcionando.
- Testado (admin + app no navegador): 22 verificacoes, 0 falhas; regressao das etapas anteriores ok.

## v3.1.0 - 2026-12-03 (termos clicaveis e ranking na tela inicial)
- Novo glossary.json (66 termos em PT/ES: tipos, palavras-chave, funcoes, diretivas, bibliotecas e especificadores %d %f %c %s...). Cada termo: `k` (tipo), `pt`, `es`, `ex` (exemplo), `p:1` (pode ser destacado tambem em texto corrido). Para acrescentar termos, edite o arquivo; nao precisa mexer no codigo.
- App: termos aparecem sublinhados (pontilhado) no codigo das questoes e dos cartoes, nos enunciados e nas explicacoes; ao tocar abre um popup com a definicao, tipo e exemplo (fecha com Fechar, toque fora ou Esc; tambem abre com Enter pelo teclado). Tocar no termo nao escolhe resposta nem vira o cartao.
- Em texto corrido so sao destacados termos "seguros" (ex.: printf, int, enum), para nao marcar palavras comuns como "for" e "do" em portugues.
- Tela inicial: o cartao Ranking agora mostra, para quem esta logado, o nome de usuario e a posicao e pontos em cada periodo ativo (ate 3); atualiza ao entrar, ao terminar licao e ao voltar para a tela inicial. Sem periodo ativo mostra aviso.
- Testado no navegador (largura 400px): 15 verificacoes, 0 falhas.

## v3.0.1 - 2026-12-02 (revisao de seguranca)
- api.php: erros inesperados viram resposta generica (500 JSON), sem detalhes; display_errors desligado; detalhe vai so para o log do servidor.
- install.php: testa pela web se `data/bank.json`, `data/config.php` e `data/auth.php` estao expostos e avisa em vermelho (ou avisa que nao conseguiu testar). Relevante se a hospedagem for Nginx (o .htaccess so vale em Apache).
- Suite de seguranca (36 verificacoes, 0 falhas): injecao SQL em todos os campos (11 payloads, inclusive SLEEP/UNION), XSS no nome, CSRF (sem token, token errado, form, text/plain), CORS, cookie HttpOnly/SameSite, fixacao de sessao, forca bruta, enumeracao de usuarios, IDOR, vazamento de nome real/gabarito, 404/erros sem caminhos, corpo gigante, corrida com 8 respostas simultaneas (conta 1x), errou-depois-acertou, pontos/nivel enviados pelo cliente ignorados, usuario bloqueado, acesso ao admin/instalador sem login.
- Regressao das etapas 2-5 (API, pontuacao, admin, app no navegador): 0 falhas.

## v3.0.0 - 2026-12-02 (app com contas, ranking e correcao no servidor)
- index.html reescrito para o modo servidor: le `bank-public.json` (sem gabarito); TODAS as respostas (visitante ou logado) sao corrigidas por `api.php?a=answer`. Sem copia embutida do banco: precisa abrir pelo endereco do site (nao funciona como arquivo local).
- Novas telas: Entrar/Cadastrar (usuario publico, nome real privado, senha, aviso de privacidade), Perfil (trocar senha, sair, excluir conta com senha), Ranking (seletor de periodo, top 50 + sua posicao, regras de pontos).
- Visitante pratica sem ranking. Ao entrar, o "ja vistas" local e importado (sem pontos) e o historico do servidor e mesclado; trocar de conta no mesmo navegador limpa o historico local para nao misturar.
- Fim da licao mostra "Pontos no ranking" (so logado). O "XP" local continua com a escala antiga (4/6/10) apenas como estatistica pessoal.
- Modo legado desligado por padrao: `bank.json` completo na raiz e apagado (install.php desliga o flag e remove). Quem ainda usa o app v2.4 precisa atualizar o index.html.
- Ajuste: abrir "Entrar" sempre comeca na aba de login.
- Testado no navegador (22 verificacoes, largura 400px, sem erros de JS): visitante, cadastro, licao gravando tentativas, perfil, troca de senha, ranking, logout/login, historico restaurado em outro aparelho, exclusao de conta.
- A versao do artefato Claude (c-dojo.html, v2.3.2) segue como esta: so local, sem contas nem ranking.

## v2.5.0-etapa4 - 2026-12-02 (admin: periodos e usuarios)
- Novo admin_ranking.php; admin.php ganha as abas "Periodos" e "Usuarios".
- Periodos: criar/editar/excluir, inicio e fim em horario de Brasilia (gravado em UTC), validacao (fim > inicio), opcao "visivel no app", atalhos "semana" e "mes atual", estado (futuro/ATIVO/encerrado) e n. de jogadores. Excluir periodo nao apaga respostas.
- Usuarios: busca (usuario/nome real, curingas escapados), ver nome real (so aqui), bloquear/desbloquear, resetar senha (senha temporaria mostrada uma unica vez) e excluir com todo o historico.
- api.php: sessoes de usuario agora caem quando a senha muda (reset pelo admin ou troca propria) e quando a conta e bloqueada/excluida.
- Testado no navegador (Playwright): 22 verificacoes, 0 falhas (inclui XSS no nome do periodo, SQL na busca, CSRF, conversao de fuso). Regressao das etapas 2-3 ok.

## v2.5.0-etapa3 - 2026-12-02 (correcao no servidor, pontos e periodos)
- api.php: `POST ?a=answer` {question_id, answer}: corrige no servidor com o banco mestre. mcq/fill/read/add: `answer` = indice ORIGINAL da opcao (inteiro); type: texto (mesma normalizacao do app). Resposta: correct, answer (gabarito), explanation, recorded, points, counted_periods. Visitante (sem login) recebe a correcao mas nada e gravado.
- Pontos: facil 1, medio 3, dificil 5, definidos pelo servidor. So a 1a tentativa da questao dentro de cada periodo conta; errou na 1a = 0 naquele periodo (tentativas seguintes nao pontuam). Varios periodos ativos ao mesmo tempo pontuam juntos; fim exclusivo; periodos encerrados mantem o historico.
- `GET ?a=periods` (so periodos publicos; status upcoming/active/ended), `GET ?a=ranking&period=ID` (top 50 + posicao propria; so username e pontos; desempate por quem chegou primeiro a pontuacao; contas bloqueadas ocultas), `GET ?a=seen`, `POST ?a=import_seen` (importa so o "ja vistas", sem pontos, max 3000, ids validados no banco).
- Anti-abuso: limite de respostas (logado 90/min; visitante 300/h por IP). Limite conhecido: quem ve gabarito como visitante pode usa-lo; mitigado pelo limite e pela regra de 1a tentativa.
- Testado: 40 verificacoes (pontos por nivel, repeticao, errou-depois-acertou, periodos sobrepostos, borda de periodo, empate, ocultos, bloqueados, importacao, tipos invalidos, flood) = 0 falhas reais.

## v2.5.0-etapa2 - 2026-12-02 (contas de usuario)
- Novo api.php (JSON): `GET ?a=session`; `POST ?a=register|login|logout|change_password|delete_account`.
- Cadastro: usuario 3-20 [A-Za-z0-9_] (unico sem diferenciar maiusculas, nomes reservados bloqueados), nome real 2-100 (privado), senha 8-72 bytes com hash (password_hash). Sem e-mail.
- Seguranca: so prepared statements; POST exige Content-Type JSON + token CSRF; cookie de sessao httponly/secure/SameSite=Lax; session id regenerado em login/cadastro/troca de senha; erro de login generico (usuario ou senha) com hash ficticio p/ igualar tempo; limites por IP (cadastro 5/h, login 10 falhas/10 min) e por usuario (8/10 min), troca de senha/exclusao 5 falhas/10 min; conta bloqueada nao entra e sessao aberta cai.
- Excluir conta pede a senha e apaga tentativas e historico (CASCADE).
- Testado: 40 verificacoes (injecao SQL em usuario/nome/login, XSS no nome, tipos errados, CSRF, limites, bloqueio, exclusao) = 0 falhas, MariaDB 10.11 + PHP 8.3.

## v2.5.0-etapa1 - 2026-12-02 (base do ranking: banco MySQL/MariaDB)
- Novos: dojo_db.php (PDO, prepared statements, schema idempotente), install.php (so com login do admin: testa conexao, grava data/config.php com chmod 600, cria tabelas, gera bank-public.json), config.sample.php.
- Tabelas: users, periods, attempts, user_seen, rate_events, meta (InnoDB utf8mb4; username unico sem diferenciar maiusculas; CHECK de periodo e de pontos 0/1/3/5; FK com ON DELETE CASCADE).
- Banco mestre (com gabarito) passa a ficar em `data/bank.json` (privado). Migracao automatica na primeira execucao do admin.
- `bank-public.json` = copia sem gabarito (`a`) e sem explicacao (`e`), regenerada a cada gravacao do admin.
- Flag temporario `legacy_full_bank` (data/config.php, padrao true): mantem `bank.json` completo na raiz so para o app v2.4.x continuar funcionando; sera desligado na etapa 5.
- admin.php: link "Baixar bank.json" agora e protegido por login (`admin.php?download=bank`). Arquivo temporario de gravacao movido para data/.
- Testado: MariaDB 10.11 local (instalador 2x, CSRF, sem login = 403, constraints, cascade), PHP 8.3; sem sintaxe exclusiva de PHP 8 (alvo 7.4, nao testado nele).

## v2.4.0 - 2026-12-01 (pacote independente / hospedagem PHP)
- Painel admin (admin.php + admin_lib.php) integrado ao projeto: login com senha, listar/buscar questoes e cartoes, inserir JSON (com "so validar"), editar, excluir, editor do bank.json inteiro, backups com restauracao, troca de senha, bloqueio apos 5 erros, protecao CSRF.
- index.html passa a ler `bank.json` do servidor primeiro (sem cache); a copia embutida so e usada se o fetch falhar (ex.: abrir por file://). Sem isso, as edicoes do painel nao apareceriam no app.
- Ajuste em admin_lib.php: opcoes de mcq escritas como texto simples (codigo/simbolo) continuam texto simples ao editar/inserir (antes viravam {pt,es} e perdiam a fonte monoespacada no app; afetava 67 questoes).
- Ajuste em admin_lib.php: o hash da senha e lido como texto (sem include), para nao depender do cache de opcode do PHP; antes a senha antiga podia continuar valendo logo apos a troca.
- Ajuste em admin_lib.php: backups do mesmo tipo no mesmo segundo nao se sobrescrevem mais (sufixo -2, -3...).
- Testado em PHP 8.3 (32 verificacoes de navegador, 0 falhas); nao testado em PHP 7.1.

## v2.3.2 - 2026-12-01
- Volume dobrado: 50% do controle = nivel anterior; 100% soa cerca de 2x mais forte (medido: 2,06x no acerto e 2,27x no erro). Limitador suave (tanh) evita estalos.

## v2.3.1 - 2026-12-01
- Sons passam por um limitador suave (WaveShaper) antes da saida, para suportar volume mais alto sem distorcao dura.

## v2.3.0 - 2026-12-01
- Controle de volume (0 a 100%) na tela inicial; sons mais altos por padrao; o valor fica salvo no historico (P.vol).

## v2.2.0 - 2026-12-01
- Banco ampliado de 216 para 432 questoes (144 por nivel) e de 145 para 217 cartoes; novas questoes ganharam ids em sequencia (u2-q037 em diante), mantendo todos os ids antigos.
- Ordem das perguntas sempre aleatoria: removida a ordenacao do treino misto por dificuldade; questao errada volta numa posicao sorteada da fila, nao sempre no fim.

## v2.1.1 - 2026-11-30
- Pacote independente (c-dojo-v2.1.1.zip): index.html com o banco de questoes embutido (abre ate por file://) mais bank.json para edicao. Sem banco de dados; o progresso fica no navegador de cada pessoa.
- Motivo: amigos nao conseguiam abrir o artefato (pagina nao encontrada) por falta de acesso ao artefato.

## v2.1.0 - 2026-11-30
- Som ao enviar a resposta: duas notas subindo para acerto e duas notas graves para erro (gerados no navegador, sem arquivos de audio).
- Botao de som ligado/desligado na tela inicial e no icone de nota da licao; a escolha fica salva no historico.

## v2.0.0 - 2026-11-30
- Conteudo reorganizado pela ementa da disciplina (Unidades 2 a 6, com subtopicos 2.1 a 6.5), tudo convertido para C.
- Banco de questoes em `bank.json`: 216 questoes (72 faceis, 72 medias, 72 dificeis) e 145 cartoes, em PT e ES.
- Niveis de dificuldade (Facil, Medio, Dificil, Misto) escolhidos na tela inicial.
- Historico por pessoa (questoes vistas, acertos, XP, sequencia, idioma) salvo no banco do artefato (`data/users/<id>/progress`), com copia no localStorage.
- Selecao sem repeticao: questoes nunca vistas primeiro; quando acabam, entram as mais erradas e as vistas ha mais tempo, com aviso na tela.
- Botao "Zerar historico" com confirmacao na propria pagina.
- Correcao: resposta digitada composta so por ";" agora e aceita.
- Todas as 57 questoes de leitura de codigo foram compiladas e executadas com gcc para conferir a resposta.

## v1.0.0 - 2026-11-30
- Primeira versao: 6 unidades basicas de C (entrada e saida, tipos, condicionais, lacos, funcoes e arrays, ponteiros), licoes com 5 formatos de questao, cartoes e treino misto, PT/ES.

## Modelo de prompt (2026-12-04)
- Novo PROMPT-GERAR-QUESTOES.md: prompt pronto para gerar questões/cartões (unidade ou desafio) no formato aceito pelo admin. Sem mudança de código.

## v3.3.1 - 2026-12-04 (migração do banco mais robusta)
- dojo_db.php: a migração v1->v2 agora é feita em passos independentes e repetíveis (coluna challenge_id, coluna cpoints, índice, chave estrangeira), cada um só se faltar. Antes, se um passo falhasse no meio, o seguinte nunca rodava.
- admin.php: a aba Desafios confere também as colunas de attempts e mostra aviso (em vez de erro fatal) se o banco ainda não foi atualizado.
