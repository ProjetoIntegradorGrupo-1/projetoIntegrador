<?php
/**
 * backend/validacao.php
 * Regras de validação usadas em todos os cadastros (veículos, usuários e checklists).
 * Cada função devolve null quando está tudo certo, ou a mensagem que a pessoa vai ver.
 * O navegador também valida, mas a regra que vale é esta (o formulário pode ser burlado).
 */

const AXION_ANO_MIN = 1980;
const AXION_KM_MAX = 3000000;           // nenhum veículo chega a 3 milhões de km
const AXION_KM_SALTO_MAX = 100000;      // entre duas vistorias, mais que isso é erro de digitação
const AXION_CATEGORIAS_CNH = ['A', 'B', 'C', 'D', 'E', 'AB', 'AC', 'AD', 'AE'];
const AXION_UFS = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR',
                   'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'];
const AXION_TIPOS_PERGUNTA = ['sim_nao', 'texto', 'numero', 'foto', 'texto_foto'];
const AXION_CATEGORIAS_CHECKLIST = ['eletrico', 'mecanico', 'estetico', 'seguranca', 'pre_viagem', 'locacao', 'outros'];

/** Ano de fabricação máximo: o ano atual (veículo ainda não fabricado não pode ser cadastrado). */
function axion_ano_max(): int {
    return (int)date('Y');
}

