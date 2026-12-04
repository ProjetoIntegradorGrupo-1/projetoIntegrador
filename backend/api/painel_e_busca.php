<?php
/**
 * ============================================================================
 * backend/api/painel_e_busca.php — Contexto, Buscas Filtradas e Dashboard
 * ============================================================================
 * AÇÕES ATENDIDAS (via backend/api/roteador.php?acao=...):
 *   - contexto       : devolve dados da sessão, token CSRF e contadores de pendências
 *                      (chamado automaticamente por axion_comum.js em todas as telas HTML).
 *   - buscar         : pesquisa com filtros dinâmicos em veículos, usuários, checklists e vistorias,
 *                      respeitando o escopo de visibilidade de cada perfil (RN01/RN07).
 *   - dashboard      : agrega KPIs e séries de 14 dias para os gráficos Chart.js do painel.
 *   - listar_pessoas : carrega supervisores e motoristas ativos para selects dos formulários.
 */

// ----------------------------------------------------------------------------
// AÇÃO: contexto — Carregada no início de cada tela HTML pelo axion_comum.js
// ----------------------------------------------------------------------------
if ($acao === 'contexto') {
    $u = axion_exigir_perfil();
    $stF = $pdo->prepare("SELECT foto FROM Usuarios WHERE id_usuario = :id");
    $stF->execute([':id' => $u['id']]);
    $u['foto_url'] = axion_url_foto($u['id'], $stF->fetchColumn() ?: null);
    $extra = ['supervisor' => null];
    if (in_array($u['perfil'], ['motorista', 'cliente'], true)) {
        $st = $pdo->prepare("SELECT s.id_usuario, s.nome FROM Usuarios m JOIN Usuarios s ON s.id_usuario = m.id_supervisor WHERE m.id_usuario = :id");
        $st->execute([':id' => $u['id']]);
        $extra['supervisor'] = $st->fetch() ?: null;
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM Checklist_Execucoes WHERE recusado_em IS NULL AND
        ((id_motorista = :a AND assinado_motorista_em IS NULL) OR (id_vistoriador = :b AND assinado_vistoriador_em IS NULL))");
    $st->execute([':a' => $u['id'], ':b' => $u['id']]);
    $extra['pendencias'] = (int)$st->fetchColumn();
    // Para o admin, a pendência é aprovar os modelos de checklist enviados pelos supervisores
    if ($u['perfil'] === 'admin') {
        $extra['pendencias'] = (int)$pdo->query("SELECT COUNT(*) FROM Checklists WHERE status_aprovacao = 'pendente'")->fetchColumn();
    }
    $ehGestorCtx = in_array($u['perfil'], ['admin', 'supervisor'], true);
    $extra['locacoes_pendentes'] = $ehGestorCtx ? (int)$pdo->query("SELECT COUNT(*) FROM Locacoes WHERE status = 'pendente'")->fetchColumn() : 0;
    $extra['clientes_pendentes'] = $ehGestorCtx ? (int)$pdo->query("SELECT COUNT(*) FROM Usuarios WHERE perfil = 'cliente' AND status = 'pendente'")->fetchColumn() : 0;
    axion_json(['sucesso' => true, 'usuario' => $u, 'csrf' => axion_csrf_token()] + $extra);
}

// ----------------------------------------------------------------------------
// AÇÃO: buscar — Pesquisa filtrada nas tabelas do painel e nos seletores das telas
// ----------------------------------------------------------------------------
if ($acao === 'buscar') {
    $tipo = $_GET['tipo'] ?? 'veiculos';
    // Apenas gestores podem consultar a lista de usuários; demais buscas exigem perfil interno
    $u = axion_exigir_perfil($tipo === 'usuarios' ? ['admin', 'supervisor'] : AXION_PERFIS_INTERNOS);
    $termo = trim($_GET['q'] ?? '');
    $digitos = axion_digitos($termo);
    $filtroExtra = trim($_GET['filtro'] ?? '');
    // Limite protegido entre 10 e 250 registros para evitar sobrecarga na consulta
    $limite = min(250, max(10, (int)($_GET['limite'] ?? 100)));

    if ($tipo === 'veiculos') {
        $sql = "SELECT id_veiculo, placa, marca, modelo, marca_modelo, ano, cor, km_rodado, renavam, chassi, status, finalidade, foto
                FROM Veiculos WHERE 1=1";
        $params = [];
        // Motorista trabalha só com a frota da empresa; os carros de locação são do cliente
        $finalidade = $u['perfil'] === 'motorista' ? 'frota' : ($_GET['finalidade'] ?? '');
        if (in_array($finalidade, ['frota', 'locacao'], true)) {
            $sql .= " AND finalidade = :fin";
            $params[':fin'] = $finalidade;
        }
        if ($termo !== '') {
            $placaLimpa = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $termo));
            $sql .= " AND (placa LIKE :q OR placa LIKE :placa OR marca_modelo LIKE :q OR marca LIKE :q OR modelo LIKE :q OR cor LIKE :q OR renavam LIKE :q OR chassi LIKE :q)";
            $params[':q'] = "%$termo%";
            $params[':placa'] = "%$placaLimpa%";
        }
        if ($filtroExtra !== '') {
            $sql .= " AND status = :status";
            $params[':status'] = $filtroExtra;
        }
        $sql .= " ORDER BY id_veiculo DESC LIMIT $limite";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $dados = array_map(function ($r) {
            $r['foto_url'] = axion_url_foto_veiculo((int)$r['id_veiculo'], $r['foto']);
            unset($r['foto']);
            return $r;
        }, $stmt->fetchAll());
        axion_json(['sucesso' => true, 'dados' => $dados]);
    }

    if ($tipo === 'usuarios') {
        $sql = "SELECT u.id_usuario, u.nome, u.sobrenome, u.email, u.cpf_matricula, u.perfil, u.categoria_cnh, u.cnh, u.validade_cnh,
                       u.cep, u.logradouro, u.numero, u.bairro, u.cidade, u.estado, u.telefone, u.data_nascimento, u.genero, u.status,
                       u.id_supervisor, s.nome AS supervisor_nome, u.foto
                FROM Usuarios u LEFT JOIN Usuarios s ON s.id_usuario = u.id_supervisor
                WHERE 1=1";
        $params = [];
        if ($termo !== '') {
            $cond = "u.nome LIKE :q OR u.email LIKE :q OR u.cpf_matricula LIKE :q OR u.cidade LIKE :q OR u.telefone LIKE :q OR u.cnh LIKE :q";
            $params[':q'] = "%$termo%";
            // CPF salvo com máscara (000.000.000-00): compara também só os dígitos
            if (strlen($digitos) >= 3) {
                $cond .= " OR REPLACE(REPLACE(u.cpf_matricula, '.', ''), '-', '') LIKE :dig OR u.cnh LIKE :dig";
                $params[':dig'] = "%$digitos%";
            }
            $sql .= " AND ($cond)";
        }
        // Supervisor administra motoristas e clientes; contas de supervisor/admin ficam com o admin
        if ($u['perfil'] === 'supervisor') {
            $sql .= " AND u.perfil IN ('motorista', 'cliente')";
        }
        if ($filtroExtra === 'minha_equipe') {
            $sql .= " AND u.id_supervisor = :me";
            $params[':me'] = $u['id'];
        } elseif ($filtroExtra === 'inativo') {
            $sql .= " AND u.status <> 'ativo'";
        } elseif ($filtroExtra !== '') {
            $sql .= " AND u.perfil = :perfil";
            $params[':perfil'] = $filtroExtra;
        }
        $sql .= " ORDER BY FIELD(u.perfil, 'admin', 'supervisor', 'motorista', 'cliente'), u.nome ASC LIMIT $limite";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $dados = array_map(function ($r) {
            $r['foto_url'] = axion_url_foto((int)$r['id_usuario'], $r['foto']);
            unset($r['foto']);
            return $r;
        }, $stmt->fetchAll());
        axion_json(['sucesso' => true, 'dados' => $dados]);
    }

    if ($tipo === 'checklists') {
        $sql = "SELECT c.id_checklist, c.titulo, c.categoria, c.descricao, c.ativo, c.criado_em, c.id_criador, c.id_veiculo,
                       v.placa AS veiculo_placa, v.marca_modelo AS veiculo_modelo,
                       c.status_aprovacao, c.motivo_rejeicao, c.avaliado_em,
                       COALESCE(u.nome, 'Sistema Axion') AS criador_nome,
                       (SELECT GROUP_CONCAT(DISTINCT p.categoria ORDER BY p.ordem SEPARATOR ',') FROM Checklist_Perguntas p WHERE p.id_checklist = c.id_checklist AND p.id_pergunta_pai IS NULL AND p.categoria IS NOT NULL) AS categorias_perguntas,
                       (SELECT COUNT(*) FROM Checklist_Perguntas p WHERE p.id_checklist = c.id_checklist) AS total_perguntas,
                       (SELECT COUNT(*) FROM Checklist_Execucoes e WHERE e.id_checklist = c.id_checklist) AS total_execucoes
                FROM Checklists c
                LEFT JOIN Usuarios u ON u.id_usuario = c.id_criador
                LEFT JOIN Veiculos v ON v.id_veiculo = c.id_veiculo
                WHERE 1=1";
        $params = [];
        $idVeiculoFiltro = (int)($_GET['id_veiculo'] ?? 0);
        if ($idVeiculoFiltro > 0) {
            $sql .= " AND (c.id_veiculo = :id_veic OR c.id_veiculo IS NULL)";
            $params[':id_veic'] = $idVeiculoFiltro;
        }
        if ($termo !== '') {
            $sql .= " AND (c.titulo LIKE :q OR c.categoria LIKE :q OR c.descricao LIKE :q OR EXISTS (SELECT 1 FROM Checklist_Perguntas pq WHERE pq.id_checklist = c.id_checklist AND pq.categoria LIKE :q))";
            $params[':q'] = "%$termo%";
        }
        if (in_array($filtroExtra, ['pendente', 'rejeitado', 'aprovado'], true)) {
            $sql .= " AND c.status_aprovacao = :st";
            $params[':st'] = $filtroExtra;
        } elseif ($filtroExtra === 'meus') {
            $sql .= " AND c.id_criador = :meu";
            $params[':meu'] = $u['id'];
        } elseif ($filtroExtra !== '') {
            $sql .= " AND (EXISTS (SELECT 1 FROM Checklist_Perguntas pf WHERE pf.id_checklist = c.id_checklist AND pf.id_pergunta_pai IS NULL AND pf.categoria = :cat) OR c.categoria = :cat2)";
            $params[':cat'] = $filtroExtra;
            $params[':cat2'] = $filtroExtra;
        }
        // Quem não é admin só enxerga modelos aprovados (o supervisor vê também os que ele mesmo criou)
        if ($u['perfil'] === 'supervisor') {
            $sql .= " AND (c.status_aprovacao = 'aprovado' OR c.id_criador = :eu_criador)";
            $params[':eu_criador'] = $u['id'];
        } elseif ($u['perfil'] !== 'admin') {
            $sql .= " AND c.status_aprovacao = 'aprovado'";
        }
        if (!empty($_GET['somente_ativos'])) {
            $sql .= " AND c.ativo = 1 AND c.status_aprovacao = 'aprovado' AND EXISTS (SELECT 1 FROM Checklist_Perguntas p2 WHERE p2.id_checklist = c.id_checklist)";
        }
        $ordemVeiculo = $idVeiculoFiltro > 0 ? "(c.id_veiculo = $idVeiculoFiltro) DESC, " : "";
        $sql .= " ORDER BY {$ordemVeiculo}FIELD(c.status_aprovacao, 'pendente', 'rejeitado', 'aprovado'), c.ativo DESC, c.id_checklist ASC LIMIT $limite";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        axion_json(['sucesso' => true, 'dados' => $stmt->fetchAll()]);
    }

    if ($tipo === 'vistorias') {
        $sql = "SELECT e.id_execucao, e.id_checklist, e.placa_veiculo, e.nome_motorista, e.nome_vistoriador, e.data_vistoria,
                       e.hora_vistoria, e.km_rodado, e.status_conformidade, e.assinado_em, e.id_motorista, e.id_vistoriador,
                       e.assinado_motorista_em, e.assinado_vistoriador_em, e.recusado_em, e.id_locacao, e.tipo_locacao,
                       COALESCE(c.titulo, 'Checklist removido') AS checklist_titulo,
                       COALESCE(c.categoria, '-') AS checklist_categoria
                FROM Checklist_Execucoes e
                LEFT JOIN Checklists c ON c.id_checklist = e.id_checklist
                WHERE 1=1";
        $params = [];
        if ($u['perfil'] === 'motorista') {
            $sql .= " AND e.id_motorista = :me";
            $params[':me'] = $u['id'];
        }
        if ($termo !== '') {
            $sql .= " AND (e.placa_veiculo LIKE :q OR e.nome_motorista LIKE :q OR e.nome_vistoriador LIKE :q OR c.titulo LIKE :q OR e.observacoes LIKE :q)";
            $params[':q'] = "%$termo%";
        }
        if ($filtroExtra === 'pendente') {
            $sql .= " AND e.assinado_em IS NULL AND e.recusado_em IS NULL";
        } elseif ($filtroExtra === 'recusada') {
            $sql .= " AND e.recusado_em IS NOT NULL";
        } elseif ($filtroExtra === 'minhas_pendencias') {
            $sql .= " AND e.recusado_em IS NULL AND ((e.id_motorista = :p1 AND e.assinado_motorista_em IS NULL) OR (e.id_vistoriador = :p2 AND e.assinado_vistoriador_em IS NULL))";
            $params[':p1'] = $u['id'];
            $params[':p2'] = $u['id'];
        } elseif ($filtroExtra !== '') {
            $sql .= " AND e.status_conformidade = :st";
            $params[':st'] = $filtroExtra;
        }
        $sql .= " ORDER BY e.data_vistoria DESC, e.id_execucao DESC LIMIT $limite";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $dados = array_map(function ($v) use ($u) {
            $v['situacao'] = axion_situacao($v);
            $papel = axion_papel($v, $u);
            $v['minha_vez'] = $v['situacao'] !== 'recusada' && (
                ($papel === 'motorista' && empty($v['assinado_motorista_em'])) ||
                ($papel === 'vistoriador' && empty($v['assinado_vistoriador_em'])));
            return $v;
        }, $stmt->fetchAll());
        axion_json(['sucesso' => true, 'dados' => $dados]);
    }

    axion_json(['sucesso' => false, 'erro' => 'Tipo de busca inválido'], 400);
}

