<?php
/**
 * ============================================================================
 * backend/api/usuarios.php — Gestão de Usuários, Perfil, Senhas e Clientes
 * ============================================================================
 * AÇÕES ATENDIDAS (via backend/api/roteador.php?acao=...):
 *   - obter_usuario / salvar_edicao_usuario / excluir_usuario : CRUD de contas (RN01/RN04).
 *   - meus_dados / salvar_foto_perfil / remover_foto_perfil   : autogestão em "Meu perfil".
 *   - foto_usuario                                            : serve a imagem autenticada.
 *   - trocar_senha / redefinir_senha                          : troca própria ou reset (RN11).
 *   - ficha_cliente / clientes_pendentes / aprovar_cliente / recusar_cliente : fluxo RN02.
 */

// Consulta os dados completos de um usuário para preencher as telas de edição e exclusão
if ($acao === 'obter_usuario') {
    axion_exigir_perfil(['admin', 'supervisor']);
    $id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT id_usuario, nome, sobrenome, email, cpf_matricula, perfil, data_nascimento, genero,
                                  cnh, validade_cnh, categoria_cnh, cep, logradouro, numero, bairro, cidade, estado, telefone, status, id_supervisor, foto
                           FROM Usuarios WHERE id_usuario = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    $user = $stmt->fetch();
    if ($user) {
        $user['foto_url'] = axion_url_foto((int)$user['id_usuario'], $user['foto']);
        unset($user['foto']);
    }
    axion_json(['sucesso' => (bool)$user, 'dados' => $user]);
}

