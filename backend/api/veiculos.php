<?php
/**
 * ============================================================================
 * backend/api/veiculos.php — Gestão de Frota e Veículos de Locação
 * ============================================================================
 * AÇÕES ATENDIDAS (via backend/api/roteador.php?acao=...):
 *   - obter_veiculo         : carrega ficha de um veículo para edição/exclusão.
 *   - salvar_edicao_veiculo : atualiza dados + foto, bloqueando troca de finalidade
 *                             enquanto houver locação aberta e validando ano/duplicidade.
 *   - excluir_veiculo       : bloqueia exclusão se o veículo já tem histórico (RN04).
 *   - salvar_foto_veiculo / foto_veiculo : upload e entrega autenticada da foto.
 */

// Consulta dados completos de um veículo específico (acessível aos perfis internos)
if ($acao === 'obter_veiculo') {
    axion_exigir_perfil(AXION_PERFIS_INTERNOS);
    $id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM Veiculos WHERE id_veiculo = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    $veic = $stmt->fetch();
    if ($veic) {
        $veic['foto_url'] = axion_url_foto_veiculo((int)$veic['id_veiculo'], $veic['foto']);
        unset($veic['foto']);
    }
    axion_json(['sucesso' => (bool)$veic, 'dados' => $veic]);
}

// ----------------------------------------------------------------------------
// AÇÃO: salvar_edicao_veiculo — Edita dados do veículo com travas de consistência
// ----------------------------------------------------------------------------
if ($acao === 'salvar_edicao_veiculo' && $ehPost) {
    axion_exigir_perfil(['admin', 'supervisor']);
    axion_validar_csrf();
    $id = (int)($_POST['id_veiculo'] ?? 0);
    if ($id <= 0) axion_redirecionar('frontend/paginas/veiculos/editar_veiculo.html?erro=veiculo_nao_selecionado');

    $marca       = trim($_POST['marca'] ?? '');
    $modelo      = trim($_POST['modelo'] ?? '');
    $marcaModelo = trim("$marca $modelo");
    $ano         = (int)($_POST['ano'] ?? date('Y'));
    $anoAtual    = (int)date('Y');
    if ($ano > $anoAtual) axion_redirecionar("frontend/paginas/veiculos/editar_veiculo.html?id=$id&erro=ano_futuro_invalido");
    if ($ano < 1980) axion_redirecionar("frontend/paginas/veiculos/editar_veiculo.html?id=$id&erro=ano_invalido");

    $placa      = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $_POST['placa'] ?? ''));
    $cor        = trim($_POST['cor'] ?? '');
    $kmBruto    = trim((string)($_POST['kmrodado'] ?? ''));
    $renavam    = preg_replace('/\D/', '', $_POST['renavam'] ?? '');
    $chassi     = strtoupper(trim($_POST['chassi'] ?? ''));

    // Bloqueia quilometragem negativa/inválida e documentos fora do padrão
    if ($kmBruto === '' || !is_numeric($kmBruto) || (int)$kmBruto < 0 || (int)$kmBruto > 9999999) {
        axion_redirecionar("frontend/paginas/veiculos/editar_veiculo.html?id=$id&erro=km_negativo");
    }
    $km = (int)$kmBruto;
    if (!preg_match('/^[A-Z]{3}[0-9][A-Z0-9][0-9]{2}$/', $placa)) {
        axion_redirecionar("frontend/paginas/veiculos/editar_veiculo.html?id=$id&erro=placa_invalida");
    }
    if ($renavam !== '' && strlen($renavam) !== 11) {
        axion_redirecionar("frontend/paginas/veiculos/editar_veiculo.html?id=$id&erro=renavam_invalido");
    }
    if ($chassi !== '' && !preg_match('/^[A-HJ-NPR-Z0-9]{17}$/', $chassi)) {
        axion_redirecionar("frontend/paginas/veiculos/editar_veiculo.html?id=$id&erro=chassi_invalido");
    }
    $status     = trim($_POST['status'] ?? 'ativo');
    if (!in_array($status, AXION_STATUS_VEICULO, true)) $status = 'ativo';
    $finalidade = ($_POST['finalidade'] ?? '') === 'locacao' ? 'locacao' : 'frota';

    // Carro com pedido ou locação em aberto continua sendo de locação
    $stAberta = $pdo->prepare("SELECT COUNT(*) FROM Locacoes WHERE id_veiculo = :id AND status IN ('pendente', 'ativa')");
    $stAberta->execute([':id' => $id]);
    if ($finalidade === 'frota' && (int)$stAberta->fetchColumn() > 0) {
        axion_redirecionar("frontend/paginas/veiculos/editar_veiculo.html?id=$id&erro=veiculo_com_locacao_aberta");
    }

    // "Locado" acompanha a locação: enquanto houver uma em andamento o carro continua locado
    $stLoc = $pdo->prepare("SELECT COUNT(*) FROM Locacoes WHERE id_veiculo = :id AND status = 'ativa'");
    $stLoc->execute([':id' => $id]);
    if ((int)$stLoc->fetchColumn() > 0) $status = 'locado';
    elseif ($status === 'locado') $status = 'ativo';

    $dup = $pdo->prepare("SELECT COUNT(*) FROM Veiculos WHERE id_veiculo <> :id AND (placa = :placa OR (:ren <> '' AND renavam = :ren2) OR (:ch <> '' AND chassi = :ch2))");
    $dup->execute([':id' => $id, ':placa' => $placa, ':ren' => $renavam, ':ren2' => $renavam, ':ch' => $chassi, ':ch2' => $chassi]);
    if ((int)$dup->fetchColumn() > 0) {
        axion_redirecionar("frontend/paginas/veiculos/editar_veiculo.html?id=$id&erro=placa_renavam_ou_chassi_duplicado");
    }

    $stmt = $pdo->prepare("
        UPDATE Veiculos SET
            placa = :placa, marca = :marca, modelo = :modelo, marca_modelo = :marca_modelo,
            ano = :ano, cor = :cor, km_rodado = :km, renavam = :renavam, chassi = :chassi, status = :status, finalidade = :fin
        WHERE id_veiculo = :id
    ");
    $stmt->execute([
        ':placa' => $placa, ':marca' => $marca, ':modelo' => $modelo, ':marca_modelo' => $marcaModelo, ':ano' => $ano,
        ':cor' => $cor, ':km' => $km, ':renavam' => $renavam, ':chassi' => $chassi, ':status' => $status, ':fin' => $finalidade, ':id' => $id
    ]);
    try {
        $stFotoAnt = $pdo->prepare("SELECT foto FROM Veiculos WHERE id_veiculo = :id");
        $stFotoAnt->execute([':id' => $id]);
        $fotoAntiga = $stFotoAnt->fetchColumn() ?: null;
        $novaFoto = axion_receber_foto('foto', 'veiculo', $id, 5);
        if ($novaFoto || !empty($_POST['remover_foto'])) {
            $pdo->prepare("UPDATE Veiculos SET foto = :f WHERE id_veiculo = :id")->execute([':f' => $novaFoto, ':id' => $id]);
            axion_apagar_foto('veiculo', $fotoAntiga);
        }
    } catch (RuntimeException $e) {
        axion_redirecionar("frontend/paginas/veiculos/editar_veiculo.html?id=$id&erro=foto_invalida");
    }
    axion_redirecionar('frontend/paginas/painel.php?aba=veiculos&sucesso=veiculo_editado');
}

