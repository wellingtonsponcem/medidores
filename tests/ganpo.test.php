<?php
/**
 * Recargas do carro (Ganpo) no painel do Wellington.
 *
 * O servidor chama o Ganpo com o token guardado em app_secrets; o navegador só
 * recebe o resumo. Sem token, a tela mostra "não conectado" em vez de erro.
 */

require __DIR__ . '/_apoio/ambiente.php';
require_once dirname(__DIR__) . '/bot/lib/Ganpo.php';

$pdo = ambiente();

// ---- quem vê ----
ok(Ganpo::podeVer(['nome' => 'wellington', 'perfil' => 'casa2']), 'Wellington vê o cartão do carro');
ok(Ganpo::podeVer(['nome' => ' Wellington ', 'perfil' => 'casa2']), 'nome com maiúscula e espaço também');
ok(Ganpo::podeVer(['nome' => 'maria', 'perfil' => 'admin']), 'admin vê');
ok(!Ganpo::podeVer(['nome' => 'rose', 'perfil' => 'casa1']), 'Casa 1 não vê o carro do vizinho');
ok(!Ganpo::podeVer([]), 'sem usuário, não vê');

// ---- período ----
$p = Ganpo::periodo($pdo, '2026-11-30');
igual($p, ['de' => '2026-11-01', 'ate' => '2026-11-30', 'consulta_de' => '2026-11-01'], 'sem conta lançada, conta desde o dia 1º');

$pdo->tabelas['consumo_energia'][] = ['id' => 1, 'data_leitura' => '2026-10-03', 'local_medidor' => 'rua_inhambu'];
$pdo->tabelas['consumo_energia'][] = ['id' => 2, 'data_leitura' => '2026-11-04', 'local_medidor' => 'rua_inhambu'];
$pdo->tabelas['consumo_energia'][] = ['id' => 3, 'data_leitura' => '2026-11-20', 'local_medidor' => 'av_brasil'];
igual(Ganpo::periodo($pdo, '2026-11-30')['de'], '2026-11-04', 'começa na última conta da Rua Inhambu (ignora a Av. Brasil)');
igual(Ganpo::periodo($pdo, '2026-11-30')['consulta_de'], '2026-11-05', 'a recarga do dia da leitura fica na conta que fechou');

// ---- sem token ----
$chamou = false;
Http::$transporte = function () use (&$chamou) { $chamou = true; return ['status' => 200, 'corpo' => '{}']; };
$r = Ganpo::resumo($pdo, '2026-11-30');
igual($r['configurado'], false, 'sem token, avisa que não está conectado');
ok(!$chamou, 'sem token, nem chama o Ganpo');

// ---- com token ----
$pdo->tabelas['app_secrets']['GANPO_TOKEN'] = ['name' => 'GANPO_TOKEN', 'value' => 'tok-teste'];
$pedido = null;
Http::$transporte = function ($url, $op) use (&$pedido) {
    $pedido = ['url' => $url, 'headers' => $op['headers']];
    return ['status' => 200, 'corpo' => json_encode([
        'de' => '2026-11-04', 'ate' => '2026-11-30', 'kwh' => 61.5, 'valor' => 66.42,
        'cargas' => [
            ['data' => '2026-11-10', 'kwh' => 20, 'valor' => 21.6, 'tarifa' => 1.08, 'uso' => 'uber', 'descricao' => 'Noite'],
            ['data' => '2026-11-28', 'kwh' => 41.5, 'valor' => 44.82, 'tarifa' => 1.08, 'uso' => 'pessoal', 'descricao' => '<b>x</b>'],
            'lixo',
        ],
    ])];
};
$r = Ganpo::resumo($pdo, '2026-11-30');
ok(strpos($pedido['url'], 'de=2026-11-05&ate=2026-11-30') !== false, 'pede o período em aberto ao Ganpo, a partir do dia seguinte à leitura');
ok(in_array('Authorization: Bearer tok-teste', $pedido['headers'], true), 'manda o token no cabeçalho');
igual($r['ok'], true, 'resumo lido');
igual($r['kwh'], 61.5, 'kWh do período');
igual($r['valor'], 66.42, 'valor do período');
igual($r['quantidade'], 2, 'conta só as recargas válidas');
igual($r['cargas'][0]['data'], '2026-11-28', 'recarga mais recente primeiro');
ok(!array_key_exists('uso', $r['cargas'][0]), 'campo uso não sai para a tela');
aproximado((float) $r['tarifa_media'], 1.08, 'tarifa média');
ok(strpos(json_encode($r), 'tok-teste') === false, 'o token nunca volta na resposta');