// ----------------------------------------------------------------------------
// AÇÃO: salvar_edicao_usuario — Atualiza cadastro com checagem de hierarquia (RN01)
//   Regras aplicadas: ninguém muda o próprio perfil nem desativa a si mesmo;
//   supervisor não promove ninguém a admin/supervisor e não pode abandonar equipe ativa.
// ----------------------------------------------------------------------------
if ($acao === 'salvar_edicao_usuario' && $ehPost) {
    $eu = axion_exigir_perfil(['admin', 'supervisor']);
    axion_validar_csrf();
    $id   = (int)($_POST['id_usuario'] ?? 0);
    $alvo = $id > 0 ? axion_buscar_usuario($pdo, $id) : null;
    if (!$alvo) {
        axion_redirecionar('frontend/paginas/usuarios/editar_usuario.html?erro=usuario_nao_selecionado');
    }
    $nome          = trim($_POST['nome'] ?? '');
    $sobrenome     = trim($_POST['sobrenome'] ?? '');
    $nomeCompleto  = trim($nome . ($sobrenome !== '' && stripos($nome, $sobrenome) === false ? ' ' . $sobrenome : ''));
    $cpf           = axion_formatar_cpf(trim($_POST['cpf'] ?? ''));
    $email         = trim($_POST['email'] ?? '');
    $perfil        = strtolower(trim($_POST['perfil'] ?? $alvo['perfil']));
    $dtNasc        = !empty($_POST['dtNascimento']) ? $_POST['dtNascimento'] : null;
    $genero        = trim($_POST['genero'] ?? '');
    $cnh           = preg_replace('/\D/', '', $_POST['cnh'] ?? '');
    $valCnh        = !empty($_POST['validade-cnh']) ? $_POST['validade-cnh'] : null;
    $catCnh        = strtoupper(trim($_POST['categoria-cnh'] ?? ''));
    $cep           = trim($_POST['cep'] ?? '');
    $logradouro    = trim($_POST['logradouro'] ?? '');
    $numero        = trim($_POST['numero'] ?? '');
    $bairro        = trim($_POST['bairro'] ?? '');
    $cidade        = trim($_POST['cidade'] ?? '');
    $estado        = strtoupper(trim($_POST['estado'] ?? ''));
    $telefone      = trim($_POST['telefone'] ?? '');
    $idSupervisor  = (int)($_POST['id_supervisor'] ?? 0);
    $statusConta   = ($_POST['status'] ?? $alvo['status'] ?? 'ativo') === 'inativo' ? 'inativo' : 'ativo';

    $erro = null;
    if (in_array($perfil, ['motorista', 'cliente'], true)) {
        if (strlen($cnh) !== 11) $erro = 'cnh_obrigatoria';
        elseif ($catCnh === '') $erro = 'categoria_cnh_obrigatoria';
        elseif (!$valCnh) $erro = 'validade_cnh_obrigatoria';
    }
    if (!in_array($perfil, AXION_PERFIS, true)) $erro = 'perfil_invalido';
    if (!axion_pode_gerenciar($eu, $alvo)) $erro = 'sem_permissao';
    if ($eu['perfil'] === 'supervisor' && $alvo['id_usuario'] != $eu['id'] && in_array($perfil, ['admin', 'supervisor'], true)) $erro = 'sem_permissao';
    if ($alvo['perfil'] === 'supervisor' && $perfil !== 'supervisor') {
        $eq = $pdo->prepare("SELECT COUNT(*) FROM Usuarios WHERE id_supervisor = :id AND status = 'ativo'");
        $eq->execute([':id' => $id]);
        if ((int)$eq->fetchColumn() > 0) $erro = 'supervisor_com_equipe';
    }
    if ($alvo['id_usuario'] == $eu['id'] && $perfil !== $alvo['perfil']) $erro = 'nao_pode_mudar_proprio_perfil';
    if ($alvo['id_usuario'] == $eu['id'] && $statusConta === 'inativo') $erro = 'nao_pode_desativar_a_si_mesmo';
    if (!axion_validar_cpf($cpf)) $erro = 'cpf_invalido';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $erro = 'email_invalido';
    if ($nomeCompleto === '') $erro = 'nome_obrigatorio';

    // Validação de data de nascimento na edição (bloqueia menor de 18 anos, data futura ou > 120 anos)
    if ($dtNasc !== null) {
        $dataValida = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dtNasc) && date('Y-m-d', strtotime($dtNasc)) === $dtNasc;
        if (!$dataValida || $dtNasc > date('Y-m-d') || $dtNasc < date('Y-m-d', strtotime('-120 years'))) {
            $erro = 'data_nascimento_invalida';
        } elseif ($dtNasc > date('Y-m-d', strtotime('-18 years'))) {
            $erro = 'menor_de_idade';
        }
    }
    if ($valCnh !== null) {
        $valOk = preg_match('/^\d{4}-\d{2}-\d{2}$/', $valCnh) && date('Y-m-d', strtotime($valCnh)) === $valCnh;
        if (!$valOk || $valCnh > date('Y-m-d', strtotime('+20 years'))) {
            $erro = 'validade_cnh_obrigatoria';
        }
    }

    $supValido = null;
    $temSupervisor = in_array($perfil, ['motorista', 'cliente'], true);
    if ($temSupervisor && $idSupervisor > 0) {
        $s = axion_buscar_usuario($pdo, $idSupervisor);
        if (!$s || $s['perfil'] !== 'supervisor') $erro = 'supervisor_invalido';
        else $supValido = $idSupervisor;
    }
    if ($temSupervisor && !$supValido) {
        if ($eu['perfil'] === 'supervisor') $supValido = (int)$eu['id'];
        else $erro = $erro ?: 'supervisor_obrigatorio';
    }
    if ($erro) {
        axion_redirecionar("frontend/paginas/usuarios/editar_usuario.html?id=$id&erro=$erro");
    }

    try {
        $stmt = $pdo->prepare("
            UPDATE Usuarios SET
                nome = :nome, sobrenome = :sobrenome, email = :email, cpf_matricula = :cpf, perfil = :perfil,
                data_nascimento = :dt_nasc, genero = :genero, cnh = :cnh, validade_cnh = :val_cnh, categoria_cnh = :cat_cnh,
                cep = :cep, logradouro = :logradouro, numero = :numero, bairro = :bairro, cidade = :cidade, estado = :estado,
                telefone = :telefone, id_supervisor = :sup, status = :status_conta
            WHERE id_usuario = :id
        ");
        $stmt->execute([
            ':nome' => $nomeCompleto, ':sobrenome' => $sobrenome, ':email' => $email, ':cpf' => $cpf, ':perfil' => $perfil,
            ':dt_nasc' => $dtNasc, ':genero' => $genero, ':cnh' => $cnh, ':val_cnh' => $valCnh, ':cat_cnh' => $catCnh ?: null,
            ':cep' => $cep, ':logradouro' => $logradouro, ':numero' => $numero, ':bairro' => $bairro, ':cidade' => $cidade,
            ':estado' => $estado, ':telefone' => $telefone, ':sup' => $supValido, ':status_conta' => $statusConta, ':id' => $id
        ]);
    } catch (PDOException $e) {
        $codigo = ($e->errorInfo[1] ?? 0) == 1062 ? 'cpf_ou_email_duplicado' : 'erro_banco';
        axion_redirecionar("frontend/paginas/usuarios/editar_usuario.html?id=$id&erro=$codigo");
    }

    try {
        $stFotoAnt = $pdo->prepare("SELECT foto FROM Usuarios WHERE id_usuario = :id");
        $stFotoAnt->execute([':id' => $id]);
        $fotoAntiga = $stFotoAnt->fetchColumn() ?: null;
        $novaFoto = axion_receber_foto('foto', 'usuario', $id);
        if ($novaFoto || !empty($_POST['remover_foto'])) {
            $pdo->prepare("UPDATE Usuarios SET foto = :f WHERE id_usuario = :id")->execute([':f' => $novaFoto, ':id' => $id]);
            axion_apagar_foto('usuario', $fotoAntiga);
        }
    } catch (RuntimeException $e) {
        axion_redirecionar("frontend/paginas/usuarios/editar_usuario.html?id=$id&erro=foto_invalida");
    }

    if ($temSupervisor && $supValido && (int)$supValido !== (int)$alvo['id_supervisor']) {
        $novo = axion_buscar_usuario($pdo, $supValido);
        $pdo->prepare("UPDATE Checklist_Execucoes SET id_vistoriador = :v, nome_vistoriador = :n
                       WHERE id_motorista = :m AND id_registrado_por = :m2 AND assinado_vistoriador_em IS NULL AND recusado_em IS NULL")
            ->execute([':v' => $supValido, ':n' => $novo['nome'], ':m' => $id, ':m2' => $id]);
    }
    axion_redirecionar('frontend/paginas/painel.php?aba=usuarios&sucesso=usuario_editado');
}

// ----------------------------------------------------------------------------
// AÇÃO: excluir_usuario — Preserva histórico (RN04):
//   Se o usuário já tem vistorias ou locações, a conta é DESATIVADA (soft-delete);
//   caso contrário, o registro é removido definitivamente do banco.
// ----------------------------------------------------------------------------
if ($acao === 'excluir_usuario' && $ehPost) {
    $eu = axion_exigir_perfil(['admin', 'supervisor']);
    axion_validar_csrf();
    $id = (int)($_POST['id_usuario'] ?? 0);
    $alvo = $id > 0 ? axion_buscar_usuario($pdo, $id) : null;
    if (!$alvo) axion_redirecionar('frontend/paginas/usuarios/excluir_usuario.html?erro=usuario_nao_selecionado');
    if ($alvo['id_usuario'] == $eu['id']) axion_redirecionar("frontend/paginas/usuarios/excluir_usuario.html?id=$id&erro=nao_pode_excluir_a_si_mesmo");
    if (!axion_pode_gerenciar($eu, $alvo)) axion_redirecionar("frontend/paginas/usuarios/excluir_usuario.html?id=$id&erro=sem_permissao");
    if ($alvo['perfil'] === 'supervisor') {
        $eq = $pdo->prepare("SELECT COUNT(*) FROM Usuarios WHERE id_supervisor = :id AND status = 'ativo'");
        $eq->execute([':id' => $id]);
        if ((int)$eq->fetchColumn() > 0) axion_redirecionar("frontend/paginas/usuarios/excluir_usuario.html?id=$id&erro=supervisor_com_equipe");
    }
    $hist = $pdo->prepare("SELECT (SELECT COUNT(*) FROM Checklist_Execucoes WHERE id_motorista = :a OR id_vistoriador = :b)
                                + (SELECT COUNT(*) FROM Locacoes WHERE id_cliente = :c)");
    $hist->execute([':a' => $id, ':b' => $id, ':c' => $id]);
    if ((int)$hist->fetchColumn() > 0) {
        $pdo->prepare("UPDATE Usuarios SET status = 'inativo' WHERE id_usuario = :id")->execute([':id' => $id]);
        axion_redirecionar('frontend/paginas/painel.php?aba=usuarios&sucesso=usuario_desativado');
    }
    $pdo->prepare("UPDATE Usuarios SET id_supervisor = NULL WHERE id_supervisor = :id")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM Usuarios WHERE id_usuario = :id")->execute([':id' => $id]);
    axion_redirecionar('frontend/paginas/painel.php?aba=usuarios&sucesso=usuario_excluido');
}

if ($acao === 'meus_dados') {
    $eu = axion_exigir_perfil();
    $st = $pdo->prepare("SELECT u.nome, u.email, u.cpf_matricula, u.perfil, u.telefone, u.cnh, u.categoria_cnh, u.validade_cnh,
                                u.cidade, u.estado, u.foto, u.criado_em, s.nome AS supervisor_nome
                         FROM Usuarios u LEFT JOIN Usuarios s ON s.id_usuario = u.id_supervisor WHERE u.id_usuario = :id");
    $st->execute([':id' => $eu['id']]);
    $d = $st->fetch();
    $d['foto_url'] = axion_url_foto($eu['id'], $d['foto']);
    unset($d['foto']);
    axion_json(['sucesso' => true, 'dados' => $d]);
}

if ($acao === 'salvar_foto_perfil' && $ehPost) {
    $eu = axion_exigir_perfil();
    axion_validar_csrf();
    try {
        $nome = axion_receber_foto('foto', 'usuario', $eu['id']);
    } catch (RuntimeException $e) {
        axion_json(['sucesso' => false, 'erro' => $e->getMessage()], 422);
    }
    if (!$nome) axion_json(['sucesso' => false, 'erro' => 'Escolha uma imagem.'], 422);
    $st = $pdo->prepare("SELECT foto FROM Usuarios WHERE id_usuario = :id");
    $st->execute([':id' => $eu['id']]);
    axion_apagar_foto('usuario', $st->fetchColumn() ?: null);
    $pdo->prepare("UPDATE Usuarios SET foto = :f WHERE id_usuario = :id")->execute([':f' => $nome, ':id' => $eu['id']]);
    axion_json(['sucesso' => true, 'foto_url' => axion_url_foto($eu['id'], $nome)]);
}

if ($acao === 'remover_foto_perfil' && $ehPost) {
    $eu = axion_exigir_perfil();
    axion_validar_csrf();
    $st = $pdo->prepare("SELECT foto FROM Usuarios WHERE id_usuario = :id");
    $st->execute([':id' => $eu['id']]);
    axion_apagar_foto('usuario', $st->fetchColumn() ?: null);
    $pdo->prepare("UPDATE Usuarios SET foto = NULL WHERE id_usuario = :id")->execute([':id' => $eu['id']]);
    axion_json(['sucesso' => true]);
}

if ($acao === 'foto_usuario') {
    $eu = axion_exigir_perfil();
    $idFoto = (int)($_GET['id'] ?? 0);
    if ($eu['perfil'] === 'cliente' && $idFoto !== (int)$eu['id']) { http_response_code(403); exit; }
    $st = $pdo->prepare("SELECT foto FROM Usuarios WHERE id_usuario = :id");
    $st->execute([':id' => $idFoto]);
    axion_servir_foto('usuario', $st->fetchColumn() ?: null);
}

// ----------------------------------------------------------------------------
// AÇÕES DE SENHA (RN11):
//   - trocar_senha: o próprio usuário troca conferindo a senha atual com password_verify().
//   - redefinir_senha: gestor redefine a senha de subordinado/cliente para 'mudar123'.
// ----------------------------------------------------------------------------
if ($acao === 'trocar_senha' && $ehPost) {
    $eu = axion_exigir_perfil();
    axion_validar_csrf();
    $atual = (string)($_POST['senha_atual'] ?? '');
    $nova = (string)($_POST['senha_nova'] ?? '');
    $u = axion_buscar_usuario($pdo, $eu['id']);
    if (!password_verify($atual, $u['senha'])) axion_json(['sucesso' => false, 'erro' => 'A senha atual está incorreta.'], 422);
    if (mb_strlen($nova) < 6) axion_json(['sucesso' => false, 'erro' => 'A nova senha precisa ter pelo menos 6 caracteres.'], 422);
    if ($nova === $atual) axion_json(['sucesso' => false, 'erro' => 'A nova senha precisa ser diferente da atual.'], 422);
    $pdo->prepare("UPDATE Usuarios SET senha = :s WHERE id_usuario = :id")->execute([':s' => password_hash($nova, PASSWORD_DEFAULT), ':id' => $eu['id']]);
    axion_json(['sucesso' => true]);
}

if ($acao === 'redefinir_senha' && $ehPost) {
    $eu = axion_exigir_perfil(['admin', 'supervisor']);
    axion_validar_csrf();
    $alvo = axion_buscar_usuario($pdo, (int)($_POST['id_usuario'] ?? 0));
    if (!$alvo) axion_json(['sucesso' => false, 'erro' => 'Usuário não encontrado.'], 404);
    if ((int)$alvo['id_usuario'] === (int)$eu['id']) axion_json(['sucesso' => false, 'erro' => 'Para a sua própria senha use "Meu perfil".'], 422);
    if (!axion_pode_gerenciar($eu, $alvo)) axion_json(['sucesso' => false, 'erro' => 'Você não pode redefinir a senha deste usuário.'], 403);
    $pdo->prepare("UPDATE Usuarios SET senha = :s WHERE id_usuario = :id")
        ->execute([':s' => password_hash('mudar123', PASSWORD_DEFAULT), ':id' => $alvo['id_usuario']]);
    axion_json(['sucesso' => true, 'mensagem' => 'Senha redefinida para mudar123. Peça para a pessoa trocar em "Meu perfil".']);
}

// ----------------------------------------------------------------------------
// AÇÕES DE CLIENTES (RN02):
//   - ficha_cliente: cadastro + histórico de locações/avarias do cliente.
//   - clientes_pendentes / aprovar_cliente / recusar_cliente: fila de aprovação do autocadastro.
// ----------------------------------------------------------------------------
if ($acao === 'ficha_cliente') {
    axion_exigir_perfil(['admin', 'supervisor']);
    $c = axion_ficha_cliente($pdo, (int)($_GET['id'] ?? 0));
    if (!$c) axion_json(['sucesso' => false, 'erro' => 'Cliente não encontrado.'], 404);
    axion_json(['sucesso' => true, 'dados' => $c]);
}

if ($acao === 'clientes_pendentes') {
    axion_exigir_perfil(['admin', 'supervisor']);
    $dados = array_map(function ($c) {
        $c['cpf_formatado'] = axion_formatar_cpf($c['cpf_matricula']);
        return $c;
    }, $pdo->query("SELECT id_usuario, nome, email, cpf_matricula, telefone, cidade, estado, categoria_cnh, validade_cnh, criado_em
                    FROM Usuarios WHERE perfil = 'cliente' AND status = 'pendente' ORDER BY id_usuario")->fetchAll());
    axion_json(['sucesso' => true, 'dados' => $dados]);
}

if (in_array($acao, ['aprovar_cliente', 'recusar_cliente'], true) && $ehPost) {
    $eu = axion_exigir_perfil(['admin', 'supervisor']);
    axion_validar_csrf();
    $id = (int)($_POST['id_usuario'] ?? 0);
    $st = $pdo->prepare("SELECT id_usuario, nome FROM Usuarios WHERE id_usuario = :id AND perfil = 'cliente' AND status = 'pendente'");
    $st->execute([':id' => $id]);
    $cli = $st->fetch();
    if (!$cli) axion_json(['sucesso' => false, 'erro' => 'Este cadastro já foi analisado.'], 409);
    if ($acao === 'recusar_cliente') {
        $pdo->prepare("DELETE FROM Usuarios WHERE id_usuario = :id AND status = 'pendente'")->execute([':id' => $id]);
        axion_json(['sucesso' => true, 'mensagem' => "Cadastro de {$cli['nome']} recusado e removido."]);
    }
    $idSup = (int)($_POST['id_supervisor'] ?? 0);
    if (!$idSup && $eu['perfil'] === 'supervisor') $idSup = $eu['id'];
    $stS = $pdo->prepare("SELECT id_usuario FROM Usuarios WHERE id_usuario = :id AND perfil = 'supervisor' AND status = 'ativo'");
    $stS->execute([':id' => $idSup]);
    if (!$stS->fetchColumn()) axion_json(['sucesso' => false, 'erro' => 'Escolha o supervisor responsável: ele assina como testemunha as vistorias do cliente.'], 422);
    $pdo->prepare("UPDATE Usuarios SET status = 'ativo', id_supervisor = :s WHERE id_usuario = :id")->execute([':s' => $idSup, ':id' => $id]);
    axion_json(['sucesso' => true, 'mensagem' => "Cadastro de {$cli['nome']} aprovado. O cliente já pode entrar e alugar."]);
}
