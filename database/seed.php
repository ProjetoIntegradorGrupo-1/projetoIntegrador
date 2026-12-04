<?php
/**
 * ============================================================================
 * database/seed.php — Estrutura do Banco (DDL), Validador de CPF e Carga Inicial
 * ============================================================================
 * QUANDO É CHAMADO:
 *   1. Automaticamente por backend/config/conexao_banco.php para garantir tabelas e colunas.
 *   2. Via POST na aba "Administração" do painel (apenas admin) quando clica em "Zerar banco".
 *
 * PRINCIPAIS FUNÇÕES DESTE ARQUIVO:
 *   - axion_validar_cpf()        : algoritmo oficial módulo 11 usado no backend.
 *   - axion_garantir_estrutura() : cria todas as tabelas (Usuarios, Veiculos, Checklists,
 *                                  Checklist_Perguntas, Checklist_Execucoes, Checklist_Respostas, Locacoes).
 *   - axion_criar_contas_base()  : cria as 4 contas de teste (admin/supervisor/motorista/cliente).
 *   - axion_zerar_banco()        : limpa os dados e recria apenas as 4 contas base.
 *   - axion_popular_banco()      : gerador opcional de massa de dados fictícios para demonstração.
 */

/** Validação matemática oficial de CPF (dígitos verificadores pelo cálculo do módulo 11). */
function axion_validar_cpf(string $cpf): bool {
    $num = preg_replace('/\D/', '', $cpf);
    if (strlen($num) !== 11 || preg_match('/^(\d)\1{10}$/', $num)) {
        return false;
    }
    for ($t = 9; $t < 11; $t++) {
        $soma = 0;
        for ($c = 0; $c < $t; $c++) {
            $soma += ((int)$num[$c]) * (($t + 1) - $c);
        }
        $digito = ((10 * $soma) % 11) % 10;
        if ((int)$num[$c] !== $digito) {
            return false;
        }
    }
    return true;
}

function axion_formatar_cpf_ApenasDigitosParaMascara(string $noveDigitos): string {
    $num = str_pad(preg_replace('/\D/', '', $noveDigitos), 9, '0', STR_PAD_LEFT);
    // Evita 9 dígitos iguais
    if (preg_match('/^(\d)\1{8}$/', $num)) {
        $num = substr($num, 0, 8) . (((int)$num[8] + 1) % 10);
    }
    // 1º dígito verificador
    $soma1 = 0;
    for ($i = 0; $i < 9; $i++) {
        $soma1 += ((int)$num[$i]) * (10 - $i);
    }
    $d1 = ((10 * $soma1) % 11) % 10;
    $num .= $d1;

    // 2º dígito verificador
    $soma2 = 0;
    for ($i = 0; $i < 10; $i++) {
        $soma2 += ((int)$num[$i]) * (11 - $i);
    }
    $d2 = ((10 * $soma2) % 11) % 10;
    $num .= $d2;

    return substr($num, 0, 3) . '.' . substr($num, 3, 3) . '.' . substr($num, 6, 3) . '-' . substr($num, 9, 2);
}

/**
 * Cria todas as tabelas relacionais do Sistema Axion (se ainda não existirem)
 * e aplica migrações leves de colunas em bancos já existentes sem apagar dados.
 */
