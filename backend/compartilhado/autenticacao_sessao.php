<?php
/**
 * ============================================================================
 * backend/compartilhado/autenticacao_sessao.php — Sessão, Perfis e Segurança
 * ============================================================================
 * QUANDO É CHAMADO:
 *   Incluído por todas as páginas protegidas, scripts de formulário e API.
 *
 * O QUE FAZ:
 *   - Inicia a sessão PHP com segurança.
 *   - Controla acesso por perfil (RN01: admin, supervisor, motorista, cliente),
 *     sempre revalidando no banco se o usuário continua ativo e qual o perfil real.
 *   - Gera e valida tokens CSRF para impedir envios forjados de formulários.
 *   - Centraliza redirecionamentos, respostas JSON e formatação de CPF.
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// Perfis oficiais reconhecidos pelo sistema (regra de negócio RN01)
const AXION_PERFIS = ['admin', 'supervisor', 'motorista', 'cliente'];

/**
 * Calcula o prefixo web da raiz do projeto (ex.: "/projetoIntegrador/" no XAMPP ou "/").
 * Isso permite que redirecionamentos e URLs de fotos funcionem em qualquer subpasta.
 */
function axion_base_url(): string {
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $base = preg_replace('#/(backend|frontend|database)/.*$|/index\.php$#', '', $script);
    return rtrim($base, '/') . '/';
}

/** Redireciona o navegador para uma rota interna do projeto e encerra o script. */
function axion_redirecionar(string $caminho): void {
    header('Location: ' . axion_base_url() . ltrim($caminho, '/'));
    exit;
}

/** Lê os dados básicos da sessão atual; retorna null se ninguém estiver logado. */
function axion_usuario_logado(): ?array {
    if (empty($_SESSION['id_usuario'])) return null;
    return [
        'id'     => (int)$_SESSION['id_usuario'],
        'nome'   => $_SESSION['nome_usuario'] ?? '',
        'email'  => $_SESSION['email_usuario'] ?? '',
        'perfil' => $_SESSION['perfil_usuario'] ?? '',
    ];
}

/** Detecta se a requisição espera JSON (chamadas fetch/API) ou redirecionamento HTML. */
function axion_quer_json(): bool {
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    return stripos($accept, 'application/json') !== false
        || (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && isset($_GET['acao']));
}

/**
 * Bloqueia a requisição quando falta login, permissão ou token válido.
 * Se veio de chamada fetch (AJAX), devolve status HTTP + JSON; se veio de formulário, redireciona.
 */
function axion_negar(int $status, string $msg, string $redirect = 'frontend/paginas/autenticacao/login.html'): void {
    if (axion_quer_json()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['sucesso' => false, 'erro' => $msg]);
        exit;
    }
    axion_redirecionar($redirect);
}

/**
 * Guarda de autorização usada no topo de cada endpoint/tela protegida.
 * 1. Verifica se há sessão ativa (senão devolve 401 / manda ao login).
 * 2. Consulta o banco em tempo real para confirmar que a conta não foi desativada
 *    nem teve o perfil alterado após o login.
 * 3. Confere se o perfil está na lista de perfis permitidos (senão devolve 403).
 */
function axion_exigir_perfil(array $perfis = AXION_PERFIS): array {
    global $pdo;
    $u = axion_usuario_logado();
    if (!$u) {
        axion_negar(401, 'Sessão expirada. Faça login novamente.', 'frontend/paginas/autenticacao/login.html');
    }
    if (isset($pdo)) {
        $st = $pdo->prepare("SELECT nome, email, perfil, status FROM Usuarios WHERE id_usuario = :id LIMIT 1");
        $st->execute([':id' => $u['id']]);
        $row = $st->fetch();
        // Se a conta foi desativada ou apagada enquanto estava logada, derruba a sessão imediatamente
        if (!$row || ($row['status'] ?? 'ativo') !== 'ativo') {
            $_SESSION = [];
            session_destroy();
            axion_negar(401, 'Usuário não encontrado ou inativo. Faça login novamente.', 'frontend/paginas/autenticacao/login.html');
        }
        // Sincroniza a sessão com os dados reais do banco
        $_SESSION['nome_usuario']   = $row['nome'];
        $_SESSION['email_usuario']  = $row['email'];
        $_SESSION['perfil_usuario'] = $row['perfil'];
        $u['nome'] = $row['nome'];
        $u['email'] = $row['email'];
        $u['perfil'] = $row['perfil'];
    }
    if (!in_array($u['perfil'], $perfis, true)) {
        axion_negar(403, 'Seu nível de acesso não permite esta operação.', 'frontend/paginas/painel.php?erro=sem_permissao');
    }
    return $u;
}

/** Atalho semântico: retorna true para perfis de gestão (admin ou supervisor). */
function axion_eh_gestor(array $u): bool {
    return in_array($u['perfil'], ['admin', 'supervisor'], true);
}

/** Gera (ou reutiliza) um token aleatório criptograficamente seguro para proteção CSRF. */
function axion_csrf_token(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

/**
 * Valida o token CSRF enviado pelo formulário POST ou cabeçalho X-CSRF-Token.
 * Usa hash_equals() para evitar ataques de tempo (timing attacks).
 */
function axion_validar_csrf(): void {
    $enviado = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($enviado) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $enviado)) {
        axion_negar(419, 'Formulário expirado. Recarregue a página e tente novamente.', 'frontend/paginas/painel.php?erro=formulario_expirado');
    }
}

/** Envia uma resposta JSON padronizada com status HTTP e encerra a execução. */
function axion_json(array $dados, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($dados);
    exit;
}

/** Aplica a máscara visual 000.000.000-00 a uma string com 11 dígitos de CPF. */
function axion_formatar_cpf(string $cpf): string {
    $d = preg_replace('/\D/', '', $cpf);
    if (strlen($d) !== 11) return $cpf;
    return substr($d, 0, 3) . '.' . substr($d, 3, 3) . '.' . substr($d, 6, 3) . '-' . substr($d, 9, 2);
}
