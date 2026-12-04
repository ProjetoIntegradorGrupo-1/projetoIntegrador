/**
 * ============================================================================
 * frontend/js/painel.js — Controlador Interativo do Painel Principal
 * ============================================================================
 * COMO SE ORGANIZA:
 *   1. Configuração inicial: lê window.AXION_PAINEL_CONFIG injetado pelo PHP.
 *   2. Navegação de abas (abrirSecao): alterna seções e carrega dados sob demanda (lazy load).
 *   3. Buscas dinâmicas (carregarBusca): pesquisa com debounce (250ms) na API.
 *   4. Indicadores e gráficos (carregarPainel): renderiza KPIs e gráficos Chart.js por perfil.
 *   5. Fluxos de locação e aprovação de clientes (cliente x gestor) + modais Bootstrap.
 */
const {
    perfil: PERFIL,
    isGestor: IS_GESTOR,
    isAdmin: IS_ADMIN,
    isSupervisor: IS_SUPERVISOR,
    podeVistoriar: PODE_VISTORIAR,
    isCliente: IS_CLIENTE,
    csrf: CSRF,
    meuId: MEU_ID,
    abaInicial: ABA_INICIAL,
} = window.AXION_PAINEL_CONFIG || {};
const FILTRO_INICIAL = new URLSearchParams(location.search).get('filtro') || '';

// Escapa textos do banco antes de colocar no HTML
const esc = (v) => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
// Foto de perfil redonda (ou iniciais do nome)
function avatar(url, nome, t) {
    const est = `width:${t}px;height:${t}px;font-size:${Math.round(t * 0.4)}px`;
    if (url) return `<img src="${esc(url)}" alt="" class="axion-avatar borda-escura" style="${est}">`;
    const p = String(nome || '?').trim().split(/\s+/);
    return `<span class="axion-avatar axion-avatar-iniciais borda-escura" style="${est}">${esc(((p[0] || '?')[0] + (p.length > 1 ? p[p.length - 1][0] : '')).toUpperCase())}</span>`;
}
const dataBR = (d) => d ? d.slice(0, 10).split('-').reverse().join('/') : '-';
const getJson = async (url) => (await fetch(url, { headers: { Accept: 'application/json' } })).json();

// ---------- Navegação entre as áreas do menu ----------
const carregadas = {};
function abrirSecao(nome) {
    if (!document.getElementById('secao-' + nome)) nome = 'inicio';
    document.querySelectorAll('.secao').forEach(s => s.classList.toggle('ativa', s.id === 'secao-' + nome));
    document.querySelectorAll('.menu-link').forEach(a => a.classList.toggle('ativo', a.dataset.secao === nome));
    const url = new URL(location.href);
    url.searchParams.set('aba', nome);
    ['sucesso', 'erro'].forEach(p => url.searchParams.delete(p));
    history.replaceState(null, '', url);
    if (!carregadas[nome]) {
        carregadas[nome] = true;
        const tipo = { vistorias: 'vistorias', frota: 'veiculos', usuarios: 'usuarios', checklists: 'checklists' }[nome];
        if (tipo) carregarBusca(tipo);
        if (nome === 'aprovacoes') carregarAprovacoes();
        if (nome === 'locar') carregarVeiculosDisponiveis();
        if (nome === 'locacoes') IS_CLIENTE ? carregarMinhasLocacoes() : carregarLocacoesGestor();
    }
    window.scrollTo({ top: 0 });
}
document.querySelectorAll('[data-secao]').forEach(a => a.addEventListener('click', (ev) => { ev.preventDefault(); abrirSecao(a.dataset.secao); document.body.classList.remove('menu-aberto'); }));
// Celular: cada linha das listas vira um cartão; cada célula recebe o nome da coluna como rótulo
function rotularTabelas() {
    document.querySelectorAll('table.axion-table').forEach(t => {
        const nomes = [...t.querySelectorAll('thead th')].map(th => th.textContent.trim());
        t.querySelectorAll('tbody tr').forEach(tr => [...tr.children].forEach((td, i) => {
            if (!td.hasAttribute('colspan') && nomes[i] !== undefined) td.dataset.label = nomes[i];
        }));
    });
}
new MutationObserver(rotularTabelas).observe(document.body, { childList: true, subtree: true });
rotularTabelas();

// Menu no celular: abre como gaveta pelo botão ☰ e fecha ao tocar fora
document.addEventListener('click', (ev) => {
    if (ev.target.closest('[data-abrir-menu]')) { document.body.classList.toggle('menu-aberto'); return; }
    if (document.body.classList.contains('menu-aberto') && !ev.target.closest('.painel-menu')) document.body.classList.remove('menu-aberto');
});
document.addEventListener('keydown', (ev) => { if (ev.key === 'Escape') document.body.classList.remove('menu-aberto'); });

// ---------- Etiquetas ----------
function badgeStatusVeiculo(st) {
    if (st === 'ativo') return '<span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-check-circle me-1"></i>Ativo</span>';
    if (st === 'em_rota') return '<span class="badge bg-primary-subtle text-primary border border-primary-subtle"><i class="bi bi-signpost-2 me-1"></i>Em rota</span>';
    if (st === 'manutencao') return '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="bi bi-tools me-1"></i>Manutenção</span>';
    if (st === 'locado') return '<span class="badge bg-info-subtle text-info-emphasis border border-info-subtle"><i class="bi bi-key me-1"></i>Locado</span>';
    return `<span class="badge bg-secondary">${esc(st)}</span>`;
}
function badgePerfil(p) {
    return { admin: '<span class="badge bg-dark">Admin</span>', supervisor: '<span class="badge bg-warning text-dark">Supervisor</span>', motorista: '<span class="badge bg-primary">Motorista</span>' }[p] || '<span class="badge bg-info text-dark">Cliente</span>';
}
function badgeConformidade(st) {
    return st === 'nao_conforme' ? '<span class="badge bg-danger"><i class="bi bi-x-circle me-1"></i>Não conforme</span>' : '<span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Conforme</span>';
}
const CATEGORIAS = { eletrico: 'Elétrico', mecanico: 'Mecânico', estetico: 'Estético', seguranca: 'Segurança', pre_viagem: 'Pré-viagem', locacao: 'Locação', outros: 'Outros' };
const nomeCategoria = (c) => CATEGORIAS[c] || c || '-';
const nomesCategoriasChecklist = (c) => {
    const lista = (c.categorias_perguntas || c.categoria || '').split(',').map(s => s.trim()).filter(Boolean);
    return lista.length ? lista.map(k => CATEGORIAS[k] || k).join(', ') : '-';
};
function badgeAprovacao(st) {
    return {
        pendente: '<span class="badge bg-warning text-dark"><i class="bi bi-hourglass-split me-1"></i>Aguardando</span>',
        aprovado: '<span class="badge bg-success-subtle text-success"><i class="bi bi-check-circle me-1"></i>Aprovado</span>',
        rejeitado: '<span class="badge bg-danger"><i class="bi bi-x-circle me-1"></i>Rejeitado</span>'
    }[st] || '';
}

async function carregarAprovacoes() {
    const tbody = document.getElementById('tbody-aprovacoes');
    if (!tbody) return;
    const json = await getJson('../../backend/api/roteador.php?acao=buscar&tipo=checklists&filtro=pendente&limite=250');
    const dados = json.dados || [];
    tbody.innerHTML = dados.length ? dados.map(c => `
        <tr>
            <td><div class="fw-semibold">${esc(c.titulo)}</div><div class="small text-muted">${esc(c.descricao || '')}</div></td>
            <td>${esc(nomesCategoriasChecklist(c))}</td>
            <td>${c.total_perguntas}</td>
            <td class="small">${esc(c.criador_nome)}</td>
            <td class="text-end"><a href="checklists/visualizar_modelo_checklist.html?id=${c.id_checklist}" class="btn btn-sm btn-warning fw-semibold"><i class="bi bi-patch-check me-1"></i>Revisar</a></td>
        </tr>`).join('') : '<tr><td colspan="5" class="text-center py-4 text-muted"><i class="bi bi-check2-all me-1"></i>Nenhum modelo aguardando aprovação.</td></tr>';
}

function badgeSituacao(sit) {
    return {
        concluida: '<span class="badge bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle">Concluída</span>',
        aguardando_vistoriador: '<span class="badge bg-warning text-dark">Aguardando supervisor</span>',
        aguardando_motorista: '<span class="badge bg-warning text-dark">Aguardando motorista</span>',
        aguardando_assinaturas: '<span class="badge bg-secondary">Não assinada</span>',
        recusada: '<span class="badge bg-dark">Recusada</span>'
    }[sit] || '';
}

// ---------- Tabelas de busca ----------
const timers = {};
function buscarComAtraso(tipo) { clearTimeout(timers[tipo]); timers[tipo] = setTimeout(() => carregarBusca(tipo), 250); }

