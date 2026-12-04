<?php
/**
 * ============================================================================
 * backend/api/locacoes.php — Ciclo Completo de Locação de Veículos (RN09 / RN10)
 * ============================================================================
 * AÇÕES ATENDIDAS (via backend/api/roteador.php?acao=...):
 *   - locacao_veiculos       : catálogo de carros de locação livres para pedido.
 *   - minhas_locacoes        : lista pedidos/locações do cliente logado e próxima vistoria.
 *   - solicitar_locacao      : valida datas (<= 180d antecedência, <= 90d duração) e validade
 *                              da CNH (RN09); usa SELECT ... FOR UPDATE para evitar reserva dupla.
 *   - dados_vistoria_locacao : prepara a tela realizar_vistoria.html para retirada/devolução.
 *   - cancelar_locacao       : cliente cancela pedido ainda pendente (RN10).
 *   - listar_locacoes        : painel do gestor (admin/supervisor) com filtros e status.
 *   - aprovar_locacao / recusar_locacao / cancelar_locacao_gestor / registrar_devolucao :
 *                              decisões do gestor em transação com lock FOR UPDATE.
 */

// Catálogo de veículos disponíveis para o cliente escolher na aba "Alugar um veículo"
if ($acao === 'locacao_veiculos') {
    axion_exigir_perfil();
    $dados = array_map(function ($v) {
        $v['foto_url'] = axion_url_foto_veiculo((int)$v['id_veiculo'], $v['foto']);
        unset($v['foto']);
        return $v;
    }, $pdo->query(AXION_SQL_VEICULOS_DISPONIVEIS . " ORDER BY v.marca_modelo, v.ano DESC")->fetchAll());
    axion_json(['sucesso' => true, 'dados' => $dados]);
}