// ----------------------------------------------------------------------------
// AÇÃO: dashboard — Indicadores (KPIs) e dados dos gráficos filtrados por perfil
//   Admin: visão global | Supervisor: sua equipe | Motorista: apenas suas vistorias
// ----------------------------------------------------------------------------
if ($acao === 'dashboard') {
    $u = axion_exigir_perfil(AXION_PERFIS_INTERNOS);
    $p = $u['perfil'];
    $esc = '1=1';
    $par = [];
    if ($p === 'motorista') {
        $esc = 'e.id_motorista = :me';
        $par[':me'] = $u['id'];
    } elseif ($p === 'supervisor') {
        $esc = '(e.id_vistoriador = :me OR e.id_motorista IN (SELECT id_usuario FROM Usuarios WHERE id_supervisor = :me2))';
        $par[':me'] = $u['id'];
        $par[':me2'] = $u['id'];
    }
    $q = function (string $sql, array $extra = []) use ($pdo, $par) {
        $st = $pdo->prepare($sql);
        $st->execute($par + $extra);
        return $st;
    };

    $tot = $q("SELECT COUNT(*) AS total,
                      SUM(e.status_conformidade = 'conforme') AS conformes,
                      SUM(e.status_conformidade = 'nao_conforme') AS nao_conformes,
                      SUM(e.assinado_em IS NULL AND e.recusado_em IS NULL) AS aguardando,
                      SUM(e.recusado_em IS NOT NULL) AS recusadas,
                      SUM(e.data_vistoria >= CURDATE() - INTERVAL 29 DAY) AS ultimos30,
                      MAX(e.data_vistoria) AS ultima
               FROM Checklist_Execucoes e WHERE $esc")->fetch();

    $porDia = $q("SELECT e.data_vistoria AS dia, SUM(e.status_conformidade = 'conforme') AS c, SUM(e.status_conformidade = 'nao_conforme') AS n
                  FROM Checklist_Execucoes e WHERE $esc AND e.data_vistoria >= CURDATE() - INTERVAL 13 DAY GROUP BY e.data_vistoria")->fetchAll();
    $mapa = [];
    foreach ($porDia as $d) $mapa[$d['dia']] = $d;
    $serie = [];
    for ($i = 13; $i >= 0; $i--) {
        $dia = date('Y-m-d', strtotime("-$i day"));
        $serie[] = ['dia' => $dia, 'conforme' => (int)($mapa[$dia]['c'] ?? 0), 'nao_conforme' => (int)($mapa[$dia]['n'] ?? 0)];
    }

    $frota = $pdo->query("SELECT status, COUNT(*) AS qtd FROM Veiculos" . ($p === 'motorista' ? " WHERE finalidade = 'frota'" : '') . " GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);

    $dados = [
        'perfil' => $p,
        'vistorias' => array_map('intval', array_slice($tot, 0, 6)) + ['ultima' => $tot['ultima']],
        'por_dia' => $serie,
        'frota' => ['ativo' => (int)($frota['ativo'] ?? 0), 'em_rota' => (int)($frota['em_rota'] ?? 0), 'manutencao' => (int)($frota['manutencao'] ?? 0), 'locado' => (int)($frota['locado'] ?? 0)],
        'checklists_ativos' => (int)$pdo->query("SELECT COUNT(*) FROM Checklists WHERE ativo = 1")->fetchColumn(),
    ];
    $stPend = $pdo->prepare("SELECT COUNT(*) FROM Checklist_Execucoes WHERE recusado_em IS NULL AND
        ((id_motorista = :a AND assinado_motorista_em IS NULL) OR (id_vistoriador = :b AND assinado_vistoriador_em IS NULL))");
    $stPend->execute([':a' => $u['id'], ':b' => $u['id']]);
    $dados['minhas_pendencias'] = (int)$stPend->fetchColumn();
    if ($p === 'admin') {
        $dados['minhas_pendencias'] = (int)$pdo->query("SELECT COUNT(*) FROM Checklists WHERE status_aprovacao = 'pendente'")->fetchColumn();
    }

    if ($p === 'admin' || $p === 'supervisor') {
        $dados['locacoes'] = $pdo->query("SELECT SUM(status = 'pendente') AS pendentes, SUM(status = 'ativa') AS ativas,
                SUM(status = 'ativa' AND data_devolucao < CURDATE()) AS atrasadas FROM Locacoes")->fetch();
        $dados['locacoes'] = array_map('intval', $dados['locacoes']);
    }
    if ($p === 'supervisor') {
        $dados['por_motorista'] = $q("SELECT e.nome_motorista AS nome, SUM(e.status_conformidade = 'conforme') AS conforme, SUM(e.status_conformidade = 'nao_conforme') AS nao_conforme
            FROM Checklist_Execucoes e WHERE $esc AND e.data_vistoria >= CURDATE() - INTERVAL 29 DAY
            GROUP BY e.id_motorista, e.nome_motorista ORDER BY COUNT(*) DESC LIMIT 8")->fetchAll();
        $dados['top_avarias'] = $q("SELECT e.placa_veiculo AS placa, COUNT(*) AS qtd FROM Checklist_Execucoes e
            WHERE $esc AND e.status_conformidade = 'nao_conforme' AND e.data_vistoria >= CURDATE() - INTERVAL 89 DAY
            GROUP BY e.placa_veiculo ORDER BY qtd DESC LIMIT 5")->fetchAll();
    }
    if ($p === 'admin') {
        $dados['por_supervisor'] = $pdo->query("SELECT e.nome_vistoriador AS nome, SUM(e.status_conformidade = 'conforme') AS conforme, SUM(e.status_conformidade = 'nao_conforme') AS nao_conforme
            FROM Checklist_Execucoes e WHERE e.data_vistoria >= CURDATE() - INTERVAL 29 DAY
            GROUP BY e.id_vistoriador, e.nome_vistoriador ORDER BY COUNT(*) DESC LIMIT 8")->fetchAll();
        $dados['top_avarias'] = $pdo->query("SELECT e.placa_veiculo AS placa, COUNT(*) AS qtd FROM Checklist_Execucoes e
            WHERE e.status_conformidade = 'nao_conforme' AND e.data_vistoria >= CURDATE() - INTERVAL 89 DAY
            GROUP BY e.placa_veiculo ORDER BY qtd DESC LIMIT 5")->fetchAll();
        $dados['checklists_status'] = $pdo->query("SELECT status_aprovacao, COUNT(*) FROM Checklists GROUP BY status_aprovacao")->fetchAll(PDO::FETCH_KEY_PAIR);
        $dados['supervisores'] = $pdo->query("SELECT s.nome,
                (SELECT COUNT(*) FROM Usuarios m WHERE m.id_supervisor = s.id_usuario AND m.perfil = 'motorista' AND m.status = 'ativo') AS motoristas,
                (SELECT COUNT(*) FROM Checklist_Execucoes e WHERE e.id_vistoriador = s.id_usuario AND e.assinado_vistoriador_em IS NULL AND e.recusado_em IS NULL) AS pendentes,
                (SELECT COUNT(*) FROM Checklists c WHERE c.id_criador = s.id_usuario) AS checklists
            FROM Usuarios s WHERE s.perfil = 'supervisor' AND s.status = 'ativo' ORDER BY s.nome")->fetchAll();
        $dados['usuarios'] = $pdo->query("SELECT perfil, COUNT(*) FROM Usuarios WHERE status = 'ativo' GROUP BY perfil")->fetchAll(PDO::FETCH_KEY_PAIR);
        $dados['usuarios_inativos'] = (int)$pdo->query("SELECT COUNT(*) FROM Usuarios WHERE status <> 'ativo'")->fetchColumn();
    }
    if ($p === 'supervisor') {
        $st = $pdo->prepare("SELECT status_aprovacao, COUNT(*) FROM Checklists WHERE id_criador = :me GROUP BY status_aprovacao");
        $st->execute([':me' => $u['id']]);
        $dados['meus_checklists'] = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        $st = $pdo->prepare("SELECT id_usuario, nome, validade_cnh, categoria_cnh, foto,
                (SELECT MAX(data_vistoria) FROM Checklist_Execucoes x WHERE x.id_motorista = u.id_usuario) AS ultima_vistoria
            FROM Usuarios u WHERE u.id_supervisor = :me AND u.perfil = 'motorista' AND u.status = 'ativo' ORDER BY nome");
        $st->execute([':me' => $u['id']]);
        $dados['equipe'] = array_map(function ($r) {
            $r['foto_url'] = axion_url_foto((int)$r['id_usuario'], $r['foto']);
            unset($r['foto']);
            return $r;
        }, $st->fetchAll());
    }
    if ($p === 'motorista') {
        $st = $pdo->prepare("SELECT validade_cnh, categoria_cnh FROM Usuarios WHERE id_usuario = :me");
        $st->execute([':me' => $u['id']]);
        $dados['cnh'] = $st->fetch();
    }
    axion_json(['sucesso' => true, 'dados' => $dados]);
}

// 3. PESSOAS PARA A VISTORIA (motoristas e supervisores, com o vínculo motorista -> supervisor)
if ($acao === 'listar_pessoas') {
    $u = axion_exigir_perfil(['admin', 'supervisor', 'motorista']);
    $sup = $pdo->query("SELECT id_usuario, nome, perfil FROM Usuarios WHERE perfil = 'supervisor' AND status = 'ativo' ORDER BY nome")->fetchAll();
    $mot = [];
    if (axion_eh_gestor($u)) {
        $mot = $pdo->query("SELECT id_usuario, nome, categoria_cnh, id_supervisor FROM Usuarios WHERE perfil = 'motorista' AND status = 'ativo' ORDER BY nome")->fetchAll();
    }
    axion_json(['sucesso' => true, 'supervisores' => $sup, 'motoristas' => $mot]);
}