// Consulta backend/api/roteador.php?acao=buscar e monta as linhas das tabelas de cada aba
async function carregarBusca(tipo) {
    const val = (id) => document.getElementById(id)?.value || '';
    const cfg = {
        vistorias: ['tbody-vistorias', 8, val('busca-vistorias-q'), val('busca-vistorias-status')],
        veiculos: ['tbody-veiculos', 7, val('busca-veiculos-q'), val('busca-veiculos-status')],
        usuarios: ['tbody-usuarios', 6, val('busca-usuarios-q'), val('busca-usuarios-perfil')],
        checklists: ['tbody-checklists', 6, val('busca-checklists-q'), val('busca-checklists-cat')],
    }[tipo];
    const tbody = document.getElementById(cfg[0]);
    if (!tbody) return;
    try {
        const extra = tipo === 'veiculos' ? `&finalidade=${encodeURIComponent(val('busca-veiculos-finalidade'))}` : '';
        const json = await getJson(`../../backend/api/roteador.php?acao=buscar&tipo=${tipo}&q=${encodeURIComponent(cfg[2])}&filtro=${encodeURIComponent(cfg[3])}&limite=250${extra}`);
        const dados = json.dados || [];
        if (!dados.length) {
            tbody.innerHTML = `<tr><td colspan="${cfg[1]}" class="text-center py-4 text-muted">Nada encontrado.</td></tr>`;
            return;
        }
        tbody.innerHTML = dados.map(linhas[tipo]).join('');
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="${cfg[1]}" class="text-center py-4 text-danger">Não foi possível carregar.</td></tr>`;
    }
}

const linhas = {
    vistorias: (v) => `
        <tr>
            <td class="text-muted small font-monospace">#${v.id_execucao}</td>
            <td class="small">${dataBR(v.data_vistoria)} <span class="text-muted font-monospace">${esc((v.hora_vistoria || '').slice(0, 5))}</span></td>
            <td><span class="badge bg-dark font-monospace">${esc(v.placa_veiculo)}</span></td>
            <td class="small fw-semibold">${esc(v.checklist_titulo)}${v.id_locacao ? `<div><span class="badge bg-info-subtle text-info-emphasis"><i class="bi bi-key me-1"></i>Locação · ${v.tipo_locacao === 'retirada' ? 'retirada' : 'devolução'}</span></div>` : ''}</td>
            <td class="small">${esc(v.nome_motorista)}${v.id_locacao ? ' <span class="text-muted">(cliente)</span>' : ''}</td>
            <td class="small text-muted">${esc(v.nome_vistoriador)}</td>
            <td>${badgeConformidade(v.status_conformidade)}<div class="mt-1">${badgeSituacao(v.situacao)}</div></td>
            <td class="text-end text-nowrap">
                ${v.minha_vez ? `<a href="vistorias/visualizar_vistoria.html?id=${v.id_execucao}" class="btn btn-sm btn-warning fw-semibold"><i class="bi bi-pen"></i> ${Number(v.id_vistoriador) === MEU_ID ? 'Aprovar' : 'Assinar'}</a>` : ''}
                <a href="vistorias/visualizar_vistoria.html?id=${v.id_execucao}" class="btn btn-sm btn-outline-secondary" title="Ver vistoria"><i class="bi bi-eye"></i> Ver</a>
            </td>
        </tr>`,
    veiculos: (v) => `
        <tr>
            <td><span class="badge bg-dark font-monospace fs-6">${esc(v.placa)}</span></td>
            <td>
                <div class="d-flex align-items-center gap-2">
                    ${v.foto_url ? `<img src="${esc(v.foto_url)}" alt="" style="width:64px;height:48px;object-fit:cover;border-radius:6px">` : '<span class="d-inline-flex align-items-center justify-content-center bg-light border text-muted" style="width:64px;height:48px;border-radius:6px"><i class="bi bi-truck"></i></span>'}
                    <div><div class="fw-semibold">${esc(v.marca_modelo)}</div>${v.finalidade === 'locacao'
                        ? '<span class="badge bg-info-subtle text-info-emphasis border border-info-subtle"><i class="bi bi-key me-1"></i>Locação</span>'
                        : '<span class="badge bg-light text-secondary border"><i class="bi bi-building me-1"></i>Frota da empresa</span>'}</div>
                </div>
            </td>
            <td class="font-monospace">${esc(v.ano)}</td>
            <td>${esc(v.cor || '-')}</td>
            <td class="font-monospace">${Number(v.km_rodado || 0).toLocaleString('pt-BR')} km</td>
            <td>${badgeStatusVeiculo(v.status)}</td>
            <td class="text-end text-nowrap">
                ${PODE_VISTORIAR ? `<a href="vistorias/realizar_vistoria.html?placa=${encodeURIComponent(v.placa)}" class="btn btn-sm btn-warning" title="Fazer vistoria deste veículo"><i class="bi bi-clipboard2-plus"></i></a>` : ''}
                ${IS_GESTOR ? `<a href="veiculos/editar_veiculo.html?id=${v.id_veiculo}" class="btn btn-sm btn-outline-primary" title="Editar"><i class="bi bi-pencil"></i></a>
                <a href="veiculos/excluir_veiculo.html?id=${v.id_veiculo}" class="btn btn-sm btn-outline-danger" title="Excluir"><i class="bi bi-trash"></i></a>` : ''}
            </td>
        </tr>`,
    usuarios: (u) => `
        <tr class="${u.status === 'inativo' ? 'text-muted' : ''}">
            <td>
                <div class="d-flex align-items-center gap-2">
                    ${avatar(u.foto_url, u.nome, 36)}
                    <div>
                        <div class="fw-semibold">${esc(u.nome)} ${u.status === 'inativo' ? '<span class="badge bg-secondary">Desativado</span>' : ''}${u.status === 'pendente' ? '<span class="badge bg-success">Aguardando aprovação</span>' : ''}</div>
                        ${['motorista', 'cliente'].includes(u.perfil) ? `<div class="small text-muted">Supervisor: ${esc(u.supervisor_nome || 'não definido')}</div>` : ''}
                    </div>
                </div>
            </td>
            <td class="font-monospace small">${esc(u.cpf_matricula)}</td>
            <td>${badgePerfil(u.perfil)}</td>
            <td class="small">${u.cnh ? `${esc(u.categoria_cnh || '-')} · vence ${dataBR(u.validade_cnh)}` : '-'}</td>
            <td class="small"><div>${esc(u.email)}</div><div class="text-muted">${esc(u.telefone || '')}</div></td>
            <td class="text-end text-nowrap">
                ${(IS_ADMIN || !['admin', 'supervisor'].includes(u.perfil)) ? `
                <a href="usuarios/editar_usuario.html?id=${u.id_usuario}" class="btn btn-sm btn-outline-primary" title="Editar"><i class="bi bi-pencil"></i></a>
                ${Number(u.id_usuario) !== MEU_ID ? `<a href="usuarios/excluir_usuario.html?id=${u.id_usuario}" class="btn btn-sm btn-outline-danger" title="Excluir"><i class="bi bi-trash"></i></a>` : ''}` : ''}
            </td>
        </tr>`,
    checklists: (c) => {
        const podeGerir = IS_ADMIN || Number(c.id_criador) === MEU_ID;
        const infoVeic = c.veiculo_placa ? `<span class="badge bg-dark font-monospace me-1">${esc(c.veiculo_placa)}</span>` : '<span class="badge bg-light text-secondary border me-1">Frota Geral</span>';
        return `
        <tr>
            <td>
                <div class="fw-semibold">${esc(c.titulo)} ${Number(c.ativo) === 1 ? '' : '<span class="badge bg-secondary">Arquivado</span>'}</div>
                <div class="small text-muted mt-1">${infoVeic}Categorias das perguntas: ${esc(nomesCategoriasChecklist(c))}${c.descricao ? ' · ' + esc(c.descricao) : ''}</div>
            </td>
            <td>${badgeAprovacao(c.status_aprovacao)}${c.status_aprovacao === 'rejeitado' && c.motivo_rejeicao ? `<div class="small text-danger mt-1">${esc(c.motivo_rejeicao)}</div>` : ''}</td>
            <td>${c.total_perguntas}</td>
            <td>${c.total_execucoes}</td>
            <td class="small">${esc(c.criador_nome)}</td>
            <td class="text-end text-nowrap">
                ${IS_ADMIN && c.status_aprovacao === 'pendente' ? `<a href="checklists/visualizar_modelo_checklist.html?id=${c.id_checklist}" class="btn btn-sm btn-warning fw-semibold"><i class="bi bi-patch-check"></i> Revisar</a>` : ''}
                ${PODE_VISTORIAR && c.status_aprovacao === 'aprovado' && Number(c.ativo) === 1 ? `<a href="vistorias/realizar_vistoria.html?id_checklist=${c.id_checklist}" class="btn btn-sm btn-warning" title="Usar em uma vistoria"><i class="bi bi-clipboard2-plus"></i></a>` : ''}
                <a href="checklists/visualizar_modelo_checklist.html?id=${c.id_checklist}" class="btn btn-sm btn-outline-secondary" title="Ver perguntas"><i class="bi bi-eye"></i></a>
                ${podeGerir ? `<a href="checklists/editar_modelo_checklist.html?id=${c.id_checklist}" class="btn btn-sm btn-outline-primary" title="Editar"><i class="bi bi-pencil"></i></a>
                <a href="checklists/excluir_modelo_checklist.html?id=${c.id_checklist}" class="btn btn-sm btn-outline-danger" title="Excluir"><i class="bi bi-trash"></i></a>` : ''}
            </td>
        </tr>`;
    }
};

// ---------- Painel inicial: indicadores e gráficos ----------
const COR = { conforme: '#0ca30c', nao: '#d03b3b', aviso: '#fab219', s1: '#2a78d6', s2: '#eb6834', s3: '#1baf7a', s4: '#6250d6', texto: '#52514e', grade: '#e8ebef' };
if (window.Chart) {
    Chart.defaults.font.family = "'Segoe UI', system-ui, sans-serif";
    Chart.defaults.color = COR.texto;
    Chart.defaults.plugins.legend.labels.boxWidth = 12;
    Chart.defaults.plugins.legend.labels.boxHeight = 12;
}
const eixos = (empilhado, horizontal) => ({
    x: { stacked: empilhado, grid: { display: !!horizontal, color: COR.grade }, ticks: { precision: 0 }, beginAtZero: true },
    y: { stacked: empilhado, grid: { display: !horizontal, color: COR.grade }, ticks: { precision: 0 }, beginAtZero: true }
});
const barra = (cor) => ({ backgroundColor: cor, borderRadius: 4, borderSkipped: 'start', maxBarThickness: 34 });

function grafico(id, config, vazio) {
    const el = document.getElementById(id);
    if (!el) return;
    if (vazio || !window.Chart) {
        el.parentElement.outerHTML = `<div class="grafico-vazio">${window.Chart ? 'Ainda não há dados para este gráfico.' : 'Gráfico indisponível sem internet.'}</div>`;
        return;
    }
    new Chart(el, { ...config, options: { responsive: true, maintainAspectRatio: false, ...config.options } });
}

function kpi(icone, rotulo, valor, detalhe, cor) {
    return `<div class="col-6 col-xl-3"><div class="kpi">
        <div class="kpi-rotulo"><i class="bi ${icone}" style="color:${cor || 'var(--axion-primary)'}"></i>${rotulo}</div>
        <div class="kpi-valor">${valor}</div>
        <div class="kpi-detalhe">${detalhe || '&nbsp;'}</div>
    </div></div>`;
}

// Carrega os KPIs e monta os gráficos Chart.js específicos do perfil logado (Admin, Supervisor ou Motorista)
async function carregarPainel() {
    const json = await getJson('../../backend/api/roteador.php?acao=dashboard');
    if (!json.sucesso) return;
    const d = json.dados;
    const v = d.vistorias;
    const taxa = v.total ? Math.round((v.conformes / v.total) * 100) + '%' : '-';
    const frotaTotal = d.frota.ativo + d.frota.em_rota + d.frota.manutencao + d.frota.locado;
    let cards = [];
    if (PERFIL === 'admin') {
        const u = d.usuarios || {};
        const totalUsu = Object.values(u).reduce((a, b) => a + Number(b), 0);
        const cs = d.checklists_status || {};
        cards = [
            kpi('bi-patch-check', 'Checklists para aprovar', Number(cs.pendente || 0), Number(cs.pendente || 0) ? 'Enviados pelos supervisores' : 'Nada pendente', '#b07c00'),
            kpi('bi-people', 'Usuários ativos', totalUsu, `${u.supervisor || 0} supervisores · ${u.motorista || 0} motoristas · ${u.cliente || 0} clientes`),
            kpi('bi-truck-front', 'Veículos na frota', frotaTotal, `${d.frota.locado} locados · ${d.frota.manutencao} em manutenção`),
            kpi('bi-shield-check', 'Conformidade geral', taxa, `${v.total} vistorias · ${v.nao_conformes} não conformes`, COR.conforme),
        ];
    } else if (PERFIL === 'supervisor') {
        const mc = d.meus_checklists || {};
        const totalMc = Object.values(mc).reduce((a, b) => a + Number(b), 0);
        document.getElementById('meus-checklists').innerHTML = totalMc ? [
            ['aprovado', 'Aprovados', 'bg-success-subtle text-success'],
            ['pendente', 'Aguardando o administrador', 'bg-warning text-dark'],
            ['rejeitado', 'Rejeitados (veja o motivo e corrija)', 'bg-danger']
        ].map(([k, rot, cls]) => `<div class="d-flex justify-content-between align-items-center"><span>${rot}</span><span class="badge ${cls} fs-6">${Number(mc[k] || 0)}</span></div>`).join('')
            : '<span class="text-muted small">Você ainda não criou nenhum modelo.</span>';
        cards = [
            kpi('bi-bell', 'Aguardando sua aprovação', d.minhas_pendencias, d.minhas_pendencias ? 'Veja a lista acima' : 'Nada pendente', '#b07c00'),
            kpi('bi-people', 'Motoristas na equipe', (d.equipe || []).length, 'Vinculados a você'),
            kpi('bi-clipboard2-check', 'Vistorias da equipe (30 dias)', v.ultimos30, `${v.recusadas} recusadas no total`),
            kpi('bi-shield-check', 'Conformidade da equipe', taxa, `${v.nao_conformes} não conformes`, COR.conforme),
        ];
    } else if (PERFIL === 'motorista') {
        const cnh = d.cnh || {};
        const venc = cnh.validade_cnh;
        const diasCnh = venc ? Math.ceil((new Date(venc) - new Date()) / 86400000) : null;
        cards = [
            kpi('bi-clipboard2-check', 'Minhas vistorias', v.total, v.ultima ? `Última em ${dataBR(v.ultima)}` : 'Nenhuma ainda'),
            kpi('bi-hourglass-split', 'Aguardando supervisor', v.aguardando, 'Já assinadas por você ou pendentes', '#b07c00'),
            kpi('bi-x-octagon', 'Recusadas', v.recusadas, v.recusadas ? 'Veja o motivo e refaça' : 'Nenhuma', COR.nao),
            kpi('bi-person-vcard', 'Minha CNH', venc ? dataBR(venc) : '-', diasCnh === null ? 'Validade não informada' : diasCnh < 0 ? '<span class="text-danger fw-semibold">Vencida</span>' : diasCnh <= 30 ? `<span class="text-warning-emphasis fw-semibold">Vence em ${diasCnh} dias</span>` : `Categoria ${esc(cnh.categoria_cnh || '-')}`),
        ];
    } else {
        cards = [
            kpi('bi-truck-front', 'Veículos na frota', frotaTotal, `${d.frota.ativo} ativos`),
            kpi('bi-tools', 'Em manutenção', d.frota.manutencao, 'Fora de operação', '#b07c00'),
            kpi('bi-clipboard2-check', 'Vistorias (30 dias)', v.ultimos30, `${v.total} no total`),
            kpi('bi-shield-check', 'Taxa de conformidade', taxa, `${v.nao_conformes} não conformes`, COR.conforme),
        ];
    }
    document.getElementById('kpis').innerHTML = cards.join('');

    // Vistorias por dia (conforme x não conforme)
    const dias = d.por_dia;
    grafico('g-dias', {
        type: 'bar',
        data: {
            labels: dias.map(x => x.dia.slice(8, 10) + '/' + x.dia.slice(5, 7)),
            datasets: [
                { label: 'Conformes', data: dias.map(x => x.conforme), ...barra(COR.conforme) },
                { label: 'Não conformes', data: dias.map(x => x.nao_conforme), ...barra(COR.nao) }
            ]
        },
        options: { scales: eixos(true), plugins: { legend: { position: 'top', align: 'end' } } }
    }, !dias.some(x => x.conforme + x.nao_conforme > 0));

    // Frota por situação
    grafico('g-frota', {
        type: 'bar',
        data: {
            labels: ['Disponível', 'Em rota', 'Manutenção', 'Locado'],
            datasets: [{ label: 'Veículos', data: [d.frota.ativo, d.frota.em_rota, d.frota.manutencao, d.frota.locado], ...barra([COR.s1, COR.s3, COR.aviso, COR.s4]) }]
        },
        options: { indexAxis: 'y', scales: eixos(false, true), plugins: { legend: { display: false } } }
    }, frotaTotal === 0);

    // Usuários por perfil (admin)
    if (d.usuarios) {
        const ordem = [['admin', 'Admin'], ['supervisor', 'Supervisores'], ['motorista', 'Motoristas'], ['cliente', 'Clientes']];
        if (d.usuarios_inativos) document.getElementById('sub-usuarios').textContent = `Contas ativas (${d.usuarios_inativos} desativadas não entram na conta)`;
        grafico('g-usuarios', {
            type: 'bar',
            data: { labels: ordem.map(o => o[1]), datasets: [{ label: 'Usuários', data: ordem.map(o => Number(d.usuarios[o[0]] || 0)), ...barra(COR.s1) }] },
            options: { indexAxis: 'y', scales: eixos(false, true), plugins: { legend: { display: false } } }
        });
    }

    // Vistorias por motorista (gestores)
    if (d.por_motorista) {
        const pm = d.por_motorista;
        grafico('g-motoristas', {
            type: 'bar',
            data: {
                labels: pm.map(x => x.nome),
                datasets: [
                    { label: 'Conformes', data: pm.map(x => Number(x.conforme)), ...barra(COR.conforme) },
                    { label: 'Não conformes', data: pm.map(x => Number(x.nao_conforme)), ...barra(COR.nao) }
                ]
            },
            options: { indexAxis: 'y', scales: eixos(true, true), plugins: { legend: { position: 'top', align: 'end' } } }
        }, pm.length === 0);
    }

    // Veículos com mais avarias
    if (d.top_avarias) {
        const ta = d.top_avarias;
        grafico('g-avarias', {
            type: 'bar',
            data: { labels: ta.map(x => x.placa), datasets: [{ label: 'Não conformes', data: ta.map(x => Number(x.qtd)), ...barra(COR.nao) }] },
            options: { indexAxis: 'y', scales: eixos(false, true), plugins: { legend: { display: false } } }
        }, ta.length === 0);
    }

    // Comparativo entre equipes (admin)
    if (d.por_supervisor) {
        const ps = d.por_supervisor;
        grafico('g-supervisores', {
            type: 'bar',
            data: {
                labels: ps.map(x => x.nome),
                datasets: [
                    { label: 'Conformes', data: ps.map(x => Number(x.conforme)), ...barra(COR.conforme) },
                    { label: 'Não conformes', data: ps.map(x => Number(x.nao_conforme)), ...barra(COR.nao) }
                ]
            },
            options: { indexAxis: 'y', scales: eixos(true, true), plugins: { legend: { position: 'top', align: 'end' } } }
        }, ps.length === 0);
    }
    if (d.checklists_status) {
        const cs = d.checklists_status;
        grafico('g-checklists', {
            type: 'bar',
            data: { labels: ['Aprovados', 'Aguardando', 'Rejeitados'], datasets: [{ label: 'Modelos', data: [Number(cs.aprovado || 0), Number(cs.pendente || 0), Number(cs.rejeitado || 0)], ...barra([COR.conforme, COR.aviso, COR.nao]) }] },
            options: { indexAxis: 'y', scales: eixos(false, true), plugins: { legend: { display: false } } }
        }, !Object.values(cs).some(Number));
    }
    if (d.supervisores) {
        document.getElementById('tbody-supervisores').innerHTML = d.supervisores.length ? d.supervisores.map(sv => `
            <tr>
                <td class="fw-semibold">${esc(sv.nome)}</td>
                <td class="text-center">${sv.motoristas}</td>
                <td class="text-center">${Number(sv.pendentes) ? `<span class="badge bg-warning text-dark">${sv.pendentes}</span>` : '0'}</td>
                <td class="text-center">${sv.checklists}</td>
            </tr>`).join('') : '<tr><td colspan="4" class="text-muted small">Nenhum supervisor ativo.</td></tr>';
    }

    // Equipe do supervisor
    if (d.equipe) {
        const hoje = new Date().toISOString().slice(0, 10);
        document.getElementById('tbody-equipe').innerHTML = d.equipe.length ? d.equipe.map(m => {
            const vencida = m.validade_cnh && m.validade_cnh < hoje;
            return `<tr>
                <td class="fw-semibold"><div class="d-flex align-items-center gap-2">${avatar(m.foto_url, m.nome, 30)}${esc(m.nome)}</div></td>
                <td class="small">${m.validade_cnh ? (vencida ? `<span class="badge bg-danger"><i class="bi bi-exclamation-triangle me-1"></i>Vencida ${dataBR(m.validade_cnh)}</span>` : `${esc(m.categoria_cnh || '')} · ${dataBR(m.validade_cnh)}`) : '-'}</td>
                <td class="small">${m.ultima_vistoria ? dataBR(m.ultima_vistoria) : '<span class="text-muted">Nenhuma</span>'}</td>
            </tr>`;
        }).join('') : '<tr><td colspan="3" class="text-muted small">Nenhum motorista vinculado a você ainda.</td></tr>';
    }
}

async function carregarSolicitacoes() {
    const box = document.getElementById('lista-solicitacoes');
    if (!box) return;
    if (IS_ADMIN) {
        const jc = await getJson('../../backend/api/roteador.php?acao=buscar&tipo=checklists&filtro=pendente&limite=20');
        box.innerHTML = (jc.dados || []).map(c => `
            <a href="checklists/visualizar_modelo_checklist.html?id=${c.id_checklist}" class="list-group-item list-group-item-action d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div><div class="fw-semibold">${esc(c.titulo)}</div><div class="small text-muted">${esc(nomesCategoriasChecklist(c))} · ${c.total_perguntas} perguntas · enviado por ${esc(c.criador_nome)}</div></div>
                <span class="btn btn-sm btn-warning fw-semibold"><i class="bi bi-patch-check me-1"></i>Revisar</span>
            </a>`).join('') || '<div class="list-group-item text-muted small">Nenhuma pendência.</div>';
        return;
    }
    const json = await getJson('../../backend/api/roteador.php?acao=buscar&tipo=vistorias&filtro=minhas_pendencias&limite=50');
    const dados = json.dados || [];
    box.innerHTML = dados.length ? dados.map(v => {
        const souVist = Number(v.id_vistoriador) === MEU_ID;
        const outro = souVist ? v.nome_motorista : v.nome_vistoriador;
        const outroAssinou = souVist ? v.assinado_motorista_em : v.assinado_vistoriador_em;
        return `<a href="vistorias/visualizar_vistoria.html?id=${v.id_execucao}" class="list-group-item list-group-item-action d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <div class="fw-semibold">${esc(v.placa_veiculo)} · ${esc(v.checklist_titulo)} ${badgeConformidade(v.status_conformidade)}
                    ${v.id_locacao ? `<span class="badge bg-info-subtle text-info-emphasis"><i class="bi bi-key me-1"></i>Locação · ${v.tipo_locacao === 'retirada' ? 'retirada' : 'devolução'} (você é testemunha)</span>` : ''}</div>
                <div class="small text-muted">${dataBR(v.data_vistoria)} · ${outroAssinou ? `${esc(outro)} assinou e enviou para você` : 'Falta a sua assinatura para enviar'}</div>
            </div>
            <span class="btn btn-sm btn-warning fw-semibold"><i class="bi bi-pen me-1"></i>${souVist && outroAssinou ? 'Revisar e aprovar' : 'Assinar'}</span>
        </a>`;
    }).join('') : '<div class="list-group-item text-muted small">Nenhuma pendência.</div>';
}

async function carregarUltimasVistorias() {
    const box = document.getElementById('ultimas-vistorias');
    if (!box) return;
    const json = await getJson('../../backend/api/roteador.php?acao=buscar&tipo=vistorias&limite=10');
    const dados = (json.dados || []).slice(0, 5);
    box.innerHTML = dados.length ? dados.map(v => `
        <a href="vistorias/visualizar_vistoria.html?id=${v.id_execucao}" class="list-group-item list-group-item-action px-0">
            <div class="d-flex justify-content-between gap-2">
                <span class="fw-semibold">${esc(v.placa_veiculo)} · ${esc(v.checklist_titulo)}</span>
                <span class="small text-muted text-nowrap">${dataBR(v.data_vistoria)}</span>
            </div>
            <div class="mt-1">${badgeConformidade(v.status_conformidade)} ${badgeSituacao(v.situacao)}</div>
        </a>`).join('') : '<div class="text-muted small">Você ainda não fez nenhuma vistoria.</div>';
}


// =====================================================================
// LOCAÇÃO
// =====================================================================
const hojeISO = () => { const d = new Date(); d.setMinutes(d.getMinutes() - d.getTimezoneOffset()); return d.toISOString().slice(0, 10); };
const somarDias = (iso, n) => { const d = new Date(iso + 'T12:00:00'); d.setDate(d.getDate() + n); return d.toISOString().slice(0, 10); };
const qtdDias = (ini, fim) => Math.round((new Date(fim + 'T12:00:00') - new Date(ini + 'T12:00:00')) / 86400000) + 1;
const plural = (n, um, varios) => `${n} ${n === 1 ? um : varios}`;

function badgeFaseLocacao(l) {
    return {
        pendente: '<span class="badge bg-warning text-dark"><i class="bi bi-hourglass-split me-1"></i>Aguardando aprovação</span>',
        aprovada: '<span class="badge bg-primary"><i class="bi bi-check2-circle me-1"></i>Aprovada</span>',
        aguardando_retirada: '<span class="badge bg-primary"><i class="bi bi-clipboard2-check me-1"></i>Aguardando vistoria de retirada</span>',
        em_andamento: '<span class="badge bg-success"><i class="bi bi-key me-1"></i>Em andamento</span>',
        atrasada: '<span class="badge bg-danger"><i class="bi bi-exclamation-triangle me-1"></i>Devolução atrasada</span>',
        devolvida: '<span class="badge bg-secondary-subtle text-secondary-emphasis border"><i class="bi bi-check-all me-1"></i>Devolvida</span>',
        recusada: '<span class="badge bg-dark"><i class="bi bi-x-circle me-1"></i>Recusada</span>',
        cancelada: '<span class="badge bg-light text-muted border">Cancelada</span>'
    }[l.fase] || '';
}
// Frase do prazo de devolução
function prazoDevolucao(l) {
    if (l.status !== 'ativa') return '';
    const d = Number(l.dias_para_devolver);
    if (l.fase === 'aprovada') return `Retirada em ${dataBR(l.data_retirada)}`;
    if (l.fase === 'aguardando_retirada') return 'Retirada liberada: falta a vistoria';
    if (d < 0) return `<span class="text-danger fw-semibold">${plural(-d, 'dia', 'dias')} de atraso</span>`;
    if (d === 0) return '<span class="text-warning-emphasis fw-semibold">Devolver hoje</span>';
    return `Faltam ${plural(d, 'dia', 'dias')}`;
}
function fotoVeiculo(url, w, h) {
    return url ? `<img src="${esc(url)}" alt="" style="width:${w}px;height:${h}px;object-fit:cover;border-radius:8px">`
        : `<span class="d-inline-flex align-items-center justify-content-center bg-light border text-muted" style="width:${w}px;height:${h}px;border-radius:8px"><i class="bi bi-car-front fs-4"></i></span>`;
}
// Envia ações POST para a API incluindo automaticamente o token CSRF da sessão
async function postar(acao, dados) {
    const fd = new FormData();
    Object.entries(dados).forEach(([k, v]) => fd.append(k, v ?? ''));
    fd.append('csrf', CSRF);
    const r = await fetch('../../backend/api/roteador.php?acao=' + acao, { method: 'POST', body: fd });
    return r.json().catch(() => ({ sucesso: false, erro: 'Não foi possível concluir. Tente de novo.' }));
}
function avisar(msg, tipo = 'success') {
    const main = document.querySelector('.painel-conteudo');
    main.insertAdjacentHTML('afterbegin', `<div class="alert alert-${tipo} alert-dismissible fade show shadow-sm" role="alert">${esc(msg)}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fechar"></button></div>`);
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

// Situação de uma vistoria da locação (retirada ou devolução)
const nomeTipoVist = { retirada: 'retirada', devolucao: 'devolução' };
function linhaVistoriaLocacao(tipo, vis, souCliente) {
    if (!vis) return `<div class="small text-muted"><i class="bi bi-circle me-1"></i>Vistoria de ${nomeTipoVist[tipo]}: ainda não feita</div>`;
    const res = vis.status_conformidade === 'nao_conforme' ? '<span class="text-danger">com avaria</span>' : '<span class="text-success">sem avaria</span>';
    const sit = {
        concluida: `<i class="bi bi-check-circle-fill text-success me-1"></i>assinada pelos dois (${res})`,
        aguardando_vistoriador: `<i class="bi bi-hourglass-split text-warning me-1"></i>aguardando ${souCliente ? 'a testemunha' : 'o supervisor'} ${esc(vis.nome_vistoriador || '')}`,
        aguardando_motorista: `<i class="bi bi-pen text-warning me-1"></i>aguardando ${souCliente ? 'a sua assinatura' : 'a assinatura do cliente'}`,
        aguardando_assinaturas: `<i class="bi bi-pen text-warning me-1"></i>aguardando ${souCliente ? 'a sua assinatura' : 'a assinatura do cliente'}`,
        recusada: souCliente ? '<i class="bi bi-tools text-primary me-1"></i>em revisão com o supervisor'
            : `<i class="bi bi-x-circle-fill text-danger me-1"></i>recusada${vis.motivo_recusa ? ': ' + esc(vis.motivo_recusa) : ''} · refaça junto com o cliente`
    }[vis.situacao] || '';
    return `<div class="small"><a href="vistorias/visualizar_vistoria.html?id=${vis.id_execucao}" class="text-decoration-none">Vistoria de ${nomeTipoVist[tipo]}</a>: ${sit}</div>`;
}
function blocoVistoriasLocacao(l, souCliente) {
    if (!['ativa', 'devolvida'].includes(l.status) || !l.vistorias) return '';
    const vt = l.vistorias;
    return `<div class="mt-2 p-2 rounded border bg-light">
        ${linhaVistoriaLocacao('retirada', vt.retirada, souCliente)}
        ${vt.retirada && vt.retirada.situacao === 'concluida' ? linhaVistoriaLocacao('devolucao', vt.devolucao, souCliente) : ''}
    </div>`;
}
// Botão principal do cliente na locação aprovada
function acaoVistoriaCliente(l) {
    if (l.status !== 'ativa') return '';
    const vt = l.vistorias || {};
    const pendente = [vt.retirada, vt.devolucao].find(x => x && ['aguardando_motorista', 'aguardando_assinaturas'].includes(x.situacao));
    if (pendente) return `<a href="vistorias/assinar_vistoria.html?id=${pendente.id_execucao}" class="btn btn-warning fw-semibold"><i class="bi bi-pen me-1"></i>Assinar vistoria de ${nomeTipoVist[pendente.tipo_locacao]}</a>`;
    // Vistoria recusada: o cliente não precisa resolver; o supervisor refaz junto com ele
    if (l.com_supervisor) return `<div class="alert alert-info py-2 mb-0"><i class="bi bi-tools me-1"></i>Vamos resolver seu problema antes de liberar o veículo para você. O supervisor vai refazer a vistoria junto com você.</div>`;
    if (l.proxima_vistoria === 'retirada') {
        if (l.data_retirada > hojeISO()) return `<span class="btn btn-outline-secondary disabled"><i class="bi bi-calendar me-1"></i>Vistoria de retirada a partir de ${dataBR(l.data_retirada)}</span>`;
        return `<a href="vistorias/realizar_vistoria.html?locacao=${l.id_locacao}" class="btn btn-primary fw-semibold"><i class="bi bi-clipboard2-check me-1"></i>Fazer vistoria de retirada</a>`;
    }
    if (l.proxima_vistoria === 'devolucao') return `<a href="vistorias/realizar_vistoria.html?locacao=${l.id_locacao}" class="btn btn-primary fw-semibold"><i class="bi bi-clipboard2-check me-1"></i>Fazer vistoria de devolução</a>`;
    return '';
}

// ---------- Cliente ----------
let minhasLocacoes = null, minhaCnh = null, disponiveis = [];

async function buscarMinhasLocacoes() {
    const j = await getJson('../../backend/api/roteador.php?acao=minhas_locacoes');
    minhasLocacoes = j.dados || [];
    minhaCnh = j.cnh || {};
    return j;
}

function avisoCnh() {
    const venc = minhaCnh && minhaCnh.validade_cnh;
    if (!venc) return '<div class="alert alert-warning"><i class="bi bi-person-vcard me-1"></i>Sua CNH não está cadastrada. Para alugar, peça para a empresa atualizar o seu cadastro.</div>';
    if (venc < hojeISO()) return `<div class="alert alert-danger"><i class="bi bi-person-vcard me-1"></i>Sua CNH venceu em ${dataBR(venc)}. Com a CNH vencida não é possível alugar.</div>`;
    return '';
}

async function carregarInicioCliente() {
    const j = await buscarMinhasLocacoes();
    const atuais = minhasLocacoes.filter(l => l.status === 'ativa');
    const pendentes = minhasLocacoes.filter(l => l.status === 'pendente');
    const atual = atuais[0];
    const venc = minhaCnh.validade_cnh;
    document.getElementById('kpis').innerHTML = [
        kpi('bi-key', 'Locação atual', atual ? esc(atual.marca_modelo) : 'Nenhuma', atual ? `Placa ${esc(atual.placa)}` + (atuais.length > 1 ? ` · +${atuais.length - 1}` : '') : 'Nenhum veículo com você'),
        kpi('bi-calendar-event', 'Devolver até', atual ? dataBR(atual.data_devolucao) : '-', atual ? prazoDevolucao(atual) : '&nbsp;', atual && atual.fase === 'atrasada' ? COR.nao : null),
        kpi('bi-hourglass-split', 'Pedidos aguardando', pendentes.length, pendentes.length ? 'A empresa vai responder' : 'Nenhum pedido em análise', '#b07c00'),
        kpi('bi-car-front', 'Disponíveis agora', Number(j.disponiveis || 0), venc ? `Sua CNH vale até ${dataBR(venc)}` : 'CNH não cadastrada'),
    ].join('');

    const box = document.getElementById('cliente-locacao-atual');
    const destaque = atual || pendentes[0];
    box.innerHTML = avisoCnh() + (destaque ? cartaoLocacaoCliente(destaque) : `
        <div class="text-center py-4">
            <i class="bi bi-car-front fs-1 text-muted"></i>
            <p class="text-muted mb-3">Você não está com nenhum veículo agora.</p>
            <a href="#locar" data-secao="locar" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Alugar um veículo</a>
        </div>`);
    religarLinks(box);

    const jv = await getJson('../../backend/api/roteador.php?acao=locacao_veiculos');
    disponiveis = jv.dados || [];
    const dest = document.getElementById('cliente-destaques');
    dest.innerHTML = disponiveis.length ? disponiveis.slice(0, 3).map(v => `
        <div class="d-flex align-items-center gap-3">
            ${fotoVeiculo(v.foto_url, 72, 52)}
            <div class="flex-grow-1"><div class="fw-semibold">${esc(v.marca_modelo)}</div><div class="small text-muted">${esc(v.ano)} · ${esc(v.cor || '-')}</div></div>
            <button type="button" class="btn btn-sm btn-outline-primary" onclick="abrirPedidoLocacao(${v.id_veiculo})">Alugar</button>
        </div>`).join('') : '<span class="text-muted small">Nenhum veículo livre no momento. Volte mais tarde.</span>';
}

function cartaoLocacaoCliente(l) {
    return `<div class="d-flex flex-wrap gap-3 align-items-start">
        ${fotoVeiculo(l.foto_url, 132, 92)}
        <div class="flex-grow-1" style="min-width:200px">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                <span class="fw-semibold fs-5">${esc(l.marca_modelo)}</span>
                ${l.placa ? `<span class="badge bg-dark font-monospace">${esc(l.placa)}</span>` : ''}
                ${badgeFaseLocacao(l)}
            </div>
            <div class="small text-muted mb-2">${esc(l.ano)} · ${esc(l.cor || '-')}</div>
            <div class="row g-2 small">
                <div class="col-6 col-md-4"><div class="text-muted">Retirada</div><div class="fw-semibold">${dataBR(l.data_retirada)}</div></div>
                <div class="col-6 col-md-4"><div class="text-muted">Devolução</div><div class="fw-semibold">${dataBR(l.data_devolucao)}</div></div>
                <div class="col-12 col-md-4"><div class="text-muted">Período</div><div class="fw-semibold">${plural(Number(l.dias), 'dia', 'dias')}</div></div>
            </div>
            ${l.status === 'ativa' ? `<div class="mt-2">${prazoDevolucao(l)}</div>` : ''}
            ${(l.fase === 'aprovada' || l.fase === 'aguardando_retirada') && !l.com_supervisor ? '<div class="small text-muted mt-1">Antes de sair com o carro, faça a vistoria de retirada. Ela comprova o estado em que você recebeu o veículo e precisa da assinatura do supervisor (testemunha).</div>' : ''}
            ${blocoVistoriasLocacao(l, true)}
            ${acaoVistoriaCliente(l) ? `<div class="mt-2">${acaoVistoriaCliente(l)}</div>` : ''}
            ${l.status === 'pendente' ? '<div class="small text-muted mt-2">A empresa ainda vai aprovar o seu pedido.</div>' : ''}
            ${l.status === 'cancelada' && l.motivo_recusa ? `<div class="alert alert-secondary small py-2 mt-2 mb-0"><strong>Cancelada pela empresa:</strong> ${esc(l.motivo_recusa)}</div>` : ''}
            ${l.status === 'recusada' && l.motivo_recusa ? `<div class="alert alert-secondary small py-2 mt-2 mb-0"><strong>Motivo da recusa:</strong> ${esc(l.motivo_recusa)}</div>` : ''}
            ${l.status === 'devolvida' && l.devolvido_em ? `<div class="small text-muted mt-2">Devolvido em ${dataBR(l.devolvido_em)}</div>` : ''}
            ${l.observacao ? `<div class="small text-muted mt-1"><i class="bi bi-chat-left-text me-1"></i>${esc(l.observacao)}</div>` : ''}
        </div>
        ${l.status === 'pendente' ? `<button type="button" class="btn btn-sm btn-outline-danger" onclick="cancelarLocacao(${l.id_locacao})"><i class="bi bi-x-lg me-1"></i>Cancelar pedido</button>` : ''}
    </div>`;
}

async function carregarMinhasLocacoes() {
    const box = document.getElementById('lista-minhas-locacoes');
    await buscarMinhasLocacoes();
    box.innerHTML = minhasLocacoes.length ? minhasLocacoes.map(l => `<div class="cartao">${cartaoLocacaoCliente(l)}</div>`).join('')
        : `<div class="cartao text-center py-5"><i class="bi bi-calendar-x fs-1 text-muted"></i><p class="text-muted mt-2 mb-3">Você ainda não fez nenhum pedido de locação.</p>
           <a href="#locar" data-secao="locar" class="btn btn-primary">Alugar um veículo</a></div>`;
    religarLinks(box);
}

async function carregarVeiculosDisponiveis() {
    const grade = document.getElementById('grade-veiculos');
    if (minhaCnh === null) await buscarMinhasLocacoes();
    document.getElementById('aviso-cnh').innerHTML = avisoCnh();
    const j = await getJson('../../backend/api/roteador.php?acao=locacao_veiculos');
    disponiveis = j.dados || [];
    grade.innerHTML = disponiveis.length ? disponiveis.map(v => `
        <div class="col-sm-6 col-xl-4">
            <div class="cartao h-100 d-flex flex-column p-0 overflow-hidden">
                ${v.foto_url ? `<img src="${esc(v.foto_url)}" alt="${esc(v.marca_modelo)}" style="width:100%;aspect-ratio:16/10;object-fit:cover">`
                    : '<div class="d-flex align-items-center justify-content-center bg-light text-muted" style="aspect-ratio:16/10"><i class="bi bi-car-front display-5"></i></div>'}
                <div class="p-3 d-flex flex-column flex-grow-1">
                    <div class="fw-semibold fs-5">${esc(v.marca_modelo)}</div>
                    <div class="text-muted small mb-3"><i class="bi bi-calendar3 me-1"></i>${esc(v.ano)} <span class="mx-1">·</span><i class="bi bi-palette me-1"></i>${esc(v.cor || '-')}</div>
                    <span class="badge bg-success-subtle text-success border border-success-subtle align-self-start mb-3"><i class="bi bi-check-circle me-1"></i>Disponível</span>
                    <button type="button" class="btn btn-primary mt-auto" onclick="abrirPedidoLocacao(${v.id_veiculo})"><i class="bi bi-key me-1"></i>Alugar este veículo</button>
                </div>
            </div>
        </div>`).join('') : '<div class="col-12"><div class="cartao text-center py-5 text-muted"><i class="bi bi-car-front fs-1"></i><p class="mt-2 mb-0">Nenhum veículo disponível no momento. Volte mais tarde.</p></div></div>';
}

let modalLocacao;
function atualizarDiasPedido() {
    const r = document.getElementById('locacao-retirada').value, d = document.getElementById('locacao-devolucao').value;
    document.getElementById('locacao-devolucao').min = r || hojeISO();
    document.getElementById('locacao-dias').textContent = r && d && d >= r ? `Período: ${plural(qtdDias(r, d), 'dia', 'dias')} (${dataBR(r)} a ${dataBR(d)})` : '';
}
function abrirPedidoLocacao(id) {
    const v = disponiveis.find(x => Number(x.id_veiculo) === Number(id));
    if (!v) return;
    document.getElementById('locacao-id-veiculo').value = v.id_veiculo;
    document.getElementById('locacao-veiculo').innerHTML = `${fotoVeiculo(v.foto_url, 96, 66)}<div><div class="fw-semibold">${esc(v.marca_modelo)}</div><div class="small text-muted">${esc(v.ano)} · ${esc(v.cor || '-')}</div></div>`;
    const hoje = hojeISO();
    const ret = document.getElementById('locacao-retirada');
    ret.min = hoje; ret.value = hoje;
    document.getElementById('locacao-devolucao').value = somarDias(hoje, 2);
    document.getElementById('locacao-obs').value = '';
    document.getElementById('locacao-erro').classList.add('d-none');
    atualizarDiasPedido();
    modalLocacao = modalLocacao || new bootstrap.Modal(document.getElementById('modal-locacao'));
    modalLocacao.show();
}
async function cancelarLocacao(id) {
    if (!confirm('Cancelar este pedido de locação?')) return;
    const j = await postar('cancelar_locacao', { id_locacao: id });
    avisar(j.sucesso ? j.mensagem : j.erro, j.sucesso ? 'success' : 'danger');
    carregarMinhasLocacoes(); carregarInicioCliente();
}
// Links internos (#locar, #locacoes) criados depois que a página carregou
function religarLinks(raiz) {
    raiz.querySelectorAll('[data-secao]').forEach(a => a.addEventListener('click', (ev) => { ev.preventDefault(); abrirSecao(a.dataset.secao); }));
}

if (IS_CLIENTE) {
    document.getElementById('locacao-retirada').addEventListener('change', atualizarDiasPedido);
    document.getElementById('locacao-devolucao').addEventListener('change', atualizarDiasPedido);
    document.getElementById('form-locacao').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const btn = document.getElementById('locacao-enviar');
        const erro = document.getElementById('locacao-erro');
        btn.disabled = true;
        const j = await postar('solicitar_locacao', Object.fromEntries(new FormData(ev.target)));
        btn.disabled = false;
        if (!j.sucesso) { erro.textContent = j.erro; erro.classList.remove('d-none'); return; }
        modalLocacao.hide();
        avisar(j.mensagem);
        carregarInicioCliente();
        carregadas.locacoes = false; carregadas.locar = false;
        abrirSecao('locacoes');
    });
}

