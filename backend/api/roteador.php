<?php
/**
 * ============================================================================
 * backend/api/roteador.php — Front Controller / Roteador Único da API
 * ============================================================================
 * COMO FUNCIONA:
 *   Todas as requisições AJAX (fetch) e formulários de edição/exclusão apontam para:
 *     backend/api/roteador.php?acao=<nome_da_acao>
 *
 * POR QUE EXISTE:
 *   1. Centraliza o carregamento da conexão PDO, autenticação, fotos e helpers.
 *   2. Usa uma tabela explícita de rotas ($rotas) — funciona como lista branca
 *      (whitelist), impedindo inclusão arbitrária de arquivos (Local File Inclusion).
 *   3. Mantém cada domínio (usuários, veículos, checklists, vistorias, locações)
 *      isolado em seu próprio arquivo para facilitar manutenção e apresentação.
 */
require_once __DIR__ . '/../config/conexao_banco.php';
require_once __DIR__ . '/../compartilhado/autenticacao_sessao.php';
require_once __DIR__ . '/../compartilhado/gerenciador_fotos.php';
require_once __DIR__ . '/helpers.php';

// Lê o nome da ação enviada na URL (?acao=...) ou no corpo POST e detecta o verbo HTTP
$acao = $_REQUEST['acao'] ?? '';
$ehPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

// Tabela de roteamento: associa cada ação permitida ao arquivo de domínio responsável
$rotas = [
    // Painel, contexto de sessão e buscas
    'contexto'                => 'painel_e_busca.php',
    'buscar'                  => 'painel_e_busca.php',
    'dashboard'               => 'painel_e_busca.php',
    'listar_pessoas'          => 'painel_e_busca.php',

    // Usuários, perfil, senhas e aprovação de clientes
    'obter_usuario'           => 'usuarios.php',
    'salvar_edicao_usuario'   => 'usuarios.php',
    'excluir_usuario'         => 'usuarios.php',
    'meus_dados'              => 'usuarios.php',
    'salvar_foto_perfil'      => 'usuarios.php',
    'remover_foto_perfil'     => 'usuarios.php',
    'foto_usuario'            => 'usuarios.php',
    'trocar_senha'            => 'usuarios.php',
    'redefinir_senha'         => 'usuarios.php',
    'ficha_cliente'           => 'usuarios.php',
    'clientes_pendentes'      => 'usuarios.php',
    'aprovar_cliente'         => 'usuarios.php',
    'recusar_cliente'         => 'usuarios.php',

    // Veículos
    'obter_veiculo'           => 'veiculos.php',
    'salvar_edicao_veiculo'   => 'veiculos.php',
    'excluir_veiculo'         => 'veiculos.php',
    'salvar_foto_veiculo'     => 'veiculos.php',
    'foto_veiculo'            => 'veiculos.php',

    // Modelos de checklist
    'obter_checklist'         => 'checklists.php',
    'salvar_edicao_checklist' => 'checklists.php',
    'excluir_checklist'       => 'checklists.php',
    'aprovar_checklist'       => 'checklists.php',
    'rejeitar_checklist'      => 'checklists.php',

    // Execuções de vistoria
    'registrar_vistoria'      => 'vistorias.php',
    'salvar_nao_conformidade' => 'vistorias.php',
    'assinar_vistoria'        => 'vistorias.php',
    'recusar_vistoria'        => 'vistorias.php',
    'obter_vistoria'          => 'vistorias.php',
    'foto_vistoria'           => 'vistorias.php',
    'foto_resposta'           => 'vistorias.php',

    // Locações de veículos
    'locacao_veiculos'        => 'locacoes.php',
    'minhas_locacoes'         => 'locacoes.php',
    'solicitar_locacao'       => 'locacoes.php',
    'dados_vistoria_locacao'  => 'locacoes.php',
    'cancelar_locacao'        => 'locacoes.php',
    'listar_locacoes'         => 'locacoes.php',
    'aprovar_locacao'         => 'locacoes.php',
    'recusar_locacao'         => 'locacoes.php',
    'registrar_devolucao'     => 'locacoes.php',
    'cancelar_locacao_gestor' => 'locacoes.php',
];

// Despacha para o módulo correspondente; cada módulo encerra a resposta (JSON ou redirect)
if (isset($rotas[$acao])) {
    require __DIR__ . '/' . $rotas[$acao];
}

// Qualquer ação desconhecida ou método HTTP incompatível cai aqui com erro HTTP 400
axion_json(['sucesso' => false, 'erro' => 'Ação inválida.'], 400);
