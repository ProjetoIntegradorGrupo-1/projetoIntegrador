<?php
/**
 * ============================================================================
 * backend/api/helpers.php — Constantes e Funções de Negócio da API
 * ============================================================================
 * O QUE CONCENTRA:
 *   Funções reutilizadas por mais de um módulo da API (evita duplicação de regras):
 *   - Permissões de gestão (quem pode editar quem — RN01)
 *   - Máquina de estados da assinatura dupla de vistorias (RN06)
 *   - Máquina de estados e próxima vistoria de locações (RN10)
 *   - Montagem da ficha completa de histórico do cliente
 *   - Geração de URLs autenticadas para fotos de usuários e veículos
 */

// Valores permitidos (whitelist) usados nas validações de veículos, perfis e checklists
const AXION_STATUS_VEICULO = ['ativo', 'em_rota', 'manutencao', 'locado'];
// Perfis que trabalham na operação (o cliente só aluga veículos e não vê dados administrativos)
const AXION_PERFIS_INTERNOS = ['admin', 'supervisor', 'motorista'];
const AXION_CATEGORIAS_CHECKLIST = ['eletrico', 'mecanico', 'estetico', 'seguranca', 'pre_viagem', 'locacao', 'outros'];

// Consulta reutilizável: lista apenas carros de locação ativos que NÃO possuem locação pendente/ativa
const AXION_SQL_VEICULOS_DISPONIVEIS = "SELECT v.id_veiculo, v.marca, v.modelo, v.marca_modelo, v.ano, v.cor, v.foto
    FROM Veiculos v
    WHERE v.status = 'ativo' AND v.finalidade = 'locacao'
      AND NOT EXISTS (SELECT 1 FROM Locacoes l WHERE l.id_veiculo = v.id_veiculo AND l.status IN ('pendente', 'ativa'))";

/** Termo de busca só com dígitos (para achar CPF/CNH digitados com ou sem máscara). */
function axion_digitos(string $s): string {
    return preg_replace('/\D/', '', $s);
}

function axion_buscar_usuario(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare("SELECT id_usuario, nome, perfil, id_supervisor, senha, email, cpf_matricula, status, cnh, validade_cnh FROM Usuarios WHERE id_usuario = :id LIMIT 1");
    $st->execute([':id' => $id]);
    $r = $st->fetch();
    return $r ?: null;
}

/**
 * Quem o usuário logado pode gerenciar (editar, excluir, redefinir senha).
 * Admin: todos. Supervisor: a si mesmo, clientes e os motoristas da própria equipe (ou sem supervisor).
 */
function axion_pode_gerenciar(array $eu, array $alvo): bool {
    if ($eu['perfil'] === 'admin') return true;
    if ($eu['perfil'] !== 'supervisor') return false;
    if ((int)$alvo['id_usuario'] === (int)$eu['id']) return true;
    if ($alvo['perfil'] === 'cliente') return true;
    if ($alvo['perfil'] === 'motorista') return empty($alvo['id_supervisor']) || (int)$alvo['id_supervisor'] === (int)$eu['id'];
    return false;
}

/**
 * Situação da vistoria no fluxo de solicitação de assinatura.
 * recusada | concluida | aguardando_vistoriador | aguardando_motorista | aguardando_assinaturas
 */
function axion_situacao(array $v): string {
    if (!empty($v['recusado_em'])) return 'recusada';
    $m = !empty($v['assinado_motorista_em']);
    $s = !empty($v['assinado_vistoriador_em']);
    if ($m && $s) return 'concluida';
    if ($m) return 'aguardando_vistoriador';
    if ($s) return 'aguardando_motorista';
    return 'aguardando_assinaturas';
}

/** Papel do usuário logado na vistoria: motorista, vistoriador ou null. */
function axion_papel(array $v, array $eu): ?string {
    if ((int)$v['id_motorista'] === $eu['id']) return 'motorista';
    if ((int)$v['id_vistoriador'] === $eu['id']) return 'vistoriador';
    return null;
}

/** Endereço da foto de perfil (o nome do arquivo muda a cada envio, então serve de versão para o cache). */
function axion_url_foto(int $id, ?string $arquivo): ?string {
    return $arquivo
        ? axion_base_url() . "backend/api/roteador.php?acao=foto_usuario&id=$id&v=" . rawurlencode(pathinfo($arquivo, PATHINFO_FILENAME))
        : null;
}

