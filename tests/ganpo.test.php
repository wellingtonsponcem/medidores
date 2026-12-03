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
igual($p, ['de' => '2026-11-01', 'ate' => '2026-11-30'], 'sem conta lançada, conta desde o dia 1º');

$pdo->tabelas['consumo_energia'][] = ['id' => 1, 'data_leitura' => '2026-10-03', 'local_medidor' => 'rua_inhambu'];
$pdo->tabelas['consumo_energia'][] = ['id' => 2, 'data_leitura' => '2026-11-04', 'local_medidor' => 'rua_inhambu'];
$pdo->tabelas['consumo_energia'][] = ['id' => 3, 'data_leitura' => '2026-11-20', 'local_medidor' => 'av_brasil'];
igual(Ganpo::periodo($pdo, '2026-11-30')['de'], '2026-11-04', 'começa na última conta da Rua Inhambu (ignora a Av. Brasil)');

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
ok(strpos($pedido['url'], 'de=2026-11-04&ate=2026-11-30') !== false, 'pede o período em aberto ao Ganpo');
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
    'consumo_casa_2' => 280, 'valor_casa_2' => 320.00,
];
$urlsChamadas = [];
Http::$transporte = function ($url) use (&$urlsChamadas) {
    $urlsChamadas[] = $url;
    if (strpos($url, 'de=2026-11-04&ate=2026-12-04') !== false) {
        return ['status' => 200, 'corpo' => json_encode(['de' => '2026-11-04', 'ate' => '2026-12-04', 'kwh' => 139.6, 'valor' => 150.75, 'cargas' => []])];
    }
    return ['status' => 200, 'corpo' => json_encode(['de' => '2026-12-04', 'ate' => '2026-12-05', 'kwh' => 0, 'valor' => 0, 'cargas' => []])];
};
$rFechada = Ganpo::resumo($pdo, '2026-12-05');
ok(isset($rFechada['fechada']), 'com conta >= 27/11, devolve comparativo fechado Casa 2 x carro');
igual($rFechada['fechada']['de'], '2026-11-04', 'ciclo fechado começa na leitura anterior');
igual($rFechada['fechada']['ate'], '2026-12-04', 'ciclo fechado termina na última leitura');
aproximado((float) $rFechada['fechada']['casa2_kwh'], 280.0, 'kWh geral da Casa 2');
aproximado((float) $rFechada['fechada']['carro_kwh'], 139.6, 'kWh do carro no ciclo fechado');
aproximado((float) $rFechada['fechada']['carro_valor'], 150.75, 'valor do carro no ciclo fechado');

encerrarTeste();
