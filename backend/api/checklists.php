<?php
/**
 * ============================================================================
 * backend/api/checklists.php — Gestão e Aprovação de Modelos de Checklist
 * ============================================================================
 * AÇÕES ATENDIDAS (via backend/api/roteador.php?acao=...):
 *   - obter_checklist         : retorna o modelo + perguntas principais e subperguntas ordenadas.
 *   - salvar_edicao_checklist : atualiza perguntas/subperguntas em transação; se editado por
 *                               supervisor, volta para aprovação do admin (RN03).
 *   - excluir_checklist       : se já foi usado em vistorias, ARQUIVA (ativo = 0 — RN04);
 *                               caso contrário, remove do banco.
 *   - aprovar_checklist / rejeitar_checklist : exclusivas do 'admin' (RN03).
 */

// Retorna cabeçalho do modelo + lista de perguntas já na ordem hierárquica (pai seguido das subperguntas)
if ($acao === 'obter_checklist') {
    $euChk = axion_exigir_perfil();
    if ($euChk['perfil'] === 'cliente') {
        $stOk = $pdo->prepare("SELECT COUNT(*) FROM Checklists WHERE id_checklist = :id AND ativo = 1 AND status_aprovacao = 'aprovado'");
        $stOk->execute([':id' => (int)($_GET['id'] ?? 0)]);
        if (!(int)$stOk->fetchColumn()) axion_json(['sucesso' => false, 'erro' => 'Modelo indisponível.'], 403);
    }
    $id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT c.*, v.placa AS veiculo_placa, v.marca_modelo AS veiculo_modelo,
                                  COALESCE(u.nome, 'Sistema Axion') AS criador_nome, a.nome AS avaliador_nome,
                                  (SELECT GROUP_CONCAT(DISTINCT p.categoria ORDER BY p.ordem SEPARATOR ',') FROM Checklist_Perguntas p WHERE p.id_checklist = c.id_checklist AND p.id_pergunta_pai IS NULL AND p.categoria IS NOT NULL) AS categorias_perguntas
                           FROM Checklists c
                           LEFT JOIN Usuarios u ON u.id_usuario = c.id_criador
                           LEFT JOIN Usuarios a ON a.id_usuario = c.avaliado_por
                           LEFT JOIN Veiculos v ON v.id_veiculo = c.id_veiculo
                           WHERE c.id_checklist = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    $chk = $stmt->fetch();
    if ($chk) {
        $stmtP = $pdo->prepare("SELECT * FROM Checklist_Perguntas WHERE id_checklist = :id ORDER BY ordem ASC, id_pergunta ASC");
        $stmtP->execute([':id' => $id]);
        $todas = $stmtP->fetchAll();
        $ordenadas = [];
        foreach ($todas as $p) {
            if ($p['id_pergunta_pai'] !== null) continue;
            $ordenadas[] = $p;
            foreach ($todas as $sub) {
                if ((int)$sub['id_pergunta_pai'] === (int)$p['id_pergunta']) $ordenadas[] = $sub;
            }
        }
        $chk['perguntas'] = $ordenadas;
    }
    axion_json(['sucesso' => (bool)$chk, 'dados' => $chk]);
}

