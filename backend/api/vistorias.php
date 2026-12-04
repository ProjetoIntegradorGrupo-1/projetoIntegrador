<?php
/**
 * ============================================================================
 * backend/api/vistorias.php — Ciclo Completo de Execução de Vistorias
 * ============================================================================
 * AÇÕES ATENDIDAS (via backend/api/roteador.php?acao=...):
 *   - registrar_vistoria      : valida veículo/KM/CNH/respostas, apura conformidade (RN05)
 *                               e grava execução + respostas + fotos de subperguntas em transação.
 *   - salvar_nao_conformidade : registra descrição detalhada e foto da avaria antes da assinatura.
 *   - assinar_vistoria        : assinatura digital dupla (motorista/cliente + supervisor — RN06)
 *                               com opção de enviar veículo avariado à manutenção (RN08).
 *   - recusar_vistoria        : permite à segunda parte recusar com justificativa (RN06).
 *   - obter_vistoria          : monta o relatório completo para visualização/impressão PDF.
 *   - foto_vistoria / foto_resposta : entrega autenticada das evidências fotográficas.
 */

// ----------------------------------------------------------------------------
// AÇÃO: registrar_vistoria — Salva nova vistoria ou corrige vistoria ainda sem assinaturas
//   Etapas: 1) Permissões/locação  2) Valida modelo/veículo/hodômetro/CNH
//           3) Avalia respostas contra resposta_esperada (RN05)  4) Persiste em transação
// ----------------------------------------------------------------------------
if ($acao === 'registrar_vistoria' && $ehPost) {
    $eu = axion_exigir_perfil(['supervisor', 'motorista', 'cliente']);
    axion_validar_csrf();
    $idLocacaoPost = (int)($_POST['id_locacao'] ?? 0);
    $idEditar = (int)($_POST['id_execucao_editar'] ?? 0);
    $voltar = function (string $erro) use ($idLocacaoPost, $idEditar) {
        $extra = $idEditar ? "&editar=$idEditar" : ($idLocacaoPost ? "&locacao=$idLocacaoPost" : '');
        axion_redirecionar("frontend/paginas/vistorias/realizar_vistoria.html?erro=$erro$extra");
    };

    $edicao = null;
    if ($idEditar) {
        $edicao = axion_carregar_vistoria($pdo, $eu, $idEditar);
        if (!$edicao || !axion_vistoria_corrigivel($edicao, $eu)) {
            axion_redirecionar("frontend/paginas/vistorias/visualizar_vistoria.html?id=$idEditar&erro=vistoria_nao_editavel");
        }
        $_POST['id_veiculo'] = $edicao['id_veiculo'];
    }

    $locacaoVist = null;
    $tipoLocacao = null;
    if ($edicao) {
        if ($edicao['id_locacao']) {
            $locacaoVist = axion_locacao_ativa($pdo, (int)$edicao['id_locacao']);
            $tipoLocacao = $edicao['tipo_locacao'];
        }
    } elseif ($eu['perfil'] === 'cliente' || ($eu['perfil'] === 'supervisor' && $idLocacaoPost)) {
        $locacaoVist = $eu['perfil'] === 'cliente'
            ? axion_locacao_do_cliente($pdo, (int)$eu['id'], $idLocacaoPost)
            : axion_locacao_ativa($pdo, $idLocacaoPost);
        if (!$locacaoVist) $voltar('locacao_invalida');
        $tipoLocacao = axion_proxima_vistoria_locacao($pdo, $locacaoVist);
        if (!$tipoLocacao) $voltar('vistoria_locacao_em_andamento');
        if ($eu['perfil'] === 'cliente' && axion_vistoria_locacao_recusada($pdo, $locacaoVist, $tipoLocacao)) $voltar('vistoria_com_supervisor');
        if ($tipoLocacao === 'retirada' && $locacaoVist['data_retirada'] > date('Y-m-d')) $voltar('retirada_antes_da_data');
        $_POST['id_veiculo'] = $locacaoVist['id_veiculo'];
    }

    $idChecklist = (int)($_POST['id_checklist'] ?? 0);
    $chk = $pdo->prepare("SELECT c.ativo, c.status_aprovacao, (SELECT COUNT(*) FROM Checklist_Perguntas p WHERE p.id_checklist = c.id_checklist) AS qtd FROM Checklists c WHERE c.id_checklist = :id");
    $chk->execute([':id' => $idChecklist]);
    $modelo = $chk->fetch();
    if (!$modelo || (int)$modelo['ativo'] !== 1) $voltar('checklist_invalido');
    if ($modelo['status_aprovacao'] !== 'aprovado') $voltar('checklist_nao_aprovado');
    if ((int)$modelo['qtd'] === 0) $voltar('checklist_sem_perguntas');

    $idVeiculo = (int)($_POST['id_veiculo'] ?? 0);
    $stV = $pdo->prepare("SELECT id_veiculo, placa, km_rodado, finalidade FROM Veiculos WHERE id_veiculo = :id");
    $stV->execute([':id' => $idVeiculo]);
    $veiculo = $stV->fetch();
    if (!$veiculo) $voltar('veiculo_invalido');
    if ($eu['perfil'] === 'motorista' && $veiculo['finalidade'] === 'locacao') $voltar('veiculo_de_locacao');

    $kmBruto = trim((string)($_POST['kmrodado'] ?? ''));
    if ($kmBruto === '' || !is_numeric($kmBruto) || (int)$kmBruto < 0 || (int)$kmBruto > 9999999) $voltar('km_invalido');
    $km = (int)$kmBruto;
    $kmBase = (int)$veiculo['km_rodado'];
    $kmVeioDaVistoria = $edicao && (int)$veiculo['km_rodado'] === (int)$edicao['km_rodado'];
    if ($kmVeioDaVistoria) {
        $stK = $pdo->prepare("SELECT COALESCE(MAX(km_rodado), 0) FROM Checklist_Execucoes WHERE id_veiculo = :v AND id_execucao <> :id");
        $stK->execute([':v' => $idVeiculo, ':id' => $edicao['id_execucao']]);
        $kmBase = (int)$stK->fetchColumn();
    }
    if ($km < $kmBase) $voltar('km_menor_que_atual');

    if ($edicao) {
        $motorista = axion_buscar_usuario($pdo, (int)$edicao['id_motorista']);
    } elseif (in_array($eu['perfil'], ['motorista', 'cliente'], true)) {
        $motorista = axion_buscar_usuario($pdo, $eu['id']);
    } elseif ($locacaoVist) {
        $motorista = axion_buscar_usuario($pdo, (int)$locacaoVist['id_cliente']);
    } else {
        $motorista = axion_buscar_usuario($pdo, (int)($_POST['id_motorista'] ?? 0));
        if (!$motorista || $motorista['perfil'] !== 'motorista') $voltar('motorista_invalido');
    }
    if (!$motorista) $voltar('motorista_invalido');

    if ($edicao) {
        $vistoriador = axion_buscar_usuario($pdo, (int)$edicao['id_vistoriador']);
    } elseif (axion_eh_gestor($eu)) {
        $vistoriador = axion_buscar_usuario($pdo, $eu['id']);
    } elseif (!empty($motorista['id_supervisor'])) {
        $vistoriador = axion_buscar_usuario($pdo, (int)$motorista['id_supervisor']);
    } else {
        $vistoriador = axion_buscar_usuario($pdo, (int)($_POST['id_vistoriador'] ?? 0));
    }
    if (!$vistoriador || $vistoriador['perfil'] !== 'supervisor' || $vistoriador['status'] !== 'ativo') $voltar('vistoriador_invalido');
    if ($motorista['status'] !== 'ativo') $voltar('motorista_invalido');
    if (!empty($motorista['validade_cnh']) && $motorista['validade_cnh'] < date('Y-m-d')) $voltar('cnh_vencida');
    if ($vistoriador['id_usuario'] == $motorista['id_usuario']) $voltar('motorista_e_vistoriador_iguais');
    if ($eu['perfil'] === 'cliente' && $motorista['perfil'] !== 'cliente') $voltar('locacao_invalida');

    $stP = $pdo->prepare("SELECT * FROM Checklist_Perguntas WHERE id_checklist = :id ORDER BY ordem, id_pergunta");
    $stP->execute([':id' => $idChecklist]);
    $perguntas = $stP->fetchAll();
    $respostasPost = is_array($_POST['respostas'] ?? null) ? $_POST['respostas'] : [];
    $respostasPrincipais = [];
    foreach ($perguntas as $p) {
        if ($p['id_pergunta_pai'] === null) {
            $respostasPrincipais[$p['id_pergunta']] = strtolower(trim((string)($respostasPost[$p['id_pergunta']] ?? '')));
        }
    }
    $linhas = [];
    $naoConforme = false;
    $primeiraFotoSub = null;
    $textosSubperguntas = [];
    $fotosUpload = $_FILES['fotos_respostas'] ?? null;
    $dirVist = AXION_RAIZ . '/uploads/vistorias';

    foreach ($perguntas as $p) {
        $idp = (int)$p['id_pergunta'];
        $resp = trim((string)($respostasPost[$idp] ?? ''));
        if ($p['id_pergunta_pai'] !== null) {
            $respPai = $respostasPrincipais[$p['id_pergunta_pai']] ?? '';
            if ($respPai !== strtolower((string)$p['condicao_pai'])) continue;
        }

        $nomeFotoResp = null;
        if ($fotosUpload && isset($fotosUpload['error'][$idp]) && $fotosUpload['error'][$idp] === UPLOAD_ERR_OK) {
            $tmpName = $fotosUpload['tmp_name'][$idp];
            $sizeArq = (int)($fotosUpload['size'][$idp] ?? 0);
            if ($sizeArq > 8 * 1024 * 1024) $voltar('arquivo_muito_grande');
            $infoImg = @getimagesize($tmpName);
            $extImg = $infoImg ? (['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$infoImg['mime']] ?? null) : null;
            if (!$extImg) $voltar('arquivo_nao_e_imagem');
            if (!is_dir($dirVist)) mkdir($dirVist, 0775, true);
            $nomeFotoResp = 'resp_' . $idp . '_' . bin2hex(random_bytes(8)) . '.' . $extImg;
            if (move_uploaded_file($tmpName, "$dirVist/$nomeFotoResp")) {
                if (!$primeiraFotoSub) $primeiraFotoSub = $nomeFotoResp;
            } else {
                $nomeFotoResp = null;
            }
        }

        if ($p['tipo'] === 'foto') {
            if (!$nomeFotoResp && (int)$p['obrigatorio'] === 1) $voltar('resposta_obrigatoria');
            if ($resp === '') $resp = $nomeFotoResp ? 'Foto anexada' : '';
        } else {
            if ($resp === '' && (int)$p['obrigatorio'] === 1) $voltar('resposta_obrigatoria');
        }

        if ($p['id_pergunta_pai'] !== null && $resp !== '') {
            $textosSubperguntas[] = $p['texto'] . ' ' . $resp;
        }

        $conforme = null;
        if ($p['tipo'] === 'sim_nao' && $p['resposta_esperada'] && $resp !== '') {
            $conforme = (strtolower($resp) === strtolower($p['resposta_esperada'])) ? 1 : 0;
            if ($conforme === 0) $naoConforme = true;
        }
        $linhas[] = [$idp, $p['id_pergunta_pai'], $p['texto'], mb_substr($resp, 0, 255), $nomeFotoResp, $p['tipo'] === 'sim_nao' ? $p['resposta_esperada'] : null, $conforme];
    }

    if (($_POST['status_conformidade'] ?? '') === 'nao_conforme') $naoConforme = true;
    $status = $naoConforme ? 'nao_conforme' : 'conforme';
    $resumoSub = !empty($textosSubperguntas) ? mb_substr(implode("\n", $textosSubperguntas), 0, 5000) : null;

    $pdo->beginTransaction();
    if ($edicao) {
        $limparAvaria = $status === 'conforme';
        $pdo->prepare("UPDATE Checklist_Execucoes SET id_checklist = :chk, km_rodado = :km, status_conformidade = :st, observacoes = :obs"
                      . ($limparAvaria ? ", detalhes_nao_conformidade = NULL, foto_evidencia = NULL" : '') . " WHERE id_execucao = :id")
            ->execute([':chk' => $idChecklist, ':km' => $km, ':st' => $status, ':obs' => mb_substr(trim($_POST['observacoes'] ?? ''), 0, 2000), ':id' => $idEditar]);
        if ($limparAvaria && $edicao['foto_evidencia']) @unlink("$dirVist/" . basename($edicao['foto_evidencia']));
        if (!$limparAvaria) {
            if ($primeiraFotoSub && empty($edicao['foto_evidencia'])) {
                $pdo->prepare("UPDATE Checklist_Execucoes SET foto_evidencia = :f WHERE id_execucao = :id")->execute([':f' => $primeiraFotoSub, ':id' => $idEditar]);
            }
            if ($resumoSub && empty($edicao['detalhes_nao_conformidade'])) {
                $pdo->prepare("UPDATE Checklist_Execucoes SET detalhes_nao_conformidade = :d WHERE id_execucao = :id")->execute([':d' => $resumoSub, ':id' => $idEditar]);
            }
        }
        $pdo->prepare("DELETE FROM Checklist_Respostas WHERE id_execucao = :id")->execute([':id' => $idEditar]);
        $stR = $pdo->prepare("INSERT INTO Checklist_Respostas (id_execucao, id_pergunta, id_pergunta_pai, pergunta_texto, resposta, foto_resposta, resposta_esperada, conforme) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($linhas as $l) $stR->execute(array_merge([$idEditar], $l));
        $novoKm = $kmVeioDaVistoria ? max($kmBase, $km) : max((int)$veiculo['km_rodado'], $km);
        $pdo->prepare("UPDATE Veiculos SET km_rodado = :km WHERE id_veiculo = :id")->execute([':km' => $novoKm, ':id' => $veiculo['id_veiculo']]);
        $pdo->commit();
        $destino = $status === 'nao_conforme'
            ? "frontend/paginas/vistorias/registrar_nao_conformidade.html?id=$idEditar&corrigida=1"
            : "frontend/paginas/vistorias/assinar_vistoria.html?id=$idEditar&corrigida=1";
        axion_redirecionar($destino);
    }

    $pdo->prepare("
        INSERT INTO Checklist_Execucoes (
            id_checklist, id_veiculo, placa_veiculo, id_motorista, nome_motorista, id_vistoriador, nome_vistoriador,
            id_registrado_por, data_vistoria, hora_vistoria, km_rodado, status_conformidade, observacoes,
            detalhes_nao_conformidade, foto_evidencia, id_locacao, tipo_locacao
        ) VALUES (:chk, :veic, :placa, :id_mot, :mot, :id_vist, :vist, :reg, CURDATE(), CURTIME(), :km, :st, :obs, :det, :foto, :loc, :tloc)
    ")->execute([
        ':chk' => $idChecklist, ':veic' => $veiculo['id_veiculo'], ':placa' => $veiculo['placa'],
        ':id_mot' => $motorista['id_usuario'], ':mot' => $motorista['nome'],
        ':id_vist' => $vistoriador['id_usuario'], ':vist' => $vistoriador['nome'],
        ':reg' => $eu['id'], ':km' => $km, ':st' => $status, ':obs' => mb_substr(trim($_POST['observacoes'] ?? ''), 0, 2000),
        ':det' => $status === 'nao_conforme' ? $resumoSub : null,
        ':foto' => $status === 'nao_conforme' ? $primeiraFotoSub : null,
        ':loc' => $locacaoVist ? $locacaoVist['id_locacao'] : null, ':tloc' => $tipoLocacao
    ]);
    $idExec = (int)$pdo->lastInsertId();
    $stR = $pdo->prepare("INSERT INTO Checklist_Respostas (id_execucao, id_pergunta, id_pergunta_pai, pergunta_texto, resposta, foto_resposta, resposta_esperada, conforme) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    foreach ($linhas as $l) {
        $stR->execute(array_merge([$idExec], $l));
    }
    if ($km > (int)$veiculo['km_rodado']) {
        $pdo->prepare("UPDATE Veiculos SET km_rodado = :km WHERE id_veiculo = :id")->execute([':km' => $km, ':id' => $veiculo['id_veiculo']]);
    }
    $pdo->commit();

    $destino = $status === 'nao_conforme'
        ? "frontend/paginas/vistorias/registrar_nao_conformidade.html?id=$idExec"
        : "frontend/paginas/vistorias/assinar_vistoria.html?id=$idExec";
    axion_redirecionar($destino);
}

// ----------------------------------------------------------------------------
// AÇÃO: salvar_nao_conformidade — Detalhamento da avaria + foto de evidência (RN05)
//   Só permite edição enquanto ninguém assinou, preservando a integridade do documento.
// ----------------------------------------------------------------------------
if ($acao === 'salvar_nao_conformidade' && $ehPost) {
    $eu = axion_exigir_perfil();
    axion_validar_csrf();
    $id = (int)($_POST['id_execucao'] ?? 0);
    $v = axion_carregar_vistoria($pdo, $eu, $id);
    $bloqueada = !$v || $v['recusado_em'] || $v['assinado_motorista_em'] || $v['assinado_vistoriador_em']
        || (int)$v['id_registrado_por'] !== $eu['id'];
    if ($bloqueada) axion_redirecionar('frontend/paginas/painel.php?aba=vistorias&erro=vistoria_invalida');

    $descricao = trim($_POST['descricao_detalhada'] ?? '');
    if ($descricao === '') axion_redirecionar("frontend/paginas/vistorias/registrar_nao_conformidade.html?id=$id&erro=descricao_obrigatoria");

    $foto = $v['foto_evidencia'];
    foreach (['foto_evidencia', 'documento_evidencia'] as $campo) {
        if (empty($_FILES[$campo]) || $_FILES[$campo]['error'] !== UPLOAD_ERR_OK) continue;
        $arq = $_FILES[$campo];
        if ($arq['size'] > 8 * 1024 * 1024) axion_redirecionar("frontend/paginas/vistorias/registrar_nao_conformidade.html?id=$id&erro=arquivo_muito_grande");
        $info = @getimagesize($arq['tmp_name']);
        $ext = $info ? (['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$info['mime']] ?? null) : null;
        if (!$ext) axion_redirecionar("frontend/paginas/vistorias/registrar_nao_conformidade.html?id=$id&erro=arquivo_nao_e_imagem");
        $dir = AXION_RAIZ . '/uploads/vistorias';
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        $nomeArq = $id . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
        move_uploaded_file($arq['tmp_name'], "$dir/$nomeArq");
        if ($v['foto_evidencia'] && is_file("$dir/" . basename($v['foto_evidencia']))) @unlink("$dir/" . basename($v['foto_evidencia']));
        $foto = $nomeArq;
        break;
    }
    $pdo->prepare("UPDATE Checklist_Execucoes SET detalhes_nao_conformidade = :d, foto_evidencia = :f WHERE id_execucao = :id")
        ->execute([':d' => mb_substr($descricao, 0, 5000), ':f' => $foto, ':id' => $id]);
    axion_redirecionar("frontend/paginas/vistorias/assinar_vistoria.html?id=$id");
}

// ----------------------------------------------------------------------------
// AÇÃO: assinar_vistoria — Assinatura Digital Dupla (RN06) e Manutenção (RN08)
//   - Cada participante assina no próprio login (imagem PNG base64 desenhada no canvas).
//   - Impede que as duas assinaturas sejam idênticas (hash_equals).
//   - Quando o segundo assina, marca assinado_em = NOW() e conclui a vistoria.
// ----------------------------------------------------------------------------
if ($acao === 'assinar_vistoria' && $ehPost) {
    $eu = axion_exigir_perfil();
    axion_validar_csrf();
    $id = (int)($_POST['id_execucao'] ?? 0);
    $v = axion_carregar_vistoria($pdo, $eu, $id);
    if (!$v) axion_json(['sucesso' => false, 'erro' => 'Vistoria não encontrada.'], 404);
    $situacao = axion_situacao($v);
    if ($situacao === 'recusada') axion_json(['sucesso' => false, 'erro' => 'Esta vistoria foi recusada e não pode mais ser assinada.'], 409);
    if ($situacao === 'concluida') axion_json(['sucesso' => false, 'erro' => 'Esta vistoria já foi concluída.'], 409);

    $papel = axion_papel($v, $eu);
    if (!$papel) axion_json(['sucesso' => false, 'erro' => 'Só o motorista ou o vistoriador desta vistoria podem assinar.'], 403);
    if ($v["assinado_{$papel}_em"]) axion_json(['sucesso' => false, 'erro' => 'Você já assinou esta vistoria. Agora falta a outra pessoa.'], 409);
    if ($v['status_conformidade'] === 'nao_conforme' && trim((string)$v['detalhes_nao_conformidade']) === '') {
        axion_json(['sucesso' => false, 'erro' => 'Descreva a não conformidade antes de assinar.', 'redirecionar' => axion_base_url() . "frontend/paginas/vistorias/registrar_nao_conformidade.html?id=$id"], 422);
    }

    $assinatura = (string)($_POST['assinatura'] ?? '');
    if (strpos($assinatura, 'data:image/png;base64,') !== 0 || strlen($assinatura) < 1500 || strlen($assinatura) > 2000000) {
        axion_json(['sucesso' => false, 'erro' => 'Desenhe a sua assinatura no quadro.'], 422);
    }
    $outra = $papel === 'motorista' ? $v['assinatura_vistoriador'] : $v['assinatura_motorista'];
    if ($outra && hash_equals($outra, $assinatura)) axion_json(['sucesso' => false, 'erro' => 'Assinatura idêntica à da outra pessoa.'], 422);

    $pdo->beginTransaction();
    $pdo->prepare("UPDATE Checklist_Execucoes SET assinatura_$papel = :a, assinado_{$papel}_em = NOW() WHERE id_execucao = :id AND assinado_{$papel}_em IS NULL")
        ->execute([':a' => $assinatura, ':id' => $id]);
    $v = axion_carregar_vistoria($pdo, $eu, $id);
    $concluiu = axion_situacao($v) === 'concluida';
    if ($concluiu) {
        $pdo->prepare("UPDATE Checklist_Execucoes SET assinado_em = NOW() WHERE id_execucao = :id")->execute([':id' => $id]);
        if ($papel === 'vistoriador' && $v['status_conformidade'] === 'nao_conforme' && !empty($_POST['enviar_manutencao']) && $v['id_veiculo']) {
            if (!$v['id_locacao']) $pdo->prepare("UPDATE Veiculos SET status = 'manutencao' WHERE id_veiculo = :v")->execute([':v' => $v['id_veiculo']]);
            $pdo->prepare("UPDATE Checklist_Execucoes SET enviado_manutencao = 1 WHERE id_execucao = :id")->execute([':id' => $id]);
        }
    }
    $pdo->commit();
    axion_json(['sucesso' => true, 'concluida' => $concluiu, 'redirecionar' => axion_base_url() . "frontend/paginas/vistorias/visualizar_vistoria.html?id=$id&sucesso=" . ($concluiu ? 'concluida' : 'enviada')]);
}

// ----------------------------------------------------------------------------
// AÇÃO: recusar_vistoria — Devolve vistoria com motivo (somente quem ainda não assinou)
// ----------------------------------------------------------------------------
if ($acao === 'recusar_vistoria' && $ehPost) {
    $eu = axion_exigir_perfil(['admin', 'supervisor', 'motorista']);
    axion_validar_csrf();
    $id = (int)($_POST['id_execucao'] ?? 0);
    $v = axion_carregar_vistoria($pdo, $eu, $id);
    if (!$v) axion_json(['sucesso' => false, 'erro' => 'Vistoria não encontrada.'], 404);
    $papel = axion_papel($v, $eu);
    $situacao = axion_situacao($v);
    $outroPapel = $papel === 'motorista' ? 'vistoriador' : 'motorista';
    if (!$papel || in_array($situacao, ['recusada', 'concluida'], true) || $v["assinado_{$papel}_em"] || !$v["assinado_{$outroPapel}_em"]) {
        axion_json(['sucesso' => false, 'erro' => 'Você não pode recusar esta vistoria.'], 403);
    }
    $motivo = trim((string)($_POST['motivo'] ?? ''));
    if (mb_strlen($motivo) < 5) axion_json(['sucesso' => false, 'erro' => 'Explique o motivo da recusa.'], 422);
    $pdo->prepare("UPDATE Checklist_Execucoes SET recusado_em = NOW(), recusado_por = :u, motivo_recusa = :m WHERE id_execucao = :id AND recusado_em IS NULL")
        ->execute([':u' => $eu['id'], ':m' => mb_substr($motivo, 0, 2000), ':id' => $id]);
    axion_json(['sucesso' => true, 'redirecionar' => axion_base_url() . "frontend/paginas/vistorias/visualizar_vistoria.html?id=$id&sucesso=recusada"]);
}

// ----------------------------------------------------------------------------
// AÇÃO: obter_vistoria — Carrega o dossiê completo da vistoria (respostas, fotos, assinaturas)
// ----------------------------------------------------------------------------
if ($acao === 'obter_vistoria') {
    $eu = axion_exigir_perfil();
    $id = (int)($_GET['id'] ?? 0);
    $v = axion_carregar_vistoria($pdo, $eu, $id);
    if (!$v) axion_json(['sucesso' => false, 'erro' => 'Vistoria não encontrada ou sem permissão.'], 404);
    $st = $pdo->prepare("SELECT r.id_resposta, r.id_pergunta, r.id_pergunta_pai, r.pergunta_texto, r.resposta, r.foto_resposta, r.resposta_esperada, r.conforme,
                                CASE WHEN r.id_pergunta_pai IS NULL THEN p.categoria ELSE NULL END AS categoria
                         FROM Checklist_Respostas r
                         LEFT JOIN Checklist_Perguntas p ON p.id_pergunta = r.id_pergunta
                         WHERE r.id_execucao = :id ORDER BY r.id_resposta");
    $st->execute([':id' => $id]);
    $baseApi = axion_base_url() . 'backend/api/roteador.php';
    $v['respostas'] = array_map(function ($r) use ($id, $baseApi) {
        $r['foto_resposta_url'] = !empty($r['foto_resposta']) ? "$baseApi?acao=foto_resposta&id=$id&resp={$r['id_resposta']}" : null;
        unset($r['foto_resposta']);
        return $r;
    }, $st->fetchAll());
    $v['foto_url'] = $v['foto_evidencia'] ? "$baseApi?acao=foto_vistoria&id=$id" : null;
    unset($v['foto_evidencia']);
    $v['situacao'] = axion_situacao($v);
    $v['meu_papel'] = axion_papel($v, $eu);
    if ($v['id_veiculo']) {
        $stVF = $pdo->prepare("SELECT foto FROM Veiculos WHERE id_veiculo = :id");
        $stVF->execute([':id' => $v['id_veiculo']]);
        $v['veiculo_foto_url'] = axion_url_foto_veiculo((int)$v['id_veiculo'], $stVF->fetchColumn() ?: null);
    }
    $stF = $pdo->prepare("SELECT id_usuario, foto FROM Usuarios WHERE id_usuario IN (:m, :v)");
    $stF->execute([':m' => (int)$v['id_motorista'], ':v' => (int)$v['id_vistoriador']]);
    foreach ($stF->fetchAll() as $f) {
        if ((int)$f['id_usuario'] === (int)$v['id_motorista']) $v['motorista_foto_url'] = axion_url_foto((int)$f['id_usuario'], $f['foto']);
        if ((int)$f['id_usuario'] === (int)$v['id_vistoriador']) $v['vistoriador_foto_url'] = axion_url_foto((int)$f['id_usuario'], $f['foto']);
    }
    $v['pode_assinar'] = $v['meu_papel'] && !in_array($v['situacao'], ['recusada', 'concluida'], true) && !$v["assinado_{$v['meu_papel']}_em"];
    $v['pode_editar_avaria'] = axion_vistoria_corrigivel($v, $eu);
    $v['pode_corrigir'] = $v['pode_editar_avaria'];
    if ($v['recusado_por']) {
        $r = axion_buscar_usuario($pdo, (int)$v['recusado_por']);
        $v['recusado_por_nome'] = $r['nome'] ?? '';
    }
    $v['locacao'] = null;
    if ($v['id_locacao']) {
        $stL = $pdo->prepare("SELECT id_locacao, data_retirada, data_devolucao, status FROM Locacoes WHERE id_locacao = :l");
        $stL->execute([':l' => $v['id_locacao']]);
        $v['locacao'] = $stL->fetch() ?: null;
        $stPar = $pdo->prepare("SELECT id_execucao, tipo_locacao, status_conformidade, data_vistoria, km_rodado, recusado_em, assinado_motorista_em, assinado_vistoriador_em
                                FROM Checklist_Execucoes WHERE id_locacao = :l AND id_execucao <> :id AND recusado_em IS NULL ORDER BY id_execucao DESC");
        $stPar->execute([':l' => $v['id_locacao'], ':id' => $id]);
        $v['outras_vistorias_locacao'] = array_map(function ($x) { $x['situacao'] = axion_situacao($x); return $x; }, $stPar->fetchAll());
    }
    if ($eu['perfil'] === 'cliente') unset($v['motivo_recusa']);
    axion_json(['sucesso' => true, 'dados' => $v, 'usuario' => $eu]);
}

if ($acao === 'foto_vistoria') {
    $eu = axion_exigir_perfil();
    $v = axion_carregar_vistoria($pdo, $eu, (int)($_GET['id'] ?? 0));
    $arq = $v && $v['foto_evidencia'] ? axion_caminho_foto(AXION_RAIZ . '/uploads/vistorias', $v['foto_evidencia']) : null;
    if (!$arq) { http_response_code(404); exit; }
    $tipos = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
    header('Content-Type: ' . ($tipos[strtolower(pathinfo($arq, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($arq));
    readfile($arq);
    exit;
}

if ($acao === 'foto_resposta') {
    $eu = axion_exigir_perfil();
    $idExec = (int)($_GET['id'] ?? 0);
    $idResp = (int)($_GET['resp'] ?? 0);
    $v = axion_carregar_vistoria($pdo, $eu, $idExec);
    if (!$v) { http_response_code(404); exit; }
    $stF = $pdo->prepare("SELECT foto_resposta FROM Checklist_Respostas WHERE id_execucao = :e AND id_resposta = :r");
    $stF->execute([':e' => $idExec, ':r' => $idResp]);
    $nomeFoto = $stF->fetchColumn();
    $arq = $nomeFoto ? axion_caminho_foto(AXION_RAIZ . '/uploads/vistorias', $nomeFoto) : null;
    if (!$arq) { http_response_code(404); exit; }
    $tipos = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
    header('Content-Type: ' . ($tipos[strtolower(pathinfo($arq, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($arq));
    readfile($arq);
    exit;
}