/** Data no formato AAAA-MM-DD e que existe no calendário (31/02 não passa). */
function axion_data_valida(?string $d): bool {
    if (!$d || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return false;
    [$a, $m, $dia] = array_map('intval', explode('-', $d));
    return checkdate($m, $dia, $a);
}

/** Idade completa em anos numa data (hoje, por padrão). */
function axion_idade(string $nascimento, ?string $em = null): int {
    return (new DateTime($nascimento))->diff(new DateTime($em ?? date('Y-m-d')))->y;
}

/** A CNH permite dirigir carro? (os veículos de locação são categoria B; C, D e E também dirigem carro) */
function axion_cnh_dirige_carro(?string $categoria): bool {
    return in_array(strtoupper((string)$categoria), ['B', 'C', 'D', 'E', 'AB', 'AC', 'AD', 'AE'], true);
}

/**
 * Veículo (cadastro e edição). $v: placa, marca, modelo, ano, cor, km, renavam, chassi.
 * $kmMinimo: o km não pode ficar abaixo do que já foi registrado nas vistorias (hodômetro não volta).
 */
function axion_validar_veiculo(array $v, int $kmMinimo = 0): ?string {
    if (!preg_match('/^[A-Z]{3}[0-9][A-Z0-9][0-9]{2}$/', $v['placa'])) return 'Placa inválida. Use o padrão ABC1D23 (Mercosul) ou ABC1234.';
    if ($v['marca'] === '' || $v['modelo'] === '') return 'Informe a marca e o modelo do veículo.';
    if (mb_strlen($v['marca']) > 60 || mb_strlen($v['modelo']) > 80) return 'Marca ou modelo grande demais.';
    if ($v['cor'] === '') return 'Informe a cor do veículo.';
    $anoMax = axion_ano_max();
    if ($v['ano'] < AXION_ANO_MIN || $v['ano'] > $anoMax) return "Ano de fabricação inválido. Use um ano entre " . AXION_ANO_MIN . " e $anoMax.";
    if ($v['km'] < 0) return 'A quilometragem não pode ser negativa.';
    if ($v['km'] > AXION_KM_MAX) return 'Quilometragem acima do possível. Confira o número.';
    if ($v['km'] < $kmMinimo) return 'A quilometragem não pode ser menor que a última registrada nas vistorias (' . number_format($kmMinimo, 0, ',', '.') . ' km). O hodômetro não volta.';
    if (!preg_match('/^\d{11}$/', $v['renavam'])) return 'O Renavam tem 11 números.';
    if (!preg_match('/^[A-HJ-NPR-Z0-9]{17}$/', $v['chassi'])) return 'Chassi inválido: são 17 letras e números, sem as letras I, O e Q.';
    return null;
}

/**
 * Usuário (cadastro e edição). $u: nome, email, cpf, perfil, nascimento, cnh, categoria_cnh, validade_cnh, cep, estado, telefone.
 * $validadeAnterior: na edição, a validade que já estava salva (CNH vencida só é barrada se foi alterada agora).
 */
function axion_validar_pessoa(array $u, bool $novo, ?string $validadeAnterior = null): ?string {
    $hoje = date('Y-m-d');
    if (trim($u['nome']) === '') return 'Informe o nome.';
    if (!filter_var($u['email'], FILTER_VALIDATE_EMAIL)) return 'E-mail inválido.';
    if (!axion_validar_cpf($u['cpf'])) return 'CPF inválido. Confira os números.';

    $dirige = in_array($u['perfil'], ['motorista', 'cliente'], true);
    if ($u['nascimento'] !== null && $u['nascimento'] !== '') {
        if (!axion_data_valida($u['nascimento'])) return 'Data de nascimento inválida.';
        if ($u['nascimento'] > $hoje) return 'A data de nascimento não pode ser no futuro.';
        $idade = axion_idade($u['nascimento']);
        if ($idade > 110) return 'Data de nascimento inválida (mais de 110 anos).';
        if ($idade < 18) return 'A pessoa precisa ter 18 anos ou mais' . ($dirige ? ' (idade mínima para ter CNH).' : '.');
    } elseif ($novo) {
        return 'Informe a data de nascimento.';
    }

    if ($dirige) {
        if (!preg_match('/^\d{11}$/', $u['cnh'])) return 'O número da CNH tem 11 dígitos.';
        if (!in_array($u['categoria_cnh'], AXION_CATEGORIAS_CNH, true)) return 'Escolha uma categoria de CNH válida.';
        if (!axion_data_valida($u['validade_cnh'])) return 'Informe a validade da CNH.';
        $mudouValidade = $novo || $u['validade_cnh'] !== $validadeAnterior;
        if ($mudouValidade && $u['validade_cnh'] < $hoje) return 'A CNH informada está vencida. Cadastre a CNH renovada.';
        if ($u['validade_cnh'] > date('Y-m-d', strtotime('+11 years'))) return 'Validade da CNH inválida: a CNH vale no máximo 10 anos.';
    } elseif ($u['cnh'] !== '' && !preg_match('/^\d{11}$/', $u['cnh'])) {
        return 'O número da CNH tem 11 dígitos.';
    }

    if ($u['cep'] !== '' && strlen(preg_replace('/\D/', '', $u['cep'])) !== 8) return 'O CEP tem 8 números.';
    if ($u['estado'] !== '' && !in_array($u['estado'], AXION_UFS, true)) return 'Estado (UF) inválido.';
    $tel = preg_replace('/\D/', '', $u['telefone']);
    if ($u['telefone'] !== '' && (strlen($tel) < 10 || strlen($tel) > 11)) return 'Telefone inválido. Use DDD + número.';
    return null;
}

/**
 * Modelo de checklist (criação e edição). $perguntas: lista de perguntas principais como vieram do formulário.
 */
function axion_validar_checklist(string $titulo, string $categoria, array $perguntas): ?string {
    if (mb_strlen($titulo) < 3) return 'Informe o título do checklist (mínimo 3 letras).';
    if (mb_strlen($titulo) > 180) return 'Título grande demais.';
    if (!in_array($categoria, AXION_CATEGORIAS_CHECKLIST, true)) return 'Categoria inválida.';
    $validas = 0;
    $textos = [];
    foreach ($perguntas as $p) {
        $texto = trim((string)($p['texto'] ?? ''));
        if ($texto === '') continue;
        $validas++;
        $chave = mb_strtolower($texto);
        if (isset($textos[$chave])) return "A pergunta \"$texto\" está repetida.";
        $textos[$chave] = true;
        if (!in_array($p['tipo'] ?? 'sim_nao', AXION_TIPOS_PERGUNTA, true)) return 'Tipo de pergunta inválido.';
        if (($p['tipo'] ?? 'sim_nao') === 'sim_nao' && !in_array($p['resposta_esperada'] ?? 'sim', ['sim', 'nao'], true)) return 'Resposta esperada inválida.';
        foreach ((is_array($p['subperguntas'] ?? null) ? $p['subperguntas'] : []) as $s) {
            if (trim((string)($s['texto'] ?? '')) === '') continue;
            if (!in_array($s['condicao'] ?? 'sim', ['sim', 'nao'], true)) return 'Condição de subpergunta inválida.';
            if (!in_array($s['tipo'] ?? 'texto', AXION_TIPOS_PERGUNTA, true)) return 'Tipo de subpergunta inválido.';
        }
    }
    if ($validas === 0) return 'O checklist precisa ter pelo menos uma pergunta.';
    return null;
}