// ---------- Gestão (admin e supervisor) ----------
let locacoesGestor = [];
async function carregarLocacoesGestor() {
    const tbody = document.getElementById('tbody-locacoes');
    if (!tbody) return;
    const filtro = document.getElementById('busca-locacoes-status').value;
    const j = await getJson('../../backend/api/roteador.php?acao=listar_locacoes&filtro=' + encodeURIComponent(filtro));
    locacoesGestor = j.dados || [];
    const tudo = filtro ? (await getJson('../../backend/api/roteador.php?acao=listar_locacoes')).dados || [] : locacoesGestor;
    const cont = (f) => tudo.filter(f).length;
    document.getElementById('kpis-locacoes').innerHTML = [
        kpi('bi-hourglass-split', 'Aguardando aprovação', cont(l => l.status === 'pendente'), 'Pedidos dos clientes', '#b07c00'),
        kpi('bi-key', 'Em andamento', cont(l => ['em_andamento', 'atrasada'].includes(l.fase)), `${cont(l => ['aprovada', 'aguardando_retirada'].includes(l.fase))} aguardando retirada`),
        kpi('bi-exclamation-triangle', 'Devolução atrasada', cont(l => l.fase === 'atrasada'), 'Passaram da data combinada', COR.nao),
        kpi('bi-calendar-event', 'Devolvem hoje', cont(l => l.fase === 'em_andamento' && Number(l.dias_para_devolver) === 0), 'Prazo termina hoje'),
    ].join('');
    tbody.innerHTML = locacoesGestor.length ? locacoesGestor.map(l => `
        <tr>
            <td>
                <div class="d-flex align-items-center gap-2">
                    ${avatar(l.cliente_foto_url, l.cliente_nome, 36)}
                    <div>
                        <a href="#" class="fw-semibold text-decoration-none" onclick="abrirFichaCliente(${l.id_cliente}); return false;" title="Ver dados completos e histórico">${esc(l.cliente_nome)} <i class="bi bi-person-vcard small"></i></a>
                        <div class="small text-muted">${esc(l.cliente_email)}${l.cliente_telefone ? ' · ' + esc(l.cliente_telefone) : ''}</div>
                        <div class="small ${l.cnh_vence_antes && l.status === 'pendente' ? 'text-danger fw-semibold' : 'text-muted'}">CNH ${esc(l.categoria_cnh || '-')} · ${l.validade_cnh ? 'vence ' + dataBR(l.validade_cnh) : 'não cadastrada'}</div>
                    </div>
                </div>
            </td>
            <td>
                <div class="d-flex align-items-center gap-2">
                    ${fotoVeiculo(l.veiculo_foto_url, 64, 46)}
                    <div><div class="fw-semibold">${esc(l.marca_modelo)}</div><span class="badge bg-dark font-monospace">${esc(l.placa)}</span></div>
                </div>
            </td>
            <td class="small">
                ${badgeFaseLocacao(l)}
                <div class="fw-semibold mt-1">${dataBR(l.data_retirada)} a ${dataBR(l.data_devolucao)} <span class="text-muted fw-normal">(${plural(Number(l.dias), 'dia', 'dias')})</span></div>
                ${l.observacao ? `<div class="text-muted"><i class="bi bi-chat-left-text me-1"></i>${esc(l.observacao)}</div>` : ''}
                <div class="mt-1">${prazoDevolucao(l)}</div>
                ${l.status === 'recusada' && l.motivo_recusa ? `<div class="text-muted">Motivo: ${esc(l.motivo_recusa)}</div>` : ''}
                ${l.avaliado_por_nome && l.status !== 'pendente' ? `<div class="text-muted">${l.status === 'recusada' ? 'Recusada' : 'Aprovada'} por ${esc(l.avaliado_por_nome)}</div>` : ''}
                ${l.status === 'devolvida' ? `<div class="text-muted">Devolvida em ${dataBR(l.devolvido_em)}${l.km_devolucao ? ' · ' + Number(l.km_devolucao).toLocaleString('pt-BR') + ' km' : ''}</div>` : ''}
                ${l.status === 'cancelada' && l.motivo_recusa ? `<div class="text-muted">Cancelada: ${esc(l.motivo_recusa)}</div>` : ''}
                ${['ativa', 'devolvida'].includes(l.status) ? `<div class="text-muted">Testemunha: ${esc(l.testemunha_nome || 'sem supervisor')}</div>` : ''}
                ${blocoVistoriasLocacao(l, false)}
            </td>
            <td class="text-end">
                <div class="d-inline-flex flex-column gap-1">
                ${l.status === 'pendente' ? `
                    <button type="button" class="btn btn-sm btn-success text-nowrap" onclick="aprovarLocacao(${l.id_locacao})"><i class="bi bi-check-lg me-1"></i>Aprovar</button>
                    <button type="button" class="btn btn-sm btn-outline-danger text-nowrap" onclick="abrirAcaoLocacao('recusar', ${l.id_locacao})"><i class="bi bi-x-lg me-1"></i>Recusar</button>` : ''}
                ${l.status === 'ativa' && l.vistorias.devolucao && l.vistorias.devolucao.situacao === 'concluida'
                    ? `<button type="button" class="btn btn-sm btn-primary" onclick="abrirAcaoLocacao('devolver', ${l.id_locacao})"><i class="bi bi-box-arrow-in-down me-1"></i>Devolução</button>`
                    : l.status === 'ativa' && l.vistorias.retirada && l.vistorias.retirada.situacao === 'concluida'
                        ? '<span class="small text-muted" title="A devolução é registrada depois da vistoria de devolução assinada pelo cliente e pela testemunha">Aguardando vistoria de devolução</span>' : ''}
                ${IS_SUPERVISOR && l.proxima_vistoria && (l.proxima_vistoria !== 'retirada' || l.data_retirada <= hojeISO())
                    ? `<a href="vistorias/realizar_vistoria.html?locacao=${l.id_locacao}" class="btn btn-sm ${l.vistorias[l.proxima_vistoria] ? 'btn-warning fw-semibold' : 'btn-outline-primary'} text-nowrap"
                          title="Registrar a vistoria com o cliente presente"><i class="bi bi-clipboard2-check me-1"></i>${l.vistorias[l.proxima_vistoria] ? 'Refazer' : 'Vistoriar'} ${l.proxima_vistoria === 'retirada' ? 'retirada' : 'devolução'}</a>` : ''}
                ${l.status === 'ativa' && !(l.vistorias.retirada && l.vistorias.retirada.situacao === 'concluida')
                    ? `<button type="button" class="btn btn-sm btn-outline-secondary" onclick="abrirAcaoLocacao('cancelar', ${l.id_locacao})" title="Cliente não retirou o veículo"><i class="bi bi-x-lg me-1"></i>Cancelar</button>` : ''}
                </div>
            </td>
        </tr>`).join('') : '<tr><td colspan="4" class="text-center py-4 text-muted">Nenhuma locação aqui.</td></tr>';
}

