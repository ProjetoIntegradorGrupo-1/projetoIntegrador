<?php
/**
 * ============================================================================
 * backend/acoes/criar_modelo_checklist.php — Criação de Modelo de Checklist
 * ============================================================================
 * CHAMADO POR:
 *   Formulário dinâmico de frontend/paginas/checklists/criar_modelo_checklist.html.
 *
 * REGRAS DE NEGÓCIO (RN03):
 *   - Acesso restrito a 'admin' e 'supervisor'.
 *   - Se criado por 'admin', nasce 'aprovado' (pronto para uso em vistorias).
 *   - Se criado por 'supervisor', nasce 'pendente' até o administrador aprovar.
 *   - Suporta perguntas principais multicategoria e subperguntas condicionais
 *     (ex.: "Se respondeu Não, descreva a avaria e anexe foto").
 *   - Usa transação PDO (beginTransaction/commit/rollBack) para garantir atomicidade:
 *     ou salva o cabeçalho + todas as perguntas/subperguntas, ou não salva nada.
 */
require_once __DIR__ . '/../config/conexao_banco.php';
require_once __DIR__ . '/../compartilhado/autenticacao_sessao.php';

$eu = axion_exigir_perfil(['admin', 'supervisor']);
// RN03: modelos de supervisor aguardam aprovação do admin; os do admin já saem aprovados
$statusAprovacao = $eu['perfil'] === 'admin' ? 'aprovado' : 'pendente';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    axion_validar_csrf();
    $id_criador = (int)$_SESSION['id_usuario'];
    // id_veiculo opcional: NULL significa modelo genérico válido para qualquer veículo
    $id_veiculo = !empty($_POST['id_veiculo']) ? (int)$_POST['id_veiculo'] : null;
    $titulo     = trim($_POST['titulo'] ?? '');
    $descricao  = trim($_POST['descricao'] ?? '');
    $catsValidas = ['eletrico', 'mecanico', 'estetico', 'seguranca', 'pre_viagem', 'locacao', 'outros'];

    // Deduz a categoria principal de referência a partir das categorias escolhidas nas perguntas
    $categoriasPerguntas = [];
    if (!empty($_POST['perguntas']) && is_array($_POST['perguntas'])) {
        foreach ($_POST['perguntas'] as $p) {
            $cp = trim($p['categoria'] ?? '');
            if (in_array($cp, $catsValidas, true)) $categoriasPerguntas[] = $cp;
        }
    }
    $categoriasUnicas = array_values(array_unique($categoriasPerguntas));
    $categoriaModelo = count($categoriasUnicas) === 1 ? $categoriasUnicas[0] : ($categoriasUnicas[0] ?? 'outros');
    if ($descricao === '') {
        $descricao = 'Checklist multicategoria de vistoria veicular';
    }

    try {
        // Inicia transação: garante integridade entre Checklists (pai) e Checklist_Perguntas (filhos)
        $pdo->beginTransaction();

        // 1. Insere o cabeçalho do modelo de checklist
        $sql = "INSERT INTO Checklists (id_criador, id_veiculo, titulo, categoria, descricao, ativo, status_aprovacao)
                VALUES (:id_criador, :id_veiculo, :titulo, :categoria, :descricao, 1, :status_aprovacao)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':id_criador'       => $id_criador,
            ':id_veiculo'       => $id_veiculo,
            ':titulo'           => $titulo,
            ':categoria'        => $categoriaModelo,
            ':descricao'        => $descricao,
            ':status_aprovacao' => $statusAprovacao
        ]);
        $idChecklist = (int)$pdo->lastInsertId();

        // 2. Insere cada pergunta principal e, aninhadas a ela, suas subperguntas condicionais
        if (!empty($_POST['perguntas']) && is_array($_POST['perguntas'])) {
            $stmtPerg = $pdo->prepare("
                INSERT INTO Checklist_Perguntas (
                    id_checklist, categoria, id_pergunta_pai, condicao_pai, ordem, texto, tipo, obrigatorio, permite_foto, resposta_esperada, orientacao
                ) VALUES (
                    :id_chk, :cat, :id_pai, :cond, :ordem, :texto, :tipo, :obrig, :foto, :esp, :ori
                )
            ");
            $ordem = 1;
            foreach ($_POST['perguntas'] as $p) {
                $textoP = trim($p['texto'] ?? '');
                if ($textoP === '') continue;
                $catP = trim($p['categoria'] ?? 'mecanico');
                if (!in_array($catP, $catsValidas, true)) $catP = 'outros';

                // Pergunta principal tem id_pergunta_pai = NULL e define resposta_esperada (gabarito de conformidade)
                $stmtPerg->execute([
                    ':id_chk' => $idChecklist,
                    ':cat'    => $catP,
                    ':id_pai' => null,
                    ':cond'   => null,
                    ':ordem'  => $ordem++,
                    ':texto'  => $textoP,
                    ':tipo'   => $p['tipo'] ?? 'sim_nao',
                    ':obrig'  => isset($p['obrigatorio']) ? 1 : 0,
                    ':foto'   => 0,
                    ':esp'    => ($p['tipo'] ?? 'sim_nao') === 'sim_nao' ? ($p['resposta_esperada'] ?? 'sim') : null,
                    ':ori'    => trim($p['orientacao'] ?? '')
                ]);
                $idPai = (int)$pdo->lastInsertId();

                // Subperguntas ficam vinculadas via id_pergunta_pai e só aparecem quando a resposta bate com condicao_pai
                if (!empty($p['subperguntas']) && is_array($p['subperguntas'])) {
                    $subOrdem = 1;
                    foreach ($p['subperguntas'] as $sub) {
                        $textoSub = trim($sub['texto'] ?? '');
                        if ($textoSub === '') continue;
                        $tipoSub = $sub['tipo'] ?? 'texto_foto';
                        $permiteFoto = (isset($sub['permite_foto']) || in_array($tipoSub, ['texto_foto', 'foto'], true)) ? 1 : 0;
                        $stmtPerg->execute([
                            ':id_chk' => $idChecklist,
                            ':cat'    => null,
                            ':id_pai' => $idPai,
                            ':cond'   => $sub['condicao'] ?? 'sim',
                            ':ordem'  => $subOrdem++,
                            ':texto'  => $textoSub,
                            ':tipo'   => $tipoSub,
                            ':obrig'  => isset($sub['obrigatorio']) ? 1 : 0,
                            ':foto'   => $permiteFoto,
                            ':esp'    => null,
                            ':ori'    => null
                        ]);
                    }
                }
            }
        }

        // 3. Se não houver título ou nenhuma pergunta válida, desfaz a transação inteira (rollBack)
        if (empty($ordem) || $ordem === 1 || $titulo === '') {
            $pdo->rollBack();
            echo "<script>alert('Informe o título e pelo menos uma pergunta.'); window.history.back();</script>";
            exit;
        }
        $pdo->commit();
        axion_redirecionar('frontend/paginas/painel.php?aba=checklists&sucesso=' . ($statusAprovacao === 'pendente' ? 'checklist_enviado_aprovacao' : 'checklist_criado'));

    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $urlCriar = axion_base_url() . 'frontend/paginas/checklists/criar_modelo_checklist.html';
        echo "<script>
                alert('Erro ao salvar checklist.');
                window.location.href = " . json_encode($urlCriar) . ";
              </script>";
        exit;
    }
}

axion_redirecionar('frontend/paginas/painel.php');
