<?php
/**
 * ============================================================================
 * backend/acoes/cadastrar_usuario.php — Cadastro Interno de Usuário por Gestor
 * ============================================================================
 * CHAMADO POR:
 *   Formulário POST de frontend/paginas/usuarios/cadastrar_usuario.html.
 *
 * PERMISSÕES E REGRAS DE NEGÓCIO (RN01 / RN06):
 *   - Acesso restrito a 'admin' e 'supervisor'.
 *   - Valida token CSRF contra envios forjados.
 *   - Supervisor só pode cadastrar 'motorista' e 'cliente' (nunca admin/supervisor).
 *   - Motorista e cliente precisam obrigatoriamente de CNH completa e de um supervisor
 *     responsável (que atua como testemunha/vistoriador na assinatura dupla).
 *   - Salva foto opcional após o INSERT usando o ID recém-gerado (lastInsertId).
 */
require_once __DIR__ . '/../config/conexao_banco.php';
require_once __DIR__ . '/../compartilhado/autenticacao_sessao.php';
require_once __DIR__ . '/../compartilhado/gerenciador_fotos.php';

// Garante no servidor que apenas perfis de gestão executem esta ação
$eu = axion_exigir_perfil(['admin', 'supervisor']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 1. Coleta e normalização dos campos do formulário
    $nome          = trim($_POST['nome'] ?? '');
    $sobrenome     = trim($_POST['sobrenome'] ?? '');
    $nome_completo = trim($nome . ($sobrenome !== '' ? ' ' . $sobrenome : ''));
    $email         = trim($_POST['email'] ?? '');
    $cpf           = trim($_POST['cpf'] ?? '');
    $dt_nasc       = !empty($_POST['dtNascimento']) ? $_POST['dtNascimento'] : null;
    $genero        = trim($_POST['genero'] ?? '');
    $cnh           = preg_replace('/\D/', '', $_POST['cnh'] ?? '');
    $validade_cnh  = !empty($_POST['validade-cnh']) ? $_POST['validade-cnh'] : null;
    $categoria_cnh = strtoupper(trim($_POST['categoria-cnh'] ?? ''));
    if ($cnh === '') { $categoria_cnh = ''; $validade_cnh = null; }
    $cep           = trim($_POST['cep'] ?? '');
    $logradouro    = trim($_POST['logradouro'] ?? '');
    $numero        = trim($_POST['numero'] ?? '');
    $bairro        = trim($_POST['bairro'] ?? '');
    $cidade        = trim($_POST['cidade'] ?? '');
    $estado        = strtoupper(trim($_POST['estado'] ?? ''));
    $telefone      = trim($_POST['telefone'] ?? '');

    // 2. Validação matemática oficial de CPF (dígitos verificadores módulo 11)
    if (!axion_validar_cpf($cpf)) {
        echo "<script>
                alert('CPF inválido! Verifique os dígitos verificadores informados.');
                window.history.back();
              </script>";
        exit;
    }

    $cpf_digitos = preg_replace('/\D/', '', $cpf);
    $cpf_formatado = substr($cpf_digitos, 0, 3) . '.' . substr($cpf_digitos, 3, 3) . '.' . substr($cpf_digitos, 6, 3) . '-' . substr($cpf_digitos, 9, 2);

    // Senha inicial padrão ('mudar123') caso não informada, sempre salva com hash seguro
    $senha_padrao = !empty($_POST['senha']) ? trim($_POST['senha']) : 'mudar123';
    $senha_cripto = password_hash($senha_padrao, PASSWORD_DEFAULT);

    // 3. Validação de CSRF e hierarquia de perfis (RN01)
    $perfil_solicitado = strtolower(trim($_POST['perfil'] ?? 'motorista'));
    if (!in_array($perfil_solicitado, ['admin', 'supervisor', 'motorista', 'cliente'], true)) {
        $perfil_solicitado = 'motorista';
    }
    axion_validar_csrf();

    if ($eu['perfil'] !== 'admin' && in_array($perfil_solicitado, ['admin', 'supervisor'], true)) {
        echo "<script>alert('Somente o Administrador pode cadastrar Supervisores ou Admins.'); window.history.back();</script>";
        exit;
    }

    // 4. Vínculo obrigatório com supervisor responsável (para motoristas e clientes)
    $id_supervisor = null;
    $temSupervisor = in_array($perfil_solicitado, ['motorista', 'cliente'], true);
    if ($temSupervisor && !empty($_POST['id_supervisor'])) {
        $stSup = $pdo->prepare("SELECT id_usuario FROM Usuarios WHERE id_usuario = :id AND perfil = 'supervisor'");
        $stSup->execute([':id' => (int)$_POST['id_supervisor']]);
        $id_supervisor = $stSup->fetchColumn() ?: null;
    }
    // Se um supervisor estiver cadastrando sem escolher outro, ele próprio vira o responsável
    if ($temSupervisor && !$id_supervisor && $eu['perfil'] === 'supervisor') {
        $id_supervisor = $eu['id'];
    }
    if ($temSupervisor && !$id_supervisor) {
        echo "<script>alert('Escolha o supervisor responsável (motorista e cliente precisam de um).'); window.history.back();</script>";
        exit;
    }
    if (in_array($perfil_solicitado, ['motorista', 'cliente'], true) && (strlen($cnh) !== 11 || $categoria_cnh === '' || !$validade_cnh)) {
        echo "<script>alert('Motorista e cliente precisam de CNH (11 dígitos), categoria e validade.'); window.history.back();</script>";
        exit;
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo "<script>alert('E-mail inválido.'); window.history.back();</script>";
        exit;
    }

    // Validação de data de nascimento: exige data válida, maioridade (>= 18 anos) e limite razoável (<= 120 anos)
    $dataValida = fn(?string $d): bool => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && date('Y-m-d', strtotime($d)) === $d;
    if (!$dataValida($dt_nasc)) {
        echo "<script>alert('Informe uma data de nascimento válida.'); window.history.back();</script>";
        exit;
    }
    if ($dt_nasc > date('Y-m-d')) {
        echo "<script>alert('A data de nascimento não pode ser no futuro.'); window.history.back();</script>";
        exit;
    }
    if ($dt_nasc > date('Y-m-d', strtotime('-18 years'))) {
        echo "<script>alert('Não é permitido cadastrar menores de 18 anos no sistema.'); window.history.back();</script>";
        exit;
    }
    if ($dt_nasc < date('Y-m-d', strtotime('-120 years'))) {
        echo "<script>alert('Data de nascimento inválida (idade acima de 120 anos).'); window.history.back();</script>";
        exit;
    }

    // Validação de telefone (mínimo 10 dígitos com DDD)
    if (strlen(preg_replace('/\D/', '', $telefone)) < 10) {
        echo "<script>alert('Informe um telefone válido com DDD (mínimo 10 dígitos).'); window.history.back();</script>";
        exit;
    }

    // Validação de validade da CNH para motoristas e clientes (não pode estar vencida no cadastro)
    if (in_array($perfil_solicitado, ['motorista', 'cliente'], true)) {
        if (!$dataValida($validade_cnh) || $validade_cnh < date('Y-m-d')) {
            echo "<script>alert('A CNH informada está vencida ou com data inválida.'); window.history.back();</script>";
            exit;
        }
        if ($validade_cnh > date('Y-m-d', strtotime('+20 years'))) {
            echo "<script>alert('Data de validade da CNH inválida.'); window.history.back();</script>";
            exit;
        }
    }

    // 5. Inserção do registro no banco com Prepared Statement
    try {
        $sql = "INSERT INTO Usuarios (
                    nome, sobrenome, email, senha, cpf_matricula, perfil,
                    data_nascimento, genero, cnh, validade_cnh, categoria_cnh,
                    cep, logradouro, numero, bairro, cidade, estado, telefone, status, id_supervisor
                ) VALUES (
                    :nome, :sobrenome, :email, :senha, :cpf_matricula, :perfil,
                    :dt_nasc, :genero, :cnh, :val_cnh, :cat_cnh,
                    :cep, :logradouro, :numero, :bairro, :cidade, :estado, :telefone, 'ativo', :id_supervisor
                )";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':nome'          => $nome_completo,
            ':sobrenome'     => $sobrenome,
            ':email'         => $email,
            ':senha'         => $senha_cripto,
            ':cpf_matricula' => $cpf_formatado,
            ':perfil'        => $perfil_solicitado,
            ':dt_nasc'       => $dt_nasc,
            ':genero'        => $genero,
            ':cnh'           => $cnh,
            ':val_cnh'       => $validade_cnh,
            ':cat_cnh'       => $categoria_cnh ?: null,
            ':cep'           => $cep,
            ':logradouro'    => $logradouro,
            ':numero'        => $numero,
            ':bairro'        => $bairro,
            ':cidade'        => $cidade,
            ':estado'        => $estado,
            ':telefone'      => $telefone,
            ':id_supervisor' => $id_supervisor
        ]);

        // 6. Upload opcional de foto de perfil (vinculado ao novo ID gerado pelo banco)
        $novoId = (int)$pdo->lastInsertId();
        try {
            $foto = axion_receber_foto('foto', 'usuario', $novoId, 3);
            if ($foto) {
                $pdo->prepare("UPDATE Usuarios SET foto = :f WHERE id_usuario = :id")
                    ->execute([':f' => $foto, ':id' => $novoId]);
            }
        } catch (RuntimeException $e) {
            // Falha apenas na foto não cancela o cadastro já salvo no banco
        }
        axion_redirecionar("frontend/paginas/painel.php?aba=usuarios&sucesso={$perfil_solicitado}_cadastrado");

    } catch (PDOException $e) {
        // Código MySQL 1062 = violação de chave UNIQUE (CPF ou e-mail já cadastrado)
        $msg = (($e->errorInfo[1] ?? 0) == 1062) ? 'Já existe um usuário com este CPF ou e-mail.' : 'Erro ao cadastrar usuário.';
        echo "<script>alert(" . json_encode($msg) . "); window.history.back();</script>";
        exit;
    }
}

axion_redirecionar('frontend/paginas/painel.php');
