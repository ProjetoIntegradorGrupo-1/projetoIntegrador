<?php
/**
 * ============================================================================
 * backend/config/conexao_banco.php — Conexão PDO com o MySQL
 * ============================================================================
 * QUANDO É CHAMADO:
 *   Incluído (require_once) no início de todos os scripts PHP que acessam o banco.
 *
 * O QUE FAZ:
 *   1. Define o fuso horário oficial de Brasília (America/Sao_Paulo).
 *   2. Carrega credenciais padrão do XAMPP (ou sobrescreve via config.local.php).
 *   3. Abre a conexão usando PDO com tratamento de exceções (ERRMODE_EXCEPTION).
 *   4. Garante que o banco "axion_db", as tabelas e as 4 contas de teste existam.
 *
 * RESULTADO:
 *   Disponibiliza a variável global $pdo pronta para Prepared Statements seguros.
 */

// Garante que datas, prazos de locação e saudações usem o horário de Brasília
date_default_timezone_set('America/Sao_Paulo');

// Caminho físico absoluto da raiz do projeto (evita quebra de caminhos relativos)
if (!defined('AXION_RAIZ')) {
    define('AXION_RAIZ', dirname(__DIR__, 2));
}

// Credenciais padrão do XAMPP (MySQL local)
$host    = 'localhost';
$porta   = 3306;
$dbname  = 'axion_db';
$usuario = 'root';
$senha   = '';

// Permite configurar outra porta/senha localmente sem subir credenciais para o Git
foreach ([AXION_RAIZ . '/config.local.php', __DIR__ . '/config.local.php'] as $arqConfigLocal) {
    if (is_file($arqConfigLocal)) {
        require $arqConfigLocal;
        break;
    }
}

// Carrega utilitários de criação automática das tabelas e validação de CPF
require_once AXION_RAIZ . '/database/seed.php';

try {
    // Conecta ao servidor MySQL (PDO com UTF-8 completo e retorno em array associativo)
    $pdo = new PDO("mysql:host=$host;port=$porta;charset=utf8mb4", $usuario, $senha, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);

    // Cria o banco na primeira execução caso ainda não exista e seleciona para uso
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `$dbname` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `$dbname`");

    // Sincroniza o fuso do MySQL com o do PHP para CURDATE()/NOW() baterem com o horário local
    $pdo->exec("SET time_zone = '" . date('P') . "'");

    // Cria/atualiza tabelas e colunas automaticamente (sem apagar dados já cadastrados)
    axion_garantir_estrutura($pdo);

    // Se o banco estiver completamente vazio, cria as 4 contas base (admin, supervisor, motorista, cliente)
    if ((int)$pdo->query("SELECT COUNT(*) FROM Usuarios")->fetchColumn() === 0) {
        axion_criar_contas_base($pdo);
    }
} catch (PDOException $e) {
    // Interrompe com HTTP 500 e escapa a mensagem com htmlspecialchars contra XSS
    http_response_code(500);
    die("Erro de conexão com o banco de dados: " . htmlspecialchars($e->getMessage()));
}
