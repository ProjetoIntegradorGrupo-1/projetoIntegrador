<?php
/**
 * ============================================================================
 * backend/acoes/autenticar_login.php — Autenticação de Usuário (Login)
 * ============================================================================
 * CHAMADO POR:
 *   Formulário POST de frontend/paginas/autenticacao/login.html.
 *
 * FLUXO:
 *   1. Recebe usuário (e-mail, CPF com/sem máscara ou atalho de teste) e senha.
 *   2. Busca o registro no banco usando Prepared Statement (evita SQL Injection).
 *   3. Confere a senha com password_verify() contra o hash salvo no banco.
 *   4. Diferencia conta ativa (abre sessão) de conta pendente (cliente aguardando aprovação - RN02).
 *   5. Regenera o ID de sessão (proteção contra Session Fixation) e redireciona ao painel.
 */
require_once __DIR__ . '/../config/conexao_banco.php';
require_once __DIR__ . '/../compartilhado/autenticacao_sessao.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 1. Leitura e normalização do identificador digitado (e-mail ou CPF)
    $user = trim($_POST['txtuser'] ?? '');
    $senha_digitada = trim($_POST['txtsenha'] ?? '');
    $cpf_limpo = preg_replace('/\D/', '', $user);
    $cpf_mascarado = (strlen($cpf_limpo) === 11)
        ? substr($cpf_limpo, 0, 3) . '.' . substr($cpf_limpo, 3, 3) . '.' . substr($cpf_limpo, 6, 3) . '-' . substr($cpf_limpo, 9, 2)
        : $user;

    // Atalhos rápidos para facilitar demonstrações com as 4 contas de teste
    $atalhos = [
        'admin'      => 'admin@axion.com',
        'supervisor' => 'supervisor@axion.com',
        'motorista'  => 'motorista@axion.com',
        'cliente'    => 'cliente@axion.com'
    ];
    $buscaEmail = $atalhos[strtolower($user)] ?? $user;

    // 2. Consulta parametrizada (Prepared Statement): impede SQL Injection mesmo em campos de login
    $sql = "SELECT id_usuario, nome, email, senha, perfil, status
            FROM Usuarios
            WHERE email = :email
               OR cpf_matricula = :user
               OR cpf_matricula = :cpf_masc
            LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':email'    => $buscaEmail,
        ':user'     => $user,
        ':cpf_masc' => $cpf_mascarado
    ]);

    $usuario = $stmt->fetch(PDO::FETCH_ASSOC);

    // 3. Verificação segura da senha com hash (bcrypt/argon2) e checagem do status da conta
    if ($usuario && ($usuario['status'] ?? 'ativo') === 'ativo' && password_verify($senha_digitada, $usuario['senha'])) {
        // Regenera o identificador da sessão para impedir reutilização/fixação de sessão
        session_regenerate_id(true);
        $_SESSION = [];
        $_SESSION['id_usuario']     = $usuario['id_usuario'];
        $_SESSION['nome_usuario']   = $usuario['nome'];
        $_SESSION['email_usuario']  = $usuario['email'];
        $_SESSION['perfil_usuario'] = $usuario['perfil'];

        axion_redirecionar('frontend/paginas/painel.php');
    } elseif ($usuario && ($usuario['status'] ?? '') === 'pendente' && password_verify($senha_digitada, $usuario['senha'])) {
        // RN02: cliente que fez autocadastro ainda aguarda aprovação de um admin/supervisor
        axion_redirecionar('frontend/paginas/autenticacao/login.html?erro=cadastro_em_analise');
    } else {
        // Mensagem genérica para não expor se o e-mail existe ou se apenas a senha errou
        axion_redirecionar('frontend/paginas/autenticacao/login.html?erro=credenciais_invalidas');
    }
}

axion_redirecionar('frontend/paginas/autenticacao/login.html');