function axion_garantir_estrutura(PDO $pdo): void {
    // 1. Tabela Usuarios
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS Usuarios (
            id_usuario INT AUTO_INCREMENT PRIMARY KEY,
            nome VARCHAR(150) NOT NULL,
            sobrenome VARCHAR(100) DEFAULT NULL,
            email VARCHAR(150) NOT NULL UNIQUE,
            senha VARCHAR(255) NOT NULL,
            cpf_matricula VARCHAR(20) NOT NULL UNIQUE,
            perfil VARCHAR(30) NOT NULL DEFAULT 'motorista',
            data_nascimento DATE DEFAULT NULL,
            genero VARCHAR(30) DEFAULT NULL,
            cnh VARCHAR(20) DEFAULT NULL,
            validade_cnh DATE DEFAULT NULL,
            categoria_cnh VARCHAR(5) DEFAULT NULL,
            cep VARCHAR(12) DEFAULT NULL,
            logradouro VARCHAR(180) DEFAULT NULL,
            numero VARCHAR(20) DEFAULT NULL,
            bairro VARCHAR(100) DEFAULT NULL,
            cidade VARCHAR(100) DEFAULT NULL,
            estado CHAR(2) DEFAULT NULL,
            telefone VARCHAR(25) DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'ativo',
            criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // Garante colunas extras caso a tabela Usuarios já existisse em formato antigo
    $colunasUsuarios = $pdo->query("SHOW COLUMNS FROM Usuarios")->fetchAll(PDO::FETCH_COLUMN);
    $novasColunasUsuarios = [
        'sobrenome'       => "VARCHAR(100) DEFAULT NULL AFTER nome",
        'data_nascimento' => "DATE DEFAULT NULL",
        'genero'          => "VARCHAR(30) DEFAULT NULL",
        'cnh'             => "VARCHAR(20) DEFAULT NULL",
        'validade_cnh'    => "DATE DEFAULT NULL",
        'categoria_cnh'   => "VARCHAR(5) DEFAULT NULL",
        'cep'             => "VARCHAR(12) DEFAULT NULL",
        'logradouro'      => "VARCHAR(180) DEFAULT NULL",
        'numero'          => "VARCHAR(20) DEFAULT NULL",
        'bairro'          => "VARCHAR(100) DEFAULT NULL",
        'cidade'          => "VARCHAR(100) DEFAULT NULL",
        'estado'          => "CHAR(2) DEFAULT NULL",
        'telefone'        => "VARCHAR(25) DEFAULT NULL",
        'status'          => "VARCHAR(20) NOT NULL DEFAULT 'ativo'",
        'criado_em'       => "TIMESTAMP DEFAULT CURRENT_TIMESTAMP"
    ];
    foreach ($novasColunasUsuarios as $col => $def) {
        if (!in_array($col, $colunasUsuarios, true)) {
            $pdo->exec("ALTER TABLE Usuarios ADD COLUMN $col $def");
        }
    }
    // Garante que a coluna perfil suporte 'admin', 'supervisor', 'motorista', 'cliente'
    $pdo->exec("ALTER TABLE Usuarios MODIFY COLUMN perfil VARCHAR(30) NOT NULL DEFAULT 'motorista'");

    // 2. Tabela Veiculos
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS Veiculos (
            id_veiculo INT AUTO_INCREMENT PRIMARY KEY,
            placa VARCHAR(10) NOT NULL UNIQUE,
            marca VARCHAR(80) DEFAULT NULL,
            modelo VARCHAR(100) DEFAULT NULL,
            marca_modelo VARCHAR(180) NOT NULL,
            ano INT NOT NULL,
            cor VARCHAR(40) DEFAULT NULL,
            km_rodado INT NOT NULL DEFAULT 0,
            renavam VARCHAR(15) DEFAULT NULL,
            chassi VARCHAR(25) DEFAULT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'ativo',
            criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $colunasVeiculos = $pdo->query("SHOW COLUMNS FROM Veiculos")->fetchAll(PDO::FETCH_COLUMN);
    $novasColunasVeiculos = [
        'marca'     => "VARCHAR(80) DEFAULT NULL AFTER placa",
        'modelo'    => "VARCHAR(100) DEFAULT NULL AFTER marca",
        'cor'       => "VARCHAR(40) DEFAULT NULL",
        'km_rodado' => "INT NOT NULL DEFAULT 0",
        'renavam'   => "VARCHAR(15) DEFAULT NULL",
        'chassi'    => "VARCHAR(25) DEFAULT NULL",
        'criado_em' => "TIMESTAMP DEFAULT CURRENT_TIMESTAMP",
        // frota = uso da empresa (ônibus, van, caminhão...); locacao = alugado para clientes
        'finalidade' => "VARCHAR(20) NOT NULL DEFAULT 'frota'",
    ];
    foreach ($novasColunasVeiculos as $col => $def) {
        if (!in_array($col, $colunasVeiculos, true)) {
            $pdo->exec("ALTER TABLE Veiculos ADD COLUMN $col $def");
        }
    }

    // 3. Tabela Checklists (Modelos)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS Checklists (
            id_checklist INT AUTO_INCREMENT PRIMARY KEY,
            id_criador INT DEFAULT NULL,
            titulo VARCHAR(180) NOT NULL,
            categoria VARCHAR(50) NOT NULL,
            descricao VARCHAR(255) DEFAULT NULL,
            ativo TINYINT(1) NOT NULL DEFAULT 1,
            criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $colunasChecklists = $pdo->query("SHOW COLUMNS FROM Checklists")->fetchAll(PDO::FETCH_COLUMN);
    foreach ([
        'descricao' => "VARCHAR(255) DEFAULT NULL",
        'ativo'     => "TINYINT(1) NOT NULL DEFAULT 1",
        'criado_em' => "TIMESTAMP DEFAULT CURRENT_TIMESTAMP"
    ] as $col => $def) {
        if (!in_array($col, $colunasChecklists, true)) {
            $pdo->exec("ALTER TABLE Checklists ADD COLUMN $col $def");
        }
    }

    // 4. Tabela Checklist_Perguntas (categoria pertence a cada pergunta principal; subperguntas têm categoria NULL)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS Checklist_Perguntas (
            id_pergunta INT AUTO_INCREMENT PRIMARY KEY,
            id_checklist INT NOT NULL,
            categoria VARCHAR(50) DEFAULT NULL,
            id_pergunta_pai INT DEFAULT NULL,
            condicao_pai VARCHAR(20) DEFAULT NULL,
            ordem INT NOT NULL DEFAULT 1,
            texto VARCHAR(255) NOT NULL,
            tipo VARCHAR(30) NOT NULL DEFAULT 'sim_nao',
            obrigatorio TINYINT(1) NOT NULL DEFAULT 1,
            resposta_esperada VARCHAR(20) DEFAULT 'sim',
            orientacao VARCHAR(255) DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
    axion_garantir_colunas($pdo, 'Checklist_Perguntas', [
        'categoria'    => "VARCHAR(50) DEFAULT NULL AFTER id_checklist",
        'permite_foto' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER obrigatorio",
    ]);
    // Bancos antigos podem ter criado Checklist_Perguntas.categoria como NOT NULL;
    // ajusta para aceitar NULL, pois subperguntas herdam a categoria da pergunta-mãe.
    $colCat = $pdo->query("SHOW COLUMNS FROM Checklist_Perguntas LIKE 'categoria'")->fetch();
    if ($colCat && strtoupper($colCat['Null'] ?? '') === 'NO') {
        $pdo->exec("ALTER TABLE Checklist_Perguntas MODIFY COLUMN categoria VARCHAR(50) DEFAULT NULL");
    }

    // 5. Tabela Checklist_Execucoes (Checklists preenchidos / Vistorias)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS Checklist_Execucoes (
            id_execucao INT AUTO_INCREMENT PRIMARY KEY,
            id_checklist INT DEFAULT NULL,
            id_veiculo INT DEFAULT NULL,
            placa_veiculo VARCHAR(10) NOT NULL,
            id_motorista INT DEFAULT NULL,
            nome_motorista VARCHAR(150) NOT NULL,
            nome_vistoriador VARCHAR(150) NOT NULL,
            data_vistoria DATE NOT NULL,
            hora_vistoria TIME NOT NULL,
            km_rodado INT NOT NULL DEFAULT 0,
            status_conformidade VARCHAR(30) NOT NULL DEFAULT 'conforme',
            observacoes TEXT DEFAULT NULL,
            criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    axion_garantir_colunas($pdo, 'Veiculos', [
        'foto' => "VARCHAR(255) DEFAULT NULL", // foto do veículo (arquivo em uploads/veiculos)
    ]);

    // Aprovação de modelos de checklist: o supervisor cria, o admin aprova
    axion_garantir_colunas($pdo, 'Checklists', [
        'id_veiculo'       => "INT DEFAULT NULL AFTER id_criador",
        'status_aprovacao' => "VARCHAR(20) NOT NULL DEFAULT 'aprovado'",
        'motivo_rejeicao'  => "TEXT DEFAULT NULL",
        'avaliado_por'     => "INT DEFAULT NULL",
        'avaliado_em'      => "DATETIME DEFAULT NULL",
    ]);

    // Vínculo fixo Motorista -> Supervisor responsável
    axion_garantir_colunas($pdo, 'Usuarios', [
        'id_supervisor' => "INT DEFAULT NULL",
        'foto'          => "VARCHAR(255) DEFAULT NULL", // foto de perfil (arquivo em uploads/usuarios)
    ]);

    // Dados que faltavam para a vistoria ser rastreável e visualizável depois
    axion_garantir_colunas($pdo, 'Checklist_Execucoes', [
        'id_vistoriador'            => "INT DEFAULT NULL",
        'id_registrado_por'         => "INT DEFAULT NULL",
        'detalhes_nao_conformidade' => "TEXT DEFAULT NULL",
        'foto_evidencia'            => "VARCHAR(255) DEFAULT NULL",
        'assinatura_motorista'      => "LONGTEXT DEFAULT NULL",
        'assinatura_vistoriador'    => "LONGTEXT DEFAULT NULL",
        'assinado_em'               => "DATETIME DEFAULT NULL",
        // Fluxo de solicitação: cada pessoa assina no próprio login, em momentos diferentes
        'assinado_motorista_em'     => "DATETIME DEFAULT NULL",
        'assinado_vistoriador_em'   => "DATETIME DEFAULT NULL",
        'recusado_em'               => "DATETIME DEFAULT NULL",
        'recusado_por'              => "INT DEFAULT NULL",
        'motivo_recusa'             => "TEXT DEFAULT NULL",
        'enviado_manutencao'        => "TINYINT(1) NOT NULL DEFAULT 0",
        // Vistoria de uma locação: retirada (cliente pega o carro) ou devolucao. O cliente fica em id_motorista.
        'id_locacao'                => "INT DEFAULT NULL",
        'tipo_locacao'              => "VARCHAR(10) DEFAULT NULL",
    ]);
    // Resposta esperada só faz sentido em pergunta Sim/Não
    $pdo->exec("UPDATE Checklist_Perguntas SET resposta_esperada = NULL WHERE tipo <> 'sim_nao' AND resposta_esperada IS NOT NULL");
    // Vistorias assinadas na versão anterior (as duas assinaturas de uma vez)
    $pdo->exec("UPDATE Checklist_Execucoes SET assinado_motorista_em = assinado_em WHERE assinado_em IS NOT NULL AND assinado_motorista_em IS NULL AND assinatura_motorista IS NOT NULL");
    $pdo->exec("UPDATE Checklist_Execucoes SET assinado_vistoriador_em = assinado_em WHERE assinado_em IS NOT NULL AND assinado_vistoriador_em IS NULL AND assinatura_vistoriador IS NOT NULL");

    // 6. Respostas de cada pergunta de uma vistoria (antes as respostas eram descartadas)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS Checklist_Respostas (
            id_resposta INT AUTO_INCREMENT PRIMARY KEY,
            id_execucao INT NOT NULL,
            id_pergunta INT DEFAULT NULL,
            id_pergunta_pai INT DEFAULT NULL,
            pergunta_texto VARCHAR(255) NOT NULL,
            resposta VARCHAR(255) DEFAULT NULL,
            foto_resposta VARCHAR(255) DEFAULT NULL,
            resposta_esperada VARCHAR(20) DEFAULT NULL,
            conforme TINYINT(1) DEFAULT NULL,
            INDEX idx_resp_execucao (id_execucao)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
    axion_garantir_colunas($pdo, 'Checklist_Respostas', [
        'foto_resposta' => "VARCHAR(255) DEFAULT NULL AFTER resposta",
    ]);
    // Subperguntas de texto já existentes passam a aceitar foto da avaria por padrão
    $pdo->exec("UPDATE Checklist_Perguntas SET permite_foto = 1 WHERE id_pergunta_pai IS NOT NULL AND tipo = 'texto' AND permite_foto = 0");
    // 7. Locações: o cliente pede um veículo disponível; admin/supervisor aprova e depois registra a devolução.
    //    status: pendente | ativa (aprovada, carro com o cliente) | recusada | cancelada | devolvida
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS Locacoes (
            id_locacao INT AUTO_INCREMENT PRIMARY KEY,
            id_veiculo INT NOT NULL,
            id_cliente INT NOT NULL,
            data_retirada DATE NOT NULL,
            data_devolucao DATE NOT NULL,
            observacao VARCHAR(255) DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pendente',
            motivo_recusa VARCHAR(255) DEFAULT NULL,
            avaliado_por INT DEFAULT NULL,
            avaliado_em DATETIME DEFAULT NULL,
            devolvido_em DATETIME DEFAULT NULL,
            km_devolucao INT DEFAULT NULL,
            recebido_por INT DEFAULT NULL,
            criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_loc_cliente (id_cliente),
            INDEX idx_loc_veiculo (id_veiculo),
            INDEX idx_loc_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // 8. Checklist padrão das locações: itens que um cliente leigo consegue conferir sozinho
    //    (resumo da lataria, vidros, pneus, luzes, interior, painel, itens obrigatórios e documento)
    if (!(int)$pdo->query("SELECT COUNT(*) FROM Checklists WHERE categoria = 'locacao'")->fetchColumn()) {
        $pdo->prepare("INSERT INTO Checklists (id_criador, titulo, categoria, descricao, ativo, status_aprovacao)
                       VALUES (NULL, 'Vistoria de locação', 'locacao', 'Conferência do veículo na retirada e na devolução da locação, feita pelo cliente com o supervisor como testemunha', 1, 'aprovado')")
            ->execute();
        $idChk = (int)$pdo->lastInsertId();
        $insP = $pdo->prepare("INSERT INTO Checklist_Perguntas (id_checklist, categoria, id_pergunta_pai, condicao_pai, ordem, texto, tipo, obrigatorio, resposta_esperada, orientacao)
                               VALUES (:chk, :cat, :pai, :cond, :ordem, :texto, :tipo, :obr, :esp, :ori)");
        $itens = [
            ['A lataria está sem riscos, amassados ou batidas?', 'estetico', 'sim_nao', 'sim', 'Dê uma volta no carro olhando portas, para-choques, capô e teto.',
                ['Onde está o dano e como ele é?', 'nao']],
            ['Vidros, para-brisa e retrovisores estão inteiros, sem trincas?', 'estetico', 'sim_nao', 'sim', null, ['Qual vidro ou retrovisor está danificado?', 'nao']],
            ['Os pneus estão cheios e sem cortes ou bolhas aparentes?', 'mecanico', 'sim_nao', 'sim', 'Olhe os quatro pneus e o estepe.', null],
            ['Faróis, lanternas e setas acendem normalmente?', 'eletrico', 'sim_nao', 'sim', 'Peça para alguém conferir as luzes de trás.', null],
            ['O interior está limpo, sem manchas ou rasgos nos bancos?', 'estetico', 'sim_nao', 'sim', null, ['O que encontrou no interior?', 'nao']],
            ['O painel liga sem nenhuma luz de alerta acesa (motor, óleo, freio)?', 'eletrico', 'sim_nao', 'sim', 'Com o carro ligado, as luzes de alerta devem apagar em poucos segundos.', null],
            ['Estepe, macaco, chave de roda e triângulo estão no carro?', 'seguranca', 'sim_nao', 'sim', 'Normalmente ficam no porta-malas.', null],
            ['O documento do veículo (CRLV) está no carro ou disponível no celular?', 'pre_viagem', 'sim_nao', 'sim', null, null],
            ['Nível de combustível', 'mecanico', 'texto', null, 'Ex.: reserva, 1/4, 1/2, 3/4 ou cheio.', null],
        ];
        $ordem = 1;
        foreach ($itens as [$texto, $catItem, $tipo, $esp, $ori, $sub]) {
            $insP->execute([':chk' => $idChk, ':cat' => $catItem, ':pai' => null, ':cond' => null, ':ordem' => $ordem++, ':texto' => $texto,
                            ':tipo' => $tipo, ':obr' => 1, ':esp' => $esp, ':ori' => $ori]);
            if ($sub) {
                $idPai = (int)$pdo->lastInsertId();
                $insP->execute([':chk' => $idChk, ':cat' => null, ':pai' => $idPai, ':cond' => $sub[1], ':ordem' => $ordem++, ':texto' => $sub[0],
                                ':tipo' => 'texto', ':obr' => 1, ':esp' => null, ':ori' => null]);
            }
        }
    }

    // Migração automática para modelos já criados anteriormente:
    // Subperguntas não possuem categoria própria (herdam o contexto da pergunta-mãe)
    $pdo->exec("UPDATE Checklist_Perguntas SET categoria = NULL WHERE id_pergunta_pai IS NOT NULL AND categoria IS NOT NULL");
    // Perguntas principais sem categoria recebem classificação inteligente pelo assunto da pergunta ou do modelo original
    $pdo->exec("
        UPDATE Checklist_Perguntas p
        LEFT JOIN Checklists c ON c.id_checklist = p.id_checklist
        SET p.categoria = CASE
            WHEN p.texto REGEXP 'lataria|pintura|riscos|amassados|limp|interior|bancos|estétic|estetic|vidro|retrovisor|cabine' THEN 'estetico'
            WHEN p.texto REGEXP 'farol|faróis|farois|lanterna|seta|luz|painel|bateria|elétric|eletric|ar-condicionado|câmera|camera|giroflex|rastreador' THEN 'eletrico'
            WHEN p.texto REGEXP 'freio|extintor|triângulo|triangulo|macaco|cinto|segurança|seguranca|epi|amarração|amarracao|emergência' THEN 'seguranca'
            WHEN p.texto REGEXP 'documento|crlv|cnh|rota|viagem|observações complementares' THEN 'pre_viagem'
            WHEN p.texto REGEXP 'pneu|óleo|oleo|motor|quilometragem|odômetro|odometro|km|mecânic|mecanico|suspensão|direção|combustível|vazamento' THEN 'mecanico'
            WHEN c.categoria IN ('eletrico', 'mecanico', 'estetico', 'seguranca', 'pre_viagem', 'outros') THEN c.categoria
            ELSE 'mecanico'
        END
        WHERE p.id_pergunta_pai IS NULL AND (p.categoria IS NULL OR p.categoria = '' OR p.categoria = 'locacao')
    ");

    // Só depois de garantir que a tabela existe (num banco novo ela ainda não existia aqui)
    $pdo->exec("UPDATE Checklist_Respostas r JOIN Checklist_Perguntas p ON p.id_pergunta = r.id_pergunta SET r.resposta_esperada = NULL WHERE p.tipo <> 'sim_nao' AND r.resposta_esperada IS NOT NULL");

    // Migração automática dos checklists antigos por categoria para checklists operacionais de veículo (Multicategoria):
    // Como agora a categoria pertence a cada pergunta, os checklists antigos ("Estética e limpeza", "Segurança obrigatória",
    // "Sistema elétrico", "Inspeção mecânica", "Pré-viagem diária") passam a ter nomes operacionais de turno/contrato/frota
    // e perguntas de múltiplas categorias (elétrica, mecânica, estética, segurança e pré-viagem).
    $mapaRenomear = [
        'Pré-viagem diária'     => ['Checklist Turno 12H TABR', 'Vistoria operacional completa de troca de turno 12h (mecânica, elétrica, segurança e estética)'],
        'Inspeção mecânica'     => ['Checklist ADM Vale', 'Vistoria operacional de veículos a serviço do contrato ADM Vale'],
        'Sistema elétrico'      => ['Checklist Operacional Frota Pesada / Utilitários', 'Vistoria multicategoria para furgões, caminhões e ônibus da frota'],
        'Segurança obrigatória' => ['Checklist Pré-Turno Operacional (6H / 8H)', 'Inspeção completa do veículo antes do início da jornada diária'],
        'Estética e limpeza'    => ['Checklist de Liberação e Conservação Veicular', 'Verificação integrada de carroceria, cabine, pneus, luzes e equipamentos'],
    ];
    $stUpdChk = $pdo->prepare("UPDATE Checklists SET titulo = :novo, descricao = :desc, categoria = 'multicategoria' WHERE titulo = :antigo");
    foreach ($mapaRenomear as $antigo => [$novo, $desc]) {
        $stUpdChk->execute([':novo' => $novo, ':desc' => $desc, ':antigo' => $antigo]);
    }

    // Garante que cada um desses checklists operacionais tenha perguntas das diversas categorias do veículo
    $perguntasExtrasMulticategoria = [
        ['Checklist Turno 12H TABR', [
            ['Nível do óleo do motor e fluido de freio estão dentro do padrão?', 'mecanico', 'sim_nao', 'sim', 'Verificar com o veículo em local plano antes da partida.'],
            ['Extintor, triângulo, macaco, chave de roda e cintos estão em perfeitas condições?', 'seguranca', 'sim_nao', 'sim', 'Itens obrigatórios de segurança para o turno 12H.'],
            ['Lataria, para-brisa e retrovisores estão íntegros e sem novas avarias?', 'estetico', 'sim_nao', 'sim', 'Inspecionar visualmente toda a parte externa e cabine.'],
        ]],
        ['Checklist ADM Vale', [
            ['Faróis, lanternas, setas, luz de freio e sirene/luz de ré estão funcionando?', 'eletrico', 'sim_nao', 'sim', 'Exigência padrão de sinalização operacional ADM Vale.'],
            ['Cintos de segurança, extintor, cones e kit de emergência estão completos?', 'seguranca', 'sim_nao', 'sim', null],
            ['Lataria, vidros, limpeza interna e identificação visual do veículo estão conformes?', 'estetico', 'sim_nao', 'sim', null],
            ['CRLV do veículo e autorização de tráfego estão disponíveis no veículo?', 'pre_viagem', 'sim_nao', 'sim', null],
        ]],
        ['Checklist Operacional Frota Pesada / Utilitários', [
            ['Pneus, estepe, suspensão e freios estão em condições seguras de rodagem?', 'mecanico', 'sim_nao', 'sim', null],
            ['Travas do compartimento de carga, cintos e equipamentos de segurança estão operantes?', 'seguranca', 'sim_nao', 'sim', null],
            ['Carroceria, portas traseiras/laterais e retrovisores estão sem avarias?', 'estetico', 'sim_nao', 'sim', null],
        ]],
        ['Checklist Pré-Turno Operacional (6H / 8H)', [
            ['Motor, freios, pneus e nível de fluidos estão sem vazamentos ou anomalias?', 'mecanico', 'sim_nao', 'sim', null],
            ['Faróis, setas, limpador de para-brisa e painel estão sem alertas?', 'eletrico', 'sim_nao', 'sim', null],
            ['Lataria, vidros e conservação interna da cabine estão em bom estado?', 'estetico', 'sim_nao', 'sim', null],
        ]],
        ['Checklist de Liberação e Conservação Veicular', [
            ['Pneus estão calibrados e o motor funciona sem ruídos ou vazamentos?', 'mecanico', 'sim_nao', 'sim', null],
            ['Sistema elétrico (faróis, setas, buzina e painel) funciona normalmente?', 'eletrico', 'sim_nao', 'sim', null],
            ['Itens de segurança obrigatórios (estepe, triângulo, macaco e cintos) estão presentes?', 'seguranca', 'sim_nao', 'sim', null],
        ]],
    ];
    $stBuscaChk = $pdo->prepare("SELECT id_checklist FROM Checklists WHERE titulo = :t LIMIT 1");
    $stExistePerg = $pdo->prepare("SELECT COUNT(*) FROM Checklist_Perguntas WHERE id_checklist = :id AND texto = :txt");
    $stMaxOrdem = $pdo->prepare("SELECT COALESCE(MAX(ordem), 0) FROM Checklist_Perguntas WHERE id_checklist = :id");
    $stInsPergExtra = $pdo->prepare("INSERT INTO Checklist_Perguntas (id_checklist, categoria, id_pergunta_pai, condicao_pai, ordem, texto, tipo, obrigatorio, resposta_esperada, orientacao)
                                     VALUES (:id, :cat, NULL, NULL, :ordem, :txt, :tipo, 1, :esp, :ori)");
    foreach ($perguntasExtrasMulticategoria as [$tituloChk, $novasPergs]) {
        $stBuscaChk->execute([':t' => $tituloChk]);
        $idC = (int)$stBuscaChk->fetchColumn();
        if (!$idC) continue;
        $stMaxOrdem->execute([':id' => $idC]);
        $ord = (int)$stMaxOrdem->fetchColumn() + 1;
        foreach ($novasPergs as [$txt, $cat, $tipo, $esp, $ori]) {
            $stExistePerg->execute([':id' => $idC, ':txt' => $txt]);
            if ((int)$stExistePerg->fetchColumn() === 0) {
                $stInsPergExtra->execute([':id' => $idC, ':cat' => $cat, ':ordem' => $ord++, ':txt' => $txt, ':tipo' => $tipo, ':esp' => $esp, ':ori' => $ori]);
            }
        }
    }
}

/** Adiciona colunas que ainda não existem (bancos criados por versões antigas do sistema). */
function axion_garantir_colunas(PDO $pdo, string $tabela, array $colunas): void {
    $existentes = $pdo->query("SHOW COLUMNS FROM `$tabela`")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($colunas as $col => $def) {
        if (!in_array($col, $existentes, true)) {
            $pdo->exec("ALTER TABLE `$tabela` ADD COLUMN `$col` $def");
        }
    }
}

/**
 * Cria apenas as 4 contas de acesso (senha mudar123), sem carros, checklists ou vistorias.
 * O motorista de teste já nasce vinculado ao supervisor de teste.
 */
/** Cria as 4 contas de acesso padrão (senha "mudar123" com password_hash) quando o banco nasce vazio. */
function axion_criar_contas_base(PDO $pdo): void {
    $hash = password_hash('mudar123', PASSWORD_DEFAULT);
    $contas = [
        ['Administrador', 'Axion', 'admin@axion.com',      '529.982.247-25', 'admin'],
        ['Supervisor',    'Axion', 'supervisor@axion.com', '111.444.777-35', 'supervisor'],
        ['Motorista',     'Axion', 'motorista@axion.com',  '390.533.447-05', 'motorista'],
        ['Cliente',       'Axion', 'cliente@axion.com',    '153.509.460-56', 'cliente'],
    ];
    $stmt = $pdo->prepare("
        INSERT IGNORE INTO Usuarios (nome, sobrenome, email, senha, cpf_matricula, perfil, status)
        VALUES (:nome, :sobrenome, :email, :senha, :cpf, :perfil, 'ativo')
    ");
    foreach ($contas as [$nome, $sobrenome, $email, $cpf, $perfil]) {
        $stmt->execute([
            ':nome' => "$nome $sobrenome", ':sobrenome' => $sobrenome, ':email' => $email,
            ':senha' => $hash, ':cpf' => $cpf, ':perfil' => $perfil,
        ]);
    }
    // Motorista e cliente precisam de CNH (o cliente aluga e conduz os veículos)
    $pdo->exec("UPDATE Usuarios SET cnh = IF(email = 'cliente@axion.com', '98765432111', '98765432100'), categoria_cnh = 'B', validade_cnh = DATE_ADD(CURDATE(), INTERVAL 5 YEAR)
                WHERE email IN ('motorista@axion.com', 'cliente@axion.com') AND (cnh IS NULL OR cnh = '')");
    $idSup = $pdo->query("SELECT id_usuario FROM Usuarios WHERE email = 'supervisor@axion.com'")->fetchColumn();
    if ($idSup) {
        $pdo->prepare("UPDATE Usuarios SET id_supervisor = :sup WHERE email IN ('motorista@axion.com', 'cliente@axion.com') AND id_supervisor IS NULL")
            ->execute([':sup' => $idSup]);
    }
}

/** Apaga TODOS os dados (carros, usuários, checklists, vistorias) e recria só as 4 contas de acesso. */
/** Remove todos os registros das tabelas operacionais (em ordem segura de chaves estrangeiras) e recria as 4 contas base. */
function axion_zerar_banco(PDO $pdo): void {
    axion_garantir_estrutura($pdo);
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
    foreach (['Locacoes', 'Checklist_Respostas', 'Checklist_Execucoes', 'Checklist_Perguntas', 'Checklists', 'Veiculos', 'Usuarios'] as $t) {
        $pdo->exec("TRUNCATE TABLE `$t`");
    }
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
    axion_criar_contas_base($pdo);
}

function axion_popular_banco(PDO $pdo, bool $forcarReset = false): array {
    axion_garantir_estrutura($pdo);

    if ($forcarReset) {
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
        $pdo->exec("TRUNCATE TABLE Checklist_Execucoes");
        $pdo->exec("TRUNCATE TABLE Checklist_Perguntas");
        $pdo->exec("TRUNCATE TABLE Checklists");
        $pdo->exec("TRUNCATE TABLE Veiculos");
        $pdo->exec("TRUNCATE TABLE Usuarios");
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
    } else {
        $totalUsuarios = (int)$pdo->query("SELECT COUNT(*) FROM Usuarios")->fetchColumn();
        $totalVeiculos = (int)$pdo->query("SELECT COUNT(*) FROM Veiculos")->fetchColumn();
        if ($totalUsuarios >= 360 && $totalVeiculos >= 200) {
            return [
                'status' => 'ja_populado',
                'usuarios' => $totalUsuarios,
                'veiculos' => $totalVeiculos
            ];
        }
        // Limpa para garantir exatamente os quantitativos pedidos pelo professor sem duplicatas
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
        $pdo->exec("TRUNCATE TABLE Checklist_Execucoes");
        $pdo->exec("TRUNCATE TABLE Checklist_Perguntas");
        $pdo->exec("TRUNCATE TABLE Checklists");
        $pdo->exec("TRUNCATE TABLE Veiculos");
        $pdo->exec("TRUNCATE TABLE Usuarios");
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
    }

    $senhaPadraoHash = password_hash('mudar123', PASSWORD_DEFAULT);

    $nomes = [
        'Carlos', 'Roberto', 'Marcos', 'Lucas', 'Gabriel', 'Rafael', 'Daniel', 'Marcelo', 'Bruno', 'Eduardo',
        'Felipe', 'Guilherme', 'Rodrigo', 'Gustavo', 'André', 'Fernando', 'Leandro', 'Diego', 'Tiago', 'Leonardo',
        'Ana', 'Maria', 'Juliana', 'Fernanda', 'Patrícia', 'Camila', 'Aline', 'Bruna', 'Letícia', 'Vanessa',
        'Amanda', 'Mariana', 'Beatriz', 'Larissa', 'Natália', 'Carolina', 'Gabriela', 'Renata', 'Tatiane', 'Priscila'
    ];
    $sobrenomes = [
        'Silva', 'Santos', 'Oliveira', 'Souza', 'Rodrigues', 'Ferreira', 'Alves', 'Pereira', 'Lima', 'Gomes',
        'Costa', 'Ribeiro', 'Martins', 'Carvalho', 'Almeida', 'Lopes', 'Soares', 'Fernandes', 'Vieira', 'Barbosa',
        'Rocha', 'Dias', 'Nascimento', 'Andrade', 'Moreira', 'Nunes', 'Marques', 'Machado', 'Mendes', 'Freitas'
    ];
    $cidades = [
        ['cep' => '29010-001', 'logradouro' => 'Av. Jerônimo Monteiro', 'bairro' => 'Centro', 'cidade' => 'Vitória', 'uf' => 'ES', 'ddd' => '27'],
        ['cep' => '29100-010', 'logradouro' => 'Av. Champagnat', 'bairro' => 'Praia da Costa', 'cidade' => 'Vila Velha', 'uf' => 'ES', 'ddd' => '27'],
        ['cep' => '29160-790', 'logradouro' => 'Av. Eldes Scherrer Souza', 'bairro' => 'Parque Residencial Laranjeiras', 'cidade' => 'Serra', 'uf' => 'ES', 'ddd' => '27'],
        ['cep' => '29146-330', 'logradouro' => 'Av. Expedito Garcia', 'bairro' => 'Campo Grande', 'cidade' => 'Cariacica', 'uf' => 'ES', 'ddd' => '27'],
        ['cep' => '01310-100', 'logradouro' => 'Av. Paulista', 'bairro' => 'Bela Vista', 'cidade' => 'São Paulo', 'uf' => 'SP', 'ddd' => '11'],
        ['cep' => '20040-002', 'logradouro' => 'Av. Rio Branco', 'bairro' => 'Centro', 'cidade' => 'Rio de Janeiro', 'uf' => 'RJ', 'ddd' => '21'],
        ['cep' => '30140-071', 'logradouro' => 'Av. Brasil', 'bairro' => 'Funcionários', 'cidade' => 'Belo Horizonte', 'uf' => 'MG', 'ddd' => '31'],
        ['cep' => '80010-010', 'logradouro' => 'Rua XV de Novembro', 'bairro' => 'Centro', 'cidade' => 'Curitiba', 'uf' => 'PR', 'ddd' => '41']
    ];
    $categoriasCnh = ['B', 'C', 'D', 'E', 'AB', 'AC', 'AD', 'AE', 'A'];
    $generos = ['Masculino', 'Feminino'];

    $pdo->beginTransaction();

    $stmtUser = $pdo->prepare("
        INSERT INTO Usuarios (
            nome, sobrenome, email, senha, cpf_matricula, perfil,
            data_nascimento, genero, cnh, validade_cnh, categoria_cnh,
            cep, logradouro, numero, bairro, cidade, estado, telefone, status
        ) VALUES (
            :nome, :sobrenome, :email, :senha, :cpf, :perfil,
            :dt_nasc, :genero, :cnh, :val_cnh, :cat_cnh,
            :cep, :logradouro, :numero, :bairro, :cidade, :estado, :telefone, 'ativo'
        )
    ");

    $seedIndex = 100000001;
    $inserirUsuario = function (
        string $perfil,
        int $indicePerfil,
        ?string $emailFixo = null,
        ?string $nomeFixo = null,
        ?string $sobrenomeFixo = null
    ) use (
        $stmtUser, $senhaPadraoHash, $nomes, $sobrenomes, $cidades, $categoriasCnh, $generos, &$seedIndex
    ) {
        $nIdx = ($seedIndex * 7 + $indicePerfil) % count($nomes);
        $sIdx1 = ($seedIndex * 11 + $indicePerfil) % count($sobrenomes);
        $sIdx2 = ($seedIndex * 17 + $indicePerfil + 3) % count($sobrenomes);

        $primeiroNome = $nomeFixo ?? $nomes[$nIdx];
        $sobrenome = $sobrenomeFixo ?? ($sobrenomes[$sIdx1] . ' ' . $sobrenomes[$sIdx2]);
        $nomeCompleto = trim($primeiroNome . ' ' . $sobrenome);

        $cpf = axion_formatar_cpf_ApenasDigitosParaMascara((string)$seedIndex);
        $seedIndex++;

        $email = $emailFixo ?? strtolower(
            preg_replace('/[^a-zA-Z]/', '', iconv('UTF-8', 'ASCII//TRANSLIT', $primeiroNome))
            . '.' . $perfil . $indicePerfil . '@axionfrota.com.br'
        );

        $loc = $cidades[$indicePerfil % count($cidades)];
        $anoNasc = 1968 + ($indicePerfil % 34);
        $mesNasc = str_pad((string)(($indicePerfil % 12) + 1), 2, '0', STR_PAD_LEFT);
        $diaNasc = str_pad((string)(($indicePerfil % 27) + 1), 2, '0', STR_PAD_LEFT);
        $dtNasc = "$anoNasc-$mesNasc-$diaNasc";

        $genero = ($nIdx >= 20) ? 'Feminino' : 'Masculino';
        $cnh = str_pad((string)(41000000000 + $seedIndex * 13), 11, '0', STR_PAD_LEFT);
        $valCnh = (2027 + ($indicePerfil % 5)) . '-' . $mesNasc . '-' . $diaNasc;
        $catCnh = ($perfil === 'motorista')
            ? $categoriasCnh[$indicePerfil % 6] // prioriza B, C, D, E, AB, AC, AD, AE
            : $categoriasCnh[$indicePerfil % count($categoriasCnh)];

        $numero = (string)(100 + ($indicePerfil * 7) % 1800);
        $telefone = sprintf("(%s) 9%04d-%04d", $loc['ddd'], 8100 + ($indicePerfil % 1800), 1000 + (($indicePerfil * 37) % 8999));

        $stmtUser->execute([
            ':nome'       => $nomeCompleto,
            ':sobrenome'  => $sobrenome,
            ':email'      => $email,
            ':senha'      => $senhaPadraoHash,
            ':cpf'        => $cpf,
            ':perfil'     => $perfil,
            ':dt_nasc'    => $dtNasc,
            ':genero'     => $genero,
            ':cnh'        => $cnh,
            ':val_cnh'    => $valCnh,
            ':cat_cnh'    => $catCnh,
            ':cep'        => $loc['cep'],
            ':logradouro' => $loc['logradouro'],
            ':numero'     => $numero,
            ':bairro'     => $loc['bairro'],
            ':cidade'     => $loc['cidade'],
            ':estado'     => $loc['uf'],
            ':telefone'   => $telefone
        ]);
    };

    // 1. Admin (1 conta principal com privilégios máximos)
    $inserirUsuario('admin', 1, 'admin@axion.com', 'Administrador', 'Master Axion');

    // 2. Supervisores (exatamente 13 supervisores)
    for ($i = 1; $i <= 13; $i++) {
        $email = ($i === 1) ? 'supervisor@axion.com' : null;
        $nome = ($i === 1) ? 'Ricardo' : null;
        $sobre = ($i === 1) ? 'Almeida Supervisor' : null;
        $inserirUsuario('supervisor', $i, $email, $nome, $sobre);
    }

    // 3. Motoristas (exatamente 100 motoristas)
    for ($i = 1; $i <= 100; $i++) {
        $email = ($i === 1) ? 'motorista@axion.com' : null;
        $nome = ($i === 1) ? 'João' : null;
        $sobre = ($i === 1) ? 'Silva Motorista' : null;
        $inserirUsuario('motorista', $i, $email, $nome, $sobre);
    }

    // 4. Clientes (exatamente 250 clientes)
    for ($i = 1; $i <= 250; $i++) {
        $email = ($i === 1) ? 'cliente@axion.com' : null;
        $nome = ($i === 1) ? 'Fernanda' : null;
        $sobre = ($i === 1) ? 'Costa Cliente' : null;
        $inserirUsuario('cliente', $i, $email, $nome, $sobre);
    }

    // 5. Veículos (exatamente 200 carros/utilitários/caminhões)
    $modelosFrota = [
        ['Volkswagen', 'Gol 1.6 MSI'],
        ['Volkswagen', 'Saveiro Robust 1.6'],
        ['Volkswagen', 'Delivery 11.180'],
        ['Fiat', 'Strada Endurance 1.4'],
        ['Fiat', 'Fiorino Furgão 1.4'],
        ['Fiat', 'Mobi Like 1.0'],
        ['Fiat', 'Ducato Cargo 2.3'],
        ['Chevrolet', 'Onix Plus 1.0 Turbo'],
        ['Chevrolet', 'S10 Cabine Dupla 2.8'],
        ['Chevrolet', 'Montana 1.2 Turbo'],
        ['Toyota', 'Hilux SRV 4x4'],
        ['Toyota', 'Corolla XEi 2.0'],
        ['Renault', 'Master Furgão L2H2'],
        ['Renault', 'Kwid Zen 1.0'],
        ['Renault', 'Oroch Pro 1.6'],
        ['Mercedes-Benz', 'Sprinter 416 CDI'],
        ['Mercedes-Benz', 'Accelo 1016'],
        ['Volvo', 'FH 540 Globetrotter'],
        ['Volvo', 'VM 270 6x2'],
        ['Ford', 'Ranger XLS 2.0 Diesel'],
        ['Ford', 'Transit Furgão'],
        ['Hyundai', 'HB20 Sense 1.0'],
        ['Hyundai', 'HR 2.5 Diesel'],
        ['Jeep', 'Compass Longitude'],
        ['Peugeot', 'Partner Rapid 1.4']
    ];
    $cores = ['Branco', 'Prata', 'Preto', 'Cinza', 'Azul', 'Vermelho'];
    $statusVeiculos = ['ativo', 'ativo', 'ativo', 'em_rota', 'manutencao'];
    $letras = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    $stmtVeiculo = $pdo->prepare("
        INSERT INTO Veiculos (
            placa, marca, modelo, marca_modelo, ano, cor, km_rodado, renavam, chassi, status
        ) VALUES (
            :placa, :marca, :modelo, :marca_modelo, :ano, :cor, :km, :renavam, :chassi, :status
        )
    ");

    $placasGeradas = [];
    for ($v = 1; $v <= 200; $v++) {
        $par = $modelosFrota[($v - 1) % count($modelosFrota)];
        $marca = $par[0];
        $modelo = $par[1];
        $marcaModelo = "$marca $modelo";
        $ano = 2017 + ($v % 9);
        $cor = $cores[$v % count($cores)];
        $km = 12500 + ($v * 1430);
        $renavam = str_pad((string)(10000000000 + $v * 98765), 11, '0', STR_PAD_LEFT);

        $l1 = $letras[($v * 3) % strlen($letras)];
        $l2 = $letras[($v * 5 + 1) % strlen($letras)];
        $l3 = $letras[($v * 7 + 2) % strlen($letras)];
        $n1 = $v % 10;
        $l4 = $letras[($v * 11 + 4) % strlen($letras)];
        $n23 = str_pad((string)(($v * 13) % 100), 2, '0', STR_PAD_LEFT);
        $placa = ($v === 1) ? 'ABC1D23' : "{$l1}{$l2}{$l3}{$n1}{$l4}{$n23}";
        $placasGeradas[$v] = $placa;

        $chassi = sprintf("9BWZZZ377%s%s%06d", $l1, $l2, $v);
        $status = $statusVeiculos[$v % count($statusVeiculos)];

        $stmtVeiculo->execute([
            ':placa'        => $placa,
            ':marca'        => $marca,
            ':modelo'       => $modelo,
            ':marca_modelo' => $marcaModelo,
            ':ano'          => $ano,
            ':cor'          => $cor,
            ':km'           => $km,
            ':renavam'      => $renavam,
            ':chassi'       => $chassi,
            ':status'       => $status
        ]);
    }

    // 6. Modelos de Checklists (20 modelos variados + perguntas e subperguntas)
    $modelosChecklist = [
        ['Vistoria Diária de Segurança Elétrica', 'eletrico', 'Inspeção completa de faróis, setas, bateria, alternador e painel'],
        ['Checklist Mecânico de Troca de Turno', 'mecanico', 'Verificação de óleo, fluido de freio, arrefecimento e correias'],
        ['Inspeção Estética e Lataria pré-Locação', 'estetico', 'Registro de avarias externas, pintura, para-choques e vidros'],
        ['Vistoria de Pneus, Estepe e Suspensão', 'mecanico', 'Calibragem, sulco dos pneus, amortecedores e alinhamento'],
        ['Checklist de Saída para Viagem Longa', 'pre_viagem', 'Conferência de itens obrigatórios, triângulo, macaco e documentação'],
        ['Inspeção de Sistema de Freios e ABS', 'seguranca', 'Teste de pastilhas, discos, freio de estacionamento e sensores'],
        ['Checklist de Higienização e Cabine', 'estetico', 'Limpeza interna, bancos, ar-condicionado e filtros de cabine'],
        ['Vistoria de Retorno de Rota / Pós-Viagem', 'pre_viagem', 'Leitura de odômetro, consumo, ocorrências e estado geral'],
        ['Inspeção Elétrica de Iluminação Auxiliar e Giroflex', 'eletrico', 'Sinalizadores, luz de ré, luz de freio e farol de neblina'],
        ['Checklist de Transporte de Carga e Amarração', 'seguranca', 'Cintas, catracas, trava de baú, assoalho e vedação'],
        ['Auditoria de Equipamentos de Emergência e EPI', 'seguranca', 'Extintor, cones, colete refletivo, luvas e kit primeiros socorros'],
        ['Vistoria de Ar-Condicionado e Climatização', 'eletrico', 'Eficiência térmica, ruídos do compressor e ventilação'],
        ['Checklist Preventivo de Motor e Transmissão', 'mecanico', 'Vazamentos, ruídos anômalos, embreagem e câmbio'],
        ['Termo de Entrega de Veículo ao Cliente', 'estetico', 'Conferência conjunta de combustível, acessórios e estado da carroceria'],
        ['Termo de Devolução de Veículo pelo Cliente', 'estetico', 'Vistoria comparativa de devolução, km percorrido e avarias'],
        ['Checklist de Rastreador, Telemetria e Câmeras', 'eletrico', 'Sinal GPS, câmera de ré, sensor de fadiga e botão de pânico'],
        ['Inspeção de Direção Hidráulica/Elétrica', 'mecanico', 'Folgas no volante, nível de fluido e resposta da caixa de direção'],
        ['Checklist Semanal de Frotas Leves', 'outros', 'Revisão rápida de rotina para veículos administrativos e comerciais'],
        ['Checklist Semanal de Utilitários e Furgões', 'mecanico', 'Revisão estrutural de portas traseiras, corrediças e suspensão de carga'],
        ['Auditoria Mensal de Conformidade do Supervisor', 'seguranca', 'Verificação integrada de licenciamento, CNH do condutor e estado técnico']
    ];

    $stmtChecklist = $pdo->prepare("
        INSERT INTO Checklists (id_criador, titulo, categoria, descricao, ativo)
        VALUES (:id_criador, :titulo, :categoria, :descricao, 1)
    ");

    $stmtPergunta = $pdo->prepare("
        INSERT INTO Checklist_Perguntas (
            id_checklist, categoria, id_pergunta_pai, condicao_pai, ordem, texto, tipo, obrigatorio, resposta_esperada, orientacao
        ) VALUES (
            :id_checklist, :categoria, :id_pai, :condicao, :ordem, :texto, :tipo, :obrigatorio, :esperada, :orientacao
        )
    ");

    foreach ($modelosChecklist as $idx => $mod) {
        $idCriador = ($idx % 13) + 2; // Supervisores (IDs 2 a 14)
        $stmtChecklist->execute([
            ':id_criador' => $idCriador,
            ':titulo'     => $mod[0],
            ':categoria'  => $mod[1],
            ':descricao'  => $mod[2]
        ]);
        $idCheck = (int)$pdo->lastInsertId();

        // Pergunta 1 (Categoria principal do modelo - Sim/Não com subpergunta condicional sem categoria própria)
        $stmtPergunta->execute([
            ':id_checklist' => $idCheck,
            ':categoria'    => $mod[1],
            ':id_pai'       => null,
            ':condicao'     => null,
            ':ordem'        => 1,
            ':texto'        => "Os itens principais de {$mod[1]} estão funcionando em perfeito estado?",
            ':tipo'         => 'sim_nao',
            ':obrigatorio'  => 1,
            ':esperada'     => 'sim',
            ':orientacao'   => 'Parar o veículo imediatamente e acionar a supervisão de manutenção.'
        ]);
        $idPergPai = (int)$pdo->lastInsertId();

        // Subpergunta 1.1 condicional (categoria NULL, pois pertence à Pergunta 1)
        $stmtPergunta->execute([
            ':id_checklist' => $idCheck,
            ':categoria'    => null,
            ':id_pai'       => $idPergPai,
            ':condicao'     => 'nao',
            ':ordem'        => 1,
            ':texto'        => 'Descreva qual componente apresentou falha ou avaria:',
            ':tipo'         => 'texto',
            ':obrigatorio'  => 1,
            ':esperada'     => null,
            ':orientacao'   => 'Anexar foto da avaria na tela de detalhes de não conformidade.'
        ]);

        // Pergunta 2 (Estético / Painel - Sim/Não)
        $stmtPergunta->execute([
            ':id_checklist' => $idCheck,
            ':categoria'    => 'estetico',
            ':id_pai'       => null,
            ':condicao'     => null,
            ':ordem'        => 2,
            ':texto'        => 'Há alguma avaria visual na lataria, vazamento ou alerta aceso no painel?',
            ':tipo'         => 'sim_nao',
            ':obrigatorio'  => 1,
            ':esperada'     => 'nao',
            ':orientacao'   => 'Registrar código de alerta do painel e comunicar o supervisor.'
        ]);

        // Pergunta 3 (Mecânico - Número - Quilometragem)
        $stmtPergunta->execute([
            ':id_checklist' => $idCheck,
            ':categoria'    => 'mecanico',
            ':id_pai'       => null,
            ':condicao'     => null,
            ':ordem'        => 3,
            ':texto'        => 'Informe a quilometragem atual registrada no odômetro (Km):',
            ':tipo'         => 'numero',
            ':obrigatorio'  => 1,
            ':esperada'     => null,
            ':orientacao'   => null
        ]);

        // Pergunta 4 (Segurança / Pré-viagem - Texto - Observações gerais)
        $stmtPergunta->execute([
            ':id_checklist' => $idCheck,
            ':categoria'    => 'seguranca',
            ':id_pai'       => null,
            ':condicao'     => null,
            ':ordem'        => 4,
            ':texto'        => 'Observações complementares da vistoria:',
            ':tipo'         => 'texto',
            ':obrigatorio'  => 0,
            ':esperada'     => null,
            ':orientacao'   => null
        ]);
    }

    // 7. Vistorias / Checklists Preenchidos (150 execuções para pesquisa e histórico rico)
    $stmtExec = $pdo->prepare("
        INSERT INTO Checklist_Execucoes (
            id_checklist, id_veiculo, placa_veiculo, id_motorista, nome_motorista,
            nome_vistoriador, data_vistoria, hora_vistoria, km_rodado, status_conformidade, observacoes
        ) VALUES (
            :id_checklist, :id_veiculo, :placa, :id_motorista, :nome_mot,
            :nome_vist, :data_vist, :hora_vist, :km, :status_conf, :obs
        )
    ");

    $observacoesExemplos = [
        'conforme'     => 'Veículo inspecionado e liberado sem pendências. Todos os itens em conformidade.',
        'nao_conforme' => 'Identificado desgaste acentuado / lâmpada queimada. Encaminhado para manutenção corretiva.',
        'pendente'     => 'Aguardando conferência final e assinatura do supervisor de turno.'
    ];

    for ($e = 1; $e <= 150; $e++) {
        $idCheck = (($e - 1) % 20) + 1;
        $idVeic = (($e * 3 - 2) % 200) + 1;
        $placa = $placasGeradas[$idVeic];
        $idMot = 15 + (($e - 1) % 100); // Motoristas têm IDs 15 a 114
        $nomeMot = $nomes[($e * 3) % count($nomes)] . ' ' . $sobrenomes[($e * 5) % count($sobrenomes)];
        $nomeVist = $nomes[($e * 7) % count($nomes)] . ' ' . $sobrenomes[($e * 2) % count($sobrenomes)] . ' (Supervisor)';

        $diasAtras = $e % 45;
        $dataVist = date('Y-m-d', strtotime("-{$diasAtras} days"));
        $horaVist = sprintf("%02d:%02d:00", 6 + ($e % 14), ($e * 7) % 60);
        $km = 15000 + ($idVeic * 1400) + ($e * 45);

        $statusConf = ($e % 7 === 0) ? 'nao_conforme' : (($e % 11 === 0) ? 'pendente' : 'conforme');
        $obs = $observacoesExemplos[$statusConf];

        $stmtExec->execute([
            ':id_checklist' => $idCheck,
            ':id_veiculo'   => $idVeic,
            ':placa'        => $placa,
            ':id_motorista' => $idMot,
            ':nome_mot'     => $nomeMot,
            ':nome_vist'    => $nomeVist,
            ':data_vist'    => $dataVist,
            ':hora_vist'    => $horaVist,
            ':km'           => $km,
            ':status_conf'  => $statusConf,
            ':obs'          => $obs
        ]);
    }

    $pdo->commit();

    return [
        'status'      => 'populado_com_sucesso',
        'admins'      => 1,
        'supervisores'=> 13,
        'motoristas'  => 100,
        'clientes'    => 250,
        'veiculos'    => 200,
        'checklists'  => 20,
        'execucoes'   => 150
    ];
}

// Chamado diretamente pelo navegador: só o ADMIN pode zerar a base (POST vindo do painel).
// A carga automática de dados fictícios foi desativada: a base começa vazia.
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'seed.php' && php_sapi_name() !== 'cli') {
    require_once __DIR__ . '/../backend/config/conexao_banco.php';
    require_once __DIR__ . '/../backend/compartilhado/autenticacao_sessao.php';
    axion_exigir_perfil(['admin']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'zerar') {
        axion_validar_csrf();
        axion_zerar_banco($pdo);
        // As contas foram recriadas: a sessão atual aponta para um id que não existe mais.
        $_SESSION = [];
        session_destroy();
        axion_redirecionar('frontend/paginas/autenticacao/login.html?info=banco_zerado');
    }
    axion_redirecionar('frontend/paginas/painel.php?aba=admin');
}
?>
