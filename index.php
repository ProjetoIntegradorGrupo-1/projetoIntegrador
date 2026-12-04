<?php
/**
 * ============================================================================
 * index.php — Porta de entrada do Sistema Axion
 * ============================================================================
 * QUANDO É CHAMADO:
 *   Sempre que alguém acessa a pasta raiz (ex.: http://localhost/projetoIntegrador/).
 *
 * O QUE FAZ:
 *   Verifica se já existe uma sessão PHP ativa de usuário autenticado:
 *   - Se sim, leva direto para o painel principal (frontend/paginas/painel.php).
 *   - Se não, encaminha para a tela de login (frontend/paginas/autenticacao/login.html).
 */
require_once __DIR__ . '/backend/compartilhado/autenticacao_sessao.php';

// Se o usuário já fez login anteriormente nesta sessão, evita pedir senha de novo
if (axion_usuario_logado()) {
    axion_redirecionar('frontend/paginas/painel.php');
}

// Visitante não autenticado segue para a tela de login
axion_redirecionar('frontend/paginas/autenticacao/login.html');
