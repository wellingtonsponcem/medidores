// Painel do morador no celular.
//
// Inspirado no app da concessionária: saudação, "Minha última conta" com a
// rosca de quanto da fatura é seu, extrato das contas e detalhe de cada uma.
// Lê os mesmos dados que o app.js já carrega (window.state.agua/energia) e só
// desenha; nenhuma conta é recalculada aqui além de somas para exibição.
(function () {
  const auth = JSON.parse(localStorage.getItem('userAuth') || 'null');
  if (!auth) return;
  const perfil = auth.perfil;
  const ehAdmin = perfil === 'admin';
  const temCarro = ['wellington', 'admin'].includes(String(auth.nome || '').trim().toLowerCase());
  const semAgua = perfil === 'loja2';

  const UNIDADE = { casa1: 'Casa 1', casa2: 'Casa 2', casa3: 'Casa 3', loja2: 'Loja 2' };
  const ENDERECO = { casa1: 'Rua Inhambu', casa2: 'Rua Inhambu', casa3: 'Av. Brasil', loja2: 'Av. Brasil' };
  const MESES = ['JAN', 'FEV', 'MAR', 'ABR', 'MAI', 'JUN', 'JUL', 'AGO', 'SET', 'OUT', 'NOV', 'DEZ'];
  const CICLO_DIAS = 30;

  const ui = {
    servico: semAgua ? 'energia' : 'agua',
    tela: 'home',       // home | extrato | conta | analise
    contaIdx: 0,
    meses: 6,
    extratoMax: 12,
    carro: null,        // null = não buscado; {carregando} | resposta da api
    fatias: {},         // índice da fatia tocada por gráfico ({ home, carroFechada, carroDia })
    barra: null,        // índice do mês tocado nas barras
  };

  // ---------------------------------------------------------------- formatos
  const moeda = v => new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(Number(v) || 0);
  const num = (v, d = 1) => new Intl.NumberFormat('pt-BR', { minimumFractionDigits: 0, maximumFractionDigits: d }).format(Number(v) || 0);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const ico = n => `<span class="mx-ico" aria-hidden="true">${n}</span>`;

  function partes(raw) {
    const m = String(raw || '').match(/^(\d{4})-(\d{2})-(\d{2})/);
    return m ? { a: +m[1], m: +m[2], d: +m[3] } : null;
  }
  const dataBR = raw => { const p = partes(raw); return p ? `${String(p.d).padStart(2, '0')}/${String(p.m).padStart(2, '0')}/${p.a}` : '—'; };
  const mesRef = raw => { const p = partes(raw); return p ? `${MESES[p.m - 1]}/${p.a}` : '—'; };
  const mesCurto = raw => { const p = partes(raw); return p ? MESES[p.m - 1].charAt(0) + MESES[p.m - 1].slice(1).toLowerCase() : '?'; };
  function diasDesde(raw) {
    const p = partes(raw);
    if (!p) return null;
    const hoje = new Date(); hoje.setHours(0, 0, 0, 0);
    return Math.round((hoje - new Date(p.a, p.m - 1, p.d)) / 86400000);
  }
  function somaDias(raw, n) {
    const p = partes(raw);
    if (!p) return null;
    const d = new Date(p.a, p.m - 1, p.d + n);
    return `${String(d.getDate()).padStart(2, '0')}/${String(d.getMonth() + 1).padStart(2, '0')}`;
  }

  // ---------------------------------------------------------------- dados
  const linhas = () => (window.state && window.state[ui.servico]) || [];
  const medidor = () => (window.state && window.state.currentMeter) || 'rua_inhambu';
  const unidadeTxt = ehAdmin ? 'Administração' : `${UNIDADE[perfil] || ''} · ${ENDERECO[perfil] || ''}`;
  const kwhOuM3 = () => ui.servico === 'agua' ? 'm³' : 'kWh';

  // fatias da fatura: quem paga quanto. A "minha" é a do perfil logado.
  function fatias(r) {
    if (ui.servico === 'agua') {
      return [
        { nome: 'Casa 1', valor: r.valor_h1, consumo: r.consumo_h1, minha: perfil === 'casa1' },
        { nome: 'Casa 2', valor: r.valor_h2, consumo: r.consumo_h2, minha: perfil === 'casa2' },
        { nome: 'Casa 3', valor: r.valor_h3, consumo: r.consumo_h3, minha: perfil === 'casa3' },
        { nome: 'Área comum', valor: r.valor_servico, consumo: r.consumo_servico, comum: true },
      ].map(f => ({ ...f, valor: Number(f.valor) || 0, consumo: Number(f.consumo) || 0 }));
    }
    const brasil = (r.local_medidor || 'rua_inhambu') === 'av_brasil';
    const lista = brasil
      ? [{ nome: 'Loja 2', valor: r.valor_casa_1, consumo: r.consumo_casa_1, minha: perfil === 'loja2' },
         { nome: 'Casa 3', valor: r.valor_casa_2, consumo: r.consumo_casa_2, minha: perfil === 'casa3' }]
      : [{ nome: 'Casa 1', valor: r.valor_casa_1, consumo: r.consumo_casa_1, minha: perfil === 'casa1' },
         { nome: 'Casa 2', valor: r.valor_casa_2, consumo: r.consumo_casa_2, minha: perfil === 'casa2' }];
    const out = lista.map(f => ({ ...f, valor: Number(f.valor) || 0, consumo: Number(f.consumo) || 0 }));
    const resto = (Number(r.valor_fatura_total) || 0) - out.reduce((a, f) => a + f.valor, 0);
    if (resto > 0.5) out.push({ nome: 'Diferença da fatura', valor: resto, consumo: 0, comum: true });
    return out;
  }

  function minhaParte(r) {
    const f = fatias(r).find(x => x.minha);
    if (f) return { valor: f.valor, consumo: f.consumo };
    return { valor: Number(r.valor_fatura_total) || 0, consumo: Number(ui.servico === 'agua' ? r.consumo_cesan : r.consumo_total_edp) || 0 };
  }
  const tarifa = r => Number(ui.servico === 'agua' ? r.valor_por_m3 : r.valor_kwh) || 0;
  const fixo = r => ui.servico === 'energia' ? Number(r.valor_dividido_igual) || 0 : 0;

  // ---------------------------------------------------------------- peças
  function arcoPath(rad, a0, a1, cheia) {
    if (cheia) {
      return `M 50 ${50 - rad} A ${rad} ${rad} 0 1 1 50 ${50 + rad} A ${rad} ${rad} 0 1 1 50 ${50 - rad}`;
    }
    const x0 = 50 + rad * Math.cos(a0), y0 = 50 + rad * Math.sin(a0);
    const x1 = 50 + rad * Math.cos(a1), y1 = 50 + rad * Math.sin(a1);
    const big = (a1 - a0) > Math.PI ? 1 : 0;
    return `M ${x0.toFixed(2)} ${y0.toFixed(2)} A ${rad} ${rad} 0 ${big} 1 ${x1.toFixed(2)} ${y1.toFixed(2)}`;
  }

  function renderRosca({ chave, fs, centroTitulo, centroValor, centroSub, un, pctDe }) {
    const lista = fs.filter(f => f.valor > 0.004);
    if (!lista.length) return '';
    const total = lista.reduce((a, f) => a + f.valor, 0);
    const temMinha = lista.some(f => f.minha);
    const cinzas = ['#c9d3de', '#dde3ea', '#b7c3d0'];
    const tons = ['var(--mx-accent)', 'var(--mx-accent-2)', '#5b6b7d', '#c9d3de', '#94a3b8', '#dbe4ee'];
    let ang = -Math.PI / 2, ci = 0;
    const rawSel = ui.fatias[chave];
    const sel = typeof rawSel === 'number' && lista[rawSel] ? rawSel : null;
    const halos = [];

    const arcos = lista.map((f, i) => {
      const cor = f.cor || (f.minha ? 'var(--mx-accent)' : (temMinha ? cinzas[ci++ % cinzas.length] : tons[i % tons.length]));
      const sweep = total > 0 ? (f.valor / total) * Math.PI * 2 : 0;
      const cheia = lista.length === 1 || sweep >= Math.PI * 1.999;
      const gap = !cheia ? Math.min(0.04, sweep * 0.25) : 0;
      const a0 = ang + gap / 2;
      const a1 = ang + sweep - gap / 2;
      f._cor = cor;
      f.mid = ang + sweep / 2;
      f.pct = total > 0 ? (f.valor / total) * 100 : 0;
      ang += sweep;

      const ativa = sel === i;
      const cls = ['arco', sel !== null && !ativa ? 'dim' : ''].filter(Boolean).join(' ');
      if (ativa) {
        halos.push(`<path class="halo" d="${arcoPath(44, a0, a1, cheia)}" fill="none" stroke="${cor}" stroke-width="14" stroke-opacity="0.28" pointer-events="none" />`);
      }
      return `<path class="${cls}" data-fatia="${i}" d="${arcoPath(42, a0, a1, cheia)}" fill="none" stroke="${cor}" stroke-width="${ativa ? 13 : 12}" />`;
    }).join('');

    let tipHtml = '';
    if (sel !== null) {
      const f = lista[sel];
      const cos = Math.cos(f.mid), sin = Math.sin(f.mid);
      const lx = Math.max(8, Math.min(92, 50 + 38 * cos));
      const ly = Math.max(10, Math.min(90, 50 + 38 * sin));
      const tx = cos < -0.15 ? -15 : (cos > 0.15 ? -85 : -50);
      const ty = sin < -0.15 ? -20 : (sin > 0.15 ? -80 : -50);
      const label = f.rotulo || f.nome;
      const detalhe = f.consumo > 0
        ? `${num(f.consumo, 1)} ${un} · ${num(f.pct, 0)}%`
        : `${num(f.pct, 0)}% ${pctDe || 'do total'}`;
      tipHtml = `<div class="mx-rosca-tip" style="left:${lx.toFixed(1)}%;top:${ly.toFixed(1)}%;transform:translate(${tx}%,${ty}%)">
        <strong>${esc(label)}</strong>
        <span>Valor: ${moeda(f.valor)}</span>
        <small>${esc(detalhe)}</small>
      </div>`;
    }

    return `<div class="mx-rosca-box" data-rosca="${esc(chave)}">
      <div class="mx-rosca" role="img" aria-label="${esc(centroTitulo)} ${esc(centroValor)}">
        <svg viewBox="-6 -6 112 112"><circle cx="50" cy="50" r="42" fill="none" stroke="#eef2f6" stroke-width="12" />${halos.join('')}${arcos}</svg>
        <div class="centro"><small>${esc(centroTitulo)}</small><b>${esc(centroValor)}</b>
          ${centroSub ? `<small>${esc(centroSub)}</small>` : ''}</div>
        ${tipHtml}
      </div>
      <ul class="mx-legenda">
        ${lista.map((f, i) => `<li data-fatia="${i}" class="${[f.minha ? 'minha' : '', sel === i ? 'ativa' : ''].filter(Boolean).join(' ')}"><i style="background:${f._cor}"></i>
          <span>${esc(f.rotulo || f.nome)}</span><b>${moeda(f.valor)}</b></li>`).join('')}
      </ul>
    </div>`;
  }

  function rosca(r) {
    const fs = fatias(r).map(f => ({ ...f, rotulo: f.minha ? `Sua casa (${f.nome})` : f.nome }));
    const total = fs.reduce((a, f) => a + f.valor, 0);
    const meu = fs.find(f => f.minha);
    return renderRosca({
      chave: 'home',
      fs,
      centroTitulo: meu ? 'Sua parte' : 'Valor total',
      centroValor: moeda(meu ? meu.valor : total),
      centroSub: meu ? `de ${moeda(total)}` : '',
      un: kwhOuM3(),
      pctDe: 'da fatura',
    });
  }

  function roscaCarroFechada(f) {
    if (!f || !f.casa2_valor) return '';
    const totalV = Math.max(Number(f.casa2_valor) || 0, Number(f.carro_valor) || 0);
    const carroV = Math.min(totalV, Number(f.carro_valor) || 0);
    const casaV = Math.max(0, totalV - carroV);
    const carroK = Number(f.carro_kwh) || 0;
    const casaK = Math.max(0, (Number(f.casa2_kwh) || 0) - carroK);
    return renderRosca({
      chave: 'carroFechada',
      fs: [
        { nome: 'Só o carro', valor: carroV, consumo: carroK, minha: true },
        { nome: 'Casa 2 (sem o carro)', valor: casaV, consumo: casaK },
      ],
      centroTitulo: 'Casa 2 (geral)',
      centroValor: moeda(f.casa2_valor),
      centroSub: `${num(f.casa2_kwh, 1)} kWh`,
      un: 'kWh',
      pctDe: 'da Casa 2',
    });
  }

  function roscaCarroPeriodo(c) {
    if (!c || !c.ok || !c.cargas || !c.cargas.length) return '';
    const porDia = new Map();
    c.cargas.forEach(k => {
      const chaveDia = k.data || 'sem-data';
      const cur = porDia.get(chaveDia) || { nome: k.data ? dataBR(k.data).slice(0, 5) : 'Recarga', valor: 0, consumo: 0 };
      cur.valor += Number(k.valor) || 0;
      cur.consumo += Number(k.kwh) || 0;
      porDia.set(chaveDia, cur);
    });
    const ordenadas = Array.from(porDia.values());
    let fs = ordenadas;
    if (ordenadas.length > 5) {
      const maiores = ordenadas.slice(0, 4);
      const resto = ordenadas.slice(4).reduce((acc, x) => ({
        nome: 'Demais dias',
        valor: acc.valor + x.valor,
        consumo: acc.consumo + x.consumo,
      }), { nome: 'Demais dias', valor: 0, consumo: 0 });
      fs = [...maiores, resto];
    }
    const tonsCarro = ['#0f766e', '#14b8a6', '#5eead4', '#5b6b7d', '#94a3b8'];
    fs = fs.map((x, i) => ({ ...x, cor: tonsCarro[i % tonsCarro.length] }));
    return renderRosca({
      chave: 'carroDia',
      fs,
      centroTitulo: 'Só o carro',
      centroValor: moeda(c.valor),
      centroSub: `${num(c.kwh, 1)} kWh`,
      un: 'kWh',
      pctDe: 'das recargas',
    });
  }

  function faixaPeriodo(r) {
    const dias = diasDesde(r.data_leitura);
    if (dias === null) return '';
    const pct = Math.max(4, Math.min(100, (dias / CICLO_DIAS) * 100));
    const titulo = ui.servico === 'agua' ? 'Água deste mês em andamento' : 'Energia deste mês em andamento';
    const prox = dias >= CICLO_DIAS ? 'A próxima leitura já deve chegar.' : `Próxima leitura por volta de ${somaDias(r.data_leitura, CICLO_DIAS)}.`;
    return `<section class="mx-faixa">
      <small>Período em aberto</small>
      <h1>${titulo}</h1>
      <div class="mx-barra" aria-hidden="true"><i style="width:${pct}%"></i></div>
      <p>${dias} dia${dias === 1 ? '' : 's'} desde a última leitura (${dataBR(r.data_leitura)}). ${prox}</p>
    </section>`;
  }

  function cartaoCarroResumo() {
    const c = ui.carro;
    let corpo;
    if (!c || c.carregando) corpo = `<div class="mx-esq" style="margin-top:16px;width:70%"></div><div class="mx-esq" style="margin-top:10px;width:45%"></div>`;
    else if (c.erroRede) corpo = `<p class="mx-nota">Não consegui buscar as recargas agora.</p>`;
    else if (!c.configurado) corpo = `<p class="mx-nota">As recargas ainda não estão conectadas. O administrador conecta o Ganpo no painel admin.</p>`;
    else if (!c.ok) corpo = `<p class="mx-nota">${esc(c.erro)}</p>`;
    else corpo = `
      <dl class="mx-grade">
        <div><dt>Gasto com recargas</dt><dd>${moeda(c.valor)}</dd></div>
        <div><dt>Energia</dt><dd>${num(c.kwh, 1)} kWh</dd></div>
      </dl>
      <div class="mx-pilha"><button class="mx-btn contorno" data-ir="carro">${ico('ev_station')}Ver recargas</button></div>`;
    return `<section class="mx-card">
      <div class="mx-carro-topo">${ico('electric_car')}<div><h2>Recargas do carro</h2>
        <p>${c && c.de ? `Desde ${dataBR(c.de)} · última conta` : 'Desde a última conta'}</p></div></div>
      ${corpo}</section>`;
  }

  function seletorMedidor() {
    if (!ehAdmin || ui.servico !== 'energia') return '';
    const m = medidor();
    return `<div class="mx-seg" role="group" aria-label="Medidor">
      <button data-medidor="rua_inhambu" class="${m === 'rua_inhambu' ? 'on' : ''}">Rua Inhambu</button>
      <button data-medidor="av_brasil" class="${m === 'av_brasil' ? 'on' : ''}">Av. Brasil</button></div>`;
  }

  // Sem conta nenhuma: para o admin é medidor vazio; para o morador, quase
  // sempre é quem acabou de chegar (as contas de antes ficam com o anterior).
  function vazioSemContas() {
    if (ehAdmin) return '<div class="mx-vazio">Ainda não há contas lançadas aqui.</div>';
    const servico = ui.servico === 'agua' ? 'água' : 'energia';
    // a data da última conta da energia vem junto das recargas do carro
    const ultima = ui.servico === 'energia' && ui.carro && ui.carro.de ? ui.carro.de : null;
    const quando = ultima ? ` A próxima leitura deve chegar por volta de ${somaDias(ultima, CICLO_DIAS)}.` : '';
    return `<div class="mx-vazio"><b>Sua primeira conta de ${servico} ainda não chegou.</b>
      <p>Aqui aparecem só as contas lidas depois que você entrou na casa; as anteriores ficam com quem morava antes.${quando}</p></div>`;
  }

  // ---------------------------------------------------------------- telas
  function telaHome() {
    const arr = linhas();
    if (!arr.length) {
      const carregando = !window.state || window.__mxEspera;
      return `<div class="mx-corpo sem-faixa">${seletorMedidor()}<section class="mx-card">
        ${carregando ? '<div class="mx-esq" style="width:60%"></div><div class="mx-esq" style="margin-top:12px"></div>' :
          vazioSemContas()}</section>
        ${ui.servico === 'energia' && temCarro ? cartaoCarroResumo() : ''}</div>`;
    }
    const r = arr[0];
    const eu = minhaParte(r);
    const f = fixo(r);
    const nota = f > 0
      ? `<p class="mx-nota">A iluminação pública (${moeda(f)}) é dividida igualmente: ${moeda(f / 2)} para cada casa. O resto é pelo consumo, a ${moeda(tarifa(r))} o kWh.</p>`
      : '';
    return `${faixaPeriodo(r)}
      <div class="mx-corpo">
        <section class="mx-card">
          <h2>${ehAdmin ? 'Última conta' : 'Minha última conta'}</h2>
          ${seletorMedidor() ? `<div style="margin-top:12px">${seletorMedidor()}</div>` : ''}
          <h3>Detalhes da conta</h3>
          <dl class="mx-grade">
            <div><dt>Mês</dt><dd>${mesRef(r.data_leitura)}</dd></div>
            <div><dt>${ehAdmin ? 'Fatura' : 'Sua parte'}</dt><dd>${moeda(eu.valor)}</dd></div>
            <div><dt>Leitura em</dt><dd>${dataBR(r.data_leitura)}</dd></div>
            <div><dt>Consumo</dt><dd>${num(eu.consumo, 1)} ${kwhOuM3()}</dd></div>
          </dl>
          <div class="mx-pilha"><button class="mx-btn cheio" data-conta="0">${ico('receipt_long')}Ver detalhes da conta</button></div>
          ${rosca(r)}
          ${nota}
          <div class="mx-pilha">
            <button class="mx-btn contorno" data-ir="extrato">${ico('stacks')}Ver as últimas contas</button>
            <button class="mx-btn contorno" data-ir="analise">${ico('donut_large')}Análise de consumo</button>
          </div>
        </section>
        ${ui.servico === 'energia' && temCarro ? cartaoCarroResumo() : ''}
      </div>`;
  }

  function cabecalhoInterno(titulo) {
    return `<div class="mx-voltar"><button data-voltar aria-label="Voltar">${ico('arrow_back')}</button><h1>${esc(titulo)}</h1></div>`;
  }

  function telaExtrato() {
    const arr = linhas();
    const mostrar = arr.slice(0, ui.extratoMax);
    return `${cabecalhoInterno('Extrato')}
      <div class="mx-corpo sem-faixa">
        <div><p class="mx-sec">Últimas contas</p>
        <p class="mx-sub">${ui.servico === 'agua' ? 'Água (CESAN)' : 'Energia (EDP)'} · toque numa conta para ver o detalhe</p></div>
        ${mostrar.length ? `<ul class="mx-lista">${mostrar.map((r, i) => {
          const eu = minhaParte(r);
          return `<li><button class="mx-linha" data-conta="${i}">
            <span class="ponto"></span>
            <span><small>Referente</small><b>${mesRef(r.data_leitura)}</b></span>
            <span><small>Valor</small><b>${moeda(eu.valor)}</b></span>
            <span><small>Consumo</small><b>${num(eu.consumo, 1)} ${kwhOuM3()}</b></span>
            ${ico('chevron_right')}</button></li>`;
        }).join('')}</ul>` : '<div class="mx-card mx-vazio">Nenhuma conta ainda.</div>'}
        ${arr.length > mostrar.length ? `<button class="mx-btn contorno" style="justify-content:center" data-mais>Carregar mais contas</button>` : ''}
      </div>`;
  }

  function telaConta() {
    const arr = linhas();
    const r = arr[ui.contaIdx];
    if (!r) { ui.tela = 'home'; return telaHome(); }
    const eu = minhaParte(r);
    const f = fixo(r);
    const t = tarifa(r);
    const un = kwhOuM3();
    const totalConsumo = Number(ui.servico === 'agua' ? r.consumo_cesan : r.consumo_total_edp) || 0;
    const itens = [];
    if (!ehAdmin) {
      itens.push([`Consumo da sua casa`, `${num(eu.consumo, 2)} ${un} × ${moeda(t)}`, moeda(eu.consumo * t)]);
      if (f > 0) itens.push(['Iluminação pública (metade)', 'Dividida igual entre as casas', moeda(f / 2)]);
      itens.push(['Sua parte', '', moeda(eu.valor), true]);
    }
    itens.push([ui.servico === 'agua' ? 'Fatura da CESAN' : 'Fatura da EDP', `${num(totalConsumo, 2)} ${un} no relógio geral`, moeda(r.valor_fatura_total)]);
    if (f > 0) itens.push(['Iluminação pública na fatura', '', moeda(f)]);
    itens.push([`Preço do ${un}`, f > 0 ? 'Sem a iluminação pública' : '', moeda(t)]);
    fatias(r).filter(x => !x.minha).forEach(x => itens.push([x.nome, x.consumo ? `${num(x.consumo, 2)} ${un}` : '', moeda(x.valor)]));

    return `${cabecalhoInterno('Conta')}
      <div class="mx-corpo sem-faixa">
        <section class="mx-card">
          <div class="mx-total"><span>${ehAdmin ? 'Total da fatura' : 'Sua parte'}</span><b>${moeda(eu.valor)}</b></div>
          <div class="mx-ref"><span>Leitura em ${dataBR(r.data_leitura)}</span><b>Referente à<br>${mesRef(r.data_leitura)}</b></div>
          <p class="mx-chip ok" style="margin:12px 0 0">${ico('check_circle')}Rateio lançado</p>
          <ul class="mx-itens">${itens.map(([a, s, v, forte]) =>
            `<li class="${forte ? 'forte' : ''}"><span>${esc(a)}${s ? `<small>${esc(s)}</small>` : ''}</span><b>${esc(v)}</b></li>`).join('')}</ul>
          <div class="mx-blocos">
            <button class="mx-bloco" data-compartilhar>${ico('ios_share')}<b>Compartilhar resumo</b></button>
            <button class="mx-bloco" data-ir="analise">${ico('bar_chart')}<b>Análise de consumo</b></button>
          </div>
        </section>
      </div>`;
  }

  function telaAnalise() {
    const arr = linhas().slice(0, ui.meses).slice().reverse();
    const un = kwhOuM3();
    if (!arr.length) return `${cabecalhoInterno('Análise de consumo')}<div class="mx-corpo sem-faixa"><div class="mx-card mx-vazio">Sem contas para analisar.</div></div>`;
    const cons = arr.map(r => minhaParte(r).consumo);
    const vals = arr.map(r => minhaParte(r).valor);
    const max = Math.max(...cons, 0.0001);
    const media = cons.reduce((a, b) => a + b, 0) / cons.length;
    const ult = cons[cons.length - 1];
    const antes = cons.slice(0, -1);
    const mediaAntes = antes.length ? antes.reduce((a, b) => a + b, 0) / antes.length : 0;
    const dif = mediaAntes > 0 ? ((ult - mediaAntes) / mediaAntes) * 100 : null;
    let aviso = '';
    if (dif !== null && Math.abs(dif) >= 5) {
      aviso = dif > 0
        ? `<p class="mx-chip warn" style="margin-top:14px">${ico('trending_up')}Último mês ${num(dif, 0)}% acima da sua média</p>`
        : `<p class="mx-chip ok" style="margin-top:14px">${ico('trending_down')}Último mês ${num(-dif, 0)}% abaixo da sua média</p>`;
    }
    const sel = ui.barra !== null && arr[ui.barra] ? ui.barra : null;
    const tipBarra = sel !== null
      ? `<div class="mx-barra-tip"><span><b>${mesRef(arr[sel].data_leitura)}</b> · ${num(cons[sel], 1)} ${un}</span><strong>Valor: ${moeda(vals[sel])}</strong></div>`
      : '';
    const barrasHtml = `<div class="mx-barras-box">
          <div class="mx-barras" role="img" aria-label="Consumo por mês">
            ${arr.map((r, i) => {
              const cls = [i === arr.length - 1 ? 'atual' : '', sel === i ? 'sel' : '', sel !== null && sel !== i ? 'dim' : ''].filter(Boolean).join(' ');
              return `<div data-barra="${i}" class="${cls}">
              <em>${num(cons[i], 0)}</em><i style="height:${Math.max(3, (cons[i] / max) * 100)}%"></i>
              <span>${mesCurto(r.data_leitura)}</span></div>`;
            }).join('')}
          </div>${tipBarra}</div>`;
    return `${cabecalhoInterno('Análise de consumo')}
      <div class="mx-corpo sem-faixa">
        <section class="mx-card">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:8px">
            <h2 style="font-size:18px">${ehAdmin ? 'Consumo geral' : 'Seu consumo'} (${un})</h2>
            <div class="mx-seg" role="group" aria-label="Período">
              <button data-meses="6" class="${ui.meses === 6 ? 'on' : ''}">6 meses</button>
              <button data-meses="12" class="${ui.meses === 12 ? 'on' : ''}">1 ano</button></div>
          </div>
          ${barrasHtml}
          ${aviso}
          <div class="mx-num3">
            <div><small>Média</small><b>${num(media, 1)} ${un}</b></div>
            <div><small>Maior</small><b>${num(Math.max(...cons), 1)} ${un}</b></div>
            <div><small>Gasto médio</small><b>${moeda(vals.reduce((a, b) => a + b, 0) / vals.length)}</b></div>
          </div>
        </section>
      </div>`;
  }

  function telaCarro() {
    const c = ui.carro;
    let lista = '';
    let cardFechada = '';
    if (c && c.ok) {
      if (c.fechada && c.fechada.casa2_valor > 0) {
        const gFechada = roscaCarroFechada(c.fechada);
        if (gFechada) {
          cardFechada = `<section class="mx-card">
            <h2>Casa 2 × Carro</h2>
            <p class="mx-sub" style="margin-top:4px">Conta fechada de ${dataBR(c.fechada.de)} a ${dataBR(c.fechada.ate)}</p>
            ${gFechada}
          </section>`;
        }
      }
      lista = c.cargas && c.cargas.length
        ? `<p class="mx-sec" style="margin-top:4px">Recargas do período</p>
           <ul class="mx-lista">${c.cargas.map(k => `<li><div class="mx-linha" style="grid-template-columns:10px 1fr auto auto;cursor:default">
              <span class="ponto"></span>
              <span><small>${esc(dataBR(k.data))}</small><b style="white-space:normal">${esc(k.descricao || 'Recarga')}</b></span>
              <span style="text-align:right"><small>kWh</small><b>${num(k.kwh, 1)}</b></span>
              <span style="text-align:right;min-width:72px"><small>Valor</small><b>${moeda(k.valor)}</b></span></div></li>`).join('')}</ul>
           ${c.quantidade > c.cargas.length ? `<p class="mx-sub">Mostrando as ${c.cargas.length} mais recentes de ${c.quantidade}.</p>` : ''}`
        : '<div class="mx-card mx-vazio">Nenhuma recarga desde a última conta.</div>';
    }
    const gDia = c && c.ok ? roscaCarroPeriodo(c) : '';
    const resumo = c && c.ok ? `
      <section class="mx-card">
        <div class="mx-total"><span>Gasto com recargas</span><b>${moeda(c.valor)}</b></div>
        <div class="mx-ref"><span>Desde ${dataBR(c.de)}</span><b>até hoje</b></div>
        <dl class="mx-grade">
          <div><dt>Energia</dt><dd>${num(c.kwh, 1)} kWh</dd></div>
          <div><dt>Recargas</dt><dd>${c.quantidade}</dd></div>
          <div><dt>Preço médio</dt><dd>${c.tarifa_media ? moeda(c.tarifa_media) + '/kWh' : '—'}</dd></div>
        </dl>
        ${gDia ? `<div class="mx-rosca-head"><h2>Recargas por dia</h2><p>Toque em uma curva para ver os detalhes</p></div>${gDia}` : ''}
        <p class="mx-nota">${c.fechada
          ? 'Essa energia sai da tomada da Casa 2, então já entra no consumo da casa na próxima conta.'
          : 'Essa energia sai da tomada da Casa 2. Assim que a primeira conta do mês fechar, aparece acima o gráfico comparando Casa 2 (geral) × só do carro.'}</p>
      </section>` : cartaoCarroResumo();
    return `<div class="mx-corpo sem-faixa">
        <div><p class="mx-sec">Recargas do carro</p><p class="mx-sub">Lidas do Ganpo, desde a última conta de energia</p></div>
        ${cardFechada}${resumo}${lista}</div>`;
  }

  // ---------------------------------------------------------------- moldura
  function topo() {
    const nome = String(auth.nome || 'Morador').toUpperCase();
    return `<header class="mx-top">
      <img src="logo.svg" alt="D-Meter" class="mx-logo">
      <div class="mx-ola"><b>Olá, ${esc(nome)},</b><span>${esc(unidadeTxt)}</span></div>
      ${ehAdmin ? `<a href="admin-painel.html" class="mx-iconbtn" aria-label="Painel admin">${ico('settings')}</a>` : ''}
      <button class="mx-iconbtn" data-sair aria-label="Sair">${ico('logout')}</button>
    </header>`;
  }

  function nav() {
    const itens = [];
    itens.push(['energia', 'bolt', 'Energia']);
    if (!semAgua) itens.push(['agua', 'water_drop', 'Água']);
    if (temCarro) itens.push(['carro', 'electric_car', 'Carro']);
    if (itens.length < 2) return '';
    return `<nav class="mx-nav" aria-label="Serviços">${itens.map(([k, i, t]) =>
      `<button data-servico="${k}" class="${ui.servico === k ? 'on' : ''}" ${ui.servico === k ? 'aria-current="page"' : ''}>${ico(i)}<span>${t}</span></button>`).join('')}</nav>`;
  }

  function desenhar() {
    const raiz = document.getElementById('mx-app');
    if (!raiz) return;
    raiz.dataset.servico = ui.servico;
    let corpo;
    if (ui.servico === 'carro') corpo = telaCarro();
    else if (ui.tela === 'extrato') corpo = telaExtrato();
    else if (ui.tela === 'conta') corpo = telaConta();
    else if (ui.tela === 'analise') corpo = telaAnalise();
    else corpo = telaHome();
    raiz.innerHTML = topo() + corpo + nav();
  }

  // ---------------------------------------------------------------- ações
  function ir(tela, extra) {
    Object.assign(ui, extra || {}, { tela, fatias: {}, barra: null });
    history.pushState({ mx: tela, servico: ui.servico, contaIdx: ui.contaIdx }, '');
    desenhar();
    window.scrollTo(0, 0);
  }

  window.addEventListener('popstate', e => {
    const s = e.state || {};
    ui.tela = s.mx || 'home';
    ui.fatias = {}; ui.barra = null;
    if (s.servico) ui.servico = s.servico;
    if (typeof s.contaIdx === 'number') ui.contaIdx = s.contaIdx;
    desenhar();
  });

  function atualizarRosca(raiz, chave) {
    const box = raiz.querySelector(`.mx-rosca-box[data-rosca="${chave}"]`);
    if (!box) return;
    let html = '';
    if (chave === 'home' && linhas()[0]) html = rosca(linhas()[0]);
    else if (chave === 'carroFechada' && ui.carro && ui.carro.fechada) html = roscaCarroFechada(ui.carro.fechada);
    else if (chave === 'carroDia' && ui.carro) html = roscaCarroPeriodo(ui.carro);
    if (html) box.outerHTML = html;
  }

  async function buscarCarro() {
    if (!temCarro || (ui.carro && !ui.carro.erroRede)) return;
    ui.carro = { carregando: true };
    desenhar();
    try {
      const res = await apiFetch(getApiUrl({ action: 'energia_carro' }));
      const json = await res.json().catch(() => null);
      ui.carro = json && json.data ? json.data : { erroRede: true };
    } catch (e) {
      ui.carro = { erroRede: true };
    }
    desenhar();
  }

  function textoResumo(r) {
    const eu = minhaParte(r);
    const nomeServ = ui.servico === 'agua' ? 'Água' : 'Energia';
    const linhasTxt = [
      `${nomeServ} ${mesRef(r.data_leitura)} (leitura ${dataBR(r.data_leitura)})`,
      `${ehAdmin ? 'Fatura' : (UNIDADE[perfil] || 'Sua parte')}: ${moeda(eu.valor)} · ${num(eu.consumo, 2)} ${kwhOuM3()}`,
      `Preço do ${kwhOuM3()}: ${moeda(tarifa(r))}`,
    ];
    if (fixo(r) > 0) linhasTxt.push(`Iluminação pública: ${moeda(fixo(r))} (${moeda(fixo(r) / 2)} por casa)`);
    linhasTxt.push(`Fatura total: ${moeda(r.valor_fatura_total)}`);
    return linhasTxt.join('\n');
  }

  async function compartilhar() {
    const r = linhas()[ui.contaIdx];
    if (!r) return;
    const texto = textoResumo(r);
    try {
      if (navigator.share) { await navigator.share({ text: texto }); return; }
      await navigator.clipboard.writeText(texto);
      alert('Resumo copiado.');
    } catch (e) {
      if (e && e.name === 'AbortError') return;
      prompt('Copie o resumo:', texto);
    }
  }

  document.addEventListener('click', e => {
    const raiz = document.getElementById('mx-app');
    if (!raiz || !raiz.contains(e.target)) return;

    const fatiaEl = e.target.closest('[data-fatia]');
    if (fatiaEl) {
      const box = fatiaEl.closest('[data-rosca]');
      const chave = box ? box.dataset.rosca : 'home';
      const idx = Number(fatiaEl.dataset.fatia);
      ui.fatias[chave] = ui.fatias[chave] === idx ? null : idx;
      atualizarRosca(raiz, chave);
      return;
    }

    const barraEl = e.target.closest('[data-barra]');
    if (barraEl) {
      const idx = Number(barraEl.dataset.barra);
      ui.barra = ui.barra === idx ? null : idx;
      desenhar();
      return;
    }

    const alvo = e.target.closest('button, a');
    if (!alvo || !raiz.contains(alvo)) {
      Object.keys(ui.fatias).forEach(k => {
        if (ui.fatias[k] !== null && ui.fatias[k] !== undefined) {
          ui.fatias[k] = null;
          atualizarRosca(raiz, k);
        }
      });
      return;
    }
    const d = alvo.dataset;
    if ('sair' in d) { window.sair && window.sair(); return; }
    if ('voltar' in d) { history.length > 1 ? history.back() : ir('home'); return; }
    if (d.servico) {
      ui.servico = d.servico; ui.tela = 'home'; ui.contaIdx = 0; ui.extratoMax = 12; ui.fatias = {}; ui.barra = null;
      history.replaceState({ mx: 'home', servico: ui.servico }, '');
      if (window.state && d.servico !== 'carro') window.state.currentTab = d.servico;
      if (d.servico === 'carro' || d.servico === 'energia') buscarCarro();
      desenhar(); window.scrollTo(0, 0); return;
    }
    if (d.conta !== undefined) { ir('conta', { contaIdx: Number(d.conta) }); return; }
    if (d.ir === 'carro') { ui.servico = 'carro'; ir('home'); buscarCarro(); return; }
    if (d.ir) { ir(d.ir); return; }
    if ('mais' in d) { ui.extratoMax += 12; desenhar(); return; }
    if (d.meses) { ui.meses = Number(d.meses); ui.barra = null; desenhar(); return; }
    if ('compartilhar' in d) { compartilhar(); return; }
    if (d.medidor && window.state) {
      window.state.currentMeter = d.medidor;
      ui.fatias = {}; ui.barra = null;
      if (typeof loadEnergia === 'function') loadEnergia().then(desenhar);
      desenhar(); return;
    }
  });

  // ---------------------------------------------------------------- partida
  function iniciar() {
    // o CSS usa estas marcas para tirar o botão "Modo Dev" de cima da navegação
    document.body.classList.add('mx-ativo');
    if (!ehAdmin) document.body.classList.add('mx-morador');
    history.replaceState({ mx: 'home', servico: ui.servico }, '');
    window.__mxEspera = true;
    desenhar();
    if (ui.servico === 'energia') buscarCarro();
    // o app.js carrega água e energia em paralelo; redesenha quando chegarem
    let tentativas = 0, ultimo = '';
    const t = setInterval(() => {
      tentativas++;
      const s = window.state;
      const marca = s ? `${s.agua.length}|${s.energia.length}|${s.currentMeter}` : '';
      if (marca !== ultimo) { ultimo = marca; desenhar(); }
      if (tentativas > 40) { clearInterval(t); window.__mxEspera = false; desenhar(); }
    }, 250);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', iniciar);
  else iniciar();
})();
