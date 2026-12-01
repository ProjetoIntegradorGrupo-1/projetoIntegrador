<?php
/**
 * backend/versao.php
 * Versão do sistema. Aparece na tela de login e no menu, para conferir se a instalação está atualizada.
 * Ao publicar uma versão nova no GitHub, aumente o número aqui e anote a mudança no README.
 *   1.0.0 - revisão geral (assinaturas, aprovação de checklists, fotos, CNH, identidade visual)
 *   1.1.0 - locação de veículos para clientes e vistorias de retirada/devolução
 *   1.2.0 - validações de dados (ano, datas, CNH, km, placa, chassi, checklists e locações)
 */
const AXION_VERSAO = '1.2.0';
const AXION_VERSAO_DATA = '2026-12-01';

// Aberto direto pelo navegador (tela de login): responde só o número da versão
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['versao' => AXION_VERSAO, 'data' => AXION_VERSAO_DATA]);
}