// ----------------------------------------------------------------------------
// AÇÃO: salvar_edicao_checklist — Atualiza modelo, perguntas e subperguntas
//   Executa dentro de transação PDO para manter consistência entre atualizações,
//   inserções de novas perguntas e remoção das perguntas excluídas na tela.
// ----------------------------------------------------------------------------
if ($acao === 'salvar_edicao_checklist' && $ehPost) {
    $eu = axion_exigir_perfil(['admin', 'supervisor']);
    axion_validar_csrf();
    $id = (int)($_POST['id_checklist'] ?? 0);
    if ($id > 0 && !axion_pode_gerir_checklist($pdo, $eu, $id)) {
        axion_redirecionar("frontend/paginas/checklists/editar_modelo_checklist.html?id=$id&erro=checklist_de_outro");
    }
    $titulo    = trim($_POST['titulo'] ?? '');
    $descricao = trim($_POST['descricao'] ?? '');
    $idVeiculo = !empty($_POST['id_veiculo']) ? (int)$_POST['id_veiculo'] : null;

    if ($id <= 0 || $titulo === '') {
        axion_redirecionar('frontend/paginas/checklists/editar_modelo_checklist.html?erro=checklist_nao_selecionado');
    }

    $stCatAtual = $pdo->prepare("SELECT categoria FROM Checklists WHERE id_checklist = :id");
    $stCatAtual->execute([':id' => $id]);
    $catAtual = $stCatAtual->fetchColumn() ?: 'outros';

    $catsPerg = [];
    if (!empty($_POST['perguntas']) && is_array($_POST['perguntas'])) {
        foreach ($_POST['perguntas'] as $p) {
            $cp = trim($p['categoria'] ?? '');
            if (in_array($cp, AXION_CATEGORIAS_CHECKLIST, true)) $catsPerg[] = $cp;
        }
    }
    $categoria = ($catAtual === 'locacao') ? 'locacao' : ($catsPerg[0] ?? $catAtual);

    $pdo->beginTransaction();
    $novoStatus = $eu['perfil'] === 'admin' ? 'aprovado' : 'pendente';
    $pdo->prepare("UPDATE Checklists SET id_veiculo = :id_veic, titulo = :titulo, categoria = :cat, descricao = :desc, ativo = 1,
                   status_aprovacao = :st, motivo_rejeicao = NULL,
                   avaliado_por = IF(:st2 = 'aprovado', :eu, NULL), avaliado_em = IF(:st3 = 'aprovado', NOW(), NULL)
                   WHERE id_checklist = :id")
        ->execute([':id_veic' => $idVeiculo, ':titulo' => $titulo, ':cat' => $categoria, ':desc' => $descricao, ':st' => $novoStatus, ':st2' => $novoStatus, ':st3' => $novoStatus, ':eu' => $eu['id'], ':id' => $id]);

    if (!empty($_POST['perguntas']) && is_array($_POST['perguntas'])) {
        $idsMantidos = [];
        $stmtUpd = $pdo->prepare("UPDATE Checklist_Perguntas SET categoria = :cat, ordem = :ordem, texto = :texto, tipo = :tipo, obrigatorio = :obrig, permite_foto = :foto, resposta_esperada = :esp, orientacao = :ori WHERE id_pergunta = :idp AND id_checklist = :id_chk");
        $stmtIns = $pdo->prepare("INSERT INTO Checklist_Perguntas (id_checklist, categoria, id_pergunta_pai, condicao_pai, ordem, texto, tipo, obrigatorio, permite_foto, resposta_esperada, orientacao) VALUES (:id_chk, :cat, :id_pai, :cond, :ordem, :texto, :tipo, :obrig, :foto, :esp, :ori)");
        $stmtUpdSub = $pdo->prepare("UPDATE Checklist_Perguntas SET condicao_pai = :cond, ordem = :ordem, texto = :texto, tipo = :tipo, obrigatorio = :obrig, permite_foto = :foto WHERE id_pergunta = :idp AND id_checklist = :id_chk");
        $ordem = 1;
        foreach ($_POST['perguntas'] as $p) {
            $texto = trim($p['texto'] ?? '');
            if ($texto === '') continue;
            $catP = trim($p['categoria'] ?? 'mecanico');
            if (!in_array($catP, AXION_CATEGORIAS_CHECKLIST, true)) $catP = 'outros';
            $dados = [
                ':id_chk' => $id, ':cat' => $catP, ':ordem' => $ordem++, ':texto' => $texto, ':tipo' => $p['tipo'] ?? 'sim_nao',
                ':obrig' => isset($p['obrigatorio']) ? 1 : 0, ':foto' => 0,
                ':esp' => ($p['tipo'] ?? 'sim_nao') === 'sim_nao' ? ($p['resposta_esperada'] ?? 'sim') : null, ':ori' => trim($p['orientacao'] ?? '')
            ];
            $idp = (int)($p['id_pergunta'] ?? 0);
            if ($idp > 0) {
                $stmtUpd->execute($dados + [':idp' => $idp]);
                $idsMantidos[] = $idp;
            } else {
                $stmtIns->execute($dados + [':id_pai' => null, ':cond' => null]);
                $idp = (int)$pdo->lastInsertId();
                $idsMantidos[] = $idp;
            }

            $idsSubsMantidos = [];
            if (!empty($p['subperguntas']) && is_array($p['subperguntas'])) {
                $subOrdem = 1;
                foreach ($p['subperguntas'] as $sub) {
                    $textoSub = trim($sub['texto'] ?? '');
                    if ($textoSub === '') continue;
                    $tipoSub = $sub['tipo'] ?? 'texto_foto';
                    $permiteFotoSub = (isset($sub['permite_foto']) || in_array($tipoSub, ['texto_foto', 'foto'], true)) ? 1 : 0;
                    $idSub = (int)($sub['id_pergunta'] ?? 0);
                    if ($idSub > 0) {
                        $stmtUpdSub->execute([
                            ':cond' => $sub['condicao'] ?? 'sim', ':ordem' => $subOrdem++, ':texto' => $textoSub,
                            ':tipo' => $tipoSub, ':obrig' => isset($sub['obrigatorio']) ? 1 : 0, ':foto' => $permiteFotoSub,
                            ':idp' => $idSub, ':id_chk' => $id
                        ]);
                        $idsSubsMantidos[] = $idSub;
                    } else {
                        $stmtIns->execute([
                            ':id_chk' => $id, ':cat' => null, ':id_pai' => $idp, ':cond' => $sub['condicao'] ?? 'sim',
                            ':ordem' => $subOrdem++, ':texto' => $textoSub, ':tipo' => $tipoSub,
                            ':obrig' => isset($sub['obrigatorio']) ? 1 : 0, ':foto' => $permiteFotoSub, ':esp' => null, ':ori' => null
                        ]);
                        $idsSubsMantidos[] = (int)$pdo->lastInsertId();
                    }
                }
            }
            if (isset($p['subperguntas'])) {
                $stSubsAtuais = $pdo->prepare("SELECT id_pergunta FROM Checklist_Perguntas WHERE id_checklist = :id AND id_pergunta_pai = :pai");
                $stSubsAtuais->execute([':id' => $id, ':pai' => $idp]);
                foreach ($stSubsAtuais->fetchAll(PDO::FETCH_COLUMN) as $idSubAnt) {
                    if (!in_array((int)$idSubAnt, $idsSubsMantidos, true)) {
                        $pdo->prepare("DELETE FROM Checklist_Perguntas WHERE id_pergunta = :s")->execute([':s' => $idSubAnt]);
                    }
                }
            }
        }
        $todas = $pdo->prepare("SELECT id_pergunta FROM Checklist_Perguntas WHERE id_checklist = :id AND id_pergunta_pai IS NULL");
        $todas->execute([':id' => $id]);
        foreach ($todas->fetchAll(PDO::FETCH_COLUMN) as $idp) {
            if (!in_array((int)$idp, $idsMantidos, true)) {
                $pdo->prepare("DELETE FROM Checklist_Perguntas WHERE id_pergunta = :p OR id_pergunta_pai = :p2")->execute([':p' => $idp, ':p2' => $idp]);
            }
        }
    }
    $pdo->commit();
    axion_redirecionar('frontend/paginas/painel.php?aba=checklists&sucesso=' . ($novoStatus === 'pendente' ? 'checklist_enviado_aprovacao' : 'checklist_editado'));
}

// ----------------------------------------------------------------------------
// AÇÃO: excluir_checklist — Regra RN04: arquiva se já tem vistorias; apaga se nunca foi usado
// ----------------------------------------------------------------------------
if ($acao === 'excluir_checklist' && $ehPost) {
    $eu = axion_exigir_perfil(['admin', 'supervisor']);
    axion_validar_csrf();
    $id = (int)($_POST['id_checklist'] ?? 0);
    if ($id <= 0) axion_redirecionar('frontend/paginas/checklists/excluir_modelo_checklist.html?erro=checklist_nao_selecionado');
    if (!axion_pode_gerir_checklist($pdo, $eu, $id)) {
        axion_redirecionar("frontend/paginas/checklists/excluir_modelo_checklist.html?id=$id&erro=checklist_de_outro");
    }
    $hist = $pdo->prepare("SELECT COUNT(*) FROM Checklist_Execucoes WHERE id_checklist = :id");
    $hist->execute([':id' => $id]);
    if ((int)$hist->fetchColumn() > 0) {
        $pdo->prepare("UPDATE Checklists SET ativo = 0 WHERE id_checklist = :id")->execute([':id' => $id]);
        axion_redirecionar('frontend/paginas/painel.php?aba=checklists&sucesso=checklist_arquivado');
    }
    $pdo->prepare("DELETE FROM Checklist_Perguntas WHERE id_checklist = :id")->execute([':id' => $id]);
    $pdo->prepare("DELETE FROM Checklists WHERE id_checklist = :id")->execute([':id' => $id]);
    axion_redirecionar('frontend/paginas/painel.php?aba=checklists&sucesso=checklist_excluido');
}

// ----------------------------------------------------------------------------
// AÇÕES: aprovar_checklist / rejeitar_checklist — Regra RN03 (somente Administrador)
//   A rejeição exige justificativa (>= 5 caracteres) para o supervisor poder corrigir.
// ----------------------------------------------------------------------------
if (in_array($acao, ['aprovar_checklist', 'rejeitar_checklist'], true) && $ehPost) {
    $eu = axion_exigir_perfil(['admin']);
    axion_validar_csrf();
    $id = (int)($_POST['id_checklist'] ?? 0);
    $st = $pdo->prepare("SELECT status_aprovacao FROM Checklists WHERE id_checklist = :id");
    $st->execute([':id' => $id]);
    $atual = $st->fetchColumn();
    if ($atual === false) axion_json(['sucesso' => false, 'erro' => 'Modelo não encontrado.'], 404);
    if ($atual !== 'pendente') axion_json(['sucesso' => false, 'erro' => 'Este modelo não está aguardando aprovação.'], 409);
    if ($acao === 'aprovar_checklist') {
        $pdo->prepare("UPDATE Checklists SET status_aprovacao = 'aprovado', motivo_rejeicao = NULL, avaliado_por = :eu, avaliado_em = NOW() WHERE id_checklist = :id")
            ->execute([':eu' => $eu['id'], ':id' => $id]);
        axion_json(['sucesso' => true, 'redirecionar' => axion_base_url() . "frontend/paginas/checklists/visualizar_modelo_checklist.html?id=$id&sucesso=aprovado"]);
    }
    $motivo = trim((string)($_POST['motivo'] ?? ''));
    if (mb_strlen($motivo) < 5) axion_json(['sucesso' => false, 'erro' => 'Explique o motivo da rejeição para o supervisor poder corrigir.'], 422);
    $pdo->prepare("UPDATE Checklists SET status_aprovacao = 'rejeitado', motivo_rejeicao = :m, avaliado_por = :eu, avaliado_em = NOW() WHERE id_checklist = :id")
        ->execute([':m' => mb_substr($motivo, 0, 2000), ':eu' => $eu['id'], ':id' => $id]);
    axion_json(['sucesso' => true, 'redirecionar' => axion_base_url() . "frontend/paginas/checklists/visualizar_modelo_checklist.html?id=$id&sucesso=rejeitado"]);
}
