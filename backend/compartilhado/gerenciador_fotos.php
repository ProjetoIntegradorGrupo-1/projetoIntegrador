<?php
/**
 * ============================================================================
 * backend/compartilhado/gerenciador_fotos.php — Upload e Leitura de Imagens
 * ============================================================================
 * QUANDO É CHAMADO:
 *   Usado no cadastro/edição de usuários e veículos e nos endpoints de foto da API.
 *
 * SEGURANÇA E ARMAZENAMENTO:
 *   - As fotos são salvas em disco (uploads/usuarios e uploads/veiculos) e não como BLOB no banco.
 *   - Valida tamanho máximo e o conteúdo real da imagem com getimagesize() (não confia na extensão).
 *   - Gera nomes aleatórios (random_bytes) e usa basename() ao ler/apagar para evitar Path Traversal.
 *   - As imagens só são entregues após autenticação via API (nunca expostas sem controle).
 */

// Mapeamento estrito entre tipo MIME real da imagem e extensão permitida
const AXION_FOTO_TIPOS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

/** Retorna o caminho físico absoluto da pasta raiz do projeto. */
function axion_raiz_projeto(): string {
    return defined('AXION_RAIZ') ? AXION_RAIZ : dirname(__DIR__, 2);
}

/** Define a pasta de destino das fotos conforme o tipo ('usuario' ou 'veiculo'). */
function axion_pasta_fotos(string $tipo): string {
    return axion_raiz_projeto() . '/uploads/' . ($tipo === 'veiculo' ? 'veiculos' : 'usuarios');
}

/**
 * Recebe uma imagem de $_FILES[$campo], valida tamanho e formato real, e salva em disco.
 * Retorna o nome gerado do arquivo, ou null se nenhum arquivo foi enviado.
 * Lança RuntimeException com mensagem amigável caso o arquivo seja inválido.
 */
function axion_receber_foto(string $campo, string $tipo, int $id, int $maxMb = 3): ?string {
    $arq = $_FILES[$campo] ?? null;
    if (!$arq || ($arq['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if ($arq['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Não foi possível receber a foto.');
    if ($arq['size'] > $maxMb * 1024 * 1024) throw new RuntimeException("A foto pode ter no máximo $maxMb MB.");

    // getimagesize() inspeciona o cabeçalho binário do arquivo para confirmar que é uma imagem real
    $info = @getimagesize($arq['tmp_name']);
    $ext = $info ? (AXION_FOTO_TIPOS[$info['mime']] ?? null) : null;
    if (!$ext) throw new RuntimeException('Envie uma foto em JPG, PNG ou WEBP.');

    $dir = axion_pasta_fotos($tipo);
    if (!is_dir($dir)) mkdir($dir, 0775, true);

    // Nome único vinculando o ID do registro + bytes aleatórios (também renova cache do navegador)
    $nome = $id . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (!move_uploaded_file($arq['tmp_name'], "$dir/$nome")) throw new RuntimeException('Não foi possível salvar a foto.');
    return $nome;
}

/** Remove do disco a foto anterior quando o usuário troca ou exclui a imagem. */
function axion_apagar_foto(string $tipo, ?string $arquivo): void {
    if (!$arquivo) return;
    // basename() impede que caminhos maliciosos como "../../" saiam da pasta de uploads
    $caminho = axion_pasta_fotos($tipo) . '/' . basename($arquivo);
    if (is_file($caminho)) @unlink($caminho);
}

/**
 * Localiza o arquivo físico da foto:
 * 1º procura em uploads/ (fotos enviadas pelo sistema);
 * 2º fallback em database/fotos_exemplo/ (fotos que acompanham o banco de demonstração).
 */
function axion_caminho_foto(string $pasta, string $arquivo): ?string {
    $nome = basename($arquivo);
    foreach ([$pasta, axion_raiz_projeto() . '/database/fotos_exemplo/' . basename($pasta)] as $dir) {
        if (is_file("$dir/$nome")) return "$dir/$nome";
    }
    return null;
}

/** Envia o binário da imagem ao navegador com cabeçalhos de tipo e cache privado (24h). */
function axion_servir_foto(string $tipo, ?string $arquivo): void {
    $caminho = $arquivo ? axion_caminho_foto(axion_pasta_fotos($tipo), $arquivo) : null;
    if (!$caminho) { http_response_code(404); exit; }
    $ext = strtolower(pathinfo($caminho, PATHINFO_EXTENSION));
    header('Content-Type: ' . (array_flip(AXION_FOTO_TIPOS)[$ext] ?? 'application/octet-stream'));
    header('Content-Length: ' . filesize($caminho));
    header('Cache-Control: private, max-age=86400');
    readfile($caminho);
    exit;
}
