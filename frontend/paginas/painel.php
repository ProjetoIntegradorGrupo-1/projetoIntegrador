<?php
/**
 * ============================================================================
 * frontend/paginas/painel.php — Painel Principal (Dashboard) do Sistema Axion
 * ============================================================================
 * COMO FUNCIONA:
 *   Página central pós-login. O PHP no topo faz 3 tarefas antes de renderizar o HTML:
 *   1. Valida a sessão no banco (axion_exigir_perfil) e identifica o perfil real (RN01).
 *   2. Calcula contadores de pendências (assinaturas, checklists pendentes, locações/clientes).
 *   3. Monta o menu lateral dinâmico conforme o perfil (Admin, Supervisor, Motorista ou Cliente).
 *
 * INTEGRAÇÃO COM JAVASCRIPT:
 *   Ao final do HTML, exporta os dados de sessão em window.AXION_PAINEL_CONFIG e carrega
 *   frontend/js/painel.js, que consome backend/api/roteador.php para preencher tabelas,
 *   KPIs e gráficos Chart.js sem recarregar a página.
 */
require_once __DIR__ . '/../../backend/config/conexao_banco.php';
require_once __DIR__ . '/../../backend/compartilhado/autenticacao_sessao.php';

// O nível de acesso vem do banco a cada página (não existe "simular/trocar perfil")
$eu             = axion_exigir_perfil();
$nome_usuario   = $eu['nome'];
$primeiro_nome  = explode(' ', trim($nome_usuario))[0] ?: $nome_usuario;
$perfil_usuario = $eu['perfil'];
$csrf           = axion_csrf_token();
$stFoto = $pdo->prepare("SELECT foto FROM Usuarios WHERE id_usuario = :id");
$stFoto->execute([':id' => $eu['id']]);
$minhaFoto = $stFoto->fetchColumn() ?: null;

$isAdmin      = ($perfil_usuario === 'admin');
$isSupervisor = ($perfil_usuario === 'supervisor');
$isGestor     = $isAdmin || $isSupervisor;
$isMotorista  = ($perfil_usuario === 'motorista');
$isCliente    = ($perfil_usuario === 'cliente');
// Vistoria é operacional (supervisor e motorista); o admin cuida da gestão do sistema
$podeVistoriar = $isSupervisor || $isMotorista;