function axion_url_foto_veiculo(int $id, ?string $arquivo): ?string {
    return $arquivo
        ? axion_base_url() . "backend/api/roteador.php?acao=foto_veiculo&id=$id&v=" . rawurlencode(pathinfo($arquivo, PATHINFO_FILENAME))
        : null;
}

/** Supervisor só mexe nos modelos que ele mesmo criou; o admin mexe em todos. */
function axion_pode_gerir_checklist(PDO $pdo, array $eu, int $id): bool {
    if ($eu['perfil'] === 'admin') return true;
    $st = $pdo->prepare("SELECT id_criador FROM Checklists WHERE id_checklist = :id");
    $st->execute([':id' => $id]);
    return (int)$st->fetchColumn() === $eu['id'];
}

/** Quem registrou pode corrigir as respostas enquanto ninguém assinou e ela não foi recusada. */
function axion_vistoria_corrigivel(array $v, array $eu): bool {
    return !$v['recusado_em'] && !$v['assinado_motorista_em'] && !$v['assinado_vistoriador_em']
        && (int)$v['id_registrado_por'] === (int)$eu['id'];
}

/** Carrega uma vistoria verificando se o usuário pode vê-la/alterá-la. */
function axion_carregar_vistoria(PDO $pdo, array $eu, int $id): ?array {
    $st = $pdo->prepare("SELECT e.*, COALESCE(c.titulo, 'Checklist removido') AS checklist_titulo, c.categoria AS checklist_categoria,
                                (SELECT GROUP_CONCAT(DISTINCT p.categoria ORDER BY p.ordem SEPARATOR ',') FROM Checklist_Perguntas p WHERE p.id_checklist = e.id_checklist AND p.id_pergunta_pai IS NULL AND p.categoria IS NOT NULL) AS checklist_categorias,
                                v.marca_modelo, v.ano, v.cor
                         FROM Checklist_Execucoes e
                         LEFT JOIN Checklists c ON c.id_checklist = e.id_checklist
                         LEFT JOIN Veiculos v ON v.id_veiculo = e.id_veiculo
                         WHERE e.id_execucao = :id");
    $st->execute([':id' => $id]);
    $v = $st->fetch();
    if (!$v) return null;
    if (in_array($eu['perfil'], ['motorista', 'cliente'], true) && (int)$v['id_motorista'] !== $eu['id']) return null;
    return $v;
}

/** Locação aprovada (ativa), de qualquer cliente. */
function axion_locacao_ativa(PDO $pdo, int $idLocacao): ?array {
    $st = $pdo->prepare("SELECT * FROM Locacoes WHERE id_locacao = :id AND status = 'ativa'");
    $st->execute([':id' => $idLocacao]);
    return $st->fetch() ?: null;
}

/** A última vistoria deste tipo foi recusada? Então o supervisor refaz junto com o cliente. */
function axion_vistoria_locacao_recusada(PDO $pdo, array $loc, string $tipo): bool {
    $v = axion_vistorias_locacao($pdo, (int)$loc['id_locacao']);
    return $v[$tipo] && $v[$tipo]['situacao'] === 'recusada';
}

/** Locação aprovada (ativa) do próprio cliente. */
function axion_locacao_do_cliente(PDO $pdo, int $idCliente, int $idLocacao): ?array {
    $st = $pdo->prepare("SELECT * FROM Locacoes WHERE id_locacao = :id AND id_cliente = :c AND status = 'ativa'");
    $st->execute([':id' => $idLocacao, ':c' => $idCliente]);
    return $st->fetch() ?: null;
}

/** Vistoria mais recente de cada tipo (retirada e devolução) de uma locação, com a situação das assinaturas. */
function axion_vistorias_locacao(PDO $pdo, int $idLocacao): array {
    $st = $pdo->prepare("SELECT id_execucao, tipo_locacao, status_conformidade, km_rodado, enviado_manutencao, data_vistoria,
                                assinado_motorista_em, assinado_vistoriador_em, recusado_em, motivo_recusa, nome_vistoriador
                         FROM Checklist_Execucoes WHERE id_locacao = :l ORDER BY id_execucao DESC");
    $st->execute([':l' => $idLocacao]);
    $out = ['retirada' => null, 'devolucao' => null];
    foreach ($st->fetchAll() as $x) {
        $x['situacao'] = axion_situacao($x);
        $tipo = $x['tipo_locacao'];
        if (array_key_exists($tipo, $out) && $out[$tipo] === null) $out[$tipo] = $x;
    }
    return $out;
}

/** Qual vistoria o cliente pode fazer agora: retirada, devolução ou nenhuma (aguardando assinaturas). */
function axion_proxima_vistoria_locacao(PDO $pdo, array $loc): ?string {
    $v = axion_vistorias_locacao($pdo, (int)$loc['id_locacao']);
    $ret = $v['retirada'];
    if (!$ret || $ret['situacao'] === 'recusada') return 'retirada';
    if ($ret['situacao'] !== 'concluida') return null;
    $dev = $v['devolucao'];
    if (!$dev || $dev['situacao'] === 'recusada') return 'devolucao';
    return null;
}

/**
 * Fase da locação para a tela. Locação aprovada só fica "em andamento" depois da vistoria de retirada
 * assinada pelo cliente e pelo supervisor (testemunha).
 */
function axion_fase_locacao(array $l, ?array $vist = null): string {
    if ($l['status'] !== 'ativa') return $l['status'];
    $hoje = date('Y-m-d');
    $retiradaOk = $vist && $vist['retirada'] && $vist['retirada']['situacao'] === 'concluida';
    if (!$retiradaOk) return $l['data_retirada'] > $hoje ? 'aprovada' : 'aguardando_retirada';
    if ($l['data_devolucao'] < $hoje) return 'atrasada';
    return 'em_andamento';
}

/** Dias entre hoje e a data de devolução (negativo = atrasada). */
function axion_dias_para(string $data): int {
    return (int)floor((strtotime($data) - strtotime(date('Y-m-d'))) / 86400);
}

/** Ficha do cliente para o gestor: cadastro completo e histórico de locações e avarias. */
function axion_ficha_cliente(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare("SELECT u.id_usuario, u.nome, u.sobrenome, u.email, u.cpf_matricula, u.data_nascimento, u.genero, u.telefone,
                                u.cep, u.logradouro, u.numero, u.bairro, u.cidade, u.estado, u.cnh, u.categoria_cnh, u.validade_cnh,
                                u.status, u.foto, u.criado_em, s.nome AS supervisor_nome
                         FROM Usuarios u LEFT JOIN Usuarios s ON s.id_usuario = u.id_supervisor
                         WHERE u.id_usuario = :id AND u.perfil = 'cliente'");
    $st->execute([':id' => $id]);
    $c = $st->fetch();
    if (!$c) return null;
    $c['cpf_formatado'] = axion_formatar_cpf($c['cpf_matricula']);
    $c['foto_url'] = axion_url_foto((int)$c['id_usuario'], $c['foto']);
    unset($c['foto']);
    $stL = $pdo->prepare("SELECT l.id_locacao, l.data_retirada, l.data_devolucao, l.status, l.devolvido_em, v.placa, v.marca_modelo
                          FROM Locacoes l JOIN Veiculos v ON v.id_veiculo = l.id_veiculo
                          WHERE l.id_cliente = :id ORDER BY l.data_retirada DESC, l.id_locacao DESC");
    $stL->execute([':id' => $id]);
    $hist = [];
    $resumo = ['total' => 0, 'devolvidas' => 0, 'com_avaria' => 0, 'atrasos' => 0];
    foreach ($stL->fetchAll() as $l) {
        $vt = axion_vistorias_locacao($pdo, (int)$l['id_locacao']);
        $l['avaria_retirada'] = $vt['retirada'] && $vt['retirada']['status_conformidade'] === 'nao_conforme';
        $l['avaria_devolucao'] = $vt['devolucao'] && $vt['devolucao']['status_conformidade'] === 'nao_conforme';
        $l['id_vistoria_retirada'] = $vt['retirada']['id_execucao'] ?? null;
        $l['id_vistoria_devolucao'] = $vt['devolucao']['id_execucao'] ?? null;
        // Avaria que não existia na retirada é responsabilidade da locação
        $l['avaria_nova'] = $l['avaria_devolucao'] && !$l['avaria_retirada'];
        $l['devolveu_atrasado'] = $l['status'] === 'devolvida' && $l['devolvido_em'] && substr($l['devolvido_em'], 0, 10) > $l['data_devolucao'];
        if (in_array($l['status'], ['ativa', 'devolvida'], true)) $resumo['total']++;
        if ($l['status'] === 'devolvida') $resumo['devolvidas']++;
        if ($l['avaria_nova']) $resumo['com_avaria']++;
        if ($l['devolveu_atrasado']) $resumo['atrasos']++;
        $hist[] = $l;
    }
    $c['locacoes'] = $hist;
    $c['resumo'] = $resumo;
    return $c;
}