async function aprovarLocacao(id) {
    const l = locacoesGestor.find(x => Number(x.id_locacao) === id);
    let msg = `Aprovar a locação do ${l.marca_modelo} (${l.placa}) para ${l.cliente_nome}, de ${dataBR(l.data_retirada)} a ${dataBR(l.data_devolucao)}?`;
    if (l.cnh_vence_antes) msg += '\n\nAtenção: a CNH do cliente vence antes da devolução.';
    if (!confirm(msg)) return;
    const j = await postar('aprovar_locacao', { id_locacao: id });
    avisar(j.sucesso ? j.mensagem : j.erro, j.sucesso ? 'success' : 'danger');
    carregarLocacoesGestor();
}

let modalAcao, acaoAtual = null;
function abrirAcaoLocacao(tipo, id) {
    const l = locacoesGestor.find(x => Number(x.id_locacao) === id);
    acaoAtual = { tipo, id };
    const recusar = tipo === 'recusar' || tipo === 'cancelar';
    document.getElementById('titulo-acao-locacao').innerHTML = tipo === 'recusar' ? '<i class="bi bi-x-circle me-1"></i>Recusar pedido'
        : tipo === 'cancelar' ? '<i class="bi bi-x-circle me-1"></i>Cancelar locação aprovada' : '<i class="bi bi-box-arrow-in-down me-1"></i>Registrar devolução';
    document.getElementById('acao-locacao-resumo').innerHTML = `<strong>${esc(l.marca_modelo)}</strong> (${esc(l.placa)}) · ${esc(l.cliente_nome)}<br>${dataBR(l.data_retirada)} a ${dataBR(l.data_devolucao)}`;
    const ret = l.vistorias.retirada, dev = l.vistorias.devolucao;
    const comAvaria = (x) => x && x.status_conformidade === 'nao_conforme';
    document.getElementById('acao-locacao-campo').innerHTML = recusar
        ? `<label for="acao-motivo" class="form-label fw-semibold">Motivo ${tipo === 'cancelar' ? 'do cancelamento' : 'da recusa'}</label><textarea id="acao-motivo" class="form-control" rows="3" maxlength="255" required placeholder="O cliente vai ver esta mensagem"></textarea>`
        : `<div class="row g-2 small">
               <div class="col-6"><div class="p-2 border rounded h-100"><div class="text-muted">Retirada</div>
                   <a href="vistorias/visualizar_vistoria.html?id=${ret.id_execucao}" target="_blank">Vistoria #${ret.id_execucao}</a>
                   <div class="${comAvaria(ret) ? 'text-danger' : 'text-success'} fw-semibold">${comAvaria(ret) ? 'Com avaria' : 'Sem avaria'}</div>
                   <div>${Number(ret.km_rodado).toLocaleString('pt-BR')} km</div></div></div>
               <div class="col-6"><div class="p-2 border rounded h-100"><div class="text-muted">Devolução</div>
                   <a href="vistorias/visualizar_vistoria.html?id=${dev.id_execucao}" target="_blank">Vistoria #${dev.id_execucao}</a>
                   <div class="${comAvaria(dev) ? 'text-danger' : 'text-success'} fw-semibold">${comAvaria(dev) ? 'Com avaria' : 'Sem avaria'}</div>
                   <div>${Number(dev.km_rodado).toLocaleString('pt-BR')} km (${plural(Number(dev.km_rodado) - Number(ret.km_rodado), 'km rodado', 'km rodados')})</div></div></div>
           </div>
           ${comAvaria(dev) && !comAvaria(ret) ? '<div class="alert alert-danger small py-2 mt-2 mb-0"><i class="bi bi-exclamation-triangle me-1"></i>O carro saiu sem avaria e voltou com avaria: a vistoria de retirada assinada comprova o estado na entrega.</div>' : ''}
           <div class="form-text mt-2">${Number(dev.enviado_manutencao) === 1 ? 'Na aprovação da vistoria foi pedido manutenção: o veículo vai direto para a manutenção.' : 'O veículo volta a ficar disponível para locação.'}</div>`;
    const btn = document.getElementById('acao-locacao-enviar');
    btn.className = 'btn ' + (recusar ? 'btn-danger' : 'btn-primary');
    btn.innerHTML = tipo === 'recusar' ? 'Recusar pedido' : tipo === 'cancelar' ? 'Cancelar locação' : 'Confirmar devolução';
    document.getElementById('acao-locacao-erro').classList.add('d-none');
    modalAcao = modalAcao || new bootstrap.Modal(document.getElementById('modal-acao-locacao'));
    modalAcao.show();
}
if (IS_GESTOR) {
    document.getElementById('form-acao-locacao').addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const t = acaoAtual.tipo;
        const j = t === 'devolver'
            ? await postar('registrar_devolucao', { id_locacao: acaoAtual.id })
            : await postar(t === 'recusar' ? 'recusar_locacao' : 'cancelar_locacao_gestor', { id_locacao: acaoAtual.id, motivo: document.getElementById('acao-motivo').value });
        if (!j.sucesso) {
            const e = document.getElementById('acao-locacao-erro');
            e.textContent = j.erro; e.classList.remove('d-none');
            return;
        }
        modalAcao.hide();
        avisar(j.mensagem);
        carregarLocacoesGestor();
        carregadas.frota = false;
    });
}


