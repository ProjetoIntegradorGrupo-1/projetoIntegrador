<?php
/**
 * ============================================================================
 * backend/acoes/solicitar_recuperacao_senha.php — Fluxo "Esqueci minha senha"
 * ============================================================================
 * CHAMADO POR:
 *   Formulário de frontend/paginas/autenticacao/recuperar_senha.html.
 *
 * REGRA DE NEGÓCIO (RN11):
 *   O sistema não envia e-mails reais. A senha é redefinida por um administrador ou
 *   supervisor diretamente na tela de edição do usuário (volta para a senha padrão).
 *   Por segurança, sempre retorna a mesma tela de confirmação para não revelar
 *   quais e-mails estão cadastrados no banco (evita enumeração de contas).
 */
require_once __DIR__ . '/../compartilhado/autenticacao_sessao.php';

axion_redirecionar('frontend/paginas/autenticacao/recuperar_senha.html?enviado=1');