if ($acao === 'minhas_locacoes') {
    $eu = axion_exigir_perfil(['cliente']);
    $st = $pdo->prepare("SELECT l.id_locacao, l.data_retirada, l.data_devolucao, l.observacao, l.status, l.motivo_recusa,
                                l.devolvido_em, l.criado_em, v.id_veiculo, v.placa, v.marca_modelo, v.ano, v.cor, v.foto
                         FROM Locacoes l JOIN Veiculos v ON v.id_veiculo = l.id_veiculo
                         WHERE l.id_cliente = :me
                         ORDER BY FIELD(l.status, 'ativa', 'pendente', 'devolvida', 'recusada', 'cancelada'), l.data_retirada DESC, l.id_locacao DESC");
    $st->execute([':me' => $eu['id']]);
    $dados = array_map(function ($l) use ($pdo) {
        $l['vistorias'] = axion_vistorias_locacao($pdo, (int)$l['id_locacao']);
        $l['fase'] = axion_fase_locacao($l, $l['vistorias']);
        $l['proxima_vistoria'] = $l['status'] === 'ativa' ? axion_proxima_vistoria_locacao($pdo, $l) : null;
        $l['com_supervisor'] = $l['proxima_vistoria'] && $l['vistorias'][$l['proxima_vistoria']]
            && $l['vistorias'][$l['proxima_vistoria']]['situacao'] === 'recusada';
        foreach (['retirada', 'devolucao'] as $t) {
            if ($l['vistorias'][$t] && $l['vistorias'][$t]['situacao'] === 'recusada') $l['vistorias'][$t]['motivo_recusa'] = null;
        }
        $l['dias_para_devolver'] = $l['status'] === 'ativa' ? axion_dias_para($l['data_devolucao']) : null;
        $l['dias'] = axion_dias_para($l['data_devolucao']) - axion_dias_para($l['data_retirada']) + 1;
        if (!in_array($l['status'], ['ativa', 'devolvida'], true)) $l['placa'] = null;
        $l['foto_url'] = axion_url_foto_veiculo((int)$l['id_veiculo'], $l['foto']);
        unset($l['foto']);
        return $l;
    }, $st->fetchAll());
    $stC = $pdo->prepare("SELECT cnh, categoria_cnh, validade_cnh FROM Usuarios WHERE id_usuario = :me");
    $stC->execute([':me' => $eu['id']]);
    $disponiveis = (int)$pdo->query("SELECT COUNT(*) FROM (" . AXION_SQL_VEICULOS_DISPONIVEIS . ") x")->fetchColumn();
    axion_json(['sucesso' => true, 'dados' => $dados, 'cnh' => $stC->fetch(), 'disponiveis' => $disponiveis]);
}

// ----------------------------------------------------------------------------
// AÇÃO: solicitar_locacao — Pedido do cliente (RN09) com controle de concorrência
//   Usa transação + "FOR UPDATE" para travar a linha do veículo no MySQL e garantir
//   que dois clientes não reservem o mesmo carro no mesmo segundo.
// ----------------------------------------------------------------------------
if ($acao === 'solicitar_locacao' && $ehPost) {
    $eu = axion_exigir_perfil(['cliente']);
    axion_validar_csrf();
    $idVeiculo = (int)($_POST['id_veiculo'] ?? 0);
    $retirada  = (string)($_POST['data_retirada'] ?? '');
    $devolucao = (string)($_POST['data_devolucao'] ?? '');
    $obs       = mb_substr(trim((string)($_POST['observacao'] ?? '')), 0, 255);
    $dataOk = fn($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false && date('Y-m-d', strtotime($d)) === $d;
    $hoje = date('Y-m-d');
    $erro = null;
    if (!$dataOk($retirada) || !$dataOk($devolucao)) $erro = 'Informe as datas de retirada e de devolução.';
    elseif ($retirada < $hoje) $erro = 'A retirada não pode ser em uma data que já passou.';
    elseif ($retirada > date('Y-m-d', strtotime('+180 days'))) $erro = 'A retirada pode ser marcada para no máximo 180 dias à frente.';
    elseif ($devolucao < $retirada) $erro = 'A devolução precisa ser no mesmo dia ou depois da retirada.';
    elseif (axion_dias_para($devolucao) - axion_dias_para($retirada) + 1 > 90) $erro = 'Cada locação pode ter no máximo 90 dias.';
    if (!$erro) {
        $stC = $pdo->prepare("SELECT cnh, validade_cnh, data_nascimento FROM Usuarios WHERE id_usuario = :me");
        $stC->execute([':me' => $eu['id']]);
        $cnh = $stC->fetch();
        if (!empty($cnh['data_nascimento']) && $cnh['data_nascimento'] > date('Y-m-d', strtotime('-18 years'))) {
            $erro = 'É preciso ter 18 anos ou mais para solicitar locação de veículo.';
        } elseif (empty($cnh['cnh']) || empty($cnh['validade_cnh'])) $erro = 'Sua CNH não está cadastrada. Peça para a empresa atualizar o seu cadastro.';
        elseif ($cnh['validade_cnh'] < $devolucao) $erro = 'Sua CNH vence antes da data de devolução (' . date('d/m/Y', strtotime($cnh['validade_cnh'])) . ').';
    }
    if ($erro) axion_json(['sucesso' => false, 'erro' => $erro], 422);
    $pdo->beginTransaction();
    $st = $pdo->prepare(AXION_SQL_VEICULOS_DISPONIVEIS . " AND v.id_veiculo = :id FOR UPDATE");
    $st->execute([':id' => $idVeiculo]);
    if (!$st->fetch()) {
        $pdo->rollBack();
        axion_json(['sucesso' => false, 'erro' => 'Este veículo não está mais disponível. Escolha outro.'], 409);
    }
    $pdo->prepare("INSERT INTO Locacoes (id_veiculo, id_cliente, data_retirada, data_devolucao, observacao) VALUES (:v, :c, :r, :d, :o)")
        ->execute([':v' => $idVeiculo, ':c' => $eu['id'], ':r' => $retirada, ':d' => $devolucao, ':o' => $obs ?: null]);
    $pdo->commit();
    axion_json(['sucesso' => true, 'mensagem' => 'Pedido enviado! A empresa vai analisar e você acompanha a resposta em "Minhas locações".']);
}

if ($acao === 'dados_vistoria_locacao') {
    $eu = axion_exigir_perfil(['cliente', 'supervisor']);
    $ehCliente = $eu['perfil'] === 'cliente';
    $loc = $ehCliente ? axion_locacao_do_cliente($pdo, (int)$eu['id'], (int)($_GET['id'] ?? 0)) : axion_locacao_ativa($pdo, (int)($_GET['id'] ?? 0));
    if (!$loc) axion_json(['sucesso' => false, 'erro' => 'Locação não encontrada ou ainda não aprovada.'], 404);
    $tipo = axion_proxima_vistoria_locacao($pdo, $loc);
    $comSupervisor = $tipo && axion_vistoria_locacao_recusada($pdo, $loc, $tipo);
    $stV = $pdo->prepare("SELECT id_veiculo, placa, marca_modelo, ano, cor, km_rodado, foto FROM Veiculos WHERE id_veiculo = :v");
    $stV->execute([':v' => $loc['id_veiculo']]);
    $veic = $stV->fetch();
    $veic['foto_url'] = axion_url_foto_veiculo((int)$veic['id_veiculo'], $veic['foto']);
    unset($veic['foto']);
    $stS = $pdo->prepare("SELECT c.nome AS cliente, s.nome AS supervisor FROM Usuarios c LEFT JOIN Usuarios s ON s.id_usuario = c.id_supervisor WHERE c.id_usuario = :c");
    $stS->execute([':c' => $loc['id_cliente']]);
    $pessoas = $stS->fetch();
    $modelos = $pdo->query("SELECT c.id_checklist, c.titulo, c.categoria FROM Checklists c
                            WHERE c.ativo = 1 AND c.status_aprovacao = 'aprovado'
                              AND EXISTS (SELECT 1 FROM Checklist_Perguntas p WHERE p.id_checklist = c.id_checklist)
                            ORDER BY c.categoria = 'locacao' DESC, c.titulo")->fetchAll();
    $padrao = null;
    foreach ($modelos as $m) if ($m['categoria'] === 'locacao') { $padrao = (int)$m['id_checklist']; break; }
    if ($ehCliente && $padrao) $modelos = array_values(array_filter($modelos, fn($m) => (int)$m['id_checklist'] === $padrao));
    axion_json(['sucesso' => true, 'locacao' => $loc, 'tipo' => $tipo, 'veiculo' => $veic,
                'cliente' => $pessoas['cliente'] ?? null,
                'testemunha' => $ehCliente ? ($pessoas['supervisor'] ?? null) : $eu['nome'],
                'checklists' => $modelos, 'padrao' => $padrao, 'eu_perfil' => $eu['perfil'],
                'com_supervisor' => $ehCliente && $comSupervisor,
                'pode_hoje' => $tipo !== 'retirada' || $loc['data_retirada'] <= date('Y-m-d')]);
}

if ($acao === 'cancelar_locacao' && $ehPost) {
    $eu = axion_exigir_perfil(['cliente']);
    axion_validar_csrf();
    $st = $pdo->prepare("UPDATE Locacoes SET status = 'cancelada' WHERE id_locacao = :id AND id_cliente = :me AND status = 'pendente'");
    $st->execute([':id' => (int)($_POST['id_locacao'] ?? 0), ':me' => $eu['id']]);
    if (!$st->rowCount()) axion_json(['sucesso' => false, 'erro' => 'Só dá para cancelar um pedido que ainda aguarda aprovação.'], 409);
    axion_json(['sucesso' => true, 'mensagem' => 'Pedido cancelado.']);
}

if ($acao === 'listar_locacoes') {
    axion_exigir_perfil(['admin', 'supervisor']);
    $filtro = $_GET['filtro'] ?? '';
    $sql = "SELECT l.*, c.nome AS cliente_nome, c.email AS cliente_email, c.telefone AS cliente_telefone,
                   c.categoria_cnh, c.validade_cnh, c.foto AS cliente_foto, sp.nome AS testemunha_nome,
                   v.placa, v.marca_modelo, v.ano, v.cor, v.km_rodado, v.status AS veiculo_status, v.foto AS veiculo_foto,
                   a.nome AS avaliado_por_nome, rb.nome AS recebido_por_nome
            FROM Locacoes l
            JOIN Usuarios c ON c.id_usuario = l.id_cliente
            LEFT JOIN Usuarios sp ON sp.id_usuario = c.id_supervisor
            JOIN Veiculos v ON v.id_veiculo = l.id_veiculo
            LEFT JOIN Usuarios a ON a.id_usuario = l.avaliado_por
            LEFT JOIN Usuarios rb ON rb.id_usuario = l.recebido_por
            WHERE 1=1";
    if ($filtro === 'pendente' || $filtro === 'ativa') $sql .= " AND l.status = '$filtro'";
    elseif ($filtro === 'atrasada') $sql .= " AND l.status = 'ativa' AND l.data_devolucao < CURDATE()";
    elseif ($filtro === 'encerradas') $sql .= " AND l.status IN ('devolvida', 'recusada', 'cancelada')";
    $sql .= " ORDER BY FIELD(l.status, 'pendente', 'ativa', 'devolvida', 'recusada', 'cancelada'), l.data_devolucao ASC, l.id_locacao DESC LIMIT 250";
    $dados = array_map(function ($l) use ($pdo) {
        $l['vistorias'] = axion_vistorias_locacao($pdo, (int)$l['id_locacao']);
        $l['fase'] = axion_fase_locacao($l, $l['vistorias']);
        $l['proxima_vistoria'] = $l['status'] === 'ativa' ? axion_proxima_vistoria_locacao($pdo, $l) : null;
        $l['dias_para_devolver'] = $l['status'] === 'ativa' ? axion_dias_para($l['data_devolucao']) : null;
        $l['dias'] = axion_dias_para($l['data_devolucao']) - axion_dias_para($l['data_retirada']) + 1;
        $l['cnh_vence_antes'] = !$l['validade_cnh'] || $l['validade_cnh'] < $l['data_devolucao'];
        $l['cliente_foto_url'] = axion_url_foto((int)$l['id_cliente'], $l['cliente_foto']);
        $l['veiculo_foto_url'] = axion_url_foto_veiculo((int)$l['id_veiculo'], $l['veiculo_foto']);
        unset($l['cliente_foto'], $l['veiculo_foto']);
        return $l;
    }, $pdo->query($sql)->fetchAll());
    axion_json(['sucesso' => true, 'dados' => $dados]);
}

// ----------------------------------------------------------------------------
// AÇÕES DE DECISÃO DO GESTOR (RN08 / RN10):
//   - aprovar_locacao         : muda locação para 'ativa' e veículo para 'locado'.
//   - recusar_locacao         : encerra pedido pendente com motivo visível ao cliente.
//   - cancelar_locacao_gestor : libera o carro se o cliente não realizou a retirada.
//   - registrar_devolucao     : exige vistoria de devolução concluída; libera o carro
//                               ou envia para 'manutencao' se houve avaria (RN08).
// ----------------------------------------------------------------------------
if (in_array($acao, ['aprovar_locacao', 'recusar_locacao', 'registrar_devolucao', 'cancelar_locacao_gestor'], true) && $ehPost) {
    $eu = axion_exigir_perfil(['admin', 'supervisor']);
    axion_validar_csrf();
    $id = (int)($_POST['id_locacao'] ?? 0);
    $pdo->beginTransaction();
    $st = $pdo->prepare("SELECT l.*, v.status AS veiculo_status, v.km_rodado FROM Locacoes l JOIN Veiculos v ON v.id_veiculo = l.id_veiculo
                         WHERE l.id_locacao = :id FOR UPDATE");
    $st->execute([':id' => $id]);
    $l = $st->fetch();
    $falhar = function (string $msg, int $cod = 409) use ($pdo) { $pdo->rollBack(); axion_json(['sucesso' => false, 'erro' => $msg], $cod); };
    if (!$l) $falhar('Locação não encontrada.', 404);

    if ($acao === 'aprovar_locacao') {
        if ($l['status'] !== 'pendente') $falhar('Este pedido já foi respondido.');
        if ($l['data_devolucao'] < date('Y-m-d')) $falhar('O período pedido já passou. Recuse o pedido para o cliente pedir de novo.');
        if ($l['veiculo_status'] !== 'ativo') $falhar('O veículo não está disponível agora (em rota, manutenção ou já locado).');
        $stSup = $pdo->prepare("SELECT s.id_usuario FROM Usuarios c JOIN Usuarios s ON s.id_usuario = c.id_supervisor AND s.perfil = 'supervisor' AND s.status = 'ativo' WHERE c.id_usuario = :c");
        $stSup->execute([':c' => $l['id_cliente']]);
        if (!$stSup->fetchColumn()) $falhar('Este cliente não tem supervisor responsável. Edite o cadastro do cliente e escolha um: ele assina as vistorias de retirada e devolução.');
        $pdo->prepare("UPDATE Locacoes SET status = 'ativa', avaliado_por = :eu, avaliado_em = NOW() WHERE id_locacao = :id")
            ->execute([':eu' => $eu['id'], ':id' => $id]);
        $pdo->prepare("UPDATE Veiculos SET status = 'locado' WHERE id_veiculo = :v")->execute([':v' => $l['id_veiculo']]);
        $msg = 'Locação aprovada. O veículo agora aparece como locado na frota.';
    } elseif ($acao === 'recusar_locacao') {
        if ($l['status'] !== 'pendente') $falhar('Este pedido já foi respondido.');
        $motivo = mb_substr(trim((string)($_POST['motivo'] ?? '')), 0, 255);
        if ($motivo === '') $falhar('Escreva o motivo da recusa: o cliente vai ver essa mensagem.', 422);
        $pdo->prepare("UPDATE Locacoes SET status = 'recusada', motivo_recusa = :m, avaliado_por = :eu, avaliado_em = NOW() WHERE id_locacao = :id")
            ->execute([':m' => $motivo, ':eu' => $eu['id'], ':id' => $id]);
        $msg = 'Pedido recusado. O cliente vê o motivo em "Minhas locações".';
    } elseif ($acao === 'cancelar_locacao_gestor') {
        $vist = axion_vistorias_locacao($pdo, $id);
        if ($l['status'] !== 'ativa' || ($vist['retirada'] && $vist['retirada']['situacao'] === 'concluida')) {
            $falhar('Só dá para cancelar uma locação aprovada antes da retirada do veículo.');
        }
        $motivo = mb_substr(trim((string)($_POST['motivo'] ?? '')), 0, 255);
        if ($motivo === '') $falhar('Escreva o motivo do cancelamento: o cliente vai ver essa mensagem.', 422);
        $pdo->prepare("UPDATE Locacoes SET status = 'cancelada', motivo_recusa = :m WHERE id_locacao = :id")->execute([':m' => $motivo, ':id' => $id]);
        $pdo->prepare("UPDATE Veiculos SET status = 'ativo' WHERE id_veiculo = :v AND status = 'locado'")->execute([':v' => $l['id_veiculo']]);
        $msg = 'Locação cancelada. O veículo voltou a ficar disponível.';
    } else {
        if ($l['status'] !== 'ativa') $falhar('Só dá para registrar a devolução de uma locação em andamento.');
        $vist = axion_vistorias_locacao($pdo, $id);
        $dev = $vist['devolucao'];
        if (!$dev || $dev['situacao'] !== 'concluida') {
            $falhar('Falta a vistoria de devolução assinada pelo cliente e pelo supervisor. O cliente faz a vistoria em "Minhas locações".');
        }
        $km = (int)$dev['km_rodado'];
        $pdo->prepare("UPDATE Locacoes SET status = 'devolvida', devolvido_em = NOW(), km_devolucao = :km, recebido_por = :eu WHERE id_locacao = :id")
            ->execute([':km' => $km, ':eu' => $eu['id'], ':id' => $id]);
        $novoStatus = (int)$dev['enviado_manutencao'] === 1 ? 'manutencao' : 'ativo';
        $pdo->prepare("UPDATE Veiculos SET status = :st, km_rodado = GREATEST(km_rodado, :km) WHERE id_veiculo = :v")
            ->execute([':st' => $novoStatus, ':km' => $km, ':v' => $l['id_veiculo']]);
        $msg = $novoStatus === 'manutencao'
            ? 'Devolução registrada. Como a vistoria apontou avaria, o veículo foi para a manutenção.'
            : 'Devolução registrada. O veículo voltou a ficar disponível.';
    }
    $pdo->commit();
    axion_json(['sucesso' => true, 'mensagem' => $msg]);
}