// ---------- Clientes: cadastros pendentes e ficha completa (admin e supervisor) ----------
let supervisoresAtivos = null;
async function carregarClientesPendentes() {
    const card = document.getElementById('card-clientes-pendentes');
    if (!card) return;
    const j = await getJson('../../backend/api/roteador.php?acao=clientes_pendentes');
    const lista = j.dados || [];
    card.classList.toggle('d-none', !lista.length);
    const badgeCli = document.getElementById('badge-clientes-pendentes');
    if (badgeCli) { badgeCli.textContent = lista.length; badgeCli.classList.toggle('d-none', !lista.length); }
    if (!lista.length) document.getElementById('alerta-clientes-pendentes')?.remove();
    if (!lista.length) return;
    if (!supervisoresAtivos) supervisoresAtivos = (await getJson('../../backend/api/roteador.php?acao=listar_pessoas')).supervisores || [];
    const opcoes = supervisoresAtivos.map(s => `<option value="${s.id_usuario}" ${Number(s.id_usuario) === MEU_ID ? 'selected' : ''}>${esc(s.nome)}</option>`).join('');
    document.getElementById('lista-clientes-pendentes').innerHTML = lista.map(c => `
        <div class="d-flex flex-wrap align-items-center gap-2 p-2 border rounded bg-light">
            <div class="flex-grow-1" style="min-width:220px">
                <a href="#" class="fw-semibold text-decoration-none" onclick="abrirFichaCliente(${c.id_usuario}); return false;">${esc(c.nome)} <i class="bi bi-person-vcard small"></i></a>
                <div class="small text-muted">${esc(c.email)} · CPF ${esc(c.cpf_formatado)} · ${esc(c.telefone || '-')}</div>
                <div class="small text-muted">CNH ${esc(c.categoria_cnh || '-')} · vence ${dataBR(c.validade_cnh)}${c.cidade ? ' · ' + esc(c.cidade) + '/' + esc(c.estado || '') : ''} · cadastrado em ${dataBR(c.criado_em)}</div>
            </div>
            <select class="form-select form-select-sm" style="max-width:210px" id="sup-cli-${c.id_usuario}" aria-label="Supervisor responsável">
                ${IS_ADMIN ? '<option value="">Supervisor responsável...</option>' : ''}${opcoes}
            </select>
            <button type="button" class="btn btn-sm btn-success" onclick="decidirCliente(${c.id_usuario}, true)"><i class="bi bi-check-lg me-1"></i>Aprovar</button>
            <button type="button" class="btn btn-sm btn-outline-danger" onclick="decidirCliente(${c.id_usuario}, false)"><i class="bi bi-x-lg me-1"></i>Recusar</button>
        </div>`).join('');
}
async function decidirCliente(id, aprovar) {
    if (!aprovar && !confirm('Recusar este cadastro? Os dados enviados pelo cliente serão apagados.')) return;
    const j = await postar(aprovar ? 'aprovar_cliente' : 'recusar_cliente', { id_usuario: id, id_supervisor: aprovar ? document.getElementById('sup-cli-' + id).value : '' });
    avisar(j.sucesso ? j.mensagem : j.erro, j.sucesso ? 'success' : 'danger');
    carregarClientesPendentes();
    carregadas.usuarios = false;
    if (document.getElementById('secao-usuarios').classList.contains('ativa')) carregarBusca('usuarios');
}

