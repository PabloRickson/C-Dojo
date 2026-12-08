# CONTEXT - C Dojo

## O que e
App estilo Duolingo para Pablo treinar palavras-chave e expressoes da linguagem C, em portugues e espanhol. Publicado como artefato (pagina unica `c-dojo.html` + `bank.json`).

## Origem do conteudo
Ementa da disciplina de algoritmos (em pseudocodigo), convertida para C:
- Unidade 2 Introducao a algoritmos (2.1 Etapas, 2.2 Conceitos basicos, 2.3 Metodologia)
- Unidade 3 Tipos de dados e instrucoes primitivas (3.1 Tipos, 3.2 Variaveis, 3.3 Constantes, 3.4 Operadores)
- Unidade 4 Desenvolvimento de algoritmos (4.1 Entrada e saida, 4.2 Sequencial, 4.3 Desvio, 4.4 Repeticao)
- Unidade 5 Conjuntos homogeneos (5.1 Vetores, 5.2 Matrizes)
- Unidade 6 Modularizacao (6.1 Subprogramas, 6.2 Escopo, 6.3 Procedimentos, 6.4 Funcoes, 6.5 Passagem de parametros)
Procedimento = funcao void em C; funcao = funcao com retorno.

## Arquitetura
- `bank.json`: units (com subs), cards, questions. Cada item tem id estavel (`u3-q012`, `u3-c004`). Ao ampliar o banco, so ACRESCENTAR itens no fim para nao quebrar o historico.
- Tipos de questao: mcq, fill (uma lacuna ___ com 4 opcoes), read (o que imprime), add (escolher a linha), type (digitar; `a` e lista de respostas aceitas).
- Opcao em texto e objeto {pt,es}; opcao de codigo e string simples.
- Historico: `P = {v,xp,streak,last,lvl,lang,seen:{id:{n,w,t,k}},u}`. `seen` guarda tentativas, erros, ultimo horario e ultimo resultado.
- Persistencia: localStorage (`cdojo2`) sempre; banco do artefato em `data/users/<id>/progress` quando disponivel (capabilities db + user). Vence o registro com `u` (timestamp) mais novo.
- Selecao: filtro por unidade/subtopico/nivel; primeiro questoes sem `seen`; depois as de maior taxa de erro e mais antigas.
- Som: Web Audio sintetizado em `beep(ok)` (acerto 659 Hz e 880 Hz seno; erro 220 Hz e 165 Hz dente de serra), tocado em `check()`; `P.mute` desliga; `P.vol` (0-100, padrao 100) regula. Multiplicador: ate 50% linear (50% = nivel da v2.0); acima de 50% sobe ate 2,5x. Saida passa por WaveShaper tanh (limitador suave).
- XP por acerto: facil 4, medio 6, dificil 10; +10 por licao sem erros.

## Verificacao
Banco: 432 questoes (2 lotes por subtopico, ids u2-q001..q036 e q037..q072 etc.) e 217 cartoes. Questoes `read` conferidas com gcc (-std=gnu99). Teste de navegador (Playwright) cobriu: sem repeticao entre licoes, banner de revisao, gravacao no banco, persistencia apos recarregar, ES, tema claro/escuro, sem rolagem horizontal.

## Pendencias / ideias
Mais questoes por subtopico (hoje 8 por nivel), strings/fgets/arquivos (fopen), recursao em mais profundidade.

## Distribuicao
- Artefato publicado e privado; quem recebe so o link do chat nao abre a pagina (pagina nao encontrada). Para amigos: pacote independente em dist/c-dojo (index.html com `<script id="bank-data" type="application/json">` embutido). Para atualizar o banco, regenerar o index.html a partir de bank.json.

## Ordem e selecao
- Lição sempre em ordem aleatoria (inclusive treino misto); questao errada volta em posicao sorteada da fila; cartoes embaralhados a cada rodada.

## Painel admin (v2.4.0)
- Arquivos: admin.php (telas e acoes), admin_lib.php (auth, validacao, backups). Dados em `data/` (auth.php com hash, attempts.json, backups/bank-AAAAMMDD-HHMMSS-<acao>[-n].json, max 20), criada automaticamente; `data/.htaccess` nega acesso (so Apache).
- Senha inicial a1s2d3 (trocar na aba Senha). Sessao `dojo_admin`, CSRF por token, bloqueio por IP 5 erros = 5 min.
- Validacao exige: u/s existentes nas units, lv easy|medium|hard, t mcq|fill|type|read|add; fill/type/add exigem ___ em `c`; read exige `c`; type usa `a` como lista; demais usam indice `a`. Ids novos: uN-qNNN / uN-cNNN (max+1 por unidade).
- Gravacao atomica (lock + arquivo temporario + rename) com backup antes de cada escrita.
- index.html le bank.json por fetch (sem cache) e usa a copia embutida so como fallback.
- Pasta no servidor precisa de escrita pelo PHP (bank.json e data/). Requer mbstring.