// ---- falhas ----
Http::$transporte = fn() => ['status' => 401, 'corpo' => '{"error":"x"}'];
$r = Ganpo::resumo($pdo, '2026-11-30');
ok($r['ok'] === false && strpos($r['erro'], 'token') !== false, 'token recusado vira aviso para trocar');

Http::$transporte = fn() => ['status' => 500, 'corpo' => 'pane'];
igual(Ganpo::resumo($pdo, '2026-11-30')['ok'], false, 'Ganpo fora do ar não derruba o painel');

Http::$transporte = function () { throw new RuntimeException('rede'); };
igual(Ganpo::resumo($pdo, '2026-11-30')['ok'], false, 'erro de rede também não');

// sem total no corpo: soma as recargas
$n = Ganpo::normalizar(['cargas' => [['data' => '2026-11-05', 'kwh' => 10, 'valor' => 10.8], ['data' => 'ontem', 'kwh' => 5, 'valor' => 5.4]]]);
aproximado($n['kwh'], 15, 'sem total, soma os kWh');
igual($n['cargas'][1]['data'], null, 'data inválida não passa');

// ---- comparativo fechado Casa 2 x carro (fatura >= 2026-11-27) ----
$pdo->tabelas['consumo_energia'][] = ['id' => 4, 'data_leitura' => '2026-12-04', 'local_medidor' => 'rua_inhambu'];
$pdo->tabelas['vw_energia_rateio'][] = [
    'id' => 2, 'data_leitura' => '2026-11-04', 'local_medidor' => 'rua_inhambu',
    'consumo_casa_2' => 183, 'valor_casa_2' => 216.05,
];
$pdo->tabelas['vw_energia_rateio'][] = [
    'id' => 4, 'data_leitura' => '2026-12-04', 'local_medidor' => 'rua_inhambu',
    'consumo_casa_2' => 280, 'valor_casa_2' => 320.00, 'valor_kwh' => 1.0645,
];
$urlsChamadas = [];
Http::$transporte = function ($url) use (&$urlsChamadas) {
    $urlsChamadas[] = $url;
    if (strpos($url, 'de=2026-11-05&ate=2026-12-04') !== false) {
        return ['status' => 200, 'corpo' => json_encode(['de' => '2026-11-05', 'ate' => '2026-12-04', 'kwh' => 139.6, 'valor' => 150.75,
            'cargas' => [['data' => '2026-12-04', 'kwh' => 25.4, 'valor' => 27.43, 'descricao' => 'Recarga em casa — 06:48:19']]])];
    }
    return ['status' => 200, 'corpo' => json_encode(['de' => '2026-12-04', 'ate' => '2026-12-05', 'kwh' => 0, 'valor' => 0, 'cargas' => []])];
};
$rFechada = Ganpo::resumo($pdo, '2026-12-05');
ok(isset($rFechada['fechada']), 'com conta >= 27/11, devolve comparativo fechado Casa 2 x carro');
igual($rFechada['fechada']['de'], '2026-11-04', 'ciclo fechado começa na leitura anterior');
igual($rFechada['fechada']['ate'], '2026-12-04', 'ciclo fechado termina na última leitura');
aproximado((float) $rFechada['fechada']['casa2_kwh'], 280.0, 'kWh geral da Casa 2');
aproximado((float) $rFechada['fechada']['carro_kwh'], 139.6, 'kWh do carro no ciclo fechado');
aproximado((float) $rFechada['fechada']['carro_valor'], 148.60, 'o carro custa o kWh da própria conta (139,6 × 1,0645), não a tarifa do Ganpo', 0.01);
aproximado((float) $rFechada['fechada']['carro_valor_ganpo'], 150.75, 'a estimativa do Ganpo continua disponível');
igual($rFechada['fechada']['cargas'][0]['data'], '2026-12-04', 'a recarga do dia da leitura aparece na conta fechada');
ok(!in_array(true, array_map(fn($u) => strpos($u, 'de=2026-11-04') !== false, $urlsChamadas), true), 'nada é pedido a partir do dia de uma leitura (contaria a recarga duas vezes)');
ok(in_array(true, array_map(fn($u) => strpos($u, 'de=2026-12-05&ate=2026-12-05') !== false, $urlsChamadas), true), 'o período aberto começa no dia seguinte à leitura de 04/12');