let modalFicha;
async function abrirFichaCliente(id) {
    const corpo = document.getElementById('corpo-ficha-cliente');
    corpo.innerHTML = '<span class="text-muted">Carregando...</span>';
    modalFicha = modalFicha || new bootstrap.Modal(document.getElementById('modal-ficha-cliente'));
    modalFicha.show();
    const j = await getJson('../../backend/api/roteador.php?acao=ficha_cliente&id=' + id);
    if (!j.sucesso) { corpo.innerHTML = `<div class="alert alert-danger">${esc(j.erro || 'Não foi possível carregar.')}</div>`; return; }
    const c = j.dados, r = c.resumo;
    const campo = (rot, val) => `<div class="col-6 col-md-4"><div class="small text-muted">${rot}</div><div class="fw-semibold">${val || '-'}</div></div>`;
    const idade = c.data_nascimento ? Math.floor((Date.now() - new Date(c.data_nascimento + 'T12:00:00')) / 31557600000) : null;
    const cnhVencida = c.validade_cnh && c.validade_cnh < hojeISO();
    const endereco = [c.logradouro && `${c.logradouro}, ${c.numero || 's/n'}`, c.bairro, c.cidade && `${c.cidade}/${c.estado || ''}`, c.cep].filter(Boolean).join(' · ');
    corpo.innerHTML = `
        <div class="d-flex align-items-center gap-3 mb-3">
            ${avatar(c.foto_url, c.nome, 56)}
            <div>
                <div class="fs-5 fw-semibold">${esc(c.nome)} ${c.status === 'pendente' ? '<span class="badge bg-success">Aguardando aprovação</span>' : c.status === 'inativo' ? '<span class="badge bg-secondary">Desativado</span>' : ''}</div>
                <div class="small text-muted">Cliente desde ${dataBR(c.criado_em)} · Supervisor responsável: ${esc(c.supervisor_nome || 'não definido')}</div>
            </div>
        </div>
        <div class="row g-3 mb-3">
            ${campo('CPF', esc(c.cpf_formatado))}
            ${campo('Nascimento', c.data_nascimento ? `${dataBR(c.data_nascimento)} (${idade} anos)` : '-')}
            ${campo('Telefone', esc(c.telefone))}
            ${campo('E-mail', esc(c.email))}
            ${campo('CNH', c.cnh ? `${esc(c.cnh)} · categoria ${esc(c.categoria_cnh || '-')}` : '-')}
            ${campo('Validade da CNH', c.validade_cnh ? `<span class="${cnhVencida ? 'text-danger' : ''}">${dataBR(c.validade_cnh)}${cnhVencida ? ' (vencida)' : ''}</span>` : '-')}
            <div class="col-12"><div class="small text-muted">Endereço</div><div class="fw-semibold">${esc(endereco) || '-'}</div></div>
        </div>
        <div class="row g-2 mb-3 text-center">
            <div class="col-3"><div class="p-2 border rounded"><div class="fs-4 fw-bold">${r.total}</div><div class="small text-muted">locações</div></div></div>
            <div class="col-3"><div class="p-2 border rounded"><div class="fs-4 fw-bold">${r.devolvidas}</div><div class="small text-muted">devolvidas</div></div></div>
            <div class="col-3"><div class="p-2 border rounded ${r.com_avaria ? 'border-danger' : ''}"><div class="fs-4 fw-bold ${r.com_avaria ? 'text-danger' : ''}">${r.com_avaria}</div><div class="small text-muted">voltaram com avaria</div></div></div>
            <div class="col-3"><div class="p-2 border rounded ${r.atrasos ? 'border-warning' : ''}"><div class="fs-4 fw-bold">${r.atrasos}</div><div class="small text-muted">com atraso</div></div></div>
        </div>
        <div class="fw-semibold mb-2">Histórico de locações</div>
        ${c.locacoes.length ? `<div class="table-responsive"><table class="table table-sm align-middle mb-0">
            <thead><tr><th>Veículo</th><th>Período</th><th>Situação</th><th>Vistorias</th></tr></thead>
            <tbody>${c.locacoes.map(l => `<tr>
                <td><div class="fw-semibold">${esc(l.marca_modelo)}</div><span class="badge bg-dark font-monospace">${esc(l.placa)}</span></td>
                <td class="small">${dataBR(l.data_retirada)} a ${dataBR(l.data_devolucao)}${l.devolveu_atrasado ? '<div class="text-warning-emphasis">devolveu com atraso</div>' : ''}</td>
                <td class="small">${{ pendente: 'Aguardando aprovação', ativa: 'Em andamento', devolvida: 'Devolvida', recusada: 'Recusada', cancelada: 'Cancelada' }[l.status] || esc(l.status)}</td>
                <td class="small">
                    ${l.id_vistoria_retirada ? `<a href="vistorias/visualizar_vistoria.html?id=${l.id_vistoria_retirada}" target="_blank">Retirada</a> ${l.avaria_retirada ? '<span class="text-danger">(avaria)</span>' : '<span class="text-success">(ok)</span>'}` : '-'}
                    ${l.id_vistoria_devolucao ? `<br><a href="vistorias/visualizar_vistoria.html?id=${l.id_vistoria_devolucao}" target="_blank">Devolução</a> ${l.avaria_devolucao ? `<span class="text-danger">(avaria${l.avaria_nova ? ' nova' : ''})</span>` : '<span class="text-success">(ok)</span>'}` : ''}
                </td>
            </tr>`).join('')}</tbody></table></div>` : '<div class="text-muted small">Ainda não alugou nenhum veículo.</div>'}`;
}

document.addEventListener('DOMContentLoaded', () => {
    if (IS_GESTOR) carregarClientesPendentes();
    if (FILTRO_INICIAL) {
        const alvo = { checklists: 'busca-checklists-cat', locacoes: 'busca-locacoes-status' }[ABA_INICIAL] || 'busca-vistorias-status';
        if (document.getElementById(alvo)) document.getElementById(alvo).value = FILTRO_INICIAL;
    }
    abrirSecao(ABA_INICIAL);
    if (IS_CLIENTE) {
        carregarInicioCliente();
        return;
    }
    carregarPainel();
    carregarSolicitacoes();
    carregarUltimasVistorias();
});