// ----------------------------------------------------------------------------
// AÇÃO: excluir_veiculo — Regra RN04 (Preservação do histórico)
//   Se o veículo já participou de vistorias ou locações, a exclusão é bloqueada.
// ----------------------------------------------------------------------------
if ($acao === 'excluir_veiculo' && $ehPost) {
    axion_exigir_perfil(['admin', 'supervisor']);
    axion_validar_csrf();
    $id = (int)($_POST['id_veiculo'] ?? 0);
    if ($id <= 0) axion_redirecionar('frontend/paginas/veiculos/excluir_veiculo.html?erro=veiculo_nao_selecionado');
    $hist = $pdo->prepare("SELECT (SELECT COUNT(*) FROM Checklist_Execucoes WHERE id_veiculo = :id)
                                + (SELECT COUNT(*) FROM Locacoes WHERE id_veiculo = :id2)");
    $hist->execute([':id' => $id, ':id2' => $id]);
    if ((int)$hist->fetchColumn() > 0) {
        axion_redirecionar("frontend/paginas/veiculos/excluir_veiculo.html?id=$id&erro=veiculo_com_historico");
    }
    $stFotoAnt = $pdo->prepare("SELECT foto FROM Veiculos WHERE id_veiculo = :id");
    $stFotoAnt->execute([':id' => $id]);
    axion_apagar_foto('veiculo', $stFotoAnt->fetchColumn() ?: null);
    $pdo->prepare("DELETE FROM Veiculos WHERE id_veiculo = :id")->execute([':id' => $id]);
    axion_redirecionar('frontend/paginas/painel.php?aba=veiculos&sucesso=veiculo_excluido');
}

if ($acao === 'salvar_foto_veiculo' && $ehPost) {
    axion_exigir_perfil(['admin', 'supervisor']);
    axion_validar_csrf();
    $id = (int)($_POST['id_veiculo'] ?? 0);
    $st = $pdo->prepare("SELECT foto FROM Veiculos WHERE id_veiculo = :id");
    $st->execute([':id' => $id]);
    $antiga = $st->fetchColumn();
    if ($antiga === false) axion_json(['sucesso' => false, 'erro' => 'Veículo não encontrado.'], 404);
    try {
        $nome = axion_receber_foto('foto', 'veiculo', $id, 5);
    } catch (RuntimeException $e) {
        axion_json(['sucesso' => false, 'erro' => $e->getMessage()], 422);
    }
    if (!$nome) axion_json(['sucesso' => false, 'erro' => 'Escolha uma imagem.'], 422);
    axion_apagar_foto('veiculo', $antiga ?: null);
    $pdo->prepare("UPDATE Veiculos SET foto = :f WHERE id_veiculo = :id")->execute([':f' => $nome, ':id' => $id]);
    axion_json(['sucesso' => true, 'foto_url' => axion_url_foto_veiculo($id, $nome)]);
}

if ($acao === 'foto_veiculo') {
    axion_exigir_perfil();
    $st = $pdo->prepare("SELECT foto FROM Veiculos WHERE id_veiculo = :id");
    $st->execute([':id' => (int)($_GET['id'] ?? 0)]);
    axion_servir_foto('veiculo', $st->fetchColumn() ?: null);
}