// Solicitações que dependem da assinatura do usuário logado
$stPend = $pdo->prepare("SELECT COUNT(*) FROM Checklist_Execucoes WHERE recusado_em IS NULL AND
    ((id_motorista = :a AND assinado_motorista_em IS NULL) OR (id_vistoriador = :b AND assinado_vistoriador_em IS NULL))");
$stPend->execute([':a' => $eu['id'], ':b' => $eu['id']]);
$minhasPendencias = (int)$stPend->fetchColumn();
// Pendência do admin: modelos de checklist aguardando aprovação
if ($isAdmin) {
    $minhasPendencias = (int)$pdo->query("SELECT COUNT(*) FROM Checklists WHERE status_aprovacao = 'pendente'")->fetchColumn();
}

// Pedidos de locação aguardando admin/supervisor
$locacoesPendentes = $isGestor ? (int)$pdo->query("SELECT COUNT(*) FROM Locacoes WHERE status = 'pendente'")->fetchColumn() : 0;
// Clientes que se cadastraram sozinhos e aguardam aprovação
$clientesPendentes = $isGestor ? (int)$pdo->query("SELECT COUNT(*) FROM Usuarios WHERE perfil = 'cliente' AND status = 'pendente'")->fetchColumn() : 0;

// Menu de acordo com o perfil (o mesmo é montado pelo axion_comum.js nas outras telas)
if ($isAdmin) {
    $menu = [
        'inicio'     => ['bi-speedometer2', 'Painel'],
        'aprovacoes' => ['bi-patch-check', 'Aprovações'],
        'locacoes'   => ['bi-key', 'Locações'],
        'usuarios'   => ['bi-people', 'Usuários'],
        'checklists' => ['bi-ui-checks-grid', 'Modelos de checklist'],
        'frota'      => ['bi-truck-front', 'Frota'],
        'vistorias'  => ['bi-clipboard2-check', 'Vistorias'],
        'admin'      => ['bi-gear', 'Administração'],
    ];
} elseif ($isSupervisor) {
    $menu = [
        'inicio'     => ['bi-speedometer2', 'Painel'],
        'vistorias'  => ['bi-clipboard2-check', 'Vistorias da equipe'],
        'locacoes'   => ['bi-key', 'Locações'],
        'usuarios'   => ['bi-people', 'Minha equipe'],
        'frota'      => ['bi-truck-front', 'Frota'],
        'checklists' => ['bi-ui-checks-grid', 'Checklists'],
    ];
} elseif ($isMotorista) {
    $menu = [
        'inicio'    => ['bi-speedometer2', 'Painel'],
        'vistorias' => ['bi-clipboard2-check', 'Minhas vistorias'],
        'frota'     => ['bi-truck-front', 'Frota'],
    ];
} else {
    // Cliente: só aluga veículos e acompanha as próprias locações
    $menu = [
        'inicio'   => ['bi-house-door', 'Início'],
        'locar'    => ['bi-car-front', 'Alugar um veículo'],
        'locacoes' => ['bi-calendar-check', 'Minhas locações'],
    ];
}
$secaoPendencia = $isAdmin ? 'aprovacoes' : ($isCliente ? 'locacoes' : 'vistorias');

// Compatibilidade com os links antigos (?aba=veiculos / ?aba=checklists)
$aba = $_GET['aba'] ?? 'inicio';
$aba = ['veiculos' => 'frota'][$aba] ?? $aba;
if (!isset($menu[$aba])) $aba = 'inicio';

$subtitulos = [
    'admin'      => 'Gestão do sistema: aprove os checklists dos supervisores, administre os usuários e compare as equipes.',
    'supervisor' => 'Acompanhe a sua equipe e aprove as vistorias que chegam para você.',
    'motorista'  => 'Faça suas vistorias e acompanhe o que ainda falta assinar.',
    'cliente'    => 'Escolha um veículo disponível, peça a locação e acompanhe o prazo de devolução.',
];
$hora = (int)date('H');
$saudacao = $hora < 12 ? 'Bom dia' : ($hora < 18 ? 'Boa tarde' : 'Boa noite');

$sucessoMsg = $_GET['sucesso'] ?? '';
$mapaMensagens = [
    'admin_cadastrado'      => 'Administrador cadastrado.',
    'supervisor_cadastrado' => 'Supervisor cadastrado.',
    'motorista_cadastrado'  => 'Motorista cadastrado e vinculado ao supervisor responsável.',
    'cliente_cadastrado'    => 'Cliente cadastrado.',
    'usuario_cadastrado'    => 'Usuário cadastrado.',
    'usuario_editado'       => 'Alterações do usuário salvas.',
    'usuario_excluido'      => 'Usuário excluído.',
    'veiculo_cadastrado'    => 'Veículo cadastrado na frota.',
    'veiculo_editado'       => 'Alterações do veículo salvas.',
    'veiculo_excluido'      => 'Veículo excluído da frota.',
    'checklist_criado'      => 'Modelo de checklist criado e já disponível para as vistorias.',
    'checklist_enviado_aprovacao' => 'Modelo enviado para o administrador aprovar. Ele aparece para as vistorias assim que for aprovado.',
    'checklist_editado'     => 'Alterações do modelo de checklist salvas.',
    'checklist_excluido'    => 'Modelo de checklist excluído.',
    'checklist_arquivado'   => 'Modelo arquivado: ele já tem vistorias registradas, por isso não foi apagado. Para usar de novo, edite e salve o modelo.',
    'usuario_desativado'    => 'Conta desativada: este usuário já tem histórico (vistorias ou locações), por isso não foi apagado. Para reativar, edite o usuário.',
];
$erroMsg = $_GET['erro'] ?? '';
$mapaErros = [
    'sem_permissao'        => 'Seu nível de acesso não permite esta operação.',
    'formulario_expirado'  => 'O formulário expirou. Recarregue a página e tente novamente.',
    'vistoria_invalida'    => 'Esta vistoria não pode mais ser alterada.',
];
?>
<!DOCTYPE html>
<html lang="pt-br">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Painel - Axion Gestão de Frota & Checklists</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../css/estilos_axion.css">
    <link rel="icon" type="image/png" href="../img/favicon.png">
</head>

<body class="<?php echo $isAdmin ? 'tema-admin' : ''; ?>">
    <nav class="axion-navbar text-white">
        <div class="container-fluid px-3 px-lg-4 d-flex flex-nowrap justify-content-between align-items-center gap-2">
            <div class="d-flex align-items-center gap-2 min-w-0">
            <button type="button" class="btn btn-sm btn-outline-light d-lg-none btn-menu-mobile" data-abrir-menu aria-label="Abrir menu"><i class="bi bi-list fs-5"></i></button>
            <a href="painel.php" class="axion-brand">
                <img src="../img/logo.png" class="axion-logo" alt="Logo Axion">
                <span>AXION</span>
                <span class="axion-brand-badge"><?php echo $isAdmin ? 'Administração' : ($isCliente ? 'Locação de veículos' : 'Frota & Checklists'); ?></span>
            </a>
            </div>
            <div class="d-flex align-items-center gap-2 gap-md-3">
                <?php if ($minhasPendencias > 0): ?>
                <a href="<?php echo $isAdmin ? 'painel.php?aba=aprovacoes' : ($isCliente ? 'painel.php?aba=locacoes' : 'painel.php?aba=vistorias&filtro=minhas_pendencias'); ?>" class="btn btn-sm btn-warning fw-semibold">
                    <i class="bi bi-bell-fill me-1"></i><?php echo $minhasPendencias; ?><span class="d-none d-sm-inline"><?php echo ($isMotorista || $isCliente) ? ' para assinar' : ' para aprovar'; ?></span>
                </a>
                <?php endif; ?>
                <?php if ($locacoesPendentes > 0): ?>
                <a href="painel.php?aba=locacoes&filtro=pendente" class="btn btn-sm btn-info fw-semibold" title="Pedidos de locação aguardando aprovação">
                    <i class="bi bi-key-fill me-1"></i><?php echo $locacoesPendentes; ?><span class="d-none d-sm-inline"> <?php echo $locacoesPendentes > 1 ? 'locações' : 'locação'; ?></span>
                </a>
                <?php endif; ?>
                <a href="usuarios/meu_perfil.html" class="d-flex align-items-center gap-2 small border-start ps-3 border-light border-opacity-25 text-white text-decoration-none" title="Meu perfil">
                    <?php if ($minhaFoto): ?>
                    <img src="../../backend/api/roteador.php?acao=foto_usuario&id=<?php echo (int)$eu['id']; ?>&v=<?php echo urlencode(pathinfo($minhaFoto, PATHINFO_FILENAME)); ?>" alt="" class="axion-avatar" style="width:34px;height:34px">
                    <?php else: ?>
                    <span class="axion-avatar axion-avatar-iniciais" style="width:34px;height:34px;font-size:14px"><?php
                        $partesNome = preg_split('/\s+/', trim($nome_usuario));
                        echo htmlspecialchars(mb_strtoupper(mb_substr($partesNome[0], 0, 1) . (count($partesNome) > 1 ? mb_substr(end($partesNome), 0, 1) : '')));
                    ?></span>
                    <?php endif; ?>
                    <div class="lh-sm d-none d-md-block">
                        <div class="fw-semibold"><?php echo htmlspecialchars($nome_usuario); ?></div>
                        <div class="text-white-50"><?php echo ucfirst(htmlspecialchars($perfil_usuario)); ?> · Meu perfil</div>
                    </div>
                </a>
                <a href="../../backend/acoes/encerrar_sessao.php" class="btn btn-sm btn-outline-light" title="Sair"><i class="bi bi-box-arrow-right"></i><span class="d-none d-sm-inline ms-1">Sair</span></a>
            </div>
        </div>
    </nav>

    <div class="painel-layout">
        <!-- MENU LATERAL -->
        <aside class="painel-menu">
            <div class="menu-box">
                <?php if ($podeVistoriar): ?>
                <a href="vistorias/realizar_vistoria.html" class="btn btn-warning fw-semibold w-100 mb-2 menu-cta"><i class="bi bi-plus-circle me-1"></i>Nova vistoria</a>
                <?php endif; ?>
                <div class="menu-titulo">Menu</div>
                <?php foreach ($menu as $chave => [$icone, $rotulo]): ?>
                <a href="#<?php echo $chave; ?>" class="menu-link <?php echo $aba === $chave ? 'ativo' : ''; ?>" data-secao="<?php echo $chave; ?>">
                    <i class="bi <?php echo $icone; ?>"></i><span><?php echo htmlspecialchars($rotulo); ?></span>
                    <?php if ($chave === $secaoPendencia && $minhasPendencias > 0): ?>
                    <span class="badge rounded-pill bg-warning text-dark"><?php echo $minhasPendencias; ?></span>
                    <?php elseif ($chave === 'locacoes' && $locacoesPendentes > 0): ?>
                    <span class="badge rounded-pill bg-info text-dark"><?php echo $locacoesPendentes; ?></span>
                    <?php elseif ($chave === 'usuarios' && $clientesPendentes > 0): ?>
                    <span class="badge rounded-pill bg-success" id="badge-clientes-pendentes"><?php echo $clientesPendentes; ?></span>
                    <?php endif; ?>
                </a>
                <?php endforeach; ?>
            </div>
        </aside>

        <main class="painel-conteudo">
            <?php if ($erroMsg && isset($mapaErros[$erroMsg])): ?>
            <div class="alert alert-danger shadow-sm" role="alert"><i class="bi bi-exclamation-octagon-fill me-2"></i><?php echo htmlspecialchars($mapaErros[$erroMsg]); ?></div>
            <?php endif; ?>
            <?php if ($sucessoMsg && isset($mapaMensagens[$sucessoMsg])): ?>
            <div class="alert alert-success alert-dismissible fade show shadow-sm d-flex align-items-center" role="alert">
                <i class="bi bi-check-circle-fill fs-5 me-2"></i>
                <div><?php echo htmlspecialchars($mapaMensagens[$sucessoMsg]); ?></div>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button>
            </div>
            <?php endif; ?>

            <!-- ===================== PAINEL INICIAL ===================== -->
            <section class="secao" id="secao-inicio">
                <div class="secao-topo">
                    <div>
                        <h1><?php echo $saudacao . ', ' . htmlspecialchars($primeiro_nome); ?></h1>
                        <p><?php echo $subtitulos[$perfil_usuario]; ?></p>
                    </div>
                    <!-- Atalhos do perfil -->
                    <div class="d-flex flex-wrap gap-2">
                        <?php if ($isGestor): ?>
                        <a href="usuarios/cadastrar_usuario.html" class="btn btn-outline-primary btn-sm"><i class="bi bi-person-plus me-1"></i><?php echo $isSupervisor ? 'Cadastrar motorista' : 'Cadastrar usuário'; ?></a>
                        <a href="veiculos/cadastrar_veiculo.html" class="btn btn-outline-primary btn-sm"><i class="bi bi-truck me-1"></i>Cadastrar veículo</a>
                        <a href="checklists/criar_modelo_checklist.html" class="btn btn-outline-primary btn-sm" title="<?php echo $isSupervisor ? 'Vai para aprovação do administrador' : ''; ?>"><i class="bi bi-ui-checks me-1"></i>Criar checklist</a>
                        <?php endif; ?>
                        <?php if ($podeVistoriar): ?>
                        <a href="vistorias/realizar_vistoria.html" class="btn btn-warning btn-sm fw-semibold"><i class="bi bi-plus-circle me-1"></i>Nova vistoria</a>
                        <?php endif; ?>
                        <?php if ($isCliente): ?>
                        <a href="#locar" data-secao="locar" class="btn btn-primary btn-sm fw-semibold"><i class="bi bi-car-front me-1"></i>Alugar um veículo</a>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($minhasPendencias > 0 && !$isCliente): ?>
                <div class="card border-warning shadow-sm mb-3">
                    <div class="card-header bg-warning-subtle fw-semibold">
                        <i class="bi bi-bell-fill text-warning-emphasis me-1"></i>
                        <?php echo $isAdmin ? 'Modelos de checklist aguardando a sua aprovação' : ($isSupervisor ? 'Vistorias aguardando a sua aprovação' : 'Vistorias aguardando a sua assinatura'); ?> (<?php echo $minhasPendencias; ?>)
                    </div>
                    <div class="list-group list-group-flush" id="lista-solicitacoes">
                        <div class="list-group-item text-muted small">Carregando...</div>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($locacoesPendentes > 0): ?>
                <div class="alert alert-info d-flex flex-wrap align-items-center justify-content-between gap-2 shadow-sm">
                    <div><i class="bi bi-key-fill me-1"></i><strong><?php echo $locacoesPendentes; ?></strong> <?php echo $locacoesPendentes > 1 ? 'pedidos de locação aguardando' : 'pedido de locação aguardando'; ?> a sua aprovação.</div>
                    <a href="#locacoes" data-secao="locacoes" class="btn btn-sm btn-info fw-semibold">Ver pedidos</a>
                </div>
                <?php endif; ?>

                <?php if ($clientesPendentes > 0): ?>
                <div class="alert alert-success d-flex flex-wrap align-items-center justify-content-between gap-2 shadow-sm" id="alerta-clientes-pendentes">
                    <div><i class="bi bi-person-plus-fill me-1"></i><strong><?php echo $clientesPendentes; ?></strong> <?php echo $clientesPendentes > 1 ? 'novos clientes se cadastraram e aguardam' : 'novo cliente se cadastrou e aguarda'; ?> a sua aprovação.</div>
                    <a href="#usuarios" data-secao="usuarios" class="btn btn-sm btn-success fw-semibold">Ver cadastros</a>
                </div>
                <?php endif; ?>

                <!-- Indicadores (preenchidos pelo JS conforme o perfil) -->
                <div class="row g-3 mb-3" id="kpis"></div>

                <!-- Gráficos e quadros do perfil -->
                <div class="row g-3" id="graficos">
                    <?php if ($isAdmin): ?>
                    <div class="col-xl-7"><div class="cartao"><h3>Comparativo entre equipes</h3><div class="cartao-sub">Vistorias aprovadas por cada supervisor nos últimos 30 dias</div><div class="grafico"><canvas id="g-supervisores"></canvas></div></div></div>
                    <div class="col-xl-5"><div class="cartao">
                        <h3>Supervisores</h3><div class="cartao-sub">Tamanho da equipe e o que está parado com cada um</div>
                        <div class="table-responsive"><table class="table table-sm align-middle mb-0">
                            <thead><tr><th>Supervisor</th><th class="text-center">Motoristas</th><th class="text-center">Vistorias p/ aprovar</th><th class="text-center">Checklists</th></tr></thead>
                            <tbody id="tbody-supervisores"><tr><td colspan="4" class="text-muted small">Carregando...</td></tr></tbody>
                        </table></div>
                    </div></div>
                    <div class="col-xl-4"><div class="cartao"><h3>Usuários ativos por perfil</h3><div class="cartao-sub" id="sub-usuarios">Contas que podem entrar no sistema</div><div class="grafico"><canvas id="g-usuarios"></canvas></div></div></div>
                    <div class="col-xl-4"><div class="cartao"><h3>Modelos de checklist</h3><div class="cartao-sub">Situação da aprovação</div><div class="grafico"><canvas id="g-checklists"></canvas></div></div></div>
                    <div class="col-xl-4"><div class="cartao"><h3>Frota por situação</h3><div class="cartao-sub">Veículos cadastrados</div><div class="grafico"><canvas id="g-frota"></canvas></div></div></div>
                    <div class="col-xl-8"><div class="cartao"><h3>Vistorias no sistema (14 dias)</h3><div class="cartao-sub">Todas as equipes, por dia</div><div class="grafico"><canvas id="g-dias"></canvas></div></div></div>
                    <div class="col-xl-4"><div class="cartao"><h3>Veículos com mais avarias</h3><div class="cartao-sub">Não conformes nos últimos 90 dias</div><div class="grafico"><canvas id="g-avarias"></canvas></div></div></div>
                    <?php elseif ($isSupervisor): ?>
                    <div class="col-xl-7"><div class="cartao"><h3>Vistorias da sua equipe (14 dias)</h3><div class="cartao-sub">Quantidade por dia, separando conformes e não conformes</div><div class="grafico"><canvas id="g-dias"></canvas></div></div></div>
                    <div class="col-xl-5"><div class="cartao"><h3>Vistorias por motorista</h3><div class="cartao-sub">Sua equipe nos últimos 30 dias</div><div class="grafico"><canvas id="g-motoristas"></canvas></div></div></div>
                    <div class="col-xl-7"><div class="cartao">
                        <h3>Sua equipe</h3><div class="cartao-sub">Motoristas vinculados a você: você aprova as vistorias deles</div>
                        <div class="table-responsive"><table class="table table-sm align-middle mb-0">
                            <thead><tr><th>Motorista</th><th>CNH</th><th>Última vistoria</th></tr></thead>
                            <tbody id="tbody-equipe"><tr><td colspan="3" class="text-muted small">Carregando...</td></tr></tbody>
                        </table></div>
                    </div></div>
                    <div class="col-xl-5"><div class="cartao">
                        <h3>Meus checklists</h3><div class="cartao-sub">Modelos que você criou e a situação da aprovação pelo administrador</div>
                        <div id="meus-checklists" class="d-flex flex-column gap-2"><span class="text-muted small">Carregando...</span></div>
                        <a href="painel.php?aba=checklists&filtro=meus" class="btn btn-sm btn-outline-primary mt-3">Ver meus checklists</a>
                    </div></div>
                    <div class="col-xl-7"><div class="cartao"><h3>Veículos com mais avarias</h3><div class="cartao-sub">Vistorias não conformes da equipe (90 dias)</div><div class="grafico"><canvas id="g-avarias"></canvas></div></div></div>
                    <?php elseif ($isMotorista): ?>
                    <div class="col-xl-7"><div class="cartao"><h3>Suas vistorias nos últimos 14 dias</h3><div class="cartao-sub">Conformes e não conformes por dia</div><div class="grafico"><canvas id="g-dias"></canvas></div></div></div>
                    <div class="col-xl-5"><div class="cartao">
                        <h3>Últimas vistorias</h3><div class="cartao-sub">Clique para ver os detalhes</div>
                        <div class="list-group list-group-flush" id="ultimas-vistorias"><div class="text-muted small">Carregando...</div></div>
                    </div></div>
                    <?php else: ?>
                    <div class="col-xl-7"><div class="cartao h-100">
                        <h3>Sua locação</h3><div class="cartao-sub">Veículo que está com você e o prazo para devolver</div>
                        <div id="cliente-locacao-atual"><span class="text-muted small">Carregando...</span></div>
                    </div></div>
                    <div class="col-xl-5"><div class="cartao h-100">
                        <h3>Disponíveis para alugar</h3><div class="cartao-sub">Alguns dos veículos livres agora</div>
                        <div id="cliente-destaques" class="d-flex flex-column gap-2"><span class="text-muted small">Carregando...</span></div>
                        <a href="#locar" data-secao="locar" class="btn btn-primary mt-3 w-100"><i class="bi bi-car-front me-1"></i>Ver todos e alugar</a>
                    </div></div>
                    <?php endif; ?>
                </div>
            </section>

            <?php if (!$isCliente): ?>
            <!-- ===================== VISTORIAS ===================== -->
            <section class="secao" id="secao-vistorias">
                <div class="secao-topo">
                    <div>
                        <h1><?php echo $isMotorista ? 'Minhas vistorias' : 'Vistorias'; ?></h1>
                        <p>Checklists preenchidos, resultado e situação das assinaturas.</p>
                    </div>
                    <?php if ($podeVistoriar): ?>
                    <a href="vistorias/realizar_vistoria.html" class="btn btn-warning fw-semibold"><i class="bi bi-plus-circle me-1"></i>Nova vistoria</a>
                    <?php endif; ?>
                </div>
                <div class="cartao mb-3">
                    <div class="row g-2">
                        <div class="col-md-7">
                            <input type="search" id="busca-vistorias-q" class="form-control" placeholder="Buscar por placa, motorista, vistoriador ou checklist..." oninput="buscarComAtraso('vistorias')">
                        </div>
                        <div class="col-md-5">
                            <select id="busca-vistorias-status" class="form-select" onchange="carregarBusca('vistorias')">
                                <option value="">Todas</option>
                                <?php if ($podeVistoriar): ?><option value="minhas_pendencias">Aguardando a minha assinatura</option><?php endif; ?>
                                <option value="pendente">Aguardando assinatura</option>
                                <option value="conforme">Conformes</option>
                                <option value="nao_conforme">Não conformes</option>
                                <option value="recusada">Recusadas</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="axion-table-wrapper">
                    <div class="table-responsive">
                        <table class="table table-hover axion-table mb-0">
                            <thead><tr><th>#</th><th>Data</th><th>Placa</th><th>Checklist</th><th>Motorista</th><th>Vistoriador</th><th>Resultado</th><th class="text-end">Ações</th></tr></thead>
                            <tbody id="tbody-vistorias"><tr><td colspan="8" class="text-center py-4 text-muted">Carregando...</td></tr></tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- ===================== FROTA ===================== -->
            <section class="secao" id="secao-frota">
                <div class="secao-topo">
                    <div><h1>Frota</h1><p>Veículos cadastrados e situação atual.</p></div>
                    <?php if ($isGestor): ?>
                    <a href="veiculos/cadastrar_veiculo.html" class="btn btn-success"><i class="bi bi-plus-lg me-1"></i>Cadastrar veículo</a>
                    <?php endif; ?>
                </div>
                <div class="cartao mb-3">
                    <div class="row g-2">
                        <div class="col-md-5"><input type="search" id="busca-veiculos-q" class="form-control" placeholder="Buscar por placa, marca, modelo, cor, Renavam ou chassi..." oninput="buscarComAtraso('veiculos')"></div>
                        <div class="col-md-3<?php echo $perfil_usuario === 'motorista' ? ' d-none' : ''; ?>">
                            <select id="busca-veiculos-finalidade" class="form-select" onchange="carregarBusca('veiculos')">
                                <option value="">Frota e locação</option>
                                <option value="frota">Só frota da empresa</option>
                                <option value="locacao">Só locação</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <select id="busca-veiculos-status" class="form-select" onchange="carregarBusca('veiculos')">
                                <option value="">Todas as situações</option>
                                <option value="ativo">Ativo</option>
                                <option value="em_rota">Em rota</option>
                                <option value="manutencao">Em manutenção</option>
                                <option value="locado">Locado</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="axion-table-wrapper">
                    <div class="table-responsive">
                        <table class="table table-hover axion-table mb-0">
                            <thead><tr><th>Placa</th><th>Veículo</th><th>Ano</th><th>Cor</th><th>Km</th><th>Situação</th><th class="text-end">Ações</th></tr></thead>
                            <tbody id="tbody-veiculos"><tr><td colspan="7" class="text-center py-4 text-muted">Carregando...</td></tr></tbody>
                        </table>
                    </div>
                </div>
            </section>
            <?php endif; ?>

            <?php if ($isCliente): ?>
            <!-- ===================== ALUGAR UM VEÍCULO (CLIENTE) ===================== -->
            <section class="secao" id="secao-locar">
                <div class="secao-topo">
                    <div><h1>Alugar um veículo</h1><p>Veículos livres agora. Escolha um, informe as datas e a empresa aprova o seu pedido.</p></div>
                </div>
                <div id="aviso-cnh"></div>
                <div class="row g-3" id="grade-veiculos"><div class="col-12 text-muted">Carregando...</div></div>
            </section>

            <!-- ===================== MINHAS LOCAÇÕES (CLIENTE) ===================== -->
            <section class="secao" id="secao-locacoes">
                <div class="secao-topo">
                    <div><h1>Minhas locações</h1><p>Seus pedidos, o que está com você e quando precisa devolver.</p></div>
                    <a href="#locar" data-secao="locar" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Alugar outro veículo</a>
                </div>
                <div class="d-flex flex-column gap-3" id="lista-minhas-locacoes"><span class="text-muted">Carregando...</span></div>
            </section>

            <!-- Pedido de locação -->
            <div class="modal fade" id="modal-locacao" tabindex="-1" aria-labelledby="titulo-modal-locacao" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <form class="modal-content" id="form-locacao">
                        <div class="modal-header">
                            <h5 class="modal-title" id="titulo-modal-locacao"><i class="bi bi-key me-1"></i>Pedir locação</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                        </div>
                        <div class="modal-body">
                            <div id="locacao-veiculo" class="d-flex align-items-center gap-3 mb-3"></div>
                            <input type="hidden" name="id_veiculo" id="locacao-id-veiculo">
                            <div class="row g-2">
                                <div class="col-6">
                                    <label for="locacao-retirada" class="form-label fw-semibold">Retirada</label>
                                    <input type="date" class="form-control" id="locacao-retirada" name="data_retirada" required>
                                </div>
                                <div class="col-6">
                                    <label for="locacao-devolucao" class="form-label fw-semibold">Devolução</label>
                                    <input type="date" class="form-control" id="locacao-devolucao" name="data_devolucao" required>
                                </div>
                            </div>
                            <div class="form-text mb-2" id="locacao-dias"></div>
                            <label for="locacao-obs" class="form-label fw-semibold mt-2">Observação <span class="text-muted fw-normal">(opcional)</span></label>
                            <textarea class="form-control" id="locacao-obs" name="observacao" rows="2" maxlength="255" placeholder="Ex.: preciso retirar à tarde"></textarea>
                            <div class="alert alert-danger small mt-3 mb-0 d-none" id="locacao-erro"></div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                            <button type="submit" class="btn btn-primary" id="locacao-enviar"><i class="bi bi-send me-1"></i>Enviar pedido</button>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($isGestor): ?>
            <!-- ===================== LOCAÇÕES (ADMIN E SUPERVISOR) ===================== -->
            <section class="secao" id="secao-locacoes">
                <div class="secao-topo">
                    <div><h1>Locações</h1><p>Pedidos dos clientes, veículos que estão com eles e as devoluções.</p></div>
                </div>
                <div class="row g-3 mb-3" id="kpis-locacoes"></div>
                <div class="cartao mb-3">
                    <div class="row g-2">
                        <div class="col-md-5">
                            <select id="busca-locacoes-status" class="form-select" onchange="carregarLocacoesGestor()">
                                <option value="">Todas</option>
                                <option value="pendente">Aguardando aprovação</option>
                                <option value="ativa">Em andamento</option>
                                <option value="atrasada">Atrasadas</option>
                                <option value="encerradas">Encerradas (devolvidas, recusadas e canceladas)</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="axion-table-wrapper">
                    <div class="table-responsive">
                        <table class="table table-hover axion-table mb-0">
                            <thead><tr><th>Cliente</th><th>Veículo</th><th>Período e situação</th><th class="text-end">Ações</th></tr></thead>
                            <tbody id="tbody-locacoes"><tr><td colspan="4" class="text-center py-4 text-muted">Carregando...</td></tr></tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- Ficha do cliente -->
            <div class="modal fade" id="modal-ficha-cliente" tabindex="-1" aria-labelledby="titulo-ficha-cliente" aria-hidden="true">
                <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="titulo-ficha-cliente"><i class="bi bi-person-vcard me-1"></i>Dados do cliente</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                        </div>
                        <div class="modal-body" id="corpo-ficha-cliente"></div>
                    </div>
                </div>
            </div>

            <!-- Recusar pedido / registrar devolução -->
            <div class="modal fade" id="modal-acao-locacao" tabindex="-1" aria-labelledby="titulo-acao-locacao" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <form class="modal-content" id="form-acao-locacao">
                        <div class="modal-header">
                            <h5 class="modal-title" id="titulo-acao-locacao"></h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
                        </div>
                        <div class="modal-body">
                            <div id="acao-locacao-resumo" class="small text-muted mb-3"></div>
                            <div id="acao-locacao-campo"></div>
                            <div class="alert alert-danger small mt-3 mb-0 d-none" id="acao-locacao-erro"></div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Voltar</button>
                            <button type="submit" class="btn" id="acao-locacao-enviar"></button>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($isGestor): ?>
            <!-- ===================== USUÁRIOS ===================== -->
            <section class="secao" id="secao-usuarios">
                <div class="secao-topo">
                    <div>
                        <h1><?php echo $isSupervisor ? 'Minha equipe' : 'Usuários'; ?></h1>
                        <p><?php echo $isSupervisor ? 'Seus motoristas e os clientes. Contas de supervisor e de administrador são gerenciadas pelo administrador.' : 'Todas as contas do sistema, de todos os perfis.'; ?></p>
                    </div>
                    <a href="usuarios/cadastrar_usuario.html" class="btn btn-success"><i class="bi bi-person-plus me-1"></i>Cadastrar usuário</a>
                </div>
                <?php if ($isGestor): ?>
                <div class="cartao mb-3 border-success d-none" id="card-clientes-pendentes">
                    <h3><i class="bi bi-person-plus text-success me-1"></i>Clientes aguardando aprovação</h3>
                    <div class="cartao-sub">Cadastros feitos pelos próprios clientes. Confira os dados, escolha o supervisor responsável (testemunha das vistorias) e aprove.</div>
                    <div id="lista-clientes-pendentes" class="d-flex flex-column gap-2"></div>
                </div>
                <?php endif; ?>
                <div class="cartao mb-3">
                    <div class="row g-2">
                        <div class="col-md-7"><input type="search" id="busca-usuarios-q" class="form-control" placeholder="Buscar por nome, CPF (com ou sem pontos), e-mail ou cidade..." oninput="buscarComAtraso('usuarios')"></div>
                        <div class="col-md-5">
                            <select id="busca-usuarios-perfil" class="form-select" onchange="carregarBusca('usuarios')">
                                <option value="">Todos os perfis</option>
                                <?php if ($isSupervisor): ?><option value="minha_equipe" selected>Minha equipe</option><?php endif; ?>
                                <option value="motorista">Motoristas</option>
                                <option value="cliente">Clientes</option>
                                <?php if ($isAdmin): ?>
                                <option value="supervisor">Supervisores</option>
                                <option value="admin">Administradores</option>
                                <?php endif; ?>
                                <option value="inativo">Contas desativadas</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="axion-table-wrapper">
                    <div class="table-responsive">
                        <table class="table table-hover axion-table mb-0">
                            <thead><tr><th>Nome</th><th>CPF</th><th>Perfil</th><th>CNH</th><th>Contato</th><th class="text-end">Ações</th></tr></thead>
                            <tbody id="tbody-usuarios"><tr><td colspan="6" class="text-center py-4 text-muted">Carregando...</td></tr></tbody>
                        </table>
                    </div>
                </div>
            </section>

            <?php if ($isAdmin): ?>
            <!-- ===================== APROVAÇÕES (ADMIN) ===================== -->
            <section class="secao" id="secao-aprovacoes">
                <div class="secao-topo">
                    <div><h1>Aprovações</h1><p>Modelos de checklist criados ou alterados pelos supervisores. Revise as perguntas e aprove ou rejeite.</p></div>
                </div>
                <div class="axion-table-wrapper">
                    <div class="table-responsive">
                        <table class="table table-hover axion-table mb-0">
                            <thead><tr><th>Modelo</th><th>Categoria</th><th>Perguntas</th><th>Enviado por</th><th class="text-end">Ação</th></tr></thead>
                            <tbody id="tbody-aprovacoes"><tr><td colspan="5" class="text-center py-4 text-muted">Carregando...</td></tr></tbody>
                        </table>
                    </div>
                </div>
            </section>
            <?php endif; ?>

            <!-- ===================== MODELOS DE CHECKLIST ===================== -->
            <section class="secao" id="secao-checklists">
                <div class="secao-topo">
                    <div>
                        <h1><?php echo $isSupervisor ? 'Checklists' : 'Modelos de checklist'; ?></h1>
                        <p><?php echo $isSupervisor ? 'Modelos aprovados para usar nas vistorias e os que você criou. Modelo novo ou alterado vai para o administrador aprovar.' : 'Todos os modelos. Os criados por supervisores só ficam disponíveis depois da sua aprovação.'; ?></p>
                    </div>
                    <a href="checklists/criar_modelo_checklist.html" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i><?php echo $isSupervisor ? 'Criar e enviar para aprovação' : 'Criar modelo'; ?></a>
                </div>
                <div class="cartao mb-3">
                    <div class="row g-2">
                        <div class="col-md-8"><input type="search" id="busca-checklists-q" class="form-control" placeholder="Buscar por título ou descrição..." oninput="buscarComAtraso('checklists')"></div>
                        <div class="col-md-4">
                            <select id="busca-checklists-cat" class="form-select" onchange="carregarBusca('checklists')">
                                <option value="">Todos</option>
                                <?php if ($isSupervisor): ?><option value="meus">Criados por mim</option><?php endif; ?>
                                <option value="pendente">Aguardando aprovação</option>
                                <option value="rejeitado">Rejeitados</option>
                                <option value="aprovado">Aprovados</option>
                                <option disabled>── Categoria ──</option>
                                <option value="pre_viagem">Pré-viagem</option>
                                <option value="mecanico">Mecânico</option>
                                <option value="eletrico">Elétrico</option>
                                <option value="seguranca">Segurança</option>
                                <option value="estetico">Estético</option>
                                <option value="outros">Outros</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="axion-table-wrapper">
                    <div class="table-responsive">
                        <table class="table table-hover axion-table mb-0">
                            <thead><tr><th>Modelo</th><th>Aprovação</th><th>Perguntas</th><th>Vistorias</th><th>Criado por</th><th class="text-end">Ações</th></tr></thead>
                            <tbody id="tbody-checklists"><tr><td colspan="6" class="text-center py-4 text-muted">Carregando...</td></tr></tbody>
                        </table>
                    </div>
                </div>
            </section>
            <?php endif; ?>

            <?php if ($isAdmin): ?>
            <!-- ===================== ADMINISTRAÇÃO ===================== -->
            <section class="secao" id="secao-admin">
                <div class="secao-topo"><div><h1>Administração</h1><p>Manutenção da base de dados.</p></div></div>
                <div class="row g-3">
                    <div class="col-lg-6">
                        <div class="cartao">
                            <h3 class="text-danger"><i class="bi bi-trash3 me-1"></i>Zerar banco de dados</h3>
                            <p class="small text-muted">Apaga todos os carros, usuários, checklists e vistorias. Ficam só as 4 contas de acesso
                                (admin, supervisor, motorista e cliente @axion.com, senha <code>mudar123</code>). Não dá para desfazer.</p>
                            <form action="../../database/seed.php" method="post" onsubmit="return confirm('Apagar TODOS os dados do sistema? Esta ação não pode ser desfeita.');">
                                <input type="hidden" name="acao" value="zerar">
                                <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($csrf); ?>">
                                <button type="submit" class="btn btn-outline-danger"><i class="bi bi-trash3 me-1"></i>Zerar banco agora</button>
                            </form>
                        </div>
                    </div>
                </div>
            </section>
            <?php endif; ?>
        </main>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <!-- Passa metadados seguros da sessão PHP (sem senha/dados sensíveis) para o script painel.js -->
    <script>
        window.AXION_PAINEL_CONFIG = {
            perfil: <?php echo json_encode($perfil_usuario); ?>,
            isGestor: <?php echo $isGestor ? 'true' : 'false'; ?>,
            isAdmin: <?php echo $isAdmin ? 'true' : 'false'; ?>,
            isSupervisor: <?php echo $isSupervisor ? 'true' : 'false'; ?>,
            podeVistoriar: <?php echo $podeVistoriar ? 'true' : 'false'; ?>,
            isCliente: <?php echo $isCliente ? 'true' : 'false'; ?>,
            csrf: <?php echo json_encode($csrf); ?>,
            meuId: <?php echo (int)$eu['id']; ?>,
            abaInicial: <?php echo json_encode($aba); ?>
        };
    </script>
    <script src="../js/painel.js"></script>
</body>

</html>
