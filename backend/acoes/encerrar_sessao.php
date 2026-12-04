<?php
/**
 * ============================================================================
 * backend/acoes/encerrar_sessao.php — Logout do Sistema
 * ============================================================================
 * CHAMADO POR:
 *   Botão "Sair" na barra superior do painel e das telas internas.
 *
 * O QUE FAZ:
 *   Limpa todos os dados guardados em $_SESSION, destrói a sessão no servidor
 *   e redireciona o navegador de volta para a tela de login.
 */
require_once __DIR__ . '/../compartilhado/autenticacao_sessao.php';

// Remove todas as variáveis de sessão da memória e encerra o arquivo de sessão no servidor
$_SESSION = [];
session_destroy();

axion_redirecionar('frontend/paginas/autenticacao/login.html');