## Ranking - etapa 1 (banco)
- Banco mestre privado: data/bank.json. Publico: bank-public.json (sem a/e). Legado: bank.json na raiz enquanto `legacy_full_bank` = true (remover na etapa 5).
- MySQL/MariaDB via dojo_db.php; credenciais em data/config.php (criado por install.php, que exige login do admin). Fuso do banco: UTC; exibicao America/Sao_Paulo.
- Pontos por acerto na 1a tentativa do periodo: easy 1, medium 3, hard 5. Alvo PHP 7.4 (evitar sintaxe PHP 8).

## Ranking - etapa 2 (contas)
- api.php: sessao `dojo_user`; o app busca `?a=session` para obter o token CSRF e envia em `X-CSRF-Token` nos POST (JSON). Reset de senha pelo admin vem na etapa 4.

## Ranking - etapa 3 (servidor)
- Ranking calculado por consulta: soma de attempts.points em [inicio,fim) onde nao existe tentativa anterior do mesmo usuario+questao dentro do periodo. Datas em UTC no banco, ISO com Z na API.
- Periodos ainda sem tela de criacao (etapa 4): inserir via SQL em `periods` para testar.

## Ranking - etapa 4 (admin)
- Abas Periodos/Usuarios em admin.php (logica em admin_ranking.php). Sessao do usuario guarda `pwv` (= users.pw_changed_at); se diferir do banco a sessao e descartada.

## Ranking - etapa 5 (app v3.0.0)
- index.html: so modo servidor (api.php + bank-public.json). Estado de telas: V = null|auth|profile|rank; USER/CSRF globais; api() refaz a chamada uma vez se o CSRF expirar.
- Indices enviados ao servidor sao os ORIGINAIS das opcoes (as opcoes sao embaralhadas so na tela).

## Instalacao no servidor (resumo)
1. Subir todos os arquivos (index.html, api.php, admin.php, admin_lib.php, admin_ranking.php, admin_units.php, dojo_db.php, install.php, config.sample.php, glossary.json) na mesma pasta; a pasta precisa ser gravavel pelo PHP.
2. Abrir admin.php, entrar (senha inicial a1s2d3) e trocar a senha.
3. Abrir install.php: informar MySQL, "Testar e salvar", depois "Criar / atualizar tabelas". Conferir o aviso sobre data/.
4. Admin > Periodos: criar ao menos um periodo ativo. Abrir index.html.
Limites conhecidos: gabarito pode ser descoberto por tentativa como visitante (mitigado por limite de respostas e regra de 1a tentativa); sem recuperacao de senha por e-mail (admin reseta); testado em PHP 8.3 e MariaDB 10.11, nao em PHP 7.4/MariaDB 11.4.

## Unidades (v3.2.0)
- Unidade no bank.json: {id,n,t,subs,card?:{icon,color,d},feat?}. Ordem = ordem do array; unidades com feat aparecem primeiro no app. Logica em admin_units.php.

## Termos clicaveis e ranking inicial (v3.1.0)
- glossary.json: termos PT/ES ({k,pt,es,ex,p}); editar o arquivo basta. Tela inicial mostra posicao/pontos nos periodos ativos (ate 3).

## Rodadas (v3.2.1)
- Maximo de 10 questoes por rodada (ROUND_MAX em index.html).
- Contadores das unidades seguem o filtro de nivel (comportamento esperado).

## Cartao de ranking (v3.2.2)
- `miniHtml()` em index.html devolve o cartao inteiro (classe `.rkmini`, `data-act="rank"`): titulo + username, periodos ativos (ate 3) lado a lado com flex-wrap; #1 usa classe `.gold` + `.spark`.
- Questoes inseridas pelo admin vao para a unidade do campo "u" (as 10 novas foram para u5, nao u2). Contadores seguem o filtro de nivel.
- Possiveis duplicadas no banco: u5-q099..q108 repetem u5-q089..q098 (decisao em aberto: remover).

## Estado atual (2026-12-03)
- Versao: v3.2.2. Feito: rodadas de 10 e cartao de ranking compacto; falta subir index.html no servidor (nao confirmado).
- Banco: bank-public.json recebido = 492 questoes; bank.json recebido = 432. O mestre e data/bank.json; nao sobrescrever com a copia antiga.

## Em aberto
- Confirmar quantas questoes tem o data/bank.json no servidor (esperado: 492).

## Proxima sessao
- Comecar conferindo o item em aberto.