// leitura lançada hoje: período novo vazio, sem chamar o Ganpo para ele
$urlsChamadas = [];
$rHoje = Ganpo::resumo($pdo, '2026-12-04');
igual([$rHoje['ok'], $rHoje['kwh'], $rHoje['quantidade']], [true, 0.0, 0], 'no dia da leitura, o período novo começa zerado');
igual(count($urlsChamadas), 1, 'só a conta fechada é pedida ao Ganpo');

// ---- conta de luz para o Ganpo/Finpo ----
$r = Ganpo::enviarContaLuz($pdo, '2026-12-16');
ok($r['ok'] === false && strpos($r['erro'], 'não está cadastrado') !== false, 'sem o código da conta de luz, nem tenta');

$pdo->tabelas['app_secrets']['GANPO_CONTA_LUZ_TOKEN'] = ['name' => 'GANPO_CONTA_LUZ_TOKEN', 'value' => 'tok-luz'];
$r = Ganpo::enviarContaLuz($pdo);
ok($r['ok'] === false && strpos($r['erro'], '/contaluz dd/mm') !== false, 'sem vencimento na conta, pede /contaluz dd/mm');

foreach ($pdo->tabelas['consumo_energia'] as $i => $c) { if ($c['id'] === 4) { $pdo->tabelas['consumo_energia'][$i]['vencimento'] = '2026-12-16'; } }
$d = Ganpo::dadosContaLuz($pdo, null, 8);
igual($d['ok'], true, 'vencimento lido da própria conta');
igual([$d['corpo']['referencia'], $d['corpo']['de'], $d['corpo']['ate'], $d['corpo']['vencimento']], ['2026-12', '2026-11-04', '2026-12-04', '2026-12-16'], 'período e vencimento da última conta');
aproximado((float) $d['corpo']['outros_valor'], 8.52, 'outros: 8 kWh × 1,0645');
igual($d['corpo']['casa2_valor'], 320.0, 'parte da Casa 2 vai inteira; o Ganpo tira o carro');

$enviado = null;
Http::$transporte = function ($url, $op) use (&$enviado) {
    $enviado = ['url' => $url, 'corpo' => json_decode($op['corpo'], true), 'headers' => $op['headers']];
    return ['status' => 200, 'corpo' => json_encode(['ok' => true, 'carro' => ['kwh' => 139.6, 'valor' => 148.61, 'recargas' => 7],
        'casa' => ['valor' => 162.87, 'vencimento' => '2026-12-16'], 'outros' => 8.52, 'finpo' => ['ok' => true]])];
};
$r = Ganpo::enviarContaLuz($pdo, null, 8);
igual($enviado['url'], 'https://uber-control-psi.vercel.app/api/conta-luz', 'chama a rota conta-luz');
ok(in_array('Authorization: Bearer tok-luz', $enviado['headers'], true), 'usa o código próprio da conta de luz');
igual($enviado['corpo']['vencimento'], '2026-12-16', 'manda o vencimento');
igual([$r['ok'], $r['carro']['valor'], $r['casa']['valor'], $r['finpo']['ok']], [true, 148.61, 162.87, true], 'devolve carro, casa e Finpo');
ok(strpos(json_encode($r), 'tok-luz') === false, 'o código não volta na resposta');
$txt = resp_conta_luz($r);
ok(strpos($txt, '148,61') !== false && strpos($txt, '16/12/2026') !== false && strpos($txt, 'Finpo') !== false, 'resposta do bot mostra carro, vencimento e Finpo');

Http::$transporte = fn() => ['status' => 200, 'corpo' => json_encode(['ok' => true, 'carro' => ['kwh' => 1, 'valor' => 1, 'recargas' => 1],
    'casa' => ['valor' => 1], 'outros' => 0, 'finpo' => ['ok' => false, 'erro' => 'Finpo fora']])];
$txt = resp_conta_luz(Ganpo::enviarContaLuz($pdo, '2026-12-16'));
ok(strpos($txt, 'Finpo não recebeu') !== false, 'Finpo fora vira aviso para repetir');

Http::$transporte = fn() => ['status' => 403, 'corpo' => '{}'];
$r = Ganpo::enviarContaLuz($pdo, '2026-12-16');
ok($r['ok'] === false && strpos(resp_conta_luz($r), 'recusou') !== false, 'código recusado vira aviso');

encerrarTeste();
