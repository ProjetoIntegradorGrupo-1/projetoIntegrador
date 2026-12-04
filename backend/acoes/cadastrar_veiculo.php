<?php
/**
 * ============================================================================
 * backend/acoes/cadastrar_veiculo.php — Cadastro de Novo Veículo
 * ============================================================================
 * CHAMADO POR:
 *   Formulário POST de frontend/paginas/veiculos/cadastrar_veiculo.html.
 *
 * PERMISSÕES E VALIDAÇÕES:
 *   - Acesso restrito a 'admin' e 'supervisor' + proteção CSRF.
 *   - Impede ano de fabricação futuro ou anterior a 1980.
 *   - Normaliza placa (maiúscula sem hífen), Renavam (só dígitos) e chassi.
 *   - Verifica duplicidade de placa, Renavam ou chassi antes do INSERT.
 *   - Define finalidade ('frota' ou 'locacao' — RN07) e salva foto opcional.
 */
require_once __DIR__ . '/../config/conexao_banco.php';
require_once __DIR__ . '/../compartilhado/autenticacao_sessao.php';
require_once __DIR__ . '/../compartilhado/gerenciador_fotos.php';

axion_exigir_perfil(['admin', 'supervisor']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 1. Coleta, limpeza e validação de faixa de ano de fabricação
    $marca        = trim($_POST['marca'] ?? '');
    $modelo       = trim($_POST['modelo'] ?? '');
    $marca_modelo = !empty($_POST['marca_modelo']) ? trim($_POST['marca_modelo']) : trim("$marca $modelo");
    $ano          = (int)($_POST['ano'] ?? date('Y'));
    $anoAtual     = (int)date('Y');
    if ($ano > $anoAtual) {
        echo "<script>alert('Operação bloqueada: Não é permitido cadastrar veículo com ano de fabricação futuro ($ano). O ano máximo permitido é $anoAtual.'); window.history.back();</script>";
        exit;
    }
    if ($ano < 1980) {
        echo "<script>alert('Ano de fabricação inválido ($ano). Informe um ano a partir de 1980.'); window.history.back();</script>";
        exit;
    }
    $placa      = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $_POST['placa'] ?? ''));
    $cor        = trim($_POST['cor'] ?? '');
    $kmBruto    = trim((string)($_POST['kmrodado'] ?? ''));
    $renavam    = preg_replace('/\D/', '', $_POST['renavam'] ?? '');
    $chassi     = strtoupper(trim($_POST['chassi'] ?? ''));

    // Validações redundantes de veículo no backend (bloqueia KM negativo, placa/Renavam/chassi inválidos)
    if ($marca === '' || $modelo === '') {
        echo "<script>alert('Informe a marca e o modelo do veículo.'); window.history.back();</script>";
        exit;
    }
    if (!preg_match('/^[A-Z]{3}[0-9][A-Z0-9][0-9]{2}$/', $placa)) {
        echo "<script>alert('Placa inválida! Use o formato Mercosul (ABC1D23) ou antigo (ABC1234).'); window.history.back();</script>";
        exit;
    }
    if ($kmBruto === '' || !is_numeric($kmBruto) || (int)$kmBruto < 0 || (int)$kmBruto > 9999999) {
        echo "<script>alert('Quilometragem inválida! O valor não pode ser negativo.'); window.history.back();</script>";
        exit;
    }
    $kmrodado = (int)$kmBruto;
    if (strlen($renavam) !== 11) {
        echo "<script>alert('Renavam inválido! Informe exatamente 11 dígitos numéricos.'); window.history.back();</script>";
        exit;
    }
    if (!preg_match('/^[A-HJ-NPR-Z0-9]{17}$/', $chassi)) {
        echo "<script>alert('Chassi inválido! Deve conter 17 caracteres alfanuméricos (sem I, O ou Q).'); window.history.back();</script>";
        exit;
    }

    // Lista branca (whitelist) de status iniciais permitidos (locado só nasce via aprovação de locação)
    $status     = isset($_POST['status']) ? trim($_POST['status']) : 'ativo';
    if (!in_array($status, ['ativo', 'em_rota', 'manutencao'], true)) $status = 'ativo';
    $finalidade = ($_POST['finalidade'] ?? '') === 'locacao' ? 'locacao' : 'frota';

    axion_validar_csrf();

    // 2. Evita cadastro duplicado conferindo placa, Renavam e chassi no banco
    $dup = $pdo->prepare("SELECT COUNT(*) FROM Veiculos WHERE placa = :placa OR (:ren <> '' AND renavam = :ren2) OR (:ch <> '' AND chassi = :ch2)");
    $dup->execute([':placa' => $placa, ':ren' => $renavam, ':ren2' => $renavam, ':ch' => $chassi, ':ch2' => $chassi]);
    if ((int)$dup->fetchColumn() > 0) {
        echo "<script>alert('Já existe um veículo com esta placa, Renavam ou chassi.'); window.history.back();</script>";
        exit;
    }

    // 3. Grava o veículo e, em seguida, vincula a foto opcional enviada no mesmo formulário
    try {
        $sql = "INSERT INTO Veiculos (placa, marca, modelo, marca_modelo, ano, cor, km_rodado, renavam, chassi, status, finalidade)
                VALUES (:placa, :marca, :modelo, :marca_modelo, :ano, :cor, :km_rodado, :renavam, :chassi, :status, :finalidade)";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':placa'        => $placa,
            ':marca'        => $marca,
            ':modelo'       => $modelo,
            ':marca_modelo' => $marca_modelo,
            ':ano'          => $ano,
            ':cor'          => $cor,
            ':km_rodado'    => $kmrodado,
            ':renavam'      => $renavam,
            ':chassi'       => $chassi,
            ':status'       => $status,
            ':finalidade'   => $finalidade
        ]);

        $novoId = (int)$pdo->lastInsertId();
        try {
            $foto = axion_receber_foto('foto', 'veiculo', $novoId, 5);
            if ($foto) {
                $pdo->prepare("UPDATE Veiculos SET foto = :f WHERE id_veiculo = :id")
                    ->execute([':f' => $foto, ':id' => $novoId]);
            }
        } catch (RuntimeException $e) {
            // O veículo já foi salvo; foto rejeitada não bloqueia o cadastro
        }
        axion_redirecionar('frontend/paginas/painel.php?aba=veiculos&sucesso=veiculo_cadastrado');

    } catch (PDOException $e) {
        echo "<script>alert('Erro ao cadastrar veículo.'); window.history.back();</script>";
        exit;
    }
}

axion_redirecionar('frontend/paginas/painel.php');
