<?php
// processar_cadastro_veiculo.php
require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/backend/auth.php';
require_once __DIR__ . '/backend/fotos.php';
require_once __DIR__ . '/backend/validacao.php';
axion_exigir_perfil(['admin', 'supervisor']);

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $marca        = trim($_POST['marca'] ?? '');
    $modelo       = trim($_POST['modelo'] ?? '');
    $marca_modelo = !empty($_POST['marca_modelo']) ? trim($_POST['marca_modelo']) : trim("$marca $modelo");
    $ano          = (int)($_POST['ano'] ?? 0);
    $placa        = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $_POST['placa'] ?? ''));
    $cor          = trim($_POST['cor'] ?? '');
    $kmrodado     = (int)($_POST['kmrodado'] ?? 0);
    $renavam      = preg_replace('/\D/', '', $_POST['renavam'] ?? '');
    $chassi       = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $_POST['chassi'] ?? ''));
    $status       = isset($_POST['status']) ? trim($_POST['status']) : 'ativo';
    if (!in_array($status, ['ativo', 'em_rota', 'manutencao'], true)) $status = 'ativo';
    $finalidade   = ($_POST['finalidade'] ?? '') === 'locacao' ? 'locacao' : 'frota';
    axion_validar_csrf();
    $msgValidacao = axion_validar_veiculo([
        'placa' => $placa, 'marca' => $marca, 'modelo' => $modelo, 'ano' => $ano, 'cor' => $cor,
        'km' => $kmrodado, 'renavam' => $renavam, 'chassi' => $chassi,
    ]);
    if (!$msgValidacao && $finalidade === 'locacao' && $status === 'em_rota') $msgValidacao = 'Veículo de locação não fica "em rota": cadastre como ativo ou em manutenção.';
    if ($msgValidacao) {
        echo "<script>alert(" . json_encode($msgValidacao) . "); window.history.back();</script>";
        exit;
    }
    // Evita carro repetido: mesma placa, Renavam ou chassi
    $dup = $pdo->prepare("SELECT COUNT(*) FROM Veiculos WHERE placa = :placa OR (:ren <> '' AND renavam = :ren2) OR (:ch <> '' AND chassi = :ch2)");
    $dup->execute([':placa' => $placa, ':ren' => $renavam, ':ren2' => $renavam, ':ch' => $chassi, ':ch2' => $chassi]);
    if ((int)$dup->fetchColumn() > 0) {
        echo "<script>alert('Já existe um veículo com esta placa, Renavam ou chassi.'); window.history.back();</script>";
        exit;
    }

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

        // Foto enviada junto com o cadastro (opcional)
        $novoId = (int)$pdo->lastInsertId();
        try {
            $foto = axion_receber_foto('foto', 'veiculo', $novoId, 5);
            if ($foto) $pdo->prepare("UPDATE Veiculos SET foto = :f WHERE id_veiculo = :id")->execute([':f' => $foto, ':id' => $novoId]);
        } catch (RuntimeException $e) {
            // O cadastro foi feito; só a foto não foi aceita
        }
        header("Location: oqfazer.php?aba=veiculos&sucesso=veiculo_cadastrado");
        exit;

    } catch (PDOException $e) {
        echo "<script>alert('Erro ao cadastrar veículo.'); window.history.back();</script>";
        exit;
    }
} else {
    header("Location: oqfazer.php");
    exit;
}
?>
